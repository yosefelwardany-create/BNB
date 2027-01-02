<?php

declare(strict_types=1);

namespace App\Domain\Home\Services;

use App\Domain\Home\Data\HomeAnswer;
use App\Domain\Home\Data\HomeContext;
use App\Domain\Home\Data\HomeRecord;
use App\Domain\Home\Data\HomeScope;
use App\Domain\Home\Data\Reading;
use App\Domain\Home\Data\ToolCall;
use App\Domain\Home\Support\AgentNames;
use App\Domain\Home\Support\Blocks;
use App\Domain\Home\Support\Nights;
use App\Domain\Home\Support\Periods;
use App\Domain\Messaging\Models\Conversation;
use App\Domain\Properties\Models\Property;
use App\Domain\Reviews\Models\ReviewReplySetting;
use Illuminate\Support\Collection;
use Illuminate\Support\Str;

/**
 * What a person's words ask for, by rules.
 *
 * Reads the operator's own sentence and nothing else: no guest message, note
 * or document ever passes through here, so none can be taken for an
 * instruction. Rules rather than a model for everything that changes
 * something, because "this guest" and "turn it off" have to mean the same
 * thing every time. Where the words could mean two things it asks; it never
 * picks one.
 */
class HomeReader
{
    private const NUMBERS = ['one' => 1, 'two' => 2, 'three' => 3, 'four' => 4, 'five' => 5, 'six' => 6, 'seven' => 7, 'eight' => 8, 'nine' => 9, 'ten' => 10, 'few' => 3, 'couple' => 2];

    private const EVERYWHERE = '/\b(?:everywhere|(?:every|each)(?: single)? (?:property|agent|apartment|place|listing|flat)|(?:all|across)(?: (?:the|my|our|of|of the|of my))* (?:properties|agents|apartments|places|listings|flats|portfolio)|(?:the )?whole portfolio|entire portfolio)\b/';

    private const HERE = '/\b(?:here|th(?:is|e) (?:property|apartment|flat|place|house|studio|listing|agent|home|unit))\b/';

    /** Words that stand where a guest's name could, and are not one. */
    private const NOT_A_NAME = [
        'the', 'this', 'that', 'a', 'an', 'my', 'our', 'me', 'us', 'you', 'it', 'her', 'him', 'them', 'all', 'every', 'any', 'each', 'now', 'today', 'tomorrow',
        'tonight', 'yesterday', 'here', 'there', 'everyone', 'everybody', 'guest', 'guests', 'booking', 'reservation', 'conversation', 'thread', 'messages', 'message',
        'replies', 'reply', 'review', 'reviews', 'last', 'next', 'month', 'week', 'year', 'good', 'approval', 'habitat', 'airbnb', 'vrbo', 'expedia', 'whatsapp',
        'email', 'please', 'maintenance', 'cleaning', 'housekeeping', 'agent', 'property', 'apartment', 'show', 'what', 'who', 'why', 'how', 'pause', 'resume',
        'january', 'february', 'march', 'april', 'june', 'july', 'august', 'september', 'october', 'november', 'december', 'monday', 'tuesday', 'wednesday',
        'thursday', 'friday', 'saturday', 'sunday', 'hour', 'hours', 'day', 'days', 'while', 'person', 'staff', 'new', 'late', 'early', 'some', 'automatic',
        'as', 'change', 'request', 'task', 'tasks', 'one', 'both', 'done', 'handled', 'resolved',
    ];

    public function __construct(
        private readonly HomeNames $names,
        private readonly HomeThreads $threads,
        private readonly HomeAttention $attention,
    ) {}

    /**
     * @param  Collection<int, Property>  $visible  Everything the person may see, to notice a name outside the focus.
     * @param  string|null  $lastSetting  The switch this day's conversation last showed.
     */
    public function read(string $text, HomeContext $context, Collection $visible, ?string $lastSetting = null): Reading
    {
        $text = trim(strtr($text, ['’' => "'", '‘' => "'", '“' => '"', '”' => '"']));
        $low = mb_strtolower($text);

        if (preg_match('/^(?:please )?undo\b|^(?:please )?(?:put|set|change|turn) (?:it|that|this) back(?: as it was)?\W*$/', $low)) {
            return new Reading(undo: true);
        }

        if (preg_match('/\b(?:do|apply|make|set|use) (?:the same|this decision|that decision|this|that)\b.*\b(?:elsewhere|everywhere|too|as well|at|for|to|other|others|all)\b|^(?:the )?same (?:everywhere|for|at)\b/', $low) && ! str_contains($low, 'guest')) {
            $named = $this->names->in($text, $visible);

            return new Reading(propertyIds: $named->isEmpty() ? null : $named->pluck('id')->values()->all(), elsewhere: true);
        }

        [$context, $question, $named] = $this->narrowed($text, $low, $context, $visible);

        if ($question !== null) {
            return Reading::ask($question);
        }

        $ids = $named ? $context->ids() : null;
        $calls = [];

        // A message to a guest takes everything after it as its words, so it
        // is found before the sentence is cut up.
        [$rest, $written] = $this->written($text, $context);

        if ($written instanceof HomeAnswer) {
            return Reading::ask($written);
        }

        foreach ($this->clauses($rest) as $clause) {
            $call = $this->clause($clause, $rest, $context, $lastSetting);

            if ($call instanceof HomeAnswer) {
                return Reading::ask($call);
            }

            if ($call !== null) {
                $calls[$call->tool.($call->tool === 'agent_setting' || $call->tool === 'show_setting' ? ':'.($call->arguments['setting'] ?? '') : '')] ??= $call;

                // "Pause Marta and show me her last messages": the guest named
                // in one half is the guest of the other.
                $context = $this->following($call, $context);
            }
        }

        if ($written !== null) {
            $calls['written'] = $written;
        }

        // "How are we doing" says it all; its parts are in it.
        if (isset($calls['today'])) {
            unset($calls['guests_waiting']);
        }

        return new Reading(calls: array_values($calls), propertyIds: $ids, openQuestion: $calls === []);
    }

    /**
     * The properties the words name, inside the focus. Naming one outside it
     * is a wider question, so it is asked about and never slipped in.
     *
     * @param  Collection<int, Property>  $visible
     * @return array{0: HomeContext, 1: HomeAnswer|null, 2: bool}
     */
    private function narrowed(string $text, string $low, HomeContext $context, Collection $visible): array
    {
        // Words written for a guest, or for a note, name no property to go to.
        $ours = (string) preg_replace(['/"[^"]*"/u', '/^((?:|.*?(?:[.!?;,]\s+|\b(?:and|then)\s+))(?:please\s+|can you\s+|could you\s+)?(?:tell|send|write|message|text|reply|respond|answer|let|add|leave)\b.*?(?:(?<!\d):\s|\b(?:that|saying)\s)).+$/isu'], ['', '$1'], $text);
        $named = $this->names->in($ours, $visible);
        $habitat = $context->scope->isHabitat();
        $everywhere = preg_match(self::EVERYWHERE, mb_strtolower($ours)) === 1;

        if ($habitat) {
            if ($named->isNotEmpty()) {
                return [$context->only($named), null, $named->count() < $visible->count()];
            }

            if (! $everywhere && preg_match(self::HERE, $low) === 1 && $context->properties->count() > 1) {
                $property = $this->ofRecord($context);

                if ($property !== null) {
                    return [$context->only(collect([$property])), null, true];
                }

                // A list answers this one better than a question does.
                return preg_match('/uncheck|not checked/', $low) === 1 ? [$context, null, false] : [$context, $this->whichProperty($text, $context), false];
            }

            return [$context, null, false];
        }

        $inside = $named->whereIn('id', $context->ids())->values();

        // One of them being here does not make the other one unsaid.
        if ($inside->count() < $named->count()) {
            return [$context, $this->outside($text, $context, $named, $named->whereNotIn('id', $context->ids())->values()), false];
        }

        if ($everywhere && $visible->count() > $context->properties->count()) {
            return [$context, $this->wider($text, $context, $visible), false];
        }

        return $inside->isNotEmpty() && $inside->count() < $context->properties->count()
            ? [$context->only($inside), null, true]
            : [$context, null, false];
    }

    private function following(ToolCall $call, HomeContext $context): HomeContext
    {
        $thread = isset($call->arguments['conversation_id']) && $context->record(HomeRecord::CONVERSATION) === null
            ? $this->threads->find($context, $call->arguments['conversation_id'])
            : null;

        return $thread === null ? $context : $context->about(new HomeRecord(HomeRecord::CONVERSATION, (string) $thread->getKey(), $thread->displayTitle()));
    }

    private function ofRecord(HomeContext $context): ?Property
    {
        $thread = $this->threads->find($context, null);

        return $thread === null ? null : $context->property($thread->property_id);
    }

    private function whichProperty(string $text, HomeContext $context): HomeAnswer
    {
        return new HomeAnswer('Which property do you mean? You are talking to Habitat, which looks after all of them.', [Blocks::choices(
            'Pick one',
            $context->properties->take(12)->map(fn (Property $property): array => Blocks::ask($property->displayName(), $text, collect([$property])))->values()->all(),
        )]);
    }

    /**
     * @param  Collection<int, Property>  $named
     * @param  Collection<int, Property>  $strangers  Those of them outside the focus.
     */
    private function outside(string $text, HomeContext $context, Collection $named, Collection $strangers): HomeAnswer
    {
        $now = $context->scope->agent();

        return new HomeAnswer(
            sprintf(
                '%s %s not part of this conversation: you are talking to %s. Who should this go to?',
                AgentNames::some($strangers, 4),
                $strangers->count() === 1 ? 'is' : 'are',
                $now === null ? 'a group of '.$context->properties->count().' agents' : AgentNames::speaker($now).' at '.$now->displayName(),
            ),
            [Blocks::choices('Nothing has been looked up or changed yet', array_values(array_filter([
                Blocks::ask('Ask '.AgentNames::some($named, 2), $text, $named),
                $context->properties->count() + $strangers->count() <= HomeScopes::MAX
                    ? Blocks::ask('Add '.($strangers->count() === 1 ? 'it' : 'them').' to this conversation', $text, $context->properties->concat($strangers)->values())
                    : null,
                Blocks::ask('Ask Habitat', $text),
            ])))],
        );
    }

    /** @param  Collection<int, Property>  $visible */
    private function wider(string $text, HomeContext $context, Collection $visible): HomeAnswer
    {
        $now = $context->scope->agent();

        return new HomeAnswer(
            sprintf('You are talking to %s only. Should this go to all %d properties?', $now === null ? 'the '.$context->properties->count().' selected agents' : $now->displayName(), $visible->count()),
            [Blocks::choices('Nothing has been looked up or changed yet', [
                Blocks::ask('All '.$visible->count().' properties', $text),
                Blocks::ask($now === null ? 'Only the selected ones' : 'Only '.$now->displayName(), trim((string) preg_replace(str_replace('\b/', '\b/i', self::EVERYWHERE), 'here', $text)), $context->properties),
            ])],
        );
    }

    // ------------------------------------------------------------------
    // One part of the sentence
    // ------------------------------------------------------------------

    /** @return list<string> */
    private function clauses(string $text): array
    {
        $verbs = 'show|pause|resume|tell|give|what|who|which|how|why|is|are|compare|list|turn|switch|put|set|open|block|unblock|create|add|mark|approve|accept|decline|reject|send|leave|find|run';

        return array_values(array_filter(array_map(
            static fn (string $part): string => trim($part, " \t\n\r,"),
            preg_split('/(?:[.?!;]+(?:\s+|$)|\n+|,?\s+(?:and then|then|and also|and|also|plus)\s+(?=(?:please\s+|can you\s+|also\s+)?(?:'.$verbs.')\b)|,\s*(?=(?:'.$verbs.')\b))/iu', $text) ?: [],
        )));
    }

    private function clause(string $clause, string $whole, HomeContext $context, ?string $lastSetting): ToolCall|HomeAnswer|null
    {
        $c = (string) preg_replace(
            "/^(?:(?:hey|hi|hello|ok|okay|so|and|now|then|also|please|just|habitat),?\s+|(?:can|could|would|will) you (?:please )?|(?:i want|i'd like|i would like|i need|we need|let's|lets|you can|help me)(?: you)?(?: to)? |(?:tell|show|give|get|let) (?:me|us)(?: know)? )*/",
            '',
            mb_strtolower($clause),
        );
        $asks = preg_match("/^(?:is|are|was|were|why|who|who's|what|what's|whats|which|when|where|how|did|does|do(?! (?:not|it|this|that|the same))|has|have|should|any|anything)\b/", $c) === 1;

        if (preg_match("/\b(?:don't|do not|dont|never|not yet|no longer)\b/", $c) === 1 && ! $asks) {
            return preg_match('/\b(?:turn|switch|pause|resume|stop|send|approve|accept|decline|reject|block|put|set|mark|create|reply|answer|enable|disable)\b/', $c) === 1
                ? new HomeAnswer('Nothing was changed. If you want something set differently, say what it should be.')
                : null;
        }

        return ($asks ? null : $this->change($c, $clause, $context, $whole, $lastSetting)) ?? $this->look($c, $whole, $context, $asks);
    }

    /** Something to change. Each becomes a preview, never the change itself. */
    private function change(string $c, string $clause, HomeContext $context, string $whole, ?string $lastSetting): ToolCall|HomeAnswer|null
    {
        $has = static fn (string $pattern): bool => preg_match('/'.$pattern.'/u', $c) === 1;

        // What Home does not do, and says so.
        $step = match (true) {
            $has('\brefund') => 'refund',
            $has('\bcharge\b.*\b(?:guest|card|fee|claim|deposit|them|her|him|extra)\b|\btake (?:a |the )?payment\b') => 'charge',
            $has('\bcancel\b.*\b(?:booking|reservation|stay)\b') => 'cancel_booking',
            $has('\b(?:unlock|lock|open)\b.*\b(?:door|lock|apartment|building|gate)\b|\bnew (?:door|access) code\b') => 'door',
            $has('\b(?:set|change|raise|lower|drop|increase|reduce|cut|make)\b.*\b(?:prices?|rates?|floor|minimum)\b|\bautomatic pricing\b') => 'price',
            $has('\bmark\b.*\bready\b') => 'ready',
            $has('\b(?:invite|add)\b.*\b(?:user|team ?mate|team member|colleague)\b') => 'team',
            $has('\b(?:re)?connect\b.*\b(?:airbnb|booking|vrbo|expedia|channel|account|whatsapp|channex|hostex)') => 'connect',
            $has('\b(?:send|issue|finalise|finalize|publish)\b.*\bstatements?\b') => 'owners',
            default => null,
        };

        if ($step !== null) {
            return new ToolCall('next_step', ['what' => $step]);
        }

        if ($has('^(?:add|leave|write|make)\b.*\bnote\b')) {
            return $this->note($clause, $context, $whole);
        }

        if ($has('^(?:create|add|make|open|log|schedule|raise)\b.*\b(?:task|job|work order|ticket)\b|^ask (?:the team|someone|somebody|maintenance|housekeeping|the cleaners?) to\b|^(?:create|schedule|book|order)\b.*\b(?:clean|cleaning|inspection|repair)\b')) {
            return $this->task($clause, $context);
        }

        if ($has('\b(?:unblock|reopen|open up|free up)\b')) {
            return $this->dates('unblock_dates', $clause, $context);
        }

        if ($has('\b(?:block|close off|close)\b') && ! $has('\bguest\b')) {
            return $this->dates('block_dates', $clause, $context);
        }

        if ($has('^mark\b.*\b(?:handled|resolved|done|dealt with|answered|sorted)\b')) {
            return $context->record(HomeRecord::CHANGE_REQUEST) !== null
                ? new ToolCall('decide_change_request', ['change_request_id' => $context->record(HomeRecord::CHANGE_REQUEST)->id, 'decision' => 'handled'])
                : $this->aboutGuest('mark_handled', $c, $clause, $context, $whole);
        }

        if ($has('\b(?:approve|accept|decline|refuse|reject|deny|override|pass|sign off)\b') && $this->setting($c) !== HomeSettings::PREAPPROVAL) {
            return $this->decision($c, $context);
        }

        return $this->switching($c, $clause, $context, $whole, $lastSetting);
    }

    /** Pausing one guest, or flipping a switch of the agent. */
    private function switching(string $c, string $clause, HomeContext $context, string $whole, ?string $lastSetting): ToolCall|HomeAnswer|null
    {
        $off = preg_match('/\b(?:turn|switch)\b.*\boff\b|\b(?:pause|stop|disable|deactivate|hold|mute)\b|\boff\b$/', $c) === 1;
        $on = ! $off && preg_match('/\b(?:turn|switch|put)\b.*\bon\b|\b(?:resume|unpause|enable|activate|start|restart)\b|\blet\b.*\b(?:answer|reply|respond)\b|\bon\b$/', $c) === 1;
        $setting = $this->setting($c);

        if ($setting === HomeSettings::REVIEW_REPLIES) {
            $value = match (true) {
                preg_match('/\b(?:draft|drafts|approval|approve|approved|before (?:it|they) (?:is|are|go)|check (?:it|them) first)\b/', $c) === 1 => ReviewReplySetting::DRAFT,
                $off => ReviewReplySetting::OFF,
                preg_match('/\b(?:automatic|automatically|auto|by itself|on its own|without asking)\b/', $c) === 1 => ReviewReplySetting::AUTOMATIC,
                default => null,
            };

            return match (true) {
                $value !== null => $this->set($setting, $value, $context, $whole),
                $on => $this->howReviews($context),
                default => null,
            };
        }

        $replies = preg_match('/\b(?:repl(?:y|ies|ying)|answer(?:s|ing)?|respon(?:d|ds|ding|ses))\b/', $c) === 1;
        $guest = preg_match('/\b(?:this|that|the) (?:guest|conversation|thread|chat|booking|person)\b|\b(?:her|him|them)\b/', $c) === 1;
        $names = $this->guestNames($clause, $context);

        if (($off || $on) && ($replies || preg_match('/^(?:pause|resume|unpause)\b/', $c) === 1) && $setting !== HomeSettings::PREAPPROVAL && ($guest || $names !== [])) {
            return $this->aboutGuest($off ? 'pause_guest_replies' : 'resume_guest_replies', $c, $clause, $context, $whole);
        }

        if (! $off && ! $on) {
            return null;
        }

        $selected = $context->record(HomeRecord::CONVERSATION);

        // "Pause replies" with a guest on screen could mean that guest or the
        // whole property. They are very different, so it is asked.
        if ($replies && $setting === null && $selected !== null) {
            $property = $this->ofRecord($context);
            $word = $off ? 'Pause' : 'Resume';

            return new HomeAnswer('Whose replies?', [Blocks::choices('Nothing has changed yet', array_values(array_filter([
                Blocks::ask($selected->label.' only', $word.' replies for this guest.', $property === null ? null : collect([$property]), $selected),
                $property === null ? null : Blocks::ask('Every guest at '.$property->displayName(), 'Turn '.($off ? 'off' : 'on').' automatic replies here.', collect([$property])),
            ])))]);
        }

        $setting ??= $replies ? HomeSettings::AUTOMATIC_REPLIES : null;

        if ($setting === null && preg_match('/\b(?:it|this|that|these|those|the (?:setting|switch))\b/', $c) === 1) {
            $picked = $context->record(HomeRecord::SETTING)?->id ?? ($selected === null ? $lastSetting : null);

            if ($picked === null && $selected !== null) {
                return $this->switching(($off ? 'pause' : 'resume').' replies', $clause, $context, $whole, null);
            }

            if ($picked === HomeSettings::REVIEW_REPLIES && $on) {
                return $this->howReviews($context);
            }

            return $picked === null
                ? new HomeAnswer('What should be turned '.($off ? 'off' : 'on').'?', [Blocks::choices('Nothing has changed yet', array_map(
                    fn (string $key): array => Blocks::ask(HomeSettings::label($key), 'Turn '.($off ? 'off' : 'on').' '.$this->phrase($key).($context->scope->isHabitat() ? '.' : ' here.'), $this->same($context)),
                    HomeSettings::keys(),
                ))])
                : $this->set($picked, $picked === HomeSettings::REVIEW_REPLIES ? ReviewReplySetting::OFF : $on, $context, $whole);
        }

        return $setting === null ? null : $this->set($setting, $on, $context, $whole);
    }

    private function howReviews(HomeContext $context): HomeAnswer
    {
        return new HomeAnswer('How should review replies go out?', [Blocks::choices('Nothing has changed yet', [
            Blocks::ask('Draft, and I approve each one', 'Put review replies in draft-for-approval mode'.($context->scope->isHabitat() ? '.' : ' here.'), $this->same($context)),
            Blocks::ask('Automatic', 'Make review replies automatic'.($context->scope->isHabitat() ? '.' : ' here.'), $this->same($context)),
        ])]);
    }

    /** A switch at every property at once has to be said, not assumed. */
    private function set(string $setting, bool|string $value, HomeContext $context, string $whole): ToolCall|HomeAnswer
    {
        if ($context->scope->isHabitat() && $context->properties->count() > 1
            && ! $this->said($whole) && $this->names->in($whole, $context->properties)->isEmpty()) {
            // The guest on screen makes their property likely, not certain.
            $likely = $this->ofRecord($context);
            $properties = $likely === null ? $context->properties : $context->properties->sortBy(fn (Property $one): bool => ! $one->is($likely))->values();

            return new HomeAnswer('At which properties? You are talking to Habitat, which looks after all '.$context->properties->count().'.', [Blocks::choices('Nothing has changed yet', [
                ...$properties->take(11)->map(fn (Property $one): array => Blocks::ask($one->displayName(), $whole, collect([$one])))->values()->all(),
                Blocks::ask('All '.$context->properties->count().', as a preview', rtrim($whole, ' .!?').' everywhere.'),
            ])]);
        }

        return new ToolCall('agent_setting', ['setting' => $setting, 'value' => $value]);
    }

    private function setting(string $c): ?string
    {
        return match (true) {
            preg_match('/\breviews?\b.*\b(?:repl|respon|answer|draft|approv|automatic)|\b(?:repl\w*|respon\w*|answer\w*) (?:to |for )?(?:\w+ )?reviews?\b/', $c) === 1 => HomeSettings::REVIEW_REPLIES,
            preg_match('/\binquir|\benquir|\bpre-?approv/', $c) === 1 => HomeSettings::PREAPPROVAL,
            preg_match('/\blearn(?:ing|s)?\b/', $c) === 1 => HomeSettings::LEARNING,
            preg_match('/\bphoto[- ]?checks?\b/', $c) === 1 => HomeSettings::PHOTO_CHECK,
            preg_match('/\bauto(?:matic|matically|mated)?[- ]?(?:guest )?(?:repl|answer|respon|messag)|\b(?:repl\w*|answer\w*) (?:guests? )?(?:automatically|by itself|on its own)\b|\bguest replies\b/', $c) === 1 => HomeSettings::AUTOMATIC_REPLIES,
            preg_match('/\b(?:the|this|that|your|its|every|each|all)?\s*(?:agents?|bots?)\b(?! (?:request|action|repl))/', $c) === 1 && preg_match('/\b(?:repl|answer)/', $c) !== 1 => HomeSettings::AGENT,
            default => null,
        };
    }

    /** "Show review replies.": a switch called by its own name. */
    private function isLabel(string $c): bool
    {
        $words = trim((string) preg_replace('/^(?:show|open|see)\s+|[\s.?!]+$/', '', $c));

        return collect(HomeSettings::keys())->contains(static fn (string $key): bool => mb_strtolower(HomeSettings::label($key)) === $words);
    }

    private function phrase(string $setting): string
    {
        return match ($setting) {
            HomeSettings::AGENT => 'the agent',
            HomeSettings::AUTOMATIC_REPLIES => 'automatic replies',
            HomeSettings::PREAPPROVAL => 'automatic pre-approval of inquiries',
            HomeSettings::LEARNING => 'learning',
            HomeSettings::REVIEW_REPLIES => 'review replies',
            default => 'the photo check',
        };
    }

    private function decision(string $c, HomeContext $context): ToolCall|HomeAnswer
    {
        $yes = preg_match('/\b(?:approve|accept|pass|override|sign off)\b/', $c) === 1;
        $record = $context->scope->record;

        if ($yes && (preg_match('/\b(?:photo|clean|cleaning|inspection|by hand|anyway|override)\b|\b(?:the|this) (?:check|apartment|place)\b/', $c) === 1
            || ($record?->type === HomeRecord::PHOTO_CHECK && preg_match('/\b(?:change|request|booking|action)\b/', $c) !== 1))) {
            return $record?->type === HomeRecord::PHOTO_CHECK
                ? new ToolCall('approve_photo_check', ['photo_check_id' => $record->id])
                : ($context->one() !== null ? new ToolCall('why_unchecked') : new HomeAnswer('Which apartment? Ask why it is unchecked first, so its photos are in front of you.'));
        }

        $change = preg_match('/\b(?:change|changes|dates|alteration|booking|reservation)\b/', $c) === 1;

        if ($record?->type === HomeRecord::CHANGE_REQUEST) {
            return new ToolCall('decide_change_request', ['change_request_id' => $record->id, 'decision' => $yes ? 'accept' : 'decline']);
        }

        if ($change) {
            $pending = $this->attention->pendingChanges($context);

            if ($pending->count() === 1) {
                return new ToolCall('decide_change_request', ['change_request_id' => $pending->first()->getKey(), 'decision' => $yes ? 'accept' : 'decline']);
            }
        }

        // Several things could be meant: show them, each with its own button.
        return new ToolCall('approvals');
    }

    private function task(string $clause, HomeContext $context): ToolCall|HomeAnswer
    {
        $title = (string) preg_replace([
            '/^.*?\b(?:task|job|work order|ticket)\b\s*(?:(?:here|there)\s*)?(?::|to\b|for\b|called\b|that says\b|saying\b|-)?\s*/iu',
            '/^ask (?:the team|someone|somebody|maintenance|housekeeping|the cleaners?) to\s+/iu',
            '/^(?:can you |could you |please )*(?:create|schedule|book|order)\s+/iu',
        ], '', $clause, 1);
        $dates = Nights::find($title, $context->dayThere());

        do {
            $before = $title;
            $title = trim((string) preg_replace('/[\s,]+(?:here|now|please|today|tonight|tomorrow|asap|urgently|(?:by|on|for|until|before) (?:today|tomorrow|tonight|(?:this |next )?(?:mon|tues|wednes|thurs|fri|satur|sun)day|(?:the )?weekend))\s*$/iu', '', $title), " \t\n\r.,\"");
        } while ($title !== $before);

        // The property goes beside the task, not in its name.
        foreach ($context->properties as $property) {
            $title = trim((string) preg_replace('/\s*\b(?:at|in|for)\s+'.preg_quote($property->displayName(), '/').'\b/iu', '', $title));
        }

        if (mb_strlen($title) < 2) {
            return new HomeAnswer('What should the task say? For example: “Create a task: fix the bathroom light”.');
        }

        if ($context->scope->isHabitat() && $context->properties->count() > 1 && ! $this->said($clause)) {
            return $this->whichProperty($clause, $context);
        }

        $low = mb_strtolower($clause);

        return new ToolCall('create_task', array_filter([
            'title' => mb_substr(Str::ucfirst($title), 0, 255),
            'kind' => match (true) {
                preg_match('/\b(?:clean|cleaning|cleaner)\b/', $low) === 1 => 'cleaning',
                preg_match('/\b(?:fix|repair|broken|leak|leaking|replace|maintenance|plumber|electrician)\b/', $low) === 1 => 'maintenance',
                preg_match('/\b(?:inspect|inspection|photo check)\b/', $low) === 1 => 'inspection',
                preg_match('/\b(?:restock|refill|buy|stock)\b/', $low) === 1 => 'restocking',
                default => null,
            },
            'priority' => preg_match('/\b(?:urgent|urgently|asap|immediately|emergency)\b/', $low) === 1 ? 'urgent' : null,
            'due' => is_array($dates) ? $dates['to'] : null,
        ]));
    }

    private function dates(string $tool, string $clause, HomeContext $context): ToolCall|HomeAnswer
    {
        $dates = Nights::find($clause, $context->dayThere());

        if ($dates instanceof HomeAnswer) {
            return $dates;
        }

        if ($dates === null) {
            return new HomeAnswer('Which nights? For example: “'.($tool === 'block_dates' ? 'Block' : 'Unblock').' 12 to 15 March”.');
        }

        if ($context->scope->isHabitat() && $context->properties->count() > 1 && ! $this->said($clause)) {
            return $this->whichProperty($clause, $context);
        }

        return new ToolCall($tool, $dates);
    }

    private function said(string $clause): bool
    {
        return preg_match(self::EVERYWHERE, mb_strtolower($clause)) === 1;
    }

    // ------------------------------------------------------------------
    // One guest
    // ------------------------------------------------------------------

    private function aboutGuest(string $tool, string $c, string $clause, HomeContext $context, string $whole, array $arguments = []): ToolCall|HomeAnswer
    {
        $thread = $this->subject($c, $clause, $context, $whole);

        return $thread instanceof HomeAnswer ? $thread : new ToolCall($tool, ['conversation_id' => $thread] + $arguments);
    }

    /** The one conversation that is meant, or the question that finds it. */
    private function subject(string $c, string $clause, HomeContext $context, string $whole): string|HomeAnswer
    {
        $selected = $context->record(HomeRecord::CONVERSATION)?->id ?? $this->ofBooking($context);
        $names = $this->guestNames($clause, $context);

        if ($names !== []) {
            $found = $this->threads->named($context, $names);

            return match (true) {
                $found->isEmpty() => new HomeAnswer('There is no conversation with a guest called '.implode(' ', array_map(Str::ucfirst(...), $names)).' here.'),
                // Two guests can share a name; the one on screen is the one meant.
                $selected !== null && $found->contains('id', $selected) => $selected,
                $found->count() === 1 => (string) $found->first()->getKey(),
                default => $this->threads->which($context, $whole, $found),
            };
        }

        return $selected ?? $this->threads->which($context, $whole);
    }

    private function ofBooking(HomeContext $context): ?string
    {
        $booking = $context->record(HomeRecord::RESERVATION);

        return $booking === null || ! $context->can('messages.view') ? null : Conversation::query()
            ->where('reservation_id', $booking->id)->whereIn('property_id', $context->ids())
            ->orderByDesc('last_message_at')->value('id');
    }

    /**
     * Words that could be a guest's name: after "for", "from", "to"… and not
     * a word of ours or of a property.
     *
     * @return list<string>
     */
    private function guestNames(string $clause, HomeContext $context): array
    {
        if (preg_match_all("/\b(?i:for|from|to|with|by|guest|did|has|tell|message|text|answer|pause|resume|answering|replying to|mark)\s+((?:\p{L}[\p{L}'-]+)(?:\s+\p{Lu}[\p{L}'-]+)?)/u", $clause, $matches) === 0) {
            return [];
        }

        $ours = $context->properties->flatMap(fn (Property $property): array => explode(' ', HomeNames::plain($property->displayName().' '.AgentNames::bot($property).' '.$property->city)))->all();

        foreach ($matches[1] as $name) {
            $words = array_values(array_filter(
                preg_split('/\s+/u', trim((string) preg_replace("/'s\b/u", '', $name))) ?: [],
                static fn (string $word): bool => mb_strlen($word) >= 2
                    && ! in_array(mb_strtolower($word), self::NOT_A_NAME, true)
                    && ! in_array(HomeNames::plain($word), $ours, true),
            ));

            if ($words !== []) {
                return $words;
            }
        }

        return [];
    }

    private function note(string $clause, HomeContext $context, string $whole): ToolCall|HomeAnswer
    {
        if (preg_match('/\bnote\b(?:\s+(?:here|(?:on|to|for|about|in)\s+(?:(?:this|the|that)\s+(?:guest|conversation|booking|thread)|\p{L}+)))?\s*(?::|that\b|saying\b|-)\s*(.+)$/isu', $clause, $match) !== 1) {
            return new HomeAnswer('What should the note say? For example: “Add a note: asked for a cot”. Guests never see notes.');
        }

        return $this->aboutGuest('add_note', mb_strtolower($clause), (string) Str::before($clause, $match[1]), $context, $whole, ['body' => trim($match[1], " \"\n")]);
    }

    /**
     * A message for a guest, asked for in so many words. Only ever that:
     * nothing else a person types is taken as something to send.
     *
     * @return array{0: string, 1: ToolCall|HomeAnswer|null} What is left of the text, and the message.
     */
    private function written(string $text, HomeContext $context): array
    {
        // Only the words of ours are read in either case. What follows a name
        // is the guest's message, and none of it may be taken for the name.
        $start = '(?:^|[.!?;]\s+|,?\s+(?i:and then|and|then)\s+)(?i:please\s+|can you\s+|could you\s+)?';
        $who = "(?:(?i:(?:this|the|that)\s+guest|her|him|them)|(?!(?i:me|us|the|this|that)\b)\p{L}[\p{L}'-]+)";
        // A colon that starts the message, not the one in "at 15:00".
        $colon = '(?<!\d):(?!\d)|(?<=\d):\s';
        $patterns = [
            "/{$start}(?<head>(?i:send|write|text|message|reply|respond|answer)\b(?:(?!\b(?i:note)\b|{$colon})[^\"])*?)(?:{$colon}|\b(?i:saying(?: that)?|that says)\b)\s*(?<body>.+)$/su",
            "/{$start}(?<head>(?i:send|write|text|message|reply|respond|answer|tell)\b[^\"]*?)\"(?<body>[^\"]+)\"\s*\.?$/su",
            "/{$start}(?<head>(?i:reply|respond|write|answer|message|text)(?:\s+(?i:back))?(?:\s+(?i:to))?\s+{$who})\s+(?i:that)\s+(?<body>.+)$/su",
            "/{$start}(?<head>(?i:tell)\s+(?!(?i:the team)\b){$who})\s*(?::|,|\b(?i:that)\b)?\s*(?<body>.+)$/su",
            "/{$start}(?<head>(?i:let)\s+(?!(?i:the agent)\b){$who}\s+(?i:know))\s*(?::|,|\b(?i:that)\b)?\s*(?<body>.+)$/su",
        ];

        foreach ($patterns as $pattern) {
            if (preg_match($pattern, $text, $match, PREG_OFFSET_CAPTURE) !== 1) {
                continue;
            }

            $head = $match['head'][0];
            $body = trim($match['body'][0], " \n\t\"");
            $low = mb_strtolower($head);

            // "Write a task: …" and "send me the report" are not for a guest.
            if (preg_match('/\b(?:me|us|task|report|statement|team|review|setting)\b/', $low) === 1) {
                continue;
            }

            $rest = trim(substr($text, 0, $match[0][1]));

            if (preg_match('/\b(?:all|every|each|both)\b.*\bguests?\b|\bguests\b|\beveryone\b|\beverybody\b/', $low) === 1) {
                return [$rest, new HomeAnswer('Home sends to one guest at a time, and only after you read the message. Pick a guest and write it for them.')];
            }

            // "Tell Maya Lindqvist the keys are…": a second name only when a
            // guest here really has both.
            if (preg_match('/^(\p{Lu}[\p{L}\'-]+)\s*(?::|,|\b(?i:that)\b)?\s+(.+)$/su', $body, $second) === 1
                && preg_match('/\p{L}[\p{L}\'-]+$/u', $head, $first) === 1
                && $this->threads->named($context, [$first[0], $second[1]])->isNotEmpty()) {
                [$head, $body] = [$head.' '.$second[1], $second[2]];
            }

            $to = $this->addressee($head, $context, $text);

            // "Tell Ada to turn off learning": said to an agent, about her work.
            if ($to === null) {
                return [trim($rest.' '.(string) preg_replace('/^(?:to|that)\s+/iu', '', $body)), null];
            }

            return [$rest, $to instanceof HomeAnswer ? $to : new ToolCall('send_guest_message', ['conversation_id' => $to, 'body' => Str::ucfirst($body)])];
        }

        if (preg_match('/^(?:please\s+)?(?:send|write|reply to|answer|message|text)\s+(?:a\s+(?:message|reply)\s+to\s+)?(?:this|the|that)\s+guest\W*$/iu', $text) === 1) {
            return ['', new HomeAnswer('What should it say? Write it like this: “Tell the guest: the keys are in the box by the door.” You see it once more before anything is sent.')];
        }

        return [$text, null];
    }

    /**
     * Which conversation a message is for, or the question that finds it.
     * Null when the name is an agent's: that is not a message to a guest.
     */
    private function addressee(string $head, HomeContext $context, string $text): string|HomeAnswer|null
    {
        $low = mb_strtolower($head);

        // A name that is also a month, a city or an agent is still somebody's
        // name. It is looked up, never passed over for the guest on screen.
        if ($this->guestNames($head, $context) === []
            && preg_match('/\b(?:to|tell|let|message|text|answer)\s+(?!(?:this|that|the|her|him|them|it|back)\b)(\p{L}[\p{L}\'-]+)/u', $low, $match) === 1
            && ! in_array($match[1], ['guest', 'guests', 'habitat', 'to'], true)) {
            $found = $this->threads->named($context, [$match[1]]);

            return match (true) {
                $found->count() === 1 => (string) $found->first()->getKey(),
                $found->isNotEmpty() => $this->threads->which($context, $text, $found),
                $context->properties->contains(fn (Property $property): bool => HomeNames::plain((string) AgentNames::bot($property)) === HomeNames::plain($match[1])) => null,
                default => new HomeAnswer('There is no conversation with a guest called '.Str::ucfirst($match[1]).' here.'),
            };
        }

        return $this->subject($low, $head, $context, $text);
    }

    // ------------------------------------------------------------------
    // Something to look up
    // ------------------------------------------------------------------

    private function look(string $c, string $whole, HomeContext $context, bool $asks): ToolCall|HomeAnswer|null
    {
        $has = static fn (string $pattern): bool => preg_match('/'.$pattern.'/u', $c) === 1;
        $today = $context->today;

        if ($has('^help\b|\bwhat can (?:you|i)\b|\bwhat do you do\b')) {
            return new ToolCall('help');
        }

        if ($has('\bhow (?:are|is|\'s|have|has) (?:we|it|things|everything|everybody|business|the (?:day|morning|portfolio)|my properties|today)\b(?!.*\b(?:set|configured)\b)|\bwhat (?:needs|requires|should i|do i need)\b|\bneeds? (?:me|my attention|attention)\b|\bwhat(?:\'s| is|s)? (?:going on|happening|urgent|next|new|up|on today|the plan)\b|\b(?:brief|briefing|summary|overview|status) ?(?:for|of)? ?(?:today|the day)?$|^(?:good )?morning\b|^today$')) {
            return new ToolCall('today');
        }

        if ($has('\buncheck|\bnot (?:yet )?checked\b|\bphoto[- ]?check\b(?!.*\b(?:set|on|off|enabled|switched)\b)|\bwhy\b.*\b(?:ready|clean|check)|\bis\b.*\b(?:clean|ready)\b|\bready for\b|\b(?:kitchen|bathroom|bedroom)\b.*\bphoto')) {
            return new ToolCall('why_unchecked');
        }

        if ($has('\b(?:how|what|is|are|which|show|see)\b.*\b(?:set|setting|settings|switch|switches|configured|mode|turned on|turned off|switched on|switched off|enabled|paused|on|off)\b|\bsettings?\b') || $this->isLabel($c)) {
            $setting = $this->setting($c);

            if ($setting !== null || $has('\bsettings?\b|\bset up\b|\bconfigured\b')) {
                return new ToolCall('show_setting', $setting === null ? [] : ['setting' => $setting]);
            }
        }

        if ($has('\bwho\b.*\bwaiting\b|\bguests?\b.*\bwaiting\b|\bwaiting guests?\b|\bunanswered\b|\bneeds? (?:a |an )?(?:reply|answer|person)\b|\b(?:open )?hand-?offs?\b|\bwho (?:do|should) (?:i|we) (?:answer|reply)')) {
            return new ToolCall('guests_waiting');
        }

        if ($has('\b(?:last|latest|recent|newest|previous|show|read|see|all)\b.*\bmessages?\b|\bmessages? (?:from|with)\b|\b(?:show|open|read|see)\b.*\b(?:conversation|thread|chat)\b|\bwhat (?:did|does|has)\b.*\b(?:say|said|write|written|wrote|ask|asked|want)\b')) {
            $thread = $this->subject($c, $c === mb_strtolower($whole) ? $whole : $this->original($c, $whole), $context, $whole);

            return $thread instanceof HomeAnswer ? $thread : new ToolCall('guest_messages', ['conversation_id' => $thread, 'count' => $this->howMany($c)]);
        }

        if ($has('\btax(?:es)?\b') && $has('\breport|\bliabilit|\bowe|\bcollected|\bcharged|\btax(?:es)?\b')) {
            return $this->report('tax_liability', $whole, $context);
        }

        if ($has('\b(?:by|per|each|which) (?:booking )?channels?\b|\bsource mix\b|\bchannel mix\b|\bwhere (?:do|did) (?:our |the )?bookings come\b')) {
            return $this->report('source_mix', $whole, $context);
        }

        if ($has('\bowners?\b.*\b(?:report|profit|statement|earn)|\bprofit and loss\b|\bp ?& ?l\b')) {
            return $this->report('owner_profit_and_loss', $whole, $context);
        }

        if ($has('\breconcil|\bpayouts?\b|\bprocessor fees\b|\bpayments? report\b')) {
            return $this->report('payment_reconciliation', $whole, $context);
        }

        if ($has('\bhousekeeping\b.*\b(?:report|performance)|\bcleaning (?:report|performance)\b')) {
            return $this->report('housekeeping', $whole, $context);
        }

        if ($has('\barrivals?\b.*\breport|\breport\b.*\b(?:arrivals?|departures?)\b')) {
            return $this->report('arrivals_departures', $whole, $context);
        }

        if ($has('\bbalances?\b|\bowes?\b|\bowed\b|\bowing\b|\bunpaid\b|\boutstanding\b|\bnot paid\b|\bstill (?:to pay|due)\b')) {
            return new ToolCall('balances_due');
        }

        if ($has('\brevenue\b|\boccupancy\b|\badr\b|\brevpar\b|\bperform(?:ance|ing)?\b|\bearn(?:ed|ings)?\b|\bincome\b|\bnights sold\b|\bhow (?:did|was) (?:we|last|this)\b|\bcompare\b')) {
            return new ToolCall('performance', array_map(static fn ($date): string => $date->toDateString(), Periods::read($whole, $today)));
        }

        if ($has('\breviews?\b')) {
            return new ToolCall('reviews_waiting');
        }

        if ($has('\bapprov|\bwaiting for (?:my|a) (?:decision|approval)\b|\bdecisions?\b|\b(?:booking|date) changes?\b|\bchange requests?\b|\bpending\b|\bwants? to (?:learn|do)\b|\blearning suggestions?\b')) {
            return new ToolCall('approvals');
        }

        if ($has('\b(?:available|availability|free|vacant|empty|blocked|booked)\b')) {
            $dates = Nights::find($whole, $context->dayThere()) ?? ['from' => $today->toDateString(), 'to' => $today->addDays(6)->toDateString()];

            if ($dates instanceof HomeAnswer) {
                return $dates;
            }

            return new ToolCall('availability', $dates);
        }

        if ($has('\barriv|\bcheck(?:ing|s)?[- ]?ins?\b|\bdepart|\bcheck(?:ing|s)?[- ]?outs?\b|\bleav(?:es|ing)\b|\bstaying\b|\bin[- ]house\b|\bwho(?:\'s| is)? (?:coming|here|there|in)\b|\bcoming (?:today|tomorrow)\b')) {
            $in = $has('\barriv|\bcheck(?:ing|s)?[- ]?ins?\b|\bcoming\b');
            $out = $has('\bdepart|\bcheck(?:ing|s)?[- ]?outs?\b|\bleav');

            return new ToolCall('stays', [
                'which' => match (true) {
                    $in && ! $out => 'arrivals',
                    $out && ! $in => 'departures',
                    ! $in && ! $out => 'staying',
                    default => 'all',
                },
                'day' => $has('\btomorrow\b') ? 'tomorrow' : 'today',
            ]);
        }

        if ($has('\btasks?\b|\bcleans?\b|\bcleanings?\b|\bmaintenance\b|\brepairs?\b|\boverdue\b|\bturnovers?\b|\bto-?do\b')) {
            return new ToolCall('open_tasks', match (true) {
                $has('\bcleans?\b|\bcleanings?\b|\bturnovers?\b') => ['kind' => 'cleaning'],
                $has('\bmaintenance\b|\brepairs?\b') => ['kind' => 'maintenance'],
                default => [],
            });
        }

        if ($has('\bconnect(?:ed|ion|ions)\b|\bchannels?\b|\bsync|\bintegrations?\b|\b(?:is|are)\b.*\b(?:airbnb|booking\.com|vrbo|whatsapp|channex|hostex|locks?)\b.*\b(?:working|down|live|ok|on)\b|\bsmart locks?\b')) {
            return new ToolCall('connections');
        }

        if ($has('\bpric(?:e|es|ing)\b|\bminimum (?:night|nightly|price|rate)|\bprice floors?\b')) {
            return new ToolCall('pricing_status');
        }

        if ($has('\bwhat (?:did|have|has)\b.*\b(?:agents?|you|bots?|team)\b.*\b(?:do|done|been doing|handle|answer)|\bagents?\b.*\b(?:activity|did|done)\b|\bactivity\b')) {
            return new ToolCall('agent_activity');
        }

        if (preg_match('/\b(?:find|look up|search for|open|show|where is)\b(?: me)?(?: the| a)? (?:booking|reservation)s?(?: (?:for|of|by|code|number))?\s+(.{2,80}?)\W*$/iu', $whole, $match) === 1
            || preg_match('/\b(?:booking|reservation) (?:for|of)\s+(.{2,80}?)\W*$/iu', $whole, $match) === 1
            || preg_match('/\b([A-Z]{2,}[-]?[A-Z0-9]*\d[A-Z0-9-]{2,})\b/', $whole, $match) === 1) {
            return new ToolCall('find_booking', ['search' => trim($match[1])]);
        }

        return null;
    }

    private function report(string $key, string $text, HomeContext $context): ToolCall
    {
        $period = Periods::read($text, $context->today);

        return new ToolCall('run_report', ['report' => $key, 'from' => $period['from']->toDateString(), 'to' => $period['to']->toDateString()]);
    }

    private function howMany(string $c): int
    {
        if (preg_match('/\b(\d{1,2})\b(?= (?:last |latest |recent )?messages?)|\b(?:last|latest|recent) (\d{1,2})\b/', $c, $match) === 1) {
            return max(1, min(20, (int) ($match[1] !== '' ? $match[1] : $match[2])));
        }

        foreach (self::NUMBERS as $word => $number) {
            if (preg_match('/\b'.$word.'\b/', $c) === 1) {
                return $number;
            }
        }

        return preg_match('/\bmessage\b/', $c) === 1 ? 1 : 5;
    }

    /** The clause as it was typed: a name is found by its capital letter. */
    private function original(string $c, string $whole): string
    {
        $at = mb_stripos($whole, $c);

        return $at === false ? $c : mb_substr($whole, $at, mb_strlen($c));
    }

    /** @return Collection<int, Property>|null  Who a choice goes to: the same agents as this message. */
    private function same(HomeContext $context): ?Collection
    {
        return $context->scope->mode === HomeScope::HABITAT && ! $context->one() ? null : $context->properties;
    }
}
