<?php

namespace App\Panels\User\Controllers;

use App\Http\Controllers\Controller;
use App\Modules\NotificationTemplates\Notifications\BrowserAlert;
use App\Modules\NotificationTemplates\Services\OwnerAlertService;
use App\Panels\User\Requests\AlertSettingsRequest;
use App\Panels\User\Requests\PushSubscriptionRequest;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Http\Response;
use Illuminate\Support\Carbon;
use Illuminate\View\View;

/**
 * Store alerts for the signed-in team member: pop-ups, their settings and browser push.
 */
class AlertController extends Controller
{
    public function __construct(protected OwnerAlertService $alerts) {}

    public function recent(Request $request): JsonResponse
    {
        $after = Carbon::createFromTimestamp(max(0, $request->integer('after')));

        return response()->json(['data' => $this->alerts->since($request->user(), $after), 'now' => now()->getTimestamp()]);
    }

    public function edit(Request $request): View
    {
        return view('panels.user.system-notifications.settings', [
            'types' => $this->alerts->types(),
            'preferences' => $this->alerts->preferences($request->user()),
            'pushKey' => $this->alerts->pushKey(),
        ]);
    }

    public function update(AlertSettingsRequest $request): RedirectResponse
    {
        $this->alerts->savePreferences($request->user(), (array) $request->validated('alerts'));

        return redirect()->route('user.system-notifications.settings')->with('success', __('Alert settings saved.'));
    }

    public function subscribe(PushSubscriptionRequest $request): Response
    {
        $request->user()->updatePushSubscription($request->validated('endpoint'), $request->validated('keys.p256dh'), $request->validated('keys.auth'), $request->validated('encoding') ?? 'aes128gcm');

        return response()->noContent();
    }

    public function unsubscribe(PushSubscriptionRequest $request): Response
    {
        $request->user()->deletePushSubscription($request->validated('endpoint'));

        return response()->noContent();
    }

    /** Sends a test to this person's own browsers. */
    public function test(Request $request): Response
    {
        abort_unless($this->alerts->pushKey() && $request->user()->pushSubscriptions()->exists(), 422, __('Turn on browser alerts first.'));
        $request->user()->notify(new BrowserAlert('message', __('Test alert'), __('Browser alerts work on this device.'), route('user.system-notifications.settings'), true, true));

        return response()->noContent();
    }
}
