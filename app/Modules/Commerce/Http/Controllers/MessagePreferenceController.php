<?php

namespace App\Modules\Commerce\Http\Controllers;

use App\Http\Controllers\Controller;
use App\Modules\Contacts\Models\Contact;
use App\Modules\Contacts\Services\ContactConsentService;
use App\Modules\Workspaces\Models\Workspace;
use Illuminate\Http\Request;
use Illuminate\View\View;

/**
 * The page behind "Stop these emails". Opening it changes nothing, because mail scanners open
 * every link; the button, or the mail app's own one-tap unsubscribe, does.
 */
class MessagePreferenceController extends Controller
{
    public function show(Request $request, Contact $contact, ContactConsentService $consent): View
    {
        return $this->page($request, $contact, ! $consent->allows($contact, 'email', marketing: false));
    }

    public function stop(Request $request, Contact $contact, ContactConsentService $consent): View
    {
        $consent->choose($contact, ['email' => false], ContactConsentService::BY_EMAIL_LINK);

        return $this->page($request, $contact, true);
    }

    private function page(Request $request, Contact $contact, bool $stopped): View
    {
        return view('commerce::public.message-preferences', [
            'storeName' => (string) Workspace::query()->whereKey($contact->workspace_id)->value('name'),
            'stopUrl' => $request->fullUrl(),
            'stopped' => $stopped,
        ]);
    }
}
