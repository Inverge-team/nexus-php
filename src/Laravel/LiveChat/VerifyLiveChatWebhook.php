<?php

declare(strict_types=1);

namespace Inverge\Nexus\Laravel\LiveChat;

use Closure;
use Illuminate\Contracts\Foundation\Application;
use Illuminate\Http\Request;
use Inverge\Nexus\Exception\NexusException;
use Inverge\Nexus\LiveChat\Webhook;
use Symfony\Component\HttpFoundation\Response;

/**
 * Route middleware for the endpoint that receives Live Chat webhooks.
 * Registered as `nexus.livechat.webhook`:
 *
 *     Route::post('/webhooks/nexus', NexusWebhookController::class)
 *         ->middleware('nexus.livechat.webhook')
 *         ->withoutMiddleware(\Illuminate\Foundation\Http\Middleware\VerifyCsrfToken::class);
 *
 * It checks the signature with `nexus.live_chat.webhook_secret`, refuses a
 * stale timestamp and a replayed nonce (remembered in the cache), and hands
 * the controller the verified event as `$request->attributes->get('nexus.webhook')`.
 * Anything that fails verification gets a 401 and never reaches the controller.
 */
final class VerifyLiveChatWebhook
{
    private const TOLERANCE = 300;

    public function __construct(private readonly Application $app)
    {
    }

    public function handle(Request $request, Closure $next): Response
    {
        $secret = (string) ($this->app['config']['nexus.live_chat.webhook_secret'] ?? '');
        $cache = $this->app->bound('cache') ? $this->app->make('cache')->store() : null;

        try {
            $event = Webhook::verify(
                $request->getContent(),
                $request->headers->all(),
                $secret,
                self::TOLERANCE,
                // add() is atomic: only the first delivery of a nonce gets through.
                $cache === null ? null : static fn (string $nonce): bool => !$cache->add('nexus:webhook-nonce:' . hash('sha256', $nonce), 1, self::TOLERANCE * 2),
            );
        } catch (NexusException|\JsonException $e) {
            if ($this->app->bound('log')) {
                $this->app->make('log')->warning('Nexus Live Chat webhook rejected: ' . $e->getMessage());
            }

            return response()->json(['error' => ['code' => 'invalid_signature']], 401);
        }

        $request->attributes->set('nexus.webhook', $event);

        return $next($request);
    }
}
