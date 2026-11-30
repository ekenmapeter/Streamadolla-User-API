<?php

namespace App\Services;

use App\Models\DeviceSession;
use App\Models\ListenSession;
use App\Models\User;
use Illuminate\Support\Facades\Cache;

class FraudEngine
{
    public const FLAG_TOO_FAST = 'too_fast';
    public const FLAG_BACKGROUNDED = 'backgrounded';

    public function listenSessionRisk(ListenSession $session): array
    {
        $flags = [];

        if (! $session->foreground) {
            $flags[] = self::FLAG_BACKGROUNDED;
        }

        if ($session->completed_at && $session->started_at
            && abs($session->completed_at->diffInSeconds($session->started_at)) < $session->min_duration_seconds - 5) {
            $flags[] = self::FLAG_TOO_FAST;
        }

        return $flags;
    }

    public function hitDailyLimit(User $listener, int $maxPerDay): bool
    {
        $cacheKey = 'session_count:' . $listener->id . ':' . now()->toDateString();

        return (int) Cache::get($cacheKey, 0) > $maxPerDay;
    }

    public function incrementDailyCount(User $listener): int
    {
        $cacheKey = 'session_count:' . $listener->id . ':' . now()->toDateString();
        $count = Cache::increment($cacheKey);

        return $count ?? 0;
    }

    // ── Vendor device gates ──────────────────────────────────────────────

    public function hitDeviceDailyLimit(int $deviceId, int $maxPerDay): bool
    {
        $cacheKey = 'vendor_stream_count:' . $deviceId . ':' . now()->toDateString();

        return (int) Cache::get($cacheKey, 0) >= $maxPerDay;
    }

    public function incrementDeviceDailyCount(int $deviceId): int
    {
        $cacheKey = 'vendor_stream_count:' . $deviceId . ':' . now()->toDateString();
        $count = Cache::increment($cacheKey);

        return $count ?? 0;
    }

    /**
     * Quality flags for a completed vendor device session.
     *
     * NOTE: unlike listener sessions, the foreground flag is deliberately not
     * checked here - vendor devices legitimately stream in the background.
     * The wall-clock duration, checkpoint cadence and daily cap replace it.
     */
    public function deviceSessionRisk(DeviceSession $session): array
    {
        $flags = [];

        if ($session->completed_at && $session->started_at
            && abs($session->completed_at->diffInSeconds($session->started_at)) < $session->min_duration_seconds - 5) {
            $flags[] = self::FLAG_TOO_FAST;
        }

        $checkpoints = $session->checkpoints ?? [];
        if (count($checkpoints) < 2) {
            $flags[] = 'missing_checkpoints';
        }

        if (! $session->hasVerifiedPlayback()) {
            $flags[] = 'unverified_playback';
        }

        if ($session->account_hint === DeviceSession::ACCOUNT_FREE_OR_ADS) {
            $flags[] = 'ads_or_free_account';
        }

        return $flags;
    }
}