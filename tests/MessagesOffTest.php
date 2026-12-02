<?php

declare(strict_types=1);

namespace XDep\ChatBundle\Tests;

use XDep\ChatBundle\Chat;
use XDep\ChatBundle\PhotoStore;
use XDep\ChatBundle\Tests\Support\ChatTestCase;
use XDep\ChatBundle\Tests\Support\MemoryStore;
use XDep\ChatBundle\Tests\Support\Pictures;
use XDep\ChatBundle\Tests\Support\Provider;

/**
 * xdep_chat.messages: false — переписку хранит проект, модуль хранит диалоги и фото.
 */
final class MessagesOffTest extends ChatTestCase
{
    public function testMessagesGoToTheProjectStoreAndPhotosStayWithTheModule(): void
    {
        $this->boot(['messages' => false], ['conversation_store' => MemoryStore::class]);
        $chat = $this->service(Chat::class);
        $id = $chat->start('client:1');
        $photo = $this->service(PhotoStore::class)->accept($id, Pictures::jpeg());
        $this->provider()->observations[] = [Provider::seen()];

        $chat->reply($id, 'photos', 'Фото', [$photo->id]);

        self::assertCount(2, $this->service(MemoryStore::class)->messages[$id]);
        self::assertSame(0, (int) $this->db()->fetchOne('SELECT COUNT(*) FROM xdep_chat_message'));
        self::assertSame([$photo->id], $chat->acceptedPhotos($id));
        self::assertCount(1, $this->photoFiles());
    }
}
