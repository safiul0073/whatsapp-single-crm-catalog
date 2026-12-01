<?php

namespace App\Modules\Manufacturing\Services;

use App\Models\User;
use App\Modules\Commerce\Models\StoreOrderSetting;
use App\Modules\Commerce\Services\OrderMoney;
use App\Modules\Commerce\Storefront\Models\Customer;
use App\Modules\Manufacturing\Jobs\NotifyManufacturingEvent;
use App\Modules\Manufacturing\Models\Inquiry;
use App\Modules\Manufacturing\Models\InquiryEvent;
use App\Modules\Manufacturing\Models\ManufacturingSetting;
use App\Modules\Manufacturing\Models\ProductType;
use App\Modules\Workspaces\Models\Workspace;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;

class InquiryService
{
    /**
     * Allowed status moves. Quoting goes through QuotationService::send and the customer's
     * answer through QuotationService::respond; staff use transition() for the rest.
     */
    public const TRANSITIONS = [
        Inquiry::SUBMITTED => [Inquiry::UNDER_REVIEW, Inquiry::COSTING, Inquiry::QUOTED, Inquiry::CANCELLED],
        Inquiry::UNDER_REVIEW => [Inquiry::COSTING, Inquiry::QUOTED, Inquiry::CANCELLED],
        Inquiry::COSTING => [Inquiry::UNDER_REVIEW, Inquiry::QUOTED, Inquiry::CANCELLED],
        Inquiry::QUOTED => [Inquiry::COSTING, Inquiry::ACCEPTED, Inquiry::REJECTED, Inquiry::REVISION_REQUESTED, Inquiry::CANCELLED],
        Inquiry::REVISION_REQUESTED => [Inquiry::COSTING, Inquiry::QUOTED, Inquiry::CANCELLED],
        Inquiry::ACCEPTED => [],
        Inquiry::REJECTED => [Inquiry::COSTING],
        Inquiry::CANCELLED => [],
    ];

    public const STAFF_STATUSES = [Inquiry::UNDER_REVIEW, Inquiry::COSTING, Inquiry::CANCELLED];

    public function __construct(private ManufacturingNumberService $numbers, private InquiryFileService $files, private ManufacturingRoleService $roles) {}

    public function enabled(int $workspaceId): bool
    {
        return (bool) ManufacturingSetting::query()->where('workspace_id', $workspaceId)->value('enabled');
    }

    /**
     * Creates an inquiry from the storefront. Replaying the same submission reference returns
     * the inquiry already created instead of a duplicate.
     *
     * @param  array<string, mixed>  $data
     * @param  array<string, list<UploadedFile>>  $files
     */
    public function create(Customer $customer, array $data, array $files, string $submissionReference): Inquiry
    {
        $existing = Inquiry::query()->where('workspace_id', $customer->workspace_id)->where('submission_reference', $submissionReference)->first();
        if ($existing) {
            return $existing;
        }

        $workspaceId = (int) $customer->workspace_id;
        $settings = ManufacturingSetting::forWorkspace($workspaceId);
        $type = isset($data['product_type_id']) ? ProductType::query()->where('workspace_id', $workspaceId)->where('active', true)->find($data['product_type_id']) : null;
        $breakdown = $this->normaliseBreakdown($data['size_breakdown'] ?? []);
        $total = array_sum(array_column($breakdown, 'qty'));
        $minimum = (int) ($type?->min_qty ?? $settings->default_min_qty);
        if ($total < $minimum) {
            throw ValidationException::withMessages(['size_breakdown' => __('The minimum order is :min pieces.', ['min' => $minimum])]);
        }
        $currency = StoreOrderSetting::catalogCurrency($workspaceId);
        $precision = (new StoreOrderSetting(['currency' => $currency]))->precision();

        $inquiry = DB::transaction(function () use ($customer, $data, $files, $submissionReference, $workspaceId, $type, $breakdown, $total, $currency, $precision): Inquiry {
            $inquiry = Inquiry::query()->create([
                'workspace_id' => $workspaceId,
                'number' => $this->numbers->next($workspaceId, 'inquiry'),
                'submission_reference' => $submissionReference,
                'customer_id' => $customer->id,
                'contact_id' => $customer->contact_id,
                'product_type_id' => $type?->id,
                'product_name' => $type?->name ?? trim((string) $data['product_name']),
                'fabric' => $data['fabric'] ?? null,
                'gsm' => $data['gsm'] ?? null,
                'colors' => array_values(array_unique(array_column($breakdown, 'color'))),
                'size_breakdown' => $breakdown,
                'total_qty' => $total,
                'customization' => array_values($data['customization'] ?? []),
                'target_price_minor' => filled($data['target_price'] ?? null) ? OrderMoney::minor((string) $data['target_price'], $precision) : null,
                'currency' => $currency,
                'required_by' => $data['required_by'] ?? null,
                'delivery_destination' => $data['delivery_destination'] ?? null,
                'notes' => $data['notes'] ?? null,
                'status' => Inquiry::SUBMITTED,
            ]);
            $this->files->storeMany($inquiry, $files, 'customer', $customer->id);
            $this->event($inquiry, 'submitted', __('Inquiry :number received', ['number' => $inquiry->number]), 'customer', 'customer', $customer->id);

            return $inquiry;
        });

        return $inquiry;
    }

    public function assign(Inquiry $inquiry, ?User $merchandiser, User $actor): Inquiry
    {
        if ($merchandiser && ! $this->roles->canWorkOn($merchandiser, Workspace::query()->findOrFail($inquiry->workspace_id))) {
            throw ValidationException::withMessages(['assigned_to' => __('This team member cannot work on manufacturing inquiries.')]);
        }

        return DB::transaction(function () use ($inquiry, $merchandiser, $actor): Inquiry {
            $inquiry->update(['assigned_to' => $merchandiser?->id, 'assigned_at' => $merchandiser ? now() : null]);
            if ($inquiry->status === Inquiry::SUBMITTED && $merchandiser) {
                $inquiry->update(['status' => Inquiry::UNDER_REVIEW]);
            }
            $this->event(
                $inquiry,
                'assigned',
                $merchandiser ? __('Assigned to :name', ['name' => $merchandiser->name]) : __('Unassigned'),
                'internal',
                'staff',
                $actor->id,
                ['assigned_to' => $merchandiser?->id],
            );
            if ($merchandiser) {
                $this->event($inquiry, 'merchandiser_assigned', __('A merchandiser is reviewing your inquiry'), 'customer', 'staff', $actor->id);
            }

            return $inquiry->refresh();
        });
    }

    public function transition(Inquiry $inquiry, string $status, string $actorType, ?int $actorId, ?string $note = null): Inquiry
    {
        if (! in_array($status, self::TRANSITIONS[$inquiry->status] ?? [], true)) {
            throw ValidationException::withMessages(['status' => __('An inquiry that is :from cannot move to :to.', ['from' => str_replace('_', ' ', $inquiry->status), 'to' => str_replace('_', ' ', $status)])]);
        }

        return DB::transaction(function () use ($inquiry, $status, $actorType, $actorId, $note): Inquiry {
            $inquiry->update(['status' => $status]);
            $this->event($inquiry, 'status_'.$status, $this->statusLabel($status), 'customer', $actorType, $actorId, array_filter(['note' => $note]));

            return $inquiry;
        });
    }

    /**
     * @param  array<string, mixed>  $meta
     */
    public function event(Inquiry $inquiry, string $key, string $label, string $visibility, ?string $actorType = null, ?int $actorId = null, array $meta = []): InquiryEvent
    {
        $event = $inquiry->events()->create([
            'key' => $key,
            'label' => $label,
            'visibility' => $visibility,
            'actor_type' => $actorType,
            'actor_id' => $actorId,
            'meta' => $meta ?: null,
        ]);
        NotifyManufacturingEvent::dispatch($event->id)->afterCommit();

        return $event;
    }

    public function statusLabel(string $status): string
    {
        return match ($status) {
            Inquiry::SUBMITTED => __('Submitted'),
            Inquiry::UNDER_REVIEW => __('Under review'),
            Inquiry::COSTING => __('Preparing your quotation'),
            Inquiry::QUOTED => __('Quotation sent'),
            Inquiry::REVISION_REQUESTED => __('Revision requested'),
            Inquiry::ACCEPTED => __('Quotation accepted'),
            Inquiry::REJECTED => __('Quotation declined'),
            Inquiry::CANCELLED => __('Cancelled'),
            default => ucfirst(str_replace('_', ' ', $status)),
        };
    }

    /**
     * Merges duplicate colour/size rows and drops empty ones.
     *
     * @param  array<int, array{color?: string|null, size?: string|null, qty?: int|string|null}>  $rows
     * @return list<array{color: string, size: string, qty: int}>
     */
    public function normaliseBreakdown(array $rows): array
    {
        $merged = [];
        foreach ($rows as $row) {
            $qty = (int) ($row['qty'] ?? 0);
            if ($qty <= 0) {
                continue;
            }
            $color = trim((string) ($row['color'] ?? '')) ?: 'Default';
            $size = trim((string) ($row['size'] ?? ''));
            $key = mb_strtolower($color).'|'.mb_strtolower($size);
            $merged[$key] ??= ['color' => $color, 'size' => $size, 'qty' => 0];
            $merged[$key]['qty'] += $qty;
        }

        return array_values($merged);
    }
}
