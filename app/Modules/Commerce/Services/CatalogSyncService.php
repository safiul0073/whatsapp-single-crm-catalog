<?php

namespace App\Modules\Commerce\Services;

use App\Modules\AuditLog\Services\AuditLogService;
use App\Modules\Commerce\Jobs\SyncMetaCatalogJob;
use App\Modules\Commerce\Models\Catalog;
use App\Modules\Commerce\Models\CatalogItemSync;
use App\Modules\Commerce\Models\CatalogSyncRun;
use App\Modules\Commerce\Models\Product;
use App\Modules\Commerce\Models\ProductVariant;
use Illuminate\Http\Client\ConnectionException;
use Illuminate\Http\Client\Response;
use Illuminate\Validation\ValidationException;

class CatalogSyncService
{
    public const ACTIVE_RUN_HOURS = 4;

    protected const BATCH_SIZE = 300;

    protected const PROCESSING_LIMIT_MINUTES = 30;

    protected const THROTTLE_CODES = [4, 613, 80009, 80014];

    public function __construct(
        protected CatalogFeedService $feed,
        protected MetaCatalogClient $meta,
        protected CatalogDiagnosticsService $diagnostics,
        protected AuditLogService $audit,
    ) {}

    public function queue(Catalog $catalog, ?Product $product = null): CatalogSyncRun
    {
        $catalog->refresh();

        if (! $catalog->is_active) {
            throw ValidationException::withMessages(['catalog' => 'Activate this catalog before synchronizing.']);
        }

        if ($catalog->sync_mode !== 'api') {
            throw ValidationException::withMessages(['sync_mode' => 'Switch this catalog to direct API mode before synchronizing.']);
        }

        if ($product && ($product->workspace_id !== $catalog->workspace_id || $product->status !== 'active')) {
            throw ValidationException::withMessages(['catalog' => 'Publish this product in the catalog workspace before sending it to Meta.']);
        }

        $diagnostics = $this->diagnostics->diagnose($catalog, true, $product?->id);
        if (! $diagnostics['ready']) {
            throw ValidationException::withMessages(['catalog' => collect($diagnostics['checks'])->where('passed', false)->pluck('message')->all()]);
        }

        // A running sync may already have read older product data, so only a waiting one is reused.
        if ($waiting = $this->activeRun($catalog, $product, ['queued'])) {
            return $waiting;
        }

        $count = ProductVariant::query()->where('workspace_id', $catalog->workspace_id)->when($product, fn ($query) => $query->where('product_id', $product->id))->count();
        $run = CatalogSyncRun::query()->create(['workspace_id' => $catalog->workspace_id, 'catalog_id' => $catalog->id, 'mode' => 'api', 'status' => 'queued', 'total_items' => $count, 'summary' => ['product_id' => $product?->id, 'meta_catalog_id' => $catalog->meta_catalog_id]]);
        $catalog->update(['last_sync_status' => 'queued']);
        SyncMetaCatalogJob::dispatch($run->id);
        $this->audit->logCustom('commerce.catalog.sync_queued', ['catalog_id' => $catalog->id, 'run_id' => $run->id]);

        return $run;
    }

    /**
     * @param  array<int, string>  $statuses
     */
    public function activeRun(Catalog $catalog, ?Product $product, array $statuses): ?CatalogSyncRun
    {
        return CatalogSyncRun::query()
            ->where('catalog_id', $catalog->id)
            ->whereIn('status', $statuses)
            ->where('created_at', '>=', now()->subHours(self::ACTIVE_RUN_HOURS))
            ->latest('id')
            ->get()
            ->first(fn (CatalogSyncRun $run): bool => data_get($run->summary, 'product_id') === $product?->id
                && (string) data_get($run->summary, 'meta_catalog_id') === (string) $catalog->meta_catalog_id);
    }

    public function run(CatalogSyncRun $run): void
    {
        $run->loadMissing('catalog.channelAccount');
        $catalog = $run->catalog;
        if ((string) data_get($run->summary, 'meta_catalog_id', $catalog->meta_catalog_id) !== (string) $catalog->meta_catalog_id) {
            throw new \RuntimeException('The catalog connection changed. Start a new synchronization.');
        }

        $token = (string) $catalog->channelAccount->credential('access_token');
        $run->update(['status' => 'running', 'started_at' => $run->started_at ?? now(), 'last_error' => null]);
        $successful = 0;
        $failed = 0;
        $pending = 0;
        $throttled = false;
        $firstError = null;
        $productId = data_get($run->summary, 'product_id');
        $scanDeadline = microtime(true) + 25;
        $deadline = microtime(true) + 35;
        $results = [];
        $changes = [];

        $variants = ProductVariant::query()->with(['product.primaryMedia', 'product.gallery.media', 'product.workspace', 'media'])->where('workspace_id', $catalog->workspace_id)->when($productId, fn ($query) => $query->where('product_id', $productId))->orderBy('id')->get();
        $syncs = CatalogItemSync::query()->where('catalog_id', $catalog->id)->whereIn('variant_id', $variants->modelKeys())->get()->keyBy('variant_id');

        foreach ($variants as $index => $variant) {
            if (microtime(true) >= $scanDeadline) {
                $pending += $variants->count() - $index;

                break;
            }
            $payload = $this->feed->itemPayload($variant);
            $method = in_array($variant->status, ['active', 'out_of_stock'], true) && $variant->product->status === 'active' ? 'UPDATE' : 'DELETE';
            $hash = hash('sha256', json_encode([$catalog->meta_catalog_id, $method, $payload], JSON_THROW_ON_ERROR));
            $sync = $syncs->get($variant->id) ?? CatalogItemSync::query()->firstOrCreate(
                ['catalog_id' => $catalog->id, 'variant_id' => $variant->id],
                ['workspace_id' => $catalog->workspace_id, 'retailer_id' => $variant->meta_retailer_id]
            );

            if ($sync->payload_hash === $hash && $sync->status === 'synced') {
                $successful++;

                continue;
            }

            // Meta already refused this exact item in this run, so sending it again cannot help.
            if ($sync->payload_hash === $hash && $sync->status === 'failed' && (int) data_get($sync->provider_response, 'rejected_run_id') === $run->id) {
                $failed++;
                $firstError ??= $sync->last_error;

                continue;
            }

            if ($method === 'DELETE' && blank($sync->provider_response)) {
                $sync->update(['payload_hash' => $hash, 'status' => 'synced']);
                $successful++;

                continue;
            }

            $handle = (string) data_get($sync->provider_response, 'handles.0');
            if ($sync->status === 'processing' && (string) data_get($sync->provider_response, 'meta_catalog_id') === (string) $catalog->meta_catalog_id && filled($handle)) {
                if (! isset($results[$handle]) && ! $throttled && microtime(true) < $deadline) {
                    $results[$handle] = $this->batchResult($catalog, $token, $handle);
                    $throttled = $results[$handle]['state'] === 'throttled';
                }
                $result = $results[$handle] ?? ['state' => 'pending', 'errors' => []];
                $error = $result['errors'][$sync->retailer_id] ?? $result['errors']['*'] ?? null;

                if ($result['state'] === 'pending' && $sync->updated_at->lt(now()->subMinutes(self::PROCESSING_LIMIT_MINUTES))) {
                    $error = 'Meta did not finish processing this item within '.self::PROCESSING_LIMIT_MINUTES.' minutes.';
                }
                if ($error !== null) {
                    $this->reject($sync, $run, $sync->payload_hash, $error);
                    // The rejected data is outdated when the product changed meanwhile, so the new data is sent below.
                    if ($sync->payload_hash === $hash) {
                        $failed++;
                        $firstError ??= $error;

                        continue;
                    }
                } elseif ($result['state'] !== 'finished') {
                    $pending++;

                    continue;
                } else {
                    $sync->update(['status' => 'synced', 'last_error' => null, 'synced_at' => now()]);
                    if ($sync->payload_hash === $hash) {
                        $successful++;

                        continue;
                    }
                }
            }

            $changes[] = ['sync' => $sync, 'hash' => $hash, 'request' => ['method' => $method, 'retailer_id' => $variant->meta_retailer_id, 'data' => $payload]];
        }

        $chunks = array_chunk($changes, self::BATCH_SIZE);
        while ($chunk = array_shift($chunks)) {
            if ($throttled || microtime(true) >= $deadline) {
                $pending += count($chunk);

                continue;
            }

            try {
                $response = $this->meta->submitBatch((string) $catalog->meta_catalog_id, $token, array_column($chunk, 'request'));
            } catch (ConnectionException $exception) {
                foreach ($chunk as $change) {
                    $change['sync']->update(['status' => 'failed', 'last_error' => $exception->getMessage()]);
                }
                $failed += count($chunk);
                $firstError ??= $exception->getMessage();

                continue;
            }

            if ($this->isThrottled($response)) {
                $throttled = true;
                $pending += count($chunk);

                continue;
            }

            $accepted = $response->successful() && filled($response->json('handles.0'));
            $itemErrors = $this->validationErrors($response);

            // Meta can refuse a whole call over one bad item. Split it so the valid items still go through.
            if (! $accepted && $itemErrors === [] && count($chunk) > 1 && ($response->successful() || (int) $response->json('error.code') === 100)) {
                array_unshift($chunks, ...array_chunk($chunk, (int) ceil(count($chunk) / 2)));

                continue;
            }

            $providerResponse = ['handles' => $response->json('handles') ?? [], 'meta_catalog_id' => $catalog->meta_catalog_id];
            foreach ($chunk as $change) {
                $sync = $change['sync'];
                $sync->fill(['retailer_id' => $change['request']['retailer_id'], 'attempts' => $sync->attempts + 1, 'provider_response' => $providerResponse]);
                $error = $itemErrors[$sync->retailer_id] ?? null;

                if ($error === null && $accepted) {
                    $sync->fill(['payload_hash' => $change['hash'], 'status' => 'processing', 'last_error' => null])->save();
                    $pending++;
                } elseif ($error === null && $itemErrors !== []) {
                    $sync->fill(['status' => 'pending'])->save();
                    $pending++;
                } else {
                    $error ??= $response->json('error.message') ?: 'Meta did not accept the catalog item. '.$response->body();
                    if ($response->serverError()) {
                        $sync->fill(['status' => 'failed', 'last_error' => $error])->save();
                    } else {
                        $this->reject($sync, $run, $change['hash'], $error);
                    }
                    $failed++;
                    $firstError ??= $error;
                }
            }
        }

        $status = $pending > 0 ? 'running' : ($failed === 0 ? 'completed' : 'failed');
        $summary = array_merge($run->summary ?? [], ['successful' => $successful, 'failed' => $failed, 'pending' => $pending, 'throttled' => $throttled]);
        $run->update(['status' => $status, 'successful_items' => $successful, 'failed_items' => $failed, 'summary' => $summary, 'finished_at' => $pending > 0 ? null : now(), 'last_error' => $failed ? 'One or more catalog items failed.' : null]);
        $catalog->update(['last_sync_status' => $status, 'last_sync_summary' => $summary, 'last_item_count' => $catalog->itemSyncs()->where('status', 'synced')->where('provider_response->meta_catalog_id', $catalog->meta_catalog_id)->whereHas('variant', fn ($query) => $query->whereIn('status', ['active', 'out_of_stock'])->whereHas('product', fn ($products) => $products->where('status', 'active')))->count(), 'last_successful_at' => $status === 'completed' ? now() : $catalog->last_successful_at, 'last_reconciled_at' => $status === 'completed' && ! $productId ? now() : $catalog->last_reconciled_at, 'last_error' => $failed ? 'One or more catalog items failed.' : null]);

        if ($pending > 0) {
            return;
        }

        if ($failed > 0) {
            throw new \RuntimeException('Meta catalog synchronization completed with failed items. '.$firstError);
        }
    }

    /**
     * Errors are keyed by retailer ID, or by "*" when they apply to every item in the batch.
     *
     * @return array{state: string, errors: array<string, string>}
     */
    protected function batchResult(Catalog $catalog, string $token, string $handle): array
    {
        try {
            $response = $this->meta->batchStatus((string) $catalog->meta_catalog_id, $token, $handle);
        } catch (ConnectionException) {
            return ['state' => 'pending', 'errors' => []];
        }

        if ($this->isThrottled($response)) {
            return ['state' => 'throttled', 'errors' => []];
        }
        if ($response->serverError()) {
            return ['state' => 'pending', 'errors' => []];
        }

        $result = $response->json('data.0') ?? $response->json() ?? [];
        $status = strtoupper((string) ($result['status'] ?? ''));
        $message = $response->json('error.message') ?: json_encode($result, JSON_THROW_ON_ERROR);

        if (! $response->successful() || in_array($status, ['ERROR', 'CANCELED', 'FAILED'], true)) {
            return ['state' => 'failed', 'errors' => ['*' => $message]];
        }
        if ($status !== 'FINISHED') {
            return ['state' => 'pending', 'errors' => []];
        }

        $errors = [];
        foreach ($result['ids_of_invalid_requests'] ?? [] as $retailerId) {
            $errors[(string) $retailerId] = 'Meta rejected this catalog item.';
        }
        $listed = $result['errors'] ?? [];
        $unnamed = $errors === [] && (int) ($result['errors_total_count'] ?? 0) > count($listed);
        foreach ($listed as $error) {
            $retailerId = (string) ($error['id'] ?? '');
            $unnamed = $unnamed || $retailerId === '';
            $errors[$retailerId] = (string) ($error['message'] ?? $message);
        }

        $known = CatalogItemSync::query()->where('catalog_id', $catalog->id)->whereIn('retailer_id', array_map('strval', array_keys($errors)))->count();
        if ($unnamed || $known < count($errors)) {
            $errors['*'] = $message;
        }

        return ['state' => 'finished', 'errors' => $errors];
    }

    /**
     * @return array<string, string>
     */
    protected function validationErrors(Response $response): array
    {
        return collect($response->json('validation_status') ?? [])
            ->filter(fn ($item): bool => filled($item['retailer_id'] ?? null) && ! empty($item['errors']))
            ->mapWithKeys(fn (array $item): array => [(string) $item['retailer_id'] => (string) (data_get($item, 'errors.0.message') ?: json_encode($item['errors'], JSON_THROW_ON_ERROR))])
            ->all();
    }

    protected function reject(CatalogItemSync $sync, CatalogSyncRun $run, ?string $hash, string $error): void
    {
        $sync->update([
            'payload_hash' => $hash,
            'status' => 'failed',
            'last_error' => $error,
            'provider_response' => array_merge($sync->provider_response ?? [], ['rejected_run_id' => $run->id]),
        ]);
    }

    protected function isThrottled(Response $response): bool
    {
        return $response->status() === 429 || in_array((int) $response->json('error.code'), self::THROTTLE_CODES, true);
    }
}
