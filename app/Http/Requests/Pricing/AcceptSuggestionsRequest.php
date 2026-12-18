<?php

declare(strict_types=1);

namespace App\Http\Requests\Pricing;

use Illuminate\Foundation\Http\FormRequest;

/**
 * Accept some of a run's suggestions: exactly the ones listed.
 */
class AcceptSuggestionsRequest extends FormRequest
{
    public function authorize(): bool
    {
        return true;
    }

    /**
     * @return array<string, mixed>
     */
    public function rules(): array
    {
        return [
            'run_id' => ['required', 'string', 'max:64'],
            'suggestion_ids' => ['required', 'array', 'min:1', 'max:200'],
            'suggestion_ids.*' => ['required', 'string', 'max:64', 'distinct'],
        ];
    }

    /**
     * @return array<string, string>
     */
    public function messages(): array
    {
        return [
            'suggestion_ids.required' => 'Select at least one suggestion to accept.',
            'suggestion_ids.min' => 'Select at least one suggestion to accept.',
        ];
    }
}
