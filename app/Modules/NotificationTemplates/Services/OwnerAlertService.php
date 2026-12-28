<?php

namespace App\Modules\NotificationTemplates\Services;

use App\Models\User;
use App\Modules\NotificationTemplates\Models\AlertPreference;
use App\Modules\NotificationTemplates\Notifications\BrowserAlert;
use App\Modules\NotificationTemplates\Notifications\MobileAlert;
use App\Modules\SystemNotifications\Models\SystemNotification;
use App\Modules\SystemNotifications\Services\SystemNotificationService;
use Illuminate\Support\Carbon;
use Illuminate\Support\Collection;

/**
 * Store alerts for the owner's team. Each person chooses, per kind of alert, whether they get it,
 * and whether it also makes a sound, vibrates or is pushed to their phone and browsers.
 */
class OwnerAlertService
{
    public const CHANNELS = ['on', 'sound', 'vibrate', 'push'];

    /** Defaults, in the order of CHANNELS. */
    public const DEFAULTS = [
        'message' => [true, true, true, true],
        'call' => [true, true, true, true],
        'vip_online' => [true, true, true, true],
        'checkout_stuck' => [true, true, true, true],
        'cart' => [true, false, false, false],
        'cart_left' => [true, false, false, true],
        'customer_back' => [true, false, false, false],
        // A busy advertising day brings hundreds of these.
        'visitor_new' => [false, false, false, false],
        'order' => [true, true, true, true],
        'payment' => [true, true, true, true],
        'follow_up' => [true, false, false, true],
        'stock' => [true, false, false, true],
    ];

    public function __construct(protected SystemNotificationService $notifications) {}

    /**
     * @return array<string, array{label: string, hint: string, icon: string}>
     */
    public function types(): array
    {
        return [
            'message' => ['label' => __('New message'), 'hint' => __('A customer writes in Live Chat.'), 'icon' => 'ph-chat-circle-dots'],
            'call' => ['label' => __('Voice or video call'), 'hint' => __('A customer calls you. The call also rings on every open page.'), 'icon' => 'ph-phone-incoming'],
            'vip_online' => ['label' => __('VIP customer online'), 'hint' => __('A customer in the VIP Customer category opens your store.'), 'icon' => 'ph-crown'],
            'checkout_stuck' => ['label' => __('Stuck at checkout'), 'hint' => __('A customer stays at checkout without ordering.'), 'icon' => 'ph-hourglass-medium'],
            'cart' => ['label' => __('Product put in cart'), 'hint' => __('A visitor starts a cart.'), 'icon' => 'ph-shopping-cart'],
            'cart_left' => ['label' => __('Left without paying'), 'hint' => __('A cart was left behind, or an order is still unpaid.'), 'icon' => 'ph-handshake'],
            'customer_back' => ['label' => __('Customer is back'), 'hint' => __('A known customer visits again.'), 'icon' => 'ph-user-check'],
            'visitor_new' => ['label' => __('New visitor'), 'hint' => __('Someone opens your store for the first time. This can be many alerts a day.'), 'icon' => 'ph-user-plus'],
            'order' => ['label' => __('New order'), 'hint' => __('An order is placed.'), 'icon' => 'ph-receipt'],
            'payment' => ['label' => __('Payment received'), 'hint' => __('A customer sends payment proof, or a payment is recorded.'), 'icon' => 'ph-money'],
            'follow_up' => ['label' => __('Follow-up due'), 'hint' => __('It is time to contact a customer.'), 'icon' => 'ph-calendar-check'],
            'stock' => ['label' => __('Stock running out'), 'hint' => __('A size or color reaches your low stock level.'), 'icon' => 'ph-package'],
        ];
    }

    /**
     * @return array<string, array<string, bool>>
     */
    public function preferences(User $user): array
    {
        $saved = (array) AlertPreference::query()->where('user_id', $user->id)->value('settings');

        return collect(self::DEFAULTS)->map(fn (array $defaults, string $type): array => collect(self::CHANNELS)
            ->mapWithKeys(fn (string $channel, int $i): array => [$channel => (bool) ($saved[$type][$channel] ?? $defaults[$i])])->all())->all();
    }

    /**
     * @param  array<string, array<string, bool>>  $settings
     */
    public function savePreferences(User $user, array $settings): void
    {
        $clean = collect(self::DEFAULTS)->map(fn (array $defaults, string $type): array => collect(self::CHANNELS)
            ->mapWithKeys(fn (string $channel): array => [$channel => (bool) ($settings[$type][$channel] ?? false)])->all())->all();
        AlertPreference::query()->updateOrCreate(['user_id' => $user->id], ['settings' => $clean]);
    }

    /**
     * Sends one alert the way this person asked for it. False when they turned this kind off.
     *
     * @param  array{title: string, body: string, url: string, icon?: string, type?: string}  $data
     * @param  array<string, string>  $mobile
     */
    public function send(User $user, string $type, array $data, array $mobile = [], ?int $workspaceId = null, string $category = 'commerce'): bool
    {
        $how = $this->preferences($user)[$type];
        if (! $how['on']) {
            return false;
        }
        $this->notifications->send($user, [
            'icon' => $this->types()[$type]['icon'],
            ...$data,
            'alert' => $type,
            'workspace_id' => $workspaceId,
            'sound' => $how['sound'],
            'vibrate' => $how['vibrate'],
        ], $category);
        if ($how['push']) {
            // The alert is already saved; a push that fails must not send it twice.
            rescue(fn () => $user->notify(new MobileAlert($data['title'], $data['body'], $mobile, $workspaceId)));
            rescue(function () use ($user, $type, $data, $how): void {
                if ($user->pushSubscriptions()->exists()) {
                    $user->notify(new BrowserAlert($type, $data['title'], $data['body'], $data['url'], $how['sound'], $how['vibrate']));
                }
            });
        }

        return true;
    }

    /**
     * Alerts since a moment, oldest first, for the pop-ups on open pages.
     *
     * @return Collection<int, array<string, mixed>>
     */
    public function since(User $user, Carbon $after): Collection
    {
        return SystemNotification::forNotifiable($user)->unread()
            ->where('created_at', '>=', $after->max(now()->subMinutes(5)))
            ->latest()->limit(20)->get()
            ->filter(fn (SystemNotification $n): bool => isset($n->data['alert']))
            ->reverse()->map(fn (SystemNotification $n): array => [
                'id' => $n->id,
                'alert' => $n->data['alert'],
                'title' => $n->data['title'] ?? '',
                'body' => $n->data['body'] ?? '',
                'url' => $n->data['url'] ?? null,
                'icon' => $n->data['icon'] ?? 'ph-bell',
                'sound' => (bool) ($n->data['sound'] ?? false),
                'vibrate' => (bool) ($n->data['vibrate'] ?? false),
            ])->values();
    }

    /**
     * The public Web Push key, from the environment or else the admin settings, or null while
     * browser push is not set up.
     */
    public function pushKey(): ?string
    {
        if (blank(config('webpush.vapid.public_key')) || blank(config('webpush.vapid.private_key'))) {
            [$public, $private] = rescue(fn (): array => [trim((string) setting('vapid_public_key')), trim((string) setting('vapid_private_key'))], ['', ''], false);
            if ($public === '' || $private === '') {
                return null;
            }
            config(['webpush.vapid.public_key' => $public, 'webpush.vapid.private_key' => $private]);
        }

        return (string) config('webpush.vapid.public_key');
    }
}
