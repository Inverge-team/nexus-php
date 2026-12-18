<?php

declare(strict_types=1);

namespace Inverge\Nexus\LiveChat;

use Inverge\Nexus\Exception\NexusException;

/**
 * Verify a Live Chat webhook (they come from your Messaging webhook endpoints,
 * like every channel's events). Signature = HMAC-SHA256 (hex) of
 * "{timestamp}.{nonce}.{rawBody}" with the endpoint's `whsec_…` secret, in
 * `x-nexus-signature` + `x-nexus-timestamp` + `x-nexus-nonce`.
 *
 *     $event = Webhook::verify(file_get_contents('php://input'), getallheaders(), $secret);
 *     match ($event['type']) {
 *         'livechat.message' => …,         // a message between your users
 *         'livechat.thread_created' => …,
 *         'livechat.rated', 'livechat.chat_ended', 'livechat.user_blocked' => …,
 *         'message.received' => …,         // a visitor wrote to your team (channel "livechat")
 *         default => null,
 *     };
 *
 * The payload: `['id' => 'evt_…', 'type' => …, 'channel' => 'livechat',
 * 'created_at' => …, 'data' => [...]]`. Deliveries are at-least-once: dedupe
 * on `id`.
 */
final class Webhook
{
    /** Event types Live Chat sends besides the generic `message.*` ones. */
    public const EVENTS = ['livechat.message', 'livechat.thread_created', 'livechat.rated', 'livechat.chat_ended', 'livechat.user_blocked'];

    /**
     * @param array<string, string|list<string>> $headers   request headers (any case)
     * @param (callable(string): bool)|null      $seenNonce return true if this nonce was already used — rejects a replay
     *
     * @return array<string, mixed>
     *
     * @throws NexusException when the signature, timestamp or nonce fails
     */
    public static function verify(string $rawBody, array $headers, string $secret, int $tolerance = 300, ?callable $seenNonce = null, ?int $now = null): array
    {
        if ($secret === '') {
            throw new NexusException('Live Chat webhook: no signing secret configured');
        }
        $h = [];
        foreach ($headers as $k => $v) {
            $h[strtolower((string) $k)] = is_array($v) ? (string) ($v[0] ?? '') : (string) $v;
        }
        $sig = $h['x-nexus-signature'] ?? '';
        $ts = $h['x-nexus-timestamp'] ?? '';
        $nonce = $h['x-nexus-nonce'] ?? '';
        if ($sig === '' || $ts === '' || $nonce === '') {
            throw new NexusException('Live Chat webhook: missing x-nexus-signature / x-nexus-timestamp / x-nexus-nonce');
        }
        if (!ctype_digit($ts) || abs(($now ?? time()) - (int) $ts) > $tolerance) {
            throw new NexusException("Live Chat webhook: timestamp outside the {$tolerance}s tolerance");
        }
        $expected = hash_hmac('sha256', "{$ts}.{$nonce}.{$rawBody}", $secret);
        if (!hash_equals($expected, strtolower($sig))) {
            throw new NexusException('Live Chat webhook: signature mismatch');
        }
        if ($seenNonce !== null && $seenNonce($nonce)) {
            throw new NexusException('Live Chat webhook: nonce already used (replay)');
        }
        $payload = json_decode($rawBody, true, 512, JSON_THROW_ON_ERROR);

        return is_array($payload) ? $payload : [];
    }
}
