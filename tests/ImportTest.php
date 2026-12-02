<?php

declare(strict_types=1);

namespace XDep\ChatBundle\Tests;

use XDep\AiBundle\Conversation\Message;
use XDep\ChatBundle\Chat;
use XDep\ChatBundle\Tests\Support\ChatKernel;
use XDep\ChatBundle\Tests\Support\ChatTestCase;

/**
 * Переход с conversation_store: doctrine ai-bundle: перенос при миграции и догоняющая команда.
 */
final class ImportTest extends ChatTestCase
{
    private const string TRANSFER = 'XDep\ChatBundle\Migrations\Version20261215000100';

    protected function setUp(): void
    {
        parent::setUp();
        $this->boot();
    }

    public function testMigrationTransfersOldMessages(): void
    {
        $this->oldMessage('d-1', 'm-1', 'Первое', '2026-12-01 10:00:00');
        $this->oldMessage('d-1', 'm-2', 'Второе', '2026-12-02 10:00:00', '{"status":"ok"}');
        $this->oldMessage('d-2', 'm-1', 'Другой диалог', '2026-12-03 10:00:00');

        $this->rerunTransfer();

        $chat = $this->service(Chat::class);
        self::assertSame(['Первое', 'Второе'], array_map(static fn (Message $m): string => $m->text, $chat->messages('d-1')));
        self::assertSame(['status' => 'ok'], $chat->messages('d-1')[1]->meta);
        self::assertSame(['2026-12-01 10:00:00', '2026-12-02 10:00:00'], array_values($this->db()->fetchAssociative(
            "SELECT created_at, last_activity_at FROM xdep_chat_conversation WHERE id = 'd-1'",
        ) ?: []));
        self::assertSame(hash('sha256', 'd-2'), $this->db()->fetchOne("SELECT storage_key FROM xdep_chat_conversation WHERE id = 'd-2'"));
        self::assertSame(3, (int) $this->db()->fetchOne('SELECT COUNT(*) FROM xdep_ai_message'), 'Исходная таблица не меняется.');
    }

    public function testMigrationDoesNothingWhenModuleAlreadyHasMessages(): void
    {
        $this->service(Chat::class)->staffSaid($this->service(Chat::class)->start(), 'Уже есть');
        $this->oldMessage('d-1', 'm-1', 'Старое', '2026-12-01 10:00:00');

        $this->rerunTransfer();

        self::assertSame(1, (int) $this->db()->fetchOne('SELECT COUNT(*) FROM xdep_chat_message'));
    }

    public function testCommandCatchesUpWhatOldCodeWroteDuringDeploy(): void
    {
        $this->oldMessage('d-1', 'm-1', 'До выкатки', '2026-12-01 10:00:00');
        $this->rerunTransfer();
        $this->oldMessage('d-1', 'm-2', 'Во время выкатки', '2026-12-15 09:59:00');
        $this->oldMessage('d-3', 'm-1', 'Новый диалог', '2026-12-15 09:59:30');

        self::assertSame(0, $this->console('xdep:chat:import-ai-messages'));
        self::assertStringContainsString('Перенесено сообщений: 2', $this->output);
        self::assertSame(0, $this->console('xdep:chat:import-ai-messages'));
        self::assertStringContainsString('Перенесено сообщений: 0', $this->output);

        $chat = $this->service(Chat::class);
        self::assertSame(['До выкатки', 'Во время выкатки'], array_map(static fn (Message $m): string => $m->text, $chat->messages('d-1')));
        self::assertTrue($chat->exists('d-3'));
        self::assertSame('2026-12-15 09:59:00', $this->db()->fetchOne("SELECT last_activity_at FROM xdep_chat_conversation WHERE id = 'd-1'"));
    }

    public function testCommandWithoutOldTableDoesNothing(): void
    {
        $this->db()->executeStatement('DROP TABLE xdep_ai_message');

        self::assertSame(0, $this->console('xdep:chat:import-ai-messages'));
        self::assertStringContainsString('переносить нечего', $this->output);
    }

    private function oldMessage(string $conversation, string $id, string $text, string $at, ?string $meta = null): void
    {
        $this->db()->insert('xdep_ai_message', ['id' => $id, 'conversation_id' => $conversation, 'role' => 'user', 'body' => $text, 'meta' => $meta, 'created_at' => $at]);
    }

    /** Миграции идут отдельным процессом: у каждой команды новое ядро, как при выкатке. */
    private function rerunTransfer(): void
    {
        foreach (['--down', '--up'] as $direction) {
            $this->kernel->shutdown();
            $this->kernel = new ChatKernel($this->dir);
            $this->kernel->boot();
            self::assertSame(0, $this->console('doctrine:migrations:execute', ['versions' => [self::TRANSFER], $direction => true, '--no-interaction' => true]), $this->output);
        }
        $this->kernel->shutdown();
        $this->kernel = new ChatKernel($this->dir);
        $this->kernel->boot();
    }
}
