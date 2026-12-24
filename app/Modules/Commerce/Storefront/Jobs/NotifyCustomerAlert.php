<?php

namespace App\Modules\Commerce\Storefront\Jobs;

use App\Modules\Commerce\Models\MobileCustomerDevice;
use App\Modules\Commerce\Services\FollowUpService;
use App\Modules\Commerce\Storefront\Models\Customer;
use App\Modules\Contacts\Services\ContactConsentService;
use App\Modules\NotificationTemplates\Notifications\MobileAlert;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Queue\Queueable;
use Illuminate\Support\Facades\Mail;

/**
 * Tells one storefront customer about a refund, withdrawal or Trend Lab update by app push and email.
 */
class NotifyCustomerAlert implements ShouldQueue
{
    use Queueable;

    public int $tries = 3;

    /** News the customer can turn off per channel, unlike an update about their own money. */
    public bool $optional = false;

    /**
     * @param  array<string, string>  $data
     */
    public function __construct(public int $workspaceId, public int $customerId, public string $title, public string $body, public array $data = [])
    {
        $this->onQueue('commerce-orders');
    }

    public function handle(ContactConsentService $consent): void
    {
        $customer = Customer::query()->where('workspace_id', $this->workspaceId)->with('contact')->find($this->customerId);
        if (! $customer) {
            return;
        }
        $contact = $customer->contact;
        $wants = fn (string $channel): bool => ! $this->optional || ($contact !== null && $consent->allows($contact, $channel, marketing: false));
        if ($wants('app')) {
            MobileCustomerDevice::query()->where('workspace_id', $this->workspaceId)->where('customer_reference', 'storefront:'.$customer->id)
                ->each(fn (MobileCustomerDevice $device) => rescue(fn () => $device->notify(new MobileAlert($this->title, $this->body, $this->data, $this->workspaceId)), report: true));
        }
        $email = $contact?->email;
        if ($email && $wants('email')) {
            $body = $this->optional ? $this->body."\n\n".__('Stop these emails: :url', ['url' => FollowUpService::unsubscribeUrl($contact)]) : $this->body;
            Mail::raw($body, function ($message) use ($email): void {
                $message->to($email)->subject($this->title);
            });
        }
    }
}
