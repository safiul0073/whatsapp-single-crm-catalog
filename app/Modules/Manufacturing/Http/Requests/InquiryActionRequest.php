<?php

namespace App\Modules\Manufacturing\Http\Requests;

use App\Modules\Manufacturing\Models\CostingLine;
use App\Modules\Manufacturing\Models\FabricPlan;
use App\Modules\Manufacturing\Models\InquiryFile;
use App\Modules\Manufacturing\Services\FabricConsumptionService;
use App\Modules\Manufacturing\Services\InquiryFileService;
use App\Modules\Manufacturing\Services\InquiryService;
use App\Modules\Manufacturing\Services\MediaService;
use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Validation\Rule;

/**
 * Staff actions on one inquiry. Each action checks its own permission.
 */
class InquiryActionRequest extends FormRequest
{
    public function authorize(): bool
    {
        $permission = match ($this->route()->getActionMethod()) {
            'assign' => 'manufacturing.inquiries.assign',
            'status', 'upload', 'deleteFile' => 'manufacturing.inquiries.manage',
            'saveFabric', 'storeCosting' => 'manufacturing.costing.manage',
            'storeQuotation', 'updateQuotation', 'sendQuotation' => 'manufacturing.quotations.manage',
            'requestSample', 'priceSample', 'dispatchSample', 'cancelSample' => 'manufacturing.samples.manage',
            'postMessage' => 'manufacturing.messages.reply',
            default => 'manufacturing.inquiries.view',
        };

        return (bool) $this->user()?->can($permission);
    }

    public function rules(): array
    {
        return match ($this->route()->getActionMethod()) {
            'assign' => ['assigned_to' => ['nullable', 'integer']],
            'status' => [
                'status' => ['required', Rule::in(InquiryService::STAFF_STATUSES)],
                'note' => ['nullable', 'string', 'max:1000'],
            ],
            'upload' => [
                'kind' => ['required', Rule::in(InquiryFile::KINDS)],
                'files' => ['required', 'array', 'max:'.InquiryFileService::MAX_FILES],
                'files.*' => ['file', 'max:'.InquiryFileService::MAX_KILOBYTES, 'extensions:'.implode(',', InquiryFileService::EXTENSIONS)],
            ],
            'saveFabric' => [
                'garment' => ['required', Rule::in(FabricConsumptionService::garments())],
                'unit' => ['required', Rule::in(FabricPlan::UNITS)],
                'method' => ['required', Rule::in(FabricPlan::METHODS)],
                'gsm' => ['nullable', 'integer', 'min:30', 'max:1500'],
                'length_cm' => ['nullable', 'required_if:method,measure', 'numeric', 'min:1', 'max:400'],
                'width_cm' => ['nullable', 'required_if:method,measure', 'numeric', 'min:1', 'max:300'],
                'sleeve_cm' => ['nullable', 'numeric', 'min:0', 'max:150'],
                'extra_percent' => ['nullable', 'numeric', 'min:0', 'max:200'],
                'wastage_percent' => ['required', 'numeric', 'min:0', 'max:100'],
                'fabric_width_cm' => ['nullable', 'required_if:unit,m', 'required_if:method,marker', 'numeric', 'min:30', 'max:400'],
                'price' => ['nullable', 'numeric', 'min:0', 'max:99999999'],
                'sleeve_width_cm' => ['nullable', 'numeric', 'min:0', 'max:100'],
                'panels' => ['nullable', 'array', 'max:40'],
                'panels.*.name' => ['nullable', 'string', 'max:60'],
                'panels.*.length' => ['nullable', 'numeric', 'min:0', 'max:1000'],
                'panels.*.width' => ['nullable', 'numeric', 'min:0', 'max:1000'],
                'panels.*.count' => ['nullable', 'integer', 'min:0', 'max:100'],
                'marker_length_cm' => ['nullable', 'required_if:method,marker', 'numeric', 'min:1', 'max:5000'],
                'marker_pieces' => ['nullable', 'required_if:method,marker', 'integer', 'min:1', 'max:1000'],
                'sample_weight_g' => ['nullable', 'required_if:method,sample', 'numeric', 'min:1', 'max:20000'],
                'cut_loss_percent' => ['nullable', 'numeric', 'min:0', 'max:80'],
                'grade_percent' => ['nullable', 'numeric', 'min:0', 'max:30'],
                'overrides' => ['nullable', 'array', 'max:100'],
                'overrides.*.size' => ['nullable', 'string', 'max:20'],
                'overrides.*.value' => ['nullable', 'numeric', 'min:0', 'max:20000'],
                'use_in_costing' => ['nullable', 'boolean'],
            ],
            'storeCosting' => [
                'quantity' => ['required', 'integer', 'min:1', 'max:10000000'],
                'margin_percent' => ['required', 'numeric', 'min:0', 'max:500'],
                'notes' => ['nullable', 'string', 'max:2000'],
                'lines' => ['required', 'array', 'min:1', 'max:60'],
                'lines.*.category' => ['required', Rule::in(CostingLine::CATEGORIES)],
                'lines.*.description' => ['nullable', 'string', 'max:255'],
                'lines.*.basis' => ['required', Rule::in(CostingLine::BASES)],
                'lines.*.qty' => ['required', 'numeric', 'min:0', 'max:1000000'],
                'lines.*.unit_cost' => ['required', 'numeric', 'min:0', 'max:99999999'],
            ],
            'storeQuotation', 'updateQuotation' => [
                'costing_id' => ['nullable', 'integer'],
                'items' => ['required', 'array', 'min:1', 'max:50'],
                'items.*.description' => ['required', 'string', 'max:255'],
                'items.*.quantity' => ['required', 'integer', 'min:1', 'max:10000000'],
                'items.*.unit_price' => ['required', 'numeric', 'min:0', 'max:99999999'],
                'discount' => ['nullable', 'numeric', 'min:0', 'max:999999999'],
                'valid_until' => ['required', 'date', 'after_or_equal:today'],
                'lead_time_days' => ['nullable', 'integer', 'min:1', 'max:730'],
                'terms' => ['nullable', 'string', 'max:5000'],
            ],
            'requestSample' => ['notes' => ['nullable', 'string', 'max:2000']],
            'priceSample' => [
                'fee' => ['required', 'numeric', 'min:0', 'max:99999999'],
                'staff_note' => ['nullable', 'string', 'max:2000'],
            ],
            'dispatchSample' => [
                'courier' => ['nullable', 'string', 'max:120'],
                'tracking_number' => ['nullable', 'string', 'max:120'],
                'media' => ['nullable', 'array', 'max:20'],
                'media.*' => MediaService::fileRules(true),
            ],
            'postMessage' => [
                'body' => ['nullable', 'string', 'max:5000'],
                'internal' => ['boolean'],
                'attachments' => ['nullable', 'array', 'max:10'],
                'attachments.*' => MediaService::fileRules(false),
            ],
            default => [],
        };
    }
}
