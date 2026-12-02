<?php

declare(strict_types=1);

namespace XDep\ChatBundle\Tests;

use XDep\AiBundle\Conversation\ConversationStore;
use XDep\AiBundle\Test\ConversationStoreContractTestCase;
use XDep\ChatBundle\Tests\Support\ChatKernel;
use XDep\ChatBundle\Tests\Support\ChatTestCase;

/**
 * Публичный контрактный тест порта из ai-bundle — без изменений.
 */
final class ChatStoreContractTest extends ConversationStoreContractTestCase
{
    private string $dir;
    private ?ChatKernel $kernel = null;

    protected function store(): ConversationStore
    {
        if (null === $this->kernel) {
            $this->dir = sys_get_temp_dir().'/xdep-chat-'.bin2hex(random_bytes(6));
            mkdir($this->dir);
            $migrations = new ChatKernel($this->dir);
            $migrations->boot();
            $application = new \Symfony\Bundle\FrameworkBundle\Console\Application($migrations);
            $application->setAutoExit(false);
            $application->run(new \Symfony\Component\Console\Input\ArrayInput(['command' => 'doctrine:migrations:migrate', '--no-interaction' => true]), new \Symfony\Component\Console\Output\NullOutput());
            $migrations->shutdown();
            $this->kernel = new ChatKernel($this->dir);
            $this->kernel->boot();
        }
        $store = $this->kernel->getContainer()->get(ConversationStore::class);
        \assert($store instanceof ConversationStore);

        return $store;
    }

    protected function tearDown(): void
    {
        if (null !== $this->kernel) {
            $this->kernel->shutdown();
            ChatTestCase::removeTreeOf($this->dir);
        }
    }
}
