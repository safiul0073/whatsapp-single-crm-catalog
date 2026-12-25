<?php

namespace App\Modules\Commerce\Storefront\Services;

use App\Models\User;
use App\Modules\Commerce\Models\Order;
use App\Modules\Commerce\Models\Product;
use App\Modules\Commerce\Services\OrderMoney;
use App\Modules\Commerce\Storefront\Models\Customer;
use App\Modules\Commerce\Storefront\Models\LiveSalesChat;
use App\Modules\Commerce\Storefront\Models\LiveSalesMessage;
use App\Modules\Commerce\Storefront\Models\LiveSalesVisitorState;
use App\Modules\Commerce\Storefront\Models\StoreDomain;
use App\Modules\Commerce\Storefront\Models\StorefrontPageView;
use App\Modules\Commerce\Storefront\Models\StorefrontVisitor;
use App\Modules\Contacts\Enums\ContactOptInStatus;
use App\Modules\Contacts\Enums\ContactSource;
use App\Modules\Contacts\Models\Contact;
use App\Modules\Contacts\Models\ContactTag;
use App\Modules\Contacts\Services\ContactService;
use App\Modules\Crm\Enums\CrmTaskStatus;
use App\Modules\Crm\Services\ContactTimelineService;
use App\Modules\Workspaces\Models\Workspace;
use Illuminate\Database\Eloquent\Builder as EloquentBuilder;
use Illuminate\Database\Query\Builder;
use Illuminate\Support\Carbon;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;

/**
 * The owner's Live Chat inbox: one conversation per customer (or per guest browser), and the
 * profile beside it. The chat itself, offers and calls stay in the LiveSales services.
 */
class LiveChatInboxService
{
    public const PER_PAGE = 30;

    /** Orders that count as a sale, as on the customers page. */
    private const SOLD_STATUSES = ['paid', 'processing', 'packed', 'shipped', 'completed'];

    public function __construct(
        protected LiveSalesService $sales,
        protected ContactService $contacts,
        protected ContactTimelineService $timeline,
    ) {}

    /**
     * @param  array{filter?: string|null, q?: string|null, category?: int|null, visitor?: int|null, page?: int|null}  $filters
     * @return array{conversations: list<array<string, mixed>>, has_more: bool, counts: array<string, int>}
     */
    public function conversations(int $workspaceId, User $agent, array $filters): array
    {
        $page = max(1, (int) ($filters['page'] ?? 1));
        $filter = (string) ($filters['filter'] ?? 'all');
        $query = $this->grouped($this->filtered($workspaceId, $agent, $filters))
            ->orderByDesc($filter === 'online' ? 'seen_at' : 'last_message_at')
            ->orderByDesc('seen_at');
        $groups = $query->offset(($page - 1) * self::PER_PAGE)->limit(self::PER_PAGE + 1)->get();

        return [
            'conversations' => $this->present($workspaceId, $groups->take(self::PER_PAGE)),
            'has_more' => $groups->count() > self::PER_PAGE,
            'counts' => [
                'unread' => $this->count($workspaceId, $agent, 'unread'),
                'online' => $this->count($workspaceId, $agent, 'online'),
                'follow_up' => $agent->can('crm.view') ? $this->count($workspaceId, $agent, 'follow_up') : 0,
            ],
        ];
    }

    /**
     * Who this visitor is, what they looked at and bought, and their CRM record.
     *
     * @return array<string, mixed>
     */
    public function profile(StorefrontVisitor $visitor, User $agent): array
    {
        $visitor->loadMissing('customer.contact.tags', 'customer.currentBadgeAward.badge');
        $ids = $this->sales->visitorIds($visitor);
        $customer = $visitor->customer;
        $contact = $customer?->contact;
        $seesContact = $agent->can('commerce.customers.view');
        $views = fn () => StorefrontPageView::query()->whereIn('visitor_id', $ids);
        $first = StorefrontVisitor::query()->whereIn('id', $ids)->orderBy('first_seen_at')->first();
        $timezone = $this->timezone($visitor->workspace_id);

        return [
            'customer_id' => $customer?->id,
            'contact_id' => $contact?->id,
            'name' => $contact?->name,
            'phone' => $seesContact ? $contact?->phone : null,
            'email' => $seesContact ? $contact?->email : null,
            'badge' => $customer?->currentBadgeAward?->badge?->name,
            'location' => implode(', ', array_filter([$visitor->city, $visitor->region, $visitor->country_name ?: $visitor->country_code])),
            'first_seen' => $first?->first_seen_at ? Carbon::parse($first->getRawOriginal('first_seen_at'), 'UTC')->timezone($timezone)->format('M j, Y') : null,
            'days_visited' => $views()->selectRaw('DISTINCT SUBSTR(viewed_at, 1, 16) as minute')->pluck('minute')
                ->map(fn (string $minute): string => Carbon::parse($minute, 'UTC')->timezone($timezone)->toDateString())->unique()->count(),
            'source' => $this->trafficSource($visitor->workspace_id, $views()),
            'pages' => $views()->latest('viewed_at')->latest('id')->limit(15)->get(['path', 'viewed_at'])
                ->map(fn (StorefrontPageView $view): array => ['path' => $view->path, 'at' => $view->viewed_at->diffForHumans()])->all(),
            'products' => $this->viewedProducts($visitor->workspace_id, $views()->where('path', 'like', '%/products/%')->latest('viewed_at')->latest('id')->limit(100)->pluck('path')),
            'categories' => $this->categories($contact),
            'orders' => $contact && $agent->can('commerce.orders.view') ? $this->orders($visitor->workspace_id, $contact->id) : null,
            'crm' => $contact && $agent->can('crm.view') ? [
                'tasks' => $this->timeline->openTasks($visitor->workspace_id, $contact->id),
                'timeline' => $this->timeline->timeline($visitor->workspace_id, $contact->id),
            ] : null,
        ];
    }

    /**
     * Turns a guest into a known customer from details they gave in the chat. An existing contact
     * keeps what it already has; only its empty fields are filled in.
     *
     * @param  array{name: string, phone?: string|null, email?: string|null}  $data
     */
    public function saveGuest(StorefrontVisitor $visitor, array $data): Customer
    {
        if ($visitor->customer_id) {
            throw ValidationException::withMessages(['name' => __('This visitor is already saved as a customer.')]);
        }
        $phone = filled($data['phone'] ?? null) ? $this->contacts->normalizePhone((string) $data['phone']) : null;
        $email = filled($data['email'] ?? null) ? Str::lower(trim((string) $data['email'])) : null;

        return DB::transaction(function () use ($visitor, $data, $phone, $email): Customer {
            $matches = Contact::query()->where('workspace_id', $visitor->workspace_id);
            $contact = ($phone ? (clone $matches)->where('phone', $phone)->first() : null)
                ?? ($email ? (clone $matches)->where('email', $email)->first() : null);
            if ($contact) {
                $contact->improveName($data['name']);
                $emailTaken = $email && (clone $matches)->where('email', $email)->whereKeyNot($contact->id)->exists();
                $contact->fill(array_filter([
                    'phone' => $contact->phone ? null : $phone,
                    'email' => $contact->email || $emailTaken ? null : $email,
                ]))->save();
            } else {
                $contact = $this->contacts->upsert($visitor->workspace_id, [
                    'name' => $data['name'],
                    'phone' => $phone,
                    'email' => $email,
                    'country' => $visitor->country_code,
                    'city' => $visitor->city,
                    'source' => ContactSource::Website->value,
                    // Giving a number in chat is not consent to marketing messages.
                    'opt_in_status' => ContactOptInStatus::Unknown->value,
                ], enforcePlanLimit: true);
            }
            $customer = Customer::query()->firstOrCreate(
                ['workspace_id' => $visitor->workspace_id, 'contact_id' => $contact->id],
                ['source' => 'admin'],
            );
            $visitor->update(['customer_id' => $customer->id]);

            return $customer;
        });
    }

    /**
     * Adds or removes one category. Categories are the workspace's contact tags, so campaigns and
     * segments can use them too.
     *
     * @return list<array{id: int, name: string, color: string|null}>
     */
    public function setCategory(StorefrontVisitor $visitor, string $name, bool $on): array
    {
        $contact = $visitor->customer?->contact;
        if (! $contact) {
            throw ValidationException::withMessages(['name' => __("Save the customer's name and phone or email first.")]);
        }
        if ($on) {
            $this->contacts->attachTags($contact, $this->contacts->tagIdsForNames($visitor->workspace_id, [$name]));
        } else {
            $contact->tags()->detach(ContactTag::query()->where('workspace_id', $visitor->workspace_id)->where('slug', Str::slug($name))->pluck('id'));
        }

        return $this->categories($contact->load('tags'));
    }

    /**
     * The category names an agent can pick: the built-in ones, then the workspace's other tags.
     *
     * @return list<string>
     */
    public function categoryNames(int $workspaceId): array
    {
        $presets = collect((array) config('commerce.live_sales.categories', []));
        $slugs = $presets->map(fn (string $name): string => Str::slug($name));

        return $presets->merge(ContactTag::query()->where('workspace_id', $workspaceId)->whereNotIn('slug', $slugs)->orderBy('name')->pluck('name'))->values()->all();
    }

    /** Days start and end where the store is. */
    private function timezone(int $workspaceId): string
    {
        return Workspace::query()->whereKey($workspaceId)->value('timezone') ?: config('app.timezone');
    }

    /**
     * @param  array<string, mixed>  $filters
     */
    private function filtered(int $workspaceId, User $agent, array $filters): Builder
    {
        $query = DB::table('commerce_storefront_visitors as v')
            ->leftJoin('commerce_live_sales_chats as c', 'c.visitor_id', '=', 'v.id')
            ->where('v.workspace_id', $workspaceId);
        if (! empty($filters['visitor'])) {
            return $query->where('v.id', (int) $filters['visitor']);
        }
        $search = trim((string) ($filters['q'] ?? ''));
        match ($filters['filter'] ?? 'all') {
            'online' => $query->where('v.last_seen_at', '>=', now()->subMinutes(VisitorAnalyticsService::LIVE_MINUTES)),
            'unread' => $query->whereExists(fn (Builder $q) => $q->selectRaw('1')->from('commerce_live_sales_messages as m')
                ->whereColumn('m.chat_id', 'c.id')->where('m.sender', LiveSalesMessage::CUSTOMER)->whereNull('m.seen_at')),
            'follow_up' => $agent->can('crm.view')
                ? $query->whereExists(fn (Builder $q) => $q->selectRaw('1')->from('commerce_customers as fc')
                    ->join('crm_tasks as t', 't.contact_id', '=', 'fc.contact_id')
                    ->whereColumn('fc.id', 'v.customer_id')->where('t.workspace_id', $workspaceId)
                    ->where('t.status', CrmTaskStatus::Pending->value)->where('t.due_at', '<=', now($this->timezone($workspaceId))->endOfDay()->utc()))
                : $query->whereRaw('1 = 0'),
            // Searching also finds customers who never chatted.
            default => $search === '' ? $query->whereNotNull('c.last_message_at') : $query,
        };
        if (! empty($filters['category'])) {
            $query->whereExists(fn (Builder $q) => $q->selectRaw('1')->from('commerce_customers as tc')
                ->join('contact_tag_contact as ct', 'ct.contact_id', '=', 'tc.contact_id')
                ->whereColumn('tc.id', 'v.customer_id')->where('ct.contact_tag_id', (int) $filters['category']));
        }
        if ($search !== '') {
            $like = '%'.addcslashes($search, '\\%_').'%';
            $columns = $agent->can('commerce.customers.view') ? ['name', 'phone', 'email'] : ['name'];
            $guestId = preg_match('/^(?:guest\s*)?#?(\d{1,18})$/i', $search, $m) ? (int) $m[1] : null;
            $query->where(fn (Builder $q) => $q->where('v.city', 'like', $like)
                ->when($guestId, fn (Builder $q) => $q->orWhere(fn (Builder $q) => $q->where('v.id', $guestId)->whereNull('v.customer_id')))
                ->orWhereExists(fn (Builder $q) => $q->selectRaw('1')->from('commerce_customers as sc')
                    ->join('contacts as p', 'p.id', '=', 'sc.contact_id')->whereColumn('sc.id', 'v.customer_id')
                    ->where(fn (Builder $q) => collect($columns)->each(fn (string $column) => $q->orWhere('p.'.$column, 'like', $like)))));
        }

        return $query;
    }

    /** One row per customer; guests are one row per browser. */
    private function grouped(Builder $query): Builder
    {
        $guest = 'CASE WHEN v.customer_id IS NULL THEN v.id ELSE 0 END';

        return $query->selectRaw("v.customer_id, {$guest} as guest_id, MAX(c.last_message_at) as last_message_at, MAX(v.last_seen_at) as seen_at")
            ->groupBy('v.customer_id')->groupByRaw($guest);
    }

    private function count(int $workspaceId, User $agent, string $filter): int
    {
        return DB::query()->fromSub($this->grouped($this->filtered($workspaceId, $agent, ['filter' => $filter])), 'conversations')->count();
    }

    /**
     * @param  Collection<int, object>  $groups
     * @return list<array<string, mixed>>
     */
    private function present(int $workspaceId, Collection $groups): array
    {
        $visitors = StorefrontVisitor::query()->with(['customer.contact.tags', 'latestPageView'])
            ->where('workspace_id', $workspaceId)
            ->where(fn ($q) => $q->whereIn('customer_id', $groups->pluck('customer_id')->filter()->values())->orWhereIn('id', $groups->pluck('guest_id')->filter()->values()))
            ->orderByDesc('last_seen_at')->orderByDesc('id')->get()
            ->groupBy(fn (StorefrontVisitor $v): string => self::key($v->customer_id, $v->id));
        $ids = $visitors->flatten()->pluck('id');
        $chats = LiveSalesChat::query()->whereIn('visitor_id', $ids)->get()->groupBy('visitor_id');
        $latest = LiveSalesMessage::query()->whereIn('chat_id', $chats->flatten()->pluck('id'))->selectRaw('MAX(id) as id')->groupBy('chat_id')->pluck('id');
        $messages = LiveSalesMessage::query()->whereIn('id', $latest)->get()->keyBy('chat_id');
        $states = LiveSalesVisitorState::query()->whereIn('visitor_id', $ids)->get()->keyBy('visitor_id');
        $pieces = $this->sales->cartPieces($states->pluck('cart_id')->filter()->values());
        $unread = $this->sales->unreadForAgents($ids);
        $liveSince = now()->subMinutes(VisitorAnalyticsService::LIVE_MINUTES);

        return $groups->map(function (object $group) use ($visitors, $chats, $messages, $states, $pieces, $unread, $liveSince): ?array {
            $key = self::key($group->customer_id, (int) $group->guest_id);
            $devices = $visitors->get($key);
            // The browser they used last is the one that can be messaged and called.
            $current = $devices?->first();
            if (! $current) {
                return null;
            }
            $state = $states->get($current->id);
            $contact = $current->customer?->contact;
            $last = $devices->map(fn (StorefrontVisitor $v) => $messages->get($chats->get($v->id)?->first()?->id))->filter()->sortByDesc('id')->first();

            return [
                'key' => $key,
                'id' => $current->id,
                'visitor_key' => $current->visitor_key,
                'customer' => $contact?->name,
                'guest_id' => $current->customer_id ? null : $current->id,
                'city' => $current->city,
                'country' => $current->country_name ?: $current->country_code,
                'device' => $current->device,
                'online' => $current->last_seen_at?->gte($liveSince) ?? false,
                'last_seen' => $current->last_seen_at?->diffForHumans(),
                'current_path' => $state?->current_path ?? $current->latestPageView?->path,
                'checkout_status' => $state?->checkout_status ?? 'browsing',
                'cart_pieces' => (int) ($pieces->get((int) $state?->cart_id) ?? 0),
                'unread' => (int) $devices->sum(fn (StorefrontVisitor $v): int => (int) ($unread->get($v->id) ?? 0)),
                'categories' => $this->categories($contact),
                'last_message' => $last ? [
                    'id' => $last->id,
                    'sender' => $last->sender,
                    'kind' => $last->kind ?? 'text',
                    'body' => Str::limit((string) $last->body, 80),
                    'at' => $last->created_at?->toIso8601String(),
                ] : null,
            ];
        })->filter()->values()->all();
    }

    /** Identifies a conversation: the customer, or the browser while they are a guest. */
    public static function key(?int $customerId, int $visitorId): string
    {
        return $customerId ? 'c'.$customerId : 'v'.$visitorId;
    }

    /**
     * @return list<array{id: int, name: string, color: string|null}>
     */
    private function categories(?Contact $contact): array
    {
        return $contact ? $contact->tags->map(fn (ContactTag $tag): array => ['id' => $tag->id, 'name' => $tag->name, 'color' => $tag->color])->values()->all() : [];
    }

    /**
     * @param  Collection<int, string>  $paths
     * @return list<array{id: int, name: string, image: string|null}>
     */
    private function viewedProducts(int $workspaceId, Collection $paths): array
    {
        $slugs = $paths->map(fn (string $path): ?string => preg_match('#/products/([^/?\#]+)#', $path, $m) ? rawurldecode($m[1]) : null)->filter()->unique()->take(6)->values();
        $products = Product::query()->with('primaryMedia')->where('workspace_id', $workspaceId)->whereIn('slug', $slugs)->get()->keyBy('slug');

        return $slugs->map(fn (string $slug): ?Product => $products->get($slug))->filter()
            ->map(fn (Product $product): array => ['id' => $product->id, 'name' => $product->name, 'image' => $product->primaryMedia?->isImage() ? $product->primaryMedia->url : null])
            ->values()->all();
    }

    /**
     * @return array{count: int, spent: list<string>, unpaid: int, recent: list<array<string, mixed>>}
     */
    private function orders(int $workspaceId, int $contactId): array
    {
        $orders = fn () => Order::query()->where('workspace_id', $workspaceId)->where('contact_id', $contactId);

        return [
            'count' => $orders()->whereIn('status', self::SOLD_STATUSES)->count(),
            'spent' => $orders()->whereIn('status', self::SOLD_STATUSES)->selectRaw('currency, SUM(total) as total_spent')->groupBy('currency')->get()
                ->map(fn (Order $row): string => $row->currency.' '.OrderMoney::decimal(OrderMoney::minor((string) $row->total_spent)))->all(),
            'unpaid' => $orders()->where('status', 'awaiting_payment')->count(),
            'recent' => $orders()->latest('id')->limit(5)->get()->map(fn (Order $order): array => [
                'number' => $order->number,
                'status' => Str::headline((string) $order->status),
                'total' => $order->currency.' '.OrderMoney::decimal(OrderMoney::minor((string) $order->total)),
                'at' => $order->created_at?->local()->format('M j, Y'),
                'url' => route('user.commerce.orders.show', $order),
            ])->all(),
        ];
    }

    /**
     * The first other site that sent them here; links between the store's own pages do not count.
     *
     * @param  EloquentBuilder<StorefrontPageView>  $views
     */
    private function trafficSource(int $workspaceId, EloquentBuilder $views): string
    {
        foreach (StoreDomain::query()->where('workspace_id', $workspaceId)->pluck('host') as $own) {
            $views->where('referrer', 'not like', '%://'.addcslashes((string) $own, '\\%_').'%');
        }
        $referrer = $views->where('referrer', '!=', '')->oldest('viewed_at')->oldest('id')->value('referrer');
        $host = Str::lower((string) parse_url((string) $referrer, PHP_URL_HOST));

        return match (true) {
            $host === '' => __('Direct'),
            Str::contains($host, ['facebook.', 'fb.']) => 'Facebook',
            Str::contains($host, 'instagram.') => 'Instagram',
            Str::contains($host, 'google.') => 'Google',
            Str::contains($host, 'tiktok.') => 'TikTok',
            default => Str::after($host, 'www.'),
        };
    }
}
