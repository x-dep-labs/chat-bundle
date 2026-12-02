<?php

declare(strict_types=1);

namespace XDep\ChatBundle\Tests\Support;

use Doctrine\Bundle\DoctrineBundle\DoctrineBundle;
use Doctrine\Bundle\MigrationsBundle\DoctrineMigrationsBundle;
use Psr\Log\NullLogger;
use Symfony\Bundle\FrameworkBundle\FrameworkBundle;
use Symfony\Bundle\FrameworkBundle\Kernel\MicroKernelTrait;
use Symfony\Component\Clock\MockClock;
use Symfony\Component\DependencyInjection\Compiler\CompilerPassInterface;
use Symfony\Component\DependencyInjection\ContainerBuilder;
use Symfony\Component\DependencyInjection\Loader\Configurator\ContainerConfigurator;
use Symfony\Component\HttpClient\MockHttpClient;
use Symfony\Component\HttpKernel\Kernel;
use XDep\AiBundle\XDepAiBundle;
use XDep\ChatBundle\XDepChatBundle;

use function Symfony\Component\DependencyInjection\Loader\Configurator\service;

/**
 * Проект в миниатюре: ai-bundle с настоящим шлюзом и подставным провайдером, chat-bundle, база SQLite в файле.
 */
final class ChatKernel extends Kernel implements CompilerPassInterface
{
    use MicroKernelTrait;

    /**
     * @param array<string, mixed> $chat     настройки xdep_chat поверх обязательных
     * @param array<string, mixed> $ai       настройки xdep_ai поверх тестовых
     * @param list<class-string>   $modules  модули из списка; null — ai-bundle и chat-bundle
     * @param string|null          $database адрес базы; null — SQLite в каталоге теста
     */
    public function __construct(
        private readonly string $dir,
        private readonly array $chat = [],
        private readonly array $ai = [],
        private readonly ?array $modules = null,
        private readonly ?string $database = null,
    ) {
        parent::__construct('test', false);
    }

    public function registerBundles(): iterable
    {
        yield new FrameworkBundle();
        yield new DoctrineBundle();
        yield new DoctrineMigrationsBundle();
        foreach ($this->modules ?? [XDepAiBundle::class, XDepChatBundle::class] as $bundle) {
            yield new $bundle();
        }
    }

    protected function configureContainer(ContainerConfigurator $container): void
    {
        $services = $container->services();
        $services->set('logger', NullLogger::class);
        $services->set('clock', MockClock::class)->args(['2026-12-15 10:00:00'])->public();
        $services->set(Provider::class)->public();
        $services->set('xdep_ai.http_client', MockHttpClient::class)->args([service(Provider::class)]);
        $services->set(ItemInspector::class)->autoconfigure();
        $services->set(MemoryStore::class)->public();

        $container->extension('framework', ['secret' => 'test', 'test' => true, 'http_method_override' => false, 'handle_all_throwables' => true, 'php_errors' => ['log' => true]]);
        $container->extension('doctrine', ['dbal' => ['url' => $this->database ?? 'sqlite:///'.$this->dir.'/db.sqlite'], 'orm' => ['enable_native_lazy_objects' => true]]);
        $container->extension('doctrine_migrations', []);
        if (!\in_array(XDepAiBundle::class, $this->modules ?? [XDepAiBundle::class], true)) {
            $container->extension('xdep_chat', ['retention_days' => 30, 'storage_dir' => $this->dir.'/photos']);

            return;
        }
        $container->extension('xdep_ai', array_replace([
            'api_key' => 'test-key',
            'base_url' => 'https://provider.test/v1',
            'budget' => ['day_rub' => 100],
            'models' => [
                'test-model' => ['title' => 'Тестовая', 'roles' => ['chat'], 'reasoning' => 'none', 'input_price' => 10, 'output_price' => 100],
                'test-vision' => ['title' => 'Осмотр', 'roles' => ['image'], 'reasoning' => 'minimal', 'input_price' => 10, 'output_price' => 100, 'image_tokens' => 1000],
            ],
            'skills' => ['photos' => [
                'title' => 'С фото', 'prompt' => 'Ты помощник.', 'model' => 'test-model', 'fallback' => 'Сейчас я не могу ответить.',
                'images' => ['inspector' => 'item', 'model' => 'test-vision', 'max_per_message' => 4],
            ]],
        ], $this->ai));
        if (\in_array(XDepChatBundle::class, $this->modules ?? [XDepChatBundle::class], true)) {
            $container->extension('xdep_chat', array_replace(['retention_days' => 30, 'storage_dir' => $this->dir.'/photos'], $this->chat));
        }
    }

    /** Сервисы модулей доступны тесту по имени класса. */
    public function process(ContainerBuilder $container): void
    {
        foreach ($container->getDefinitions() as $id => $definition) {
            if (str_starts_with($id, 'XDep\\')) {
                $definition->setPublic(true);
            }
        }
        foreach ($container->getAliases() as $id => $alias) {
            if (str_starts_with($id, 'XDep\\')) {
                $alias->setPublic(true);
            }
        }
        $container->setAlias(\Doctrine\DBAL\Connection::class.'.test', 'database_connection')->setPublic(true);
    }

    public function getProjectDir(): string
    {
        return $this->dir;
    }

    public function getCacheDir(): string
    {
        return $this->dir.'/cache';
    }

    public function getLogDir(): string
    {
        return $this->dir.'/log';
    }
}
