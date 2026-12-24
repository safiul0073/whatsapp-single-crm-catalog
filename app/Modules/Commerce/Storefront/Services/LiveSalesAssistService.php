<?php

namespace App\Modules\Commerce\Storefront\Services;

use App\Models\User;
use App\Modules\Commerce\Models\Product;
use App\Modules\Commerce\Models\ProductColor;
use App\Modules\Commerce\Storefront\Events\LiveSalesChatEvent;
use App\Modules\Commerce\Storefront\Models\LiveSalesAssist;
use App\Modules\Commerce\Storefront\Models\LiveSalesChat;
use App\Modules\Commerce\Storefront\Models\LiveSalesVisitorState;
use App\Modules\Commerce\Storefront\Models\StorefrontVisitor;
use Illuminate\Support\Facades\DB;

/**
 * Ordering together: the store invites, the shopper agrees, and from then on the team sees what
 * the shopper is choosing. Names always come from the store's own products, and the shopper's
 * typed details (address, password, card) are never part of it.
 */
class LiveSalesAssistService
{
    public const MAX_EVENTS = 40;

    public function __construct(protected LiveSalesService $sales) {}

    public function current(StorefrontVisitor $visitor): ?LiveSalesAssist
    {
        return LiveSalesAssist::query()->where('visitor_id', $visitor->id)->latest('id')->first();
    }

    public function invite(StorefrontVisitor $visitor, User $agent): LiveSalesAssist
    {
        $assist = DB::transaction(function () use ($visitor, $agent): LiveSalesAssist {
            $open = LiveSalesAssist::query()->where('visitor_id', $visitor->id)->whereIn('status', [LiveSalesAssist::INVITED, LiveSalesAssist::ACTIVE])->lockForUpdate()->get();
            abort_if($open->contains(fn (LiveSalesAssist $a): bool => $a->effectiveStatus() === LiveSalesAssist::ACTIVE), 409, __('You are already ordering together.'));
            $open->each(fn (LiveSalesAssist $a) => $a->update(['status' => LiveSalesAssist::ENDED, 'ended_at' => now()]));
            $chat = LiveSalesChat::query()->firstOrCreate(['visitor_id' => $visitor->id], ['workspace_id' => $visitor->workspace_id]);
            $chat->forceFill(['agent_user_id' => $agent->id, 'status' => 'open', 'last_message_at' => now()])->save();

            return LiveSalesAssist::query()->create(['workspace_id' => $visitor->workspace_id, 'visitor_id' => $visitor->id, 'agent_user_id' => $agent->id, 'status' => LiveSalesAssist::INVITED]);
        });
        $this->broadcast($visitor);

        return $assist;
    }

    public function respond(StorefrontVisitor $visitor, bool $accept): LiveSalesAssist
    {
        $assist = $this->current($visitor);
        abort_unless($assist?->effectiveStatus() === LiveSalesAssist::INVITED, 409, __('This invitation has ended.'));
        $assist->update([
            'status' => $accept ? LiveSalesAssist::ACTIVE : LiveSalesAssist::DECLINED,
            'responded_at' => now(),
            // Sharing starts here: what is already in the cart is not news.
            'snapshot' => $accept ? $this->snapshot($visitor, LiveSalesVisitorState::query()->where('visitor_id', $visitor->id)->first()) : null,
        ]);
        $this->broadcast($visitor);

        return $assist;
    }

    public function stop(StorefrontVisitor $visitor, string $by): ?LiveSalesAssist
    {
        $assist = $this->current($visitor);
        if ($assist && in_array($assist->status, [LiveSalesAssist::INVITED, LiveSalesAssist::ACTIVE], true)) {
            $assist->update(['status' => LiveSalesAssist::ENDED, 'ended_at' => now(), 'ended_by' => $by, 'selection' => null]);
            $this->broadcast($visitor);
        }

        return $assist;
    }

    /**
     * What the shopper has picked on the product page and not yet added to the cart.
     *
     * @param  array{product_id: int, mode: string, lines?: list<array{color_id?: int|null, size?: string|null, quantity: int}>}|null  $choice
     */
    public function select(StorefrontVisitor $visitor, ?array $choice): void
    {
        $this->change($visitor, function (LiveSalesAssist $assist) use ($visitor, $choice): bool {
            $selection = $choice ? $this->selection($visitor->workspace_id, $choice) : null;
            if ($selection === $assist->selection) {
                return false;
            }
            $assist->selection = $selection;

            return true;
        });
    }

    /** Turns the page, cart and checkout step the store already knows into live updates. */
    public function sync(StorefrontVisitor $visitor, LiveSalesVisitorState $state): void
    {
        $this->change($visitor, function (LiveSalesAssist $assist) use ($visitor, $state): bool {
            $before = (array) $assist->snapshot;
            $now = $this->snapshot($visitor, $state);
            if ($now === $before) {
                return false;
            }
            $events = $assist->events ?? [];
            $add = function (string $icon, string $text) use (&$events): void {
                $events[] = ['icon' => $icon, 'text' => $text, 'at' => now()->toIso8601String()];
            };
            if ($now['product'] && $now['product'] !== ($before['product'] ?? null)) {
                $add('eye', __('Opened :product', ['product' => $now['product']]));
            }
            $old = (array) ($before['lines'] ?? []);
            foreach ($now['lines'] as $label => $quantity) {
                $was = (int) ($old[$label] ?? 0);
                if ($was === 0) {
                    $add('shopping-cart', __('Added :product × :count', ['product' => $label, 'count' => $quantity]));
                } elseif ($was !== $quantity) {
                    $add('arrows-clockwise', __('Changed :product from :from to :to', ['product' => $label, 'from' => $was, 'to' => $quantity]));
                }
            }
            // An empty cart after ordering was bought, not taken out.
            if (! in_array($now['step'], ['completed', 'payment_pending'], true)) {
                foreach (array_diff_key($old, $now['lines']) as $label => $quantity) {
                    $add('trash', __('Removed :product', ['product' => $label]));
                }
            }
            if ($now['step'] !== ($before['step'] ?? null)) {
                match ($now['step']) {
                    'checkout' => $add('credit-card', __('Started checkout')),
                    'payment_pending' => $add('clock', __('Placed the order. Payment is pending')),
                    'completed' => $add('check-circle', __('Placed the order')),
                    default => null,
                };
            }
            $assist->snapshot = $now;
            $assist->events = array_slice($events, -self::MAX_EVENTS);

            return true;
        });
    }

    /**
     * @return array<string, mixed>|null
     */
    public function present(?LiveSalesAssist $assist, bool $forAgent = false): ?array
    {
        if (! $assist) {
            return null;
        }
        $status = $assist->effectiveStatus();
        $data = ['id' => $assist->id, 'status' => $status];

        return $forAgent ? $data + [
            'ended_by' => $assist->ended_by,
            'step' => $assist->snapshot['step'] ?? null,
            'selection' => $status === LiveSalesAssist::ACTIVE ? $assist->selection : null,
            'events' => array_reverse($assist->events ?? []),
        ] : $data;
    }

    /** @param  callable(LiveSalesAssist): bool  $apply */
    private function change(StorefrontVisitor $visitor, callable $apply): void
    {
        $changed = DB::transaction(function () use ($visitor, $apply): bool {
            $assist = LiveSalesAssist::query()->where('visitor_id', $visitor->id)->where('status', LiveSalesAssist::ACTIVE)->latest('id')->lockForUpdate()->first();
            if ($assist?->effectiveStatus() !== LiveSalesAssist::ACTIVE) {
                return false;
            }
            $changed = $apply($assist);
            $assist->updated_at = now();
            $assist->save();

            return $changed;
        });
        if ($changed) {
            LiveSalesChatEvent::send($visitor->visitor_key, 'activity');
        }
    }

    /**
     * @return array{product: string|null, lines: array<string, int>, step: string}
     */
    private function snapshot(StorefrontVisitor $visitor, ?LiveSalesVisitorState $state): array
    {
        $cart = $this->sales->cartSnapshot($visitor);
        $lines = $cart && ! $cart['completed']
            ? collect($cart['items'])
                ->groupBy(fn (array $item): string => implode(' · ', array_filter([$item['name'], $item['color'], $item['mode'] === 'wholesale' ? null : $item['size']])))
                ->map(fn ($items): int => (int) $items->sum('quantity'))->all()
            : [];

        return ['product' => $this->productAt($visitor->workspace_id, $state?->current_path), 'lines' => $lines, 'step' => $state?->checkout_status ?? 'browsing'];
    }

    private function productAt(int $workspaceId, ?string $path): ?string
    {
        if (! preg_match('#/products/([^/?\#]+)#', (string) $path, $m)) {
            return null;
        }

        return Product::query()->where('workspace_id', $workspaceId)->where('slug', rawurldecode($m[1]))->value('name');
    }

    /**
     * @param  array<string, mixed>  $choice
     * @return array<string, mixed>|null
     */
    private function selection(int $workspaceId, array $choice): ?array
    {
        $product = Product::query()->where('workspace_id', $workspaceId)->find($choice['product_id']);
        if (! $product) {
            return null;
        }
        $lines = collect($choice['lines'] ?? []);
        $colors = ProductColor::query()->where('product_id', $product->id)->whereIn('id', $lines->pluck('color_id')->filter())->pluck('name', 'id');

        return [
            'product' => $product->name,
            'mode' => $choice['mode'],
            'lines' => $lines->map(fn (array $line): array => [
                'color' => $colors->get($line['color_id'] ?? 0),
                'size' => $choice['mode'] === 'retail' ? ($line['size'] ?? null) : null,
                'quantity' => (int) $line['quantity'],
            ])->values()->all(),
        ];
    }

    private function broadcast(StorefrontVisitor $visitor): void
    {
        LiveSalesChatEvent::send($visitor->visitor_key, 'assist');
    }
}
