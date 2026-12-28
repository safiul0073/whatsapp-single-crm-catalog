<?php

namespace App\Modules\Commerce\Services;

use App\Modules\Commerce\Models\StoreOrderSetting;
use App\Modules\Workspaces\Models\Workspace;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Storage;
use Illuminate\Validation\ValidationException;

/** The ways customers can pay a store by hand, with their icons and QR codes. */
class PaymentServicesService
{
    /**
     * Replaces the store's whole list. Pictures already saved stay unless they are replaced or removed.
     *
     * @param  list<array<string, mixed>>  $methods
     * @param  array<string, UploadedFile|null>  $icons  by service id
     * @param  array<string, UploadedFile|null>  $qrCodes  by service id
     */
    public function save(Workspace $workspace, array $methods, array $icons = [], array $qrCodes = []): void
    {
        $oldMethods = collect(StoreOrderSetting::paymentMethods($workspace->id))->keyBy('id');
        $images = [
            'icon_path' => ['input' => 'payment_icons', 'files' => $icons, 'remove' => 'remove_icon', 'dir' => 'payment-icons', 'error' => 'The icon could not be saved. Please retry.'],
            'qr_path' => ['input' => 'payment_qr_codes', 'files' => $qrCodes, 'remove' => 'remove_qr', 'dir' => 'payment-qr', 'error' => 'The QR code could not be saved. Please retry.'],
        ];
        $obsoleteFiles = [];

        foreach ($methods as &$method) {
            foreach ($images as $key => $image) {
                $oldPath = $oldMethods->get($method['id'])[$key] ?? null;
                if ($oldPath && empty($method[$image['remove']])) {
                    $method[$key] = $oldPath;
                }
                if (($image['files'][$method['id']] ?? null) instanceof UploadedFile) {
                    $method[$key] = $image['files'][$method['id']]->store($image['dir'].'/'.$workspace->id, 'public');
                    if (! $method[$key]) {
                        throw ValidationException::withMessages([$image['input'] => $image['error']]);
                    }
                }
                if ($oldPath && ($method[$key] ?? null) !== $oldPath) {
                    $obsoleteFiles[] = $oldPath;
                }
                unset($method[$image['remove']]);
            }
        }
        unset($method);

        foreach ($oldMethods as $oldMethod) {
            if (in_array($oldMethod['id'], array_column($methods, 'id'))) {
                continue;
            }
            foreach (array_keys($images) as $key) {
                if (! empty($oldMethod[$key])) {
                    $obsoleteFiles[] = $oldMethod[$key];
                }
            }
        }

        $workspaceSettings = $workspace->settings ?? [];
        $workspaceSettings['commerce']['payment_methods'] = $methods;
        $workspace->update(['settings' => $workspaceSettings]);

        foreach ($obsoleteFiles as $path) {
            if (str_starts_with($path, 'payment-icons/'.$workspace->id.'/') || str_starts_with($path, 'payment-qr/'.$workspace->id.'/')) {
                Storage::disk('public')->delete($path);
            }
        }
    }
}
