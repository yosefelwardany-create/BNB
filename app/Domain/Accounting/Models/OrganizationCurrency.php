<?php

declare(strict_types=1);

namespace App\Domain\Accounting\Models;

use App\Domain\Accounting\Services\AccountCurrencies;
use App\Support\Concerns\Auditable;
use App\Support\Concerns\BelongsToOrganization;
use App\Support\Models\BaseModel;

/**
 * A currency an account works in: offered in the calendar's "Show prices in"
 * and kept fresh by the daily rate fetch.
 *
 * Only a list. A property or listing has its own currency column, which is
 * what it is priced and pushed in; removing a currency from this list never
 * touches one, and is refused while one uses it
 * ({@see AccountCurrencies::removalRefusal()}).
 *
 * @property string $id
 * @property string $organization_id
 * @property string $code
 * @property string $name
 * @property string $symbol
 */
class OrganizationCurrency extends BaseModel
{
    use Auditable, BelongsToOrganization;

    protected $table = 'organization_currencies';

    protected $fillable = ['organization_id', 'code', 'name', 'symbol'];
}
