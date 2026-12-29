<?php

namespace App\Modules\Commerce\Storefront\Services;

use App\Modules\Commerce\Models\CustomInvoice;
use App\Modules\Commerce\Models\CustomInvoiceItem;
use App\Modules\Commerce\Models\Order;
use App\Modules\Commerce\Models\OrderGroup;
use App\Modules\Commerce\Models\OrderItem;
use App\Modules\Commerce\Models\StoreOrderSetting;
use App\Modules\Commerce\Services\OrderDocumentPresenter;
use App\Modules\Commerce\Services\OrderMoney;
use App\Modules\Commerce\Services\OrderSectionTotals;
use App\Modules\Commerce\Storefront\Models\StorefrontSetting;
use App\Modules\Workspaces\Models\Workspace;
use Closure;

class InvoiceService
{
    private const MAX_TOTAL_ROWS = 6;

    public function pdf(Order $order): string
    {
        $order->loadMissing([
            'groups',
            'items.variant.color.swatchMedia',
            'items.variant.media',
            'items.variant.product.primaryMedia',
            'items.variant.product.gallery.media',
        ]);

        $precision = (new StoreOrderSetting(['currency' => $order->currency]))->precision();
        $currency = (string) ($order->currency ?: 'USD');
        $fmt = $this->formatter($precision, $currency);

        $order->ensureInvoice();
        $order->loadMissing('payments');

        $addr = is_array($order->shipping_address) ? $order->shipping_address : [];
        $cust = is_array($order->customer_snapshot) ? $order->customer_snapshot : [];
        $customerName = (string) ($cust['name'] ?? $addr['name'] ?? 'Customer');
        $customerPhone = (string) ($cust['phone'] ?? $addr['phone'] ?? '');
        $customerEmail = (string) ($cust['email'] ?? $addr['email'] ?? '');
        $hasDiscount = OrderMoney::minor($order->discount_amount ?? 0, $order->moneyPrecision()) > 0;

        return $this->render($order->workspace_id, [
            'number' => (string) $order->invoice_number,
            'date' => $order->created_at ? $order->created_at->format('d M Y') : now()->format('d M Y'),
            'reference' => 'Order: '.$this->truncate((string) $order->number, 24),
            'status' => 'Payment: '.strtoupper(str_replace('_', ' ', (string) $order->payment_state)),
            'is_paid' => in_array((string) $order->payment_state, ['paid', 'completed'], true),
            'bill_to' => ['name' => $customerName, 'lines' => array_values(array_filter([$customerPhone !== '' ? 'Phone: '.$customerPhone : null, $customerEmail !== '' ? $customerEmail : null]))],
            'ship_to' => ['label' => 'SHIP TO', 'name' => (string) ($addr['name'] ?? $customerName), 'lines' => array_values(array_filter([
                (string) ($addr['line1'] ?? ''),
                (string) ($addr['line2'] ?? ''),
                trim(implode(', ', array_filter([$addr['city'] ?? null, $addr['state'] ?? null, $addr['postal_code'] ?? null, $addr['country'] ?? null]))),
            ], fn (string $line): bool => $line !== ''))],
            'notes_label' => 'PAYMENT INSTRUCTIONS',
            'notes' => trim((string) $order->payment_instructions),
            'totals' => [
                ...$this->sectionRows($order, $fmt),
                ['Discount:', ($hasDiscount ? '-' : '').$fmt($order->discount_amount), 'F1', $hasDiscount ? [0.10, 0.50, 0.30] : [0.07, 0.09, 0.15]],
            ],
            'total' => $fmt($order->total),
            'after_total' => [
                ['Paid:', $fmt($order->paidAmount()), 'F1', [0.10, 0.50, 0.30]],
                ['Balance due:', $fmt($order->balanceDue()), 'F2', [0.07, 0.09, 0.15]],
            ],
            'url' => $order->invoiceUrl(),
        ], $this->buildInvoiceRows($order, $precision, $currency));
    }

    /**
     * What the wholesale packs and the Open Deals items cost, each with its own shipping; one subtotal and one
     * shipping line for orders that cannot be split.
     *
     * @return list<array{0: string, 1: string, 2: string, 3: array{0: float, 1: float, 2: float}}>
     */
    private function sectionRows(Order $order, Closure $fmt): array
    {
        $dark = [0.07, 0.09, 0.15];
        $sections = OrderSectionTotals::forOrder($order);
        if ($sections === null) {
            return [['Subtotal:', $fmt($order->subtotal), 'F2', $dark], ['Shipping:', $fmt($order->shipping_amount), 'F1', $dark]];
        }
        $rows = [];
        if ($sections['wholesale']) {
            $rows[] = ['Wholesale packs:', $fmt($sections['wholesale']['total']), 'F2', $dark];
            $rows[] = ['Shipping:', 'Included', 'F1', $dark];
        }
        if ($deals = $sections['open_deals']) {
            $rows[] = ['Open Deals:', $fmt($deals['subtotal']), 'F2', $dark];
            $rows[] = [$deals['weight_kg'] === null ? 'Shipping:' : 'Shipping ('.$deals['weight_kg'].' kg):', $deals['shipping'] === null ? 'Awaiting quote' : ($deals['free_shipping'] ? 'Free' : $fmt($deals['shipping'])), 'F1', $dark];
            if ($deals['total'] !== null) {
                $rows[] = ['Open Deals total:', $fmt($deals['total']), 'F2', $dark];
            }
        }

        return $rows;
    }

    /**
     * Renders an owner-made custom invoice with the same layout as order invoices.
     */
    public function customPdf(CustomInvoice $invoice): string
    {
        $invoice->loadMissing(['items.variant.product.primaryMedia', 'items.product.primaryMedia']);
        $precision = $invoice->moneyPrecision();
        $fmt = $this->formatter($precision, (string) $invoice->currency);
        $minor = fn ($amount): int => OrderMoney::minor($amount ?? 0, $precision);

        $rows = $invoice->items->map(fn (CustomInvoiceItem $item): array => [
            'title' => (string) $item->name,
            'subtitle' => (string) ($item->description ?? ($item->product_id ? 'Catalog item' : 'Custom item')),
            'breakdown' => '',
            'type_label' => $item->product_id ? 'Product' : 'Custom',
            'qty' => $item->quantity.' pc(s)',
            'unit_price' => $fmt($item->unit_price),
            'line_total' => $fmt($item->line_total),
            'image_url' => $this->customItemImageUrl($item),
        ])->all();

        $totals = [['Subtotal:', $fmt($invoice->subtotal), 'F2', [0.07, 0.09, 0.15]]];
        if ($minor($invoice->discount_amount) > 0) {
            $totals[] = ['Discount:', '-'.$fmt($invoice->discount_amount), 'F1', [0.10, 0.50, 0.30]];
        }
        if ($minor($invoice->tax_amount) > 0) {
            $totals[] = ['Tax:', $fmt($invoice->tax_amount), 'F1', [0.07, 0.09, 0.15]];
        }
        if ($minor($invoice->shipping_amount) > 0) {
            $totals[] = ['Shipping:', $fmt($invoice->shipping_amount), 'F1', [0.07, 0.09, 0.15]];
        }
        $isPaid = $invoice->status === CustomInvoice::PAID;

        return $this->render($invoice->workspace_id, [
            'number' => (string) $invoice->number,
            'date' => ($invoice->due_date ?? $invoice->issued_at ?? $invoice->created_at ?? now())->format('d M Y'),
            'reference' => '',
            'status' => 'Status: '.strtoupper($invoice->status),
            'is_paid' => $isPaid,
            'bill_to' => ['name' => (string) $invoice->bill_to_name, 'lines' => array_values(array_filter([
                $invoice->bill_to_phone ? 'Phone: '.$invoice->bill_to_phone : null,
                $invoice->bill_to_email,
            ]))],
            'ship_to' => ['label' => 'ADDRESS', 'name' => (string) $invoice->bill_to_name, 'lines' => array_values(array_filter(array_map('trim', preg_split('/\R/', (string) $invoice->bill_to_address) ?: [])))],
            'notes_label' => 'NOTES',
            'notes' => trim((string) $invoice->notes),
            'totals' => $totals,
            'total' => $fmt($invoice->total),
            'after_total' => [
                ['Paid:', $fmt($isPaid ? $invoice->total : 0), 'F1', [0.10, 0.50, 0.30]],
                ['Balance due:', $fmt($isPaid || $invoice->status === CustomInvoice::CANCELLED ? 0 : $invoice->total), 'F2', [0.07, 0.09, 0.15]],
            ],
            'url' => $invoice->publicUrl(),
        ], $rows);
    }

    /**
     * The packing slip as an A4 PDF, one row per product colour and pack size, the same grouping as the printable slip.
     */
    public function packingSlipPdf(Order $order): string
    {
        $order->loadMissing([
            'contact',
            'boxes.group',
            'boxes.contents.item.variant.media', 'boxes.contents.item.variant.color.swatchMedia', 'boxes.contents.item.variant.product.primaryMedia', 'boxes.contents.item.variant.product.gallery.media',
        ]);
        $presenter = app(OrderDocumentPresenter::class);
        $boxes = $presenter->boxes($order);
        $tiles = $presenter->packTiles($order);

        $rows = [];
        foreach ($tiles->groupBy(fn (array $tile) => $tile['item']->product_name) as $productName => $productTiles) {
            foreach ($productTiles->groupBy(fn (array $tile) => $tile['color'].'|'.$tile['quantities']->implode(':')) as $cardTiles) {
                $first = $cardTiles->first();
                $packs = $cardTiles->count();
                $packed = $cardTiles->filter(fn (array $tile) => $tile['box']->packed_at !== null)->count();
                $rows[] = [
                    'title' => (string) $productName,
                    'subtitle' => (filled($first['color']) ? $first['color'] : 'No color').' · '.$first['sizes']->first().'-'.$first['sizes']->last().' · '.$first['quantities']->implode(':').' per pack',
                    'packs' => $packs.' '.($packs === 1 ? 'pack' : 'packs').' · '.$presenter->packNumbers($cardTiles->pluck('number')),
                    'pieces' => $cardTiles->sum('pieces').' pcs',
                    'packed' => $packed.' / '.$packs,
                    'is_packed' => $packed === $packs,
                    'image_url' => $this->resolveItemImageUrl($first['item']),
                ];
            }
        }

        $customer = $presenter->customer($order);
        $document = [
            'number' => (string) $order->number,
            'date' => $order->created_at?->format('M j, Y') ?? '',
            'customer' => array_values(array_filter([(string) ($customer['name'] ?? 'Customer'), (string) ($customer['phone'] ?? '')])),
            'ship_to' => $presenter->shipTo($order)->all() ?: ['Counter pickup'],
            'summary' => $tiles->count().' packs · '.(int) $boxes->flatMap->contents->sum('quantity').' pcs · '.$boxes->whereNotNull('packed_at')->count().' / '.$boxes->count().' boxes packed',
        ];
        $chunks = $rows === [] ? [[]] : array_merge([array_slice($rows, 0, 8)], array_chunk(array_slice($rows, 8), 11));

        return $this->assemble($order->workspace_id, $rows, $chunks, fn (array $store, ?array $logo, array $pageRows, int $pageIndex, int $totalPages, array $imageUrlToName): string => $this->renderPackingSlipPage($document, $store, $logo, $pageRows, $pageIndex, $totalPages, $imageUrlToName));
    }

    /**
     * @param  array{number: string, date: string, customer: list<string>, ship_to: list<string>, summary: string}  $document
     * @param  array{name: string, address: string, email: string, tax_id: string}  $store
     * @param  array{name: string, w: float, h: float}|null  $logo
     * @param  array<int, array{title: string, subtitle: string, packs: string, pieces: string, packed: string, is_packed: bool, image_url: ?string}>  $rows
     * @param  array<string, string>  $imageUrlToName
     */
    private function renderPackingSlipPage(array $document, array $store, ?array $logo, array $rows, int $pageIndex, int $totalPages, array $imageUrlToName): string
    {
        $dark = [0.07, 0.09, 0.15];
        $muted = [0.30, 0.35, 0.43];
        $ops = ['0.07 0.09 0.15 rg 0 836 595 6 re f'];

        if ($logo) {
            $ops[] = 'q '.$logo['w'].' 0 0 '.$logo['h'].' 40 '.(826 - $logo['h']).' cm /'.$logo['name'].' Do Q';
            $ops[] = $this->text(40, 826 - $logo['h'] - 12, $this->truncate($store['name'], 40), 'F2', 10.5, $dark);
        } else {
            $ops[] = $this->text(40, 806, $this->truncate($store['name'], 30), 'F2', 20, $dark);
        }
        $ops[] = $this->text(380, 806, 'PACKING SLIP', 'F2', 20, $dark);
        $ops[] = $this->text(380, 788, $this->truncate($document['number'], 28), 'F2', 10, $dark);
        $ops[] = $this->text(380, 774, 'Date: '.$document['date'], 'F1', 9, $muted);
        $ops[] = $this->text(380, 761, 'Page '.($pageIndex + 1).' of '.$totalPages, 'F1', 8, [0.50, 0.55, 0.62]);
        $ops[] = '0.86 0.88 0.91 RG 0.7 w 40 738 m 555 738 l S';

        $y = 730;
        if ($pageIndex === 0) {
            $ops[] = '0.97 0.98 0.99 rg 0.86 0.88 0.91 RG 0.7 w 40 632 250 90 re B';
            $ops[] = '0.97 0.98 0.99 rg 0.86 0.88 0.91 RG 0.7 w 305 632 250 90 re B';
            $ops[] = $this->text(50, 707, 'CUSTOMER', 'F2', 8, [0.40, 0.45, 0.55]);
            $lineY = 691;
            foreach (array_slice($document['customer'], 0, 2) as $index => $line) {
                $ops[] = $this->text(50, $lineY, $this->truncate($line, 40), $index === 0 ? 'F2' : 'F1', $index === 0 ? 10 : 9, $index === 0 ? $dark : [0.25, 0.30, 0.38]);
                $lineY -= 14;
            }
            $ops[] = $this->text(50, 645, $this->truncate($document['summary'], 46), 'F2', 8.5, [0.15, 0.25, 0.45]);
            $ops[] = $this->text(315, 707, 'SHIP TO', 'F2', 8, [0.40, 0.45, 0.55]);
            $lineY = 691;
            foreach (array_slice($document['ship_to'], 0, 5) as $line) {
                $ops[] = $this->text(315, $lineY, $this->truncate((string) $line, 44), 'F1', 9, [0.25, 0.30, 0.38]);
                $lineY -= 13;
            }
            $y = 612;
        }

        $ops[] = '0.12 0.16 0.23 rg 40 '.($y - 22).' 515 22 re f';
        $ops[] = $this->text(48, $y - 14, 'ITEM / COLOR / SIZES', 'F2', 8.5, [1, 1, 1]);
        $ops[] = $this->text(345, $y - 14, 'PACKS', 'F2', 8.5, [1, 1, 1]);
        $ops[] = $this->text(445, $y - 14, 'PIECES', 'F2', 8.5, [1, 1, 1]);
        $ops[] = $this->text(500, $y - 14, 'PACKED', 'F2', 8.5, [1, 1, 1]);
        $y -= 22;

        if ($rows === [] && $pageIndex === 0) {
            $ops[] = $this->text(48, $y - 24, 'No boxes have been created for this order yet.', 'F1', 9, $muted);
        }
        foreach ($rows as $index => $row) {
            $rowHeight = 52;
            $nextY = $y - $rowHeight;
            if ($index % 2 === 1) {
                $ops[] = '0.98 0.985 0.995 rg 40 '.$nextY.' 515 '.$rowHeight.' re f';
            }
            $ops[] = '0.88 0.90 0.93 RG 0.5 w 40 '.$nextY.' 515 '.$rowHeight.' re S';
            $imageName = $row['image_url'] ? ($imageUrlToName[$row['image_url']] ?? null) : null;
            if ($imageName) {
                $ops[] = 'q 44 0 0 44 48 '.($nextY + 4).' cm /'.$imageName.' Do Q';
            } else {
                $ops[] = '0.94 0.95 0.97 rg 0.82 0.85 0.90 RG 0.5 w 48 '.($nextY + 4).' 44 44 re B';
            }
            $ops[] = $this->text(102, $y - 20, $this->truncate($row['title'], 46), 'F2', 9, $dark);
            $ops[] = $this->text(102, $y - 34, $this->truncate($row['subtitle'], 56), 'F1', 8, [0.25, 0.30, 0.38]);
            $ops[] = $this->text(345, $y - 28, $this->truncate($row['packs'], 22), 'F1', 8.5, $dark);
            $ops[] = $this->text(445, $y - 28, $row['pieces'], 'F2', 9, $dark);
            $ops[] = $this->text(500, $y - 28, $row['packed'], 'F2', 9, $row['is_packed'] ? [0.10, 0.50, 0.30] : [0.75, 0.40, 0.05]);
            $y = $nextY;
        }

        if ($pageIndex === $totalPages - 1) {
            $signY = max(70, $y - 50);
            $ops[] = '0.60 0.63 0.68 RG 0.7 w 40 '.$signY.' m 260 '.$signY.' l S 335 '.$signY.' m 555 '.$signY.' l S';
            $ops[] = $this->text(40, $signY - 12, 'Packed by', 'F1', 8.5, $muted);
            $ops[] = $this->text(335, $signY - 12, 'Checked by', 'F1', 8.5, $muted);
        }

        return implode("\n", $ops);
    }

    /**
     * Renders another module's document (e.g. a manufacturing quotation) with the invoice layout.
     * $document takes the same keys as render() plus an optional 'heading'.
     *
     * @param  array<string, mixed>  $document
     * @param  array<int, array{title: string, subtitle: string, breakdown: string, type_label: string, qty: string, unit_price: string, line_total: string, image_url: ?string}>  $rows
     */
    public function documentPdf(int $workspaceId, array $document, array $rows): string
    {
        return $this->render($workspaceId, $document, $rows);
    }

    private function formatter(int $precision, string $currency): Closure
    {
        return fn ($amount): string => $amount !== null
            ? $this->money(OrderMoney::decimal(OrderMoney::minor($amount, $precision), $precision), $currency)
            : $this->money('0.00', $currency);
    }

    private function money(string $amount, string $currency): string
    {
        return match (strtoupper($currency)) {
            'USD', '' => '$'.$amount,
            default => $amount.' '.$currency,
        };
    }

    private function customItemImageUrl(CustomInvoiceItem $item): ?string
    {
        $product = $item->variant?->product ?? $item->product;

        return $product?->primaryMedia?->isImage() ? $product->primaryMedia->url : null;
    }

    /**
     * @param  array{number: string, date: string, reference: string, status: string, is_paid: bool, bill_to: array{name: string, lines: list<string>}, ship_to: array{label: string, name: string, lines: list<string>}, notes_label: string, notes: string, totals: list<array{0: string, 1: string, 2: string, 3: array{0: float, 1: float, 2: float}}>, total: string, after_total: list<array{0: string, 1: string, 2: string, 3: array{0: float, 1: float, 2: float}}>, url: string}  $document
     * @param  array<int, array{title: string, subtitle: string, breakdown: string, type_label: string, qty: string, unit_price: string, line_total: string, image_url: ?string}>  $rows
     */
    private function render(int $workspaceId, array $document, array $rows): string
    {
        return $this->assemble($workspaceId, $rows, $this->paginateRows($rows, count($document['totals'])), fn (array $store, ?array $logo, array $pageRows, int $pageIndex, int $totalPages, array $imageUrlToName): string => $this->renderPageStream(
            document: $document,
            store: $store,
            logo: $logo,
            rows: $pageRows,
            isFirstPage: $pageIndex === 0,
            isLastPage: $pageIndex === ($totalPages - 1),
            pageNum: $pageIndex + 1,
            totalPages: $totalPages,
            imageUrlToName: $imageUrlToName
        ));
    }

    /**
     * Builds an A4 PDF: embeds the row thumbnails and the store logo once, then draws each page with $pageStream.
     *
     * @param  array<int, array{image_url?: ?string}>  $rows
     * @param  array<int, array<int, mixed>>  $rowChunks
     * @param  Closure(array{name: string, address: string, email: string, tax_id: string}, ?array{name: string, w: float, h: float}, array<int, mixed>, int, int, array<string, string>): string  $pageStream
     */
    private function assemble(int $workspaceId, array $rows, array $rowChunks, Closure $pageStream): string
    {
        $storeSetting = StorefrontSetting::query()->where('workspace_id', $workspaceId)->first();
        $storeName = (string) ($storeSetting?->config['name'] ?? Workspace::query()->find($workspaceId)?->name ?? 'Storefront');
        $store = [
            'name' => $storeName,
            'address' => trim((string) ($storeSetting?->config['address'] ?? '')),
            'email' => trim((string) ($storeSetting?->config['contact_email'] ?? '')),
            'tax_id' => trim((string) ($storeSetting?->config['tax_id'] ?? '')),
        ];

        $totalPages = max(1, count($rowChunks));

        // Scale and embed unique thumbnail images
        $imageCache = [];
        $imageUrlToName = [];
        $imageResources = [];
        $imageObjects = [];
        $nextObjId = 5 + $totalPages * 2;
        $imgCounter = 1;

        foreach ($rows as $row) {
            $url = $row['image_url'] ?? null;
            if ($url && ! array_key_exists($url, $imageCache)) {
                $scaled = $this->loadAndScaleImage($url);
                $imageCache[$url] = $scaled;
                if ($scaled) {
                    $name = 'Im'.$imgCounter++;
                    $objId = $nextObjId++;
                    $imageUrlToName[$url] = $name;
                    $imageResources[$name] = $objId.' 0 R';
                    $imageObjects[$objId] = '<< /Type /XObject /Subtype /Image /Width '.$scaled['width'].' /Height '.$scaled['height'].' /ColorSpace /DeviceRGB /BitsPerComponent 8 /Filter /DCTDecode /Length '.strlen($scaled['data']).">>\nstream\n".$scaled['data']."\nendstream";
                }
            }
        }

        $logo = $this->loadLogo($this->logoUrl($storeSetting?->config['logo'] ?? null));
        $logoName = null;
        if ($logo) {
            $logoName = 'ImLogo';
            $objId = $nextObjId++;
            $imageResources[$logoName] = $objId.' 0 R';
            $imageObjects[$objId] = '<< /Type /XObject /Subtype /Image /Width '.$logo['width'].' /Height '.$logo['height'].' /ColorSpace /DeviceRGB /BitsPerComponent 8 /Filter /DCTDecode /Length '.strlen($logo['data']).">>\nstream\n".$logo['data']."\nendstream";
        }

        $objects = [
            1 => '<< /Type /Catalog /Pages 2 0 R >>',
            3 => '<< /Type /Font /Subtype /Type1 /BaseFont /Helvetica >>',
            4 => '<< /Type /Font /Subtype /Type1 /BaseFont /Helvetica-Bold >>',
        ];
        $kids = [];

        $xObjectDict = '';
        if (! empty($imageResources)) {
            $xEntries = [];
            foreach ($imageResources as $name => $ref) {
                $xEntries[] = '/'.$name.' '.$ref;
            }
            $xObjectDict = ' /XObject << '.implode(' ', $xEntries).' >>';
        }

        foreach ($rowChunks as $pageIndex => $pageRows) {
            $pageObjId = 5 + $pageIndex * 2;
            $contentObjId = $pageObjId + 1;
            $stream = $pageStream($store, $logo ? ['name' => $logoName, 'w' => $logo['pt_width'], 'h' => $logo['pt_height']] : null, $pageRows, $pageIndex, $totalPages, $imageUrlToName);

            $objects[$pageObjId] = '<< /Type /Page /Parent 2 0 R /MediaBox [0 0 595 842] /Resources << /Font << /F1 3 0 R /F2 4 0 R >>'.$xObjectDict.' >> /Contents '.$contentObjId.' 0 R >>';
            $objects[$contentObjId] = '<< /Length '.strlen($stream).">>\nstream\n".$stream."\nendstream";
            $kids[] = $pageObjId.' 0 R';
        }

        foreach ($imageObjects as $id => $objStr) {
            $objects[$id] = $objStr;
        }

        $objects[2] = '<< /Type /Pages /Kids ['.implode(' ', $kids).'] /Count '.count($kids).' >>';
        ksort($objects);

        $pdf = "%PDF-1.4\n";
        $offsets = [0];
        foreach ($objects as $id => $object) {
            $offsets[$id] = strlen($pdf);
            $pdf .= $id." 0 obj\n".$object."\nendobj\n";
        }
        $xref = strlen($pdf);
        $pdf .= "xref\n0 ".(count($objects) + 1)."\n0000000000 65535 f \n";
        foreach ($objects as $id => $object) {
            $pdf .= sprintf('%010d 00000 n ', $offsets[$id])."\n";
        }

        return $pdf.'trailer << /Size '.(count($objects) + 1)." /Root 1 0 R >>\nstartxref\n".$xref."\n%%EOF";
    }

    /**
     * A full page leaves room for four total lines; with more of them the last row moves to a new page.
     *
     * @param  array<int, mixed>  $rows
     * @return array<int, array<int, mixed>>
     */
    private function paginateRows(array $rows, int $totalLines): array
    {
        $totalRows = count($rows);
        if ($totalRows === 0) {
            return [[]];
        }

        $page1MaxRows = 5;
        $otherPageMaxRows = 7;

        $pages = [];
        $pages[] = array_slice($rows, 0, $page1MaxRows);
        $remaining = array_slice($rows, $page1MaxRows);

        while (count($remaining) > 0) {
            $chunk = array_slice($remaining, 0, $otherPageMaxRows);
            $pages[] = $chunk;
            $remaining = array_slice($remaining, count($chunk));
        }

        $last = array_key_last($pages);
        if ($totalLines > 4 && count($pages[$last]) === ($last === 0 ? $page1MaxRows : $otherPageMaxRows)) {
            $pages[] = [array_pop($pages[$last])];
        }

        return $pages;
    }

    /**
     * @return array<int, array{title: string, subtitle: string, breakdown: string, type_label: string, qty: string, unit_price: string, line_total: string, image_url: ?string}>
     */
    private function buildInvoiceRows(Order $order, int $precision, string $currency): array
    {
        $rows = [];
        $itemsByGroup = $order->items->groupBy('group_id');
        $handledItemIds = [];
        $sizeOrder = array_flip(['XXS', 'XS', 'S', 'M', 'L', 'XL', 'XXL', '2XL', '3XL', 'XXXL', '4XL', '5XL']);

        foreach ($order->groups as $group) {
            /** @var OrderGroup $group */
            $groupItems = $itemsByGroup->get($group->id, collect());
            if ($groupItems->isEmpty()) {
                continue;
            }
            foreach ($groupItems as $gi) {
                $handledItemIds[$gi->id] = true;
            }

            if ($group->mode === 'wholesale' || $group->box_count > 0 || $groupItems->count() > 1) {
                $sizes = [];
                foreach ($groupItems as $gi) {
                    /** @var OrderItem $gi */
                    $sz = (string) ($gi->variant?->size ?? $gi->attributes['size'] ?? 'STD');
                    $sizes[$sz] = ($sizes[$sz] ?? 0) + (int) $gi->quantity;
                }
                uksort($sizes, function (string $a, string $b) use ($sizeOrder): int {
                    $orderA = $sizeOrder[strtoupper(trim($a))] ?? 99;
                    $orderB = $sizeOrder[strtoupper(trim($b))] ?? 99;

                    return $orderA !== $orderB ? ($orderA <=> $orderB) : strcasecmp($a, $b);
                });
                $sizeParts = [];
                foreach ($sizes as $sz => $qty) {
                    $sizeParts[] = $sz.': '.$qty;
                }
                $firstItem = $groupItems->first();
                $colorName = $group->color_name
                    ?: ($firstItem?->variant?->color?->display_name ?? $firstItem?->variant?->color?->name ?? ($firstItem?->attributes['color'] ?? 'Assorted'));
                $boxCount = max(1, (int) $group->box_count);
                $totalPcs = (int) ($group->quantity ?: $groupItems->sum('quantity'));
                $pcsPerPack = (int) ($group->pieces_per_box ?: max(1, intdiv($totalPcs, $boxCount)));
                $unitMinor = OrderMoney::minor($firstItem?->unit_price ?? 0, $precision);
                $lineMinor = $groupItems->sum(fn (OrderItem $i): int => OrderMoney::minor($i->line_total, $precision));

                $isCustom = ! empty($group->pack_snapshot);
                $packName = $isCustom ? ($group->pack_snapshot['name'] ?? 'Custom Pack') : null;

                $rows[] = [
                    'title' => $isCustom ? '['.$packName.'] '.(string) $group->product_name : (string) $group->product_name,
                    'subtitle' => ($isCustom ? ($group->mode === 'retail' ? 'Custom Box (' : 'Custom Pack (').$packName.')' : 'Wholesale Pack').'  |  Color: '.$colorName.'  |  '.$pcsPerPack.($group->mode === 'retail' ? ' pcs/box' : ' pcs/pack'),
                    'breakdown' => 'Size Breakdown: '.implode(', ', $sizeParts),
                    'type_label' => $isCustom ? $boxCount.' Custom Pack(s)' : $boxCount.' Pack(s)',
                    'qty' => $totalPcs.' pcs',
                    'unit_price' => $this->money(OrderMoney::decimal($unitMinor, $precision), $currency),
                    'line_total' => $this->money(OrderMoney::decimal($lineMinor, $precision), $currency),
                    'image_url' => $this->resolveItemImageUrl($firstItem),
                ];
            } else {
                foreach ($groupItems as $item) {
                    $rows[] = $this->formatSingleItemRow($item, $precision, $currency);
                }
            }
        }

        $remainingItems = $order->items->reject(fn (OrderItem $i): bool => isset($handledItemIds[$i->id]))->values();
        if ($remainingItems->isNotEmpty()) {
            $byProductColor = $remainingItems->groupBy(function (OrderItem $i): string {
                $color = $i->variant?->color?->display_name ?? $i->variant?->color?->name ?? ($i->attributes['color'] ?? '');

                return $i->product_name.'||'.$color;
            });

            foreach ($byProductColor as $groupedItems) {
                if ($groupedItems->count() > 1) {
                    $firstItem = $groupedItems->first();
                    $colorName = $firstItem->variant?->color?->display_name ?? $firstItem->variant?->color?->name ?? ($firstItem->attributes['color'] ?? 'Pack');
                    $sizes = [];
                    foreach ($groupedItems as $gi) {
                        $sz = (string) ($gi->variant?->size ?? $gi->attributes['size'] ?? 'STD');
                        $sizes[$sz] = ($sizes[$sz] ?? 0) + (int) $gi->quantity;
                    }
                    uksort($sizes, function (string $a, string $b) use ($sizeOrder): int {
                        $orderA = $sizeOrder[strtoupper(trim($a))] ?? 99;
                        $orderB = $sizeOrder[strtoupper(trim($b))] ?? 99;

                        return $orderA !== $orderB ? ($orderA <=> $orderB) : strcasecmp($a, $b);
                    });
                    $sizeParts = [];
                    foreach ($sizes as $sz => $qty) {
                        $sizeParts[] = $sz.': '.$qty;
                    }
                    $totalPcs = (int) $groupedItems->sum('quantity');
                    $unitMinor = OrderMoney::minor($firstItem->unit_price, $precision);
                    $lineMinor = $groupedItems->sum(fn (OrderItem $i): int => OrderMoney::minor($i->line_total, $precision));

                    $rows[] = [
                        'title' => (string) $firstItem->product_name,
                        'subtitle' => 'Wholesale Pack  |  Color: '.$colorName,
                        'breakdown' => 'Size Breakdown: '.implode(', ', $sizeParts),
                        'type_label' => 'Pack',
                        'qty' => $totalPcs.' pcs',
                        'unit_price' => $this->money(OrderMoney::decimal($unitMinor, $precision), $currency),
                        'line_total' => $this->money(OrderMoney::decimal($lineMinor, $precision), $currency),
                        'image_url' => $this->resolveItemImageUrl($firstItem),
                    ];
                } else {
                    $rows[] = $this->formatSingleItemRow($groupedItems->first(), $precision, $currency);
                }
            }
        }

        return $rows;
    }

    /**
     * @return array{title: string, subtitle: string, breakdown: string, type_label: string, qty: string, unit_price: string, line_total: string, image_url: ?string}
     */
    private function formatSingleItemRow(OrderItem $item, int $precision, string $currency): array
    {
        $color = $item->variant?->color?->display_name ?? $item->variant?->color?->name ?? ($item->attributes['color'] ?? null);
        $size = $item->variant?->size ?? ($item->attributes['size'] ?? null);
        $meta = [];
        if ($color) {
            $meta[] = 'Color: '.$color;
        }
        if ($size) {
            $meta[] = 'Size: '.$size;
        }
        if ($item->sku) {
            $meta[] = 'SKU: '.$item->sku;
        }
        if (empty($meta)) {
            $meta[] = 'Single Product';
        }

        return [
            'title' => (string) $item->product_name,
            'subtitle' => implode('  |  ', $meta),
            'breakdown' => '',
            'type_label' => 'Single',
            'qty' => $item->quantity.' pc(s)',
            'unit_price' => $this->money(OrderMoney::decimal(OrderMoney::minor($item->unit_price, $precision), $precision), $currency),
            'line_total' => $this->money(OrderMoney::decimal(OrderMoney::minor($item->line_total, $precision), $precision), $currency),
            'image_url' => $this->resolveItemImageUrl($item),
        ];
    }

    private function resolveItemImageUrl(?OrderItem $item): ?string
    {
        if (! $item) {
            return null;
        }

        $images = $item->productImages();
        if (! empty($images[0]['url'])) {
            return (string) $images[0]['url'];
        }

        $variant = $item->variant;
        $product = $variant?->product;
        $color = $variant?->color;

        $url = $variant?->media?->url
            ?? $color?->swatchMedia?->url
            ?? ($product && $variant?->color_id ? $product->gallery?->firstWhere('color_id', $variant->color_id)?->media?->url : null)
            ?? $product?->primaryMedia?->url
            ?? $product?->gallery?->first()?->media?->url
            ?? ($item->attributes['image_url'] ?? null);

        return $url ? (string) $url : null;
    }

    private function readImageBytes(?string $url): ?string
    {
        if (! $url) {
            return null;
        }

        $rawData = null;
        $parsedPath = parse_url($url, PHP_URL_PATH);
        if ($parsedPath) {
            $localPath = public_path(ltrim($parsedPath, '/'));
            if (file_exists($localPath)) {
                $rawData = @file_get_contents($localPath);
            }
        }

        if ($rawData === null && file_exists($url)) {
            $rawData = @file_get_contents($url);
        }

        if ($rawData === null && filter_var($url, FILTER_VALIDATE_URL)) {
            $ctx = stream_context_create([
                'http' => ['timeout' => 2],
                'ssl' => ['verify_peer' => false, 'verify_peer_name' => false],
            ]);
            $rawData = @file_get_contents($url, false, $ctx);
        }

        return $rawData ?: null;
    }

    /**
     * @return array{width: int, height: int, data: string}|null
     */
    private function loadAndScaleImage(?string $url): ?array
    {
        if (! $url || ! extension_loaded('gd')) {
            return null;
        }

        $rawData = $this->readImageBytes($url);
        if (! $rawData) {
            return null;
        }

        $src = @imagecreatefromstring($rawData);
        if (! $src) {
            return null;
        }

        $targetSize = 200;
        $canvas = imagecreatetruecolor($targetSize, $targetSize);
        if (! $canvas) {
            imagedestroy($src);

            return null;
        }

        $white = imagecolorallocate($canvas, 255, 255, 255);
        imagefilledrectangle($canvas, 0, 0, $targetSize, $targetSize, $white);

        $sw = imagesx($src);
        $sh = imagesy($src);
        if ($sw <= 0 || $sh <= 0) {
            imagedestroy($canvas);
            imagedestroy($src);

            return null;
        }

        $scale = min($targetSize / $sw, $targetSize / $sh);
        $dw = (int) round($sw * $scale);
        $dh = (int) round($sh * $scale);
        $dx = (int) round(($targetSize - $dw) / 2);
        $dy = (int) round(($targetSize - $dh) / 2);

        imagecopyresampled($canvas, $src, $dx, $dy, 0, 0, $dw, $dh, $sw, $sh);

        ob_start();
        imagejpeg($canvas, null, 85);
        $jpegData = ob_get_clean();

        imagedestroy($canvas);
        imagedestroy($src);

        if (! $jpegData) {
            return null;
        }

        return [
            'width' => $targetSize,
            'height' => $targetSize,
            'data' => $jpegData,
        ];
    }

    /**
     * Resolves the store logo setting (a storage path or a full URL) to a URL.
     */
    private function logoUrl(mixed $logo): ?string
    {
        $logo = is_string($logo) ? trim($logo) : '';
        if ($logo === '') {
            return null;
        }
        if (preg_match('#^https?://#i', $logo) === 1) {
            return $logo;
        }

        $path = ltrim((string) preg_replace('#^/?(storage/)?#', '', $logo), '/');

        return rtrim((string) config('app.url'), '/').'/storage/'.$path;
    }

    /**
     * Scales the logo to fit a 150 x 54 pt box keeping its aspect ratio, on a
     * white background so transparent PNGs print cleanly.
     *
     * @return array{width: int, height: int, data: string, pt_width: float, pt_height: float}|null
     */
    private function loadLogo(?string $url): ?array
    {
        if (! $url || ! extension_loaded('gd')) {
            return null;
        }

        $rawData = $this->readImageBytes($url);
        $src = $rawData ? @imagecreatefromstring($rawData) : false;
        if (! $src) {
            return null;
        }

        $sw = imagesx($src);
        $sh = imagesy($src);
        if ($sw <= 0 || $sh <= 0) {
            imagedestroy($src);

            return null;
        }

        $maxW = 450;
        $maxH = 162;
        $scale = min($maxW / $sw, $maxH / $sh, 1);
        $dw = max(1, (int) round($sw * $scale));
        $dh = max(1, (int) round($sh * $scale));

        $canvas = imagecreatetruecolor($dw, $dh);
        if (! $canvas) {
            imagedestroy($src);

            return null;
        }
        imagefilledrectangle($canvas, 0, 0, $dw, $dh, imagecolorallocate($canvas, 255, 255, 255));
        imagecopyresampled($canvas, $src, 0, 0, 0, 0, $dw, $dh, $sw, $sh);

        ob_start();
        imagejpeg($canvas, null, 90);
        $jpeg = ob_get_clean();
        imagedestroy($canvas);
        imagedestroy($src);

        if (! $jpeg) {
            return null;
        }

        $ptScale = min(150 / $dw, 54 / $dh);

        return [
            'width' => $dw,
            'height' => $dh,
            'data' => $jpeg,
            'pt_width' => round($dw * $ptScale, 1),
            'pt_height' => round($dh * $ptScale, 1),
        ];
    }

    /**
     * @param  array<int, array{title: string, subtitle: string, breakdown: string, type_label: string, qty: string, unit_price: string, line_total: string, image_url: ?string}>  $rows
     * @param  array<string, mixed>  $document
     * @param  array<string, string>  $imageUrlToName
     * @param  array{name: string, address: string, email: string, tax_id: string}  $store
     * @param  array{name: string, w: float, h: float}|null  $logo
     */
    private function renderPageStream(
        array $document,
        array $store,
        ?array $logo,
        array $rows,
        bool $isFirstPage,
        bool $isLastPage,
        int $pageNum,
        int $totalPages,
        array $imageUrlToName = []
    ): string {
        $ops = [];

        // Brand accent bar and header
        $ops[] = '0.07 0.09 0.15 rg 0 836 595 6 re f';

        $textLeft = 40.0;
        if ($logo) {
            $ops[] = 'q '.$logo['w'].' 0 0 '.$logo['h'].' 40 '.(826 - $logo['h']).' cm /'.$logo['name'].' Do Q';
            $nameY = 826 - $logo['h'] - 12;
        } else {
            $ops[] = $this->text($textLeft, 806, $this->truncate($store['name'], 30), 'F2', 20, [0.07, 0.09, 0.15]);
            $nameY = 790;
        }
        if ($logo) {
            $ops[] = $this->text($textLeft, $nameY, $this->truncate($store['name'], 40), 'F2', 10.5, [0.07, 0.09, 0.15]);
            $nameY -= 11;
        }
        foreach (array_filter([
            $store['address'] !== '' ? $this->truncate($store['address'], 62) : null,
            $store['email'] !== '' ? $store['email'] : null,
            ($store['tax_id'] ?? '') !== '' ? 'Tax ID: '.$store['tax_id'] : null,
        ]) as $line) {
            $ops[] = $this->text($textLeft, $nameY, $this->truncate((string) $line, 62), 'F1', 8.5, [0.30, 0.35, 0.43]);
            $nameY -= 11;
        }

        $ops[] = $this->text(380, 806, (string) ($document['heading'] ?? 'INVOICE'), 'F2', 24, [0.07, 0.09, 0.15]);
        $ops[] = $this->text(380, 788, $this->truncate($document['number'], 28), 'F2', 10, [0.07, 0.09, 0.15]);
        $ops[] = $this->text(380, 774, 'Date: '.$document['date'], 'F1', 9, [0.30, 0.35, 0.43]);
        if ($document['reference'] !== '') {
            $ops[] = $this->text(380, 761, $document['reference'], 'F1', 9, [0.30, 0.35, 0.43]);
        }
        $ops[] = $this->text(
            380,
            748,
            $document['status'],
            'F2',
            9,
            $document['is_paid'] ? [0.10, 0.50, 0.30] : [0.75, 0.40, 0.05]
        );
        $ops[] = $this->text(500, 761, 'Page '.$pageNum.' of '.$totalPages, 'F1', 8, [0.50, 0.55, 0.62]);
        $ops[] = '0.86 0.88 0.91 RG 0.7 w 40 738 m 555 738 l S';

        $y = 730;

        if ($isFirstPage) {
            $ops[] = '0.97 0.98 0.99 rg 0.86 0.88 0.91 RG 0.7 w 40 632 250 90 re B';
            $ops[] = '0.97 0.98 0.99 rg 0.86 0.88 0.91 RG 0.7 w 305 632 250 90 re B';

            $ops[] = $this->text(50, 707, 'BILL TO', 'F2', 8, [0.40, 0.45, 0.55]);
            $ops[] = $this->text(50, 691, $this->truncate($document['bill_to']['name'], 38), 'F2', 10, [0.07, 0.09, 0.15]);
            $billY = 676;
            foreach (array_slice($document['bill_to']['lines'], 0, 3) as $line) {
                $ops[] = $this->text(50, $billY, $this->truncate((string) $line, 42), 'F1', 9, [0.25, 0.30, 0.38]);
                $billY -= 14;
            }

            $ops[] = $this->text(315, 707, $document['ship_to']['label'], 'F2', 8, [0.40, 0.45, 0.55]);
            $ops[] = $this->text(315, 691, $this->truncate($document['ship_to']['name'], 38), 'F2', 10, [0.07, 0.09, 0.15]);
            $shipY = 676;
            foreach (array_slice($document['ship_to']['lines'], 0, 3) as $line) {
                $ops[] = $this->text(315, $shipY, $this->truncate($line, 44), 'F1', 9, [0.25, 0.30, 0.38]);
                $shipY -= 14;
            }

            $y = 612;
        }

        // Table Header
        $ops[] = '0.12 0.16 0.23 rg 40 '.($y - 22).' 515 22 re f';
        $ops[] = $this->text(48, $y - 14, 'ITEM DETAILS', 'F2', 8.5, [1, 1, 1]);
        $ops[] = $this->text(325, $y - 14, 'PACK / MODE', 'F2', 8.5, [1, 1, 1]);
        $ops[] = $this->text(395, $y - 14, 'QTY', 'F2', 8.5, [1, 1, 1]);
        $ops[] = $this->text(445, $y - 14, 'UNIT PRICE', 'F2', 8.5, [1, 1, 1]);
        $ops[] = $this->text(505, $y - 14, 'LINE TOTAL', 'F2', 8.5, [1, 1, 1]);

        $y -= 22;

        foreach ($rows as $idx => $row) {
            $hasBreakdown = $row['breakdown'] !== '';
            $rowHeight = $hasBreakdown ? 76 : 68;
            $nextY = $y - $rowHeight;

            if ($idx % 2 === 1) {
                $ops[] = '0.98 0.985 0.995 rg 40 '.$nextY.' 515 '.$rowHeight.' re f';
            }
            $ops[] = '0.88 0.90 0.93 RG 0.5 w 40 '.$nextY.' 515 '.$rowHeight.' re S';

            // Thumbnail image (64x64) centered vertically in the row
            $imgX = 48;
            $imgSize = 64;
            $imgY = $nextY + (int) round(($rowHeight - $imgSize) / 2);
            $imgUrl = $row['image_url'] ?? null;
            $imgName = $imgUrl ? ($imageUrlToName[$imgUrl] ?? null) : null;

            if ($imgName) {
                $ops[] = 'q '.$imgSize.' 0 0 '.$imgSize.' '.$imgX.' '.$imgY.' cm /'.$imgName.' Do Q';
                $ops[] = '0.85 0.88 0.92 RG 0.5 w '.$imgX.' '.$imgY.' '.$imgSize.' '.$imgSize.' re S';
            } else {
                $ops[] = '0.94 0.95 0.97 rg 0.82 0.85 0.90 RG 0.5 w '.$imgX.' '.$imgY.' '.$imgSize.' '.$imgSize.' re B';
                $lbl = $hasBreakdown ? 'PACK' : 'ITEM';
                $ops[] = $this->text($imgX + 20, $imgY + 29, $lbl, 'F2', 8, [0.55, 0.60, 0.70]);
            }

            // Product text starting right of the thumbnail
            $textX = 120;
            $textLines = [];
            foreach (array_slice(explode("\n", wordwrap((string) $row['title'], 38, "\n", true)), 0, 2) as $titleLine) {
                $textLines[] = [$titleLine, 'F2', 8.5, [0.07, 0.09, 0.15]];
            }
            $textLines[] = [$this->truncate($row['subtitle'], 52), 'F1', 7.5, [0.32, 0.37, 0.46]];
            if ($hasBreakdown) {
                foreach (array_slice(explode("\n", wordwrap((string) $row['breakdown'], 44, "\n", true)), 0, 2) as $breakdownLine) {
                    $textLines[] = [$breakdownLine, 'F2', 7, [0.15, 0.25, 0.45]];
                }
            }
            $lineY = $y - (($rowHeight - count($textLines) * 11) / 2) - 8;
            foreach ($textLines as [$lineText, $lineFont, $lineSize, $lineColor]) {
                $ops[] = $this->text($textX, $lineY, $lineText, $lineFont, $lineSize, $lineColor);
                $lineY -= 11;
            }

            // Columns 2-5 vertically centered
            $midY = $y - ($rowHeight / 2) + 2;
            $ops[] = $this->text(325, $midY, $this->truncate($row['type_label'], 13), 'F2', 8.5, [0.15, 0.20, 0.30]);
            $ops[] = $this->text(395, $midY, $this->truncate($row['qty'], 10), 'F2', 8.5, [0.07, 0.09, 0.15]);
            $ops[] = $this->text(445, $midY, $this->truncate($row['unit_price'], 14), 'F1', 8.5, [0.25, 0.30, 0.38]);
            $ops[] = $this->text(505, $midY, $this->truncate($row['line_total'], 14), 'F2', 9, [0.07, 0.09, 0.15]);

            $y = $nextY;
        }

        if ($isLastPage) {
            $boxTop = max(140, $y - 14);

            $instructions = $document['notes'];
            if ($instructions !== '') {
                $ops[] = $this->text(40, $boxTop - 16, $document['notes_label'], 'F2', 8, [0.40, 0.45, 0.55]);
                $noteY = $boxTop - 30;
                foreach (array_slice(str_split($instructions, 60), 0, 4) as $noteLine) {
                    $ops[] = $this->text(40, $noteY, $noteLine, 'F1', 8.5, [0.25, 0.30, 0.38]);
                    $noteY -= 12;
                }
            }

            $totals = array_slice($document['totals'], 0, self::MAX_TOTAL_ROWS);
            $boxHeight = 16 * count($totals) + 76;
            $boxBottom = $boxTop - $boxHeight;
            $ops[] = '0.97 0.98 0.99 rg 0.85 0.88 0.92 RG 0.7 w 335 '.$boxBottom.' 220 '.$boxHeight.' re B';
            $lineY = $boxTop - 16;
            foreach ($totals as [$label, $value, $font, $color]) {
                $ops[] = $this->text(347, $lineY, $label, 'F1', 9, [0.30, 0.35, 0.43]);
                $ops[] = $this->text(455, $lineY, $value, $font, 9, $color);
                $lineY -= 16;
            }

            $ops[] = '0.07 0.09 0.15 rg 335 '.($lineY - 16).' 220 28 re f';
            $ops[] = $this->text(347, $lineY - 6, 'TOTAL:', 'F2', 10, [1, 1, 1]);
            $ops[] = $this->text(445, $lineY - 6, $document['total'], 'F2', 10.5, [1, 1, 1]);
            $lineY -= 32;

            foreach (array_slice($document['after_total'], 0, 2) as [$label, $value, $font, $color]) {
                $ops[] = $this->text(347, $lineY, $label, $font, 9, $font === 'F2' ? [0.07, 0.09, 0.15] : [0.30, 0.35, 0.43]);
                $ops[] = $this->text(455, $lineY, $value, $font, 9, $color);
                $lineY -= 16;
            }
        }

        // Footer
        $ops[] = '0.88 0.90 0.93 RG 0.5 w 40 48 m 555 48 l S';
        $ops[] = $this->text(40, 34, 'Thank you for your business.', 'F2', 8.5, [0.30, 0.35, 0.43]);
        $ops[] = $this->text(40, 22, $this->truncate('View this invoice online: '.$document['url'], 110), 'F1', 7.5, [0.45, 0.50, 0.58]);

        return implode("\n", $ops);
    }

    /**
     * @param  array{0: float, 1: float, 2: float}  $rgb
     */
    private function text(float $x, float $y, string $text, string $font = 'F1', float $size = 10, array $rgb = [0, 0, 0]): string
    {
        $clean = iconv('UTF-8', 'ASCII//TRANSLIT//IGNORE', $text);
        if ($clean === false || $clean === '') {
            $clean = preg_replace('/[^\x20-\x7E]/', '', $text) ?: '';
        }
        $escaped = str_replace(['\\', '(', ')', "\r", "\n"], ['\\\\', '\\(', '\\)', ' ', ' '], $clean);
        $color = sprintf('%.2F %.2F %.2F rg', $rgb[0], $rgb[1], $rgb[2]);

        return sprintf('BT %s /%s %.1F Tf %.1F %.1F Td (%s) Tj ET', $color, $font, $size, $x, $y, $escaped);
    }

    private function truncate(string $value, int $max): string
    {
        return mb_strlen($value) > $max ? mb_substr($value, 0, $max - 3).'...' : $value;
    }
}
