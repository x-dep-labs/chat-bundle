<?php

declare(strict_types=1);

namespace XDep\ChatBundle\Command;

use Doctrine\DBAL\Connection;
use Doctrine\DBAL\Types\Types;
use Psr\Clock\ClockInterface;
use Symfony\Component\Console\Attribute\AsCommand;
use Symfony\Component\Console\Command\Command;
use Symfony\Component\Console\Input\InputInterface;
use Symfony\Component\Console\Output\OutputInterface;
use XDep\ChatBundle\Conversations;

/**
 * Срок хранения: удаляет диалоги без активности дольше retention_days вместе с сообщениями и фото, затем
 * строки и файлы, оставшиеся без диалога (сбой при удалении, гонка с записью). Запускайте по расписанию.
 *
 * @internal
 */
#[AsCommand(name: 'xdep:chat:purge', description: 'Удаляет диалоги старше срока хранения вместе с сообщениями и фото')]
final class PurgeCommand extends Command
{
    private const int BATCH = 500;

    public function __construct(
        private readonly Connection $db,
        private readonly Conversations $conversations,
        private readonly ClockInterface $clock,
        private readonly string $storageDir,
        private readonly int $retentionDays,
    ) {
        parent::__construct();
    }

    protected function execute(InputInterface $input, OutputInterface $output): int
    {
        $now = $this->clock->now();
        $before = $now->modify(\sprintf('-%d days', $this->retentionDays));
        $conversations = 0;
        do {
            $ids = $this->conversations->inactiveSince($before, self::BATCH);
            $conversations += $this->conversations->delete($ids);
        } while (self::BATCH === \count($ids));

        // Строка фото без диалога: диалог удалили, пока фото записывалось.
        $dayAgo = $now->modify('-1 day');
        $rows = (int) $this->db->executeStatement(
            'DELETE FROM xdep_chat_photo WHERE created_at < ? AND conversation_id NOT IN (SELECT id FROM xdep_chat_conversation)',
            [$dayAgo],
            [Types::DATETIME_IMMUTABLE],
        );

        $files = $this->orphanFiles($dayAgo->getTimestamp());
        $output->writeln(\sprintf('Удалено диалогов: %d, строк фото без диалога: %d, файлов и каталогов без строк: %d.', $conversations, $rows, $files));

        return Command::SUCCESS;
    }

    /** Каталоги без диалога и файлы без строки фото, старше суток: свежие могут быть записью, которая ещё идёт. */
    private function orphanFiles(int $olderThan): int
    {
        if (!is_dir($this->storageDir)) {
            return 0;
        }
        $keys = array_flip(array_map('strval', $this->db->fetchFirstColumn('SELECT storage_key FROM xdep_chat_conversation')));
        $removed = 0;
        foreach (scandir($this->storageDir) ?: [] as $name) {
            $folder = $this->storageDir.'/'.$name;
            if ('.' === $name || '..' === $name || !is_dir($folder)) {
                continue;
            }
            if (!isset($keys[$name])) {
                if ((int) filemtime($folder) < $olderThan && $this->conversations->removeFolder($folder)) {
                    ++$removed;
                }
                continue;
            }
            $photos = array_flip(array_map('strval', $this->db->fetchFirstColumn(
                'SELECT p.id FROM xdep_chat_photo p JOIN xdep_chat_conversation c ON c.id = p.conversation_id WHERE c.storage_key = ?',
                [$name],
            )));
            foreach (scandir($folder) ?: [] as $file) {
                $path = $folder.'/'.$file;
                if (!is_file($path) || isset($photos[basename($file, '.jpg')]) && str_ends_with($file, '.jpg')) {
                    continue;
                }
                if ((int) filemtime($path) < $olderThan && @unlink($path)) {
                    ++$removed;
                }
            }
        }

        return $removed;
    }
}
