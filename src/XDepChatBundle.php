<?php

declare(strict_types=1);

namespace XDep\ChatBundle;

use Symfony\Component\Config\Definition\Configurator\DefinitionConfigurator;
use Symfony\Component\DependencyInjection\ContainerBuilder;
use Symfony\Component\DependencyInjection\ContainerInterface;
use Symfony\Component\DependencyInjection\Loader\Configurator\ContainerConfigurator;
use Symfony\Component\DependencyInjection\Reference;
use Symfony\Component\HttpKernel\Bundle\AbstractBundle;
use XDep\AiBundle\Conversation\Conversation;
use XDep\AiBundle\Conversation\ConversationStore;
use XDep\ChatBundle\Command\ImportAiMessagesCommand;
use XDep\ChatBundle\Command\PurgeCommand;

/**
 * Локальное хранение чатов поверх x-dep/ai-bundle: диалоги, сообщения и фото, срок хранения и удаление.
 */
final class XDepChatBundle extends AbstractBundle
{
    public const string STORE_CONFLICT = 'x-dep/chat-bundle хранит переписку сам (xdep_chat.messages: true): уберите xdep_ai.conversation_store.';
    public const string STORE_MISSING = 'xdep_chat.messages: false: укажите своё хранилище в xdep_ai.conversation_store.';

    protected string $extensionAlias = 'xdep_chat';

    public function configure(DefinitionConfigurator $definition): void
    {
        $definition->rootNode()
            ->children()
                ->integerNode('retention_days')
                    ->isRequired()->min(1)
                    ->info('Через сколько дней после последней активности диалог удаляется вместе с сообщениями и фото (команда xdep:chat:purge).')
                ->end()
                ->scalarNode('storage_dir')
                    ->isRequired()->cannotBeEmpty()
                    ->info('Каталог фото вне корня сайта, например %kernel.project_dir%/var/chat-photos.')
                ->end()
                ->booleanNode('messages')
                    ->defaultTrue()
                    ->info('true — модуль хранит и сообщения (становится xdep_ai.conversation_store); false — только диалоги и фото, сообщения хранит адаптер проекта.')
                ->end()
                ->arrayNode('photos')
                    ->addDefaultsIfNotSet()
                    ->children()
                        ->integerNode('max_upload_bytes')->defaultValue(15 * 1024 * 1024)->min(1)->info('Предел входного файла.')->end()
                        ->integerNode('max_pixels')->defaultValue(16_000_000)->min(1)->info('Предел размера по заголовку, до декодирования.')->end()
                        ->integerNode('max_side')->defaultValue(1568)->min(64)->max(4096)->info('Длинная сторона хранимого фото.')->end()
                        ->integerNode('jpeg_quality')->defaultValue(85)->min(50)->max(95)->end()
                        ->integerNode('per_owner_day')->defaultValue(50)->min(1)->info('Хранимых фото за скользящие сутки на владельца; у диалога без владельца — на диалог.')->end()
                        ->integerNode('max_total_bytes')->defaultValue(5 * 1024 * 1024 * 1024)->min(1)->info('Потолок объёма всех фото; сверх него приём отказывает с кодом quota.')->end()
                    ->end()
                ->end()
            ->end();
    }

    /**
     * @param array{retention_days: int, storage_dir: string, messages: bool, photos: array{max_upload_bytes: int, max_pixels: int, max_side: int, jpeg_quality: int, per_owner_day: int, max_total_bytes: int}} $config
     */
    public function loadExtension(array $config, ContainerConfigurator $container, ContainerBuilder $builder): void
    {
        $connection = new Reference('database_connection');
        $clock = new Reference('clock');
        $logger = new Reference('logger', ContainerInterface::NULL_ON_INVALID_REFERENCE);
        $photos = $config['photos'];
        $services = $container->services();

        $services->set(Conversations::class)->args([$connection, $clock, $config['storage_dir'], $logger]);
        $services->set(Normalizer::class)->args([$photos['max_upload_bytes'], $photos['max_pixels'], $photos['max_side'], $photos['jpeg_quality']]);
        $services->set(PhotoStore::class)->args([
            $connection, new Reference(Conversations::class), new Reference(Normalizer::class), $clock, $photos['per_owner_day'], $photos['max_total_bytes'],
        ]);
        if ($config['messages']) {
            $services->set(ChatStore::class)->args([$connection, new Reference(Conversations::class)]);
        }
        $services->set(Chat::class)->args([
            new Reference(Conversations::class), new Reference(Conversation::class), new Reference(ConversationStore::class), new Reference(PhotoStore::class), $logger,
        ]);
        $services->set(PurgeCommand::class)
            ->args([$connection, new Reference(Conversations::class), $clock, $config['storage_dir'], $config['retention_days']])
            ->tag('console.command');
        $services->set(ImportAiMessagesCommand::class)->args([$connection, new Reference(Conversations::class)])->tag('console.command');
    }

    public function prependExtension(ContainerConfigurator $container, ContainerBuilder $builder): void
    {
        if (!$builder->hasExtension('xdep_ai')) {
            throw new \LogicException('x-dep/chat-bundle работает поверх x-dep/ai-bundle: подключите XDepAiBundle.');
        }
        $explicit = false;
        foreach ($builder->getExtensionConfig('xdep_ai') as $part) {
            $explicit = $explicit || \array_key_exists('conversation_store', $part);
        }
        $messages = true;
        foreach ($builder->getExtensionConfig('xdep_chat') as $part) {
            if (\array_key_exists('messages', $part)) {
                $messages = (bool) $builder->getParameterBag()->resolveValue($part['messages']);
            }
        }
        if ($messages && $explicit) {
            throw new \LogicException(self::STORE_CONFLICT);
        }
        if (!$messages && !$explicit) {
            throw new \LogicException(self::STORE_MISSING);
        }
        if ($messages) {
            $builder->prependExtensionConfig('xdep_ai', ['conversation_store' => ChatStore::class]);
        }

        $root = \dirname(__DIR__);
        // Имя совпадает с именем модуля, чтобы автоматическое подключение сущностей не добавило их второй раз.
        $builder->prependExtensionConfig('doctrine', ['orm' => ['mappings' => ['XDepChatBundle' => [
            'type' => 'attribute',
            'is_bundle' => false,
            'dir' => $root.'/src/Entity',
            'prefix' => 'XDep\ChatBundle\Entity',
            'alias' => 'XDepChat',
        ]]]]);
        if ($builder->hasExtension('doctrine_migrations')) {
            $builder->prependExtensionConfig('doctrine_migrations', ['migrations_paths' => [
                'XDep\ChatBundle\Migrations' => $root.'/migrations',
            ]]);
        }
    }
}
