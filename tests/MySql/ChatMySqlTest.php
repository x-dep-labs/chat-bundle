<?php

declare(strict_types=1);

namespace XDep\ChatBundle\Tests\MySql;

use Doctrine\DBAL\DriverManager;
use Doctrine\DBAL\Tools\DsnParser;
use XDep\AiBundle\Conversation\Message;
use XDep\AiBundle\Image\SeenImage;
use XDep\ChatBundle\Chat;
use XDep\ChatBundle\PhotoStore;
use XDep\ChatBundle\Tests\Support\ChatKernel;
use XDep\ChatBundle\Tests\Support\ChatTestCase;
use XDep\ChatBundle\Tests\Support\Pictures;
use XDep\ChatBundle\Tests\Support\Provider;

/**
 * Настоящая MySQL 8: миграции обоих модулей, перенос из xdep_ai_message, ход с фото, очистка.
 * База из XDEP_TEST_MYSQL_URL очищается целиком — только отдельная тестовая база.
 */
final class ChatMySqlTest extends ChatTestCase
{
    protected function setUp(): void
    {
        parent::setUp();
        $url = getenv('XDEP_TEST_MYSQL_URL');
        if (!\is_string($url) || '' === $url) {
            throw new \RuntimeException('Группе mysql нужен адрес базы в XDEP_TEST_MYSQL_URL.');
        }
        $connection = DriverManager::getConnection((new DsnParser(['mysql' => 'pdo_mysql']))->parse($url));
        $connection->executeStatement('SET FOREIGN_KEY_CHECKS = 0');
        foreach ($connection->createSchemaManager()->listTableNames() as $table) {
            $connection->executeStatement('DROP TABLE `'.$table.'`');
        }
        $connection->close();
        $this->database = str_replace('mysql://', 'pdo-mysql://', $url).(str_contains($url, '?') ? '&' : '?').'serverVersion=8.4&charset=utf8mb4';
    }

    public function testFullLifecycleOnMySql(): void
    {
        $this->boot();
        self::assertSame(0, $this->console('doctrine:schema:update', ['--dump-sql' => true]));
        self::assertDoesNotMatchRegularExpression('/xdep_chat_/', $this->output, 'Схема сущностей расходится с миграциями на MySQL.');

        $chat = $this->service(Chat::class);
        $id = $chat->start('client:1');
        $photo = $this->service(PhotoStore::class)->accept($id, Pictures::phoneJpeg(6));
        $this->provider()->observations[] = [Provider::seen()];
        $reply = $chat->reply($id, 'photos', 'Фото предмета', [$photo->id]);
        self::assertSame('answered', $reply->result->status, (string) $reply->result->reason);
        self::assertSame([SeenImage::ACCEPTED], array_map(static fn (SeenImage $s): string => $s->verdict, $reply->result->images));
        self::assertSame([$photo->id], $chat->acceptedPhotos($id));
        self::assertSame(['Фото предмета', Provider::ANSWER], array_map(static fn (Message $m): string => $m->text, $chat->messages($id)));

        $this->clock()->modify('+31 days');
        self::assertSame(0, $this->console('xdep:chat:purge'));
        self::assertFalse($chat->exists($id));
        self::assertSame([], $this->photoFiles());
    }

    public function testTransferFromAiMessagesOnMySql(): void
    {
        $this->boot();
        $db = $this->db();
        $db->insert('xdep_ai_message', ['id' => 'm-1', 'conversation_id' => 'd-1', 'role' => 'user', 'body' => 'Старое «сообщение»', 'meta' => null, 'created_at' => '2026-12-01 10:00:00']);
        $db->insert('xdep_ai_message', ['id' => 'm-2', 'conversation_id' => 'd-1', 'role' => 'assistant', 'body' => 'Ответ', 'meta' => '{"status":"ok"}', 'created_at' => '2026-12-01 10:00:00']);

        foreach (['--down', '--up'] as $direction) {
            $this->kernel->shutdown();
            $this->kernel = new ChatKernel($this->dir, database: $this->database);
            $this->kernel->boot();
            self::assertSame(0, $this->console('doctrine:migrations:execute', ['versions' => ['XDep\ChatBundle\Migrations\Version20261215000100'], $direction => true, '--no-interaction' => true]), $this->output);
        }
        $this->kernel->shutdown();
        $this->kernel = new ChatKernel($this->dir, database: $this->database);
        $this->kernel->boot();
        $db->insert('xdep_ai_message', ['id' => 'm-3', 'conversation_id' => 'd-1', 'role' => 'user', 'body' => 'Во время выкатки', 'meta' => null, 'created_at' => '2026-12-15 09:59:00']);
        self::assertSame(0, $this->console('xdep:chat:import-ai-messages'), $this->output);

        $messages = $this->service(Chat::class)->messages('d-1');
        self::assertSame(['Старое «сообщение»', 'Ответ', 'Во время выкатки'], array_map(static fn (Message $m): string => $m->text, $messages));
        self::assertSame(['status' => 'ok'], $messages[1]->meta);
    }
}
