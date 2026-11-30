<?php

namespace App\Http\Requests;

use App\Models\Issue;
use Illuminate\Contracts\Validation\ValidationRule;
use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Validation\Rule;

class UpdateIssueRequest extends FormRequest
{
    /**
     * Determine if the user is authorized to make this request.
     */
    public function authorize(): bool
    {
        return $this->user()?->can('admin') ?? false;
    }

    /**
     * Get the validation rules that apply to the request.
     *
     * @return array<string, ValidationRule|array<mixed>|string>
     */
    public function rules(): array
    {
        $status = Rule::in(Issue::MANUAL_STATUSES);
        $severity = Rule::in(Issue::SEVERITIES);

        return [
            'comment' => ['required', 'string', 'max:5000'],
            ...match ($this->route()?->getName()) {
                'issues.update' => ['status' => ['nullable', $status], 'severity' => ['nullable', $severity]],
                'issues.status' => ['status' => ['required', $status]],
                'issues.severity' => ['severity' => ['required', $severity]],
                default => [],
            },
        ];
    }
}
