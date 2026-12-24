<?php

namespace App\Modules\Commerce\Models;

use Illuminate\Database\Eloquent\Model;

/**
 * When and how a store checks back with customers after delivery.
 */
class FollowUpSetting extends Model
{
    /** Up to this day the message is about the order they received; later ones are offers and need a yes. */
    public const SERVICE_DAYS = 7;

    public const MODES = ['message', 'task', 'off'];

    protected $table = 'commerce_follow_up_settings';

    protected $fillable = ['workspace_id', 'enabled', 'first_channel', 'whatsapp_template_id', 'task_when_unreachable', 'steps'];

    protected function casts(): array
    {
        return ['enabled' => 'boolean', 'task_when_unreachable' => 'boolean', 'steps' => 'array'];
    }

    public static function forWorkspace(int $workspaceId): self
    {
        return static::query()->firstOrNew(['workspace_id' => $workspaceId], ['enabled' => false, 'first_channel' => 'whatsapp', 'task_when_unreachable' => true]);
    }

    /**
     * Every step with the store's own wording, or the ready-made one.
     *
     * @return array<int, array{mode: string, subject: string, message: string}>
     */
    public function allSteps(): array
    {
        return collect(self::defaults())->map(fn (array $default, int $days): array => [...$default, ...array_filter($this->steps[$days] ?? [], fn ($value): bool => filled($value))])->all();
    }

    public static function needsConsent(int $days): bool
    {
        return $days > self::SERVICE_DAYS;
    }

    /**
     * @return array<int, array{mode: string, subject: string, message: string}>
     */
    public static function defaults(): array
    {
        return [
            3 => ['mode' => 'message', 'subject' => 'Did everything arrive safely?', 'message' => "Hi {name}, your order {order} was delivered a few days ago. Did you get everything, and is it all as you expected?\n\nIf anything is missing or wrong, just reply and we will help."],
            7 => ['mode' => 'message', 'subject' => 'How is the quality?', 'message' => "Hi {name}, you have had {products} for a week now. How do you find the quality, fit and color?\n\nYour honest opinion helps us make the next batch better."],
            15 => ['mode' => 'message', 'subject' => 'How are your sales going?', 'message' => "Hi {name}, how is {products} selling for you? Which size or color goes first?\n\nTell us and we can help you choose what to stock next."],
            30 => ['mode' => 'message', 'subject' => 'Time to restock? See what is new', 'message' => "Hi {name}, it has been a month since your last delivery. If your best sizes are running low, you can reorder here, and have a look at our new arrivals:\n{link}"],
            60 => ['mode' => 'message', 'subject' => 'An offer for your business', 'message' => "Hi {name}, we would like to put together an offer that fits your business. Reply with what you need and how many pieces, and we will send you our best price.\n{link}"],
            90 => ['mode' => 'message', 'subject' => 'We miss you at {store}', 'message' => "Hi {name}, we have not seen you for a while. Is there anything we could do better?\n\nOur latest styles are here:\n{link}"],
            180 => ['mode' => 'message', 'subject' => 'Come back to {store}', 'message' => "Hi {name}, it has been six months since your last order. We would love to work with you again. Reply to this message and we will prepare a special welcome-back price for you.\n{link}"],
        ];
    }
}
