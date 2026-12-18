<?php

declare(strict_types=1);

namespace Inverge\Nexus\LiveChat;

use Inverge\Nexus\Http\SyncDispatcher;

/**
 * Live Chat — support chat with your team, and conversations between your users.
 *
 * ```php
 * $chat = $nexus->liveChat();
 *
 * // Website or app: prove who the signed-in user is (needs the identity secret).
 * $identity = $chat->identity('user_42', name: 'Ada', email: 'ada@example.com');
 * echo $chat->widgetScript('lcw_…', identity: $identity);
 *
 * // Your server: a conversation between two of your users, and a session for each.
 * $thread  = $chat->createThread('group', ['client:7', 'pilot:3'], externalRef: 'order:91', subject: 'Order #91');
 * $session = $chat->session('client:7', name: 'Ada');   // hand $session['token'] to the app
 * $chat->post($thread['id'], 'Your order is on its way');
 * ```
 *
 * Two ways to say who a user is:
 *
 *  - **Identity verification** — {@see identity()} / {@see userHash()} sign the
 *    user id with the identity secret (Live Chat → Security & apps). The browser
 *    or app passes it to the chat; the secret never leaves your server.
 *  - **Server access** — {@see session()} mints a session token directly. This
 *    and every conversation call need an API key with the "Live Chat — server
 *    access" grant. Server keys only: a key with this grant can read and write
 *    any user's chats.
 *
 * Failures throw {@see \Inverge\Nexus\Exception\ApiException} (`errorCode` says
 * why, e.g. `not_found`, `validation_failed`, `billing_suspended`). When Live
 * Chat is switched off (`NEXUS_LIVE_CHAT_ENABLED=false`) every call returns null.
 */
final class LiveChat
{
    private const BASE = '/partner/livechat/server';

    /** The environment variables {@see \Inverge\Nexus\NexusClient::liveChat()} reads. */
    public const IDENTITY_SECRET_ENV = 'NEXUS_LIVE_CHAT_IDENTITY_SECRET';
    public const SERVER_KEY_ENV = 'NEXUS_LIVE_CHAT_SERVER_KEY';

    /**
     * @param string|null $identitySecret signs user ids (Live Chat → Security & apps)
     * @param string|null $serverKey      an API key with Live Chat server access, when it isn't the client's own key
     * @param string      $baseUrl        where the widget script is served from
     */
    public function __construct(
        private readonly SyncDispatcher $dispatcher,
        private readonly \Closure $enabled,
        private readonly ?string $identitySecret = null,
        private readonly ?string $serverKey = null,
        private readonly string $baseUrl = 'https://services.inverge.net',
    ) {
    }

    // ── identity verification ───────────────────────────────────────────────

    /**
     * The proof that `$userId` is who your server says: hex HMAC-SHA256 of the
     * user id with the identity secret. Use the same id everywhere the user
     * chats (website, apps, server) so it is one chat user.
     *
     * @throws \LogicException when no identity secret is configured
     */
    public function userHash(string $userId): string
    {
        if ($userId === '' || strlen($userId) > 128) {
            throw new \InvalidArgumentException('userId must be 1–128 characters.');
        }
        if ($this->identitySecret === null || $this->identitySecret === '') {
            throw new \LogicException(
                'Live Chat identity secret missing. Create it under Live Chat → Security & apps and set ' . self::IDENTITY_SECRET_ENV . '.',
            );
        }

        return hash_hmac('sha256', $userId, $this->identitySecret);
    }

    /**
     * A verified identity for the website widget or an app SDK:
     * `['userId' => …, 'userHash' => …, 'name' => …, …]` (unset fields left out).
     *
     * @return array{userId: string, userHash: string, name?: string, email?: string, phone?: string, avatarUrl?: string}
     */
    public function identity(
        string $userId,
        ?string $name = null,
        ?string $email = null,
        ?string $phone = null,
        ?string $avatarUrl = null,
    ): array {
        /** @var array{userId: string, userHash: string, name?: string, email?: string, phone?: string, avatarUrl?: string} */
        return self::compact([
            'userId' => $userId,
            'userHash' => $this->userHash($userId),
            'name' => $name,
            'email' => $email,
            'phone' => $phone,
            'avatarUrl' => $avatarUrl,
        ]);
    }

    /**
     * The website widget's embed code — put it before `</body>`. With
     * `$identity` (from {@see identity()}) the visitor is signed in; without it
     * they chat anonymously. Every value is escaped for the page.
     *
     * @param array<string, mixed>|null        $identity   from {@see identity()}
     * @param array<string, scalar|null>|null  $attributes shown to your agents (plan, order count, …)
     */
    public function widgetScript(
        string $widgetKey,
        ?array $identity = null,
        ?string $locale = null,
        ?array $attributes = null,
        bool $hidden = false,
    ): string {
        if (!preg_match('/^lcw_[0-9a-z]{20}$/', $widgetKey)) {
            throw new \InvalidArgumentException('That is not a Live Chat widget key (lcw_ followed by 20 letters and digits).');
        }
        $settings = self::compact([
            'identity' => $identity === null ? null : (object) $identity,
            'locale' => $locale,
            'attributes' => $attributes === null ? null : (object) $attributes,
            'hidden' => $hidden ? true : null,
        ]);
        $src = htmlspecialchars(rtrim($this->baseUrl, '/') . '/lc/widget.js', ENT_QUOTES);
        $key = htmlspecialchars($widgetKey, ENT_QUOTES);
        $html = '';
        if ($settings !== []) {
            // JSON_HEX_* so no value can close the <script> element or break out of it.
            $json = json_encode((object) $settings, JSON_HEX_TAG | JSON_HEX_AMP | JSON_HEX_APOS | JSON_HEX_QUOT | JSON_UNESCAPED_UNICODE | JSON_THROW_ON_ERROR);
            $html .= "<script>window.NexusChatSettings = {$json};</script>\n";
        }

        return $html . "<script src=\"{$src}\" data-widget=\"{$key}\" async></script>";
    }

    // ── server access ───────────────────────────────────────────────────────

    /**
     * A chat session for a user your server vouches for (no userHash needed).
     * Give `token` to the app — e.g. as a ticket for the Flutter SDK's chat
     * screen. Returns `['token', 'expiresAt', 'user']`.
     *
     * @return array<string, mixed>|null
     */
    public function session(
        string $userId,
        ?string $name = null,
        ?string $email = null,
        ?string $phone = null,
        ?string $avatarUrl = null,
    ): ?array {
        return $this->call('POST', '/sessions', self::member(compact('userId', 'name', 'email', 'phone', 'avatarUrl')));
    }

    /**
     * Create a conversation between your users. A `direct` one has exactly two
     * members; a `group` 2–50. With `$externalRef` (your own id, e.g.
     * `order:91`) creating it again returns the same conversation, so it is safe
     * to call every time; the members are added if missing.
     *
     * @param 'direct'|'group'                                 $kind
     * @param list<string|array<string, string|null>>          $members user ids, or ['userId' => …, 'name' => …, 'email' => …, 'phone' => …, 'avatarUrl' => …]
     * @param array<string, scalar|null>|null                  $metadata a flat object (≤ 50 keys), echoed on reads and webhooks
     *
     * @return array<string, mixed>|null the conversation: id, kind, externalRef, subject, status, seq, lastMessageAt, members, metadata
     */
    public function createThread(
        string $kind,
        array $members,
        ?string $externalRef = null,
        ?string $subject = null,
        ?array $metadata = null,
    ): ?array {
        if ($kind !== 'direct' && $kind !== 'group') {
            throw new \InvalidArgumentException("kind must be 'direct' or 'group'.");
        }

        return $this->call('POST', '/threads', self::compact([
            'kind' => $kind,
            'members' => array_map(static fn (string|array $m): array => self::member($m), array_values($members)),
            'externalRef' => $externalRef,
            'subject' => $subject,
            'metadata' => $metadata === null ? null : (object) $metadata,
        ]));
    }

    /**
     * A conversation with exactly these two users (the same one every time).
     *
     * @param string|array<string, string|null> $a
     * @param string|array<string, string|null> $b
     *
     * @return array<string, mixed>|null
     */
    public function direct(string|array $a, string|array $b, ?string $externalRef = null, ?string $subject = null): ?array
    {
        return $this->createThread('direct', [$a, $b], $externalRef, $subject);
    }

    /**
     * A conversation by id (`lct_…`).
     *
     * @return array<string, mixed>|null
     */
    public function thread(string $threadId): ?array
    {
        return $this->call('GET', '/threads/' . self::id($threadId));
    }

    /**
     * A conversation's events in order — messages, edits, members joining and
     * leaving, ratings. Each has a gap-free `seq`: pass the last one you saw as
     * `$after` to get only what's new, or `$before` to page back through history.
     * Returns `['seq' => latest, 'events' => […], 'hasMore' => bool]`.
     *
     * @return array<string, mixed>|null
     */
    public function events(string $threadId, ?int $after = null, ?int $before = null, ?int $limit = null): ?array
    {
        $query = http_build_query(self::compact(['after' => $after, 'before' => $before, 'limit' => $limit]));

        return $this->call('GET', '/threads/' . self::id($threadId) . '/events' . ($query === '' ? '' : '?' . $query));
    }

    /**
     * Add someone to a group conversation (they see its history).
     *
     * @param string|array<string, string|null> $member
     *
     * @return array<string, mixed>|null the conversation
     */
    public function addMember(string $threadId, string|array $member): ?array
    {
        return $this->call('POST', '/threads/' . self::id($threadId) . '/members', self::member($member));
    }

    /** Remove someone from a conversation (e.g. the order was reassigned). */
    public function removeMember(string $threadId, string $userId): bool
    {
        return ($this->call('DELETE', '/threads/' . self::id($threadId) . '/members/' . rawurlencode($userId))['ok'] ?? false) === true;
    }

    /**
     * Post a message to a direct or group conversation: from your system
     * ("Your order is on its way"), or on behalf of a member with `$asUserId`.
     * `$clientId` makes a retry safe — the same id is never posted twice; pass
     * your own (e.g. `shipped-91`) when you may retry across requests.
     * Support conversations are answered from the Agents Workspace.
     *
     * @param array<string, scalar|null>|null $data a flat object your app reads (e.g. a deep link)
     *
     * @return array<string, mixed>|null the stored event
     */
    public function post(string $threadId, string $text, ?string $clientId = null, ?string $asUserId = null, ?array $data = null): ?array
    {
        if ($text === '') {
            throw new \InvalidArgumentException('post() needs text.');
        }

        return $this->call('POST', '/threads/' . self::id($threadId) . '/messages', self::compact([
            'text' => $text,
            'clientId' => $clientId ?? 'srv_' . bin2hex(random_bytes(16)),
            'asUserId' => $asUserId,
            'data' => $data === null ? null : (object) $data,
        ]));
    }

    /** Sign a user out of chat on every device (their sessions stop working). */
    public function logout(string $userId): bool
    {
        return ($this->call('POST', '/users/' . rawurlencode($userId) . '/logout')['ok'] ?? false) === true;
    }

    /**
     * Erase a user's chat data — their messages, files and profile (a privacy /
     * deletion request). Irreversible.
     */
    public function erase(string $userId): bool
    {
        return ($this->call('DELETE', '/users/' . rawurlencode($userId))['ok'] ?? false) === true;
    }

    // ── webhooks ────────────────────────────────────────────────────────────

    /**
     * Verify a Live Chat webhook and return its payload — see {@see Webhook}.
     *
     * @param array<string, string|list<string>> $headers
     * @param (callable(string): bool)|null      $seenNonce
     *
     * @return array<string, mixed>
     */
    public static function verifyWebhook(string $rawBody, array $headers, string $secret, int $tolerance = 300, ?callable $seenNonce = null): array
    {
        return Webhook::verify($rawBody, $headers, $secret, $tolerance, $seenNonce);
    }

    // ── internals ───────────────────────────────────────────────────────────

    /**
     * @param array<string, mixed>|null $json
     *
     * @return array<string, mixed>|null
     */
    private function call(string $method, string $path, ?array $json = null): ?array
    {
        if (!($this->enabled)()) {
            return null;
        }
        $headers = $this->serverKey !== null && $this->serverKey !== '' ? ['x-api-key' => $this->serverKey] : [];

        return $this->dispatcher->dispatch($method, self::BASE . $path, $json, $headers);
    }

    /**
     * @param string|array<string, string|null> $member
     *
     * @return array<string, string>
     */
    private static function member(string|array $member): array
    {
        $m = is_string($member) ? ['userId' => $member] : $member;
        $userId = $m['userId'] ?? $m['user_id'] ?? null;
        if (!is_string($userId) || $userId === '' || strlen($userId) > 128) {
            throw new \InvalidArgumentException('Every member needs a userId of 1–128 characters.');
        }

        /** @var array<string, string> */
        return self::compact([
            'userId' => $userId,
            'name' => $m['name'] ?? null,
            'email' => $m['email'] ?? null,
            'phone' => $m['phone'] ?? null,
            'avatarUrl' => $m['avatarUrl'] ?? $m['avatar_url'] ?? null,
        ]);
    }

    private static function id(string $threadId): string
    {
        if ($threadId === '') {
            throw new \InvalidArgumentException('A conversation id is required.');
        }

        return rawurlencode($threadId);
    }

    /**
     * Drop nulls and empty strings — the API rejects explicit nulls.
     *
     * @param array<string, mixed> $data
     *
     * @return array<string, mixed>
     */
    private static function compact(array $data): array
    {
        return array_filter($data, static fn ($v): bool => $v !== null && $v !== '');
    }
}
