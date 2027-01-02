<?php

declare(strict_types=1);

namespace App\Domain\Home\Tools\Read;

use App\Domain\Agents\Models\AgentAction;
use App\Domain\Home\Data\HomeAnswer;
use App\Domain\Home\Data\HomeContext;
use App\Domain\Home\Support\AgentNames;
use App\Domain\Home\Support\Blocks;
use App\Domain\Home\Support\Words;
use App\Domain\Messaging\Models\Message;
use App\Domain\Properties\Models\Property;
use Carbon\CarbonImmutable;

/** What the agents did by themselves since yesterday, counted from receipts. */
class ActivityTool extends Looks
{
    public static function key(): string
    {
        return 'agent_activity';
    }

    public function describe(): string
    {
        return 'What the agents did in the last 24 hours';
    }

    public function permissions(): array
    {
        return ['properties.view', 'messages.view'];
    }

    public function read(HomeContext $context, array $arguments): HomeAnswer
    {
        $since = CarbonImmutable::now()->subDay();

        $receipts = Message::query()->toBase()
            ->join('conversations', 'conversations.id', '=', 'messages.conversation_id')
            ->whereIn('conversations.property_id', $context->ids())
            ->where('messages.organization_id', $context->organization->getKey())
            ->where('messages.direction', Message::INBOUND)
            ->where('messages.updated_at', '>=', $since)
            ->whereRaw("messages.metadata->'automatic_reply' is not null")
            ->selectRaw("conversations.property_id, messages.metadata->'automatic_reply'->>'status' as status, count(*) as total")
            ->groupBy('conversations.property_id')->groupByRaw("messages.metadata->'automatic_reply'->>'status'")
            ->get()->groupBy('property_id')
            ->map(fn ($rows): array => $rows->pluck('total', 'status')->map(fn (mixed $count): int => (int) $count)->all());

        $done = AgentAction::query()->whereIn('property_id', $context->ids())
            ->where('status', AgentAction::STATUS_EXECUTED)->where('executed_at', '>=', $since)
            ->toBase()->selectRaw('property_id, count(*) as total')->groupBy('property_id')->pluck('total', 'property_id');

        $sent = $receipts->sum(fn (array $counts): int => $counts['sent'] ?? 0);
        $held = $receipts->sum(fn (array $counts): int => ($counts['held'] ?? 0) + ($counts['failed'] ?? 0));

        return new HomeAnswer(
            $sent + $held + (int) $done->sum() === 0
                ? 'Nothing was done automatically in the last 24 hours.'
                : sprintf('In the last 24 hours: %s answered, %s left for a person, %s carried out.', Words::count($sent, 'guest message'), Words::count($held, 'message'), Words::count((int) $done->sum(), 'action')),
            [
                Blocks::table(null, [
                    ['property', 'Property', 'text'], ['agent', 'Agent', 'text'], ['sent', 'Answered', 'number'], ['held', 'Left for a person', 'number'], ['done', 'Actions', 'number'],
                ], $context->properties->map(fn (Property $property): array => [
                    'property' => $property->displayName(),
                    'agent' => AgentNames::bot($property),
                    'sent' => $receipts[$property->getKey()]['sent'] ?? 0,
                    'held' => ($receipts[$property->getKey()]['held'] ?? 0) + ($receipts[$property->getKey()]['failed'] ?? 0),
                    'done' => (int) ($done[$property->getKey()] ?? 0),
                    '_href' => '/agent?property='.$property->getKey(),
                ])->all()),
                Blocks::coverage($context),
            ],
        );
    }
}
