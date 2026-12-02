<?php

declare(strict_types=1);

namespace XDep\ChatBundle\Tests\Support;

use XDep\AiBundle\Conversation\ConversationStore;
use XDep\AiBundle\Conversation\Message;

/**
 * Хранилище переписки проекта для режима xdep_chat.messages: false.
 */
final class MemoryStore implements ConversationStore
{
    /** @var array<string, list<Message>> */
    public array $messages = [];

    public function load(string $conversationId, ?int $limit = null): array
    {
        $messages = $this->messages[$conversationId] ?? [];

        return null === $limit ? $messages : \array_slice($messages, -$limit);
    }

    public function append(string $conversationId, Message ...$messages): void
    {
        foreach ($messages as $message) {
            $this->messages[$conversationId][] = $message;
        }
    }
}
