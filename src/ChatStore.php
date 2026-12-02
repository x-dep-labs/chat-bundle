<?php

declare(strict_types=1);

namespace XDep\ChatBundle;

use Doctrine\DBAL\ArrayParameterType;
use Doctrine\DBAL\Connection;
use Doctrine\DBAL\Types\Types;
use XDep\AiBundle\Conversation\ConversationStore;
use XDep\AiBundle\Conversation\Message;

/**
 * Переписка в таблицах модуля для фасада Conversation ai-bundle (xdep_ai.conversation_store).
 *
 * Ведёт себя, как требует порт: неизвестный диалог пуст, запись в неизвестный диалог создаёт его без владельца.
 * Строгая проверка диалога — в Chat и PhotoStore.
 *
 * @internal подключается сам при xdep_chat.messages: true; проект работает через Chat
 */
final readonly class ChatStore implements ConversationStore
{
    public function __construct(
        private Connection $db,
        private Conversations $conversations,
    ) {
    }

    public function load(string $conversationId, ?int $limit = null): array
    {
        $query = $this->db->createQueryBuilder()
            ->select('id', 'role', 'body', 'meta', 'created_at')
            ->from('xdep_chat_message')
            ->where('conversation_id = :conversation')
            ->setParameter('conversation', $conversationId)
            ->orderBy('created_at', 'DESC')
            ->addOrderBy('position', 'DESC');
        if (null !== $limit) {
            $query->setMaxResults(max(1, $limit));
        }
        $messages = [];
        foreach ($query->executeQuery()->fetchAllAssociative() as $row) {
            $meta = null === $row['meta'] ? [] : json_decode((string) $row['meta'], true, flags: \JSON_THROW_ON_ERROR);
            $messages[] = new Message(
                (string) $row['id'], (string) $row['role'], (string) $row['body'],
                new \DateTimeImmutable((string) $row['created_at']), \is_array($meta) ? $meta : [],
            );
        }

        return array_reverse($messages);
    }

    public function append(string $conversationId, Message ...$messages): void
    {
        $this->db->transactional(function () use ($conversationId, $messages): void {
            $this->conversations->ensure($conversationId);
            $ids = array_map(static fn (Message $m): string => $m->id, $messages);
            $known = [] === $ids ? [] : $this->db->fetchFirstColumn(
                'SELECT id FROM xdep_chat_message WHERE conversation_id = ? AND id IN (?)',
                [$conversationId, $ids],
                [Types::STRING, ArrayParameterType::STRING],
            );
            foreach ($messages as $message) {
                if (\in_array($message->id, $known, true)) {
                    // Сообщение уже записано прежней попыткой: запись идемпотентна.
                    continue;
                }
                $known[] = $message->id;
                $this->db->insert('xdep_chat_message', [
                    'id' => $message->id,
                    'conversation_id' => $conversationId,
                    'role' => $message->role,
                    'body' => $message->text,
                    'meta' => [] === $message->meta ? null : json_encode($message->meta, \JSON_THROW_ON_ERROR | \JSON_UNESCAPED_UNICODE),
                    'created_at' => $message->createdAt,
                ], ['created_at' => Types::DATETIME_IMMUTABLE]);
            }
            $this->conversations->touch($conversationId);
        });
    }
}
