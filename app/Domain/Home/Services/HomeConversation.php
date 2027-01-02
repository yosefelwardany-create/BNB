<?php

declare(strict_types=1);

namespace App\Domain\Home\Services;

use App\Domain\Home\Contracts\ReadTool;
use App\Domain\Home\Data\Attention;
use App\Domain\Home\Data\HomeAnswer;
use App\Domain\Home\Data\HomeContext;
use App\Domain\Home\Data\HomeRecord;
use App\Domain\Home\Data\HomeScope;
use App\Domain\Home\Data\Reading;
use App\Domain\Home\Data\ToolCall;
use App\Domain\Home\Jobs\AnswerOpenQuestion;
use App\Domain\Home\Models\HomeAction;
use App\Domain\Home\Models\HomeActionTarget;
use App\Domain\Home\Models\HomeDay;
use App\Domain\Home\Models\HomeEntry;
use App\Domain\Home\Support\AgentNames;
use App\Domain\Home\Support\Blocks;
use App\Domain\Home\Support\Words;
use App\Domain\Home\Tools\Write\SendGuestMessageTool;
use App\Domain\Integrations\Registries\AIProviderRegistry;
use App\Domain\Organization\Models\Organization;
use App\Domain\Properties\Models\Property;
use App\Domain\Users\Models\User;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\Cache;
use Illuminate\Validation\ValidationException;
use Throwable;

/**
 * One person's conversation on one day: what they say, who answers, and what
 * is put up to confirm.
 *
 * It is private to the person. Nothing said here goes to a guest; the only
 * thing that can is a change previewed word for word and confirmed
 * ({@see SendGuestMessageTool}).
 */
class HomeConversation
{
    /** The most agents that answer one by one; more than that get one table. */
    public const VOICES = 8;

    /** What asking an agent in free words takes, here as on the Agents page. */
    public const ASKING = 'properties.update';

    /** How long an agent may take before its answer is called missing. */
    public const PATIENCE_MINUTES = 4;

    public function __construct(
        private readonly HomeDays $days,
        private readonly HomeScopes $scopes,
        private readonly HomeReader $reader,
        private readonly HomeTools $tools,
        private readonly HomeActions $actions,
        private readonly HomeAttention $attention,
        private readonly AIProviderRegistry $providers,
    ) {}

    public function context(User $user, Organization $organization, HomeScope $scope): HomeContext
    {
        return new HomeContext($user, $organization, $scope, $scope->properties, $this->days->today($organization));
    }

    // ------------------------------------------------------------------
    // Saying something
    // ------------------------------------------------------------------

    /**
     * Keep what was said, answer it, and remember who it was said to.
     *
     * @return Collection<int, HomeEntry> The message and every answer to it.
     */
    public function say(User $user, Organization $organization, HomeScope $scope, string $text, string $clientKey): Collection
    {
        // The same send, arriving twice, is one message with one answer.
        return Cache::lock('home:say:'.$organization->getKey().':'.$user->getKey().':'.$clientKey, 60)->block(20, function () use ($user, $organization, $scope, $text, $clientKey): Collection {
            $said = HomeEntry::query()->where('user_id', $user->getKey())->where('client_key', $clientKey)->first();

            if ($said !== null && $this->replies($said)->isNotEmpty()) {
                return collect([$said])->concat($this->replies($said));
            }

            $day = $said?->day ?? $this->days->current($user, $organization);
            $context = $this->context($user, $organization, $scope);

            $said ??= $this->add($day, $context, [
                'role' => HomeEntry::OPERATOR,
                'names' => ['author' => $user->fullName()],
                'body' => $text,
                'client_key' => $clientKey,
            ], $scope->isHabitat() ? [] : $scope->ids());

            $this->days->focus($day, $scope);
            $this->days->draft($user, $organization, HomeDays::draftKey($scope), '');
            $this->answer($said, $day, $context, $text);

            return collect([$said])->concat($this->replies($said));
        });
    }

    /** @return Collection<int, HomeEntry> */
    private function replies(HomeEntry $said): Collection
    {
        return HomeEntry::query()->where('reply_to_id', $said->getKey())->orderBy('seq')->get();
    }

    private function answer(HomeEntry $said, HomeDay $day, HomeContext $context, string $text): void
    {
        $visible = $context->scope->isHabitat() ? $context->properties : $this->scopes->visible($context->user);
        $reading = $this->reader->read($text, $context, $visible, $this->lastSetting($day));
        $named = $reading->propertyIds === null ? null : $visible->whereIn('id', $reading->propertyIds)->values();

        if ($reading->undo) {
            $this->undoLast($said, $day, $context);

            return;
        }

        if ($reading->elsewhere) {
            $this->carryLast($said, $day, $context, $named ?? $visible);

            return;
        }

        $context = $named === null ? $context : $context->only($named);

        if ($reading->clarify !== null) {
            $this->reply($said, $day, $context, $reading->clarify);

            return;
        }

        if ($reading->openQuestion) {
            $this->openQuestion($said, $day, $context, $reading);

            return;
        }

        foreach ($reading->calls as $call) {
            $this->call($said, $day, $context, $call);
        }
    }

    /** Run one tool: look something up, or put a change up to confirm. */
    public function call(?HomeEntry $said, HomeDay $day, HomeContext $context, ToolCall $call, ?HomeEntry $into = null, ?Property $voice = null): void
    {
        $tool = $this->tools->find($call->tool);

        try {
            if (! $tool instanceof ReadTool) {
                $this->put($said, $day, $context, $call, $into, voice: $voice);

                return;
            }

            if ($context->scope->isGroup() && $tool->perAgent() && $context->properties->count() > 1 && $into === null) {
                $this->round($said, $day, $context, $call);

                return;
            }

            $this->reply($said, $day, $context, $this->tools->read($call, $context), $call, $into, voice: $voice);
        } catch (ValidationException $e) {
            $this->reply($said, $day, $context, new HomeAnswer($e->getMessage()), null, $into, voice: $voice);
        } catch (Throwable $e) {
            report($e);
            $this->reply($said, $day, $context, new HomeAnswer('That could not be looked up just now. Nothing was changed.'), null, $into, HomeEntry::FAILED, $voice);
        }
    }

    /**
     * A group is asked: each agent answers for its own property, from its own
     * property only, and Habitat puts what they share in one line.
     */
    private function round(?HomeEntry $said, HomeDay $day, HomeContext $context, ToolCall $call): void
    {
        $together = $this->tools->read($call, $context);
        $count = $context->properties->count();

        if ($count > self::VOICES) {
            $this->reply($said, $day, $context, $together, $call, speaker: false);

            return;
        }

        $answers = $context->properties->map(fn (Property $property): array => [$property, $this->tools->read($call, $context->only(collect([$property])))]);
        $same = $answers->map(fn (array $pair): string => $this->nameless($pair[1]->body, $pair[0]))->unique();

        if ($same->count() === 1 && $answers->every(fn (array $pair): bool => ! $pair[1]->open)) {
            $this->reply($said, $day, $context, new HomeAnswer(
                sprintf('All %d agents say the same. %s', $count, $together->body),
                $together->blocks,
                $together->propertyIds,
                requires: $together->requires,
            ), $call, speaker: false);

            return;
        }

        $this->reply($said, $day, $context, new HomeAnswer(
            'Together: '.$together->body,
            [Blocks::table(null, [['agent', 'Agent', 'text'], ['property', 'Property', 'text'], ['answer', 'In short', 'text']], $answers->map(fn (array $pair): array => [
                'agent' => AgentNames::bot($pair[0]) ?? 'Agent',
                'property' => $pair[0]->displayName(),
                'answer' => $pair[1]->body,
            ])->all())],
            $together->propertyIds,
            requires: $answers->flatMap(fn (array $pair): array => $pair[1]->requires)->merge($together->requires)->unique()->values()->all(),
        ), speaker: false);

        foreach ($answers as [$property, $answer]) {
            $this->reply($said, $day, $context->only(collect([$property])), $answer, $call, voice: $property);
        }
    }

    private function nameless(string $text, Property $property): string
    {
        return str_replace([$property->displayName(), (string) AgentNames::bot($property)], '', $text);
    }

    /** Put a change up to confirm. Nothing has run. */
    private function put(?HomeEntry $said, HomeDay $day, HomeContext $context, ToolCall $call, ?HomeEntry $into = null, ?HomeAction $parent = null, bool $isUndo = false, array $more = [], ?Property $voice = null): HomeEntry
    {
        ['action' => $action, 'body' => $body] = $this->actions->preview($context, $day, $call, $parent, $isUndo);
        $target = $action->targets->count() === 1 ? $action->targets->first() : null;

        $this->select($day, match (true) {
            $call->tool === 'agent_setting' => new HomeRecord(HomeRecord::SETTING, $action->arguments['setting'], HomeSettings::label($action->arguments['setting'])),
            $target !== null && in_array($target->record_type, HomeRecord::TYPES, true) => new HomeRecord($target->record_type, (string) $target->record_id, (string) $target->record_label),
            default => null,
        });

        $attributes = [
            'body' => $body,
            'action_id' => $action->getKey(),
            'requires' => $this->tools->write($call->tool)->permissions(),
            'origin' => ['tool' => $call->tool, 'arguments' => $call->arguments, 'scope' => $context->scope->focus(), 'on' => $context->ids(), 'open' => true],
        ] + $more;
        $ids = $action->targets->pluck('property_id')->filter()->unique()->values()->all();

        return $this->write($said, $day, $context, $attributes, $ids, $into, $voice ?? $context->scope->agent());
    }

    /** What an answer is clearly about becomes the selected record: "this guest" from here on. */
    private function select(HomeDay $day, ?HomeRecord $record): void
    {
        if ($record !== null) {
            $day->forceFill(['focus' => ['record' => $record->toArray()] + ($day->focus ?? ['mode' => HomeScope::HABITAT, 'property_ids' => []])])->save();
        }
    }

    // ------------------------------------------------------------------
    // Undo, and the same elsewhere
    // ------------------------------------------------------------------

    private function undoLast(HomeEntry $said, HomeDay $day, HomeContext $context): void
    {
        $last = $this->lastAction($day, fn (HomeAction $action): bool => $action->confirmed_at !== null);

        if ($last === null) {
            $this->reply($said, $day, $context, new HomeAnswer('Nothing has been changed from here today, so there is nothing to undo.'));

            return;
        }

        try {
            $this->undo($last, $context, $said);
        } catch (ValidationException $e) {
            $this->reply($said, $day, $context, new HomeAnswer($e->getMessage()));
        }
    }

    /**
     * A preview of setting a change back. It is confirmed like any other.
     *
     * @throws ValidationException
     */
    public function undo(HomeAction $action, HomeContext $context, ?HomeEntry $said = null): HomeEntry
    {
        $call = $this->actions->isOfToday($action) ? $this->actions->undoing($action) : null;

        if ($call === null) {
            throw ValidationException::withMessages(['action' => '“'.$action->title.'” cannot be undone from here. '.($this->actions->undoNote($action) ?? 'It was set back already, or somebody has changed it since.')]);
        }

        // The properties it touched, and no others, whoever is in focus now.
        $on = $this->scopes->chosen($context->user, $call->tool === 'agent_setting'
            ? array_keys($call->arguments['values'])
            : $action->targets->pluck('property_id')->filter()->values()->all());

        return $this->put($said, $this->days->current($context->user, $context->organization), $context->only($on), $call, parent: $action, isUndo: true);
    }

    /** @param  Collection<int, Property>  $to */
    private function carryLast(HomeEntry $said, HomeDay $day, HomeContext $context, Collection $to): void
    {
        $last = $this->lastAction($day, fn (HomeAction $action): bool => $action->confirmed_at !== null && ! $action->is_undo);

        if ($last === null || ! $this->actions->isReusable($last)) {
            $this->reply($said, $day, $context, new HomeAnswer($last === null
                ? 'Nothing has been decided here today that could be carried to other properties. Change it at one property first.'
                : '“'.$last->title.'” was about one record, so there is no rule in it to carry over. At another property it needs its own look, at its own guest or booking.'));

            return;
        }

        try {
            $this->elsewhere($last, $context, $to, $said);
        } catch (ValidationException $e) {
            $this->reply($said, $day, $context, new HomeAnswer($e->getMessage()));
        }
    }

    /**
     * The same rule at other properties: looked at afresh for each, shown,
     * and confirmed again. Only the switch and its value travel.
     *
     * @param  Collection<int, Property>  $to
     *
     * @throws ValidationException
     */
    public function elsewhere(HomeAction $action, HomeContext $context, Collection $to, ?HomeEntry $said = null): HomeEntry
    {
        if (! $this->actions->isReusable($action)) {
            throw ValidationException::withMessages(['action' => 'This was a decision about one record. There is no rule in it to carry to other properties.']);
        }

        return $this->put(
            $said,
            $this->days->current($context->user, $context->organization),
            $context->only($to),
            new ToolCall($action->tool, ['setting' => $action->arguments['setting'], 'value' => $action->arguments['value']]),
            parent: $action,
        );
    }

    /** @param  callable(HomeAction): bool  $is */
    private function lastAction(HomeDay $day, callable $is): ?HomeAction
    {
        return HomeAction::query()->with(['targets', 'day'])->where('home_day_id', $day->getKey())
            ->whereNotNull('confirmed_at')->orderByDesc('confirmed_at')->orderByDesc('id')->limit(50)->get()
            ->first($is);
    }

    private function lastSetting(HomeDay $day): ?string
    {
        $entry = $day->entries()->with('action')->reorder()->orderByDesc('seq')->limit(12)->get()->first(
            fn (HomeEntry $entry): bool => $entry->action?->tool === 'agent_setting' || collect($entry->blocks)->where('type', 'setting')->count() === 1,
        );

        return $entry === null ? null : ($entry->action?->arguments['setting'] ?? collect($entry->blocks)->firstWhere('type', 'setting')['setting'] ?? null);
    }

    // ------------------------------------------------------------------
    // From the room: an alert opened, a button pressed
    // ------------------------------------------------------------------

    /**
     * Open what an agent needs somebody for: its desk comes forward, and the
     * evidence is in the conversation. Opening it settles nothing.
     *
     * @return Collection<int, HomeEntry>
     */
    public function open(User $user, Organization $organization, string $key): Collection
    {
        $day = $this->days->current($user, $organization);
        $habitat = $this->context($user, $organization, $this->scopes->make($user, HomeScope::HABITAT));
        $item = $this->attention->find($habitat, $key);

        if ($item === null) {
            return collect([$this->reply(null, $day, $habitat, new HomeAnswer('That has been dealt with since. Nothing there needs you any more.'))]);
        }

        // Clicked twice: the newest thing said is this already.
        $newest = $day->entries()->reorder()->orderByDesc('seq')->first();
        $into = $newest !== null && ($newest->origin['attention_key'] ?? null) === $key && $newest->created_at->greaterThan(now()->subMinutes(10)) ? $newest : null;

        $scope = $item->property === null ? $habitat->scope : $this->scopes->make($user, HomeScope::AGENT, [(string) $item->property->getKey()], $this->recordOf($item));
        $this->days->focus($day, $scope);

        return collect([$this->look($day, $this->context($user, $organization, $scope), $item, $into)]);
    }

    private function look(HomeDay $day, HomeContext $context, Attention $item, ?HomeEntry $into = null, array $more = []): HomeEntry
    {
        $call = $this->callFor($item);

        try {
            $answer = $this->tools->read($call, $context);
        } catch (Throwable $e) {
            report($e);
            $answer = new HomeAnswer($item->explanation, [Blocks::buttons([Blocks::link('Open it', $item->href)])], open: true);
        }

        $answer->open = true;

        return $this->reply(null, $day, $context, $answer, $call, $into, more: ['attention_key' => $item->key()] + $more);
    }

    private function callFor(Attention $item): ToolCall
    {
        return match ($item->kind) {
            Attention::GUEST_WAITING => $item->count === 1 ? new ToolCall('guest_messages', ['conversation_id' => $item->records[0]]) : new ToolCall('guests_waiting'),
            Attention::UNCHECKED_ARRIVAL => new ToolCall('why_unchecked'),
            Attention::REVIEWS => new ToolCall('reviews_waiting'),
            Attention::CHANNEL_ERROR => new ToolCall('connections'),
            default => new ToolCall('approvals'),
        };
    }

    /** @return array{type: string, id: string}|null */
    private function recordOf(Attention $item): ?array
    {
        return $item->count !== 1 || $item->records === [] ? null : match ($item->kind) {
            Attention::GUEST_WAITING => ['type' => HomeRecord::CONVERSATION, 'id' => $item->records[0]],
            Attention::CHANGE_REQUEST => ['type' => HomeRecord::CHANGE_REQUEST, 'id' => $item->records[0]],
            default => null,
        };
    }

    /**
     * A button or a switch: the same preview its words would have made.
     *
     * @param  array<string, mixed>  $arguments
     * @return Collection<int, HomeEntry>
     *
     * @throws ValidationException
     */
    public function prepare(User $user, Organization $organization, ToolCall $call, HomeScope $scope, string $clientKey): Collection
    {
        return Cache::lock('home:say:'.$organization->getKey().':'.$user->getKey().':'.$clientKey, 60)->block(20, function () use ($user, $organization, $call, $scope, $clientKey): Collection {
            $made = HomeEntry::query()->where('user_id', $user->getKey())->where('client_key', $clientKey)->first();

            return collect([$made ?? $this->put(null, $this->days->current($user, $organization), $this->context($user, $organization, $scope), $call, more: ['client_key' => $clientKey])]);
        });
    }

    // ------------------------------------------------------------------
    // Bringing something open into today
    // ------------------------------------------------------------------

    /**
     * Bring an open item from an earlier day into today, looked at again as
     * it stands now. Nothing from that day is run or confirmed by this.
     *
     * @return Collection<int, HomeEntry>
     *
     * @throws ValidationException
     */
    public function carry(User $user, Organization $organization, HomeEntry $entry): Collection
    {
        $day = $this->days->current($user, $organization);

        if ($entry->home_day_id === $day->getKey()) {
            throw ValidationException::withMessages(['entry_id' => 'This is on today’s page already.']);
        }

        if (! is_array($entry->origin)) {
            throw ValidationException::withMessages(['entry_id' => 'There is nothing open in this to bring into today.']);
        }

        return Cache::lock('home:carry:'.$entry->getKey(), 30)->block(10, function () use ($user, $organization, $entry, $day): Collection {
            $already = $day->entries()->where('carried_from_id', $entry->getKey())->first();

            if ($already !== null) {
                return collect([$already]);
            }

            $more = ['carried_from_id' => $entry->getKey()];
            $focus = is_array($entry->origin['scope'] ?? null) ? $entry->origin['scope'] : ['mode' => $entry->mode, 'property_ids' => $entry->property_ids];
            $scope = $this->scopes->restore($user, $focus);

            // Lost since: an agent's item never widens to all of Habitat.
            if ($focus['mode'] !== HomeScope::HABITAT && $scope->isHabitat()) {
                throw ValidationException::withMessages(['entry_id' => 'This is about a property you no longer have access to.']);
            }

            $context = $this->context($user, $organization, $scope);

            if (isset($entry->origin['attention_key'])) {
                $item = $this->attention->find($context, $entry->origin['attention_key']);

                return collect([$item === null
                    ? $this->reply(null, $day, $context, new HomeAnswer('Looked at again just now: this has been dealt with since.'), more: $more)
                    : $this->look($day, $context, $item, more: $more)]);
            }

            $call = new ToolCall((string) $entry->origin['tool'], (array) ($entry->origin['arguments'] ?? []));
            $on = (array) ($entry->origin['on'] ?? []);
            $still = $scope->properties->whereIn('id', $on)->values();

            // Nor does one property's item become one about all of them.
            if ($on !== [] && $still->isEmpty()) {
                throw ValidationException::withMessages(['entry_id' => 'This is about a property you no longer have access to.']);
            }

            $context = $on === [] ? $context : $context->only($still);

            try {
                if ($this->tools->find($call->tool) instanceof ReadTool) {
                    return collect([$this->reply(null, $day, $context, $this->tools->read($call, $context), $call, more: $more)]);
                }

                return collect([$this->put(null, $day, $context, $call, more: $more)]);
            } catch (ValidationException $e) {
                return collect([$this->reply(null, $day, $context, new HomeAnswer('Looked at again just now: '.$e->getMessage()), more: $more)]);
            }
        });
    }

    // ------------------------------------------------------------------
    // Open questions
    // ------------------------------------------------------------------

    private function openQuestion(HomeEntry $said, HomeDay $day, HomeContext $context, Reading $reading): void
    {
        $asked = $context->scope->isHabitat() && $reading->propertyIds === null ? collect() : $context->properties;

        if ($asked->count() > self::VOICES) {
            $this->reply($said, $day, $context, new HomeAnswer(sprintf('That is a question for each agent, and %d of them cannot all be asked at once. Pick up to %d.', $asked->count(), self::VOICES)));

            return;
        }

        if (! $context->can('properties.view')) {
            $this->reply($said, $day, $context, new HomeAnswer('You do not have access to that.'));

            return;
        }

        // An agent asked in free words answers from all it knows, its papers
        // included, so it takes what its own screen takes.
        if ($asked->isNotEmpty() && ! $context->can(self::ASKING)) {
            $this->reply($said, $day, $context, $this->unasked());

            return;
        }

        // Without a model there is nobody to think about it. The stand-in's
        // "I am looking into this" would claim work that no one is doing.
        [$able, $unable] = $asked->partition(fn (Property $property): bool => $this->providers->forProperty($property)->isLive());

        if ($asked->isEmpty() && ! $this->providers->default()->isLive()) {
            $this->reply($said, $day, $context, $this->unplaced($context));

            return;
        }

        if ($unable->isNotEmpty()) {
            $this->reply($said, $day, $context->only($unable->values()), $this->wordless($unable));
        }

        $waiting = $asked->isEmpty()
            ? [$this->pending($said, $day, $context, null)]
            : $able->map(fn (Property $property): HomeEntry => $this->pending($said, $day, $context->only(collect([$property])), $property))->all();

        foreach ($waiting as $entry) {
            AnswerOpenQuestion::dispatch((string) $entry->getKey(), (string) $context->organization->getKey());
        }
    }

    /** Asked of Habitat, and nothing here fits: say so, and show what does. */
    public function unplaced(HomeContext $context): HomeAnswer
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

    public function unasked(): HomeAnswer
    {
        return new HomeAnswer(
            'Asking an agent in your own words needs permission to manage the property, because it answers from everything it knows there. What is on record can still be asked for.',
            [Blocks::choices('You can ask', [Blocks::ask('Everything I can ask', 'What can you do?')])],
        );
    }

    /** @param  Collection<int, Property>  $asked */
    private function wordless(Collection $asked): HomeAnswer
    {
        return new HomeAnswer(
            'No AI model is connected here, so '.($asked->count() === 1 ? 'I' : Words::list($asked->map(fn (Property $property): string => AgentNames::bot($property) === null ? 'the agent at '.$property->displayName() : AgentNames::bot($property).' at '.$property->displayName())->values()->all(), 4)).' cannot answer that in '.($asked->count() === 1 ? 'my' : 'their').' own words. Nothing was looked up or changed. What is on record can still be asked for, and settings can still be changed.',
            [Blocks::choices('You can ask', [
                Blocks::ask('What needs me here?', 'What needs me today?', $asked->values()),
                Blocks::ask('Everything I can ask', 'What can you do?', $asked->values()),
            ])],
        );
    }

    private function pending(HomeEntry $said, HomeDay $day, HomeContext $context, ?Property $voice): HomeEntry
    {
        return $this->write($said, $day, $context, [
            'status' => HomeEntry::PENDING,
            'requires' => ['properties.view'],
            'expires_at' => now()->addMinutes(self::PATIENCE_MINUTES),
            'origin' => ['question' => true, 'scope' => $context->scope->focus()],
        ], $voice === null ? [] : [(string) $voice->getKey()], null, $voice);
    }

    // ------------------------------------------------------------------
    // After it ran
    // ------------------------------------------------------------------

    /** Write what came of a change into the entry that proposed it. */
    public function settled(HomeAction $action): HomeEntry
    {
        $entry = HomeEntry::query()->where('action_id', $action->getKey())->orderBy('seq')->firstOrFail();

        if ($action->finished_at !== null && $action->status !== HomeAction::CANCELLED) {
            $entry->forceFill([
                'body' => $this->outcome($action),
                'blocks' => $this->actions->after($action),
            ])->save();
        }

        return $entry;
    }

    private function outcome(HomeAction $action): string
    {
        $targets = $action->targets;
        $by = fn (string $status): int => $targets->where('status', $status)->count();
        $one = $targets->count() === 1 ? $targets->first() : null;

        if ($one !== null) {
            return match ($one->status) {
                HomeActionTarget::SUCCEEDED => trim('Done. '.$one->reason),
                HomeActionTarget::UNCONFIRMED => trim('Not confirmed. '.$one->reason),
                default => trim('This did not go through. '.$one->reason),
            };
        }

        $tried = $by(HomeActionTarget::SUCCEEDED) + $by(HomeActionTarget::FAILED) + $by(HomeActionTarget::UNCONFIRMED);
        $skipped = $targets->count() - $tried;
        $failed = $targets->where('status', HomeActionTarget::FAILED);

        return trim(implode(' ', array_filter([
            $by(HomeActionTarget::FAILED) + $by(HomeActionTarget::UNCONFIRMED) === 0
                ? "Done at all {$tried}."
                : 'Done at '.$by(HomeActionTarget::SUCCEEDED)." of {$tried}.",
            $failed->isEmpty() ? null : 'Did not go through at '.Words::list($failed->pluck('property_name')->unique()->values()->all(), 5).'.',
            $by(HomeActionTarget::UNCONFIRMED) === 0 ? null : 'Not confirmed at '.$by(HomeActionTarget::UNCONFIRMED).'.',
            $skipped === 0 ? null : Words::count($skipped, 'other was', 'others were').' left as shown.',
        ])));
    }

    // ------------------------------------------------------------------
    // Writing entries
    // ------------------------------------------------------------------

    /**
     * @param  array<string, mixed>  $more
     * @param  bool  $speaker  Whether the agent in focus is the one answering; false for Habitat.
     */
    public function reply(?HomeEntry $said, HomeDay $day, HomeContext $context, HomeAnswer $answer, ?ToolCall $call = null, ?HomeEntry $into = null, string $status = HomeEntry::DONE, ?Property $voice = null, bool $speaker = true, array $more = []): HomeEntry
    {
        $ids = $answer->propertyIds ?? $context->ids();

        if ($answer->record !== null && $voice === null) {
            $this->select($day, $answer->record);
        }

        return $this->write($said, $day, $context, [
            'body' => $answer->body,
            'blocks' => $answer->blocks,
            'status' => $status,
            'simulated' => $answer->simulated,
            // Everything it showed something by. A refusal showed nothing.
            'requires' => $answer->requires,
            'origin' => $call === null && ! isset($more['attention_key']) ? null : array_filter([
                'tool' => $call?->tool,
                'arguments' => $call?->arguments,
                'attention_key' => $more['attention_key'] ?? null,
            ]) + ['scope' => $context->scope->focus(), 'on' => $context->ids(), 'open' => $answer->open],
            'expires_at' => null,
        ] + array_diff_key($more, ['attention_key' => true]), $ids, $into, $voice ?? ($speaker ? $context->scope->agent() : null));
    }

    /**
     * @param  array<string, mixed>  $attributes
     * @param  list<string>  $ids
     */
    private function write(?HomeEntry $said, HomeDay $day, HomeContext $context, array $attributes, array $ids, ?HomeEntry $into, ?Property $voice): HomeEntry
    {
        $attributes += [
            'role' => $voice === null ? HomeEntry::HABITAT : HomeEntry::AGENT,
            'property_id' => $voice?->getKey(),
            'names' => ['author' => $voice === null ? 'Habitat' : AgentNames::speaker($voice), 'property' => $voice?->displayName()],
            'reply_to_id' => $said?->getKey(),
        ];

        if ($into === null) {
            return $this->add($day, $context, $attributes, $ids);
        }

        $into->forceFill($this->about($context, $attributes, $ids) + array_diff_key($attributes, ['reply_to_id' => true]))->save();

        return $into;
    }

    /**
     * @param  array<string, mixed>  $attributes
     * @param  list<string>  $ids
     */
    private function add(HomeDay $day, HomeContext $context, array $attributes, array $ids): HomeEntry
    {
        return HomeEntry::query()->create($this->about($context, $attributes, $ids) + $attributes + [
            'home_day_id' => $day->getKey(),
            'user_id' => $context->user->getKey(),
        ])->refresh();
    }

    /**
     * @param  array<string, mixed>  $attributes
     * @param  list<string>  $ids
     * @return array<string, mixed>
     */
    private function about(HomeContext $context, array $attributes, array $ids): array
    {
        $known = $context->scope->properties->concat($context->properties)->keyBy('id');
        $missing = array_diff($ids, $known->keys()->all());

        foreach ($missing === [] ? [] : Property::query()->whereKey($missing)->get() as $property) {
            $known->put($property->getKey(), $property);
        }

        return [
            'mode' => $context->scope->mode,
            'property_ids' => array_values($ids),
            'names' => ($attributes['names'] ?? []) + ['properties' => collect($ids)->map(fn (string $id): ?array => ($one = $known->get($id)) === null ? null : AgentNames::reference($one))->filter()->values()->all()],
        ];
    }
}
