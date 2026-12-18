<?php

declare(strict_types=1);

namespace App\Http\Requests\Pricing;

use App\Domain\Pricing\Assistant\PricingAlgorithm;
use Illuminate\Foundation\Http\FormRequest;

/**
 * Ask the pricing bot for suggestions: for some properties or all of the
 * person's, over the next `horizon_days` nights (90 unless given).
 */
class SuggestPricingRequest extends FormRequest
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
            'property_ids' => ['sometimes', 'nullable', 'array', 'max:'.PricingAlgorithm::MAX_PER_RUN],
            'property_ids.*' => ['string', 'max:64', 'distinct'],
            'horizon_days' => ['sometimes', 'nullable', 'integer', 'min:7', 'max:'.PricingAlgorithm::MAX_HORIZON],
        ];
    }
}
