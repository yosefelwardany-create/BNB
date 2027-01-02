<?php

declare(strict_types=1);

namespace App\Domain\Home\Services;

use App\Domain\Agents\Enums\AgentAudience;
use App\Domain\Agents\Services\GuestAgent;
use App\Domain\Home\Contracts\HomeTool;
use App\Domain\Home\Data\HomeAnswer;
use App\Domain\Home\Data\HomeContext;
use App\Domain\Home\Data\HomeRecord;
use App\Domain\Home\Data\ToolCall;
use App\Domain\Home\Models\HomeEntry;
use App\Domain\Home\Support\Blocks;
use App\Domain\Integrations\DataObjects\AIMessageContext;
use App\Domain\Integrations\Registries\AIProviderRegistry;
use App\Domain\Messaging\Models\Conversation;
use App\Domain\Organization\Models\Organization;
use App\Domain\Properties\Models\Property;
use App\Domain\Reservations\Models\Reservation;
use App\Domain\Users\Models\User;
use Illuminate\Support\Facades\Cache;
use Throwable;

/**
 * A question the rules could not place.
 *
 * With a live model, the model may first pick one of Home's own tools, and
 * only that: it names a tool, and the tool checks permissions, reads the
 * records and previews any change, exactly as when a rule picked it. Failing
 * that, the property's own agent answers from what it may know about its own
 * property. Without a live model, that is said, and nothing is made up.
 */
class HomeOpenQuestions
{
    public function __construct(
        private readonly HomeConversation $conversation,
        private readonly HomeScopes $scopes,
        private readonly HomeTools $tools,
        private readonly HomeAccess $access,
        private readonly AIProviderRegistry $providers,
        private readonly GuestAgent $agent,
    ) {}

    public function answer(HomeEntry $entry): void
    {
        $entry->loadMissing(['day']);
        $user = User::query()->find($entry->user_id);
        $said = HomeEntry::query()->find($entry->reply_to_id);
        $organization = Organization::query()->find($entry->organization_id);

        if ($user === null || $said === null || $organization === null || ! $this->access->allows($user)) {
            $this->gaveUp($entry);

            return;
        }

        $scope = $this->scopes->restore($user, $entry->origin['scope'] ?? null);
        $context = $this->conversation->context($user, $organization, $scope);
        $property = $entry->property_id === null ? null : $context->property($entry->property_id);

        // The property went out of sight between asking and answering.
        if ($entry->property_id !== null && $property === null) {
            $this->gaveUp($entry, 'You no longer have access to this property.');

            return;
        }

        $context = $property === null ? $context : $context->only(collect([$property]));
        $call = $this->picked($context, (string) $said->body);

        if ($call !== null) {
            $this->conversation->call($said, $entry->day, $context, $call, $entry);
            $entry->forceFill(['status' => HomeEntry::DONE, 'expires_at' => null])->save();
        } else {
            $this->conversation->reply($said, $entry->day, $context, $property === null ? $this->unplaced($context) : $this->fromAgent($context, $property, $entry, $said), null, $entry, voice: $property);
        }

        if ($scope->isGroup()) {
            $this->together($said, $this->conversation->context($user, $organization, $scope), $entry);
        }
    }

    /**
     * Once the last agent of a group has answered: that all of them did, and
     * whether they said the same. Nothing of what one said is given to another.
     */
    private function together(HomeEntry $said, HomeContext $context, HomeEntry $entry): void
    {
        Cache::lock('home:together:'.$said->getKey(), 30)->block(10, function () use ($said, $context, $entry): void {
            $answers = HomeEntry::query()->where('reply_to_id', $said->getKey())->orderBy('seq')->get();
            $agents = $answers->where('role', HomeEntry::AGENT);

            if ($agents->count() < 2 || $agents->contains('status', HomeEntry::PENDING) || $answers->contains('role', HomeEntry::HABITAT)) {
                return;
            }

            $done = $agents->where('status', HomeEntry::DONE);
            $same = $done->count() === $agents->count() && $done->pluck('body')->map(fn (?string $body): string => trim((string) $body))->unique()->count() === 1;

            $this->conversation->reply($said, $entry->day, $context, new HomeAnswer(match (true) {
                $same => 'All '.$agents->count().' agents say the same.',
                $done->count() === $agents->count() => 'All '.$agents->count().' agents answered, each for its own property.',
                default => $done->count().' of '.$agents->count().' agents answered. The others could not just now.',
            }), speaker: false);
        });
    }

    public function gaveUp(HomeEntry $entry, string $why = 'This could not be answered just now. Ask again.'): void
    {
        $entry->forceFill(['status' => HomeEntry::FAILED, 'body' => $why, 'expires_at' => null])->save();
    }

    private function fromAgent(HomeContext $context, Property $property, HomeEntry $entry, HomeEntry $said): HomeAnswer
    {
        $answer = $this->agent->answer(
            property: $property,
            question: (string) $said->body,
            reservation: $this->booking($context),
            history: $this->earlier($entry, $property),
            audience: AgentAudience::Operator,
            asker: $context->user,
            hold: true,
        );

        $provider = $this->providers->forProperty($property);

        return new HomeAnswer(
            $answer->reply === '' ? 'I have nothing to say about that.' : $answer->reply,
            simulated: $answer->isSimulated ? ($provider->simulationReason() ?? 'No live model is connected.') : null,
        );
    }

    /**
     * What was said before with this one agent, today. Never what another
     * agent said: a group shares a question, not what each of them knows.
     *
     * @return list<array{role: string, body: string}>
     */
    private function earlier(HomeEntry $entry, Property $property): array
    {
        return HomeEntry::query()
            ->where('home_day_id', $entry->home_day_id)
            ->where('seq', '<', $entry->seq)
            ->whereKeyNot($entry->reply_to_id)
            ->where('status', HomeEntry::DONE)
            ->whereNotNull('body')
            ->whereJsonContains('property_ids', $property->getKey())
            ->whereRaw('jsonb_array_length(property_ids) = 1')
            ->orderByDesc('seq')->limit(8)->get()->reverse()
            ->map(fn (HomeEntry $one): array => ['role' => $one->role === HomeEntry::OPERATOR ? 'guest' : 'host', 'body' => mb_substr((string) $one->body, 0, 2000)])
            ->values()->all();
    }

    private function booking(HomeContext $context): ?Reservation
    {
        if (! $context->can('reservations.view')) {
            return null;
        }

        $id = $context->record(HomeRecord::RESERVATION)?->id
            ?? Conversation::query()->whereKey($context->record(HomeRecord::CONVERSATION)?->id ?? '')->value('reservation_id');

        return $id === null ? null : Reservation::query()->whereIn('property_id', $context->ids())->whereKey($id)->first();
    }

    /** Asked of Habitat, and nothing here fits: say so, and show what does. */
    private function unplaced(HomeContext $context): HomeAnswer
    {
        return new HomeAnswer(
            'I could not place that, so nothing was looked up or changed. Name a property to ask its agent, or try one of these.',
            [Blocks::choices('You can ask', array_values(array_filter([
                Blocks::ask('What needs me today?', 'How are we doing today? What needs me before the next check-in?'),
                $context->can('messages.view') ? Blocks::ask('Who is waiting for an answer?', 'Which guests are waiting?') : null,
                $context->can('reservations.view') ? Blocks::ask('Who arrives tomorrow?', 'Who arrives tomorrow?') : null,
                Blocks::ask('Everything I can ask', 'What can you do?'),
            ])))],
        );
    }

    /**
     * The tool a live model thinks was meant, or null.
     *
     * It is shown the person's own words, the names of the properties in this
     * conversation and the list of tools, and nothing from any guest. What it
     * returns is a request like any other: the tool must be on the list this
     * person may use, and its arguments must pass the tool's own rules.
     */
    private function picked(HomeContext $context, string $text): ?ToolCall
    {
        $provider = $context->one() === null ? $this->providers->default() : $this->providers->forProperty($context->one());

        if (! $provider->isLive()) {
            return null;
        }

        $tools = collect($this->tools->available($context))->mapWithKeys(fn (HomeTool $tool): array => [$tool::key() => [
            'does' => $tool->describe(),
            'arguments' => collect($tool->arguments())->map(fn (array $rules): string => implode(', ', array_map(static fn (mixed $rule): string => is_string($rule) ? $rule : (string) $rule, $rules)))->all(),
        ]])->except(['send_guest_message', 'add_note'])->all();

        try {
            $completion = $provider->draftReply(new AIMessageContext(
                messages: [['role' => 'guest', 'body' => $text]],
                reservation: ['subject' => 'operations', 'selected' => $context->scope->record?->label],
                property: ['today' => $context->today->toDateString(), 'properties' => $context->properties->take(60)->map(fn (Property $one): string => $one->displayName())->values()->all(), 'tools' => $tools],
                guestLanguage: 'English',
            ), 'The writer is a property manager, not a guest. Decide which one tool answers them. '
                .'Reply with JSON only, {"tool": "<name>", "arguments": {...}}, using a tool from the list and only its own arguments; leave out an id you were not given. '
                .'If no tool fits, or you are not sure, reply {"tool": null}.');
        } catch (Throwable $e) {
            report($e);

            return null;
        }

        $picked = json_decode((string) preg_replace('/^```(?:json)?\s*|\s*```$/', '', trim($completion->text)), true);

        if (! is_array($picked) || ! is_string($picked['tool'] ?? null) || ! isset($tools[$picked['tool']]) || $picked['tool'] === 'help') {
            return null;
        }

        $arguments = array_filter((array) ($picked['arguments'] ?? []), static fn (mixed $value): bool => $value !== null && $value !== '');

        try {
            $this->tools->arguments($this->tools->find($picked['tool']), $arguments);
        } catch (Throwable) {
            return null;
        }

        return new ToolCall($picked['tool'], $arguments);
    }
}
