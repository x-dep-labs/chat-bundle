<?php

declare(strict_types=1);

namespace XDep\ChatBundle;

/**
 * Фото, которое модуль принял и хранит: уже приведённое к JPEG без метаданных.
 */
final readonly class StoredPhoto
{
    public function __construct(
        public string $id,
        public string $conversationId,
        public int $width,
        public int $height,
        public int $bytes,
        public \DateTimeImmutable $createdAt,
    ) {
    }
}
