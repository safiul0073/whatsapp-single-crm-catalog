<?php

namespace App\Modules\Commerce\Services;

use App\Models\User;
use App\Modules\Commerce\Models\FollowUp;
use App\Modules\Commerce\Models\FollowUpSetting;
use App\Modules\Commerce\Models\Order;
use App\Modules\Commerce\Models\OrderItem;
use App\Modules\Commerce\Storefront\Models\Customer;
use App\Modules\Commerce\Storefront\Models\StorefrontVisitor;
use App\Modules\Contacts\Models\Contact;
use App\Modules\Contacts\Models\ContactTag;
use App\Modules\Contacts\Services\ContactConsentService;
use App\Modules\Contacts\Services\ContactService;
use App\Modules\Crm\Enums\CrmTaskStatus;
use App\Modules\Crm\Models\CrmTask;
use App\Modules\MessageTemplates\Models\MessageTemplate;
use Illuminate\Contracts\Pagination\LengthAwarePaginator;
use Illuminate\Database\Query\Builder;
use Illuminate\Support\Carbon;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;

/**
 * Who keeps buying, who bought once and who went quiet, with what they like and when they were
 * last spoken to.
 */
class CustomerRetentionService
{
    /** Orders that count as a sale, as on the customers page. */
    private const SOLD_STATUSES = ['paid', 'processing', 'packed', 'shipped', 'completed'];

    /** A regular customer has at least this many orders inside the window. */
    private const REGULAR_ORDERS = 2;

    private const REGULAR_DAYS = 90;

    public const PER_PAGE = 25;

    private const CATEGORIES = [
        'quiet_30' => 'No order in 30 days', 'quiet_60' => 'No order in 60 days', 'quiet_90' => 'No order in 90 days',
        'once' => 'Ordered only once', 'lapsed' => 'Were regular', 'regular' => 'Regular customers',
    ];

    public function __construct(protected ContactService $contacts, protected ContactConsentService $consent) {}

    /**
     * @return array<string, array{label: string, hint: string}>
     */
    public static function lists(): array
    {
        return [
            'quiet_30' => ['label' => __('No order in 30 days'), 'hint' => __('Last order was 30 to 59 days ago')],
            'quiet_60' => ['label' => __('No order in 60 days'), 'hint' => __('Last order was 60 to 89 days ago')],
            'quiet_90' => ['label' => __('No order in 90 days'), 'hint' => __('Last order was 90 days ago or longer')],
            'once' => ['label' => __('Ordered only once'), 'hint' => __('Still waiting for a second order')],
            'lapsed' => ['label' => __('Were regular'), 'hint' => __('Ordered twice or more, nothing in 90 days')],
            'regular' => ['label' => __('Regular customers'), 'hint' => __('2 or more orders in the last 90 days')],
        ];
    }

    /**
     * @return array{customers: int, repeat_rate: float, lists: array<string, int>}
     */
    public function summary(int $workspaceId): array
    {
        $row = DB::query()->fromSub($this->buyers($workspaceId), 'b')->selectRaw(
            'COUNT(*) as customers, COALESCE(SUM(orders > 1), 0) as repeaters, COALESCE(SUM(orders = 1), 0) as once, COALESCE(SUM(recent_orders >= ?), 0) as regular, '
            .'COALESCE(SUM(last_order_at <= ? AND last_order_at > ?), 0) as quiet_30, COALESCE(SUM(last_order_at <= ? AND last_order_at > ?), 0) as quiet_60, COALESCE(SUM(last_order_at <= ?), 0) as quiet_90, '
            .'COALESCE(SUM(orders >= ? AND last_order_at <= ?), 0) as lapsed',
            [self::REGULAR_ORDERS, $this->ago(30), $this->ago(60), $this->ago(60), $this->ago(90), $this->ago(90), self::REGULAR_ORDERS, $this->ago(self::REGULAR_DAYS)],
        )->first();

        return [
            'customers' => (int) $row->customers,
            'repeat_rate' => $row->customers > 0 ? round($row->repeaters / $row->customers * 100, 1) : 0.0,
            'lists' => collect(self::lists())->map(fn (array $list, string $key): int => (int) $row->{$key})->all(),
        ];
    }

    public function page(int $workspaceId, string $list, User $viewer, string $search = ''): LengthAwarePaginator
    {
        $page = $this->members($workspaceId, $list, $search)->orderByDesc('orders')->orderByDesc('last_order_at')->orderBy('contact_id')->paginate(self::PER_PAGE)->withQueryString();
        $page->setCollection($this->present($workspaceId, collect($page->items()), $viewer));

        return $page;
    }

    /**
     * Makes the customer category of the same name match the list, so a campaign or Live Chat can use it.
     *
     * @return array{name: string, count: int, tag_id: int}
     */
    public function saveAsCategory(int $workspaceId, string $list): array
    {
        // A fixed name: a translated one would make a second category per language.
        $name = self::CATEGORIES[$list];
        $tagId = (int) $this->contacts->tagIdsForNames($workspaceId, [$name])[0];
        $ids = $this->members($workspaceId, $list)->pluck('contact_id')->map(fn ($id): int => (int) $id);
        $tag = ContactTag::query()->where('workspace_id', $workspaceId)->findOrFail($tagId);
        DB::transaction(function () use ($tag, $ids, $workspaceId): void {
            $now = DB::table('contact_tag_contact')->where('contact_tag_id', $tag->id)->pluck('contact_id')->map(fn ($id): int => (int) $id);
            $now->diff($ids)->chunk(500)->each(fn (Collection $gone) => DB::table('contact_tag_contact')->where('contact_tag_id', $tag->id)->whereIn('contact_id', $gone->values())->delete());
            Contact::query()->where('workspace_id', $workspaceId)->whereIn('id', $ids->diff($now)->values())->eachById(fn (Contact $contact) => $this->contacts->attachTags($contact, [$tag->id]));
        });

        return ['name' => $name, 'count' => $ids->count(), 'tag_id' => $tag->id];
    }

    /**
     * WhatsApp marketing templates with one variable, which a follow-up fills with its message.
     *
     * @return Collection<int, MessageTemplate>
     */
    public function followUpTemplates(int $workspaceId): Collection
    {
        return MessageTemplate::query()->where('workspace_id', $workspaceId)->where('provider', 'whatsapp')->where('category', 'marketing')->orderBy('name')->get()
            ->filter(fn (MessageTemplate $template): bool => FollowUpService::usableTemplate($template))->values();
    }

    public function followUpLog(int $workspaceId): LengthAwarePaginator
    {
        return FollowUp::query()->with(['order', 'contact'])->where('workspace_id', $workspaceId)->latest('id')->paginate(20);
    }

    /**
     * @param  array<string, mixed>  $data
     */
    public function saveFollowUps(int $workspaceId, array $data): FollowUpSetting
    {
        $templateId = $data['whatsapp_template_id'] ?? null;
        abort_if($templateId && ! MessageTemplate::query()->where('workspace_id', $workspaceId)->whereKey($templateId)->exists(), 404);

        return FollowUpSetting::query()->updateOrCreate(['workspace_id' => $workspaceId], [...$data, 'whatsapp_template_id' => $templateId]);
    }

    /** One row per customer who bought, whether or not they have an account. */
    private function buyers(int $workspaceId): Builder
    {
        return DB::table('commerce_orders as o')->join('contacts as c', 'c.id', '=', 'o.contact_id')
            ->where('o.workspace_id', $workspaceId)->where('c.workspace_id', $workspaceId)
            ->whereNull('o.deleted_at')->whereIn('o.status', self::SOLD_STATUSES)
            ->groupBy('o.contact_id')
            ->selectRaw('o.contact_id, COUNT(*) as orders, MAX(o.created_at) as last_order_at, SUM(CASE WHEN o.created_at > ? THEN 1 ELSE 0 END) as recent_orders', [$this->ago(self::REGULAR_DAYS)]);
    }

    private function members(int $workspaceId, string $list, string $search = ''): Builder
    {
        $query = DB::query()->fromSub($this->buyers($workspaceId), 'b');
        match ($list) {
            'quiet_30' => $query->where('last_order_at', '<=', $this->ago(30))->where('last_order_at', '>', $this->ago(60)),
            'quiet_60' => $query->where('last_order_at', '<=', $this->ago(60))->where('last_order_at', '>', $this->ago(90)),
            'quiet_90' => $query->where('last_order_at', '<=', $this->ago(90)),
            'once' => $query->where('orders', 1),
            'lapsed' => $query->where('orders', '>=', self::REGULAR_ORDERS)->where('last_order_at', '<=', $this->ago(self::REGULAR_DAYS)),
            'regular' => $query->where('recent_orders', '>=', self::REGULAR_ORDERS),
        };
        if ($search !== '') {
            $like = '%'.addcslashes($search, '\\%_').'%';
            $query->whereExists(fn (Builder $q) => $q->selectRaw('1')->from('contacts as p')->whereColumn('p.id', 'b.contact_id')
                ->where(fn (Builder $q) => $q->where('p.name', 'like', $like)->orWhere('p.phone', 'like', $like)->orWhere('p.email', 'like', $like)));
        }

        return $query;
    }

    /**
     * @param  Collection<int, object>  $rows
     * @return Collection<int, array<string, mixed>>
     */
    private function present(int $workspaceId, Collection $rows, User $viewer): Collection
    {
        $ids = $rows->pluck('contact_id');
        $contacts = Contact::query()->with('preference')->whereIn('id', $ids)->get()->keyBy('id');
        $customers = Customer::query()->where('workspace_id', $workspaceId)->whereIn('contact_id', $ids)->pluck('id', 'contact_id');
        $visitors = StorefrontVisitor::query()->where('workspace_id', $workspaceId)->whereIn('customer_id', $customers->values())->orderBy('last_seen_at')->pluck('id', 'customer_id');
        $spent = Order::query()->where('workspace_id', $workspaceId)->whereIn('contact_id', $ids)->whereIn('status', self::SOLD_STATUSES)
            ->selectRaw('contact_id, currency, SUM(total) as total_spent')->groupBy('contact_id', 'currency')->toBase()->get()->groupBy('contact_id');
        $favorites = $this->favorites($workspaceId, $ids);
        $talked = $this->lastContact($workspaceId, $ids);
        $tasks = $viewer->can('crm.view')
            ? CrmTask::query()->where('workspace_id', $workspaceId)->whereIn('contact_id', $ids)->where('status', CrmTaskStatus::Pending->value)->orderByDesc('due_at')->get()->keyBy('contact_id')
            : collect();

        return $rows->map(function (object $row) use ($contacts, $customers, $visitors, $spent, $favorites, $talked, $tasks): array {
            $contact = $contacts->get($row->contact_id);
            $customerId = $customers->get($row->contact_id);

            return [
                'contact_id' => (int) $row->contact_id,
                'customer_id' => $customerId,
                'visitor_id' => $customerId ? $visitors->get($customerId) : null,
                'name' => $contact->name ?: $contact->phone ?: $contact->email,
                'phone' => $contact->phone,
                'orders' => (int) $row->orders,
                'last_order' => Carbon::parse($row->last_order_at),
                'spent' => $spent->get($row->contact_id, collect())->map(fn (object $sum): string => $sum->currency.' '.OrderMoney::decimal(OrderMoney::minor((string) $sum->total_spent)))->implode(' + '),
                'favorites' => $favorites->get($row->contact_id, ['product' => null, 'color' => null, 'type' => null]),
                'last_contact' => $talked->get($row->contact_id),
                'task' => $tasks->get($row->contact_id),
                'agreed' => array_keys(array_filter($this->consent->marketing($contact))),
                'refused' => $this->consent->refusesAll($contact),
            ];
        });
    }

    /**
     * The product, color and kind of product each customer bought the most pieces of.
     *
     * @param  Collection<int, int>  $contactIds
     * @return Collection<int, array{product: string|null, color: string|null, type: string|null}>
     */
    private function favorites(int $workspaceId, Collection $contactIds): Collection
    {
        $items = OrderItem::query()->join('commerce_orders as o', 'o.id', '=', 'commerce_order_items.order_id')
            ->leftJoin('commerce_product_variants as v', 'v.id', '=', 'commerce_order_items.variant_id')
            ->leftJoin('commerce_products as p', 'p.id', '=', 'v.product_id')
            ->leftJoin('commerce_categories as g', 'g.id', '=', 'p.category_id')
            ->where('o.workspace_id', $workspaceId)->whereNull('o.deleted_at')->whereIn('o.status', self::SOLD_STATUSES)->whereIn('o.contact_id', $contactIds)
            ->toBase()->get(['o.contact_id', 'commerce_order_items.product_name', 'commerce_order_items.attributes', 'commerce_order_items.quantity', 'g.name as type']);
        $top = fn (Collection $group, callable $value): ?string => $group->groupBy($value)->forget('')->map(fn (Collection $same): int => (int) $same->sum('quantity'))->sortDesc()->keys()->first();

        return $items->groupBy('contact_id')->map(fn (Collection $group): array => [
            'product' => $top($group, fn (object $item): string => (string) $item->product_name),
            'color' => $top($group, fn (object $item): string => trim((string) (json_decode((string) $item->attributes, true)['color'] ?? ''))),
            'type' => $top($group, fn (object $item): string => (string) $item->type),
        ]);
    }

    /**
     * The last message either way, in the inbox or in Live Chat.
     *
     * @param  Collection<int, int>  $contactIds
     * @return Collection<int, Carbon>
     */
    private function lastContact(int $workspaceId, Collection $contactIds): Collection
    {
        $inbox = DB::table('conversations')->where('workspace_id', $workspaceId)->whereIn('contact_id', $contactIds)->groupBy('contact_id')->selectRaw('contact_id, MAX(last_message_at) as at')->pluck('at', 'contact_id');
        $chat = DB::table('commerce_live_sales_chats as c')->join('commerce_storefront_visitors as v', 'v.id', '=', 'c.visitor_id')->join('commerce_customers as u', 'u.id', '=', 'v.customer_id')
            ->where('v.workspace_id', $workspaceId)->whereIn('u.contact_id', $contactIds)->groupBy('u.contact_id')->selectRaw('u.contact_id, MAX(c.last_message_at) as at')->pluck('at', 'contact_id');

        return $contactIds->mapWithKeys(fn ($id): array => [$id => collect([$inbox->get($id), $chat->get($id)])->filter()->max()])
            ->filter()->map(fn (string $at): Carbon => Carbon::parse($at));
    }

    private function ago(int $days): string
    {
        return now()->subDays($days)->toDateTimeString();
    }
}
