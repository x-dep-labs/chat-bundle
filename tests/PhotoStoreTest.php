<?php

declare(strict_types=1);

namespace XDep\ChatBundle\Tests;

use XDep\ChatBundle\Chat;
use XDep\ChatBundle\ConversationNotFound;
use XDep\ChatBundle\PhotoNotFound;
use XDep\ChatBundle\PhotoRejected;
use XDep\ChatBundle\PhotoStore;
use XDep\ChatBundle\Tests\Support\ChatTestCase;
use XDep\ChatBundle\Tests\Support\Pictures;

final class PhotoStoreTest extends ChatTestCase
{
    private Chat $chat;
    private PhotoStore $photos;

    /** @param array<string, mixed> $photos */
    private function start(array $photos = []): void
    {
        $this->boot(['photos' => $photos]);
        $this->chat = $this->service(Chat::class);
        $this->photos = $this->service(PhotoStore::class);
    }

    public function testAcceptedPhotoIsAPrivateJpegInTheConversationFolder(): void
    {
        $this->start();
        $id = $this->chat->start();

        $photo = $this->photos->accept($id, Pictures::png(40, 30));

        $folder = $this->dir.'/photos/'.hash('sha256', $id);
        self::assertSame([hash('sha256', $id).'/'.$photo->id.'.jpg'], $this->photoFiles());
        self::assertSame('0700', substr(\sprintf('%o', fileperms($folder)), -4));
        self::assertSame('0600', substr(\sprintf('%o', fileperms($folder.'/'.$photo->id.'.jpg')), -4));
        self::assertSame([40, 30], [$photo->width, $photo->height]);
        self::assertSame($photo->bytes, \strlen($this->photos->read($id, $photo->id)));
        self::assertStringStartsWith("\xFF\xD8\xFF", $this->photos->read($id, $photo->id));
    }

    public function testPhotoNeedsAnExistingConversation(): void
    {
        $this->start();

        $this->expectException(ConversationNotFound::class);
        $this->photos->accept('нет-такого', Pictures::jpeg());
    }

    public function testRejectedFileLeavesNothingBehind(): void
    {
        $this->start();
        $id = $this->chat->start();

        try {
            $this->photos->accept($id, 'не фото');
            self::fail('Файл принят.');
        } catch (PhotoRejected $rejected) {
            self::assertSame(PhotoRejected::NOT_IMAGE, $rejected->reason);
        }
        self::assertSame([], $this->photoFiles());
        self::assertSame(0, (int) $this->db()->fetchOne('SELECT COUNT(*) FROM xdep_chat_photo'));
    }

    public function testPhotoIsReadAndDeletedOnlyWithinItsConversation(): void
    {
        $this->start();
        $mine = $this->chat->start();
        $other = $this->chat->start();
        $photo = $this->photos->accept($mine, Pictures::jpeg());

        self::assertFalse($this->photos->delete($other, $photo->id));
        self::assertNotSame('', $this->photos->read($mine, $photo->id));
        try {
            $this->photos->read($other, $photo->id);
            self::fail('Чужое фото отдано.');
        } catch (PhotoNotFound) {
            $this->addToAssertionCount(1);
        }

        self::assertTrue($this->photos->delete($mine, $photo->id));
        self::assertSame([], $this->photoFiles());
    }

    public function testImagesKeepRequestOrderAndRefuseUnknownOrTooMany(): void
    {
        $this->start();
        $id = $this->chat->start();
        $a = $this->photos->accept($id, Pictures::jpeg());
        $b = $this->photos->accept($id, Pictures::webp());

        self::assertSame([$b->id, $a->id], array_map(static fn ($i): string => $i->id, $this->photos->images($id, [$b->id, $a->id])));
        self::assertSame('image/jpeg', $this->photos->images($id, [$b->id])[0]->mime);
        try {
            $this->photos->images($id, [$a->id, 'нет-такого']);
            self::fail('Неизвестное фото принято.');
        } catch (PhotoNotFound) {
            $this->addToAssertionCount(1);
        }
        $this->expectException(\InvalidArgumentException::class);
        $this->photos->images($id, array_map('strval', range(1, 11)));
    }

    public function testOwnerQuotaCountsAllTheirConversationsForADay(): void
    {
        $this->start(['per_owner_day' => 2]);
        $first = $this->chat->start('client:1');
        $second = $this->chat->start('client:1');
        $stranger = $this->chat->start('client:2');
        $this->photos->accept($first, Pictures::jpeg());
        $this->photos->accept($second, Pictures::jpeg());

        $this->assertQuota(fn () => $this->photos->accept($first, Pictures::jpeg()));
        $this->photos->accept($stranger, Pictures::jpeg());

        $this->clock()->modify('+25 hours');
        $this->photos->accept($first, Pictures::jpeg());
        $this->addToAssertionCount(1);
    }

    public function testGuestQuotaIsPerConversation(): void
    {
        $this->start(['per_owner_day' => 1]);
        $guest = $this->chat->start();
        $this->photos->accept($guest, Pictures::jpeg());

        $this->assertQuota(fn () => $this->photos->accept($guest, Pictures::jpeg()));
        $this->photos->accept($this->chat->start(), Pictures::jpeg());
    }

    public function testTotalVolumeCeilingStopsUploads(): void
    {
        $this->start(['max_total_bytes' => 1]);
        $this->photos->accept($this->chat->start(), Pictures::jpeg());

        $this->assertQuota(fn () => $this->photos->accept($this->chat->start(), Pictures::jpeg()));
    }

    public function testBigFileIsRefusedBeforeDecoding(): void
    {
        $this->start(['max_upload_bytes' => 100]);

        try {
            $this->photos->accept($this->chat->start(), Pictures::jpeg(200, 200));
            self::fail('Файл принят.');
        } catch (PhotoRejected $rejected) {
            self::assertSame(PhotoRejected::TOO_BIG, $rejected->reason);
        }
    }

    private function assertQuota(\Closure $upload): void
    {
        try {
            $upload();
            self::fail('Квота не сработала.');
        } catch (PhotoRejected $rejected) {
            self::assertSame(PhotoRejected::QUOTA, $rejected->reason);
        }
    }
}
