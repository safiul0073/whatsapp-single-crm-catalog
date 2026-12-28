<?php

namespace App\Modules\Commerce\Storefront\Http\Requests;

use App\Modules\Commerce\Storefront\Services\SmartFitService;
use Closure;
use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Validation\Rule;
use Illuminate\Validation\Validator;

class SmartFitAdminRequest extends FormRequest
{
    public const TABS = ['products', 'rules', 'feedback'];

    /** Product lists: chart needs a fix, no chart, switched off, working. */
    public const LISTS = ['attention', 'missing', 'off', 'ready'];

    /** Groups that have their own rules; a unisex product uses the men's. */
    public const RULE_GROUPS = ['men', 'women', 'children'];

    public function authorize(): bool
    {
        $reads = in_array($this->route()->getActionMethod(), ['index', 'test'], true);

        return $this->user()?->can($reads ? 'commerce.products.view' : 'commerce.products.manage') ?? false;
    }

    /**
     * @return array<string, array<int, mixed>>
     */
    public function rules(): array
    {
        return match ($this->route()->getActionMethod()) {
            'index' => ['tab' => ['nullable', Rule::in(self::TABS)], 'list' => ['nullable', Rule::in(self::LISTS)], 'page' => ['nullable', 'integer', 'min:1']],
            'settings' => ['enabled' => ['required', 'boolean']],
            'rules' => $this->ruleRules(),
            'test' => [
                'product_id' => ['required', 'integer'],
                'group' => ['nullable', Rule::in(['men', 'women'])],
                'height' => ['nullable', 'numeric', 'between:60,250'],
                'weight' => ['nullable', 'numeric', 'between:4,350'],
                'body_type' => ['nullable', Rule::in(SmartFitService::BODY_TYPES)],
                'preference' => ['nullable', Rule::in(SmartFitService::PREFERENCES)],
                'chest' => ['nullable', 'numeric', 'between:35,220'],
                'waist' => ['nullable', 'numeric', 'between:30,220'],
                'hip' => ['nullable', 'numeric', 'between:35,230'],
                'inseam' => ['nullable', 'numeric', 'between:15,115'],
            ],
            default => [],
        };
    }

    /**
     * @return array<int, Closure>
     */
    public function after(): array
    {
        return [function (Validator $validator): void {
            if ($this->route()->getActionMethod() !== 'rules' || $validator->errors()->isNotEmpty()) {
                return;
            }
            $labels = SmartFitService::labels();
            foreach (self::RULE_GROUPS as $group) {
                foreach (['chest', 'hip'] as $measurement) {
                    $room = array_map(fn (string $fit): float => (float) $this->input("rules.$group.$measurement.$fit"), SmartFitService::FITS);
                    if (! $this->rises($room)) {
                        $validator->errors()->add("rules.$group.$measurement", __(':group, :part: a looser fit cannot have less room than a tighter one.', ['group' => $labels['group'][$group], 'part' => $labels['measurement'][$measurement]]));
                    }
                }
            }
            if (! $this->rises(array_map(fn (string $level): float => (float) $this->input("stretch.$level"), SmartFitService::STRETCH))) {
                $validator->errors()->add('stretch', __('A stretchier fabric cannot stretch less than a stiffer one.'));
            }
        }];
    }

    /**
     * The validated rules as numbers, ready to save.
     *
     * @return array<string, mixed>
     */
    public function numbers(): array
    {
        $values = $this->safe()->only(['rules', 'stretch', 'elastic_waist', 'feedback']);
        array_walk_recursive($values, function (mixed &$value): void {
            $value += 0;
        });

        return $values;
    }

    /**
     * @return array<string, array<int, mixed>>
     */
    private function ruleRules(): array
    {
        $rules = [];
        foreach (self::RULE_GROUPS as $group) {
            foreach (['chest', 'hip'] as $measurement) {
                foreach (SmartFitService::FITS as $fit) {
                    $rules["rules.$group.$measurement.$fit"] = ['required', 'numeric', 'between:-10,60'];
                }
            }
            $rules["rules.$group.waist"] = ['required', 'numeric', 'between:-10,30'];
            $rules["rules.$group.preference.slim"] = ['required', 'numeric', 'between:-20,0'];
            $rules["rules.$group.preference.loose"] = ['required', 'numeric', 'between:0,20'];
        }
        foreach (SmartFitService::STRETCH as $level) {
            $rules["stretch.$level"] = ['required', 'numeric', 'between:0,60'];
        }

        return $rules + [
            'elastic_waist.relaxed_percent' => ['required', 'numeric', 'between:60,110'],
            'elastic_waist.stretch_percent' => ['required', 'numeric', 'between:0,100'],
            'feedback.min_replies' => ['required', 'integer', 'between:3,1000'],
            'feedback.agree_percent' => ['required', 'integer', 'between:51,100'],
        ];
    }

    /**
     * @param  list<float>  $values
     */
    private function rises(array $values): bool
    {
        $sorted = $values;
        sort($sorted);

        return $sorted === $values;
    }
}
