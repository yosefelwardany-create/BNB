<?php

declare(strict_types=1);

namespace App\Domain\Reviews\Exceptions;

use RuntimeException;

/**
 * A reply that was not sent, because sending it would be wrong: the review is
 * hidden on the channel, already answered there, or being answered right now.
 *
 * Raised before anything reaches the channel. A channel that refuses a reply
 * is not this: that is recorded on the review as a failed post, with the
 * channel's reason.
 */
class ReviewReplyRefused extends RuntimeException {}
