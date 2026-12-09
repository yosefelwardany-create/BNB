<?php

declare(strict_types=1);

namespace App\Domain\Agents\Services;

use App\Domain\Agents\Models\AgentLearningRun;
use App\Domain\Agents\Models\AgentLearningSetting;
use App\Domain\Audit\Services\AuditLogger;
use App\Domain\Properties\Models\Property;
use App\Domain\Users\Models\User;
use Carbon\CarbonImmutable;
use Illuminate\Support\Facades\DB;
use Throwable;

/**
 * When a property's agent reviews its finished threads, and whether it may.
 *
 * The switch is per property, off by default, and only a person with
 * `agents.manage` throws it; who did and when is kept on the row and in the
 * audit trail. The slot is a set of weekdays and an hour in the property's own
 * clock — Monday and Thursday early morning unless somebody chooses otherwise —
 * because a portfolio spans timezones and "6am" means six in Lisbon for the
 * Lisbon flat.
 *
 * The scheduler checks every fifteen minutes and a property is due once its
 * slot has started on a run day. The slot is named by the local date, and a
 * run row is unique per property and slot, so the same slot never runs twice
 * however many ticks land in it, and a scheduler that was down at six still
 * runs the review when it comes back that day.
 */
class LearningSchedule
{
    public function __construct(private readonly AuditLogger $audit) {}

    /**
     * The property's settings, or an unsaved row holding the defaults: off,
     * on the deployment's default slot.
     */
    public function settingsFor(Property $property): AgentLearningSetting
    {
        return AgentLearningSetting::query()->where('property_id', $property->getKey())->first()
            ?? $this->defaults($property);
    }

    public function defaults(Property $property): AgentLearningSetting
    {
        return new AgentLearningSetting([
            'organization_id' => $property->organization_id,
            'property_id' => $property->getKey(),
            'enabled' => false,
        ]);
    }

    public function timezoneOf(Property $property): string
    {
        $zone = $property->timezone ?: (string) config('app.timezone', 'UTC');

        try {
            CarbonImmutable::now($zone);
        } catch (Throwable) {
            return 'UTC';
        }

        return $zone;
    }

    /**
     * The slot due at this moment, named by its local date, or null.
     */
    public function dueWindow(Property $property, AgentLearningSetting $setting, CarbonImmutable $now): ?string
    {
        $local = $now->setTimezone($this->timezoneOf($property));

        if (! in_array($local->dayOfWeekIso, $setting->runDays(), true) || $local->hour < $setting->runHour()) {
            return null;
        }

        return $local->toDateString();
    }

    /**
     * When the next review happens, for the screen. Null while learning is off.
     */
    public function nextRunAt(Property $property, AgentLearningSetting $setting, CarbonImmutable $now): ?CarbonImmutable
    {
        if (! $setting->enabled) {
            return null;
        }

        $zone = $this->timezoneOf($property);
        $today = $now->setTimezone($zone)->startOfDay();

        for ($offset = 0; $offset <= 7; $offset++) {
            $day = $today->addDays($offset);

            if (! in_array($day->dayOfWeekIso, $setting->runDays(), true)) {
                continue;
            }

            $slot = $day->setTime($setting->runHour(), 0);
            $taken = AgentLearningRun::query()
                ->where('property_id', $property->getKey())
                ->where('window_key', $day->toDateString())
                ->exists();

            if ($taken) {
                continue;
            }

            // A slot that has started and not run is picked up on the next
            // check, which is at most a quarter of an hour away.
            return $slot->lessThan($now) ? $now : $slot;
        }

        return null;
    }

    /**
     * Change the switch or the slot.
     *
     * @param  array{enabled?: bool, days?: list<int>, hour?: int}  $changes
     */
    public function update(Property $property, User $by, array $changes): AgentLearningSetting
    {
        return DB::transaction(function () use ($property, $by, $changes): AgentLearningSetting {
            Property::query()->whereKey($property->getKey())->lockForUpdate()->firstOrFail();

            $setting = AgentLearningSetting::query()->where('property_id', $property->getKey())->first()
                ?? $this->defaults($property);

            $before = $this->snapshot($setting);

            if (array_key_exists('days', $changes)) {
                $setting->days = AgentLearningSetting::cleanDays($changes['days']);
            }

            if (array_key_exists('hour', $changes)) {
                $setting->hour = AgentLearningSetting::cleanHour($changes['hour']);
            }

            if (array_key_exists('enabled', $changes) && (bool) $changes['enabled'] !== (bool) $setting->enabled) {
                $setting->enabled = (bool) $changes['enabled'];

                if ($setting->enabled) {
                    $setting->enabled_by_id = $by->getKey();
                    $setting->enabled_at = CarbonImmutable::now();
                } else {
                    $setting->disabled_by_id = $by->getKey();
                    $setting->disabled_at = CarbonImmutable::now();
                }
            }

            $setting->save();

            $after = $this->snapshot($setting);

            if ($before !== $after) {
                $this->audit->record(
                    action: 'property.agent_learning_changed',
                    subject: $property,
                    oldValues: $before,
                    newValues: $after,
                    description: $before['enabled'] !== $after['enabled']
                        ? ($after['enabled'] ? 'Agent learning switched on' : 'Agent learning switched off')
                        : 'Agent learning schedule changed',
                );
            }

            return $setting;
        });
    }

    /**
     * @return array{enabled: bool, days: list<int>, hour: int}
     */
    private function snapshot(AgentLearningSetting $setting): array
    {
        return [
            'enabled' => (bool) $setting->enabled,
            'days' => $setting->runDays(),
            'hour' => $setting->runHour(),
        ];
    }
}
