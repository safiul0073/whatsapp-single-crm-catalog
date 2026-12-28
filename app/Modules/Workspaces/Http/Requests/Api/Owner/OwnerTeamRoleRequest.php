<?php

namespace App\Modules\Workspaces\Http\Requests\Api\Owner;

use App\Modules\MarketingChannels\Services\WorkspaceResolver;
use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Validation\Rule;

class OwnerTeamRoleRequest extends FormRequest
{
    public function authorize(): bool
    {
        return app(WorkspaceResolver::class)->current($this->user())?->isOwner($this->user()) === true;
    }

    /**
     * @return array<string, array<int, mixed>>
     */
    public function rules(): array
    {
        $workspaceId = app(WorkspaceResolver::class)->current($this->user())->id;

        return [
            'name' => ['required', 'string', 'max:50', Rule::unique('workspace_roles', 'name')->where('workspace_id', $workspaceId)],
            'description' => ['nullable', 'string', 'max:255'],
        ];
    }

    /**
     * @return array<string, string>
     */
    public function messages(): array
    {
        return [
            'name.required' => __('Please name the role.'),
            'name.unique' => __('You already have a role with this name.'),
        ];
    }
}
