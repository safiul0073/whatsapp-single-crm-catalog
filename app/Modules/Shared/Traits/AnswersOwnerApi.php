<?php

namespace App\Modules\Shared\Traits;

use Illuminate\Contracts\Pagination\LengthAwarePaginator;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

/** The store in the address and the answer shapes every owner web app controller shares. */
trait AnswersOwnerApi
{
    protected function storeId(Request $request): int
    {
        return (int) $request->attributes->get('mobile_workspace_id');
    }

    protected function done(string $message, mixed $data = null, int $status = 200): JsonResponse
    {
        return response()->json(['message' => $message, 'data' => $data], $status);
    }

    /**
     * What a panel page shows, so both apps read the same records under the same rules.
     *
     * @param  array{class-string, string}  $page
     * @param  array<string, mixed>  $arguments
     * @return array<string, mixed>
     */
    protected function panelData(array $page, array $arguments = []): array
    {
        return app()->call([app($page[0]), $page[1]], $arguments)->getData();
    }

    /** @param array<string, mixed> $meta */
    protected function page(LengthAwarePaginator $page, callable $row, array $meta = []): JsonResponse
    {
        return response()->json([
            'data' => collect($page->items())->map($row)->values()->all(),
            'meta' => ['page' => $page->currentPage(), 'pages' => $page->lastPage(), 'from' => $page->firstItem(), 'to' => $page->lastItem(), 'total' => $page->total(), ...$meta],
        ]);
    }
}
