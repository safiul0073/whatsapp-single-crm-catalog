<?php

namespace App\Modules\Commerce\Http\Middleware;

use Closure;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Http\Request;
use Symfony\Component\HttpFoundation\Response;

/** Owner app routes: an order, product, category or other record of another store answers 404, before the request is checked or read. */
class EnsureRecordInStore
{
    public function handle(Request $request, Closure $next): Response
    {
        $storeId = (int) $request->attributes->get('mobile_workspace_id');
        foreach ($request->route()->parameters() as $record) {
            abort_if($record instanceof Model && array_key_exists('workspace_id', $record->getAttributes()) && (int) $record->getAttribute('workspace_id') !== $storeId, 404);
        }

        return $next($request);
    }
}
