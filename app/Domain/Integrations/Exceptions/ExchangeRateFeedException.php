<?php

declare(strict_types=1);

namespace App\Domain\Integrations\Exceptions;

use RuntimeException;

/**
 * A rate feed could not give a rate for a pair.
 *
 * The message is written for the person reading Settings > Currencies: which
 * source, which pair, and what it said. The caller keeps every stored rate and
 * records the message; a failed fetch never removes or replaces anything.
 */
class ExchangeRateFeedException extends RuntimeException {}
