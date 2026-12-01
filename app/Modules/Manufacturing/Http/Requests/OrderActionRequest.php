<?php

namespace App\Modules\Manufacturing\Http\Requests;

use App\Modules\Manufacturing\Models\ManufacturingOrder;
use App\Modules\Manufacturing\Models\Payment;
use App\Modules\Manufacturing\Models\ProductionStage;
use App\Modules\Manufacturing\Services\MediaService;
use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Validation\Rule;

/**
 * Staff actions on a manufacturing order. Each action checks its own permission.
 */
class OrderActionRequest extends FormRequest
{
    public function authorize(): bool
    {
        $permission = match ($this->route()->getActionMethod()) {
            'confirmPayment', 'rejectPayment', 'recordPayment' => 'manufacturing.payments.manage',
            'updateStage', 'ship', 'status' => 'manufacturing.production.manage',
            default => 'manufacturing.inquiries.view',
        };

        return (bool) $this->user()?->can($permission);
    }

    public function rules(): array
    {
        return match ($this->route()->getActionMethod()) {
            'status' => ['status' => ['required', Rule::in(ManufacturingOrder::STATUSES)]],
            'confirmPayment' => ['note' => ['nullable', 'string', 'max:1000']],
            'rejectPayment' => ['reason' => ['required', 'string', 'max:1000']],
            'recordPayment' => [
                'purpose' => ['required', Rule::in(Payment::PURPOSES)],
                'amount' => ['required', 'numeric', 'gt:0', 'max:999999999'],
                'method' => ['nullable', 'string', 'max:80'],
                'reference' => ['nullable', 'string', 'max:120'],
                'note' => ['nullable', 'string', 'max:1000'],
                'proof' => ['nullable', 'file', 'max:'.MediaService::FILE_KILOBYTES, 'extensions:'.implode(',', MediaService::PROOF_EXTENSIONS)],
            ],
            'updateStage' => [
                'status' => ['required', Rule::in(ProductionStage::STATUSES)],
                'progress' => ['nullable', 'integer', 'min:0', 'max:100'],
                'planned_start' => ['nullable', 'date'],
                'planned_end' => ['nullable', 'date', 'after_or_equal:planned_start'],
                'notes' => ['nullable', 'string', 'max:2000'],
                'customer_visible' => ['boolean'],
                'media_visible' => ['boolean'],
                'media' => ['nullable', 'array', 'max:20'],
                'media.*' => MediaService::fileRules(true),
            ],
            'ship' => [
                'carrier' => ['required', 'string', 'max:120'],
                'tracking_number' => ['nullable', 'string', 'max:120'],
                'tracking_url' => ['nullable', 'url:https,http', 'max:500'],
                'cartons' => ['nullable', 'integer', 'min:1', 'max:100000'],
                'notes' => ['nullable', 'string', 'max:2000'],
                'documents' => ['nullable', 'array', 'max:10'],
                'documents.*' => MediaService::fileRules(false),
            ],
            default => [],
        };
    }
}
