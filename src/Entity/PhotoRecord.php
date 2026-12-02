<?php

declare(strict_types=1);

namespace XDep\ChatBundle\Entity;

use Doctrine\DBAL\Types\Types;
use Doctrine\ORM\Mapping as ORM;

/**
 * Фото диалога: строка в таблице, файл — {storage_dir}/{storage_key диалога}/{id}.jpg.
 *
 * @internal устройство хранилища, проект работает через PhotoStore
 */
#[ORM\Entity(readOnly: true)]
#[ORM\Table(name: 'xdep_chat_photo')]
#[ORM\Index(name: 'xdep_chat_photo_conversation', columns: ['conversation_id'])]
#[ORM\Index(name: 'xdep_chat_photo_created', columns: ['created_at'])]
class PhotoRecord
{
    #[ORM\Id]
    #[ORM\Column(length: 36)]
    public string $id;

    #[ORM\Column(name: 'conversation_id', length: 191)]
    public string $conversationId;

    #[ORM\Column(type: Types::INTEGER)]
    public int $bytes;

    #[ORM\Column(type: Types::SMALLINT)]
    public int $width;

    #[ORM\Column(type: Types::SMALLINT)]
    public int $height;

    #[ORM\Column(name: 'created_at', type: Types::DATETIME_IMMUTABLE)]
    public \DateTimeImmutable $createdAt;
}
