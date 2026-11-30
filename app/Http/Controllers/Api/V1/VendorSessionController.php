<?php

namespace App\Http\Controllers\Api\V1;

use App\Http\Controllers\Controller;
use App\Models\AppSetting;
use App\Models\DeviceAssignment;
use App\Models\DeviceSession;
use App\Models\User;
use App\Services\FraudEngine;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Validator;

/**
 * Vendor device streaming sessions. Mirrors the listener ListenController
 * flow (start → checkpoint → complete) with the same anti-fraud gates, so a
 * device cannot earn unless it actually played the track long enough.
 */
class VendorSessionController extends Controller
{
    public function start(Request $request, DeviceAssignment $assignment)
    {
        $user = $request->user();
        $device = $assignment->device;

        if (! $device || ! $user->isVendor() || $device->user_id !== $user->id) {
            return response()->json(['success' => false, 'message' => 'Forbidden.'], 403);
        }

        if (! in_array($assignment->status, ['pending', 'playing', 'paused'])) {
            return response()->json([
                'success' => false,
                'message' => 'Assignment is not playable.',
            ], 422);
        }

        $existing = DeviceSession::where('device_assignment_id', $assignment->id)
            ->where('status', DeviceSession::STATUS_OPEN)
            ->first();

        if ($existing) {
            // If the assignment has moved to a newer track, this open session
            // belongs to the previous track. Close/reward it and create a new
            // one instead of reusing it for the new track.
            $stale = ! $existing->started_at
                || ($assignment->started_at
                    && $assignment->started_at->gt($existing->started_at->copy()->addSeconds(10)));

            if (! $stale) {
                return response()->json([
                    'success' => true,
                    'session' => $this->sessionPayload($existing),
                    'expected_track' => $this->expectedTrack($assignment),
                ]);
            }

            app(\App\Services\VendorSessionService::class)
                ->completeSession($existing->fresh(), $device);
        }

        // A fresh track was assigned – any previous streams on this phone
        // are abandoned (no double-earn across track transitions).
        DeviceSession::where('device_id', $device->id)
            ->where('status', DeviceSession::STATUS_OPEN)
            ->update(['status' => DeviceSession::STATUS_ABANDONED]);

        $minSeconds = (int) (AppSetting::get('vendor_min_seconds', 30) ?? 30);

        $session = DeviceSession::create([
            'vendor_id' => $user->id,
            'device_id' => $device->id,
            'device_assignment_id' => $assignment->id,
            'min_duration_seconds' => $minSeconds,
            'elapsed_seconds' => 0,
            'verified_seconds' => 0,
            'playback_status' => DeviceSession::PLAYBACK_UNKNOWN,
            'account_hint' => DeviceSession::ACCOUNT_UNKNOWN,
            'checkpoints' => [],
            'status' => DeviceSession::STATUS_OPEN,
            'started_at' => now(),
        ]);

        if (! $assignment->started_at) {
            $assignment->update(['status' => 'playing', 'started_at' => now()]);
        } else {
            $assignment->update(['status' => 'playing']);
        }

        $device->update(['status' => 'streaming', 'last_seen' => now()]);

        return response()->json([
            'success' => true,
            'session' => $this->sessionPayload($session),
            'expected_track' => $this->expectedTrack($assignment),
        ], 201);
    }

    public function checkpoint(Request $request, DeviceAssignment $assignment)
    {
        $user = $request->user();
        $session = $this->openSessionFor($user, $assignment);

        if (! $session) {
            return response()->json(['success' => false, 'message' => 'Forbidden or session not open.'], 403);
        }

        $validator = Validator::make($request->all(), [
            'elapsed_seconds' => 'required|integer|min:1|max:86400',
            'foreground' => 'sometimes|boolean',
            'verified_seconds' => 'sometimes|integer|min:0|max:86400',
            'playback_status' => 'sometimes|nullable|in:verified,mismatch,not_playing,ads,unknown,idle',
            'account_hint' => 'sometimes|nullable|in:premium,free_or_ads,unknown',
            'now_playing' => 'sometimes|nullable|array',
            'now_playing.title' => 'nullable|string|max:255',
            'now_playing.artist' => 'nullable|string|max:255',
            'now_playing.album' => 'nullable|string|max:255',
            'now_playing.media_id' => 'nullable|string|max:255',
            'now_playing.media_uri' => 'nullable|string|max:500',
            'now_playing.package' => 'nullable|string|max:120',
            'now_playing.state' => 'nullable|string|max:30',
            'now_playing.position' => 'nullable|integer',
            'now_playing.duration' => 'nullable|integer',
        ]);

        if ($validator->fails()) {
            return response()->json(['success' => false, 'errors' => $validator->errors()], 422);
        }

        $elapsed = max(
            (int) $session->elapsed_seconds,
            (int) $request->input('elapsed_seconds', 0)
        );

        // Never trust the client to report more verified time than elapsed
        // time. The counter itself is still bounded by the session clock.
        $verified = max(
            (int) $session->verified_seconds,
            (int) $request->input('verified_seconds', 0)
        );
        $verified = min($elapsed, max(0, $verified));

        $playbackStatus = $request->input(
            'playback_status',
            $session->playback_status ?: DeviceSession::PLAYBACK_UNKNOWN
        );

        // Ads/wrong playback stick to a session: a later "premium" report
        // must not erase evidence that the stream was not the assigned track.
        $previousHint = $session->account_hint;
        $incomingHint = $request->input('account_hint');
        $accountHint = $session->account_hint ?: DeviceSession::ACCOUNT_UNKNOWN;

        if ($previousHint === DeviceSession::ACCOUNT_FREE_OR_ADS
            || $incomingHint === DeviceSession::ACCOUNT_FREE_OR_ADS) {
            $accountHint = DeviceSession::ACCOUNT_FREE_OR_ADS;
        } elseif ($incomingHint === DeviceSession::ACCOUNT_PREMIUM) {
            $accountHint = DeviceSession::ACCOUNT_PREMIUM;
        }

        $nowPlaying = $this->cleanNowPlaying($request->input('now_playing'));

        $checkpoints = $session->checkpoints ?? [];
        $checkpoints[] = [
            'at' => now()->toIso8601String(),
            'elapsed' => $elapsed,
            'verified_seconds' => $verified,
            'playback_status' => $playbackStatus,
            'account_hint' => $accountHint,
            'now_playing' => $nowPlaying,
        ];

        $session->update([
            'elapsed_seconds' => $elapsed,
            'verified_seconds' => $verified,
            'playback_status' => $playbackStatus,
            'account_hint' => $accountHint,
            'last_now_playing' => $nowPlaying,
            'checkpoints' => $checkpoints,
        ]);

        $session->device()->update(['last_seen' => now()]);

        return response()->json([
            'success' => true,
            'can_complete' => $session->hasMetDuration() && $session->hasVerifiedPlayback(),
            'requires_checkpoint' => $elapsed >= 30 && count($checkpoints) < 2,
            'session' => $this->sessionPayload($session),
        ]);
    }

    public function complete(Request $request, DeviceAssignment $assignment, FraudEngine $fraud)
    {
        $user = $request->user();
        $device = $assignment->device;
        $session = $this->openSessionFor($user, $assignment);

        if (! $session) {
            return response()->json(['success' => false, 'message' => 'Forbidden or session not open.'], 403);
        }

        if (! $session->hasMetDuration()) {
            return response()->json([
                'success' => false,
                'message' => 'Please finish streaming before submitting your completion.',
                'elapsed_seconds' => $session->elapsed_seconds,
                'min_duration_seconds' => $session->min_duration_seconds,
            ], 422);
        }

        // No proof that the assigned track was playing means no reward. This
        // is what stops Spotify/YouTube autoplay from earning when the next
        // campaign command was late or missing.
        if (! $session->hasVerifiedPlayback()) {
            $session->update([
                'status' => DeviceSession::STATUS_UNVERIFIED,
                'completed_at' => now(),
            ]);

            $message = $session->account_hint === DeviceSession::ACCOUNT_FREE_OR_ADS
                ? 'Ads or a different track interrupted this stream, so it was not paid.'
                : 'Playback could not be verified as the assigned track, so this stream was not paid.';

            return response()->json([
                'success' => false,
                'message' => $message,
                'verified_seconds' => $session->verified_seconds,
                'min_duration_seconds' => $session->min_duration_seconds,
                'playback_status' => $session->playback_status,
                'account_hint' => $session->account_hint,
            ], 422);
        }

        // Stale guard: if a new track replaced this assignment after the
        // session started, ignore the completion (mirrors the rentals route).
        if ($assignment->started_at && $session->started_at
            && $assignment->started_at->gt($session->started_at->addSeconds(10))) {
            return response()->json([
                'success' => true,
                'message' => 'Ignored stale completion due to recent track transition.',
            ]);
        }

        $session->update([
            'status' => DeviceSession::STATUS_REWARDED,
            'completed_at' => now(),
        ]);

        // Completing a vendor stream is a reward milestone, not the end of a
        // campaign. Keep campaign assignments playing so the campaign worker
        // can advance to the next track; only non-campaign (track-farm)
        // assignments are marked completed here.
        $assignment->update([
            'status' => $assignment->campaign_id ? 'playing' : 'completed',
        ]);
        $device->update(['last_seen' => now()]);

        $sessionFlags = $fraud->deviceSessionRisk($session->fresh());

        $maxPerDay = (int) (AppSetting::get('vendor_max_streams_per_device_per_day', 50) ?? 50);
        $dailyLimitHit = $fraud->hitDeviceDailyLimit($session->device_id, $maxPerDay);

        if ($dailyLimitHit || ! empty($sessionFlags)) {
            $session->update(['status' => DeviceSession::STATUS_FRAUD]);

            return response()->json([
                'success' => false,
                'message' => 'Session flagged by our quality checks. No reward will be credited.',
                'flags' => $sessionFlags,
            ], 422);
        }

        $fraud->incrementDeviceDailyCount($session->device_id);

        // Credit immediately so a missing queue worker cannot leave vendor
        // earnings invisible after a completed stream.
        \App\Jobs\VendorRewardJob::dispatchSync($session->id);

        return response()->json([
            'success' => true,
            'message' => 'Stream complete. Your reward will be credited shortly.',
            'session' => [
                'id' => $session->id,
                'status' => DeviceSession::STATUS_REWARDED,
            ],
        ], 201);
    }

    /**
     * Pending campaign assignment for this exact phone. The app calls this on
     * startup/heartbeat so a missed FCM push does not leave the phone idle.
     */
    public function pending(Request $request)
    {
        $user = $request->user();
        $fingerprint = trim((string) $request->query('fingerprint'));

        if ($fingerprint === '') {
            return response()->json([
                'success' => false,
                'message' => 'Device fingerprint is required.',
            ], 422);
        }

        $device = \App\Models\Device::where('device_id', 'user-' . $fingerprint)
            ->where('user_id', $user->id)
            ->first();

        if (! $device) {
            return response()->json([
                'success' => true,
                'device_id' => null,
                'assignments' => [],
            ]);
        }

        $assignments = DeviceAssignment::with('campaignTrack')
            ->where('device_id', $device->id)
            ->where('status', 'pending')
            ->whereNotNull('media_url')
            // Newest wins if an old pending row was not cleared properly;
            // the app starts the first item it receives.
            ->orderByDesc('assigned_at')
            ->get()
            ->map(fn (DeviceAssignment $assignment) => [
                'assignment_id' => $assignment->id,
                'platform' => $assignment->platform,
                'media_url' => $assignment->media_url,
                'media_title' => $assignment->media_title,
                'duration_seconds' => (int) ($assignment->campaignTrack?->duration_seconds ?? 180),
            ])
            ->values();

        return response()->json([
            'success' => true,
            'device_id' => $device->id,
            'assignments' => $assignments,
        ]);
    }

    public function control(Request $request, DeviceAssignment $assignment)
    {
        $user = $request->user();
        $device = $assignment->device;

        if (! $device || ! $user->isVendor() || $device->user_id !== $user->id) {
            return response()->json(['success' => false, 'message' => 'Forbidden.'], 403);
        }

        $validator = Validator::make($request->all(), [
            'status' => 'required|in:paused,stopped,failed',
        ]);

        if ($validator->fails()) {
            return response()->json(['success' => false, 'errors' => $validator->errors()], 422);
        }

        $status = $request->status;

        $assignment->update(['status' => $status]);

        $device->update([
            'status' => $status === 'paused' ? 'streaming' : 'online',
            'last_seen' => now(),
        ]);

        if (in_array($status, ['stopped', 'failed'])) {
            DeviceSession::where('device_assignment_id', $assignment->id)
                ->where('status', DeviceSession::STATUS_OPEN)
                ->update(['status' => DeviceSession::STATUS_ABANDONED]);
        }

        return response()->json([
            'success' => true,
            'message' => 'Assignment status updated.',
        ]);
    }

    private function openSessionFor(User $user, DeviceAssignment $assignment): ?DeviceSession
    {
        $device = $assignment->device;

        if (! $device || ! $user->isVendor() || $device->user_id !== $user->id) {
            return null;
        }

        return DeviceSession::where('device_assignment_id', $assignment->id)
            ->where('status', DeviceSession::STATUS_OPEN)
            ->first();
    }

    private function sessionPayload(DeviceSession $session): array
    {
        return [
            'id' => $session->id,
            'status' => $session->status,
            'min_duration_seconds' => $session->min_duration_seconds,
            'elapsed_seconds' => $session->elapsed_seconds,
            'verified_seconds' => (int) $session->verified_seconds,
            'playback_status' => $session->playback_status,
            'account_hint' => $session->account_hint,
            'can_complete' => $session->hasMetDuration() && $session->hasVerifiedPlayback(),
            'started_at' => $session->started_at?->toIso8601String(),
        ];
    }

    private function expectedTrack(DeviceAssignment $assignment): array
    {
        $assignment->loadMissing('campaignTrack');

        return [
            'assignment_id' => $assignment->id,
            'media_url' => $assignment->media_url,
            'media_title' => $assignment->media_title,
            'platform' => $assignment->platform,
            'duration_seconds' => (int) ($assignment->campaignTrack?->duration_seconds ?? 180),
        ];
    }

    private function cleanNowPlaying(mixed $nowPlaying): ?array
    {
        if (! is_array($nowPlaying)) {
            return null;
        }

        $clean = [];

        foreach (['title', 'artist', 'album', 'media_id', 'media_uri', 'package', 'state'] as $key) {
            $value = $nowPlaying[$key] ?? null;

            if (is_string($value) && trim($value) !== '') {
                $clean[$key] = mb_substr(trim($value), 0, 500);
            }
        }

        foreach (['position', 'duration'] as $key) {
            $value = $nowPlaying[$key] ?? null;

            if (is_numeric($value)) {
                $clean[$key] = max(0, (int) $value);
            }
        }

        return $clean === [] ? null : $clean;
    }
}