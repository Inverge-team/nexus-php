<?php

declare(strict_types=1);

namespace Inverge\Nexus;

use Inverge\Nexus\Contracts\Dispatcher;
use Inverge\Nexus\DocStore\DocStore;
use Inverge\Nexus\Contracts\Transport;
use Inverge\Nexus\Exception\ApiException;
use Inverge\Nexus\Exception\BillingSuspendedException;
use Inverge\Nexus\Http\BillingSuspension;
use Inverge\Nexus\Http\CurlTransport;
use Inverge\Nexus\Http\SyncDispatcher;
use Inverge\Nexus\LiveChat\LiveChat;
use Inverge\Nexus\Messaging\Messaging;
use Inverge\Nexus\PushAuth\PushAuth;
use Inverge\Nexus\Resource\Errors;
use Inverge\Nexus\Resource\Events;
use Inverge\Nexus\Resource\Flags;
use Inverge\Nexus\Resource\Links;
use Inverge\Nexus\Resource\Logs;
use Inverge\Nexus\Resource\RemoteConfig;
use Inverge\Nexus\Resource\Realtime;
use Inverge\Nexus\Resource\Sessions;
use Inverge\Nexus\Resource\Shield;
use Inverge\Nexus\Resource\InApp;
use Inverge\Nexus\Resource\LiveActivities;
use Inverge\Nexus\Resource\Push;
use Inverge\Nexus\Resource\Surveys;
use Inverge\Nexus\Telescope\Telescope;

/**
 * The Nexus server-side SDK. Framework-agnostic: construct once with an API key
 * and use any resource.
 *
 * ```php
 * $nexus = NexusClient::create('nxs_live_...');
 * $nexus->realtime()->emit('orders:42', 'status', ['state' => 'shipped']);
 * $nexus->events()->capture('order_placed', ['total' => 42.0], ['distinctId' => 'u_1']);
 * $flags = $nexus->flags()->evaluate('u_1');
 * ```
 */
final class NexusClient
{
    private readonly Dispatcher $dispatcher;

    /**
     * Fire-and-forget services: while billing is suspended their calls are
     * dropped and return null instead of throwing into the app.
     */
    private const TELEMETRY = [Services::EVENTS, Services::ERRORS, Services::LOGS, Services::TELESCOPE];

    /** DocStore and messaging always run synchronously, even when telemetry goes through a queue. */
    private readonly SyncDispatcher $syncDispatcher;

    private Realtime $realtime;
    private Events $events;
    private Errors $errors;
    private Logs $logs;
    private Sessions $sessions;
    private Flags $flags;
    private Links $links;
    private Surveys $surveys;
    private RemoteConfig $remoteConfig;
    private Push $push;
    private InApp $inApp;
    private LiveActivities $liveActivities;
    private Shield $shield;
    private ?Telescope $telescope = null;
    private ?Messaging $messaging = null;

    /**
     * @param Transport|null  $transport   transport for the default sync dispatcher (ignored if $dispatcher is given)
     * @param Dispatcher|null $dispatcher  a custom dispatcher (e.g. a queued one); defaults to synchronous cURL
     */
    public function __construct(
        private readonly Config $config,
        ?Transport $transport = null,
        ?Dispatcher $dispatcher = null,
    ) {
        $this->syncDispatcher = new SyncDispatcher($config, $transport ?? new CurlTransport());
        $this->dispatcher = $dispatcher ?? $this->syncDispatcher;

        $this->realtime = new Realtime($this);
        $this->events = new Events($this);
        $this->errors = new Errors($this);
        $this->logs = new Logs($this);
        $this->sessions = new Sessions($this);
        $this->flags = new Flags($this);
        $this->links = new Links($this);
        $this->surveys = new Surveys($this);
        $this->remoteConfig = new RemoteConfig($this);
        $this->push = new Push($this);
        $this->inApp = new InApp($this);
        $this->liveActivities = new LiveActivities($this);
        $this->shield = new Shield($this);
    }

    /**
     * Convenience factory using the built-in cURL transport.
     *
     * @param array{base_url?:string,timeout?:float|int,headers?:array<string,string>} $options
     */
    public static function create(string $apiKey, array $options = []): self
    {
        return new self(Config::fromArray($apiKey, $options));
    }

    /**
     * A clone that delivers through a different dispatcher — e.g. a queued one
     * for fire-and-forget telemetry. Result-returning calls (flags, sessions)
     * shouldn't be used on a deferred dispatcher since they can't return.
     */
    public function withDispatcher(Dispatcher $dispatcher): self
    {
        return new self($this->config, null, $dispatcher);
    }

    public function realtime(): Realtime
    {
        return $this->realtime;
    }

    public function events(): Events
    {
        return $this->events;
    }

    public function errors(): Errors
    {
        return $this->errors;
    }

    public function logs(): Logs
    {
        return $this->logs;
    }

    public function sessions(): Sessions
    {
        return $this->sessions;
    }

    public function flags(): Flags
    {
        return $this->flags;
    }

    public function links(): Links
    {
        return $this->links;
    }

    public function surveys(): Surveys
    {
        return $this->surveys;
    }

    public function remoteConfig(): RemoteConfig
    {
        return $this->remoteConfig;
    }

    public function push(): Push
    {
        return $this->push;
    }

    public function inApp(): InApp
    {
        return $this->inApp;
    }

    public function liveActivities(): LiveActivities
    {
        return $this->liveActivities;
    }

    /**
     * Request-journey tracing (Nexus Telescope). The Laravel and Symfony
     * integrations drive it automatically; call it directly anywhere else.
     * Options apply the first time it is created (see {@see Telescope::__construct()}).
     *
     * @param array<string, mixed> $options
     */
    public function telescope(array $options = []): Telescope
    {
        return $this->telescope ??= new Telescope($this, $options);
    }

    /** App & device integrity: verify tokens your apps send. */
    public function shield(): Shield
    {
        return $this->shield;
    }

    /**
     * Nexus DocStore. With a service key (`$serviceKey` or
     * `NEXUS_DOCSTORE_SERVICE_KEY`) security rules are bypassed — server use
     * only; with `$token` (an end user's JWT) rules apply as that user.
     * `->asUser($token)` switches later.
     */
    public function docstore(?string $serviceKey = null, ?string $token = null): DocStore
    {
        $key = $serviceKey ?? (getenv(DocStore::SERVICE_KEY_ENV) ?: null);
        return new DocStore($this->syncDispatcher, fn (): bool => $this->enabled(Services::DOCSTORE), $key, $token);
    }

    /**
     * Messaging — send on WhatsApp, Telegram, SMS and the other channels, read
     * delivery, upload files and run OTP verifications. Always synchronous: the
     * caller needs the message id, and a queue cannot carry an upload.
     */
    public function messaging(): Messaging
    {
        return $this->messaging ??= new Messaging($this->syncDispatcher, fn (): bool => $this->enabled(Services::MESSAGING));
    }

    /**
     * Live Chat — verified identities and the website widget for your users,
     * and (with an API key granted Live Chat server access) sessions,
     * conversations between users, system messages, sign-out and erasure.
     * Always synchronous.
     *
     * @param string|null $identitySecret defaults to the config's, then NEXUS_LIVE_CHAT_IDENTITY_SECRET
     * @param string|null $serverKey      a separate key with Live Chat server access; defaults to the
     *                                    config's, then NEXUS_LIVE_CHAT_SERVER_KEY, else this client's key
     */
    public function liveChat(?string $identitySecret = null, ?string $serverKey = null): LiveChat
    {
        return new LiveChat(
            $this->syncDispatcher,
            fn (): bool => $this->enabled(Services::LIVE_CHAT),
            $identitySecret ?? $this->config->liveChatIdentitySecret ?? (getenv(LiveChat::IDENTITY_SECRET_ENV) ?: null),
            $serverKey ?? $this->config->liveChatServerKey ?? (getenv(LiveChat::SERVER_KEY_ENV) ?: null),
            $this->config->baseUrl,
        );
    }

    /**
     * Push Authentication — approve sign-ins on the user's phone. The API key
     * must be granted Push Authentication server access in the console.
     */
    public function pushAuth(): PushAuth
    {
        return new PushAuth($this->syncDispatcher, fn (): bool => $this->enabled(Services::PUSH_AUTH), $this->config->timeout);
    }

    public function config(): Config
    {
        return $this->config;
    }

    /**
     * Perform an authenticated partner-API request and return the decoded body.
     *
     * @internal used by resource classes
     *
     * @param array<string, mixed>|null $json
     * @param array<string, string>     $headers
     *
     * @return array<mixed>|null
     *
     * @throws ApiException on a non-2xx response
     */
    public function request(string $method, string $path, ?array $json = null, array $headers = []): ?array
    {
        // A switched-off service (NEXUS_<SERVICE>_ENABLED=false) is a no-op:
        // no network, no queued job, no exception — callers get their neutral value.
        $service = Services::forPath($path);
        if ($service !== null && !$this->enabled($service)) {
            return null;
        }

        // Billing suspension (402): once the API has refused, nothing more is
        // sent or queued until the pause ends — see BillingSuspension.
        // Telemetry is dropped quietly; anything else throws, without a request.
        $telemetry = $service !== null && \in_array($service, self::TELEMETRY, true);
        $refused = BillingSuspension::refusal($this->config, $path);
        if ($refused !== null) {
            if ($telemetry) {
                return null;
            }
            throw $refused;
        }

        try {
            return $this->dispatcher->dispatch($method, $path, $json, $headers);
        } catch (BillingSuspendedException $e) {
            if ($telemetry) {
                return null;
            }
            throw $e;
        }
    }

    /**
     * Whether a product is switched on (see {@see Services}) — e.g. to skip
     * building an expensive payload: `if ($nexus->enabled(Services::PUSH)) …`.
     */
    public function enabled(string $service): bool
    {
        return $this->config->services()->enabled($service);
    }
}
