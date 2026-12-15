<?php

declare(strict_types=1);

namespace App\Http\Controllers\Api\V1\Auth;

use App\Domain\Audit\Services\AuditLogger;
use App\Domain\Users\Models\Membership;
use App\Domain\Users\Support\DisplayPreferences;
use App\Http\Controllers\Controller;
use App\Http\Resources\UserResource;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Hash;
use Illuminate\Validation\Rule;
use Illuminate\Validation\Rules\Password;
use Illuminate\Validation\ValidationException;

/**
 * Your own name, email address and password.
 *
 * Deliberately outside the tenant middleware: this is about a person, not
 * about a company's data, and a platform administrator holds no membership
 * anywhere. Requiring a tenant here would leave the one account that governs
 * the platform unable to change its own password.
 *
 * Two rules do the security work, and both exist for the same reason — a
 * borrowed laptop with a live session is the realistic threat, not a stolen
 * password:
 *
 *  - **The current password is required to change the email or the password.**
 *    Without it, anyone who walks up to an unlocked screen can point the
 *    account at their own address and take it over at leisure.
 *  - **Changing the password ends every other session.** A password is changed
 *    because it may be known; leaving the sessions it protected alive makes the
 *    change ceremonial.
 */
class ProfileController extends Controller
{
    public function __construct(private readonly AuditLogger $audit) {}

    /**
     * Update your own name, contact details, and email address.
     */
    public function update(Request $request): JsonResponse
    {
        $user = $this->currentUser();

        $data = $request->validate([
            'first_name' => ['sometimes', 'string', 'max:80'],
            'last_name' => ['sometimes', 'nullable', 'string', 'max:80'],
            'phone' => ['sometimes', 'nullable', 'string', 'max:40'],
            'timezone' => ['sometimes', 'string', 'timezone'],
            'locale' => ['sometimes', 'string', 'max:10'],
            'display' => ['sometimes', 'array'],
            'display.date_style' => ['sometimes', Rule::in(DisplayPreferences::DATE_STYLES)],
            'display.clock' => ['sometimes', Rule::in(DisplayPreferences::CLOCKS)],
            // The whole list, in order, each time: the sidebar sends what it
            // shows. Sidebar pages only; a repeat is kept once.
            'display.pinned_nav' => ['sometimes', 'array', 'max:'.DisplayPreferences::MAX_PINNED],
            'display.pinned_nav.*' => ['string', Rule::in(DisplayPreferences::NAV_PATHS)],
            // Only the labels just put away; they are added to the stored
            // ones, never replacing them.
            'display.seen_features' => ['sometimes', 'array', 'max:50'],
            'display.seen_features.*' => ['string', 'regex:'.DisplayPreferences::FEATURE_KEY],
            'display.temperature_unit' => ['sometimes', Rule::in(DisplayPreferences::TEMPERATURE_UNITS)],
            'display.background_animation' => ['sometimes', 'boolean'],
            'display.inbox_hide_held_replies' => ['sometimes', 'boolean'],
            // The whole choice each time; an empty list is the essentials alone.
            'display.inbox_header_details' => ['sometimes', 'array', 'max:'.count(DisplayPreferences::INBOX_HEADER_DETAILS)],
            'display.inbox_header_details.*' => ['string', Rule::in(DisplayPreferences::INBOX_HEADER_DETAILS)],
            'email' => ['sometimes', 'email', 'max:255'],
            // Checked below rather than with `required_with`, so the failure
            // names the password rather than the email.
            'current_password' => ['sometimes', 'string'],
        ]);

        $changingEmail = isset($data['email'])
            && strtolower($data['email']) !== strtolower((string) $user->email);

        if ($changingEmail) {
            $this->assertCurrentPassword($request, $user->password);

            // Uniqueness is checked here rather than by a `unique` rule so the
            // message is the same whether the address is taken or not — a rule
            // that says "already taken" turns this endpoint into a way to
            // discover who holds an account.
            $taken = $user->newQuery()
                ->whereRaw('lower(email) = ?', [strtolower($data['email'])])
                ->whereKeyNot($user->getKey())
                ->exists();

            if ($taken) {
                throw ValidationException::withMessages([
                    'email' => __('That email address cannot be used.'),
                ]);
            }
        }

        $previousEmail = $user->email;

        $user->fill(collect($data)->except('current_password', 'email', 'display')->all());

        if ($changingEmail) {
            $user->email = $data['email'];

            // A new address has not been proven to belong to them. Verification
            // is not a gate on signing in here, so this records the truth
            // rather than locking anybody out.
            $user->email_verified_at = null;
        }

        DB::transaction(function () use ($user, $data): void {
            if (isset($data['display'])) {
                // Merged over what is stored, so choosing a clock keeps the date
                // style chosen before, and pinning a page keeps both. Read again
                // under a lock: the sidebar saving a pin and a "New" label being
                // put away can arrive together, and each must build on the other.
                $stored = $user->newQuery()->whereKey($user->getKey())->lockForUpdate()->first(['id', 'display_preferences']);
                $current = DisplayPreferences::resolve($stored?->display_preferences);
                $display = $data['display'];

                if (array_key_exists('seen_features', $display)) {
                    $display['seen_features'] = DisplayPreferences::seen($current['seen_features'], $display['seen_features']);
                }

                // Stored as a real true or false, whichever of the forms the
                // validator accepts ("1", 0, true) arrived.
                if (array_key_exists('background_animation', $display)) {
                    $display['background_animation'] = filter_var($display['background_animation'], FILTER_VALIDATE_BOOLEAN);
                }

                if (array_key_exists('inbox_hide_held_replies', $display)) {
                    $display['inbox_hide_held_replies'] = filter_var($display['inbox_hide_held_replies'], FILTER_VALIDATE_BOOLEAN);
                }

                $user->display_preferences = DisplayPreferences::resolve(array_merge($current, $display));
            }

            $user->save();
        });

        if ($changingEmail) {
            // Recorded in every account the person belongs to. This route runs
            // with no account selected, so without naming them the change was
            // never recorded anywhere; a person's address is a fact about each
            // company they hold a seat in.
            $organizationIds = Membership::query()
                ->withoutGlobalScope('organization')
                ->where('user_id', $user->getKey())
                ->pluck('organization_id')
                ->unique();

            foreach ($organizationIds as $organizationId) {
                $this->audit->record(
                    action: 'user.email_changed',
                    subject: $user,
                    oldValues: ['email' => $previousEmail],
                    newValues: ['email' => $user->email],
                    description: sprintf('Email changed from %s to %s.', $previousEmail, $user->email),
                    organizationId: (string) $organizationId,
                );
            }
        }

        return response()->json(['data' => (new UserResource($user->fresh()))->toArray($request)]);
    }

    /**
     * Change your own password.
     */
    public function changePassword(Request $request): JsonResponse
    {
        $user = $this->currentUser();

        $data = $request->validate([
            'current_password' => ['required', 'string'],
            // The same rules registration applies. A password somebody chooses
            // from a settings screen protects exactly as much as the one they
            // chose at sign-up, so holding a lower bar here would be a hole in
            // the shape of convenience.
            'password' => ['required', 'confirmed', Password::min(12)->letters()->numbers()->uncompromised()],
        ]);

        $this->assertCurrentPassword($request, $user->password);

        if (Hash::check($data['password'], (string) $user->password)) {
            throw ValidationException::withMessages([
                'password' => __('Choose a password you have not used here before.'),
            ]);
        }

        $user->forceFill(['password' => $data['password']])->save();

        // Every other session ends. A password is changed because it might be
        // known, and leaving the sessions it protected alive would make the
        // change ceremonial. The token in hand survives, so the person doing
        // this is not signed out of the screen they are looking at.
        $current = $request->user()?->currentAccessToken();

        $user->tokens()
            ->when($current !== null, fn ($query) => $query->whereKeyNot($current->getKey()))
            ->delete();

        $this->audit->record(
            action: 'user.password_changed',
            subject: $user,
            description: 'Password changed. Other sessions were ended.',
        );

        return response()->json([
            'data' => (new UserResource($user->fresh()))->toArray($request),
            'meta' => [
                'other_sessions_ended' => true,
                'message' => 'Your password was changed and every other session was signed out.',
            ],
        ]);
    }

    /**
     * Refuse unless the caller proves they know the current password.
     */
    private function assertCurrentPassword(Request $request, ?string $hashed): void
    {
        $supplied = (string) $request->input('current_password', '');

        if ($supplied === '' || ! Hash::check($supplied, (string) $hashed)) {
            throw ValidationException::withMessages([
                'current_password' => __('That is not your current password.'),
            ]);
        }
    }
}
