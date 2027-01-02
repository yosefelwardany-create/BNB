<?php

declare(strict_types=1);

namespace App\Domain\Home\Services;

use App\Domain\Users\Models\User;
use App\Domain\Users\Services\AccessControl;

/**
 * Who has a Home, and how it is rolled out.
 *
 * `HABITAT_HOME` decides for everybody: `on` makes it the homepage,
 * `available` leaves the Dashboard there and puts Home in the menu, `off`
 * hides it. Client accounts keep their own read-only portal, and somebody who
 * may not see a property has nobody to talk to.
 */
class HomeAccess
{
    public const ON = 'on';

    public const AVAILABLE = 'available';

    public const OFF = 'off';

    public function __construct(private readonly AccessControl $access) {}

    /** @return 'on'|'available'|'off' */
    public function for(User $user): string
    {
        $mode = (string) config('pms.home.mode', self::ON);

        if (! in_array($mode, [self::ON, self::AVAILABLE], true)
            || ! $this->access->allows($user, 'properties.view')
            || $this->access->membership($user)?->default_portal === 'owner') {
            return self::OFF;
        }

        return $mode;
    }

    public function allows(User $user): bool
    {
        return $this->for($user) !== self::OFF;
    }
}
