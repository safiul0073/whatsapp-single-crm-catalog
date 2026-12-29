<?php

namespace App\Modules\Commerce\Services;

use App\Modules\Commerce\Models\Order;
use App\Modules\Commerce\Models\OrderItem;

/**
 * Splits a cart or an order into what the customer pays for wholesale packs, whose prices include shipping, and
 * for Open Deals (boxes and single retail pieces), which share one shipping charge by weight. Discounts are not
 * in either part: they come off the sum of both.
 */
class OrderSectionTotals
{
    /**
     * @param  iterable<array{mode: string, quantity: int, minor: int}>  $lines
     * @param  int|null  $shipping  minor units; null while no rate is known
     * @return array{wholesale: array{pieces: int, total: string}|null, open_deals: array{pieces: int, subtotal: string, weight_kg: ?float, shipping: ?string, free_shipping: bool, total: ?string}|null}
     */
    public static function build(iterable $lines, int $precision, ?int $shipping, ?float $weightKg = null, bool $freeShipping = false): array
    {
        $pieces = ['wholesale' => 0, 'open_deals' => 0];
        $minor = $pieces;
        foreach ($lines as $line) {
            $section = $line['mode'] === 'wholesale' ? 'wholesale' : 'open_deals';
            $pieces[$section] += $line['quantity'];
            $minor[$section] += $line['minor'];
        }

        return [
            'wholesale' => $pieces['wholesale'] > 0 ? ['pieces' => $pieces['wholesale'], 'total' => OrderMoney::decimal($minor['wholesale'], $precision)] : null,
            'open_deals' => $pieces['open_deals'] > 0 ? [
                'pieces' => $pieces['open_deals'],
                'subtotal' => OrderMoney::decimal($minor['open_deals'], $precision),
                'weight_kg' => $weightKg > 0 ? round($weightKg, 3) : null,
                'shipping' => $shipping === null ? null : OrderMoney::decimal($shipping, $precision),
                'free_shipping' => $freeShipping,
                'total' => $shipping === null ? null : OrderMoney::decimal($minor['open_deals'] + $shipping, $precision),
            ] : null,
        ];
    }

    /**
     * Null when the parts cannot be told apart or do not add up to the order: picked up in store, lines saved
     * without a group, or a shipping charge on an order with only wholesale packs.
     *
     * @return array{wholesale: array{pieces: int, total: string}|null, open_deals: array{pieces: int, subtotal: string, weight_kg: ?float, shipping: ?string, free_shipping: bool, total: ?string}|null}|null
     */
    public static function forOrder(Order $order): ?array
    {
        $order->loadMissing(['items', 'groups']);
        $modes = $order->groups->pluck('mode', 'id');
        if ($order->fulfillment_type === 'pickup' || $order->items->isEmpty() || $order->items->contains(fn (OrderItem $item): bool => ! $modes->has($item->group_id))) {
            return null;
        }

        $precision = $order->moneyPrecision();
        $shipping = $order->shipping_quote_required || $order->shipping_amount === null ? null : OrderMoney::minor($order->shipping_amount, $precision);
        $weight = $order->provider_payload['checkout_quote']['chargeable_weight_kg'] ?? null;
        $lines = $order->items->map(fn (OrderItem $item): array => ['mode' => (string) $modes[$item->group_id], 'quantity' => (int) $item->quantity, 'minor' => OrderMoney::minor($item->line_total, $precision)]);
        if ((int) $lines->sum('minor') !== OrderMoney::minor($order->subtotal ?? 0, $precision)) {
            return null;
        }
        $sections = self::build($lines, $precision, $shipping, $weight === null ? null : (float) $weight, $order->hasFreeShipping());

        return $sections['open_deals'] === null && $shipping > 0 ? null : $sections;
    }
}
