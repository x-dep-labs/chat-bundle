<?php

declare(strict_types=1);

namespace XDep\ChatBundle;

use Doctrine\DBAL\ArrayParameterType;
use Doctrine\DBAL\Connection;
use Doctrine\DBAL\Exception\UniqueConstraintViolationException;
use Doctrine\DBAL\Types\Types;
use Psr\Clock\ClockInterface;
use Psr\Log\LoggerInterface;
use Symfony\Component\Uid\Uuid;

/**
 * Строки диалогов: создание, владелец, активность, удаление вместе с сообщениями, фото и каталогом фото.
 *
 * @internal устройство хранилища, проект работает через Chat
 */
final readonly class Conversations
{
    public const int MAX_ID = 191;

    public function __construct(
        private Connection $db,
        private ClockInterface $clock,
        private string $storageDir,
        private ?LoggerInterface $logger = null,
    ) {
    }

    /** Новый диалог со случайным id (UUID v4): на непредсказуемости id держится доступ к фото. */
    public function create(?string $owner): string
    {
        $id = Uuid::v4()->toRfc4122();
        $now = $this->clock->now();
        $this->db->insert('xdep_chat_conversation', [
            'id' => $id, 'storage_key' => self::storageKey($id), 'owner' => $owner, 'created_at' => $now, 'last_activity_at' => $now,
        ], ['created_at' => Types::DATETIME_IMMUTABLE, 'last_activity_at' => Types::DATETIME_IMMUTABLE]);

        return $id;
    }

    /** Диалог без владельца, если его ещё нет: так порт ConversationStore создаёт диалог по id проекта. */
    public function ensure(string $id): void
    {
        if ('' === $id || mb_strlen($id) > self::MAX_ID) {
            throw new \InvalidArgumentException('Id диалога — от 1 до 191 знака.');
        }
        if ($this->exists($id)) {
            return;
        }
        $now = $this->clock->now();
        try {
            $this->db->insert('xdep_chat_conversation', [
                'id' => $id, 'storage_key' => self::storageKey($id), 'owner' => null, 'created_at' => $now, 'last_activity_at' => $now,
            ], ['created_at' => Types::DATETIME_IMMUTABLE, 'last_activity_at' => Types::DATETIME_IMMUTABLE]);
        } catch (UniqueConstraintViolationException) {
            // Параллельный ход того же диалога уже создал строку.
        }
    }

    public function exists(string $id): bool
    {
        return false !== $this->db->fetchOne('SELECT 1 FROM xdep_chat_conversation WHERE id = ?', [$id]);
    }

    /** Владелец диалога; null — диалога нет или он без владельца. */
    public function owner(string $id): ?string
    {
        $owner = $this->db->fetchOne('SELECT owner FROM xdep_chat_conversation WHERE id = ?', [$id]);

        return \is_string($owner) ? $owner : null;
    }

    /** Имя каталога фото диалога; null — диалога нет. */
    public function folder(string $id): ?string
    {
        $key = $this->db->fetchOne('SELECT storage_key FROM xdep_chat_conversation WHERE id = ?', [$id]);

        return \is_string($key) ? $this->storageDir.'/'.$key : null;
    }

    public function touch(string $id): void
    {
        $this->db->executeStatement(
            'UPDATE xdep_chat_conversation SET last_activity_at = ? WHERE id = ?',
            [$this->clock->now(), $id],
            [Types::DATETIME_IMMUTABLE, Types::STRING],
        );
    }

    /** Назначает владельца диалогу без владельца. true — владелец теперь этот. */
    public function claim(string $id, string $owner): bool
    {
        $this->db->executeStatement('UPDATE xdep_chat_conversation SET owner = ? WHERE id = ? AND owner IS NULL', [$owner, $id]);

        return $owner === $this->owner($id);
    }

    /** @return list<ConversationInfo> от новых к старым */
    public function ofOwner(string $owner): array
    {
        $rows = $this->db->fetchAllAssociative(
            'SELECT id, owner, created_at, last_activity_at FROM xdep_chat_conversation WHERE owner = ? ORDER BY created_at DESC, id DESC',
            [$owner],
        );

        return array_map(static fn (array $row): ConversationInfo => new ConversationInfo(
            (string) $row['id'], $owner, new \DateTimeImmutable((string) $row['created_at']), new \DateTimeImmutable((string) $row['last_activity_at']),
        ), $rows);
    }

    /** @return list<string> диалоги без активности с $before, не больше $limit */
    public function inactiveSince(\DateTimeImmutable $before, int $limit): array
    {
        return array_map('strval', $this->db->createQueryBuilder()
            ->select('id')
            ->from('xdep_chat_conversation')
            ->where('last_activity_at < :before')
            ->setParameter('before', $before, Types::DATETIME_IMMUTABLE)
            ->orderBy('last_activity_at')
            ->setMaxResults(max(1, $limit))
            ->executeQuery()
            ->fetchFirstColumn());
    }

    /**
     * Удаляет диалоги целиком: строки трёх таблиц в одной транзакции, затем каталоги фото. Каталог, который
     * не удалился, уберёт очистка.
     *
     * @param list<string> $ids
     *
     * @return int сколько диалогов удалено
     */
    public function delete(array $ids): int
    {
        if ([] === $ids) {
            return 0;
        }
        $keys = $this->db->fetchFirstColumn('SELECT storage_key FROM xdep_chat_conversation WHERE id IN (?)', [$ids], [ArrayParameterType::STRING]);
        $deleted = $this->db->transactional(function () use ($ids): int {
            $this->db->executeStatement('DELETE FROM xdep_chat_message WHERE conversation_id IN (?)', [$ids], [ArrayParameterType::STRING]);
            $this->db->executeStatement('DELETE FROM xdep_chat_photo WHERE conversation_id IN (?)', [$ids], [ArrayParameterType::STRING]);

            return (int) $this->db->executeStatement('DELETE FROM xdep_chat_conversation WHERE id IN (?)', [$ids], [ArrayParameterType::STRING]);
        });
        foreach ($keys as $key) {
            $this->removeFolder($this->storageDir.'/'.$key);
        }

        return $deleted;
    }

    public static function storageKey(string $id): string
    {
        return hash('sha256', $id);
    }

    /** Удаляет каталог фото со всем содержимым. Сбой пишется в лог без имён: в них нет данных, но и пользы нет. */
    public function removeFolder(string $folder): bool
    {
        if (!is_dir($folder)) {
            return true;
        }
        $ok = true;
        foreach (scandir($folder) ?: [] as $name) {
            if ('.' !== $name && '..' !== $name) {
                $ok = @unlink($folder.'/'.$name) && $ok;
            }
        }
        $ok = @rmdir($folder) && $ok;
        if (!$ok) {
            $this->logger?->warning('Каталог фото диалога удалился не целиком; его уберёт xdep:chat:purge.');
        }

        return $ok;
    }
}
