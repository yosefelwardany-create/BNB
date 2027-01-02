<?php

declare(strict_types=1);

namespace App\Domain\Home\Tools\Write;

use App\Domain\Agents\DataObjects\AgentBrief;
use App\Domain\Home\Data\ActionDraft;
use App\Domain\Home\Data\HomeContext;
use App\Domain\Home\Data\TargetDraft;
use App\Domain\Home\Data\TargetOutcome;
use App\Domain\Home\Data\ToolCall;
use App\Domain\Home\Models\HomeAction;
use App\Domain\Home\Models\HomeActionTarget;
use App\Domain\Home\Services\HomeSettings;
use App\Domain\Home\Support\Blocks;
use App\Domain\Home\Support\Words;
use App\Domain\Properties\Models\Property;
use App\Domain\Reviews\Models\ReviewReplySetting;
use App\Domain\Users\Models\User;
use App\Domain\Users\Services\AccessControl;
use Illuminate\Validation\Rule;

/**
 * One switch of the agents, at one property or at many.
 *
 * The only reusable decision here: what carries to another property is the
 * switch and its value, and nothing else about where it was first made.
 */
class AgentSettingTool extends Changes
{
    /** What changing each one takes, as its own screen asks. */
    private const NEEDS = [
        HomeSettings::AGENT => ['properties.update'],
        HomeSettings::AUTOMATIC_REPLIES => ['properties.update', 'messages.send'],
        HomeSettings::PREAPPROVAL => ['properties.update', 'messages.send'],
        HomeSettings::LEARNING => ['agents.manage'],
        HomeSettings::REVIEW_REPLIES => ['reviews.auto_reply'],
        HomeSettings::PHOTO_CHECK => ['inspections.manage'],
    ];

    public function __construct(private readonly HomeSettings $settings, private readonly AccessControl $access) {}

    public static function key(): string
    {
        return 'agent_setting';
    }

    public function describe(): string
    {
        return 'Turn an agent’s switches on or off: automatic replies, inquiries, learning, review replies, photo check';
    }

    public function permissions(): array
    {
        return ['properties.update|agents.manage|reviews.auto_reply|inspections.manage'];
    }

    public function arguments(): array
    {
        return [
            'setting' => ['required', Rule::in(HomeSettings::keys())],
            'value' => ['required_without:values'],
            // A value per property: how an undo sets each one back to its own.
            'values' => ['sometimes', 'array', 'max:200'],
        ];
    }

    public function isReusable(): bool
    {
        return true;
    }

    public function prepare(HomeContext $context, array $arguments): ActionDraft
    {
        $setting = $arguments['setting'];
        $wanted = fn (Property $property): mixed => isset($arguments['values'])
            ? ($arguments['values'][$property->getKey()] ?? null)
            : $arguments['value'];

        $standing = $this->settings->values($context->properties, $setting);

        $targets = $context->properties->map(function (Property $property) use ($context, $setting, $wanted, $standing): TargetDraft {
            $value = $wanted($property);

            if (! HomeSettings::accepts($setting, $value)) {
                $this->refuse('That is not a value “'.HomeSettings::label($setting).'” can have.');
            }

            $now = $standing[$property->getKey()];
            $before = $this->state($now, HomeSettings::valueLabel($setting, $now));
            $after = $this->state($value, HomeSettings::valueLabel($setting, $value));
            $refusal = $now === $value ? null : $this->settings->refusal($context->user, $property, $setting, $value);

            return new TargetDraft(
                $property,
                match (true) {
                    $now === $value => HomeActionTarget::ALREADY,
                    $refusal === null => HomeActionTarget::READY,
                    ! $this->may($context->user, $property, $setting) => HomeActionTarget::UNAVAILABLE,
                    default => HomeActionTarget::INELIGIBLE,
                },
                $before,
                $after,
                $refusal,
            );
        })->values()->all();

        $ready = array_values(array_filter($targets, static fn (TargetDraft $target): bool => $target->isReady()));
        $label = HomeSettings::label($setting);
        $one = count($targets) === 1 ? $targets[0] : null;
        $same = ! isset($arguments['values']);
        $to = $same ? HomeSettings::valueLabel($setting, $arguments['value']) : 'what it was';

        return new ActionDraft(
            title: $label.': '.($same ? $to : 'set back'),
            effect: match (true) {
                $ready === [] => 'There is nothing to change.',
                $one !== null => sprintf('Sets “%s” at %s from “%s” to “%s”. %s Nothing else changes.', $label, $one->property->displayName(), $one->before['label'], $one->after['label'], HomeSettings::controls($setting)),
                default => sprintf('Sets “%s” to %s at %s: %s. %s Nothing else changes.', $label, $same ? "“{$to}”" : $to, Words::count(count($ready), 'property', 'properties'), Words::list(array_map(static fn (TargetDraft $target): string => $target->property->displayName(), $ready), 6), HomeSettings::controls($setting)),
            },
            consequence: HomeAction::SETTING,
            targets: $targets,
            confirmLabel: count($ready) > 1 ? 'Change '.count($ready).' properties' : 'Change it',
            arguments: $arguments,
            body: match (true) {
                $one !== null && $one->status === HomeActionTarget::ALREADY => sprintf('%s at %s is already “%s”.', $label, $one->property->displayName(), $one->after['label']),
                $one !== null && ! $one->isReady() => sprintf('%s at %s is “%s”, and cannot be changed: %s', $label, $one->property->displayName(), $one->before['label'], $one->reason),
                $one !== null => sprintf('%s at %s is “%s” now. This would set it to “%s”.', $label, $one->property->displayName(), $one->before['label'], $one->after['label']),
                $ready === [] => 'None of these properties would change.',
                default => sprintf('%s of %s would change. Look through them first.', count($ready), Words::count(count($targets), 'property', 'properties')),
            },
            acknowledge: $this->warning($setting, $ready),
        );
    }

    public function current(HomeActionTarget $target, HomeAction $action): mixed
    {
        $property = Property::query()->find($target->property_id);

        return $property === null ? null : $this->settings->value($property, $action->arguments['setting']);
    }

    public function run(HomeAction $action, HomeActionTarget $target, User $user): TargetOutcome
    {
        $property = Property::query()->findOrFail($target->property_id);
        $setting = $action->arguments['setting'];
        $value = $target->after['value'];
        $outcome = $this->settings->apply($user, $property, $setting, $value);

        if (! $outcome['ok']) {
            return TargetOutcome::failed((string) $outcome['reason']);
        }

        // What it reads now is the evidence, not that nothing complained.
        if ($this->settings->value($property->refresh(), $setting) !== $value) {
            return TargetOutcome::failed('It was sent, and the setting still reads as before. Look at it on the Agents page.');
        }

        return $outcome['changed'] ? TargetOutcome::done() : TargetOutcome::already((string) ($outcome['reason'] ?? 'It was already set so.'));
    }

    public function undo(HomeAction $action): ?ToolCall
    {
        $setting = $action->arguments['setting'];
        $changed = $action->targets->filter(fn (HomeActionTarget $target): bool => $target->status === HomeActionTarget::SUCCEEDED
            && ($target->result['changed'] ?? false) && $target->property_id !== null
            // "On for some of its apartments" is not something one switch can set back.
            && HomeSettings::accepts($setting, $target->before['value'] ?? null));

        if ($changed->isNotEmpty()) {
            $now = $this->settings->values(Property::query()->whereKey($changed->pluck('property_id')->all())->get(), $setting);
            // Somebody has set it since: their choice is not ours to undo.
            $changed = $changed->filter(fn (HomeActionTarget $target): bool => ($now[$target->property_id] ?? null) === ($target->after['value'] ?? null));
        }

        return $changed->isEmpty() ? null : new ToolCall(self::key(), [
            'setting' => $setting,
            'values' => $changed->mapWithKeys(fn (HomeActionTarget $target): array => [$target->property_id => $target->before['value']])->all(),
        ]);
    }

    public function undoNote(HomeAction $action): ?string
    {
        return match ($action->arguments['setting'] ?? null) {
            HomeSettings::PREAPPROVAL => 'Undo sets the switch back. A pre-approval already sent stays sent.',
            HomeSettings::AUTOMATIC_REPLIES, HomeSettings::AGENT => 'Undo sets the switch back. A reply already sent stays sent.',
            HomeSettings::REVIEW_REPLIES => 'Undo sets the choice back. A review reply already posted stays posted.',
            HomeSettings::PHOTO_CHECK => $action->targets->contains(static fn (HomeActionTarget $target): bool => ($target->before['value'] ?? null) === HomeSettings::MIXED)
                ? 'Where it was on for only some apartments, undo cannot set it back. Set each one on the Turnovers page.'
                : null,
            default => null,
        };
    }

    public function after(HomeAction $action): array
    {
        $target = $action->targets->count() === 1 ? $action->targets->first() : null;
        $property = $target?->property_id === null ? null : Property::query()->find($target->property_id);

        return $property === null ? [] : [Blocks::setting($property, $action->arguments['setting'], $target->after['value'] ?? null)];
    }

    private function may(User $user, Property $property, string $setting): bool
    {
        return $this->access->allowsAll($user, self::NEEDS[$setting], $property->organization_id);
    }

    /**
     * What somebody has to tick before agents start writing to guests, or to
     * the public, without a person reading it first.
     *
     * @param  list<TargetDraft>  $ready
     */
    private function warning(string $setting, array $ready): ?string
    {
        // By what each one would become: an undo can turn some on again too.
        $starting = array_values(array_filter($ready, static fn (TargetDraft $target): bool => $target->after['value'] === ($setting === HomeSettings::REVIEW_REPLIES ? ReviewReplySetting::AUTOMATIC : true)
            && ($setting !== HomeSettings::AGENT || AgentBrief::fromSettings($target->property->settings)->automaticGuestReplies)));

        if ($starting === []) {
            return null;
        }

        $where = count($starting) === 1 ? 'at '.$starting[0]->property->displayName() : 'at '.count($starting).' properties';

        return match ($setting) {
            HomeSettings::REVIEW_REPLIES => "The agent {$where} will post public replies to reviews without a person reading them first.",
            HomeSettings::AUTOMATIC_REPLIES => "The agent {$where} will answer guests without a person reading it first.",
            HomeSettings::PREAPPROVAL => "The agent {$where} will pre-approve inquiries on Airbnb by itself. A pre-approval cannot be taken back.",
            HomeSettings::AGENT => "Automatic replies are switched on {$where}, so turning the agent on lets it answer guests at once.",
            default => null,
        };
    }
}
