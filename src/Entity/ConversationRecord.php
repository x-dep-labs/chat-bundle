<?php

declare(strict_types=1);

namespace XDep\ChatBundle\Entity;

use Doctrine\DBAL\Types\Types;
use Doctrine\ORM\Mapping as ORM;

/**
 * Диалог в таблице модуля. Сущность нужна, чтобы схема Doctrine проекта знала таблицу и не предлагала её удалить.
 *
 * @internal устройство хранилища, проект работает через Chat
 */
#[ORM\Entity(readOnly: true)]
#[ORM\Table(name: 'xdep_chat_conversation')]
#[ORM\UniqueConstraint(name: 'xdep_chat_conversation_storage', columns: ['storage_key'])]
#[ORM\Index(name: 'xdep_chat_conversation_owner', columns: ['owner', 'last_activity_at'])]
#[ORM\Index(name: 'xdep_chat_conversation_activity', columns: ['last_activity_at'])]
class ConversationRecord
{
    #[ORM\Id]
    #[ORM\Column(length: 191)]
    public string $id;

    #[ORM\Column(name: 'storage_key', length: 64)]
    public string $storageKey;

    #[ORM\Column(length: 191, nullable: true)]
    public ?string $owner = null;

    #[ORM\Column(name: 'created_at', type: Types::DATETIME_IMMUTABLE)]
    public \DateTimeImmutable $createdAt;

    #[ORM\Column(name: 'last_activity_at', type: Types::DATETIME_IMMUTABLE)]
    public \DateTimeImmutable $lastActivityAt;
}
