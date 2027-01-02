<?php

declare(strict_types=1);

namespace App\Domain\Home\Models;

use App\Support\Concerns\BelongsToOrganization;
use App\Support\Models\BaseModel;

/**
 * What somebody was typing, per focus, so it follows them between devices
 * and past midnight.
 *
 * @property string $scope_key
 * @property string $body
 */
class HomeDraft extends BaseModel
{
    use BelongsToOrganization;

    protected $fillable = ['organization_id', 'user_id', 'scope_key', 'body'];
}
