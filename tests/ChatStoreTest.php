<?php

declare(strict_types=1);

namespace XDep\ChatBundle\Tests;

use XDep\AiBundle\Conversation\ConversationStore;
use XDep\AiBundle\Conversation\Message;
use XDep\ChatBundle\Chat;
use XDep\ChatBundle\Tests\Support\ChatTestCase;

/**
 * Порт ConversationStore сверх общего контракта (ChatStoreContractTest): создание диалога, активность, порядок.
 */
final class ChatStoreTest extends ChatTestCase
{
    private ConversationStore $store;

    protected function setUp(): void
    {
        parent::setUp();
        $this->boot();
        $this->store = $this->service(ConversationStore::class);
    }

    public function testWritingToUnknownConversationCreatesItWithoutOwner(): void
    {
        $this->store->append('из-проекта', Message::user('Привет', $this->clock()->now()));

        self::assertTrue($this->service(Chat::class)->exists('из-проекта'));
        self::assertNull($this->db()->fetchOne("SELECT owner FROM xdep_chat_conversation WHERE id = 'из-проекта'"));
        self::assertSame(hash('sha256', 'из-проекта'), $this->db()->fetchOne("SELECT storage_key FROM xdep_chat_conversation WHERE id = 'из-проекта'"));
    }

    public function testSameTimeKeepsWriteOrder(): void
    {
        $at = $this->clock()->now();
        $first = Message::user('Первое', $at);
        $second = new Message('m-2', Message::ASSISTANT, 'Второе', $at, ['status' => 'ok']);
        $third = Message::user('Третье', $at->modify('+1 second'));
        $this->store->append('d', $first, $second);
        $this->store->append('d', $third);

        $loaded = $this->store->load('d');
        self::assertSame(['Первое', 'Второе', 'Третье'], array_map(static fn (Message $m): string => $m->text, $loaded));
        self::assertSame(['status' => 'ok'], $loaded[1]->meta);
        self::assertEquals($first, $loaded[0]);
        self::assertSame(['Второе', 'Третье'], array_map(static fn (Message $m): string => $m->text, $this->store->load('d', 2)));
    }

    public function testWriteMovesLastActivity(): void
    {
        $this->store->append('d', Message::user('Раз', $this->clock()->now()));
        $this->clock()->modify('+3 days');
        $this->store->append('d', Message::user('Два', $this->clock()->now()));

        self::assertSame('2026-12-18 10:00:00', $this->db()->fetchOne("SELECT last_activity_at FROM xdep_chat_conversation WHERE id = 'd'"));
    }

    public function testTooLongConversationIdIsRefused(): void
    {
        $this->expectException(\InvalidArgumentException::class);
        $this->store->append(str_repeat('я', 192), Message::user('Текст', $this->clock()->now()));
    }
}
