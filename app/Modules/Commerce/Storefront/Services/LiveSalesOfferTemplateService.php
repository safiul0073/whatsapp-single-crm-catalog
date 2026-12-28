<?php

namespace App\Modules\Commerce\Storefront\Services;

use App\Modules\Commerce\Services\OrderMoney;
use App\Modules\Commerce\Storefront\Models\LiveSalesOfferTemplate;
use App\Modules\Commerce\Storefront\Models\StorefrontVisitor;
use App\Modules\Workspaces\Models\Workspace;
use Illuminate\Support\Number;
use Illuminate\Support\Str;

/**
 * Messages for discount offers. The server fills in the names, prices and time, so the words
 * always match the offer they are sent with.
 */
class LiveSalesOfferTemplateService
{
    public const LIMIT = 100;

    /** Words that only make sense in an offer with a discount. */
    private const NEEDS_DISCOUNT = ['{discount}', '{new_total}'];

    /**
     * The ready-made templates (without an id), then the store's own.
     *
     * @return list<array{id: int|null, title: string, body: string}>
     */
    public function all(int $workspaceId): array
    {
        $saved = LiveSalesOfferTemplate::query()->where('workspace_id', $workspaceId)->orderBy('title')->get()
            ->map(fn (LiveSalesOfferTemplate $template): array => $this->present($template))->all();

        return [...$this->readyMade(), ...$saved];
    }

    /**
     * @return array{id: int, title: string, body: string}
     */
    public function present(LiveSalesOfferTemplate $template): array
    {
        return ['id' => $template->id, 'title' => $template->title, 'body' => $template->body];
    }

    /**
     * The message as the customer reads it. Discount words stay as they are until there is a discount.
     *
     * @param  array<string, mixed>  $summary
     */
    public function fill(string $text, StorefrontVisitor $visitor, array $summary, int $minutes): string
    {
        $words = [];
        if (Str::contains($text, ['{name}', '{store}', '{items}', '{total}', '{time}', ...self::NEEDS_DISCOUNT])) {
            // The price just before this discount, so "from … to …" adds up for customers with a badge discount too.
            $before = OrderMoney::decimal(OrderMoney::minor($summary['total'], $summary['precision']) + OrderMoney::minor($summary['discount'], $summary['precision']), $summary['precision']);
            $money = fn (string $amount): string => $this->money($amount, $summary['currency'], $summary['precision']);
            $words = [
                '{name}' => $visitor->customer?->contact?->name ?: __('there'),
                '{store}' => (string) Workspace::query()->whereKey($visitor->workspace_id)->value('name'),
                '{items}' => $this->items($summary['items']),
                '{total}' => $money($before),
                '{time}' => $this->time($minutes),
            ];
            if (OrderMoney::minor($summary['discount'], $summary['precision']) > 0) {
                $words += ['{discount}' => $money($summary['discount']), '{new_total}' => $money($summary['total'])];
            }
        }

        return LiveSalesService::maskSensitive(trim(strtr($text, $words)));
    }

    /**
     * @param  array<string, mixed>  $summary
     */
    public function lacksDiscount(string $text, array $summary): bool
    {
        return Str::contains($text, self::NEEDS_DISCOUNT) && OrderMoney::minor($summary['discount'], $summary['precision']) <= 0;
    }

    /**
     * @return list<array{id: null, title: string, body: string}>
     */
    private function readyMade(): array
    {
        return [
            ['id' => null, 'title' => __('Special cart offer'), 'body' => __("Hi {name},\n\nWe have an exclusive offer just for you! Enjoy a {discount} discount on your cart of {items}, bringing your total from {total} down to just {new_total}.\n\nAccept this offer and complete your order within the next {time} to claim your special discount.\n\nBest regards,\nTeam {store}")],
            ['id' => null, 'title' => __('Short offer'), 'body' => __('Hi {name}, take {discount} off your cart of {items}. Pay {new_total} instead of {total}. Valid for {time} only.')],
            ['id' => null, 'title' => __('Last chance'), 'body' => __("Hi {name},\n\nYour cart of {items} is still waiting. Order within {time} and save {discount}: your total drops from {total} to {new_total}.\n\nWe look forward to doing more business with you!\n\nTeam {store}")],
        ];
    }

    /**
     * @param  list<array<string, mixed>>  $items
     */
    private function items(array $items): string
    {
        $pieces = (int) collect($items)->sum('quantity');
        $names = collect($items)->pluck('name')->unique();

        return $names->count() === 1
            ? trans_choice(':count piece of :name|:count pieces of :name', $pieces, ['name' => $names->first()])
            : trans_choice(':count piece|:count pieces', $pieces);
    }

    /** "$1,790", or "$1,790.50" when there are cents. */
    private function money(string $amount, string $currency, int $precision): string
    {
        $whole = OrderMoney::minor($amount, $precision) % (10 ** $precision) === 0;

        return extension_loaded('intl')
            ? str_replace("\u{A0}", ' ', (string) Number::currency((float) $amount, $currency, 'en', $whole ? 0 : $precision))
            : $currency.' '.$amount;
    }

    private function time(int $minutes): string
    {
        return match (true) {
            $minutes >= 2880 && $minutes % 1440 === 0 => trans_choice(':count day|:count days', intdiv($minutes, 1440)),
            $minutes % 60 === 0 => trans_choice(':count hour|:count hours', intdiv($minutes, 60)),
            default => trans_choice(':count minute|:count minutes', $minutes),
        };
    }
}
