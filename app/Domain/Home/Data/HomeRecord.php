<?php

declare(strict_types=1);

namespace App\Domain\Home\Data;

/**
 * The record picked on screen: what "this guest" and "turn it off" mean.
 *
 * Names a row and nothing more. It is looked up again, with the person's own
 * permissions, every time it is used.
 */
final readonly class HomeRecord
{
    public const CONVERSATION = 'conversation';

    public const RESERVATION = 'reservation';

    public const PHOTO_CHECK = 'photo_check';

    public const CHANGE_REQUEST = 'change_request';

    public const SETTING = 'setting';

    public const TYPES = [self::CONVERSATION, self::RESERVATION, self::PHOTO_CHECK, self::CHANGE_REQUEST, self::SETTING];

    public function __construct(public string $type, public string $id, public string $label) {}

    /** @return array{type: string, id: string, label: string} */
    public function toArray(): array
    {
        return ['type' => $this->type, 'id' => $this->id, 'label' => $this->label];
    }
}
