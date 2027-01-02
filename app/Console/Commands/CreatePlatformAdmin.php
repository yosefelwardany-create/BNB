<?php

declare(strict_types=1);

namespace App\Console\Commands;

use App\Domain\Platform\Services\PlatformAuditLogger;
use App\Domain\Users\Models\User;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\DB;

/**
 * Creates a platform owner from the deployment's settings.
 *
 * For a platform whose operator has no shell: set PLATFORM_ADMIN_EMAIL and a
 * temporary PLATFORM_ADMIN_PASSWORD on the service, deploy, sign in, change the
 * password in the app, then delete PLATFORM_ADMIN_PASSWORD.
 *
 * The password is read from the environment only, never from an argument, so
 * it does not land in a shell history or a process list, and it is never
 * printed. An account that already exists keeps its password: it is only made
 * a platform owner, exactly as {@see GrantPlatformAdmin} would. So the settings
 * can stay in place across deploys without resetting anybody's password.
 */
class CreatePlatformAdmin extends Command
{
    protected $signature = 'platform:create-admin
        {email? : The account to create or upgrade; defaults to PLATFORM_ADMIN_EMAIL}';

    protected $description = 'Create a platform owner from PLATFORM_ADMIN_EMAIL and PLATFORM_ADMIN_PASSWORD';

    /** Long enough that a temporary password set in a dashboard is not guessable. */
    private const MINIMUM_PASSWORD_LENGTH = 12;

    public function handle(PlatformAuditLogger $audit): int
    {
        // getenv, not env(): on a cached configuration env() returns null.
        $email = mb_strtolower(trim((string) ($this->argument('email') ?: getenv('PLATFORM_ADMIN_EMAIL'))));

        if ($email === '') {
            $this->info('No PLATFORM_ADMIN_EMAIL is set. Nothing to do.');

            return self::SUCCESS;
        }

        if (filter_var($email, FILTER_VALIDATE_EMAIL) === false) {
            $this->error(sprintf('"%s" is not an email address.', $email));

            return self::FAILURE;
        }

        $user = User::query()->where('email', $email)->first();

        if ($user !== null) {
            if ($user->isPlatformAdmin()) {
                $this->info(sprintf('%s is already a platform owner. Its password was left as it is.', $email));

                return self::SUCCESS;
            }

            $user->forceFill(['is_platform_admin' => true])->save();
            $this->audit($audit, $user, 'Granted platform owner privileges to the existing account %s from the deployment settings.');
            $this->info(sprintf('%s is now a platform owner. Its password was left as it is.', $email));

            return self::SUCCESS;
        }

        $password = (string) getenv('PLATFORM_ADMIN_PASSWORD');

        if (mb_strlen($password) < self::MINIMUM_PASSWORD_LENGTH) {
            $this->error(sprintf(
                'No account exists for %s, and PLATFORM_ADMIN_PASSWORD is missing or shorter than %d characters. Nothing was created.',
                $email,
                self::MINIMUM_PASSWORD_LENGTH,
            ));

            return self::FAILURE;
        }

        [$first, $last] = $this->names($email);

        $user = DB::transaction(function () use ($email, $password, $first, $last): User {
            $user = User::query()->create([
                'first_name' => $first,
                'last_name' => $last,
                'email' => $email,
                'password' => $password,
                'status' => 'active',
            ]);

            // forceFill on purpose: the flag is guarded against every ordinary
            // write path, and this command is a sanctioned exception.
            $user->forceFill([
                'is_platform_admin' => true,
                'email_verified_at' => now(),
            ])->save();

            return $user;
        });

        $this->audit($audit, $user, 'Created the platform owner account %s from the deployment settings.');
        $this->info(sprintf(
            '%s was created as a platform owner. Sign in, change the password, then remove PLATFORM_ADMIN_PASSWORD.',
            $email,
        ));

        return self::SUCCESS;
    }

    /**
     * A name for the account: PLATFORM_ADMIN_NAME if set, else the email's
     * local part. It can be corrected on the profile page.
     *
     * @return array{0: string, 1: string}
     */
    private function names(string $email): array
    {
        $name = trim((string) getenv('PLATFORM_ADMIN_NAME'));

        if ($name === '') {
            $name = ucwords(str_replace(['.', '_', '-'], ' ', strstr($email, '@', true) ?: 'Platform'));
        }

        $parts = preg_split('/\s+/', $name, 2) ?: [$name];

        return [$parts[0], $parts[1] ?? 'Admin'];
    }

    private function audit(PlatformAuditLogger $audit, User $user, string $description): void
    {
        $audit->record(
            action: 'platform.admin_granted',
            actor: null,
            subject: $user,
            description: sprintf($description, $user->email),
            context: ['source' => 'PLATFORM_ADMIN_EMAIL'],
        );
    }
}
