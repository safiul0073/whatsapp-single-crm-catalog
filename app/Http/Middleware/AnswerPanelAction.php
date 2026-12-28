<?php

namespace App\Http\Middleware;

use Closure;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Str;
use Symfony\Component\HttpFoundation\Response;

/**
 * Lets the owner app use a panel controller's action as it is, so both apps follow the same rules.
 * The panel answers with a redirect and a message for the next page; the owner app gets that message as JSON.
 */
class AnswerPanelAction
{
    /** With "saved", an action that did its work but reports a problem is a warning, not a failure. */
    public function handle(Request $request, Closure $next, string $onError = 'failed'): Response
    {
        $request->route()->forgetParameter('workspace');
        $response = $next($request);

        if (! $response instanceof RedirectResponse) {
            return $response;
        }

        $messages = array_filter([
            'success' => $request->session()->pull('success'),
            'warning' => $request->session()->pull('warning'),
            'error' => $request->session()->pull('error'),
        ]);

        if (isset($messages['error']) && $onError !== 'saved') {
            return response()->json(['message' => implode(' ', array_filter([$messages['error'], $messages['warning'] ?? null]))], 422);
        }

        $warning = implode(' ', array_filter([$messages['error'] ?? null, $messages['warning'] ?? null])) ?: null;

        return response()->json([
            'message' => $messages['success'] ?? $warning ?? __('Saved.'),
            'data' => ['warning' => $warning, 'id' => $this->openedRecord($request, $response)],
        ]);
    }

    /** The new record's id, when the panel opens it after creating it. */
    protected function openedRecord(Request $request, RedirectResponse $response): ?int
    {
        $path = (string) parse_url($response->getTargetUrl(), PHP_URL_PATH);

        return $request->isMethod('POST') && str_starts_with($path, '/dashboard/') && ctype_digit($id = Str::afterLast($path, '/')) ? (int) $id : null;
    }
}
