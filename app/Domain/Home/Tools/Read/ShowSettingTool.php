<?php

declare(strict_types=1);

namespace App\Domain\Home\Tools\Read;

use App\Domain\Home\Data\HomeAnswer;
use App\Domain\Home\Data\HomeContext;
use App\Domain\Home\Data\HomeRecord;
use App\Domain\Home\Services\HomeSettings;
use App\Domain\Home\Support\AgentNames;
use App\Domain\Home\Support\Blocks;
use App\Domain\Home\Support\Words;
use App\Domain\Properties\Models\Property;
use Illuminate\Support\Collection;
use Illuminate\Validation\Rule;

/** How an agent is set: one switch, or all of them, at one property or many. */
class ShowSettingTool extends Looks
{
    public function __construct(private readonly HomeSettings $settings) {}

    public static function key(): string
    {
        return 'show_setting';
    }

    public function describe(): string
    {
        return 'How an agent’s switches are set: replies, inquiries, learning, reviews, photo check';
    }

    public function permissions(): array
    {
        return ['properties.view'];
    }

    public function arguments(): array
    {
        return ['setting' => ['sometimes', 'nullable', Rule::in(HomeSettings::keys())]];
    }

    public function read(HomeContext $context, array $arguments): HomeAnswer
    {
        $setting = $arguments['setting'] ?? null;
        $property = $context->one();

        if ($property !== null) {
            $keys = $setting === null ? HomeSettings::keys() : [$setting];
            $values = array_combine($keys, array_map(fn (string $key): mixed => $this->settings->value($property, $key), $keys));

            return new HomeAnswer(
                $setting === null
                    ? 'This is how '.AgentNames::speaker($property).($context->scope->agent() === null ? ' at '.$property->displayName() : '').' is set.'
                    : sprintf('%s at %s: %s.', HomeSettings::label($setting), $property->displayName(), lcfirst(HomeSettings::valueLabel($setting, $values[$setting]))),
                array_map(fn (string $key): array => Blocks::setting($property, $key, $values[$key]), $keys),
                // One switch on screen is what "turn it off" means next.
                record: $setting === null ? null : new HomeRecord(HomeRecord::SETTING, $setting, HomeSettings::label($setting)),
            );
        }

        if ($setting === null) {
            return new HomeAnswer('Which switch do you want to see?', [Blocks::choices('Pick a setting', array_map(
                static fn (string $key): array => Blocks::ask(HomeSettings::label($key), 'Show '.lcfirst(HomeSettings::label($key)).'.', $context->scope->isHabitat() ? null : $context->properties),
                HomeSettings::keys(),
            ))]);
        }

        $values = $context->properties->mapWithKeys(fn (Property $property): array => [$property->getKey() => $this->settings->value($property, $setting)]);
        $counts = $values->countBy(fn (mixed $value): string => HomeSettings::valueLabel($setting, $value));

        return new HomeAnswer(
            HomeSettings::label($setting).': '.Words::list($counts->map(fn (int $count, string $label): string => $count.' '.lcfirst($label))->values()->all(), 5).'.',
            [
                Blocks::table(
                    HomeSettings::controls($setting),
                    [['property', 'Property', 'text'], ['agent', 'Agent', 'text'], ['value', 'Now', 'text']],
                    $context->properties->map(fn (Property $property): array => [
                        'property' => $property->displayName(),
                        'agent' => AgentNames::bot($property),
                        'value' => HomeSettings::valueLabel($setting, $values[$property->getKey()]),
                        '_href' => '/agent?property='.$property->getKey(),
                    ])->all(),
                ),
                Blocks::buttons($this->changes($context, $setting, $values)),
            ],
            record: new HomeRecord(HomeRecord::SETTING, $setting, HomeSettings::label($setting)),
        );
    }

    /**
     * Setting all of them the same way, as a preview to look at first.
     *
     * @param  Collection<string, mixed>  $values
     * @return list<array<string, mixed>>
     */
    private function changes(HomeContext $context, string $setting, Collection $values): array
    {
        return collect(HomeSettings::options($setting))
            ->filter(fn (array $option): bool => $values->contains(fn (mixed $value): bool => $value !== $option['value']))
            ->map(fn (array $option): array => Blocks::tool(
                'Preview '.$option['label'].' for all '.$context->properties->count(),
                'agent_setting',
                ['setting' => $setting, 'value' => $option['value']],
                $context->ids(),
            ))->values()->all();
    }
}
