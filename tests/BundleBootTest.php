<?php

declare(strict_types=1);

namespace XDep\ChatBundle\Tests;

use XDep\AiBundle\Conversation\ConversationStore;
use XDep\AiBundle\XDepAiBundle;
use XDep\ChatBundle\Chat;
use XDep\ChatBundle\ChatStore;
use XDep\ChatBundle\Tests\Support\ChatKernel;
use XDep\ChatBundle\Tests\Support\ChatTestCase;
use XDep\ChatBundle\Tests\Support\MemoryStore;
use XDep\ChatBundle\XDepChatBundle;

final class BundleBootTest extends ChatTestCase
{
    public function testModuleStoresMessagesByDefaultAndMigrationsLeaveNoSchemaDiff(): void
    {
        $this->boot();

        self::assertInstanceOf(ChatStore::class, $this->service(ConversationStore::class));
        self::assertInstanceOf(Chat::class, $this->service(Chat::class));
        $tables = $this->db()->createSchemaManager()->listTableNames();
        foreach (['xdep_chat_conversation', 'xdep_chat_message', 'xdep_chat_photo'] as $table) {
            self::assertContains($table, $tables);
        }
        self::assertSame(0, $this->console('doctrine:schema:update', ['--dump-sql' => true]));
        self::assertDoesNotMatchRegularExpression('/xdep_chat_/', $this->output, 'Схема сущностей расходится с миграциями.');
    }

    public function testMessagesFalseUsesTheProjectStore(): void
    {
        $this->boot(['messages' => false], ['conversation_store' => MemoryStore::class]);

        self::assertInstanceOf(MemoryStore::class, $this->service(ConversationStore::class));
        self::assertFalse($this->kernel->getContainer()->has(ChatStore::class));
    }

    public function testStoreChosenTwiceStopsTheBuild(): void
    {
        $this->expectExceptionMessage(XDepChatBundle::STORE_CONFLICT);
        $this->boot(ai: ['conversation_store' => MemoryStore::class], migrate: false);
    }

    public function testEvenEmptyStoreKeyConflictsWithTheModule(): void
    {
        $this->expectExceptionMessage(XDepChatBundle::STORE_CONFLICT);
        $this->boot(ai: ['conversation_store' => null], migrate: false);
    }

    public function testNoStoreWithMessagesFalseStopsTheBuild(): void
    {
        $this->expectExceptionMessage(XDepChatBundle::STORE_MISSING);
        $this->boot(['messages' => false], migrate: false);
    }

    public function testModuleNeedsTheAiCore(): void
    {
        $this->kernel = new ChatKernel($this->dir, modules: [XDepChatBundle::class]);
        $this->expectExceptionMessage('подключите XDepAiBundle');
        $this->kernel->boot();
    }

    public function testRetentionAndStorageAreRequired(): void
    {
        $this->kernel = new ChatKernel($this->dir, ['retention_days' => null]);
        $this->expectExceptionMessageMatches('/retention_days/');
        $this->kernel->boot();
    }

    public function testCoreBootsWithoutTheChatModule(): void
    {
        $this->kernel = new ChatKernel($this->dir, modules: [XDepAiBundle::class]);
        $this->kernel->boot();
        self::assertFalse($this->kernel->getContainer()->has(Chat::class));
    }
}
