<?php

declare(strict_types=1);

namespace App\Domain\Home\Tools\Write;

use App\Domain\Home\Contracts\WriteTool;
use App\Domain\Home\Data\ToolCall;
use App\Domain\Home\Models\HomeAction;
use App\Domain\Home\Models\HomeActionTarget;
use Illuminate\Validation\ValidationException;

/** What the changing tools share: one-off, and not undone, unless they say so. */
abstract class Changes implements WriteTool
{
    public function isReusable(): bool
    {
        return false;
    }

    public function undo(HomeAction $action): ?ToolCall
    {
        return null;
    }

    public function undoNote(HomeAction $action): ?string
    {
        return null;
    }

    public function after(HomeAction $action): array
    {
        return [];
    }

    public function current(HomeActionTarget $target, HomeAction $action): mixed
    {
        return null;
    }

    /** @throws ValidationException */
    protected function refuse(string $why): never
    {
        throw ValidationException::withMessages(['arguments' => $why]);
    }

    /** @return array{value: mixed, label: string|null} */
    protected function state(mixed $value, ?string $label = null): array
    {
        return ['value' => $value, 'label' => $label];
    }
}
