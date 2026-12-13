<?php

declare(strict_types=1);

namespace App\Http\Controllers\Api\V1\Operations;

use App\Domain\Accounting\Services\AccountCurrencies;
use App\Domain\Operations\Models\CleanerProfile;
use App\Domain\Operations\Services\CleanerAccounts;
use App\Domain\Operations\Services\CleanerAssignments;
use App\Domain\Operations\Services\CleanerDirectory;
use App\Domain\Properties\Models\Property;
use App\Domain\Users\Services\AccessControl;
use App\Domain\Users\Support\RoleRegistry;
use App\Http\Controllers\Controller;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Validation\Rule;
use Illuminate\Validation\Rules\Password;

/**
 * A host's cleaners (`/api/v1/operations/cleaners`).
 *
 * The routes say which team permission each action needs; the rules on what
 * may be given and to whom are {@see CleanerAccounts}' and, beneath it, the
 * team's own. Only cleaners are ever created or changed here.
 *
 * A cleaner is addressed by their user id once they have joined, and by the
 * invitation's id while they have only been invited.
 */
class CleanerController extends Controller
{
    public function __construct(
        private readonly CleanerAccounts $accounts,
        private readonly CleanerDirectory $directory,
        private readonly AccessControl $access,
    ) {}

    public function index(AccountCurrencies $currencies): JsonResponse
    {
        $organization = $this->organization();
        $user = $this->currentUser();

        return response()->json([
            'data' => array_map(fn (array $row): array => $this->withinScope($row), $this->accounts->list($organization)),
            'meta' => [
                'currencies' => $currencies->relevantCodes($organization),
                'default_currency' => $organization->base_currency,
                'pay_rate_units' => CleanerProfile::UNITS,
                'can' => [
                    'create' => $this->access->allows($user, 'users.invite'),
                    'update' => $this->access->allows($user, 'users.update'),
                    'deactivate' => $this->access->allows($user, 'users.deactivate'),
                    'assign' => $this->access->allows($user, 'tasks.assign'),
                ],
            ],
        ]);
    }

    /**
     * The cleaner picker every turnover screen reads: active cleaners, the
     * property's primary first, then its backups, then the rest by name.
     */
    public function options(Request $request): JsonResponse
    {
        $data = $request->validate([
            'property_id' => ['sometimes', 'nullable', 'string', 'max:40'],
        ]);

        $propertyId = $data['property_id'] ?? null;

        if ($propertyId !== null) {
            $visible = Property::query()
                ->whereKey($propertyId)
                ->visibleTo($this->access->restrictedPropertyIds($this->currentUser()))
                ->exists();

            abort_unless($visible, 404);
        }

        return response()->json(['data' => $this->directory->options($this->organization(), $propertyId)]);
    }

    public function store(Request $request, AccountCurrencies $currencies): JsonResponse
    {
        $data = $request->validate($this->rules($currencies, creating: true), $this->messages());

        $result = $this->accounts->create($this->organization(), $data, $this->currentUser());
        $cleaner = $this->withinScope($result['cleaner']);

        return response()->json([
            'message' => $result['accept_url'] === null
                ? sprintf('%s can sign in now with the password you set.', $cleaner['name'] ?? 'They')
                : sprintf('Invitation ready for %s. Send them the link.', $cleaner['email'] ?? 'them'),
            'data' => $cleaner,
            // Shown once, to whoever added them: email may not reach them, and
            // only the link's hash is kept.
            'meta' => ['accept_url' => $result['accept_url']],
        ], 201);
    }

    public function update(Request $request, AccountCurrencies $currencies, string $cleaner): JsonResponse
    {
        $data = $request->validate($this->rules($currencies, creating: false), $this->messages());

        $row = $this->accounts->update($this->organization(), $cleaner, $data, $this->currentUser());

        return response()->json(['message' => 'Saved.', 'data' => $this->withinScope($row)]);
    }

    public function deactivate(string $cleaner): JsonResponse
    {
        $result = $this->accounts->setActive($this->organization(), $cleaner, false, $this->currentUser());
        $handed = $result['moved'] + $result['unassigned'];

        return response()->json([
            'message' => $handed === 0
                ? 'Switched off. They can no longer sign in, and get no new turnovers.'
                : 'Switched off. '.CleanerAssignments::handOverSummary($result['moved'], $result['unassigned']),
            'data' => $this->withinScope($result['cleaner']),
            'meta' => ['moved' => $result['moved'], 'unassigned' => $result['unassigned']],
        ]);
    }

    public function reactivate(string $cleaner): JsonResponse
    {
        $result = $this->accounts->setActive($this->organization(), $cleaner, true, $this->currentUser());

        return response()->json([
            'message' => 'Switched back on. New turnovers at their properties go to them again.',
            'data' => $this->withinScope($result['cleaner']),
        ]);
    }

    /** A fresh invitation link; the previous one stops working. */
    public function renewInvitation(string $cleaner): JsonResponse
    {
        $result = $this->accounts->renewInvitation($this->organization(), $cleaner, $this->currentUser());

        return response()->json([
            'message' => 'New invitation link ready. The old link no longer works.',
            'data' => $this->withinScope($result['cleaner']),
            'meta' => ['accept_url' => $result['accept_url']],
        ]);
    }

    public function withdraw(string $cleaner): JsonResponse
    {
        $this->accounts->withdraw($this->organization(), $cleaner);

        return response()->json(['message' => 'Invitation withdrawn.']);
    }

    // ------------------------------------------------------------------

    /**
     * @return array<string, mixed>
     */
    private function rules(AccountCurrencies $currencies, bool $creating): array
    {
        $required = $creating ? 'required' : 'sometimes';

        return [
            'first_name' => [$required, 'string', 'max:80'],
            'last_name' => ['sometimes', 'nullable', 'string', 'max:80'],
            // The sign-in. Set once; the cleaner changes it themselves.
            'email' => $creating ? ['required', 'email', 'max:190'] : ['prohibited'],
            'phone' => ['sometimes', 'nullable', 'string', 'max:40'],
            'notes' => ['sometimes', 'nullable', 'string', 'max:2000'],

            'pay_rate' => ['sometimes', 'nullable', 'array'],
            'pay_rate.amount' => ['nullable', 'regex:/^\d{1,7}(\.\d{1,4})?$/'],
            'pay_rate.currency' => ['nullable', 'required_with:pay_rate.amount', 'string', 'size:3',
                Rule::in($currencies->relevantCodes($this->organization()))],
            'pay_rate.unit' => ['nullable', 'required_with:pay_rate.amount', Rule::in(CleanerProfile::UNITS)],

            'properties' => ['sometimes', 'array', 'max:200'],
            'properties.*.property_id' => ['required', 'string', 'max:40', 'distinct'],
            'properties.*.rank' => ['required', Rule::in([CleanerDirectory::PRIMARY, CleanerDirectory::BACKUP])],

            'access' => $creating ? ['sometimes', Rule::in([CleanerAccounts::BY_INVITATION, CleanerAccounts::BY_PASSWORD])] : ['prohibited'],
            // Never echoed back, never logged: the audit trail says who set it.
            'password' => $creating
                ? ['nullable', 'required_if:access,'.CleanerAccounts::BY_PASSWORD, 'string', 'max:200', Password::min(10)]
                : ['prohibited'],

            // This screen adds cleaners and nothing else.
            'role' => ['sometimes', Rule::in([RoleRegistry::CLEANER])],
            'role_ids' => ['prohibited'],
            'roles' => ['prohibited'],
            'allow' => ['prohibited'],
            'deny' => ['prohibited'],
        ];
    }

    /**
     * @return array<string, string>
     */
    private function messages(): array
    {
        $onlyCleaners = 'Only cleaner accounts are added here. Invite anyone else from Team.';

        return [
            'role.in' => $onlyCleaners,
            'role_ids.prohibited' => $onlyCleaners,
            'roles.prohibited' => $onlyCleaners,
            'allow.prohibited' => 'A cleaner gets the cleaner role and nothing more. Give extra access from Team.',
            'deny.prohibited' => 'A cleaner gets the cleaner role and nothing more. Change access from Team.',
            'email.prohibited' => 'Their email is how they sign in, so they change it themselves.',
            'password.prohibited' => 'Passwords are only set when the login is created.',
            'password.required_if' => 'Set a password of at least 10 characters, or send an invitation link instead.',
            'pay_rate.amount.regex' => 'Enter the rate as a number, like 15 or 15.50.',
            'pay_rate.currency.in' => 'Choose one of this account’s currencies.',
        ];
    }

    /**
     * A host limited to some properties sees only those among a cleaner's.
     *
     * @param  array<string, mixed>  $row
     * @return array<string, mixed>
     */
    private function withinScope(array $row): array
    {
        $allowed = $this->access->restrictedPropertyIds($this->currentUser());

        if ($allowed === null || ! isset($row['properties'])) {
            return $row;
        }

        $row['properties'] = array_values(array_filter(
            $row['properties'],
            fn (array $property): bool => in_array($property['id'], $allowed, true),
        ));

        return $row;
    }
}
