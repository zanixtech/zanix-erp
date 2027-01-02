<?php

namespace App\Updates;

use App\Models\Tenant;
use Illuminate\Support\Carbon;

/**
 * How far a company's update is, for the "being updated" page (Aga, 2027-01-02). TenantUpdater says which
 * step it is on. The page can be another release's than the updater's, so a step it doesn't know counts as
 * the one before the check.
 */
final class UpdateProgress
{
    public const WAITING = 'waiting';

    public const BACKUP = 'backup';

    public const DATA = 'data';

    public const SETUP = 'setup';

    public const CHECK = 'check';

    public const RESTORING = 'restoring';

    /** Each step: from and to which % the bar goes, and about how many seconds it takes. */
    private const STEPS = [
        self::WAITING => [2, 12, 30],
        self::BACKUP => [12, 45, 25],
        self::DATA => [45, 70, 20],
        self::SETUP => [70, 88, 20],
        self::CHECK => [88, 98, 5],
    ];

    public static function at(Tenant $tenant, string $step): void
    {
        $tenant->update(['update_step' => $step, 'update_step_at' => now()->toIso8601String()]);
    }

    /** @return array{percent: int, step: string, steps: list<array{label: string, state: string}>, message: string} */
    public static function of(Tenant $tenant): array
    {
        // Without a target nothing is running: the update and putting the backup back both failed.
        $stuck = ! $tenant->update_target;
        $step = $tenant->update_step ?: self::WAITING;
        $restoring = $stuck || $step === self::RESTORING;
        $step = $restoring || isset(self::STEPS[$step]) ? $step : self::SETUP;
        $names = array_keys(self::STEPS);
        $now = $restoring ? count($names) : array_search($step, $names, true);

        return [
            'percent' => $restoring ? 98 : self::percent($step, $tenant->update_step_at ?: $tenant->updating_since),
            'step' => $restoring ? self::RESTORING : $step,
            'steps' => array_map(fn (string $name, int $i) => ['label' => self::label($name), 'state' => $i < $now ? 'done' : ($i === $now ? 'now' : 'next')], $names, array_keys($names)),
            'message' => match (true) {
                $stuck => __('The update did not finish. Zanix\'s team has been told and is restoring your data now.'),
                $restoring => __('The update did not finish, so your data is being put back as it was. Zanix opens again in a moment.'),
                default => self::label($step),
            },
        ];
    }

    /** Moves on inside a step as time passes, slower and slower, and never past its end. */
    private static function percent(string $step, ?string $since): int
    {
        [$from, $to, $seconds] = self::STEPS[$step];
        $passed = $since ? max(0, Carbon::parse($since)->diffInSeconds(now())) : 0;

        return (int) floor($from + ($to - $from) * (1 - exp(-$passed / $seconds)));
    }

    private static function label(string $step): string
    {
        return match ($step) {
            self::WAITING => __('Getting ready'),
            self::BACKUP => __('Making a full backup'),
            self::DATA => __('Updating your data'),
            self::SETUP => __('Setting up what is new'),
            default => __('Checking that everything works'),
        };
    }
}
