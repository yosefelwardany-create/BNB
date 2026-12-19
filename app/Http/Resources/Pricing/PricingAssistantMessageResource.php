<?php

declare(strict_types=1);

namespace App\Http\Resources\Pricing;

use App\Domain\Pricing\Assistant\Data\Suggestion;
use App\Domain\Pricing\Assistant\PricingBot;
use App\Domain\Pricing\Models\PricingAssistantMessage;
use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\JsonResource;

/**
 * One message in a chat with the pricing bot. A reply that carries
 * suggestions shows them as they were stored with its run, so what is
 * ticked and accepted is exactly what the reply showed; `run_expired` says
 * when they are too old to accept.
 *
 * @mixin PricingAssistantMessage
 */
class PricingAssistantMessageResource extends JsonResource
{
    /**
     * @return array<string, mixed>
     */
    public function toArray(Request $request): array
    {
        /** @var PricingAssistantMessage $message */
        $message = $this->resource;
        $run = $message->run_id === null ? null : $message->run;
        $suggestions = null;

        if ($run !== null) {
            $ids = $message->suggestion_ids;
            $suggestions = array_map(
                fn (array $stored): array => Suggestion::present($stored),
                $run->suggestionsWithIds(is_array($ids) ? $ids : null),
            );
        }

        return [
            'id' => $message->getKey(),
            'role' => $message->role,
            'author' => $message->role === PricingAssistantMessage::ROLE_ASSISTANT ? PricingBot::NAME : null,
            'content' => $message->content,
            'created_at' => $message->created_at?->toIso8601String(),
            'run_id' => $run?->getKey(),
            'suggestions' => $suggestions,
            'run_expires_at' => $run?->expires_at?->toIso8601String(),
            'run_expired' => $run === null ? null : $run->isExpired(),
        ];
    }
}
