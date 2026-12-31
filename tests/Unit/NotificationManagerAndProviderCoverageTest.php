<?php

declare(strict_types=1);

namespace Tests\Unit;

use MonkeysLegion\Database\Connection\ConnectionManager;
use MonkeysLegion\Events\ListenerProvider;
use MonkeysLegion\Mail\Mailer;
use MonkeysLegion\Notifications\Attributes\AttributeProcessor;
use MonkeysLegion\Notifications\Channels\ChannelInterface;
use MonkeysLegion\Notifications\Contracts\NotifiableInterface;
use MonkeysLegion\Notifications\Contracts\NotificationInterface;
use MonkeysLegion\Notifications\Events\NotificationFailed;
use MonkeysLegion\Notifications\Jobs\SendNotificationJob;
use MonkeysLegion\Notifications\NotificationListener;
use MonkeysLegion\Notifications\NotificationManager;
use MonkeysLegion\Query\Query\QueryBuilder;
use MonkeysLegion\DI\Container;
use MonkeysLegion\Mlc\Config;
use MonkeysLegion\Notifications\Providers\NotificationServiceProvider;
use MonkeysLegion\Queue\Contracts\QueueDispatcherInterface;
use MonkeysLegion\Template\Contracts\CompilerInterface;
use MonkeysLegion\Template\Contracts\LoaderInterface;
use MonkeysLegion\Template\Contracts\ParserInterface;
use MonkeysLegion\Template\Renderer;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\CoversTrait;
use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;
use Psr\EventDispatcher\EventDispatcherInterface;
use Psr\Log\LoggerInterface;

#[CoversClass(NotificationManager::class)]
#[CoversClass(SendNotificationJob::class)]
#[CoversClass(NotificationListener::class)]
#[CoversClass(NotificationServiceProvider::class)]
#[CoversTrait(\MonkeysLegion\Notifications\Traits\Notifiable::class)]
final class NotificationManagerAndProviderCoverageTest extends TestCase
{
    protected function setUp(): void
    {
        parent::setUp();

        NotificationServiceProvider::$manager = null;
        NotificationServiceProvider::$processor = null;
        NotificationServiceProvider::$listenerProvider = null;
        NotificationServiceProvider::$listener = null;
    }

    #[Test]
    public function manager_send_now_and_array_notifiables_use_channel(): void
    {
        $notifiableA = new class implements NotifiableInterface {
            public function routeNotificationFor(string $channel): mixed
            {
                return null;
            }
        };
        $notifiableB = new class implements NotifiableInterface {
            public function routeNotificationFor(string $channel): mixed
            {
                return null;
            }
        };
        $notification = $this->createStub(NotificationInterface::class);
        $notification->method('via')->willReturn(['alpha']);
        $channel = $this->createMock(ChannelInterface::class);

        $channel->expects($this->exactly(2))->method('send');

        $manager = new NotificationManager();
        $manager->extend('alpha', fn() => $channel);
        $manager->sendNow([$notifiableA, $notifiableB], $notification);
    }

    #[Test]
    public function manager_skips_empty_channels_and_dispatches_failed_event_then_rethrows(): void
    {
        $notifiable = new class implements NotifiableInterface {
            public function routeNotificationFor(string $channel): mixed
            {
                return null;
            }
        };
        $notification = $this->createStub(NotificationInterface::class);
        $notification->method('via')->willReturn(['broken']);

        $channel = $this->createStub(ChannelInterface::class);
        $channel->method('send')->willThrowException(new \RuntimeException('fail'));

        $events = $this->createMock(EventDispatcherInterface::class);
        $events->expects($this->once())
            ->method('dispatch')
            ->with($this->isInstanceOf(NotificationFailed::class));

        $manager = new NotificationManager($events);
        $manager->extend('broken', fn() => $channel);

        $this->expectException(\RuntimeException::class);
        $this->expectExceptionMessage('fail');
        $manager->send($notifiable, $notification);
    }

    #[Test]
    public function manager_throws_for_unsupported_driver(): void
    {
        $notifiable = new class implements NotifiableInterface {
            public function routeNotificationFor(string $channel): mixed
            {
                return null;
            }
        };
        $notification = $this->createStub(NotificationInterface::class);
        $notification->method('via')->willReturn(['missing']);

        $manager = new NotificationManager();

        $this->expectException(\RuntimeException::class);
        $this->expectExceptionMessage('Driver [missing] not supported.');
        $manager->send($notifiable, $notification);
    }

    #[Test]
    public function send_notification_job_handles_success_and_failure_paths(): void
    {
        $manager = $this->createMock(NotificationManager::class);
        $manager->expects($this->once())->method('sendNow');

        $container = new \MonkeysLegion\DI\Container([
            NotificationManager::class => $manager,
        ]);
        \MonkeysLegion\DI\Container::setInstance($container);

        $notifiable = new class implements NotifiableInterface {
            public function routeNotificationFor(string $channel): mixed
            {
                return null;
            }
        };
        $notification = $this->createStub(NotificationInterface::class);
        $job = new SendNotificationJob($notifiable, $notification);
        $job->handle();

        $failingManager = $this->createStub(NotificationManager::class);
        $failingManager->method('sendNow')->willThrowException(new \RuntimeException('x'));
        $logger = $this->createMock(LoggerInterface::class);
        $logger->expects($this->once())->method('warning')->with(
            'Failed to dispatch SendNotificationJob',
            ['notifiable' => $notifiable, 'notification' => $notification, 'message' => 'x'],
        );

        $container = new \MonkeysLegion\DI\Container([
            NotificationManager::class => $failingManager,
            LoggerInterface::class => $logger,
        ]);
        \MonkeysLegion\DI\Container::setInstance($container);
        $job->handle();
    }

    #[Test]
    public function send_notification_job_preserves_original_exception_without_a_logger(): void
    {
        $failure = new \RuntimeException('delivery failed');
        $manager = $this->createStub(NotificationManager::class);
        $manager->method('sendNow')->willThrowException($failure);
        Container::setInstance(new Container([NotificationManager::class => $manager]));

        $job = new SendNotificationJob(
            $this->createStub(NotifiableInterface::class),
            $this->createStub(NotificationInterface::class),
        );

        $this->expectExceptionObject($failure);
        $job->handle();
    }

    #[Test]
    public function notifiable_notify_and_default_route_unknown_channel(): void
    {
        $notification = $this->createStub(NotificationInterface::class);
        $manager = $this->createMock(NotificationManager::class);
        $manager->expects($this->once())->method('send');

        $container = new \MonkeysLegion\DI\Container([NotificationManager::class => $manager]);
        \MonkeysLegion\DI\Container::setInstance($container);

        $user = new class implements NotifiableInterface {
            use \MonkeysLegion\Notifications\Traits\Notifiable;
            public string $email = 'x@example.com';
        };

        $user->notify($notification);
        $this->assertNull($user->routeNotificationFor('sms'));
    }

    #[Test]
    public function listener_executes_callable_target_branch(): void
    {
        $manager = $this->createStub(NotificationManager::class);
        $processor = $this->createStub(AttributeProcessor::class);
        $dispatcher = new ListenerProvider();
        $listener = new NotificationListener($manager, $processor, $dispatcher);

        $called = false;
        $listener->listen(TestListenerEvent::class, function (object $event, NotificationManager $m) use (&$called, $manager): void {
            $called = true;
            TestCase::assertInstanceOf(TestListenerEvent::class, $event);
            TestCase::assertSame($manager, $m);
        });

        $listener->handle(new TestListenerEvent(new class {}));
        $this->assertTrue($called);
    }

    #[Test]
    public function container_can_register_provider_without_constructing_channel_dependencies(): void
    {
        $listeners = new ListenerProvider();
        $unavailable = static fn() => throw new \LogicException('Channel resolved during boot');
        $container = new Container([
            ListenerProvider::class => $listeners,
            Config::class => new Config([]),
            Mailer::class => $unavailable,
            Renderer::class => $unavailable,
            QueryBuilder::class => $unavailable,
        ]);
        Container::setInstance($container);
        $provider = new NotificationServiceProvider();

        $container->call([$provider, 'register']);

        $this->assertSame(NotificationServiceProvider::getManager(), $container->get(NotificationManager::class));
        $this->assertSame($listeners, $provider->getListenerProvider());
    }

    #[Test]
    public function service_provider_registers_extensions_with_default_and_custom_table(): void
    {
        $listeners = new ListenerProvider();
        Container::setInstance(new Container([ListenerProvider::class => $listeners]));
        $queue = $this->createStub(QueueDispatcherInterface::class);
        $provider = new NotificationServiceProvider();

        $mailer = $this->getMockBuilder(Mailer::class)
            ->disableOriginalConstructor()
            ->onlyMethods(['send'])
            ->getMock();
        $events = $this->createStub(EventDispatcherInterface::class);

        $parser = $this->createStub(ParserInterface::class);
        $parser->method('parse')->willReturnCallback(fn(string $source): string => $source);
        $parser->method('extractComponentParams')->willReturn([]);
        $parser->method('removePropsDirectives')->willReturnCallback(fn(string $source): string => $source);
        $compiler = $this->createStub(CompilerInterface::class);
        $compiler->method('compile')->willReturnCallback(fn(string $source): string => $source);
        $base = $this->ensureTempBasePath();
        $viewFile = $base . '/views/provider_test.php';
        @mkdir(dirname($viewFile), 0755, true);
        file_put_contents($viewFile, 'Provider mail');
        $loader = $this->createStub(LoaderInterface::class);
        $loader->method('getSourcePath')->willReturn($viewFile);
        $renderer = new Renderer($parser, $compiler, $loader, false, $base . '/cache');

        $connections = ConnectionManager::fromArray([
            'default' => ['driver' => 'sqlite', 'memory' => true],
        ]);
        $conn = $connections->write();
        $conn->pdo()->exec(
            'CREATE TABLE notifications (
                id TEXT PRIMARY KEY,
                notifiable_type TEXT NOT NULL,
                notifiable_id TEXT NOT NULL,
                data TEXT NOT NULL,
                read_at TEXT NULL,
                created_at TEXT NOT NULL,
                updated_at TEXT NOT NULL
            )'
        );
        $conn->pdo()->exec('CREATE TABLE custom_notifications AS SELECT * FROM notifications WHERE 0');
        $query = new QueryBuilder($connections);

        $provider->register($mailer, $renderer, $query, $events, $queue);
        $manager = NotificationServiceProvider::getManager();
        $this->assertInstanceOf(NotificationManager::class, $manager);
        $this->assertInstanceOf(AttributeProcessor::class, $provider->getAttributeProcessor());
        $this->assertSame($listeners, $provider->getListenerProvider());
        $this->assertInstanceOf(NotificationListener::class, $provider->getListener());

        $notifiable = new class implements NotifiableInterface {
            public function routeNotificationFor(string $channel): mixed
            {
                return $channel === 'mail' ? 'provider@example.com' : 'id-1';
            }
        };

        $mailNotification = new class implements NotificationInterface {
            public function via(NotifiableInterface $notifiable): array
            {
                return ['mail'];
            }
            public function toArray(NotifiableInterface $notifiable): array
            {
                return [];
            }
            public function toDatabase(NotifiableInterface $notifiable): array
            {
                return [];
            }
            public function toMail(NotifiableInterface $notifiable): mixed
            {
                return (new \MonkeysLegion\Notifications\Messages\MailMessage())
                    ->subject('From Provider')
                    ->view('provider.test');
            }
        };
        $mailer->expects($this->once())->method('send');
        $manager->send($notifiable, $mailNotification);

        $databaseNotification = new class implements NotificationInterface {
            public function via(NotifiableInterface $notifiable): array
            {
                return ['database'];
            }
            public function toArray(NotifiableInterface $notifiable): array
            {
                return ['x' => 1];
            }
            public function toDatabase(NotifiableInterface $notifiable): array
            {
                return ['x' => 1];
            }
            public function toMail(NotifiableInterface $notifiable): mixed
            {
                return null;
            }
        };
        $manager->send($notifiable, $databaseNotification);

        $provider->register($mailer, $renderer, $query, $events, $queue, new Config([
            'notifications' => ['database' => ['table' => 'custom_notifications']],
        ]));
        NotificationServiceProvider::getManager()->send($notifiable, $databaseNotification);

        $this->assertSame(1, (int) $conn->pdo()->query('SELECT COUNT(*) FROM notifications')->fetchColumn());
        $this->assertSame(1, (int) $conn->pdo()->query('SELECT COUNT(*) FROM custom_notifications')->fetchColumn());
    }

    #[Test]
    public function service_provider_throws_when_manager_not_registred(): void {
        Container::setInstance(new Container());

        $this->expectException(\RuntimeException::class);
        $this->expectExceptionMessage('NotificationManager not registered yet.');
        NotificationServiceProvider::getManager();
    }

    #[Test]
    public function service_provider_throws_when_attribute_processor_not_registred(): void {
        Container::setInstance(new Container());
        $provider = new NotificationServiceProvider();

        $this->expectException(\RuntimeException::class);
        $this->expectExceptionMessage('AttributeProcessor not registered yet.');
        $provider->getAttributeProcessor();
    }

    #[Test]
    public function service_provider_throws_when_listener_provider_not_registred(): void {
        Container::setInstance(new Container());
        $provider = new NotificationServiceProvider();

        $this->expectException(\RuntimeException::class);
        $this->expectExceptionMessage('ListenerProvider not registered yet.');
        $provider->getListenerProvider();
    }

    #[Test]
    public function service_provider_throws_when_listener_not_registred(): void {
        Container::setInstance(new Container());
        $provider = new NotificationServiceProvider();

        $this->expectException(\RuntimeException::class);
        $this->expectExceptionMessage('NotificationListener not registered yet.');
        $provider->getListener();
    }

    

    private function ensureTempBasePath(): string
    {
        if (!defined('ML_BASE_PATH')) {
            define('ML_BASE_PATH', sys_get_temp_dir() . '/mln-tests-' . getmypid());
        }

        $base = ML_BASE_PATH;
        @mkdir($base, 0755, true);
        @mkdir($base . '/var', 0755, true);
        @mkdir($base . '/config', 0755, true);

        return $base;
    }
}

final class TestListenerEvent
{
    public function __construct(public object $entity) {}
}
