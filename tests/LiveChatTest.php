<?php

declare(strict_types=1);

namespace Inverge\Nexus\Tests;

use Inverge\Nexus\Config;
use Inverge\Nexus\Contracts\Transport;
use Inverge\Nexus\Exception\ApiException;
use Inverge\Nexus\Exception\NexusException;
use Inverge\Nexus\Http\ApiResponse;
use Inverge\Nexus\LiveChat\LiveChat;
use Inverge\Nexus\LiveChat\Webhook;
use Inverge\Nexus\NexusClient;
use Inverge\Nexus\Services;
use Inverge\Nexus\Tests\Support\FakeTransport;
use PHPUnit\Framework\TestCase;

final class LiveChatTest extends TestCase
{
    private const BASE = 'https://api.example.test/partner/livechat/server';

    private function chat(Transport $t, ?string $secret = 's3cret', ?string $serverKey = null, array $options = []): LiveChat
    {
        $client = new NexusClient(Config::fromArray('nxs_test', ['base_url' => 'https://api.example.test'] + $options), $t);

        return $client->liveChat($secret, $serverKey);
    }

    private static function wire(?array $json): string
    {
        return (string) json_encode($json, JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE);
    }

    // ── identity ────────────────────────────────────────────────────────────

    public function testUserHashMatchesTheServer(): void
    {
        // The same vector the Nexus backend computes (HMAC-SHA256 hex).
        $this->assertSame('54a8d0ea0edc9a32c29975c61fda1dbcf65ea76911f7bcfae2b27602fe3dcefb', $this->chat(new FakeTransport())->userHash('client:7'));
    }

    public function testIdentityCarriesTheProfileAndLeavesOutUnsetFields(): void
    {
        $id = $this->chat(new FakeTransport())->identity('client:7', name: 'Ada', email: 'ada@example.com');
        $this->assertSame(['userId' => 'client:7', 'userHash' => hash_hmac('sha256', 'client:7', 's3cret'), 'name' => 'Ada', 'email' => 'ada@example.com'], $id);
    }

    public function testUserHashWithoutASecretExplainsWhereToGetIt(): void
    {
        $this->expectException(\LogicException::class);
        $this->expectExceptionMessage('NEXUS_LIVE_CHAT_IDENTITY_SECRET');
        $this->chat(new FakeTransport(), secret: null)->userHash('u_1');
    }

    public function testUserHashRejectsAnEmptyOrTooLongId(): void
    {
        $this->expectException(\InvalidArgumentException::class);
        $this->chat(new FakeTransport())->userHash(str_repeat('x', 129));
    }

    // ── widget ──────────────────────────────────────────────────────────────

    public function testAnonymousWidgetIsJustTheScript(): void
    {
        $html = $this->chat(new FakeTransport())->widgetScript('lcw_abcdefghij0123456789');
        $this->assertSame('<script src="https://api.example.test/lc/widget.js" data-widget="lcw_abcdefghij0123456789" async></script>', $html);
    }

    public function testWidgetSettingsCannotBreakOutOfTheScriptElement(): void
    {
        $chat = $this->chat(new FakeTransport());
        $html = $chat->widgetScript(
            'lcw_abcdefghij0123456789',
            identity: $chat->identity('u_1', name: '</script><script>alert(1)</script>'),
            locale: 'ar',
            attributes: ['plan' => "pro' \"x\" & <b>"],
        );
        $this->assertStringNotContainsString('</script><script>alert', $html);
        $this->assertStringNotContainsString('<b>', $html);
        $this->assertSame(2, substr_count($html, '</script>'));
        // Still valid JSON the loader reads back exactly.
        preg_match('/window\.NexusChatSettings = (.*);<\/script>/', $html, $m);
        $settings = json_decode($m[1], true);
        $this->assertSame('</script><script>alert(1)</script>', $settings['identity']['name']);
        $this->assertSame('ar', $settings['locale']);
        $this->assertSame("pro' \"x\" & <b>", $settings['attributes']['plan']);
    }

    public function testWidgetRejectsSomethingThatIsNotAWidgetKey(): void
    {
        $this->expectException(\InvalidArgumentException::class);
        $this->chat(new FakeTransport())->widgetScript('nxs_abc"><script>');
    }

    // ── server access ───────────────────────────────────────────────────────

    public function testSessionMintsATokenForTheUser(): void
    {
        $t = new FakeTransport(new ApiResponse(200, '{"token":"lcs_x.y","expiresAt":"2027-01-01T00:00:00.000Z","user":{"id":"lcu_1"}}'));
        $out = $this->chat($t)->session('client:7', name: 'Ada', avatarUrl: 'https://cdn.example/a.png');
        $this->assertSame('lcs_x.y', $out['token']);
        $req = $t->lastRequest();
        $this->assertSame(['POST', self::BASE . '/sessions'], [$req['method'], $req['url']]);
        $this->assertSame('{"userId":"client:7","name":"Ada","avatarUrl":"https://cdn.example/a.png"}', self::wire($req['json']));
    }

    public function testCreateThreadNormalisesMembersAndKeepsEmptyMetadataAnObject(): void
    {
        $t = new FakeTransport(new ApiResponse(200, '{"id":"lct_1","kind":"group"}'));
        $out = $this->chat($t)->createThread('group', ['client:7', ['user_id' => 'pilot:3', 'name' => 'Sam', 'avatar_url' => 'https://cdn.example/s.png']],
            externalRef: 'order:91', subject: 'Order #91', metadata: []);
        $this->assertSame('lct_1', $out['id']);
        $req = $t->lastRequest();
        $this->assertSame(['POST', self::BASE . '/threads'], [$req['method'], $req['url']]);
        $this->assertSame(
            '{"kind":"group","members":[{"userId":"client:7"},{"userId":"pilot:3","name":"Sam","avatarUrl":"https://cdn.example/s.png"}],"externalRef":"order:91","subject":"Order #91","metadata":{}}',
            self::wire($req['json']),
        );
    }

    public function testDirectIsATwoPersonThread(): void
    {
        $t = new FakeTransport();
        $this->chat($t)->direct('u_1', 'u_2');
        $this->assertSame('{"kind":"direct","members":[{"userId":"u_1"},{"userId":"u_2"}]}', self::wire($t->lastRequest()['json']));
    }

    public function testCreateThreadRejectsAnUnknownKindAndAMemberWithoutAnId(): void
    {
        try {
            $this->chat(new FakeTransport())->createThread('support', ['a', 'b']);
            $this->fail('support kind accepted');
        } catch (\InvalidArgumentException) {
        }
        $this->expectException(\InvalidArgumentException::class);
        $this->chat(new FakeTransport())->createThread('group', ['a', ['name' => 'no id']]);
    }

    public function testReadsAThreadAndItsEventsWithEscapedIds(): void
    {
        $t = new FakeTransport(new ApiResponse(200, '{"id":"lct_1"}'), new ApiResponse(200, '{"seq":9,"events":[],"hasMore":false}'));
        $chat = $this->chat($t);
        $chat->thread('lct_1');
        $this->assertSame(['GET', self::BASE . '/threads/lct_1'], [$t->lastRequest()['method'], $t->lastRequest()['url']]);
        $out = $chat->events('lct/../x', after: 4, limit: 20);
        $this->assertSame(9, $out['seq']);
        $this->assertSame(self::BASE . '/threads/lct%2F..%2Fx/events?after=4&limit=20', $t->lastRequest()['url']);
        $this->assertNull($t->lastRequest()['json']);
    }

    public function testMembersAreAddedAndRemoved(): void
    {
        $t = new FakeTransport(new ApiResponse(200, '{"id":"lct_1"}'), new ApiResponse(200, '{"ok":true}'));
        $chat = $this->chat($t);
        $chat->addMember('lct_1', ['userId' => 'pilot:4', 'name' => 'Lee']);
        $this->assertSame(['POST', self::BASE . '/threads/lct_1/members'], [$t->lastRequest()['method'], $t->lastRequest()['url']]);
        $this->assertSame('{"userId":"pilot:4","name":"Lee"}', self::wire($t->lastRequest()['json']));
        $this->assertTrue($chat->removeMember('lct_1', 'pilot:3'));
        $this->assertSame(['DELETE', self::BASE . '/threads/lct_1/members/pilot%3A3'], [$t->lastRequest()['method'], $t->lastRequest()['url']]);
    }

    public function testPostAlwaysCarriesAClientIdSoARetryIsNeverDuplicated(): void
    {
        $t = new FakeTransport(new ApiResponse(201, '{"id":"lce_1","seq":5}'), new ApiResponse(201, '{"id":"lce_2"}'));
        $chat = $this->chat($t);
        $chat->post('lct_1', 'Your order is on its way', data: ['link' => 'app://orders/91']);
        $json = $t->lastRequest()['json'];
        $this->assertSame(self::BASE . '/threads/lct_1/messages', $t->lastRequest()['url']);
        $this->assertMatchesRegularExpression('/^srv_[0-9a-f]{32}$/', $json['clientId']);
        $this->assertSame('{"link":"app://orders/91"}', self::wire((array) $json['data']));
        $chat->post('lct_1', 'On my way', clientId: 'eta-91', asUserId: 'pilot:3');
        $this->assertSame('{"text":"On my way","clientId":"eta-91","asUserId":"pilot:3"}', self::wire($t->lastRequest()['json']));
    }

    public function testLogoutAndErase(): void
    {
        $t = new FakeTransport(new ApiResponse(200, '{"ok":true}'), new ApiResponse(200, '{"ok":true}'));
        $chat = $this->chat($t);
        $this->assertTrue($chat->logout('client:7'));
        $this->assertSame(['POST', self::BASE . '/users/client%3A7/logout'], [$t->lastRequest()['method'], $t->lastRequest()['url']]);
        $this->assertTrue($chat->erase('client:7'));
        $this->assertSame(['DELETE', self::BASE . '/users/client%3A7'], [$t->lastRequest()['method'], $t->lastRequest()['url']]);
    }

    public function testASeparateServerKeyIsSentInsteadOfTheClientKey(): void
    {
        $t = new FakeTransport();
        $this->chat($t, serverKey: 'nxs_server')->thread('lct_1');
        $this->assertSame('nxs_server', $t->lastRequest()['headers']['x-api-key']);
        $t2 = new FakeTransport();
        $this->chat($t2)->thread('lct_1');
        $this->assertSame('nxs_test', $t2->lastRequest()['headers']['x-api-key']);
    }

    public function testApiErrorsSurfaceAsApiException(): void
    {
        $t = new FakeTransport(new ApiResponse(404, '{"error":{"code":"not_found","message":"Conversation not found."}}'));
        try {
            $this->chat($t)->thread('lct_nope');
            $this->fail('no exception');
        } catch (ApiException $e) {
            $this->assertSame(404, $e->status);
        }
    }

    public function testSwitchedOffMakesNoRequestAndReturnsNull(): void
    {
        $t = new FakeTransport();
        $chat = $this->chat($t, options: ['services' => [Services::LIVE_CHAT => false]]);
        $this->assertNull($chat->session('u_1'));
        $this->assertNull($chat->createThread('direct', ['a', 'b']));
        $this->assertFalse($chat->erase('u_1'));
        $this->assertSame([], $t->requests);
        // Identity still works: it is local and the widget may be gated elsewhere.
        $this->assertSame(64, strlen($chat->userHash('u_1')));
        $this->assertSame(Services::LIVE_CHAT, Services::forPath('/partner/livechat/server/threads'));
    }

    // ── webhooks ────────────────────────────────────────────────────────────

    /** @return array{0: string, 1: array<string, string>} */
    private static function signed(string $body, string $secret = 'whsec_test', ?int $ts = null, string $nonce = 'n0nce'): array
    {
        $ts ??= time();

        return [$body, ['X-Nexus-Signature' => hash_hmac('sha256', "{$ts}.{$nonce}.{$body}", $secret), 'X-Nexus-Timestamp' => (string) $ts, 'X-Nexus-Nonce' => $nonce]];
    }

    public function testWebhookVerifiesAndReturnsThePayload(): void
    {
        [$body, $headers] = self::signed('{"id":"evt_1","type":"livechat.message","channel":"livechat","data":{"message_id":"lct_1"}}');
        $event = LiveChat::verifyWebhook($body, $headers, 'whsec_test');
        $this->assertSame('livechat.message', $event['type']);
        $this->assertContains($event['type'], Webhook::EVENTS);
    }

    public function testWebhookRejectsATamperedBodyAWrongSecretAndAStaleTimestamp(): void
    {
        [$body, $headers] = self::signed('{"type":"livechat.message"}');
        foreach ([
            fn () => Webhook::verify('{"type":"livechat.rated"}', $headers, 'whsec_test'),
            fn () => Webhook::verify($body, $headers, 'whsec_other'),
            fn () => Webhook::verify(...[...self::signed($body, ts: time() - 301), 'whsec_test']),
            fn () => Webhook::verify($body, [], 'whsec_test'),
            fn () => Webhook::verify($body, $headers, ''),
        ] as $i => $attempt) {
            try {
                $attempt();
                $this->fail("attempt {$i} accepted");
            } catch (NexusException) {
                $this->addToAssertionCount(1);
            }
        }
    }

    public function testWebhookRejectsAReplayedNonce(): void
    {
        $seen = [];
        $check = static function (string $nonce) use (&$seen): bool {
            $was = isset($seen[$nonce]);
            $seen[$nonce] = true;

            return $was;
        };
        [$body, $headers] = self::signed('{"type":"livechat.rated"}');
        Webhook::verify($body, $headers, 'whsec_test', seenNonce: $check);
        $this->expectException(NexusException::class);
        $this->expectExceptionMessage('replay');
        Webhook::verify($body, $headers, 'whsec_test', seenNonce: $check);
    }
}
