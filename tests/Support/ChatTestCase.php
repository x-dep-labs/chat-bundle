<?php

declare(strict_types=1);

namespace XDep\ChatBundle\Tests\Support;

use Doctrine\DBAL\Connection;
use PHPUnit\Framework\TestCase;
use Symfony\Bundle\FrameworkBundle\Console\Application;
use Symfony\Component\Clock\MockClock;
use Symfony\Component\Console\Input\ArrayInput;
use Symfony\Component\Console\Output\BufferedOutput;

/**
 * Проект с модулем: ядро, применённые миграции ai-bundle и chat-bundle, каталог фото во временной папке.
 */
abstract class ChatTestCase extends TestCase
{
    protected string $dir;
    protected ChatKernel $kernel;
    /** Адрес базы для ядра; null — SQLite в каталоге теста. */
    protected ?string $database = null;

    protected function setUp(): void
    {
        $this->dir = sys_get_temp_dir().'/xdep-chat-'.bin2hex(random_bytes(6));
        mkdir($this->dir);
    }

    protected function tearDown(): void
    {
        if (isset($this->kernel)) {
            $this->kernel->shutdown();
        }
        self::removeTree($this->dir);
    }

    /**
     * @param array<string, mixed> $chat
     * @param array<string, mixed> $ai
     */
    protected function boot(array $chat = [], array $ai = [], bool $migrate = true): void
    {
        $this->kernel = new ChatKernel($this->dir, $chat, $ai, database: $this->database);
        $this->kernel->boot();
        if ($migrate) {
            // Миграции — отдельным процессом, как при выкатке; приложение работает в новом ядре.
            self::assertSame(0, $this->console('doctrine:migrations:migrate', ['--no-interaction' => true]), $this->output);
            $this->kernel->shutdown();
            $this->kernel = new ChatKernel($this->dir, $chat, $ai, database: $this->database);
            $this->kernel->boot();
        }
    }

    protected string $output = '';

    /** @param array<string, mixed> $arguments */
    protected function console(string $command, array $arguments = []): int
    {
        $application = new Application($this->kernel);
        $application->setAutoExit(false);
        $output = new BufferedOutput();
        $code = $application->run(new ArrayInput(['command' => $command] + $arguments), $output);
        $this->output = $output->fetch();

        return $code;
    }

    /**
     * @template T of object
     *
     * @param class-string<T> $class
     *
     * @return T
     */
    protected function service(string $class): object
    {
        $service = $this->kernel->getContainer()->get($class);
        \assert($service instanceof $class);

        return $service;
    }

    protected function db(): Connection
    {
        $db = $this->kernel->getContainer()->get(Connection::class.'.test');
        \assert($db instanceof Connection);

        return $db;
    }

    protected function clock(): MockClock
    {
        $clock = $this->kernel->getContainer()->get('clock');
        \assert($clock instanceof MockClock);

        return $clock;
    }

    protected function provider(): Provider
    {
        return $this->service(Provider::class);
    }

    /** @return list<string> файлы под каталогом фото, относительно него */
    protected function photoFiles(): array
    {
        $root = $this->dir.'/photos';
        if (!is_dir($root)) {
            return [];
        }
        $files = [];
        foreach (new \RecursiveIteratorIterator(new \RecursiveDirectoryIterator($root, \FilesystemIterator::SKIP_DOTS)) as $file) {
            $files[] = substr($file->getPathname(), \strlen($root) + 1);
        }
        sort($files);

        return $files;
    }

    public static function removeTreeOf(string $dir): void
    {
        self::removeTree($dir);
    }

    protected static function removeTree(string $dir): void
    {
        if (!is_dir($dir)) {
            return;
        }
        foreach (new \RecursiveIteratorIterator(new \RecursiveDirectoryIterator($dir, \FilesystemIterator::SKIP_DOTS), \RecursiveIteratorIterator::CHILD_FIRST) as $file) {
            $file->isDir() && !$file->isLink() ? rmdir($file->getPathname()) : unlink($file->getPathname());
        }
        rmdir($dir);
    }
}
