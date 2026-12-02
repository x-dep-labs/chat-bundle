<?php

declare(strict_types=1);

namespace XDep\ChatBundle\Tests;

use XDep\AiBundle\Conversation\ConversationStore;
use XDep\AiBundle\Conversation\Message;
use XDep\ChatBundle\Chat;
use XDep\ChatBundle\PhotoStore;
use XDep\ChatBundle\Tests\Support\ChatTestCase;
use XDep\ChatBundle\Tests\Support\Pictures;

final class PurgeCommandTest extends ChatTestCase
{
    protected function setUp(): void
    {
        parent::setUp();
        $this->boot(['retention_days' => 30]);
    }

    public function testConversationInactiveLongerThanRetentionIsDeletedWhole(): void
    {
        $chat = $this->service(Chat::class);
        $old = $chat->start();
        $this->service(PhotoStore::class)->accept($old, Pictures::jpeg());
        $chat->staffSaid($old, 'Старое');
        $this->clock()->modify('+20 days');
        $active = $chat->start();
        $this->service(ConversationStore::class)->append($old === $active ? 'x' : $active, Message::user('Свежее', $this->clock()->now()));
        $this->clock()->modify('+11 days');

        self::assertSame(0, $this->console('xdep:chat:purge'));

        self::assertStringContainsString('Удалено диалогов: 1', $this->output);
        self::assertFalse($chat->exists($old));
        self::assertTrue($chat->exists($active));
        self::assertSame([], $chat->messages($old));
        self::assertSame([], $this->photoFiles());
    }

    public function testActivityExtendsTheTerm(): void
    {
        $chat = $this->service(Chat::class);
        $id = $chat->start();
        $this->clock()->modify('+29 days');
        $chat->staffSaid($id, 'Ещё здесь');
        $this->clock()->modify('+29 days');

        $this->console('xdep:chat:purge');

        self::assertTrue($chat->exists($id));
    }

    public function testLeftoversWithoutConversationAreRemovedAfterADay(): void
    {
        $chat = $this->service(Chat::class);
        $id = $chat->start();
        $photo = $this->service(PhotoStore::class)->accept($id, Pictures::jpeg());
        $folder = $this->dir.'/photos/'.hash('sha256', $id);
        // Сбой оставил строку фото без диалога, файл без строки и каталог без диалога.
        $this->db()->insert('xdep_chat_photo', ['id' => 'lost', 'conversation_id' => 'gone', 'bytes' => 1, 'width' => 1, 'height' => 1, 'created_at' => '2026-12-15 09:00:00']);
        file_put_contents($folder.'/stray.jpg', 'x');
        mkdir($this->dir.'/photos/'.hash('sha256', 'gone'));
        touch($folder.'/stray.jpg', strtotime('2026-12-14 00:00:00'));
        touch($this->dir.'/photos/'.hash('sha256', 'gone'), strtotime('2026-12-14 00:00:00'));
        // Свежий файл без строки — запись, которая ещё идёт: его не трогаем.
        file_put_contents($folder.'/.upload-fresh', 'x');
        $this->clock()->modify('+2 days');
        touch($folder.'/.upload-fresh', $this->clock()->now()->getTimestamp());

        $this->console('xdep:chat:purge');

        self::assertSame(0, (int) $this->db()->fetchOne("SELECT COUNT(*) FROM xdep_chat_photo WHERE id = 'lost'"));
        self::assertSame([hash('sha256', $id).'/.upload-fresh', hash('sha256', $id).'/'.$photo->id.'.jpg'], $this->photoFiles());
    }
}
