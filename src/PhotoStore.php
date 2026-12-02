<?php

declare(strict_types=1);

namespace XDep\ChatBundle;

use Doctrine\DBAL\ArrayParameterType;
use Doctrine\DBAL\Connection;
use Doctrine\DBAL\Types\Types;
use Psr\Clock\ClockInterface;
use Symfony\Component\Uid\Uuid;
use XDep\AiBundle\Image\Image;

/**
 * Фото диалогов: приём с приведением к JPEG, чтение, удаление. Фото всегда ищется вместе с id диалога:
 * чужое фото не отдаётся и не удаляется.
 */
final readonly class PhotoStore
{
    /** @internal служебный член модуля, проекту не нужен */
    public function __construct(
        private Connection $db,
        private Conversations $conversations,
        private Normalizer $normalizer,
        private ClockInterface $clock,
        private int $perOwnerDay,
        private int $maxTotalBytes,
    ) {
    }

    /**
     * Принимает фото в диалог: проверяет, приводит к JPEG без метаданных и сохраняет.
     *
     * @throws PhotoRejected        файл не подошёл или исчерпана квота; текст для человека — text()
     * @throws ConversationNotFound
     */
    public function accept(string $conversationId, string $bytes): StoredPhoto
    {
        $folder = $this->conversations->folder($conversationId) ?? throw new ConversationNotFound();
        $header = $this->normalizer->inspect($bytes);
        $this->checkQuota($conversationId);
        $photo = $this->normalizer->convert($bytes, $header);

        $id = Uuid::v4()->toRfc4122();
        if (!is_dir($folder) && !@mkdir($folder, 0o700, true) && !is_dir($folder)) {
            throw new \RuntimeException('Каталог фото не создаётся: проверьте xdep_chat.storage_dir.');
        }
        $temporary = tempnam($folder, '.upload-');
        if (false === $temporary || false === file_put_contents($temporary, $photo['bytes'])) {
            throw new \RuntimeException('Фото не записалось: проверьте xdep_chat.storage_dir.');
        }
        chmod($temporary, 0o600);
        if (!rename($temporary, $folder.'/'.$id.'.jpg')) {
            @unlink($temporary);

            throw new \RuntimeException('Фото не записалось: проверьте xdep_chat.storage_dir.');
        }

        $now = $this->clock->now();
        try {
            $this->db->insert('xdep_chat_photo', [
                'id' => $id, 'conversation_id' => $conversationId, 'bytes' => \strlen($photo['bytes']),
                'width' => $photo['width'], 'height' => $photo['height'], 'created_at' => $now,
            ], ['created_at' => Types::DATETIME_IMMUTABLE]);
        } catch (\Throwable $error) {
            @unlink($folder.'/'.$id.'.jpg');

            throw $error;
        }
        $this->conversations->touch($conversationId);

        return new StoredPhoto($id, $conversationId, $photo['width'], $photo['height'], \strlen($photo['bytes']), $now);
    }

    /**
     * Фото для хода ai-bundle в порядке запроса.
     *
     * @param list<string> $ids не больше 10, без повторов
     *
     * @return list<Image>
     *
     * @throws PhotoNotFound хотя бы одного фото нет в этом диалоге
     */
    public function images(string $conversationId, array $ids): array
    {
        if (\count($ids) > Image::MAX_PER_CALL || \count(array_unique($ids)) !== \count($ids)) {
            throw new \InvalidArgumentException('Фото к реплике — не больше 10 и без повторов.');
        }
        if ([] === $ids) {
            return [];
        }
        $found = $this->db->fetchFirstColumn(
            'SELECT id FROM xdep_chat_photo WHERE conversation_id = ? AND id IN (?)',
            [$conversationId, $ids],
            [Types::STRING, ArrayParameterType::STRING],
        );
        if (\count($found) !== \count($ids)) {
            throw new PhotoNotFound();
        }

        return array_map(fn (string $id): Image => new Image($id, 'image/jpeg', $this->read($conversationId, $id)), $ids);
    }

    /**
     * Байты фото (JPEG). Для показа в чате и для передачи специалисту.
     *
     * @throws PhotoNotFound
     */
    public function read(string $conversationId, string $id): string
    {
        $file = $this->file($conversationId, $id);
        $bytes = null === $file ? false : @file_get_contents($file);

        return false === $bytes ? throw new PhotoNotFound() : $bytes;
    }

    /** Удаляет фото диалога. false — такого фото в этом диалоге нет. */
    public function delete(string $conversationId, string $id): bool
    {
        $file = $this->file($conversationId, $id);
        if (null === $file) {
            return false;
        }
        $this->db->delete('xdep_chat_photo', ['id' => $id, 'conversation_id' => $conversationId]);
        if (is_file($file) && !@unlink($file)) {
            throw new \RuntimeException('Файл фото не удалился; его уберёт xdep:chat:purge.');
        }

        return true;
    }

    /**
     * Какие из этих фото диалога ещё хранятся.
     *
     * @param list<string> $ids
     *
     * @return list<string> в порядке $ids
     *
     * @internal служебный член модуля, проекту не нужен
     */
    public function stored(string $conversationId, array $ids): array
    {
        if ([] === $ids) {
            return [];
        }
        $found = $this->db->fetchFirstColumn(
            'SELECT id FROM xdep_chat_photo WHERE conversation_id = ? AND id IN (?)',
            [$conversationId, $ids],
            [Types::STRING, ArrayParameterType::STRING],
        );

        return array_values(array_filter($ids, static fn (string $id): bool => \in_array($id, $found, true)));
    }

    /** Путь к файлу фото этого диалога; null — строки нет. */
    private function file(string $conversationId, string $id): ?string
    {
        $row = $this->db->fetchOne(
            'SELECT c.storage_key FROM xdep_chat_photo p JOIN xdep_chat_conversation c ON c.id = p.conversation_id WHERE p.id = ? AND p.conversation_id = ?',
            [$id, $conversationId],
        );
        $folder = \is_string($row) ? $this->conversations->folder($conversationId) : null;

        return null === $folder ? null : $folder.'/'.$id.'.jpg';
    }

    /** Квота владельца за скользящие сутки (у диалога без владельца — квота диалога) и общий потолок объёма. */
    private function checkQuota(string $conversationId): void
    {
        $since = $this->clock->now()->modify('-24 hours');
        $owner = $this->conversations->owner($conversationId);
        $recent = null === $owner
            ? $this->db->fetchOne('SELECT COUNT(*) FROM xdep_chat_photo WHERE conversation_id = ? AND created_at > ?', [$conversationId, $since], [Types::STRING, Types::DATETIME_IMMUTABLE])
            : $this->db->fetchOne(
                'SELECT COUNT(*) FROM xdep_chat_photo p JOIN xdep_chat_conversation c ON c.id = p.conversation_id WHERE c.owner = ? AND p.created_at > ?',
                [$owner, $since],
                [Types::STRING, Types::DATETIME_IMMUTABLE],
            );
        if ((int) $recent >= $this->perOwnerDay || (int) $this->db->fetchOne('SELECT COALESCE(SUM(bytes), 0) FROM xdep_chat_photo') >= $this->maxTotalBytes) {
            throw new PhotoRejected(PhotoRejected::QUOTA);
        }
    }
}
