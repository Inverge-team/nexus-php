<?php

declare(strict_types=1);

namespace Inverge\Nexus\Laravel\LiveChat;

use Illuminate\Contracts\Auth\Authenticatable;
use Illuminate\Contracts\Foundation\Application;
use Inverge\Nexus\LiveChat\LiveChat;

/**
 * The website widget for Blade — `@nexusLiveChat` before `</body>`:
 *
 *     @nexusLiveChat
 *     @nexusLiveChat(['locale' => 'ar', 'attributes' => ['plan' => $team->plan]])
 *     @nexusLiveChat(['widget' => 'lcw_…', 'identity' => false])   // another widget, always anonymous
 *
 * The signed-in user (`auth()->user()`) chats as themselves when the identity
 * secret is set — `userId` = `user_id_prefix` + their auth identifier, with
 * their `name` and `email`. Change the mapping once, e.g. in a service provider:
 *
 *     LiveChatWidget::identifyUsing(fn (User $u) => [
 *         'userId' => "client:{$u->id}", 'name' => $u->full_name, 'phone' => $u->phone_number,
 *     ]);
 *
 * Return null from the callback to keep that user anonymous.
 */
final class LiveChatWidget
{
    /** @var (\Closure(Authenticatable): (array<string, string|null>|null))|null */
    private static ?\Closure $identify = null;

    public function __construct(private readonly Application $app, private readonly LiveChat $chat)
    {
    }

    /** @param callable(Authenticatable): (array<string, string|null>|null) $callback */
    public static function identifyUsing(?callable $callback): void
    {
        self::$identify = $callback === null ? null : \Closure::fromCallable($callback);
    }

    /**
     * The embed code, or '' when no widget key is configured.
     *
     * @param array{widget?: string, identity?: bool|array<string, string|null>, locale?: string|null, attributes?: array<string, scalar|null>, hidden?: bool} $options
     */
    public function render(array $options = []): string
    {
        $config = (array) ($this->app['config']['nexus.live_chat'] ?? []);
        $widget = (string) ($options['widget'] ?? $config['widget_key'] ?? '');
        if ($widget === '') {
            return '';
        }

        return $this->chat->widgetScript(
            $widget,
            identity: $this->identity($options['identity'] ?? true, $config),
            locale: array_key_exists('locale', $options) ? $options['locale'] : str_replace('_', '-', (string) $this->app->getLocale()),
            attributes: $options['attributes'] ?? null,
            hidden: (bool) ($options['hidden'] ?? false),
        );
    }

    /**
     * @param bool|array<string, string|null> $option
     * @param array<string, mixed>            $config
     *
     * @return array<string, string>|null
     */
    private function identity(bool|array $option, array $config): ?array
    {
        if ($option === false || trim((string) ($config['identity_secret'] ?? '')) === '') {
            return null;
        }
        $fields = is_array($option) ? $option : $this->fromAuth((string) ($config['user_id_prefix'] ?? ''));
        $userId = $fields['userId'] ?? null;
        if (!is_string($userId) || $userId === '') {
            return null;
        }

        return $this->chat->identity(
            $userId,
            name: $fields['name'] ?? null,
            email: $fields['email'] ?? null,
            phone: $fields['phone'] ?? null,
            avatarUrl: $fields['avatarUrl'] ?? null,
        );
    }

    /** @return array<string, string|null>|null */
    private function fromAuth(string $prefix): ?array
    {
        if (!$this->app->bound('auth')) {
            return null;
        }
        $user = $this->app->make('auth')->user();
        if (!$user instanceof Authenticatable) {
            return null;
        }
        if (self::$identify !== null) {
            return (self::$identify)($user);
        }
        // Property access works for Eloquent models (magic attributes) and plain user objects alike.
        $name = $user->name ?? null;
        $email = $user->email ?? null;

        return [
            'userId' => $prefix . (string) $user->getAuthIdentifier(),
            'name' => is_string($name) ? $name : null,
            'email' => is_string($email) ? $email : null,
        ];
    }
}
