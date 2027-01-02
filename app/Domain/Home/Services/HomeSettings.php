<?php

declare(strict_types=1);

namespace App\Domain\Home\Services;

use App\Domain\Agents\DataObjects\AgentBrief;
use App\Domain\Agents\Models\AgentLearningSetting;
use App\Domain\Agents\Services\AgentBulkSettings;
use App\Domain\Agents\Services\AgentRoster;
use App\Domain\Agents\Services\AgentSettings;
use App\Domain\Channels\Services\InquiryAutoApproval;
use App\Domain\Operations\Models\PhotoStandard;
use App\Domain\Operations\PhotoChecks\PhotoStandards;
use App\Domain\Properties\Models\Property;
use App\Domain\Reviews\Models\ReviewReplySetting;
use App\Domain\Reviews\Services\ReviewReplyModes;
use App\Domain\Users\Models\User;
use App\Domain\Users\Services\AccessControl;
use Illuminate\Database\Eloquent\Collection;
use Illuminate\Support\Collection as SupportCollection;
use Illuminate\Support\Facades\Gate;
use Illuminate\Validation\ValidationException;

/**
 * The switches Home can show and change, and the services that own them.
 *
 * Reads the value where its own screen reads it and writes it through the
 * service that screen uses, so a switch flipped here is stamped, audited and
 * refused exactly as it is there.
 */
class HomeSettings
{
    public const AGENT = 'enabled';

    public const AUTOMATIC_REPLIES = 'automatic_guest_replies';

    public const PREAPPROVAL = AgentBulkSettings::INQUIRY_PREAPPROVAL;

    public const LEARNING = AgentBulkSettings::LEARNING;

    public const REVIEW_REPLIES = AgentBulkSettings::REVIEW_REPLIES;

    public const PHOTO_CHECK = 'photo_check';

    /** On for some of a property's apartments and off for others. A state to show, never one to set. */
    public const MIXED = 'mixed';

    /** What each is called, and exactly what it controls. */
    private const ABOUT = [
        self::AGENT => ['The agent itself', 'Whether this property’s agent works at all. While it is off it still drafts replies for a person, and sends nothing.'],
        self::AUTOMATIC_REPLIES => ['Automatic replies', 'Whether the agent answers new guest messages at this property by itself, on the subjects chosen in its settings.'],
        self::PREAPPROVAL => ['Auto-approve inquiries', 'Whether the agent pre-approves Airbnb inquiries for this property by itself. A pre-approval already given cannot be taken back.'],
        self::LEARNING => ['Learning from finished conversations', 'Whether the agent suggests things to remember from finished conversations. Nothing is learned until a person approves it.'],
        self::REVIEW_REPLIES => ['Review replies', 'How the agent answers new guest reviews for this property: not at all, with a draft a person approves, or by itself.'],
        self::PHOTO_CHECK => ['Photo check', 'Whether a clean here closes only after its photos are compared with the reference photos.'],
    ];

    public function __construct(
        private readonly AgentSettings $agent,
        private readonly AgentBulkSettings $bulk,
        private readonly InquiryAutoApproval $preapproval,
        private readonly PhotoStandards $standards,
        private readonly AccessControl $access,
    ) {}

    public static function isKnown(string $setting): bool
    {
        return isset(self::ABOUT[$setting]);
    }

    /** @return list<string> */
    public static function keys(): array
    {
        return array_keys(self::ABOUT);
    }

    public static function label(string $setting): string
    {
        return self::ABOUT[$setting][0];
    }

    public static function controls(string $setting): string
    {
        return self::ABOUT[$setting][1];
    }

    /** @return list<array{value: bool|string, label: string}> */
    public static function options(string $setting): array
    {
        return $setting === self::REVIEW_REPLIES
            ? array_map(static fn (string $mode): array => ['value' => $mode, 'label' => ReviewReplyModes::label($mode)], ReviewReplySetting::MODES)
            : [['value' => true, 'label' => 'On'], ['value' => false, 'label' => 'Off']];
    }

    public static function valueLabel(string $setting, mixed $value): string
    {
        return match (true) {
            $value === null => 'Not set up',
            $value === self::MIXED => 'On for some of its apartments',
            $setting === self::REVIEW_REPLIES => ReviewReplyModes::label((string) $value),
            default => $value ? 'On' : 'Off',
        };
    }

    /** Whether `$value` is one this setting can take. */
    public static function accepts(string $setting, mixed $value): bool
    {
        return in_array($value, array_column(self::options($setting), 'value'), true);
    }

    /** What it is set to now; null when there is nothing to switch yet. */
    public function value(Property $property, string $setting): bool|string|null
    {
        return $this->values(collect([$property]), $setting)[$property->getKey()];
    }

    /**
     * The same for many properties at once, in one look.
     *
     * @param  SupportCollection<int, Property>  $properties
     * @return array<string, bool|string|null>
     */
    public function values(SupportCollection $properties, string $setting): array
    {
        $ids = $properties->map->getKey()->all();
        $brief = static fn (Property $property): AgentBrief => AgentBrief::fromSettings($property->settings);

        $read = match ($setting) {
            self::AGENT => fn (Property $property): bool => $brief($property)->enabled,
            self::AUTOMATIC_REPLIES => fn (Property $property): bool => $brief($property)->automaticGuestReplies,
            self::PREAPPROVAL => fn (Property $property): bool => $this->preapproval->enabledFor($property),
            self::LEARNING => (function () use ($ids): callable {
                $on = AgentLearningSetting::query()->whereIn('property_id', $ids)->pluck('enabled', 'property_id');

                return static fn (Property $property): bool => (bool) ($on[$property->getKey()] ?? false);
            })(),
            self::REVIEW_REPLIES => (function () use ($ids): callable {
                $modes = ReviewReplySetting::query()->whereIn('property_id', $ids)->pluck('mode', 'property_id');

                return static fn (Property $property): string => $modes[$property->getKey()] ?? ReviewReplySetting::OFF;
            })(),
            self::PHOTO_CHECK => (function () use ($ids): callable {
                $active = PhotoStandard::query()->whereIn('property_id', $ids)->get(['property_id', 'is_active'])->groupBy('property_id')
                    ->map(fn (SupportCollection $standards): bool|string => match ($standards->where('is_active', true)->count()) {
                        $standards->count() => true,
                        0 => false,
                        default => self::MIXED,
                    });

                return static fn (Property $property): bool|string|null => $active[$property->getKey()] ?? null;
            })(),
            default => static fn (): null => null,
        };

        return $properties->mapWithKeys(static fn (Property $property): array => [$property->getKey() => $read($property)])->all();
    }

    /**
     * Why this person may not set it so here, in plain words; null when they
     * may. Changes nothing.
     */
    public function refusal(User $user, Property $property, string $setting, bool|string $value): ?string
    {
        if (array_key_exists($setting, AgentSettings::SWITCHES)) {
            return $this->agent->refusal($user, $property, $setting, (bool) $value);
        }

        if ($setting !== self::PHOTO_CHECK) {
            return $this->bulk->refusal($user, $property, $setting, $value);
        }

        if (! Gate::forUser($user)->allows('view', $property) || ! $this->access->allows($user, 'inspections.manage', $property->organization_id)) {
            return 'Turning a photo check on or off needs permission to manage inspections.';
        }

        $standards = $this->standardsOf($property);

        return match (true) {
            $standards->isEmpty() => 'No reference photos have been taken here yet. They are taken in the supervisor app first.',
            $value === true && $standards->contains(fn (PhotoStandard $standard): bool => ! $standard->readyAngles()->exists()) => 'Some of its places have no reference photo yet. Take one in each before turning the check on.',
            default => null,
        };
    }

    /**
     * Set it, through the service that owns it.
     *
     * @return array{ok: bool, changed: bool, reason: string|null}
     */
    public function apply(User $user, Property $property, string $setting, bool|string $value): array
    {
        $refusal = $this->refusal($user, $property, $setting, $value);

        if ($refusal !== null) {
            return ['ok' => false, 'changed' => false, 'reason' => $refusal];
        }

        if (array_key_exists($setting, AgentSettings::SWITCHES)) {
            return $this->agent->switch($user, $property, $setting, (bool) $value);
        }

        if ($setting !== self::PHOTO_CHECK) {
            return $this->bulk->apply($user, $property, $setting, $value);
        }

        try {
            foreach ($this->standardsOf($property) as $standard) {
                $this->standards->setActive($standard, (bool) $value, $user);
            }
        } catch (ValidationException $e) {
            return ['ok' => false, 'changed' => false, 'reason' => $e->getMessage()];
        }

        return ['ok' => true, 'changed' => true, 'reason' => null];
    }

    /**
     * Why a setting that reads "on" is not in effect, or null when it is.
     */
    public function caveat(Property $property, string $setting): ?string
    {
        $brief = AgentBrief::fromSettings($property->settings);

        return match (true) {
            $setting === self::AUTOMATIC_REPLIES && $brief->automaticGuestReplies && ! AgentRoster::repliesOnItsOwn($brief) => match (true) {
                ! $brief->enabled => 'On, but not in effect: the agent itself is off.',
                $brief->autoSend === [] => 'On, but not in effect: no subject is chosen for it to answer.',
                default => 'On, but not in effect: the agent is not allowed to send messages.',
            },
            $setting === self::PREAPPROVAL && ! $brief->enabled && $this->preapproval->enabledFor($property) => 'On, but not in effect: the agent itself is off.',
            default => null,
        };
    }

    /** @return Collection<int, PhotoStandard> */
    private function standardsOf(Property $property): Collection
    {
        return PhotoStandard::query()->where('property_id', $property->getKey())->orderBy('id')->get();
    }
}
