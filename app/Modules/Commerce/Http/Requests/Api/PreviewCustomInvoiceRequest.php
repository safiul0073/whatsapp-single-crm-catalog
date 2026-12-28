<?php

namespace App\Modules\Commerce\Http\Requests\Api;

use App\Modules\Commerce\Http\Requests\SaveCustomInvoiceRequest;

/** Asks for the totals of an invoice that is still being written, so names and prices may be missing. */
class PreviewCustomInvoiceRequest extends SaveCustomInvoiceRequest
{
    public function rules(): array
    {
        return [
            ...array_intersect_key(self::invoiceRules(), array_flip([
                'items', 'items.*.product_id', 'items.*.variant_id', 'items.*.quantity', 'discount_amount', 'tax_amount', 'shipping_amount',
            ])),
            'items.*.unit_price' => ['nullable', 'numeric', 'min:0', 'max:9999999999'],
            'invoice_id' => ['nullable', 'integer'],
        ];
    }
}
