<?php

declare(strict_types=1);

namespace App\Domain\Reservations\Exceptions;

use Symfony\Component\HttpKernel\Exception\HttpException;

/**
 * Something about a reservation adjustment or a guest's change request that
 * cannot be done, said in words staff can act on: the channel does not
 * support it, Channex refused it, or it was already answered.
 *
 * A 422, so the screen shows the reason and leaves everything as it was.
 */
class AdjustmentRefusedException extends HttpException
{
    public function __construct(string $message)
    {
        parent::__construct(422, $message);
    }
}
