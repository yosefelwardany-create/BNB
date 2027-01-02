<?php

declare(strict_types=1);

namespace App\Domain\Home\Services;

use App\Domain\Home\Models\HomeAction;
use App\Domain\Home\Models\HomeActionTarget;
use App\Domain\Home\Models\HomeDay;
use App\Domain\Home\Models\HomeEntry;
use App\Domain\Home\Support\AgentNames;
use App\Domain\Messaging\Models\Conversation;
use App\Domain\Messaging\Models\Message;
use App\Domain\Operations\Models\PhotoCheck;
use App\Domain\Operations\Models\PhotoReference;
use App\Domain\Operations\Models\PhotoShot;
use App\Domain\Operations\PhotoChecks\PhotoCheckPresenter;
use App\Domain\Organization\Models\Organization;
use App\Domain\Properties\Models\Property;
use App\Domain\Reviews\Models\ReviewReplySetting;
use App\Domain\Users\Models\User;
use App\Domain\Users\Services\AccessControl;
use Illuminate\Support\Collection;

/**
 * The conversation as this person may read it now.
 *
 * What an entry is about, and the permissions it was written under, are
 * checked every time it is shown, so losing a property or a role closes what
 * was said about it, on old days too. Messages and photos are looked up again
 * rather than kept, and a switch on today's page shows what it is set to now.
 */
class HomePresenter
{
    /** @var array<string, Property|null> */
    private array $properties = [];

    public function __construct(
        private readonly AccessControl $access,
        private readonly HomeDays $days,
        private readonly HomeActions $actions,
        private readonly HomeSettings $settings,
        private readonly HomeScopes $scopes,
        private readonly PhotoCheckPresenter $photos,
    ) {}

    /** @return array<string, mixed> */
    public function day(HomeDay $day, User $user, Organization $organization): array
    {
        $today = $this->days->isToday($day, $organization);
        $entries = $day->entries()->with($this->relations())->get();

        return [
            'date' => $day->date(),
            'is_today' => $today,
            'read_only' => ! $today,
            'timezone' => $day->timezone,
            'focus' => $this->scopes->restore($user, $today ? $day->focus : null)->focus(),
            'drafts' => $today ? (object) $this->days->drafts($user) : (object) [],
            'entries' => $this->entries($entries, $user, $organization),
        ];
    }

    /**
     * @param  Collection<int, HomeEntry>  $entries
     * @return list<array<string, mixed>>
     */
    public function entries(Collection $entries, User $user, Organization $organization): array
    {
        if ($entries->isEmpty()) {
            return [];
        }

        $entries->each->loadMissing($this->relations());
        $visible = $this->access->restrictedPropertyIds($user, $organization);

        $carried = HomeEntry::query()->whereIn('carried_from_id', $entries->map->getKey()->all())->pluck('carried_from_id')->flip();

        return $entries->map(fn (HomeEntry $entry): array => $this->entry($entry, $user, $organization, $visible, $carried->has($entry->getKey())))->values()->all();
    }

    /** @return list<string> */
    private function relations(): array
    {
        return ['day', 'carriedFrom.day', 'action.targets', 'action.user', 'action.day'];
    }

    /**
     * @param  list<string>|null  $visible
     * @return array<string, mixed>
     */
    private function entry(HomeEntry $entry, User $user, Organization $organization, ?array $visible, bool $carried): array
    {
        $today = $this->days->isToday($entry->day, $organization);
        $hidden = $this->hidden($entry, $user, $organization, $visible);
        $late = $entry->status === HomeEntry::PENDING && $entry->expires_at?->isPast();
        $names = $entry->names;

        $shown = [
            'id' => (string) $entry->getKey(),
            'date' => $entry->day->date(),
            'role' => $entry->role,
            'author' => [
                'name' => $hidden !== null && $entry->role === HomeEntry::AGENT ? 'An agent' : (string) ($names['author'] ?? 'Habitat'),
                'property_id' => $hidden === null ? $entry->property_id : null,
                'property_name' => $hidden === null ? ($names['property'] ?? null) : null,
            ],
            'mode' => $entry->mode,
            'properties' => $hidden === null ? array_values($names['properties'] ?? []) : [],
            'body' => null,
            'blocks' => [],
            'status' => $late ? HomeEntry::FAILED : $entry->status,
            'simulated' => $hidden === null ? $entry->simulated : null,
            'action' => null,
            'reply_to_id' => $entry->reply_to_id,
            'carried_from' => $entry->carriedFrom === null ? null : [
                'date' => $entry->carriedFrom->day->date(),
                'entry_id' => (string) $entry->carried_from_id,
            ],
            'can_carry' => false,
            'hidden' => $hidden,
            'created_at' => $entry->created_at->toIso8601String(),
        ];

        if ($hidden !== null) {
            return $shown;
        }

        $action = $entry->action === null ? null : $this->actions->settle($entry->action);

        return [
            'body' => $late ? 'This did not answer in time. Ask again.' : $entry->body,
            'blocks' => array_values(array_filter(array_map(fn (array $block): ?array => $this->block($block, $today, $user), $entry->blocks))),
            'action' => $action === null ? null : $this->action($action, $today),
            'can_carry' => ! $today && ! $carried && $this->isOpen($entry, $action),
        ] + $shown;
    }

    /**
     * @param  list<string>|null  $visible  Null for every property.
     */
    private function hidden(HomeEntry $entry, User $user, Organization $organization, ?array $visible): ?string
    {
        if ($visible !== null && array_diff($entry->property_ids, $visible) !== []) {
            return 'This is about a property you no longer have access to.';
        }

        foreach ($entry->requires as $permission) {
            if (! $this->access->allowsAny($user, explode('|', $permission), $organization)) {
                return 'Your role no longer shows you this.';
            }
        }

        return null;
    }

    /** Left open on its day: a question still unanswered, or a change never confirmed. */
    private function isOpen(HomeEntry $entry, ?HomeAction $action): bool
    {
        return $action === null
            ? (bool) ($entry->origin['open'] ?? false)
            : in_array($action->status, [HomeAction::AWAITING, HomeAction::EXPIRED], true);
    }

    // ------------------------------------------------------------------
    // Actions
    // ------------------------------------------------------------------

    /** @return array<string, mixed> */
    private function action(HomeAction $action, bool $today): array
    {
        $undo = $today ? $this->actions->undoing($action) : null;

        return [
            'id' => (string) $action->getKey(),
            'tool' => $action->tool,
            'title' => $action->title,
            'effect' => $action->effect,
            'status' => $action->status,
            'consequence' => $action->consequence,
            'confirm_label' => $action->options['confirm_label'] ?? 'Confirm',
            'reason_prompt' => $action->options['reason_prompt'] ?? null,
            'acknowledge' => $action->options['acknowledge'] ?? null,
            'message_preview' => $action->options['message_preview'] ?? null,
            'targets' => $action->targets->map(fn (HomeActionTarget $target): array => [
                'id' => (string) $target->getKey(),
                'property_id' => $target->property_id,
                'property_name' => $target->property_name,
                'agent_name' => $target->agent_name,
                'record_label' => $target->record_label,
                'status' => $target->status,
                'before' => $target->before['label'] ?? null,
                'after' => $target->after['label'] ?? null,
                'reason' => $target->reason,
            ])->values()->all(),
            'can_confirm' => $today && $this->actions->canConfirm($action),
            'can_cancel' => $today && $action->status === HomeAction::AWAITING,
            'can_retry' => $today && $this->actions->canRetry($action),
            'can_undo' => $undo !== null,
            'undo_note' => $this->actions->undoNote($action),
            'can_apply_elsewhere' => $today && $this->actions->isReusable($action),
            'expires_at' => $action->status === HomeAction::AWAITING ? $action->expires_at->toIso8601String() : null,
            'confirmed_at' => $action->confirmed_at?->toIso8601String(),
            'confirmed_by' => $action->confirmed_at === null ? null : $action->user?->fullName(),
        ];
    }

    // ------------------------------------------------------------------
    // Blocks
    // ------------------------------------------------------------------

    /**
     * @param  array<string, mixed>  $block
     * @return array<string, mixed>|null
     */
    private function block(array $block, bool $today, User $user): ?array
    {
        return match ($block['type']) {
            'setting' => $this->setting($block, $today, $user),
            'messages' => $this->messages($block),
            'photos' => $this->pictures($block),
            'records' => ['items' => array_map(fn (array $item): array => ['buttons' => $this->buttons($item['buttons'], $today)] + $item, $block['items'])] + $block,
            'buttons' => ($items = $this->buttons($block['items'], $today)) === [] ? null : ['items' => $items] + $block,
            'choices' => ($options = $this->buttons($block['options'], $today)) === [] ? null : ['options' => $options] + $block,
            default => $block,
        };
    }

    /**
     * A past day can be read and followed to its records, not acted on.
     *
     * @param  list<array<string, mixed>>  $buttons
     * @return list<array<string, mixed>>
     */
    private function buttons(array $buttons, bool $today): array
    {
        return array_values(array_map(
            // An empty list and an empty object are not the same to a browser.
            static fn (array $button): array => $button['kind'] === 'tool' ? ['arguments' => (object) $button['arguments']] + $button : $button,
            array_filter($buttons, static fn (array $button): bool => $today || $button['kind'] === 'link'),
        ));
    }

    /**
     * @param  array<string, mixed>  $block
     * @return array<string, mixed>|null
     */
    private function setting(array $block, bool $today, User $user): ?array
    {
        $property = $this->property($block['property_id']);
        $setting = $block['setting'];

        if ($property === null || ! HomeSettings::isKnown($setting)) {
            return null;
        }

        $value = $today ? $this->settings->value($property, $setting) : $block['value_then'];
        $other = collect(HomeSettings::options($setting))->firstWhere(fn (array $option): bool => $option['value'] !== $value)['value'] ?? null;
        $whyNot = match (true) {
            ! $today => 'This is how it was that day.',
            $value === null => 'There is nothing to switch here yet.',
            default => $this->settings->refusal($user, $property, $setting, $setting === HomeSettings::REVIEW_REPLIES && $value !== ReviewReplySetting::DRAFT ? ReviewReplySetting::DRAFT : $other),
        };

        return [
            'type' => 'setting',
            'property_id' => (string) $property->getKey(),
            'property_name' => $property->displayName(),
            'setting' => $setting,
            'label' => HomeSettings::label($setting),
            'controls' => HomeSettings::controls($setting),
            'value' => $value,
            'value_label' => HomeSettings::valueLabel($setting, $value),
            'options' => HomeSettings::options($setting),
            'editable' => $whyNot === null,
            'why_not' => $whyNot,
            'caveat' => $today ? $this->settings->caveat($property, $setting) : null,
        ];
    }

    /**
     * @param  array<string, mixed>  $block
     * @return array<string, mixed>|null
     */
    private function messages(array $block): ?array
    {
        $thread = Conversation::query()->with(['guest', 'property'])->find($block['conversation_id']);

        if ($thread === null) {
            return ['type' => 'notice', 'tone' => 'neutral', 'text' => 'This conversation is no longer kept.'];
        }

        $guest = $thread->displayTitle();
        $agent = $thread->property === null ? 'The agent' : AgentNames::speaker($thread->property);

        return [
            'type' => 'messages',
            'conversation_id' => (string) $thread->getKey(),
            'guest' => $guest,
            'href' => '/inbox?conversation='.$thread->getKey(),
            'items' => $thread->messages()->reorder()->with('user')->whereKey($block['message_ids'])
                ->orderByRaw('COALESCE(sent_at, created_at)')->orderBy('id')->get()
                ->map(function (Message $message) use ($guest, $agent): array {
                    $byAgent = $message->author_type === 'ai' || isset($message->metadata['automatic_reply_to']);
                    $from = match (true) {
                        (bool) $message->is_internal_note => 'note',
                        $message->isFromGuest() => 'guest',
                        $byAgent || $message->author_type === 'system' => 'agent',
                        default => 'staff',
                    };

                    return [
                        'id' => (string) $message->getKey(),
                        'from' => $from,
                        'author' => match ($from) {
                            'guest' => $message->author_name ?: $guest,
                            'agent' => $byAgent ? $agent : ($message->author_name ?: 'Automation'),
                            default => $message->author_name ?: ($message->user?->name ?? 'Your team'),
                        },
                        'body' => (string) $message->body,
                        'at' => ($message->sent_at ?? $message->created_at)->toIso8601String(),
                    ];
                })->values()->all(),
        ];
    }

    /**
     * The submitted photo beside its reference, as they were when shown:
     * named by id, so a photo taken again later does not replace the one a
     * decision was made on.
     *
     * @param  array<string, mixed>  $block
     * @return array<string, mixed>|null
     */
    private function pictures(array $block): ?array
    {
        $check = PhotoCheck::query()->find($block['photo_check_id']);

        if ($check === null) {
            return ['type' => 'notice', 'tone' => 'neutral', 'text' => 'This photo check is no longer kept.'];
        }

        $shots = PhotoShot::query()->where('photo_check_id', $check->getKey())->whereKey(array_filter(array_column($block['items'], 'shot_id')))->get()->keyBy('id');
        $references = PhotoReference::query()->whereKey(array_filter(array_column($block['items'], 'reference_id')))->get()->keyBy('id');

        return [
            'type' => 'photos',
            'photo_check_id' => (string) $check->getKey(),
            'href' => '/turnovers/photo-checks?check='.$check->getKey(),
            'items' => array_map(function (array $item) use ($shots, $references): array {
                $shot = $shots->get($item['shot_id'] ?? '');
                $shown = $shot === null ? null : $this->photos->shot($shot);
                $reference = $references->get($item['reference_id'] ?? '');
                [$label, $tone] = match ($shown === null || $shown['photo'] === null ? null : $shown['status']) {
                    null => ['No photo yet', 'warning'],
                    PhotoShot::PASS => ['Matches', 'good'],
                    PhotoShot::CHECKING => ['Being compared', 'neutral'],
                    PhotoShot::RETAKE => ['Take it again', 'warning'],
                    PhotoShot::UNCHECKED => ['Could not be compared', 'warning'],
                    default => ['Does not match', 'danger'],
                };
                $notes = collect($shown['findings'] ?? [])->where('status', 'open')->map(fn (array $finding): string => trim((string) ($finding['note'] ?? $finding['fix'])))->filter()->take(3)->implode('; ');

                return [
                    'title' => $item['title'],
                    'status' => $shown['status'] ?? 'missing',
                    'status_label' => $label,
                    'tone' => $tone,
                    'note' => $notes !== '' ? $notes : ($shown['reason'] ?? $shown['summary'] ?? null),
                    'submitted' => ($shown['photo'] ?? null) === null ? null : ['url' => $shown['photo']['url'], 'taken_at' => $shown['taken_at'], 'taken_by' => $shown['taken_by']],
                    'reference' => $reference === null ? null : ['url' => $reference->url(), 'taken_at' => $reference->created_at?->toIso8601String(), 'taken_by' => null],
                ];
            }, $block['items']),
        ];
    }

    private function property(string $id): ?Property
    {
        return array_key_exists($id, $this->properties) ? $this->properties[$id] : $this->properties[$id] = Property::query()->find($id);
    }
}
