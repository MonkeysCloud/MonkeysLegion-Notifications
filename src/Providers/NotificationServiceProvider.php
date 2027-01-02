<?php

declare(strict_types=1);

namespace MonkeysLegion\Notifications\Providers;

use MonkeysLegion\Core\Attribute\Provider;
use MonkeysLegion\DI\Traits\ContainerAware;
use MonkeysLegion\Events\ListenerProvider;
use MonkeysLegion\Mail\Mailer;
use MonkeysLegion\Mlc\Config;
use MonkeysLegion\Notifications\Attributes\AttributeProcessor;
use MonkeysLegion\Notifications\Channels\MailChannel;
use MonkeysLegion\Notifications\Channels\DatabaseChannel;
use MonkeysLegion\Notifications\Channels\PushChannel;
use MonkeysLegion\Notifications\Channels\SlackChannel;
use MonkeysLegion\Notifications\Channels\TeamsChannel;
use MonkeysLegion\Notifications\Channels\WebhookChannel;
use MonkeysLegion\Notifications\NotificationListener;
use MonkeysLegion\Notifications\NotificationManager;
use MonkeysLegion\Query\Query\QueryBuilder;
use MonkeysLegion\Queue\Contracts\QueueDispatcherInterface;
use MonkeysLegion\Template\Renderer;
use Psr\EventDispatcher\EventDispatcherInterface;

#[Provider]
class NotificationServiceProvider
{
    use ContainerAware;

    public static ?NotificationManager $manager = null;
    public static ?AttributeProcessor $processor = null;
    public static ?ListenerProvider $listenerProvider = null;
    public static ?NotificationListener $listener = null;

    /**
     * Channel dependencies are resolved only when needed. Keep optional positional
     * overrides for standalone callers without asking the container to autowire them.
     *
     * @param Mailer|null $mailer
     * @param Renderer|null $renderer
     * @param QueryBuilder|null $queryBuilder
     */
    public function register(
        $mailer = null,
        $renderer = null,
        $queryBuilder = null,
        ?EventDispatcherInterface $events = null,
        ?QueueDispatcherInterface $queue = null,
        ?Config $config = null
    ): void {
        $container = $this->container();

        // pre-register the NotificationManager so that it can be injected into the NotificationListener
        self::$manager = new NotificationManager(
            events: $events,
            queue: $queue,
        );
        // Make the manager available in the container for injection
        $container->set(NotificationManager::class, self::$manager);

        // Couple MailChannel with the Mailer service
        self::$manager->extend('mail', static function () use ($container, $mailer, $renderer): MailChannel {
            /** @var Mailer $channelMailer */
            $channelMailer = $mailer ?? $container->get(Mailer::class);

            return new MailChannel($channelMailer, $renderer ?? static function () use ($container): Renderer {
                /** @var Renderer $viewRenderer */
                $viewRenderer = $container->get(Renderer::class);

                return $viewRenderer;
            });
        });

        // Couple DatabaseChannel with QueryBuilder and Config
        self::$manager->extend('database', static function () use ($container, $queryBuilder, $config): DatabaseChannel {
            $table = $config?->get('notifications.database.table', $config->get('table', 'notifications')) ?? 'notifications';
            /** @var QueryBuilder $query */
            $query = $queryBuilder ?? $container->get(QueryBuilder::class);

            return new DatabaseChannel(
                $query,
                is_string($table) ? $table : 'notifications'
            );
        });

        $channels = $config?->getArray('notifications.channels') ?? [];
        if (in_array('slack', $channels, true)) {
            self::$manager->extend('slack', static fn(): SlackChannel => new SlackChannel());
        }
        if (in_array('teams', $channels, true)) {
            self::$manager->extend('teams', static fn(): TeamsChannel => new TeamsChannel());
        }
        if (in_array('webhook', $channels, true)) {
            self::$manager->extend('webhook', static fn(): WebhookChannel => new WebhookChannel());
        }
        $factory = new ChannelFactory($config);
        if (in_array('sms', $channels, true)) {
            self::$manager->extend('sms', $factory->sms(...));
        }
        if (in_array('push', $channels, true)) {
            self::$manager->extend('push', static fn(): PushChannel => $factory->push($events));
        }

        // pre-register the AttributeProcessor so that it can be injected into the NotificationListener
        self::$processor = new AttributeProcessor(self::$manager);
        $container->set(AttributeProcessor::class, self::$processor);

        // Reuse the framework's listener registry so its dispatcher sees our listeners.
        /** @var ListenerProvider $listenerProvider */
        $listenerProvider = $container->get(ListenerProvider::class);
        self::$listenerProvider = $listenerProvider;
        $container->set(ListenerProvider::class, $listenerProvider);

        // Now we can create the NotificationListener with the pre-registered dependencies
        self::$listener = new NotificationListener(
            manager: self::$manager,
            processor: self::$processor,
            dispatcher: self::$listenerProvider
        );
        $container->set(NotificationListener::class, self::$listener);
    }

    public static function getManager(): NotificationManager
    {
        if (!self::$manager) {
            throw new \RuntimeException('NotificationManager not registered yet.');
        }
        return self::$manager;
    }

    public function getAttributeProcessor(): AttributeProcessor
    {
        if (!self::$processor) {
            throw new \RuntimeException('AttributeProcessor not registered yet.');
        }
        return self::$processor;
    }

    public function getListenerProvider(): ListenerProvider
    {
        if (!self::$listenerProvider) {
            throw new \RuntimeException('ListenerProvider not registered yet.');
        }
        return self::$listenerProvider;
    }

    public function getListener(): NotificationListener
    {
        if (!self::$listener) {
            throw new \RuntimeException('NotificationListener not registered yet.');
        }
        return self::$listener;
    }
}
