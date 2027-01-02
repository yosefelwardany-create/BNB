<?php

declare(strict_types=1);

namespace App\Domain\Home\Tools\Read;

use App\Domain\Home\Contracts\HomeTool;
use App\Domain\Home\Contracts\ReadTool;
use App\Domain\Home\Data\HomeAnswer;
use App\Domain\Home\Data\HomeContext;
use App\Domain\Home\Services\HomeTools;
use App\Domain\Home\Support\Blocks;
use Illuminate\Support\Collection;

/** What can be asked and changed from here, for this person. */
class HelpTool extends Looks
{
    public static function key(): string
    {
        return 'help';
    }

    public function describe(): string
    {
        return 'What you can ask and change here';
    }

    public function permissions(): array
    {
        return ['properties.view'];
    }

    public function perAgent(): bool
    {
        return false;
    }

    public function read(HomeContext $context, array $arguments): HomeAnswer
    {
        $tools = collect(app(HomeTools::class)->available($context))->reject(fn (HomeTool $tool): bool => $tool instanceof self);
        $list = fn (Collection $some): array => $some->map(fn (HomeTool $tool): array => Blocks::record($tool->describe()))->values()->all();
        $to = $context->scope->isHabitat() ? null : $context->properties;

        return new HomeAnswer(
            'Ask in your own words. Questions are answered at once; a change is always shown first, and nothing runs until you confirm it.',
            [
                Blocks::records('You can ask about', $list($tools->filter(fn (HomeTool $tool): bool => $tool instanceof ReadTool))),
                Blocks::records('You can change', $list($tools->reject(fn (HomeTool $tool): bool => $tool instanceof ReadTool)), 'Your role can look, and change nothing from here.'),
                Blocks::choices('For example', array_values(array_filter([
                    Blocks::ask('How are we doing today?', 'How are we doing today? What needs me before the next check-in?', $to),
                    $context->can('messages.view') ? Blocks::ask('Which guests are waiting?', 'Which guests are waiting?', $to) : null,
                    $context->can('revenue.view') ? Blocks::ask('Compare last month', 'Compare last month’s revenue and occupancy with the month before.', $to) : null,
                ]))),
            ],
        );
    }
}
