<?php

declare(strict_types=1);

namespace App\Domain\Agents\Services;

use App\Domain\Agents\Exceptions\LearningConflictException;
use App\Domain\Agents\Models\AgentLearningProposal;
use App\Domain\Agents\Models\PropertyKnowledgeEntry;
use App\Domain\Agents\Support\LearningRedactor;
use App\Domain\Integrations\DataObjects\AILearningContext;
use App\Domain\Integrations\DataObjects\AILearningSuggestion;
use App\Domain\Integrations\Registries\AIProviderRegistry;
use App\Domain\Properties\Models\Property;
use App\Domain\Users\Models\User;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use Symfony\Component\HttpKernel\Exception\HttpException;
use Throwable;

/**
 * A turned-down learning, put right by a person and saved.
 *
 * Turning a proposal down is often "not quite" rather than "no": the garage is
 * space 14, not 12, or the entry should also say the height limit. So a
 * proposal that was turned down (or left to expire) can be revised: the person
 * edits the text, or tells the agent what to add or change and reads what it
 * rewrote, and then saves it.
 *
 * Two rules from the rest of learning still hold:
 *
 *  - **Nothing is written without a person.** Asking for a rewrite writes
 *    nothing; it only returns text to read. Saving writes exactly the text the
 *    person saved, through the same approval as any proposal, so a knowledge
 *    base edited in the meantime is still a conflict rather than an overwrite.
 *  - **A rejection is kept.** The revision is a proposal of its own, pointing
 *    back at the one it revises. The turned-down row keeps its text, its
 *    fingerprint and its reason, and the review still never proposes that
 *    text again.
 *
 * The rewrite asks the model the learning review's own question
 * ({@see LearningReview}) about one exchange: the entry as proposed stands in
 * the knowledge base under its topic, the person's instruction is what a member
 * of staff said, and the model writes the complete updated text. Both ways are
 * scrubbed of contact details and codes. With no model behind the property,
 * there is nothing to rewrite with, and it says so rather than pretending.
 */
final class LearningRevisions
{
    private const TEXT_LIMIT = 2000;

    public function __construct(
        private readonly AIProviderRegistry $providers,
        private readonly LearningProposals $proposals,
    ) {}

    /**
     * What the agent would write instead, from the person's instruction.
     * Writes nothing.
     *
     * @return array{text: string, provider: string}
     */
    public function rewrite(AgentLearningProposal $proposal, string $instruction): array
    {
        $this->assertRevisable($proposal);

        $property = Property::query()->whereKey($proposal->property_id)->firstOrFail();
        $provider = $this->providers->forProperty($property);

        if (! $provider->isLive()) {
            throw new HttpException(422, sprintf(
                '%s is not a live model here, so the agent cannot rewrite this. Edit the text yourself instead.',
                $provider->displayName(),
            ));
        }

        $redactor = new LearningRedactor;
        $instruction = trim($redactor->scrub($instruction));

        if ($instruction === '') {
            throw new HttpException(422, 'Say what to add or change. Contact details and codes are left out of what the agent is told.');
        }

        // The entry as proposed stands in for the one under its topic, so the
        // model is correcting that text rather than starting from nothing.
        $knowledge = PropertyKnowledgeEntry::query()
            ->where('property_id', $proposal->property_id)
            ->where('topic_key', '!=', $proposal->topic_key)
            ->orderBy('topic_key')
            ->get()
            ->map(fn (PropertyKnowledgeEntry $entry): array => ['topic' => $entry->topic, 'content' => $entry->content])
            ->push(['topic' => $proposal->topic, 'content' => $proposal->proposed_content])
            ->values()
            ->all();

        try {
            $result = $provider->proposeLearnings(new AILearningContext(
                propertyName: (string) ($property->display_name ?? $property->name),
                exchanges: [[
                    'ref' => 'T1',
                    'handed_off' => true,
                    'guest' => sprintf('What should the knowledge base say about "%s"?', $proposal->topic),
                    'agent_draft' => $proposal->proposed_content,
                    'staff' => $instruction,
                ]],
                knowledge: $knowledge,
                maxSuggestions: 1,
            ));
        } catch (Throwable $e) {
            Log::info('A turned-down learning could not be rewritten.', [
                'learning_proposal_id' => $proposal->getKey(),
                'exception_type' => $e::class,
            ]);

            throw new HttpException(503, 'The agent could not be reached to rewrite this. Try again, or edit the text yourself.');
        }

        $suggestion = collect($result->suggestions)
            ->first(static fn (mixed $item): bool => $item instanceof AILearningSuggestion && trim($item->content) !== '');

        $text = $suggestion instanceof AILearningSuggestion
            ? mb_substr(trim($redactor->scrub($suggestion->content)), 0, self::TEXT_LIMIT)
            : '';

        if (! $result->usedModel || $text === '') {
            throw new HttpException(422, 'The agent did not find anything to write from that. Say it another way, or edit the text yourself.');
        }

        return ['text' => $text, 'provider' => $result->provider];
    }

    /**
     * Save the revised text: a new proposal that points back at the turned-down
     * one, approved by this person in the same step.
     */
    public function save(
        AgentLearningProposal $proposal,
        User $by,
        string $text,
        bool $guestSafe = false,
        ?string $provider = null,
    ): AgentLearningProposal {
        $text = trim($text);

        if ($text === '') {
            throw new HttpException(422, 'The text to save is empty.');
        }

        return DB::transaction(function () use ($proposal, $by, $text, $guestSafe, $provider): AgentLearningProposal {
            $fresh = AgentLearningProposal::query()->whereKey($proposal->getKey())->lockForUpdate()->firstOrFail();
            $this->assertRevisable($fresh);

            // Against the knowledge base as it is now, not as it was when the
            // turned-down one was proposed.
            $current = PropertyKnowledgeEntry::query()
                ->where('property_id', $fresh->property_id)
                ->where('topic_key', $fresh->topic_key)
                ->first();

            $revision = AgentLearningProposal::query()->create([
                'organization_id' => $fresh->organization_id,
                'property_id' => $fresh->property_id,
                'run_id' => $fresh->run_id,
                'kind' => $current === null
                    ? ($fresh->kind === AgentLearningProposal::KIND_PATTERN_NOTE ? $fresh->kind : AgentLearningProposal::KIND_NEW_ENTRY)
                    : AgentLearningProposal::KIND_CHANGE_ENTRY,
                'topic' => $fresh->topic,
                'topic_key' => $fresh->topic_key,
                'proposed_content' => $text,
                'current_content' => $current?->content,
                'knowledge_entry_id' => $current?->getKey(),
                'summary' => $fresh->summary,
                'source_conversation_ids' => $fresh->source_conversation_ids ?? [],
                'confidence' => $fresh->confidence,
                'origin' => AgentLearningProposal::ORIGIN_PERSON,
                // The model that rewrote it from the person's instruction, if one did.
                'provider' => $provider === null ? null : mb_substr($provider, 0, 40),
                'fingerprint' => AgentLearningProposal::fingerprint($fresh->topic, $text),
                'status' => AgentLearningProposal::STATUS_PROPOSED,
                'revised_from_id' => $fresh->getKey(),
            ]);

            return $this->proposals->approve($revision, $by, $guestSafe);
        });
    }

    private function assertRevisable(AgentLearningProposal $proposal): void
    {
        if ($proposal->status === AgentLearningProposal::STATUS_APPROVED) {
            throw new LearningConflictException('That was approved already. Edit the entry in the knowledge base instead.');
        }

        if (! $proposal->isRevisable()) {
            throw new LearningConflictException('Only a learning that was turned down can be revised. Approve or turn this one down first.');
        }

        if ($proposal->revision()->exists()) {
            throw new LearningConflictException('This was revised and saved already.');
        }
    }
}
