<?php

namespace App\Services;

use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\Cache;
use Throwable;

/**
 * Runs the campaign track advancer without depending on the admin page.
 *
 * The assignments page used to be the only reliable trigger for
 * campaigns:execute. Closing that tab (or opening any other backend page)
 * stopped every campaign after the current track unless the server had a
 * working cron. This service lets the normal fleet traffic nudge the worker:
 * phone heartbeats, dashboard polls, app version checks, etc.
 *
 * A short cache throttle keeps those requests from launching the worker on
 * every single hit, and the command's per-assignment lock still prevents a
 * track from being advanced twice if the scheduler is also running.
 */
class CampaignWorker
{
    private const LAST_RUN_KEY = 'campaigns:last-worker-run';

    private const LOCK_KEY = 'campaigns:http-worker';

    private const MIN_SECONDS_BETWEEN_RUNS = 20;

    /**
     * Run the worker if it has not run in the last few seconds.
     *
     * @param  int|null  $deviceId  Limit the run to one fleet device.
     * @param  bool  $force  Ignore the throttle (heartbeat/end-of-track).
     */
    public static function dispatchDueTracks(?int $deviceId = null, bool $force = false): bool
    {
        if (! $force && self::ranRecently()) {
            return false;
        }

        $lock = Cache::lock(self::LOCK_KEY, 120);

        if (! $lock->get()) {
            return false;
        }

        try {
            // Another request may have finished a run while we were waiting
            // for the lock. Re-check so bursts of heartbeats are cheap.
            if (! $force && self::ranRecently()) {
                return false;
            }

            Artisan::call(
                'campaigns:execute',
                $deviceId ? ['--device' => $deviceId] : []
            );

            return true;
        } catch (Throwable $e) {
            report($e);

            return false;
        } finally {
            $lock->release();
        }
    }

    private static function ranRecently(): bool
    {
        $lastRun = (int) Cache::get(self::LAST_RUN_KEY, 0);

        return $lastRun > 0
            && $lastRun > now()->subSeconds(self::MIN_SECONDS_BETWEEN_RUNS)->timestamp;
    }
}
