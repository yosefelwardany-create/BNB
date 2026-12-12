<?php

declare(strict_types=1);

namespace Tests\Feature\Reservations;

use App\Domain\Listings\Models\Listing;
use App\Domain\Messaging\Models\Message;
use App\Domain\Messaging\Models\MessageAttachment;
use App\Domain\Messaging\Services\ConversationService;
use App\Domain\Messaging\Support\AttachmentStorage;
use App\Domain\Organization\Models\Organization;
use App\Domain\Properties\Models\Property;
use App\Domain\Reservations\DataObjects\ReservationRequest;
use App\Domain\Reservations\Enums\ReservationStatus;
use App\Domain\Reservations\Models\Reservation;
use App\Domain\Reservations\Models\ReservationFeeClaim;
use App\Domain\Reservations\Models\ReservationFeeClaimEvidence;
use App\Domain\Reservations\Services\ReservationService;
use App\Domain\Users\Models\User;
use App\Domain\Users\Support\RoleRegistry;
use App\Http\Controllers\Api\V1\Reservations\ReservationFeeClaimController;
use Carbon\CarbonImmutable;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Storage;
use Illuminate\Testing\TestResponse;
use Tests\TestCase;

/**
 * "Fees & claims" on a booking: a paid late checkout, an extra guest, a pet,
 * a damage claim — each with its amount in one of the account's currencies,
 * its photos, and whether it was paid or waived.
 *
 * Tracking only: nothing here charges a guest or files anything on a channel.
 * Every change is audited, and a member kept to other properties neither
 * sees nor changes a booking's claims.
 */
class FeeClaimsTest extends TestCase
{
    use RefreshDatabase;

    private Organization $organization;

    private User $admin;

    private Property $property;

    private Reservation $reservation;

    protected function setUp(): void
    {
        parent::setUp();

        CarbonImmutable::setTestNow(CarbonImmutable::parse('2026-12-09 14:20:00', 'UTC'));
        Storage::fake(AttachmentStorage::DISK);

        $this->organization = $this->createOrganization(['base_currency' => 'CAD']);
        $this->admin = $this->createUser($this->organization, [RoleRegistry::ORGANIZATION_ADMIN]);
        $this->property = Property::factory()->active()->create([
            'organization_id' => $this->organization->getKey(),
            'name' => 'Lake House',
            'currency' => 'CAD',
            'timezone' => 'America/Toronto',
        ]);
        $this->reservation = $this->book($this->property);
    }

    protected function tearDown(): void
    {
        CarbonImmutable::setTestNow();

        parent::tearDown();
    }

    public function test_a_fee_is_recorded_in_the_bookings_currency_and_listed_with_totals_per_currency(): void
    {
        $this->asAdmin()->postJson($this->url(), [
            'kind' => 'late_checkout',
            'description' => 'Checkout at 14:00 instead of 11:00',
            'amount' => 4000,
        ])
            ->assertCreated()
            ->assertJsonPath('data.kind', 'late_checkout')
            ->assertJsonPath('data.kind_label', 'Late checkout')
            ->assertJsonPath('data.amount.amount', 4000)
            ->assertJsonPath('data.amount.currency', 'CAD')
            ->assertJsonPath('data.status', 'pending');

        $this->asAdmin()->postJson($this->url(), [
            'kind' => 'pet',
            'description' => 'One dog',
            'amount' => 2500,
            'currency' => 'usd',
        ])->assertCreated()->assertJsonPath('data.amount.currency', 'USD');

        $this->asAdmin()->postJson($this->url(), [
            'kind' => 'extra_guest',
            'description' => 'A fifth guest for two nights',
            'amount' => 3000,
        ])->assertCreated();

        $response = $this->asAdmin()->getJson($this->url())
            ->assertOk()
            ->assertJsonCount(3, 'data')
            ->assertJsonPath('meta.currencies.0', 'CAD')
            ->assertJsonPath('meta.kinds.damage', 'Damage claim')
            ->assertJsonPath('meta.channel.resolution_center_url', ReservationFeeClaimController::AIRBNB_RESOLUTION_CENTER)
            ->assertJsonPath('meta.channel.is_airbnb', false);

        // Never summed across currencies.
        $totals = collect($response->json('meta.totals'))->keyBy('currency');
        $this->assertSame(['CAD', 'USD'], $totals->keys()->all());
        $this->assertSame(7000, $totals['CAD']['pending']['amount']);
        $this->assertSame(2500, $totals['USD']['pending']['amount']);

        $this->assertDatabaseHas('audit_logs', [
            'organization_id' => $this->organization->getKey(),
            'action' => 'reservation.fee_claim.created',
        ]);
        $this->assertSame(3, ReservationFeeClaim::query()->count());
    }

    public function test_a_currency_not_on_the_accounts_list_is_refused_until_it_is_added(): void
    {
        $this->asAdmin()->postJson($this->url(), [
            'kind' => 'damage',
            'description' => 'Broken lamp',
            'amount' => 8000,
            'currency' => 'EUR',
        ])
            ->assertUnprocessable()
            ->assertJsonValidationErrors(['currency' => 'EUR is not one of your currencies']);

        $this->asAdmin()->postJson('/api/v1/currencies', ['code' => 'EUR', 'name' => 'Euro', 'symbol' => '€'])->assertCreated();

        $this->asAdmin()->postJson($this->url(), [
            'kind' => 'damage',
            'description' => 'Broken lamp',
            'amount' => 8000,
            'currency' => 'EUR',
        ])->assertCreated()->assertJsonPath('data.amount.currency', 'EUR');
    }

    public function test_the_amount_and_kind_are_checked(): void
    {
        $this->asAdmin()->postJson($this->url(), [
            'kind' => 'parking_ticket',
            'description' => 'Ticket',
            'amount' => -100,
        ])->assertUnprocessable()->assertJsonValidationErrors(['kind', 'amount']);
    }

    public function test_a_pending_claim_is_edited_and_a_paid_one_keeps_its_amount_until_reopened(): void
    {
        $claim = $this->claim(['kind' => 'damage', 'amount' => 12000, 'description' => 'Stained rug']);

        $this->asAdmin()->patchJson($this->url($claim), ['amount' => 9000, 'notes' => 'Cleaner quote attached'])
            ->assertOk()
            ->assertJsonPath('data.amount.amount', 9000)
            ->assertJsonPath('data.notes', 'Cleaner quote attached');

        $this->assertDatabaseHas('audit_logs', ['action' => 'reservation.fee_claim.updated', 'auditable_id' => $claim->getKey()]);

        $this->settle($claim, ['status' => 'paid'])->assertOk()->assertJsonPath('data.status', 'paid');

        $this->asAdmin()->patchJson($this->url($claim), ['amount' => 5000])
            ->assertUnprocessable()
            ->assertJsonValidationErrors(['amount']);

        // The words can still be put right.
        $this->asAdmin()->patchJson($this->url($claim), ['description' => 'Stained rug in the bedroom'])->assertOk();
    }

    public function test_marking_paid_waiving_and_reopening_are_confirmed_audited_and_kept_in_order(): void
    {
        $claim = $this->claim();

        // A person confirms each change.
        $this->asAdmin()->postJson($this->url($claim).'/status', ['status' => 'paid'])
            ->assertUnprocessable()
            ->assertJsonValidationErrors(['confirm']);

        $this->settle($claim, ['status' => 'paid'])
            ->assertOk()
            ->assertJsonPath('data.status', 'paid')
            ->assertJsonPath('data.paid_at', CarbonImmutable::now()->toIso8601String())
            ->assertJsonPath('data.status_changed_by', $this->admin->fullName());

        // Paid is never turned into waived in one step.
        $this->settle($claim, ['status' => 'waived', 'waived_reason' => 'Goodwill'])
            ->assertUnprocessable()
            ->assertJsonValidationErrors(['status' => 'Reopen it first']);

        $this->settle($claim, ['status' => 'pending'])->assertOk()->assertJsonPath('data.paid_at', null);

        // Waiving says why.
        $this->settle($claim, ['status' => 'waived'])
            ->assertUnprocessable()
            ->assertJsonValidationErrors(['waived_reason']);

        $this->settle($claim, ['status' => 'waived', 'waived_reason' => 'Repeat guest, goodwill'])
            ->assertOk()
            ->assertJsonPath('data.status', 'waived')
            ->assertJsonPath('data.waived_reason', 'Repeat guest, goodwill');

        $this->settle($claim, ['status' => 'waived', 'waived_reason' => 'Again'])
            ->assertUnprocessable()
            ->assertJsonValidationErrors(['status']);

        foreach (['paid', 'reopened', 'waived'] as $action) {
            $this->assertDatabaseHas('audit_logs', [
                'organization_id' => $this->organization->getKey(),
                'action' => 'reservation.fee_claim.'.$action,
                'auditable_id' => $claim->getKey(),
            ]);
        }

        $totals = $this->asAdmin()->getJson($this->url())->assertOk()->json('meta.totals.0');
        $this->assertSame(0, $totals['pending']['amount']);
        $this->assertSame(4000, $totals['waived']['amount']);
    }

    public function test_a_photo_is_uploaded_shown_only_through_the_booking_and_removed(): void
    {
        $claim = $this->claim(['kind' => 'damage', 'description' => 'Chipped table', 'amount' => 15000]);

        $evidence = $this->asAdmin()->post($this->url($claim).'/evidence', [
            'file' => UploadedFile::fake()->image('table.jpg', 640, 480),
        ], ['Accept' => 'application/json'])
            ->assertCreated()
            ->assertJsonCount(1, 'data.evidence')
            ->assertJsonPath('data.evidence.0.kind', 'image')
            ->assertJsonPath('data.evidence.0.source', 'upload')
            ->assertJsonPath('data.evidence.0.mime_type', 'image/jpeg')
            ->json('data.evidence.0');

        // No storage key leaves the server.
        $this->assertArrayNotHasKey('path', $evidence);

        $row = ReservationFeeClaimEvidence::query()->findOrFail($evidence['id']);
        Storage::disk(AttachmentStorage::DISK)->assertExists((string) $row->path);
        $this->assertStringStartsWith('organizations/'.$this->organization->getKey().'/reservations/', (string) $row->path);

        $shown = $this->asAdmin()->get('/api/v1/'.$evidence['href'])->assertOk();
        $this->assertSame('image/jpeg', $shown->headers->get('Content-Type'));
        $this->assertSame('nosniff', $shown->headers->get('X-Content-Type-Options'));
        $this->asAdmin()->get('/api/v1/'.$evidence['thumbnail_href'])->assertOk();

        $this->assertDatabaseHas('audit_logs', ['action' => 'reservation.fee_claim.evidence_added', 'auditable_id' => $claim->getKey()]);

        // The server's own disk is replaced at a deploy: the screen says so.
        $this->asAdmin()->getJson($this->url())
            ->assertOk()
            ->assertJsonPath('meta.storage.durable', false)
            ->assertJsonPath('meta.storage.notice', AttachmentStorage::notice());

        $this->asAdmin()->deleteJson($this->url($claim).'/evidence/'.$evidence['id'])->assertNoContent();
        Storage::disk(AttachmentStorage::DISK)->assertMissing((string) $row->path);
        $this->assertDatabaseHas('audit_logs', ['action' => 'reservation.fee_claim.evidence_removed', 'auditable_id' => $claim->getKey()]);
    }

    public function test_only_photos_and_pdfs_are_taken_and_nothing_is_kept_when_storage_is_misconfigured(): void
    {
        $claim = $this->claim();

        $this->asAdmin()->post($this->url($claim).'/evidence', [
            'file' => UploadedFile::fake()->createWithContent('notes.txt', 'Plain words'),
        ], ['Accept' => 'application/json'])
            ->assertUnprocessable()
            ->assertJsonValidationErrors(['file']);

        $this->asAdmin()->post($this->url($claim).'/evidence', [
            'file' => UploadedFile::fake()->createWithContent('quote.pdf', "%PDF-1.4\n1 0 obj<<>>endobj\ntrailer<<>>\n%%EOF"),
        ], ['Accept' => 'application/json'])
            ->assertCreated()
            ->assertJsonPath('data.evidence.0.kind', 'file')
            ->assertJsonPath('data.evidence.0.thumbnail_href', null);

        config(['filesystems.disks.attachments' => ['driver' => 's3', 'bucket' => '']]);

        $this->asAdmin()->post($this->url($claim).'/evidence', [
            'file' => UploadedFile::fake()->image('dent.png'),
        ], ['Accept' => 'application/json'])
            ->assertStatus(503)
            ->assertJsonPath('message', AttachmentStorage::problem());

        $this->asAdmin()->getJson($this->url())
            ->assertOk()
            ->assertJsonPath('meta.storage.durable', true)
            ->assertJsonPath('meta.storage.problem', AttachmentStorage::problem());

        $this->assertSame(1, ReservationFeeClaimEvidence::query()->count());
    }

    public function test_a_photo_from_the_guest_thread_is_attached_without_a_copy(): void
    {
        $claim = $this->claim(['kind' => 'damage', 'description' => 'Cracked mirror', 'amount' => 9000]);
        $attachment = $this->threadPhoto($this->reservation);

        $this->asAdmin()->getJson($this->url())
            ->assertOk()
            ->assertJsonPath('meta.thread_files.0.id', $attachment->getKey());

        $evidence = $this->asAdmin()->postJson($this->url($claim).'/evidence', ['message_attachment_id' => $attachment->getKey()])
            ->assertCreated()
            ->assertJsonPath('data.evidence.0.source', 'thread')
            ->assertJsonPath('data.evidence.0.kind', 'image')
            ->json('data.evidence.0');

        $this->assertNull(ReservationFeeClaimEvidence::query()->findOrFail($evidence['id'])->path);
        $this->assertCount(1, Storage::disk(AttachmentStorage::DISK)->allFiles());

        $this->asAdmin()->get('/api/v1/'.$evidence['href'])->assertOk();

        // Once is enough.
        $this->asAdmin()->postJson($this->url($claim).'/evidence', ['message_attachment_id' => $attachment->getKey()])
            ->assertUnprocessable()
            ->assertJsonValidationErrors(['message_attachment_id']);

        // A file from another booking's thread is not this booking's evidence.
        $other = $this->threadPhoto($this->book($this->property, '2027-01-10'));
        $this->asAdmin()->postJson($this->url($claim).'/evidence', ['message_attachment_id' => $other->getKey()])
            ->assertUnprocessable()
            ->assertJsonValidationErrors(['message_attachment_id']);

        // Removing it from the claim leaves it in the thread.
        $this->asAdmin()->deleteJson($this->url($claim).'/evidence/'.$evidence['id'])->assertNoContent();
        $this->assertNotNull($attachment->fresh());
        Storage::disk(AttachmentStorage::DISK)->assertExists((string) $attachment->path);
    }

    public function test_viewing_needs_the_booking_and_changing_needs_reservations_update(): void
    {
        $claim = $this->claim();

        // Read Only and Accountant see the claims but change nothing.
        foreach ([RoleRegistry::READ_ONLY, RoleRegistry::ACCOUNTANT] as $role) {
            $viewer = $this->createUser($this->organization, [$role]);
            $this->actingAsUser($viewer, $this->organization)->getJson($this->url())->assertOk()->assertJsonCount(1, 'data');
            $this->actingAsUser($viewer, $this->organization)
                ->postJson($this->url(), ['kind' => 'pet', 'description' => 'Cat', 'amount' => 1000])
                ->assertForbidden();
            $this->actingAsUser($viewer, $this->organization)
                ->postJson($this->url($claim).'/status', ['status' => 'paid', 'confirm' => true])
                ->assertForbidden();
        }

        // The Accountant may not read the thread, so is offered no thread files.
        $accountant = $this->createUser($this->organization, [RoleRegistry::ACCOUNTANT]);
        $this->actingAsUser($accountant, $this->organization)->getJson($this->url())->assertOk()->assertJsonPath('meta.thread_files', null);

        // A cleaner has no business with a booking's money.
        $cleaner = $this->createUser($this->organization, [RoleRegistry::CLEANER]);
        $this->actingAsUser($cleaner, $this->organization)->getJson($this->url())->assertForbidden();

        // A reservations agent records and settles them.
        $agent = $this->createUser($this->organization, [RoleRegistry::RESERVATIONS_AGENT]);
        $this->actingAsUser($agent, $this->organization)
            ->postJson($this->url($claim).'/status', ['status' => 'paid', 'confirm' => true])
            ->assertOk();
    }

    public function test_a_member_kept_to_other_properties_neither_sees_nor_changes_the_claims(): void
    {
        $claim = $this->claim();
        $elsewhere = Property::factory()->active()->create(['organization_id' => $this->organization->getKey(), 'currency' => 'CAD']);
        $theirs = $this->book($elsewhere);

        $manager = $this->createUser($this->organization, [RoleRegistry::PROPERTY_MANAGER]);
        $membership = $manager->membershipFor($this->organization);
        $membership->forceFill(['restricted_to_properties' => true])->save();
        $membership->properties()->attach($elsewhere->getKey());

        $this->actingAsUser($manager, $this->organization)->getJson($this->url())->assertForbidden();
        $this->actingAsUser($manager, $this->organization)
            ->patchJson($this->url($claim), ['amount' => 1])
            ->assertForbidden();
        $this->actingAsUser($manager, $this->organization)
            ->postJson($this->url($claim).'/status', ['status' => 'waived', 'waived_reason' => 'x', 'confirm' => true])
            ->assertForbidden();

        // Their own property's booking is theirs to track.
        $this->actingAsUser($manager, $this->organization)
            ->postJson('/api/v1/reservations/'.$theirs->getKey().'/fee-claims', ['kind' => 'pet', 'description' => 'Dog', 'amount' => 2000])
            ->assertCreated();

        // A claim is only reached through its own booking.
        $this->asAdmin()->patchJson('/api/v1/reservations/'.$theirs->getKey().'/fee-claims/'.$claim->getKey(), ['amount' => 1])
            ->assertNotFound();

        $this->assertSame(4000, (int) $claim->fresh()->amount);
    }

    public function test_another_accounts_claims_are_not_reachable(): void
    {
        $claim = $this->claim();
        $stranger = $this->createOrganization(['base_currency' => 'CAD']);
        $admin = $this->createUser($stranger, [RoleRegistry::ORGANIZATION_ADMIN]);

        $this->actingAsUser($admin, $stranger)->getJson($this->url())->assertNotFound();
        $this->actingAsUser($admin, $stranger)->patchJson($this->url($claim), ['amount' => 1])->assertNotFound();
    }

    // ------------------------------------------------------------------

    private function asAdmin(): static
    {
        return $this->actingAsUser($this->admin, $this->organization);
    }

    private function url(?ReservationFeeClaim $claim = null): string
    {
        $base = '/api/v1/reservations/'.$this->reservation->getKey().'/fee-claims';

        return $claim === null ? $base : $base.'/'.$claim->getKey();
    }

    /**
     * @param  array<string, mixed>  $data
     */
    private function claim(array $data = []): ReservationFeeClaim
    {
        $id = $this->asAdmin()->postJson($this->url(), $data + [
            'kind' => 'late_checkout',
            'description' => 'Checkout at 13:00',
            'amount' => 4000,
        ])->assertCreated()->json('data.id');

        return ReservationFeeClaim::query()->findOrFail($id);
    }

    /**
     * @param  array<string, mixed>  $data
     */
    private function settle(ReservationFeeClaim $claim, array $data): TestResponse
    {
        return $this->asAdmin()->postJson($this->url($claim).'/status', $data + ['confirm' => true]);
    }

    private function book(Property $property, string $checkIn = '2026-12-20'): Reservation
    {
        $listing = Listing::factory()->published()->create([
            'organization_id' => $this->organization->getKey(),
            'property_id' => $property->getKey(),
            'currency' => 'CAD',
            'minimum_nights' => 1,
        ]);

        $start = CarbonImmutable::parse($checkIn);

        return $this->app->make(ReservationService::class)->create(new ReservationRequest(
            listing: $listing,
            checkIn: $start,
            checkOut: $start->addDays(3),
            adults: 2,
            status: ReservationStatus::Confirmed,
            guestAttributes: ['first_name' => 'Ana', 'last_name' => 'Example', 'email' => 'ana-'.uniqid().'@example.test'],
            bookedAt: CarbonImmutable::now()->subDays(30),
        ))->fresh();
    }

    private function threadPhoto(Reservation $reservation): MessageAttachment
    {
        $conversation = $this->app->make(ConversationService::class)->forReservation($reservation);

        $message = Message::query()->create([
            'organization_id' => $this->organization->getKey(),
            'conversation_id' => $conversation->getKey(),
            'direction' => Message::INBOUND,
            'author_type' => 'guest',
            'body' => 'Sorry about this.',
            'channel' => 'direct',
            'transport' => 'channel',
            'sent_at' => CarbonImmutable::now()->subHour(),
        ]);

        $path = AttachmentStorage::newPath($this->organization->getKey(), $conversation->getKey());
        $photo = UploadedFile::fake()->image('mirror.jpg');
        Storage::disk(AttachmentStorage::DISK)->putFileAs(dirname($path), $photo, basename($path));

        return MessageAttachment::query()->create([
            'organization_id' => $this->organization->getKey(),
            'conversation_id' => $conversation->getKey(),
            'message_id' => $message->getKey(),
            'source' => MessageAttachment::SOURCE_UPLOAD,
            'kind' => MessageAttachment::KIND_IMAGE,
            'name' => 'mirror.jpg',
            'mime_type' => 'image/jpeg',
            'size_bytes' => 1000,
            'disk' => AttachmentStorage::DISK,
            'path' => $path,
        ]);
    }
}
