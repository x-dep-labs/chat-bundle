<?php

declare(strict_types=1);

namespace XDep\ChatBundle\Tests;

use XDep\AiBundle\Conversation\Message;
use XDep\AiBundle\Image\SeenImage;
use XDep\ChatBundle\Chat;
use XDep\ChatBundle\ConversationNotFound;
use XDep\ChatBundle\PhotoNotFound;
use XDep\ChatBundle\PhotoStore;
use XDep\ChatBundle\Tests\Support\ChatTestCase;
use XDep\ChatBundle\Tests\Support\Pictures;
use XDep\ChatBundle\Tests\Support\Provider;

final class ChatTest extends ChatTestCase
{
    private Chat $chat;
    private PhotoStore $photos;

    protected function setUp(): void
    {
        parent::setUp();
        $this->boot();
        $this->chat = $this->service(Chat::class);
        $this->photos = $this->service(PhotoStore::class);
    }

    public function testNewConversationHasRandomIdAndOwner(): void
    {
        $guest = $this->chat->start();
        $client = $this->chat->start('client:42');

        self::assertMatchesRegularExpression('/^[0-9a-f]{8}-[0-9a-f]{4}-4[0-9a-f]{3}-[89ab][0-9a-f]{3}-[0-9a-f]{12}$/', $guest);
        self::assertNotSame($guest, $client);
        self::assertSame([$client], array_map(static fn ($c): string => $c->id, $this->chat->conversationsOf('client:42')));
    }

    public function testGuestConversationIsClaimedOnceAndNotTakenOver(): void
    {
        $id = $this->chat->start();

        self::assertTrue($this->chat->claim($id, 'client:1'));
        self::assertTrue($this->chat->claim($id, 'client:1'), 'Повторный вход того же человека не ошибка.');
        self::assertFalse($this->chat->claim($id, 'client:2'));
        self::assertFalse($this->chat->claim('нет-такого', 'client:1'));
        self::assertCount(1, $this->chat->conversationsOf('client:1'));
        self::assertSame([], $this->chat->conversationsOf('client:2'));
    }

    public function testReplyWithPhotosStoresVerdictsAndSendsTheStoredJpeg(): void
    {
        $id = $this->chat->start();
        $first = $this->photos->accept($id, Pictures::png());
        $second = $this->photos->accept($id, Pictures::jpeg());
        $this->provider()->observations[] = [Provider::seen(), Provider::seen('nothing')];

        $reply = $this->chat->reply($id, 'photos', 'Вот фото', [$first->id, $second->id]);

        self::assertTrue($reply->persisted);
        // Одно фото не подошло — ход отклонён целиком, подошедшее помечено как неиспользованное.
        self::assertSame([SeenImage::SKIPPED, SeenImage::REJECTED], array_map(static fn (SeenImage $s): string => $s->verdict, $reply->result->images));
        self::assertStringContainsString('data:image/jpeg;base64,', (string) json_encode($this->provider()->looks[0], \JSON_UNESCAPED_SLASHES));
        self::assertSame([], $this->chat->acceptedPhotos($id));
        $user = $this->chat->messages($id)[0];
        self::assertSame(Message::USER, $user->role);
        self::assertSame([$first->id, $second->id], array_map(static fn (SeenImage $s): string => $s->id, $user->images()));

        $this->provider()->observations[] = [Provider::seen()];
        $answer = $this->chat->reply($id, 'photos', 'Тогда только это', [$first->id]);
        self::assertSame(Provider::ANSWER, $answer->result->text);
        self::assertSame([$first->id], $this->chat->acceptedPhotos($id));
        self::assertStringNotContainsString('base64', (string) $this->db()->fetchOne('SELECT meta FROM xdep_chat_message WHERE role = ?', ['user']));
    }

    public function testPhotoWithDocumentIsDeletedRightAway(): void
    {
        $id = $this->chat->start();
        $photo = $this->photos->accept($id, Pictures::jpeg());
        $this->provider()->observations[] = [Provider::seen(sensitive: true)];

        $reply = $this->chat->reply($id, 'photos', '', [$photo->id]);

        self::assertSame('image_sensitive', $reply->result->reason);
        self::assertSame([], $this->photoFiles());
        self::assertSame(0, (int) $this->db()->fetchOne('SELECT COUNT(*) FROM xdep_chat_photo'));
        $this->expectException(PhotoNotFound::class);
        $this->photos->read($id, $photo->id);
    }

    public function testPhotoOfAnotherConversationCannotBeUsed(): void
    {
        $mine = $this->chat->start();
        $photo = $this->photos->accept($this->chat->start(), Pictures::jpeg());

        try {
            $this->chat->reply($mine, 'photos', 'Чужое фото', [$photo->id]);
            self::fail('Чужое фото принято.');
        } catch (PhotoNotFound) {
            self::assertSame([[], []], [$this->provider()->looks, $this->provider()->chats], 'Запроса к модели не было.');
        }
        $this->expectException(\InvalidArgumentException::class);
        $this->chat->reply($mine, 'photos', 'Много фото', array_map('strval', range(1, 11)));
    }

    public function testDeletedConversationIsNotRevivedByReply(): void
    {
        $id = $this->chat->start();
        $this->chat->forget($id);

        $this->expectException(ConversationNotFound::class);
        $this->chat->reply($id, 'photos', 'Я снова здесь');
    }

    public function testStaffMessageNeedsAnExistingConversation(): void
    {
        $id = $this->chat->start();
        $this->chat->staffSaid($id, 'Специалист посмотрит фото сегодня.', 'Специалист');

        self::assertSame(Message::STAFF, $this->chat->messages($id)[0]->role);
        $this->expectException(ConversationNotFound::class);
        $this->chat->staffSaid('нет-такого', 'Текст');
    }

    public function testForgetRemovesMessagesPhotosAndFolder(): void
    {
        $id = $this->chat->start('client:7');
        $other = $this->chat->start('client:8');
        $this->photos->accept($id, Pictures::jpeg());
        $kept = $this->photos->accept($other, Pictures::jpeg());
        $this->chat->staffSaid($id, 'Сообщение');

        self::assertTrue($this->chat->forget($id));
        self::assertFalse($this->chat->forget($id));

        self::assertFalse($this->chat->exists($id));
        self::assertSame([], $this->chat->messages($id));
        self::assertSame([hash('sha256', $other).'/'.$kept->id.'.jpg'], $this->photoFiles());
    }

    public function testForgetOwnerRemovesAllConversationsOfThePerson(): void
    {
        $this->chat->start('client:7');
        $this->chat->start('client:7');
        $other = $this->chat->start('client:8');

        $guest = $this->chat->start();
        $this->chat->claim($guest, 'client:7');

        self::assertSame(3, $this->chat->forgetOwner('client:7'));
        self::assertSame([], $this->chat->conversationsOf('client:7'));
        self::assertTrue($this->chat->exists($other));
    }

    public function testOwnerMustBeSensible(): void
    {
        $this->expectException(\InvalidArgumentException::class);
        $this->chat->start('');
    }
}
