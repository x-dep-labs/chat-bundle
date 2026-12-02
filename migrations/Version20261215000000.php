<?php

declare(strict_types=1);

namespace XDep\ChatBundle\Migrations;

use Doctrine\DBAL\Platforms\AbstractMySQLPlatform;
use Doctrine\DBAL\Platforms\SQLitePlatform;
use Doctrine\DBAL\Schema\Schema;
use Doctrine\DBAL\Types\Types;
use Doctrine\Migrations\AbstractMigration;

/**
 * Таблицы модуля: диалоги, сообщения, фото.
 */
final class Version20261215000000 extends AbstractMigration
{
    public function getDescription(): string
    {
        return 'x-dep/chat-bundle: диалоги, сообщения и фото';
    }

    /** В MySQL создание таблиц закрывает транзакцию неявно: обёртка дала бы ложное «всё или ничего». */
    public function isTransactional(): bool
    {
        return false;
    }

    public function up(Schema $schema): void
    {
        $platform = $this->connection->getDatabasePlatform();
        $this->abortIf(
            !$platform instanceof AbstractMySQLPlatform && !$platform instanceof SQLitePlatform,
            'x-dep/chat-bundle поддерживает MySQL 8 (и SQLite для тестов). Платформа '.$platform::class.' не поддерживается.',
        );

        $conversation = $schema->createTable('xdep_chat_conversation');
        $conversation->addColumn('id', Types::STRING, ['length' => 191]);
        $conversation->addColumn('storage_key', Types::STRING, ['length' => 64]);
        $conversation->addColumn('owner', Types::STRING, ['length' => 191, 'notnull' => false]);
        $conversation->addColumn('created_at', Types::DATETIME_IMMUTABLE);
        $conversation->addColumn('last_activity_at', Types::DATETIME_IMMUTABLE);
        $conversation->setPrimaryKey(['id']);
        $conversation->addUniqueIndex(['storage_key'], 'xdep_chat_conversation_storage');
        $conversation->addIndex(['owner', 'last_activity_at'], 'xdep_chat_conversation_owner');
        $conversation->addIndex(['last_activity_at'], 'xdep_chat_conversation_activity');

        $message = $schema->createTable('xdep_chat_message');
        $message->addColumn('position', Types::BIGINT, ['autoincrement' => true]);
        $message->addColumn('id', Types::STRING, ['length' => 64]);
        $message->addColumn('conversation_id', Types::STRING, ['length' => 191]);
        $message->addColumn('role', Types::STRING, ['length' => 16]);
        $message->addColumn('body', Types::TEXT, ['length' => 16777215]);
        $message->addColumn('meta', Types::TEXT, ['notnull' => false, 'length' => 16777215]);
        $message->addColumn('created_at', Types::DATETIME_IMMUTABLE);
        $message->setPrimaryKey(['position']);
        $message->addUniqueIndex(['conversation_id', 'id'], 'xdep_chat_message_id');
        $message->addIndex(['conversation_id', 'created_at', 'position'], 'xdep_chat_message_conversation');
        $message->addIndex(['created_at'], 'xdep_chat_message_created');

        $photo = $schema->createTable('xdep_chat_photo');
        $photo->addColumn('id', Types::STRING, ['length' => 36]);
        $photo->addColumn('conversation_id', Types::STRING, ['length' => 191]);
        $photo->addColumn('bytes', Types::INTEGER);
        $photo->addColumn('width', Types::SMALLINT);
        $photo->addColumn('height', Types::SMALLINT);
        $photo->addColumn('created_at', Types::DATETIME_IMMUTABLE);
        $photo->setPrimaryKey(['id']);
        $photo->addIndex(['conversation_id'], 'xdep_chat_photo_conversation');
        $photo->addIndex(['created_at'], 'xdep_chat_photo_created');
    }

    public function down(Schema $schema): void
    {
        $schema->dropTable('xdep_chat_photo');
        $schema->dropTable('xdep_chat_message');
        $schema->dropTable('xdep_chat_conversation');
    }
}
