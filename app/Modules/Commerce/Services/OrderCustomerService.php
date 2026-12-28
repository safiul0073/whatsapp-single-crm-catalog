<?php

namespace App\Modules\Commerce\Services;

use App\Modules\Commerce\Models\Order;
use App\Modules\Commerce\Storefront\Models\Customer;
use App\Modules\Commerce\Storefront\Models\CustomerAddress;

/** Corrects the contact details of an order's customer on the order, the contact and their saved address. */
class OrderCustomerService
{
    /**
     * @param  array{name: string, phone?: ?string, email?: ?string, address_line1?: ?string, address_line2?: ?string, city?: ?string, state?: ?string, postal_code?: ?string, country?: ?string}  $data
     */
    public function update(Order $order, array $data): void
    {
        $addressData = array_filter([
            'name' => $data['name'],
            'phone' => $data['phone'] ?? null,
            'line1' => $data['address_line1'] ?? null,
            'line2' => $data['address_line2'] ?? null,
            'city' => $data['city'] ?? null,
            'state' => $data['state'] ?? null,
            'postal_code' => $data['postal_code'] ?? null,
            'country' => $data['country'] ?? null,
        ]);

        $contact = $order->contact;
        if ($contact) {
            $customFields = $contact->custom_fields ?? [];
            if (! empty($addressData)) {
                $customFields['address'] = $addressData;
            }
            $contactUpdate = [
                'name' => $data['name'],
                'custom_fields' => $customFields,
            ];
            if (! empty($data['phone'])) {
                $contactUpdate['phone'] = $data['phone'];
            }
            if (! empty($data['email'])) {
                $contactUpdate['email'] = $data['email'];
            }
            if (! empty($addressData['city'])) {
                $contactUpdate['city'] = $addressData['city'];
            }
            if (! empty($addressData['country'])) {
                $contactUpdate['country'] = $addressData['country'];
            }
            $contact->update($contactUpdate);

            $customer = Customer::query()->where('workspace_id', $order->workspace_id)->where('contact_id', $contact->id)->first();
            if ($customer && ! empty($addressData)) {
                $defaultAddress = CustomerAddress::query()->where('customer_id', $customer->id)->orderByDesc('is_default')->first();
                if ($defaultAddress) {
                    $defaultAddress->update(['address' => array_merge($defaultAddress->address ?? [], $addressData)]);
                } else {
                    CustomerAddress::query()->create([
                        'workspace_id' => $order->workspace_id,
                        'customer_id' => $customer->id,
                        'label' => 'Primary Contact',
                        'is_default' => true,
                        'address' => $addressData,
                    ]);
                }
            }
        }

        $snapshot = $order->customer_snapshot ?? [];
        $snapshot['name'] = $data['name'];
        if (! empty($data['phone'])) {
            $snapshot['phone'] = $data['phone'];
        }
        if (! empty($data['email'])) {
            $snapshot['email'] = $data['email'];
        }
        if (! empty($addressData)) {
            $snapshot['address'] = $addressData;
        }
        $order->update(['customer_snapshot' => $snapshot]);
    }
}
