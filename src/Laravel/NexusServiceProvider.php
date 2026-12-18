<?php

declare(strict_types=1);

namespace Inverge\Nexus\Laravel;

use Illuminate\Contracts\Foundation\Application;
use Illuminate\Support\ServiceProvider;
use Inverge\Nexus\Config;
use Illuminate\Notifications\ChannelManager;
use Inverge\Nexus\Http\BillingSuspension;
use Inverge\Nexus\Http\SyncDispatcher;
use Inverge\Nexus\Laravel\Notifications\CacheDeliveryLedger;
use Inverge\Nexus\Laravel\Notifications\NexusChannel;
use Inverge\Nexus\Laravel\Notifications\NexusDeliveryLedger;
use Inverge\Nexus\Laravel\Notifications\NexusLiveActivityChannel;
use Inverge\Nexus\Laravel\Notifications\NexusMessagingChannel;
use Inverge\Nexus\Laravel\Notifications\NexusPushChannel;
use Inverge\Nexus\Laravel\Notifications\NexusRealtimeChannel;
use Inverge\Nexus\Laravel\LiveChat\LiveChatWidget;
use Inverge\Nexus\Laravel\LiveChat\VerifyLiveChatWebhook;
use Inverge\Nexus\Laravel\Telescope\TelescopeRegistrar;
use Inverge\Nexus\LiveChat\LiveChat;
use Inverge\Nexus\Telescope\Telescope;
use Inverge\Nexus\Monolog\NexusLogHandler;
use Inverge\Nexus\NexusClient;
use Inverge\Nexus\Services;
use Inverge\Nexus\Support\ClientIp;
use Monolog\Level;
use Monolog\Logger;

/**
 * Laravel integration. Auto-discovered via composer `extra.laravel`.
 *
 * Bindings:
 *  - {@see NexusClient} / `nexus` — synchronous client (facade + type-hint)
 *  - `nexus.queue` — a client that delivers telemetry via the queue ({@see QueueDispatcher})
 *  - {@see LiveChat} / `nexus.livechat` — Live Chat with the `nexus.live_chat` config;
 *    `@nexusLiveChat` embeds the website widget, `nexus.livechat.webhook` verifies webhooks
 *
 * When `nexus.logging.enabled` is true it attaches {@see NexusLogHandler} to the
 * default log channel — forwarding logs to Nexus Logs and (via
 * `nexus.capture_errors`) unhandled exceptions to Nexus Errors.
 */
final class NexusServiceProvider extends ServiceProvider
{
    public function register(): void
    {
        $this->mergeConfigFrom(__DIR__ . '/config/nexus.php', 'nexus');

        $this->app->singleton(SyncDispatcher::class, static function (Application $app): SyncDispatcher {
            return new SyncDispatcher(self::config($app));
        });

        $this->app->singleton(NexusClient::class, static function (Application $app): NexusClient {
            return new NexusClient(self::config($app), null, $app->make(SyncDispatcher::class));
        });

        $this->app->alias(NexusClient::class, 'nexus');

        $this->app->singleton(LiveChat::class, static fn (Application $app): LiveChat => $app->make(NexusClient::class)->liveChat());
        $this->app->alias(LiveChat::class, 'nexus.livechat');
        $this->app->singleton(LiveChatWidget::class, static fn (Application $app): LiveChatWidget => new LiveChatWidget($app, $app->make(LiveChat::class)));

        $this->app->singleton(Telescope::class, static function (Application $app): Telescope {
            /** @var array<string, mixed> $t */
            $t = $app['config']['nexus']['telescope'] ?? [];

            return $app->make(NexusClient::class)->telescope([
                'service' => $t['service'] ?? null,
                'release' => $t['release'] ?? null,
                'timeout' => (float) ($t['timeout'] ?? 3.0),
                'sample_rate' => isset($t['sample_rate']) && $t['sample_rate'] !== '' ? (float) $t['sample_rate'] : null,
                'ignore_paths' => (array) ($t['ignore_paths'] ?? []),
                'ignore_statuses' => (array) ($t['ignore_statuses'] ?? []),
                'redact_keys' => (array) ($t['redact_keys'] ?? []),
                'capture_response_bodies' => (bool) ($t['capture_response_bodies'] ?? true),
                'body_size_limit' => (int) ($t['body_size_limit'] ?? 64),
                'max_entries' => (int) ($t['max_entries'] ?? 2000),
                'cache_dir' => $app->storagePath('framework/cache'),
            ]);
        });
        $this->app->alias(Telescope::class, 'nexus.telescope');

        $this->app->singleton('nexus.queue', static function (Application $app): NexusClient {
            /** @var array<string, mixed> $queue */
            $queue = $app['config']['nexus']['queue'] ?? [];

            return $app->make(NexusClient::class)->withDispatcher(new QueueDispatcher(
                $queue['connection'] ?? null,
                $queue['queue'] ?? null,
            ));
        });

        // Pre-register a `nexus` log channel so `LOG_CHANNEL=nexus` (or adding
        // 'nexus' to a stack) works with ZERO edits to config/logging.php. The
        // user can still override this block in their own logging config.
        $channels = (array) ($this->app['config']['logging.channels'] ?? []);
        if (!isset($channels['nexus'])) {
            $this->app['config']->set('logging.channels.nexus', [
                'driver' => 'nexus',
                'level' => env('NEXUS_LOG_LEVEL', env('LOG_LEVEL', 'debug')),
            ]);
        }
    }

    public function boot(): void
    {
        if ($this->app->runningInConsole()) {
            $this->publishes([
                __DIR__ . '/config/nexus.php' => $this->app->configPath('nexus.php'),
            ], 'nexus-config');

            $this->commands([NexusTestCommand::class]);
        }

        $this->shareBillingSuspension();
        $this->registerNotificationChannel();
        $this->registerShieldMiddleware();
        $this->registerLiveChat();
        $this->registerLogChannel();
        $this->attachLogHandler();
        $this->registerTelescope();
        $this->forwardClientIp();
    }

    /**
     * The end user's IP for Messaging's per-IP limit, from the request and
     * across the queue — see {@see ClientIpPropagation}.
     */
    private function forwardClientIp(): void
    {
        if (!(bool) ($this->app['config']['nexus.forward_client_ip'] ?? true)) {
            ClientIp::disable();

            return;
        }
        try {
            $app = $this->app;
            (new ClientIpPropagation(static function (string $message) use ($app): void {
                try {
                    $app->make('log')->warning($message);
                } catch (\Throwable) {
                }
            }))->register($this->app->make('events'));
        } catch (\Throwable) {
            // best-effort — never break app boot over this
        }
    }

    /**
     * Keep the billing-suspension pause (see BillingSuspension) in the app's
     * cache, so a 402 seen by one worker pauses web, queue and scheduler alike.
     */
    private function shareBillingSuspension(): void
    {
        try {
            if ($this->app->bound('cache')) {
                BillingSuspension::useStore(new CacheSuspensionStore($this->app->make('cache')->store()));
            }
        } catch (\Throwable) {
            // keep the file store — never break app boot over this
        }
    }

    /** `->middleware('nexus.shield:checkout')` — verify Shield tokens on a route. */
    private function registerShieldMiddleware(): void
    {
        if ($this->app->bound('router')) {
            $this->app->make('router')->aliasMiddleware('nexus.shield', Shield\VerifyShield::class);
        }
    }

    /**
     * `@nexusLiveChat` (the website widget, signed in as the current user) and
     * the `nexus.livechat.webhook` route middleware.
     */
    private function registerLiveChat(): void
    {
        if ($this->app->bound('router')) {
            $this->app->make('router')->aliasMiddleware('nexus.livechat.webhook', VerifyLiveChatWebhook::class);
        }
        try {
            if ($this->app->bound('blade.compiler')) {
                $this->app->make('blade.compiler')->directive('nexusLiveChat', static fn (string $expression): string =>
                    '<?php echo app(\\' . LiveChatWidget::class . '::class)->render(' . ($expression === '' ? '[]' : $expression) . '); ?>');
            }
        } catch (\Throwable) {
            // best-effort — never break app boot over a Blade directive
        }
    }

    /** Request-journey tracing — see `telescope` in config/nexus.php. */
    private function registerTelescope(): void
    {
        /** @var array<string, mixed> $config */
        $config = $this->app['config']['nexus'] ?? [];
        if (trim((string) ($config['api_key'] ?? '')) === '' || $this->app->runningUnitTests()) {
            return;
        }
        try {
            $telescope = $this->app->make(Telescope::class);
            if (!$this->app->make(NexusClient::class)->enabled(Services::TELESCOPE)) {
                return;
            }
            $registrar = new TelescopeRegistrar($this->app, $telescope, (array) ($config['telescope'] ?? []));
            $this->app->instance(TelescopeRegistrar::class, $registrar);
            $registrar->register();
        } catch (\Throwable) {
            // best-effort — never break app boot over tracing
        }
    }

    /**
     * Register the `nexus` log-channel driver. With it a user can send logs to
     * Nexus INSTEAD of the local log file — set `LOG_CHANNEL=nexus` (nothing
     * hits laravel.log), or keep the file and add both to a stack:
     *
     *   'channels' => [
     *       'stack' => ['driver' => 'stack', 'channels' => ['single', 'nexus']],
     *       'nexus' => ['driver' => 'nexus', 'level' => 'debug'],  // optional; auto-registered
     *   ]
     *
     * Per-channel config keys: `level`, `flush_at`, `capture_errors`, `queue`.
     */
    private function registerLogChannel(): void
    {
        try {
            $log = $this->app->make('log');
            if (!method_exists($log, 'extend')) {
                return;
            }

            // NOTE: Laravel rebinds a custom log-driver closure's scope to the
            // LogManager (`$callback->bindTo($this, $this)`), so `self::` inside
            // it would resolve to LogManager — NOT this provider. Do NOT call
            // self::level() here; pass a pre-bound resolver captured by use().
            $toLevel = fn (string $name): Level => self::level($name);

            $log->extend('nexus', function (Application $app, array $config) use ($toLevel): Logger {
                /** @var array<string, mixed> $nexusCfg */
                $nexusCfg = $app['config']['nexus'] ?? [];

                $useQueue = (bool) ($config['queue'] ?? ($nexusCfg['queue']['enabled'] ?? false));
                $client = $useQueue ? $app->make('nexus.queue') : $app->make(NexusClient::class);

                $handler = new NexusLogHandler(
                    nexus: $client,
                    captureExceptions: (bool) ($config['capture_errors'] ?? ($nexusCfg['capture_errors'] ?? true)),
                    flushAt: (int) ($config['flush_at'] ?? ($nexusCfg['logging']['flush_at'] ?? 50)),
                    level: $toLevel((string) ($config['level'] ?? 'debug')),
                );

                return new Logger('nexus', [$handler]);
            });
        } catch (\Throwable) {
            // best-effort — never break app boot over logging wiring
        }
    }

    /**
     * Register the notification drivers so `via()` can return `'nexus'` (every
     * Nexus channel), `'nexus-push'`, `'nexus-live-activity'`,
     * `'nexus-realtime'` and `'nexus-messaging'`. (Referencing the channel classes works without this.)
     */
    private function registerNotificationChannel(): void
    {
        if (!class_exists(ChannelManager::class)) {
            return;
        }

        // Lets the all-in-one NexusChannel remember what a queued notification
        // already delivered, so a retry never re-sends it.
        $this->app->singleton(NexusDeliveryLedger::class, static fn ($app) => new CacheDeliveryLedger($app['cache']->store()));

        $this->app->resolving(ChannelManager::class, static function (ChannelManager $manager, $app): void {
            $manager->extend('nexus', static fn ($app) => $app->make(NexusChannel::class));
            $manager->extend(NexusPushChannel::NAME, static fn ($app) => $app->make(NexusPushChannel::class));
            $manager->extend(NexusLiveActivityChannel::NAME, static fn ($app) => $app->make(NexusLiveActivityChannel::class));
            $manager->extend(NexusRealtimeChannel::NAME, static fn ($app) => $app->make(NexusRealtimeChannel::class));
            $manager->extend(NexusMessagingChannel::NAME, static fn ($app) => $app->make(NexusMessagingChannel::class));
        });
    }

    private function attachLogHandler(): void
    {
        /** @var array<string, mixed> $config */
        $config = $this->app['config']['nexus'] ?? [];

        if (!($config['logging']['enabled'] ?? false)) {
            return;
        }

        // If the app already routes to Nexus via the `nexus` LOG CHANNEL (as its
        // default, or the default 'stack' includes it), don't ALSO piggyback a
        // handler on the default channel — that would double-send every line.
        $default = (string) ($this->app['config']['logging.default'] ?? '');
        $stack = (array) ($this->app['config']["logging.channels.$default.channels"] ?? []);
        if ($default === 'nexus' || \in_array('nexus', $stack, true)) {
            return;
        }

        try {
            $useQueue = (bool) ($config['queue']['enabled'] ?? false);
            $client = $useQueue ? $this->app->make('nexus.queue') : $this->app->make(NexusClient::class);

            $handler = new NexusLogHandler(
                nexus: $client,
                captureExceptions: (bool) ($config['capture_errors'] ?? true),
                flushAt: (int) ($config['logging']['flush_at'] ?? 50),
                level: self::level((string) ($config['logging']['level'] ?? 'debug')),
            );

            // Resolve the DEFAULT channel explicitly (never 'nexus' — guarded
            // above) so we don't recursively trigger our own channel driver.
            $logger = $this->app['log']->channel($default !== '' ? $default : null)->getLogger();
            if ($logger instanceof Logger) {
                $logger->pushHandler($handler);
            }
        } catch (\Throwable) {
            // best-effort — never break app boot over logging wiring
        }
    }

    private static function config(Application $app): Config
    {
        /** @var array<string, mixed> $c */
        $c = $app['config']['nexus'] ?? [];

        return new Config(
            apiKey: (string) ($c['api_key'] ?? ''),
            baseUrl: (string) ($c['base_url'] ?? 'https://services.inverge.net'),
            timeout: (float) ($c['timeout'] ?? 10.0),
            // From config (not getenv) so `php artisan config:cache` keeps working.
            services: Services::fromArray((array) ($c['services'] ?? []), $c['enabled'] ?? true),
            liveChatIdentitySecret: self::nonEmpty($c['live_chat']['identity_secret'] ?? null),
            liveChatServerKey: self::nonEmpty($c['live_chat']['server_key'] ?? null),
        );
    }

    private static function nonEmpty(mixed $value): ?string
    {
        return is_string($value) && trim($value) !== '' ? $value : null;
    }

    private static function level(string $name): Level
    {
        return match (strtolower($name)) {
            'trace', 'debug' => Level::Debug,
            'info' => Level::Info,
            'notice' => Level::Notice,
            'warn', 'warning' => Level::Warning,
            'error' => Level::Error,
            'critical' => Level::Critical,
            'alert' => Level::Alert,
            'emergency', 'fatal' => Level::Emergency,
            default => Level::Debug,
        };
    }

    /** @return array<int, string> */
    public function provides(): array
    {
        return [NexusClient::class, 'nexus', 'nexus.queue', SyncDispatcher::class, Telescope::class, 'nexus.telescope', LiveChat::class, 'nexus.livechat', LiveChatWidget::class];
    }
}
