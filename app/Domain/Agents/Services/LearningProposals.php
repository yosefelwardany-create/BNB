<?php

declare(strict_types=1);

namespace App\Domain\Agents\Services;

use App\Domain\Agents\Exceptions\LearningConflictException;
use App\Domain\Agents\Models\AgentActivity;
use App\Domain\Agents\Models\AgentLearningProposal;
use App\Domain\Agents\Models\PropertyKnowledgeEntry;
use App\Domain\Properties\Models\Property;
use App\Domain\Users\Models\User;
use Carbon\CarbonImmutable;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;

/**
 * A person deciding on what the agent proposed to learn.
 *
 * **Approval writes exactly the text that was shown.** `proposed_content` goes
 * into the knowledge base character for character: not re-tidied, not
 * re-derived, not re-asked of a model. And a change applies only if the entry
 * still holds exactly the text the proposal said it would replace. If somebody
 * edited it, removed it, or added an entry under the same topic since, approval
 * is refused as a conflict and nothing is written: the diff a person approved
 * is a diff against text that no longer exists.
 *
 * **A rejection is kept.** The row stays, with its fingerprint and the reason
 * if one was given, and the review never proposes that fingerprint again.
 *
 * **Who may decide** is the controller's business (`agents.manage`); this
 * class assumes it has been checked.
 */
class LearningProposals
{
    /**
     * Apply it.
     *
     * `guestSafe` applies to a new entry only and defaults to no: the guest
     * agent reads only what somebody decided a guest may be told. A change
     * leaves the entry's existing choice alone.
     */
    public function approve(AgentLearningProposal $proposal, User $by, bool $guestSafe = false): AgentLearningProposal
    {
        $entry = DB::transaction(function () use ($proposal, $by, $guestSafe): PropertyKnowledgeEntry {
            // The same lock a manual knowledge-base save takes, so a person
            // editing the entry and a person approving a change to it cannot
            // both win.
            Property::query()->whereKey($proposal->property_id)->lockForUpdate()->firstOrFail();

            $fresh = AgentLearningProposal::query()->whereKey($proposal->getKey())->lockForUpdate()->firstOrFail();

            if (! $fresh->isOpen()) {
                throw new LearningConflictException(
                    'That is no longer waiting for a decision. It may have been decided already, or run out of time.',
                );
            }

            $current = $this->entryFor($fresh);

            if ($fresh->replacesText()) {
                if ($current === null) {
                    throw new LearningConflictException(
                        'The knowledge base entry this would change has been removed since it was proposed. Nothing was changed.',
                    );
                }

                if ($current->content !== $fresh->current_content) {
                    throw new LearningConflictException(
                        'The knowledge base entry has been edited since this was proposed, so the change shown is no longer '
                        .'the change it would make. Nothing was changed; reject this one and the next review will start from the new text.',
                    );
                }

                $current->forceFill([
                    'content' => $fresh->proposed_content,
                    'source' => PropertyKnowledgeEntry::SOURCE_AGENT,
                    'updated_by_id' => $by->getKey(),
                ])->save();
            } else {
                if ($current !== null) {
                    throw new LearningConflictException(
                        'An entry under this topic has been added since this was proposed. Nothing was changed.',
                    );
                }

                $current = PropertyKnowledgeEntry::query()->create([
                    'organization_id' => $fresh->organization_id,
                    'property_id' => $fresh->property_id,
                    'topic' => $fresh->topic,
                    'topic_key' => $fresh->topic_key,
                    'content' => $fresh->proposed_content,
                    'guest_safe' => $guestSafe,
                    'source' => PropertyKnowledgeEntry::SOURCE_AGENT,
                    'created_by_id' => $by->getKey(),
                    'updated_by_id' => $by->getKey(),
                ]);
            }

            $fresh->forceFill([
                'status' => AgentLearningProposal::STATUS_APPROVED,
                'decided_by_id' => $by->getKey(),
                'decided_at' => CarbonImmutable::now(),
                'applied_entry_id' => $current->getKey(),
            ])->save();

            return $current;
        });

        AgentActivity::record([
            'organization_id' => $proposal->organization_id,
            'property_id' => $proposal->property_id,
            'actor_id' => $by->getKey(),
            'kind' => AgentActivity::KIND_ACTED,
            'summary' => sprintf(
                '%s the knowledge base from what the agent learned, approved by a person: %s',
                $proposal->replacesText() ? 'Updated' : 'Added to',
                $proposal->topic,
            ),
            'detail' => ['learning_proposal_id' => $proposal->getKey(), 'knowledge_entry_id' => $entry->getKey()],
            'is_autonomous' => false,
        ]);

        return $proposal->refresh();
    }

    public function reject(AgentLearningProposal $proposal, User $by, ?string $because = null): AgentLearningProposal
    {
        $because = $because === null || trim($because) === '' ? null : trim($because);

        $claimed = AgentLearningProposal::query()
            ->whereKey($proposal->getKey())
            ->open()
            ->update([
                'status' => AgentLearningProposal::STATUS_REJECTED,
                'decided_by_id' => $by->getKey(),
                'decided_at' => CarbonImmutable::now(),
                'rejection_reason' => $because,
                'updated_at' => CarbonImmutable::now(),
            ]);

        if ($claimed !== 1) {
            throw new LearningConflictException('That is no longer waiting for a decision.');
        }

        return $proposal->refresh();
    }

    /**
     * Close the ones nobody decided on. Across every tenant when called with
     * scoping off, which is how the scheduled command calls it.
     */
    public function expireLapsed(): int
    {
        return AgentLearningProposal::query()->lapsed()->update([
            'status' => AgentLearningProposal::STATUS_EXPIRED,
            'updated_at' => CarbonImmutable::now(),
        ]);
    }

    /**
     * Why a waiting proposal could not be applied as shown, or null if it can.
     *
     * For the screen, so a conflict is visible before anybody presses Approve.
     *
     * @param  Collection<string, PropertyKnowledgeEntry>  $entriesByTopic
     */
    public function staleReason(AgentLearningProposal $proposal, Collection $entriesByTopic): ?string
    {
        if ($proposal->status !== AgentLearningProposal::STATUS_PROPOSED) {
            return null;
        }

        $current = $entriesByTopic->get($proposal->topic_key);

        if ($proposal->replacesText()) {
            if ($current === null) {
                return 'The entry this would change has been removed since.';
            }

            return $current->content === $proposal->current_content
                ? null
                : 'The entry has been edited since this was proposed.';
        }

        return $current === null ? null : 'An entry under this topic has been added since.';
    }

    private function entryFor(AgentLearningProposal $proposal): ?PropertyKnowledgeEntry
    {
        return PropertyKnowledgeEntry::query()
            ->where('property_id', $proposal->property_id)
            ->where('topic_key', $proposal->topic_key)
            ->lockForUpdate()
            ->first();
    }
}
