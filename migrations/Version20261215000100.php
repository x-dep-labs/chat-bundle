<?php

declare(strict_types=1);

namespace XDep\ChatBundle\Migrations;

use Doctrine\DBAL\Schema\Schema;
use Doctrine\Migrations\AbstractMigration;

/**
 * Перенос переписки из таблицы ai-bundle (conversation_store: doctrine) при выкатке, до приёма трафика.
 *
 * Работает, только если таблица xdep_ai_message есть, а xdep_chat_message пуста. Исходная таблица не меняется.
 * Что старый код успел записать в момент выкатки, догоняет команда xdep:chat:import-ai-messages.
 */
final class Version20261215000100 extends AbstractMigration
{
    private const string SOURCE = 'xdep_ai_message';
    private const string MESSAGES = 'xdep_chat_message';

    public function getDescription(): string
    {
        return 'x-dep/chat-bundle: перенос переписки из xdep_ai_message';
    }

    public function up(Schema $schema): void
    {
        if (!$this->connection->createSchemaManager()->tablesExist([self::SOURCE, self::MESSAGES])) {
            return;
        }
        if (0 !== (int) $this->connection->fetchOne('SELECT COUNT(*) FROM xdep_chat_message')) {
            return;
        }
        $conversations = $this->connection->fetchAllAssociative(
            'SELECT conversation_id, MIN(created_at) AS first_at, MAX(created_at) AS last_at FROM xdep_ai_message GROUP BY conversation_id',
        );
        if ([] === $conversations) {
            return;
        }
        foreach ($conversations as $row) {
            $id = (string) $row['conversation_id'];
            $this->addSql(
                'INSERT INTO xdep_chat_conversation (id, storage_key, owner, created_at, last_activity_at) VALUES (?, ?, NULL, ?, ?)',
                [$id, hash('sha256', $id), (string) $row['first_at'], (string) $row['last_at']],
            );
        }
        $this->addSql(
            'INSERT INTO xdep_chat_message (id, conversation_id, role, body, meta, created_at) '
            .'SELECT id, conversation_id, role, body, meta, created_at FROM xdep_ai_message ORDER BY position',
        );
    }

    public function down(Schema $schema): void
    {
        // Перенесённые данные остаются: откат схемы удаляет их вместе с таблицами модуля.
    }
}
