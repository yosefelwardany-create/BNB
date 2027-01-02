<?php

declare(strict_types=1);

namespace Tests\Feature\Operations\PhotoChecks;

use App\Domain\Notifications\Jobs\ConfirmPhoneAlert;
use App\Domain\Notifications\Jobs\SendPhoneAlert;
use App\Domain\Notifications\Models\Notification;
use App\Domain\Notifications\Models\NotificationPreference;
use App\Domain\Notifications\Models\PushDevice;
use App\Domain\Operations\PhotoChecks\PhotoCheckNotifications;
use App\Domain\Users\Models\User;
use Carbon\CarbonImmutable;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\Client\Factory;
use Illuminate\Http\Client\Request;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Queue;
use Illuminate\Testing\TestResponse;
use Tests\Feature\Operations\Concerns\BuildsPhotoChecks;
use Tests\TestCase;

/** The supervisor app's alerts, up to what is handed to Expo. */
class PhoneAlertsTest extends TestCase
{
    use BuildsPhotoChecks, RefreshDatabase;

    private const PHONE = 'ExponentPushToken[sams-phone]';

    protected function setUp(): void
    {
        parent::setUp();
        $this->buildPhotoChecks();
    }

    public function test_an_unchecked_arrival_reaches_the_supervisors_phone(): void
    {
        $this->addPhone($this->signIn($this->sam))->assertOk();
        $this->expoAnswers([['status' => 'ok', 'id' => 'receipt-1']]);
        Queue::fake([ConfirmPhoneAlert::class]);
        $this->stay($this->property, '2026-12-12', '2026-12-14');

        $this->travelTo(CarbonImmutable::parse('2026-12-12 13:05', 'UTC'));
        $this->artisan('photo-checks:warn-arrivals')->assertSuccessful();
        $this->artisan('photo-checks:warn-arrivals')->assertSuccessful();

        Http::assertSentCount(1);
        Http::assertSent(fn (Request $request): bool => $request->url() === 'https://exp.host/--/api/v2/push/send'
            && $request[0]['to'] === self::PHONE
            && $request[0]['title'] === 'Guest arrives at 15:00, not checked: Alfama Loft'
            && $request[0]['data'] === ['property_id' => $this->property->getKey(), 'unit_id' => null]
            && $request[0]['channelId'] === 'checks');
        Queue::assertPushed(ConfirmPhoneAlert::class, fn (ConfirmPhoneAlert $job): bool => array_keys($job->receipts) === ['receipt-1'] && $job->delay !== null);
    }

    public function test_only_what_somebody_on_site_must_do_goes_to_phones(): void
    {
        Queue::fake([SendPhoneAlert::class]);
        $notifications = $this->app->make(PhotoCheckNotifications::class);

        $notifications->needsReview($this->start());
        Queue::assertNothingPushed();

        $notifications->wanted($this->task, $this->rita);
        Queue::assertPushed(SendPhoneAlert::class);
    }

    public function test_a_notification_somebody_turned_off_stays_off_their_phone(): void
    {
        Queue::fake([SendPhoneAlert::class]);
        foreach ([$this->sam, $this->host] as $user) {
            NotificationPreference::query()->create([
                'organization_id' => $this->organization->getKey(), 'user_id' => $user->getKey(), 'notification_type' => 'photo_check.wanted', 'in_app' => false,
            ]);
        }

        $this->app->make(PhotoCheckNotifications::class)->wanted($this->task, $this->rita);
        Queue::assertNothingPushed();
    }

    public function test_signing_out_removes_the_phone_and_the_next_person_takes_it_over(): void
    {
        $sam = $this->signIn($this->sam);
        $this->addPhone($sam)->assertOk();
        $this->addPhone($sam)->assertOk();
        $this->assertSame([$this->sam->getKey()], $this->phones());

        $nora = $this->signIn($this->host);
        $this->addPhone($nora)->assertOk();
        $this->assertSame([$this->host->getKey()], $this->phones());

        $this->as($nora)->postJson('/api/v1/auth/logout')->assertOk();
        $this->assertSame([], $this->phones());
    }

    public function test_an_expired_sign_in_gets_nothing(): void
    {
        $this->addPhone($this->signIn($this->sam))->assertOk();
        $this->sam->tokens()->update(['expires_at' => now()->subMinute()]);
        $this->expoAnswers([]);

        $this->alert();
        Http::assertNothingSent();
    }

    public function test_a_phone_without_the_app_is_forgotten(): void
    {
        $gone = ['status' => 'error', 'message' => 'gone', 'details' => ['error' => 'DeviceNotRegistered']];

        $this->addPhone($this->signIn($this->sam))->assertOk();
        $this->expoAnswers([$gone]);
        $this->alert();
        $this->assertSame([], $this->phones());

        // Said later, in the receipt.
        $this->addPhone($this->signIn($this->sam))->assertOk();
        $this->expoAnswers([['status' => 'ok', 'id' => 'receipt-2']], ['receipt-2' => $gone]);
        $this->alert();
        $this->assertSame([], $this->phones());
    }

    public function test_another_failure_keeps_the_phone(): void
    {
        $this->addPhone($this->signIn($this->sam))->assertOk();
        $this->expoAnswers([['status' => 'error', 'message' => 'slow down', 'details' => ['error' => 'MessageRateExceeded']]]);
        $this->alert();
        $this->assertCount(1, $this->phones());
    }

    public function test_only_the_supervisor_app_can_add_a_phone(): void
    {
        $this->addPhone($this->signIn($this->rita))->assertForbidden();
        $this->addPhone($this->signIn($this->sam), 'https://example.com')->assertUnprocessable();
        $this->assertSame([], $this->phones());
    }

    /** Send one alert to Sam now. */
    private function alert(): void
    {
        $notification = Notification::query()->create([
            'organization_id' => $this->organization->getKey(), 'user_id' => $this->sam->getKey(), 'type' => 'photo_check.wanted', 'title' => 'Ready', 'body' => 'Go',
        ]);
        SendPhoneAlert::dispatchSync($notification->getKey(), (string) $this->organization->getKey(), ['property_id' => $this->property->getKey(), 'unit_id' => null]);
    }

    /**
     * @param  list<array<string, mixed>>  $tickets
     * @param  array<string, array<string, mixed>>  $receipts
     */
    private function expoAnswers(array $tickets, array $receipts = []): void
    {
        Http::swap(new Factory);
        Http::fake(['exp.host/--/api/v2/push/send' => Http::response(['data' => $tickets]), 'exp.host/--/api/v2/push/getReceipts' => Http::response(['data' => $receipts])]);
    }

    private function signIn(User $user): string
    {
        return $user->createToken('Habitat Supervisor (ios)')->plainTextToken;
    }

    private function as(string $signIn): static
    {
        $this->app['auth']->forgetGuards();

        return $this->withHeaders(['Authorization' => 'Bearer '.$signIn, 'X-Organization' => (string) $this->organization->getKey()]);
    }

    private function addPhone(string $signIn, string $address = self::PHONE): TestResponse
    {
        return $this->as($signIn)->putJson('/api/v1/photo-checks/device', ['token' => $address, 'platform' => 'ios']);
    }

    /** @return list<string> whose phones there are */
    private function phones(): array
    {
        return PushDevice::query()->withoutGlobalScopes()->pluck('user_id')->all();
    }
}
