<?php

declare(strict_types=1);

namespace XDep\ChatBundle\Command;

use Doctrine\DBAL\Connection;
use Symfony\Component\Console\Attribute\AsCommand;
use Symfony\Component\Console\Command\Command;
use Symfony\Component\Console\Input\InputInterface;
use Symfony\Component\Console\Output\OutputInterface;
use XDep\ChatBundle\Conversations;

/**
 * Догоняющий перенос переписки из xdep_ai_message: после миграции переносит то, что старый код успел записать
 * в момент выкатки. Повторный запуск переносит только недостающее. Исходная таблица не меняется.
 *
 * @internal
 */
#[AsCommand(name: 'xdep:chat:import-ai-messages', description: 'Переносит переписку из xdep_ai_message (ai-bundle) в таблицы модуля')]
final class ImportAiMessagesCommand extends Command
{
    public function __construct(
        private readonly Connection $db,
        private readonly Conversations $conversations,
    ) {
        parent::__construct();
    }

    protected function execute(InputInterface $input, OutputInterface $output): int
    {
        if (!$this->db->createSchemaManager()->tablesExist(['xdep_ai_message'])) {
            $output->writeln('Таблицы xdep_ai_message нет: переносить нечего.');

            return Command::SUCCESS;
        }
        $copied = 0;
        $broken = [];
        foreach (array_map('strval', $this->db->fetchFirstColumn('SELECT DISTINCT conversation_id FROM xdep_ai_message')) as $conversation) {
            $copied += $this->db->transactional(function () use ($conversation): int {
                $this->conversations->ensure($conversation);
                $copied = (int) $this->db->executeStatement(
                    'INSERT INTO xdep_chat_message (id, conversation_id, role, body, meta, created_at) '
                    .'SELECT s.id, s.conversation_id, s.role, s.body, s.meta, s.created_at FROM xdep_ai_message s '
                    .'WHERE s.conversation_id = ? AND s.id NOT IN (SELECT t.id FROM xdep_chat_message t WHERE t.conversation_id = ?) ORDER BY s.position',
                    [$conversation, $conversation],
                );
                $last = $this->db->fetchOne('SELECT MAX(created_at) FROM xdep_ai_message WHERE conversation_id = ?', [$conversation]);
                if (\is_string($last)) {
                    $this->db->executeStatement(
                        'UPDATE xdep_chat_conversation SET last_activity_at = ? WHERE id = ? AND last_activity_at < ?',
                        [$last, $conversation, $last],
                    );
                }

                return $copied;
            });
            $missing = $this->db->fetchOne(
                'SELECT COUNT(*) FROM xdep_ai_message s WHERE s.conversation_id = ? AND s.id NOT IN (SELECT t.id FROM xdep_chat_message t WHERE t.conversation_id = ?)',
                [$conversation, $conversation],
            );
            if (0 !== (int) $missing) {
                $broken[] = $conversation;
            }
        }
        $output->writeln(\sprintf('Перенесено сообщений: %d.', $copied));
        if ([] !== $broken) {
            $output->writeln('Перенесены не все сообщения диалогов: '.implode(', ', $broken));

            return Command::FAILURE;
        }

        return Command::SUCCESS;
    }
}
