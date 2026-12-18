<?php

declare(strict_types=1);

namespace App\Http\Requests\Pricing;

use Illuminate\Foundation\Http\FormRequest;

/**
 * Undo an accepted batch. `force` puts the old values back over changes a
 * person made by hand since; it never overrides a later accepted batch.
 */
class UndoSuggestionBatchRequest extends FormRequest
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
            'force' => ['sometimes', 'nullable', 'boolean'],
        ];
    }
}
