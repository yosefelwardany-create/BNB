<?php

declare(strict_types=1);

namespace Tests\Feature\Agents;

use App\Domain\Agents\Jobs\PrepareReplySuggestions;
use App\Domain\Agents\Jobs\ReplyToGuestAutomatically;
use App\Domain\Agents\Models\PropertyKnowledgeEntry;
use App\Domain\Agents\Models\ReplySuggestion;
use App\Domain\Agents\Services\ConversationPause;
use App\Domain\Channels\Support\GoLive;
use App\Domain\Integrations\DataObjects\AIAttachment;
use App\Domain\Messaging\Jobs\ReadMessageAttachment;
use App\Domain\Messaging\Models\AttachmentReading;
use App\Domain\Messaging\Models\Conversation;
use App\Domain\Messaging\Models\Message;
use App\Domain\Messaging\Models\MessageAttachment;
use App\Domain\Messaging\Services\AttachmentReadings;
use App\Domain\Messaging\Services\Handoffs;
use App\Domain\Messaging\Services\MessageAttachments;
use App\Domain\Messaging\Support\AttachmentStorage;
use App\Domain\Operations\Models\Task;
use App\Domain\Properties\Models\Property;
use App\Domain\Users\Support\RoleRegistry;
use Carbon\CarbonInterface;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Queue;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;
use Tests\TestCase;

/**
 * What the agent saw in a guest's photo, and what it does about it.
 *
 * The weight is on what does not happen: nothing is read in a web request,
 * nothing from before go-live is read on its own, nothing is sent to the
 * guest, no task exists until a person creates one, and nothing about the
 * property's agent settings changes.
 */
class PhotoReadingTest extends TestCase
{
    use RefreshDatabase;
    use SuggestedRepliesSetup;

    /** Reading jobs already run by {@see runReadingJobs()}. */
    private int $readingJobsRun = 0;

    public function test_a_guest_photo_after_go_live_is_read_once_in_the_background(): void
    {
        $thread = $this->thread();
        $this->provider->readsAs('other', 'front door', 0.9, 'A blue front door with a brass knocker.');

        $row = $this->guestPhoto($thread, 'We are here!');

        // Queued, not read on the spot.
        Queue::assertPushed(ReadMessageAttachment::class, 1);
        $this->assertSame(0, AttachmentReading::query()->count());
        $this->assertSame([], $this->provider->filesRead);

        $this->assertSame(1, $this->runReadingJobs());

        $reading = AttachmentReading::query()->where('message_attachment_id', $row->id)->sole();
        $this->assertSame(AttachmentReading::STATUS_READ, $reading->status);
        $this->assertSame('A blue front door with a brass knocker.', $reading->summary);
        $this->assertSame('other', $reading->category);
        $this->assertSame(AttachmentReading::ORIGIN_GUEST, $reading->origin);
        $this->assertTrue($reading->is_live);
        $this->assertCount(1, $this->provider->filesRead);
        $this->assertTrue($this->provider->filesRead[0]['file']->hasBytes());

        // The same file recorded again, and the job delivered twice: read once.
        app(AttachmentReadings::class)->queueArrived($row->fresh());
        Queue::assertPushed(ReadMessageAttachment::class, 1);
        app()->call([new ReadMessageAttachment($row->id, $row->organization_id), 'handle']);
        $this->assertCount(1, $this->provider->filesRead);
        $this->assertSame(1, $reading->fresh()->attempts);

        // Nothing other than "other" is acted on.
        $this->assertNull($thread->fresh()->needs_human_at);
    }

    public function test_history_from_before_go_live_is_never_read_on_its_own(): void
    {
        $thread = $this->thread();
        $row = $this->guestPhoto($thread, 'Here is the stain from last month.', old: true);

        Queue::assertNotPushed(ReadMessageAttachment::class);

        // Even delivered by hand, the go-live line holds.
        app()->call([new ReadMessageAttachment($row->id, $row->organization_id), 'handle']);

        $this->assertSame(0, AttachmentReading::query()->count());
        $this->assertSame([], $this->provider->filesRead);
    }

    public function test_listing_a_thread_and_its_insights_never_asks_the_model(): void
    {
        $thread = $this->thread();
        $this->guestPhoto($thread, 'Look');

        $this->getJson("/api/v1/conversations/{$thread->id}")->assertOk();
        $this->getJson("/api/v1/conversations/{$thread->id}/attachment-insights")
            ->assertOk()
            ->assertJsonPath('data.readings', [])
            ->assertJsonPath('data.tickets', []);

        $this->assertSame([], $this->provider->filesRead);
        $this->assertSame([], $this->provider->seen);
    }

    public function test_a_usage_photo_pulls_the_matching_how_to_into_the_suggested_reply(): void
    {
        $thread = $this->thread();
        $this->knowledge($thread, 'Wifi', 'The network is HarbourGuest; the password is on the fridge.');
        $this->knowledge($thread, 'Thermostat', 'Press MODE twice for heating, then use the arrows to set the temperature.');
        $this->provider->readsAs('usage_question', 'thermostat', 0.92, 'A wall thermostat showing 17 degrees.', ['heating']);

        $row = $this->guestPhoto($thread, 'How do I make it warmer?');
        $this->runReadingJobs();

        $reading = AttachmentReading::query()->where('message_attachment_id', $row->id)->sole();
        $this->assertSame('Thermostat', $reading->knowledge_topic);
        $this->assertNull($reading->ticket_draft);
        $this->assertNull($thread->fresh()->needs_human_at, 'A question about a thermostat is not a hand-off.');

        // The suggestions are prepared with the photo and the how-to.
        Queue::assertPushed(PrepareReplySuggestions::class, fn ($job): bool => $job->trigger === ReplySuggestion::TRIGGER_PHOTO);
        $this->runSuggestionJobs();

        $instruction = $this->provider->lastInstruction();
        $this->assertStringContainsString('knowledge base has a how-to under "Thermostat"', $instruction);
        $this->assertStringContainsString('Press MODE twice for heating', $instruction);
        $this->assertStringNotContainsString('HarbourGuest', $instruction);

        $context = end($this->provider->seen);
        $this->assertCount(1, $context->attachments);
        $this->assertSame(AIAttachment::ORIGIN_GUEST, $context->attachments[0]->origin);
        $this->assertTrue($context->attachments[0]->hasBytes(), 'The newest photo goes as the photo itself.');

        $this->getJson("/api/v1/conversations/{$thread->id}/reply-suggestions")
            ->assertOk()
            ->assertJsonPath('data.status', 'ready')
            ->assertJsonPath('data.basis', 'Based on the guest\'s photo (thermostat) and the knowledge entry "Thermostat".');

        $this->assertNothingReachedTheGuest($thread);
    }

    public function test_without_a_how_to_the_suggestion_says_so_and_invents_nothing(): void
    {
        $thread = $this->thread();
        $this->provider->readsAs('usage_question', 'lock keypad', 0.9, 'A lock keypad by the front door.');

        $row = $this->guestPhoto($thread, 'How does this work?');
        $this->runReadingJobs();
        $this->runSuggestionJobs();

        $this->assertNull(AttachmentReading::query()->where('message_attachment_id', $row->id)->sole()->knowledge_topic);
        $this->assertStringContainsString('has no how-to for it: do not invent instructions', $this->provider->lastInstruction());
        $this->getJson("/api/v1/conversations/{$thread->id}/reply-suggestions")
            ->assertOk()
            ->assertJsonPath('data.basis', 'Based on the guest\'s photo (lock keypad). The knowledge base has no how-to for it, so these replies give no instructions.');
    }

    public function test_a_damage_photo_hands_over_with_an_escalation_and_a_ticket_draft_and_sends_nothing(): void
    {
        $thread = $this->thread();
        $settings = $thread->property->fresh()->settings;
        $this->provider->readsAs('damage', 'sofa stain', 0.88, 'A large red stain on the grey sofa cushion.');

        $row = $this->guestPhoto($thread, 'Sorry, this was here when we arrived.');
        $this->runReadingJobs();

        $thread->refresh();
        $this->assertNotNull($thread->needs_human_at);
        $this->assertSame('The guest sent a photo that appears to show damage: sofa stain.', $thread->needs_human_reason);
        $this->assertTrue(app(ConversationPause::class)->isPaused($thread), 'The hand-off pauses the agent like any other.');

        $draft = AttachmentReading::query()->where('message_attachment_id', $row->id)->sole()->ticket_draft;
        $this->assertSame('maintenance', $draft['kind']);
        $this->assertSame('high', $draft['priority']);
        $this->assertSame('Damage: sofa stain', $draft['title']);
        $this->assertStringContainsString('A large red stain on the grey sofa cushion.', $draft['description']);
        $this->assertSame($thread->property_id, $draft['property_id']);
        $this->assertSame(0, Task::query()->count(), 'A draft, not a task.');

        $this->runSuggestionJobs();
        $suggestion = ReplySuggestion::query()->where('guest_message_id', $row->message_id)->sole();
        $this->assertSame(ReplySuggestion::STATUS_READY, $suggestion->status);
        $this->assertStringContainsString('Reply courteously', $this->provider->lastInstruction());
        $this->assertStringContainsString('Do not promise compensation', $this->provider->lastInstruction());

        $this->assertNothingReachedTheGuest($thread);
        // Only the automatic reply the guest's message itself queued, as
        // always: the photo adds no send of its own.
        Queue::assertPushed(ReplyToGuestAutomatically::class, 1);
        $this->assertSame($settings, $thread->property->fresh()->settings, 'The agent\'s settings are not touched.');

        // Acted on once: the same reading done again by a person hands over nothing new.
        $handedAt = $thread->needs_human_at;
        app(Handoffs::class)->clear($thread);
        $this->travel(1)->minutes();
        app(AttachmentReadings::class)->read($row->id, manual: true);
        $this->assertNull($thread->fresh()->needs_human_at);
        $this->assertNotNull($handedAt);
    }

    public function test_a_low_confidence_reading_only_adds_context(): void
    {
        $thread = $this->thread();
        $this->provider->readsAs('damage', 'mark on wall', 0.3, 'Possibly a mark on a wall; the photo is dark.');

        $row = $this->guestPhoto($thread, 'Hmm');
        $this->runReadingJobs();

        $reading = AttachmentReading::query()->where('message_attachment_id', $row->id)->sole();
        $this->assertSame(AttachmentReading::STATUS_READ, $reading->status);
        $this->assertNull($reading->ticket_draft);
        $this->assertNull($thread->fresh()->needs_human_at);
        $this->assertSame(0, $this->runSuggestionJobs());
    }

    public function test_a_person_paused_agent_is_not_handed_over_but_the_ticket_is_still_offered(): void
    {
        $thread = $this->thread();
        app(ConversationPause::class)->pause($thread, $this->user, 'I have this one.');
        $this->provider->readsAs('missing_item', 'hair dryer', 0.9, 'An empty hook where a hair dryer would hang.');

        $row = $this->guestPhoto($thread, 'No hair dryer?');
        $this->runReadingJobs();

        $this->assertNull($thread->fresh()->needs_human_at);
        $draft = AttachmentReading::query()->where('message_attachment_id', $row->id)->sole()->ticket_draft;
        $this->assertSame('cleaning', $draft['kind']);
        $this->assertSame('Missing: hair dryer', $draft['title']);
    }

    public function test_a_provider_that_cannot_see_says_so_rather_than_describing_anything(): void
    {
        $thread = $this->thread();
        $this->provider->notLive();

        $row = $this->guestPhoto($thread, 'Look at this');
        $this->runReadingJobs();

        $reading = AttachmentReading::query()->where('message_attachment_id', $row->id)->sole();
        $this->assertSame(AttachmentReading::STATUS_NOT_READ, $reading->status);
        $this->assertNull($reading->summary);
        $this->assertFalse($reading->is_live);
        $this->assertStringContainsString('was not read', (string) $reading->error);

        $this->getJson("/api/v1/conversations/{$thread->id}/attachment-insights")
            ->assertOk()
            ->assertJsonPath("data.readings.{$row->id}.status", 'not_read')
            ->assertJsonPath("data.readings.{$row->id}.summary", null);
    }

    public function test_a_failure_is_kept_with_its_reason(): void
    {
        $thread = $this->thread();
        $this->provider->refuseReading('Claude is at its request limit. Please try again shortly.');

        $row = $this->guestPhoto($thread, 'Look');
        $this->runReadingJobs();

        $reading = AttachmentReading::query()->where('message_attachment_id', $row->id)->sole();
        $this->assertSame(AttachmentReading::STATUS_FAILED, $reading->status);
        $this->assertSame('Claude is at its request limit. Please try again shortly.', $reading->error);
    }

    public function test_the_automatic_reply_is_shown_the_photo_and_older_ones_as_their_reading(): void
    {
        $thread = $this->thread();
        $this->provider->readsAs('other', 'garden', 0.9, 'A garden with a table and two chairs.');

        $first = $this->guestPhoto($thread, 'The garden is lovely');
        $this->runReadingJobs();
        $this->travel(1)->minutes();

        $second = $this->guestPhoto($thread, 'Is this the bin store?');
        $message = Message::query()->findOrFail($second->message_id);

        $this->agentReplies($message);

        $context = end($this->provider->seen);
        $files = collect($context->attachments)->keyBy('id');
        $this->assertTrue($files[$second->id]->hasBytes());
        $this->assertSame('A garden with a table and two chairs.', $files[$first->id]->text, 'An older photo goes as what was read.');
        $this->assertFalse($files[$first->id]->hasBytes());
    }

    public function test_a_staff_upload_is_read_as_the_teams_file(): void
    {
        $thread = $this->thread();
        $this->provider->readsAs('document', 'parking map', 0.9, 'A map of the street with the parking bay marked.');

        $this->post("/api/v1/conversations/{$thread->id}/attachments", [
            'file' => UploadedFile::fake()->createWithContent('map.png', $this->png()),
        ])->assertCreated();

        Queue::assertPushed(ReadMessageAttachment::class, 1);
        $this->runReadingJobs();

        $reading = AttachmentReading::query()->sole();
        $this->assertSame(AttachmentReading::ORIGIN_STAFF, $reading->origin);
        $this->assertSame(AttachmentReading::STATUS_READ, $reading->status);
        $this->assertNull($thread->fresh()->needs_human_at);
    }

    public function test_read_again_is_queued_for_a_person_who_may_answer_and_not_in_quick_succession(): void
    {
        $thread = $this->thread();
        $row = $this->guestPhoto($thread, 'Old one', old: true);

        $this->postJson("/api/v1/conversations/{$thread->id}/attachments/{$row->id}/reading")
            ->assertStatus(202)
            ->assertJsonPath('data.status', 'pending');

        Queue::assertPushed(ReadMessageAttachment::class, fn (ReadMessageAttachment $job): bool => $job->manual);
        $this->runReadingJobs();

        // A person may read history, and nothing is done about it.
        $this->assertSame(AttachmentReading::STATUS_READ, AttachmentReading::query()->sole()->status);
        $this->assertNull($thread->fresh()->needs_human_at);

        $this->postJson("/api/v1/conversations/{$thread->id}/attachments/{$row->id}/reading")
            ->assertStatus(422);

        $this->travel(1)->minutes();
        $this->postJson("/api/v1/conversations/{$thread->id}/attachments/{$row->id}/reading")->assertStatus(202);

        // Somebody who may only read the inbox sees the readings but cannot ask.
        $viewer = $this->createUser($this->organization, [RoleRegistry::STAFF]);
        $this->actingAsUser($viewer, $this->organization);
        $this->getJson("/api/v1/conversations/{$thread->id}/attachment-insights")->assertOk();
        $this->postJson("/api/v1/conversations/{$thread->id}/attachments/{$row->id}/reading")->assertForbidden();
    }

    public function test_a_member_restricted_to_other_properties_sees_nothing(): void
    {
        $thread = $this->thread();
        $row = $this->guestPhoto($thread, 'Look');

        $other = Property::factory()->active()->create(['organization_id' => $this->organization->id]);
        $member = $this->createUser($this->organization, [RoleRegistry::RESERVATIONS_AGENT]);
        $membership = $member->membershipFor($this->organization);
        $membership->forceFill(['restricted_to_properties' => true])->save();
        $membership->properties()->attach($other->id);

        $this->actingAsUser($member, $this->organization);
        $this->getJson("/api/v1/conversations/{$thread->id}/attachment-insights")->assertForbidden();
        $this->postJson("/api/v1/conversations/{$thread->id}/attachments/{$row->id}/reading")->assertForbidden();
    }

    // ------------------------------------------------------------------

    private function thread(): Conversation
    {
        $this->setGoLive(now()->subHour());
        $thread = $this->liveThread();
        Storage::fake(AttachmentStorage::DISK);

        return $thread;
    }

    private function setGoLive(CarbonInterface $at): void
    {
        DB::table('platform_settings')->updateOrInsert(
            ['key' => GoLive::SETTING],
            ['value' => json_encode(['value' => $at->toIso8601String()]), 'updated_at' => now(), 'created_at' => now()],
        );
    }

    /** A guest's message with a photo the channel brought, already kept here. */
    private function guestPhoto(Conversation $thread, string $body, bool $old = false): MessageAttachment
    {
        $message = $this->guestWrites($thread, $body, $old);
        app(MessageAttachments::class)->recordFromChannel($message, [[
            'reference' => 'https://files.example.test/'.Str::random(12).'/photo.png',
            'name' => 'photo.png',
            'mime_type' => 'image/png',
        ]]);

        $row = MessageAttachment::query()->where('message_id', $message->id)->sole();
        $bytes = $this->png(20 + (int) MessageAttachment::query()->count());
        $path = AttachmentStorage::newPath((string) $thread->organization_id, (string) $thread->id);
        AttachmentStorage::disk()->put($path, $bytes);
        $row->forceFill([
            'disk' => AttachmentStorage::DISK, 'path' => $path, 'mime_type' => 'image/png',
            'size_bytes' => strlen($bytes), 'fetched_at' => now(),
        ])->save();

        return $row->refresh();
    }

    private function knowledge(Conversation $thread, string $topic, string $content): void
    {
        PropertyKnowledgeEntry::query()->create([
            'organization_id' => $this->organization->id,
            'property_id' => $thread->property_id,
            'topic' => $topic,
            'topic_key' => mb_strtolower($topic),
            'content' => $content,
            'guest_safe' => true,
            'source' => PropertyKnowledgeEntry::SOURCE_MANUAL,
        ]);
    }

    private function runReadingJobs(): int
    {
        $jobs = Queue::pushed(ReadMessageAttachment::class)->values();
        $fresh = $jobs->slice($this->readingJobsRun);
        $this->readingJobsRun = $jobs->count();

        foreach ($fresh as $job) {
            app()->call([$job, 'handle']);
        }

        return $fresh->count();
    }

    private function assertNothingReachedTheGuest(Conversation $thread): void
    {
        $this->assertSame(0, $thread->messages()->where('direction', Message::OUTBOUND)->count());
        Http::assertNothingSent();
    }

    private function png(int $width = 24): string
    {
        $image = imagecreatetruecolor($width, 16);
        imagefill($image, 0, 0, (int) imagecolorallocate($image, 90, 140, 200));
        ob_start();
        imagepng($image);

        return (string) ob_get_clean();
    }
}
