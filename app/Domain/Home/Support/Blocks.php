<?php

declare(strict_types=1);

namespace App\Domain\Home\Support;

use App\Domain\Home\Data\HomeContext;
use App\Domain\Home\Data\HomeRecord;
use App\Domain\Home\Data\HomeScope;
use App\Domain\Properties\Models\Property;
use Carbon\CarbonImmutable;
use Illuminate\Support\Collection;

/**
 * The pieces an answer is shown with, in the exact shapes
 * `frontend/src/api/home.ts` names.
 *
 * `messages`, `photos` and `setting` are written as references: what they show
 * is read again each time, behind the permission that guards it then.
 */
final class Blocks
{
    /** @return array<string, mixed> */
    public static function figure(string $label, string|int $value, ?string $hint = null, string $tone = 'neutral', ?string $href = null): array
    {
        return ['label' => $label, 'value' => (string) $value, 'hint' => $hint, 'tone' => $tone, 'href' => $href];
    }

    /**
     * @param  list<array<string, mixed>>  $items
     * @return array<string, mixed>
     */
    public static function figures(array $items): array
    {
        return ['type' => 'figures', 'items' => $items];
    }

    /**
     * @param  list<array{0: string, 1: string, 2: string}>  $columns  [key, label, type]
     * @param  list<array<string, mixed>>  $rows
     * @param  array<string, mixed>|null  $totals
     * @param  list<array{label: string, path: string, filename: string}>  $exports
     * @return array<string, mixed>
     */
    public static function table(?string $title, array $columns, array $rows, ?array $totals = null, ?string $href = null, array $exports = []): array
    {
        return [
            'type' => 'table',
            'title' => $title,
            'columns' => array_map(static fn (array $column): array => ['key' => $column[0], 'label' => $column[1], 'type' => $column[2]], $columns),
            'rows' => $rows,
            'totals' => $totals,
            'href' => $href,
            'exports' => $exports,
        ];
    }

    /**
     * @param  list<string>  $series
     * @param  list<array{label: string, values: list<float|int|null>}>  $points
     * @return array<string, mixed>
     */
    public static function chart(string $title, string $unit, array $series, array $points, ?string $currency = null): array
    {
        return ['type' => 'chart', 'title' => $title, 'unit' => $unit, 'currency' => $currency, 'series' => $series, 'points' => $points];
    }

    /**
     * @param  list<array<string, mixed>>  $items
     * @return array<string, mixed>
     */
    public static function records(?string $title, array $items, ?string $empty = null): array
    {
        return ['type' => 'records', 'title' => $title, 'empty' => $empty, 'items' => $items];
    }

    /**
     * @param  list<array<string, mixed>>  $buttons
     * @return array<string, mixed>
     */
    public static function record(string $title, ?string $subtitle = null, ?string $meta = null, string $tone = 'neutral', ?string $propertyId = null, array $buttons = []): array
    {
        return [
            'title' => $title,
            'subtitle' => $subtitle,
            'meta' => $meta,
            'tone' => $tone,
            'property_id' => $propertyId,
            'buttons' => array_values(array_filter($buttons)),
        ];
    }

    /** @return array<string, mixed> */
    public static function notice(string $text, string $tone = 'neutral'): array
    {
        return ['type' => 'notice', 'tone' => $tone, 'text' => $text];
    }

    /** @return array<string, mixed> */
    public static function step(string $text, string $label, string $href, bool $external = false): array
    {
        return ['type' => 'step', 'text' => $text, 'label' => $label, 'href' => $href, 'external' => $external];
    }

    /**
     * @param  list<array<string, mixed>>  $options
     * @return array<string, mixed>
     */
    public static function choices(string $prompt, array $options): array
    {
        return ['type' => 'choices', 'prompt' => $prompt, 'options' => array_values($options)];
    }

    /**
     * @param  list<array<string, mixed>|null>  $items
     * @return array<string, mixed>
     */
    public static function buttons(array $items): array
    {
        return ['type' => 'buttons', 'items' => array_values(array_filter($items))];
    }

    /**
     * Which properties were looked at, and where something is missing.
     *
     * @param  list<array{name: string, why: string}>  $missing
     * @return array<string, mixed>
     */
    public static function coverage(HomeContext $context, array $missing = []): array
    {
        return [
            'type' => 'coverage',
            'checked' => $context->properties->map(fn (Property $property): array => ['id' => $property->getKey(), 'name' => $property->displayName()])->values()->all(),
            'missing' => $missing,
            'as_of' => CarbonImmutable::now()->toIso8601String(),
        ];
    }

    /** @return array<string, mixed> */
    public static function setting(Property $property, string $setting, mixed $value): array
    {
        return ['type' => 'setting', 'property_id' => $property->getKey(), 'setting' => $setting, 'value_then' => $value];
    }

    /**
     * @param  list<string>  $messageIds
     * @return array<string, mixed>
     */
    public static function messages(string $conversationId, array $messageIds): array
    {
        return ['type' => 'messages', 'conversation_id' => $conversationId, 'message_ids' => $messageIds];
    }

    /**
     * @param  list<array{title: string, shot_id: string|null, reference_id: string|null}>  $items
     * @return array<string, mixed>
     */
    public static function photos(string $checkId, array $items): array
    {
        return ['type' => 'photos', 'photo_check_id' => $checkId, 'items' => $items];
    }

    /**
     * A change, as a button: pressing it makes a preview, never the change.
     *
     * @param  array<string, mixed>  $arguments
     * @param  list<string>  $propertyIds
     * @return array<string, mixed>
     */
    public static function tool(string $label, string $tool, array $arguments, array $propertyIds): array
    {
        return ['kind' => 'tool', 'label' => $label, 'tool' => $tool, 'arguments' => $arguments, 'property_ids' => $propertyIds];
    }

    /**
     * A question, as a button: sent as the person's own message.
     *
     * @param  Collection<int, Property>|null  $to  One or more agents; null for Habitat.
     * @return array<string, mixed>
     */
    public static function ask(string $label, string $message, ?Collection $to = null, ?HomeRecord $record = null): array
    {
        $mode = match (true) {
            $to === null => HomeScope::HABITAT,
            $to->count() === 1 => HomeScope::AGENT,
            default => HomeScope::GROUP,
        };

        return ['kind' => 'ask', 'label' => $label, 'message' => $message, 'mode' => $mode, 'property_ids' => $to?->pluck('id')->values()->all() ?? [], 'record' => $record?->toArray()];
    }

    /** @return array<string, mixed> */
    public static function link(string $label, string $href): array
    {
        return ['kind' => 'link', 'label' => $label, 'href' => $href];
    }
}
