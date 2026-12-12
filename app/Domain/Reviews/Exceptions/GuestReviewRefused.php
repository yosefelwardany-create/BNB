<?php

declare(strict_types=1);

namespace App\Domain\Reviews\Exceptions;

use RuntimeException;

/**
 * A host's review of a guest that was not saved or posted, because doing so
 * would be wrong: the stay is out of its review window, the review is already
 * posted or being posted, or this booking's channel cannot take it.
 *
 * Raised before anything reaches the channel. A channel that refuses the
 * review is not this: that is recorded on the review as a failed post, with
 * the channel's reason.
 */
class GuestReviewRefused extends RuntimeException {}
