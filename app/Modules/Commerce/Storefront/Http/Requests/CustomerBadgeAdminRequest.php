<?php

namespace App\Modules\Commerce\Storefront\Http\Requests;

use App\Modules\Commerce\Storefront\Models\CustomerBadge;
use App\Modules\MarketingChannels\Services\WorkspaceResolver;
use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Validation\Rule;
use Illuminate\Validation\Validator;

class CustomerBadgeAdminRequest extends FormRequest
{
    public function authorize(): bool
    {
        return $this->user()?->can('commerce.badges.manage') ?? false;
    }

    protected function prepareForValidation(): void
    {
        $blank = fn (string $key): mixed => $this->input($key) === '' ? null : $this->input($key);
        $this->merge([
            'active' => $this->boolean('active'),
            'free_shipping' => $this->boolean('free_shipping'),
            'icon' => $this->input('icon', 'medal'),
            'color' => strtoupper((string) $this->input('color', '#9CA3AF')),
            'discount_value' => $this->input('discount_type') === 'none' ? 0 : $this->input('discount_value'),
            ...collect(['min_orders', 'min_spend', 'min_referrals', 'discount_min_order', 'free_shipping_min_order', 'description'])->mapWithKeys(fn (string $k): array => [$k => $blank($k)])->all(),
            // The form hides the limit for fixed amounts, so an old one must not keep capping them.
            'max_discount' => $this->input('discount_type') === 'percentage' ? $blank('max_discount') : null,
        ]);
    }

    public function rules(): array
    {
        $workspace = app(WorkspaceResolver::class)->current($this->user())->id;
        $money = ['nullable', 'numeric', 'min:0', 'max:9999999999'];

        return [
            'name' => ['required', 'string', 'max:60'],
            'color' => ['required', 'regex:/^#[0-9A-F]{6}$/'],
            'icon' => ['required', Rule::in(CustomerBadge::ICONS)],
            'description' => ['nullable', 'string', 'max:500'],
            'rank' => ['required', 'integer', 'min:1', 'max:1000', Rule::unique('commerce_customer_badges', 'rank')->where('workspace_id', $workspace)->ignore($this->route('id'))],
            'match' => ['required', 'in:all,any'],
            'min_orders' => ['nullable', 'integer', 'min:1', 'max:1000000'],
            'min_spend' => $money,
            'min_referrals' => ['nullable', 'integer', 'min:1', 'max:1000000'],
            'discount_type' => ['required', 'in:none,percentage,fixed'],
            'discount_value' => $this->input('discount_type') === 'percentage' ? ['required', 'numeric', 'gt:0', 'max:100'] : ['required', 'numeric', 'min:0', 'max:9999999999'],
            'max_discount' => $money,
            'discount_min_order' => $money,
            'free_shipping' => ['boolean'],
            'free_shipping_min_order' => $money,
            'applies_to' => ['required', 'in:all,retail,wholesale'],
            'active' => ['boolean'],
        ];
    }

    /**
     * Only one active badge may have no targets: it is the badge every customer starts with.
     *
     * @return array<int, callable>
     */
    public function after(): array
    {
        return [function (Validator $validator): void {
            if (! $this->boolean('active') || $this->filled('min_orders') || $this->filled('min_spend') || $this->filled('min_referrals')) {
                return;
            }
            $workspace = app(WorkspaceResolver::class)->current($this->user())->id;
            $other = CustomerBadge::query()->where('workspace_id', $workspace)->where('active', true)
                ->whereNull('min_orders')->whereNull('min_spend')->whereNull('min_referrals')
                ->when($this->route('id'), fn ($q, $id) => $q->whereKeyNot($id))->first();
            if ($other) {
                $validator->errors()->add('min_orders', __(':badge is already the starting badge. Set at least one target for this badge.', ['badge' => $other->name]));
            }
        }];
    }

    public function messages(): array
    {
        return [
            'rank.unique' => __('Another badge already uses this level number.'),
            'color.regex' => __('Pick a colour like #C0C0C0.'),
        ];
    }
}
