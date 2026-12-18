<?php

declare(strict_types=1);

namespace App\Domain\Operations\Board;

use RuntimeException;

/**
 * A change that can no longer be taken back: it was undone already, it is
 * itself an undo, or something changed the same thing since.
 */
final class ChangeCannotBeUndone extends RuntimeException {}
