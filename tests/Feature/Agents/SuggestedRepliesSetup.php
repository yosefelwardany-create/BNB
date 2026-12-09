<?php

declare(strict_types=1);

namespace Tests\Feature\Agents;

use App\Domain\Agents\Jobs\PrepareReplySuggestions;
use App\Domain\Agents\Jobs\ReplyToGuestAutomatically;
use App\Domain\Agents\Models\ReplySuggestion;
use App\Domain\Agents\Services\AgentBriefStore;
use App\Domain\Agents\Services\ScriptedAIProvider;
use App\Domain\Channels\Models\ChannelAccount;
use App\Domain\Channels\Models\ChannelListing;
use App\Domain\Integrations\Registries\AIProviderRegistry;
use App\Domain\Listings\Models\Listing;
use App\Domain\Messaging\Models\Conversation;
use App\Domain\Messaging\Models\Message;
use App\Domain\Messaging\Services\ConversationService;
use App\Domain\Organization\Models\Organization;
use App\Domain\Properties\Models\Property;
use App\Domain\Users\Models\User;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Queue;

/**
 * A live agent on a connected thread, a scripted model behind it, and the
 * queue held so each test runs the background work itself and can say it ran
 * in the background.
 */
trait SuggestedRepliesSetup
{
    protected ScriptedAIProvider $provider;

    protected Organization $organization;

    protected User $user;

    /** Jobs already run by {@see runSuggestionJobs()}. */
    private int $suggestionJobsRun = 0;

    protected function liveThread(bool $channelFails = false): Conversation
    {
        Queue::fake();
        Http::preventStrayRequests();
        Http::fake(['https://api.hostex.io/*' => Http::response(
            ['error_code' => $channelFails ? 500 : 200, 'data' => []],
            $channelFails ? 500 : 200,
        )]);

        $this->organization = $this->createOrganization();
        $this->user = $this->createUser($this->organization);
        $this->actingAsUser($this->user, $this->organization);

        // Registered before the brief is saved: switching automatic replies on
        // pins the provider that is the default at that moment.
        $this->provider = (new ScriptedAIProvider('Street parking is free after 6pm.'))->classifyAs('amenity', 0.2);
        $this->app->make(AIProviderRegistry::class)->register('scripted', fn (): ScriptedAIProvider => $this->provider);
        $this->app->make('config')->set('pms.providers.ai', 'scripted');

        $property = Property::factory()->active()->create(['organization_id' => $this->organization->id]);
        app(AgentBriefStore::class)->save($property, [
            'enabled' => true,
            'automatic_guest_replies' => true,
            'auto_send' => ['amenity'],
            'may_do' => ['send_message'],
        ]);

        $account = ChannelAccount::create([
            'organization_id' => $this->organization->id, 'channel' => 'hostex', 'name' => 'Test',
            'status' => 'connected', 'credentials' => ['access_token' => 'test-token'],
        ]);
        $listing = Listing::factory()->create(['organization_id' => $this->organization->id, 'property_id' => $property->id]);
        ChannelListing::create([
            'organization_id' => $this->organization->id, 'channel_account_id' => $account->id, 'property_id' => $property->id,
            'listing_id' => $listing->id, 'external_listing_id' => 'listing-1', 'status' => 'listed',
        ]);

        $this->travel(1)->seconds();

        return Conversation::create([
            'organization_id' => $this->organization->id, 'property_id' => $property->id, 'channel_account_id' => $account->id,
            'channel' => 'hostex', 'external_thread_id' => 'thread-'.$property->id, 'participant_type' => 'guest', 'status' => 'open',
        ]);
    }

    protected function guestWrites(Conversation $thread, string $body, bool $old = false): Message
    {
        return app(ConversationService::class)->recordInbound(
            $thread,
            ['body' => $body, 'sent_at' => $old ? now()->subDay() : now()],
            dispatchEvent: false,
        );
    }

    /** The automatic reply, run as its queued job would be. */
    protected function agentReplies(Message $message): void
    {
        $since = $message->conversation->property->settings['agent']['automatic_replies_since'];

        app()->call([new ReplyToGuestAutomatically($message->id, $message->organization_id, $since), 'handle']);
    }

    /** Every suggestion job queued since the last call, run as a worker would. */
    protected function runSuggestionJobs(): int
    {
        $jobs = Queue::pushed(PrepareReplySuggestions::class)->values();
        $fresh = $jobs->slice($this->suggestionJobsRun);
        $this->suggestionJobsRun = $jobs->count();

        foreach ($fresh as $job) {
            app()->call([$job, 'handle']);
        }

        return $fresh->count();
    }

    /** A held guest message with its three suggestions ready. */
    protected function heldWithSuggestions(Conversation $thread, string $body = 'Is there parking near the flat?'): ReplySuggestion
    {
        $message = $this->guestWrites($thread, $body);
        $this->agentReplies($message);
        $this->runSuggestionJobs();

        return ReplySuggestion::query()->where('guest_message_id', $message->id)->sole();
    }

    protected function suggestionCalls(): int
    {
        return count(array_filter(
            $this->provider->instructions,
            static fn (?string $instruction): bool => $instruction !== null && str_contains($instruction, 'different replies'),
        ));
    }
}
