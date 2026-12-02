<?php

declare(strict_types=1);

namespace XDep\ChatBundle;

/**
 * Диалог из списка диалогов владельца.
 */
final readonly class ConversationInfo
{
    public function __construct(
        public string $id,
        public ?string $owner,
        public \DateTimeImmutable $createdAt,
        public \DateTimeImmutable $lastActivityAt,
    ) {
    }
}
