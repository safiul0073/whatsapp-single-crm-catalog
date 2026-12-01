<?php

namespace App\Modules\Manufacturing\AiTools;

use App\Modules\Commerce\Services\StorefrontUrl;
use App\Modules\Manufacturing\Models\Inquiry;
use App\Modules\Manufacturing\Services\InquiryPresenter;
use Illuminate\Contracts\JsonSchema\JsonSchema;
use Illuminate\Support\Arr;
use Laravel\Ai\Contracts\Tool;
use Laravel\Ai\Tools\Request;

/**
 * Status of the chatting customer's own manufacturing inquiries. Only answers when the chat comes from a known
 * contact (a WhatsApp or social conversation), and only for inquiries linked to that contact, so a typed
 * inquiry number alone never reveals someone else's order. Built on the customer allow-list presenter.
 */
class InquiryStatusTool implements Tool
{
    public function __construct(public int $workspaceId, public ?int $contactId) {}

    public function description(): string
    {
        return 'Look up the status of the customer\'s own custom manufacturing inquiries and orders (numbers like MFG-00012 or MO-00003): quotation, samples, payments due, production progress and shipment tracking. Pass the number when the customer gives one.';
    }

    public function schema(JsonSchema $schema): array
    {
        return [
            'number' => $schema->string()->description('Optional inquiry (MFG-…) or order (MO-…) number.'),
        ];
    }

    public function handle(Request $request): string
    {
        $account = app(StorefrontUrl::class)->path($this->workspaceId, 'account/manufacturing');
        if ($this->contactId === null) {
            return json_encode(['verified' => false, 'message' => 'This chat cannot confirm who the customer is. Ask them to log in and open their inquiries at '.$account.', or to message the store on WhatsApp from the number they used for the inquiry.'], JSON_UNESCAPED_SLASHES);
        }
        $number = strtoupper(trim((string) $request->string('number')));
        $query = Inquiry::query()->where('workspace_id', $this->workspaceId)->where('contact_id', $this->contactId);
        if ($number !== '') {
            $query->where(fn ($q) => $q->where('number', $number)->orWhereHas('order', fn ($order) => $order->where('number', $number)));
        }
        $inquiries = $query->latest('id')->limit($number !== '' ? 1 : 5)
            ->with(['files', 'events', 'quotations', 'samples.media', 'order.stages.media', 'order.shipments.media', 'payments', 'messages'])->get();
        if ($inquiries->isEmpty()) {
            return json_encode(['verified' => true, 'found' => false, 'message' => $number !== ''
                ? 'No inquiry or order '.$number.' is linked to this customer\'s number. Ask them to check the number or log in at '.$account.'.'
                : 'This customer has no custom manufacturing inquiries yet.'], JSON_UNESCAPED_SLASHES);
        }
        $presenter = app(InquiryPresenter::class);

        return json_encode(['verified' => true, 'found' => true, 'inquiries' => $inquiries->map(fn (Inquiry $inquiry): array => $this->compact($presenter->detail($inquiry), $account))->all()], JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE | JSON_PRETTY_PRINT);
    }

    /**
     * @param  array<string, mixed>  $detail
     * @return array<string, mixed>
     */
    private function compact(array $detail, string $account): array
    {
        $order = $detail['order'];
        $quotation = $detail['quotations'][0] ?? null;

        return array_filter([
            'number' => $detail['number'],
            'status' => $detail['status_label'],
            'product' => $detail['product_name'].' × '.$detail['total_qty'].' pcs',
            'required_by' => $detail['required_by'],
            'latest_quotation' => $quotation ? Arr::only($quotation, ['number', 'status', 'total', 'currency', 'valid_until', 'lead_time_days']) : null,
            'samples' => array_map(fn (array $sample): array => Arr::only($sample, ['number', 'status', 'courier', 'tracking_number']), $detail['samples']),
            'order' => $order ? [
                ...Arr::only($order, ['number', 'status_label', 'total', 'paid', 'balance', 'percent_complete', 'expected_ship_date']),
                'stages' => array_map(fn (array $stage): string => $stage['label'].': '.$stage['status'].($stage['progress'] ? ' ('.$stage['progress'].'%)' : ''), $order['stages']),
                'shipments' => array_map(fn (array $shipment): array => Arr::only($shipment, ['carrier', 'tracking_number', 'tracking_url', 'shipped_at', 'delivered_at']), $order['shipments']),
            ] : null,
            'payment_due_now' => $detail['dues'],
            'recent_updates' => array_slice(array_reverse(array_map(fn (array $event): string => $event['label'], $detail['timeline'])), 0, 5),
            'unread_messages_from_merchandiser' => $detail['unread_messages'],
            'details_link' => $account.'/'.rawurlencode($detail['number']),
        ], fn ($value): bool => $value !== null && $value !== []);
    }
}
