<?php

namespace App\Console\Commands;

use Illuminate\Console\Command;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use App\Models\AppSetting;
use App\Models\DeviceAssignment;
use App\Models\DeviceSession;
use App\Models\CampaignTrack;
use App\Models\DeviceLog;
use App\Services\FraudEngine;
use Illuminate\Support\Str;
use Kreait\Firebase\Messaging\CloudMessage;
use Kreait\Firebase\Factory;

class ExecuteCampaigns extends Command
{
    protected $signature = 'campaigns:execute {--force : Skip duration checks and advance immediately} {--device= : Only advance assignments for this fleet device ID}';
    protected $description = 'Advance due campaign tracks on devices. Safe to run from the scheduler, the admin page, or a phone heartbeat.';

    public function handle(): int
    {
        $force     = $this->option('force');
        $deviceId  = $this->option('device');

        // The admin page and the vendor heartbeat use this as a live health
        // signal so a stopped scheduler is visible in the command center.
        Cache::put('campaigns:last-worker-run', now()->timestamp, now()->addHours(2));

        $activeAssignments = DeviceAssignment::with(['device', 'campaign.tracks', 'campaignTrack'])
            ->whereNotNull('campaign_id')
            ->whereNotNull('campaign_track_id')
            ->where('status', 'playing')
            ->whereNotNull('started_at')
            ->when($deviceId, fn ($q) => $q->where('device_id', (int) $deviceId))
            ->get();

        // One phone can only play one campaign. If an old deploy left more
        // than one playing row behind, keep the newest and stop the rest so
        // the device cannot switch between different artists' tracks.
        $activeAssignments = $activeAssignments
            ->groupBy('device_id')
            ->map(function ($assignments) {
                $sorted = $assignments->sortByDesc('assigned_at')->values();
                $sorted->slice(1)->each(
                    fn ($stale) => $stale->update(['status' => 'stopped'])
                );

                return $sorted->first();
            })
            ->filter()
            ->values();

        // This command can be triggered by every phone heartbeat and page
        // request. Avoid initialising Firebase (and writing the usual log
        // lines) while no campaign is actually streaming.
        if ($activeAssignments->isEmpty()) {
            return 0;
        }

        $messaging = $this->getMessaging();

        if (!$messaging) {
            $this->error("CRITICAL: Firebase Messaging not initialized. Check credentials.");
            return 1;
        }

        Log::info("ExecuteCampaigns: Worker started.");
        $this->info("[" . now()->toDateTimeString() . "] Worker started.");

        $count = $activeAssignments->count();
        $countMsg = "Found {$count} active playing assignment(s).";
        $this->line("  " . $countMsg);
        Log::info("ExecuteCampaigns: " . $countMsg);

        $advanced = 0;
        foreach ($activeAssignments as $assignment) {
            if ($this->processSingleAssignment($assignment, $messaging, $force)) {
                $advanced++;
            }
        }

        if ($advanced > 0) {
            $this->info("  ✓ Advanced {$advanced} device(s).");
            Log::info("ExecuteCampaigns: Advanced {$advanced} device(s).");
        } else {
            $this->comment("  No tracks advanced.");
        }

        return 0;
    }

    private function processSingleAssignment(
        DeviceAssignment $assignment,
        mixed $messaging,
        bool $force
    ): bool {
        // The assignments page can also fire /next from its countdown. Use
        // the same lock so a track can never be advanced twice.
        $lock = Cache::lock('assignment-next:' . $assignment->id, 30);

        if (! $lock->get()) {
            return false;
        }

        try {
            return $this->processSingleAssignmentLocked($assignment, $messaging, $force);
        } finally {
            $lock->release();
        }
    }

    private function processSingleAssignmentLocked(
        DeviceAssignment $assignment,
        mixed $messaging,
        bool $force
    ): bool {
        DB::beginTransaction();
        try {
            $assignment->refresh();
            $campaign = $assignment->campaign;
            $device   = $assignment->device;

            if (!$campaign || !$device || !$device->fcm_token) {
                $msg = "Asgn #{$assignment->id}: Skipping — missing device, FCM token, or campaign.";
                $this->warn("  " . $msg);
                Log::info($msg);
                DB::rollBack();
                return false;
            }

            $tracks = $campaign->tracks()->orderBy('position_order')->get();
            if ($tracks->isEmpty()) {
                $msg = "Asgn #{$assignment->id}: Campaign has no tracks.";
                $this->warn("  " . $msg);
                Log::info($msg);
                DB::rollBack();
                return false;
            }

            // ── Track Selection ──────────────────────────────────────────
            $assignedAt = $assignment->assigned_at ?? $assignment->created_at ?? now();
            $seed = "{$assignment->device_id}_{$assignment->campaign_id}_" . (int)$assignedAt->timestamp;
            $shuffledTracks = $tracks->sortBy(fn($t) => md5($seed . $t->id))->values();

            $trackCount = $shuffledTracks->count();
            $currentIndex = (int)($assignment->shuffled_index ?? 0);
            $isInterstitial = (bool)$assignment->is_interstitial;
            $cycleCount = (int)($assignment->cycle_track_count ?? 0);

            if ($currentIndex >= $trackCount) {
                $currentIndex = 0;
            }

            // ── Timing check ────────────────────────────────────────────
            $startedAtTs   = ($assignment->started_at ?? $assignment->created_at ?? now())->timestamp;
            $nowTs         = time();
            $playedSeconds = max(0, $nowTs - $startedAtTs);

            if ($isInterstitial) {
                $duration  = (int)($campaign->interstitial_duration_seconds ?? 120);
            } else {
                $track     = $shuffledTracks->get($currentIndex);
                $duration  = $track ? (int)($track->duration_seconds ?? 180) : 180;
            }
            $threshold = $duration + 2;
            $remaining = max(0, $threshold - $playedSeconds);
            $startedAtStr = date('Y-m-d H:i:s', $startedAtTs);

            $statusMsg = "Asgn #{$assignment->id}: Played {$playedSeconds}s / {$duration}s"
                . " | Remaining: {$remaining}s"
                . " | Start(UTC): {$startedAtStr}"
                . " | Index: {$currentIndex}"
                . ($isInterstitial ? " [INTERSTITIAL]" : "")
                . " | Cycle: {$cycleCount}"
                . " | Track: " . basename($assignment->media_url ?? 'unknown');
            $this->line("  " . $statusMsg);
            Log::info($statusMsg);

            if (!$force && $playedSeconds < $threshold) {
                DB::rollBack();
                return false;
            }

            // The vendor app can be backgrounded or killed while Spotify is
            // playing, leaving its session open at 0 checkpoints. Close any
            // such session for the track that is finishing so the vendor is
            // still credited for the stream.
            $this->completeOpenVendorSessions($assignment, $device);

            // ── Determine next action ───────────────────────────────────
            $campaignMediaUrl = $campaign->interstitial_media_url;
            $interstitialInterval = $campaign->interstitial_every;

            if ($isInterstitial) {
                // Interstitial finished → resume playlist at next track
                $nextIndex = ($currentIndex < $trackCount - 1) ? $currentIndex + 1 : 0;
                $nextTrack = $shuffledTracks[$nextIndex];

                $advanceMsg = "Asgn #{$assignment->id}: >>> INTERSTITIAL DONE, resuming Track #" . ($nextIndex + 1) . ": {$nextTrack->media_url}";
                $this->info("  " . $advanceMsg);
                Log::info($advanceMsg);

                $command = \App\Http\Controllers\Api\AssignmentController::platformCommand($campaign->platform);

                $message = CloudMessage::withTarget('token', $device->fcm_token)
                    ->withData([
                        'command'          => $command,
                        'track_id'         => (string)$nextTrack->media_url,
                        'youtube_url'      => (string)$nextTrack->media_url,
                        'apple_music_url'  => (string)$nextTrack->media_url,
                        'media_url'        => (string)$nextTrack->media_url,
                        'duration_seconds' => (string)($nextTrack->duration_seconds ?? 180),
                        'action'           => 'play',
                        'platform'         => (string)$campaign->platform,
                        'assignment_id'    => (string)$assignment->id,
                        'timestamp'        => (string)time(),
                        'command_id'       => Str::uuid()->toString(),
                    ])
                    ->withAndroidConfig(['priority' => 'high', 'ttl' => '3600s'])
                    ->withApnsConfig([
                        'headers' => ['apns-priority' => '10', 'apns-push-type' => 'background'],
                        'payload' => ['aps' => ['content-available' => 1]],
                    ]);

                try {
                    $messaging->send($message);
                    Log::info("Asgn #{$assignment->id}: FCM command sent successfully.");
                } catch (\Kreait\Firebase\Exception\MessagingException $e) {
                    $errMsg = "Asgn #{$assignment->id}: Firebase send FAILED — " . $e->getMessage();
                    Log::error($errMsg);
                    $this->error("  " . $errMsg);
                    DB::rollBack();
                    return false;
                }

                $assignment->update([
                    'campaign_track_id' => (int)$nextTrack->id,
                    'shuffled_index'    => $nextIndex,
                    'cycle_track_count' => 0,
                    'is_interstitial'   => false,
                    'media_url'         => (string)$nextTrack->media_url,
                    'media_title'       => (string)($nextTrack->media_title ?? $campaign->name . ' - Track ' . ($nextIndex + 1)),
                    'started_at'        => now(),
                ]);

                $device->update(['last_seen' => now()]);

                DB::commit();
                Log::info("Asgn #{$assignment->id}: DB updated — resumed from interstitial to track #" . ($nextIndex + 1) . ".");
                return true;

            } elseif ($interstitialInterval && $campaignMediaUrl && $cycleCount >= $interstitialInterval) {
                // Play interstitial instead of next playlist track
                $advanceMsg = "Asgn #{$assignment->id}: >>> INTERSTITIAL (after {$cycleCount} tracks): {$campaignMediaUrl}";
                $this->info("  " . $advanceMsg);
                Log::info($advanceMsg);

                $command = \App\Http\Controllers\Api\AssignmentController::platformCommand($campaign->platform);

                $interstitialDuration = (int)($campaign->interstitial_duration_seconds ?? 120);

                $message = CloudMessage::withTarget('token', $device->fcm_token)
                    ->withData([
                        'command'          => $command,
                        'track_id'         => (string)$campaignMediaUrl,
                        'youtube_url'      => (string)$campaignMediaUrl,
                        'apple_music_url'  => (string)$campaignMediaUrl,
                        'media_url'        => (string)$campaignMediaUrl,
                        'duration_seconds' => (string)$interstitialDuration,
                        'action'           => 'play',
                        'platform'         => (string)$campaign->platform,
                        'assignment_id'    => (string)$assignment->id,
                        'timestamp'        => (string)time(),
                        'command_id'       => Str::uuid()->toString(),
                    ])
                    ->withAndroidConfig(['priority' => 'high', 'ttl' => '3600s'])
                    ->withApnsConfig([
                        'headers' => ['apns-priority' => '10', 'apns-push-type' => 'background'],
                        'payload' => ['aps' => ['content-available' => 1]],
                    ]);

                try {
                    $messaging->send($message);
                    Log::info("Asgn #{$assignment->id}: FCM interstitial sent successfully.");
                } catch (\Kreait\Firebase\Exception\MessagingException $e) {
                    $errMsg = "Asgn #{$assignment->id}: Firebase send FAILED — " . $e->getMessage();
                    Log::error($errMsg);
                    $this->error("  " . $errMsg);
                    DB::rollBack();
                    return false;
                }

                $assignment->update([
                    'is_interstitial'   => true,
                    'media_url'         => (string)$campaignMediaUrl,
                    'media_title'       => 'Interstitial - ' . basename($campaignMediaUrl),
                    'started_at'        => now(),
                ]);

                $device->update(['last_seen' => now()]);

                DB::commit();
                Log::info("Asgn #{$assignment->id}: DB updated — now playing interstitial.");
                return true;

            } else {
                // Normal track advance
                $nextIndex = ($currentIndex < $trackCount - 1) ? $currentIndex + 1 : 0;
                $nextTrack = $shuffledTracks[$nextIndex];

                $advanceMsg = "Asgn #{$assignment->id}: >>> ADVANCING to Track #" . ($nextIndex + 1) . ": {$nextTrack->media_url}";
                $this->info("  " . $advanceMsg);
                Log::info($advanceMsg);

                $command = \App\Http\Controllers\Api\AssignmentController::platformCommand($campaign->platform);

                $message = CloudMessage::withTarget('token', $device->fcm_token)
                    ->withData([
                        'command'          => $command,
                        'track_id'         => (string)$nextTrack->media_url,
                        'youtube_url'      => (string)$nextTrack->media_url,
                        'apple_music_url'  => (string)$nextTrack->media_url,
                        'media_url'        => (string)$nextTrack->media_url,
                        'duration_seconds' => (string)($nextTrack->duration_seconds ?? 180),
                        'action'           => 'play',
                        'platform'         => (string)$campaign->platform,
                        'assignment_id'    => (string)$assignment->id,
                        'timestamp'        => (string)time(),
                        'command_id'       => Str::uuid()->toString(),
                    ])
                    ->withAndroidConfig(['priority' => 'high', 'ttl' => '3600s'])
                    ->withApnsConfig([
                        'headers' => ['apns-priority' => '10', 'apns-push-type' => 'background'],
                        'payload' => ['aps' => ['content-available' => 1]],
                    ]);

                try {
                    $messaging->send($message);
                    Log::info("Asgn #{$assignment->id}: FCM command sent successfully.");
                } catch (\Kreait\Firebase\Exception\MessagingException $e) {
                    $errMsg = "Asgn #{$assignment->id}: Firebase send FAILED — " . $e->getMessage();
                    Log::error($errMsg);
                    $this->error("  " . $errMsg);
                    DB::rollBack();
                    return false;
                }

                $assignment->update([
                    'campaign_track_id' => (int)$nextTrack->id,
                    'shuffled_index'    => $nextIndex,
                    'cycle_track_count' => $cycleCount + 1,
                    'is_interstitial'   => false,
                    'media_url'         => (string)$nextTrack->media_url,
                    'media_title'       => (string)($nextTrack->media_title ?? $campaign->name . ' - Track ' . ($nextIndex + 1)),
                    'started_at'        => now(),
                ]);

                $device->update(['last_seen' => now()]);

                DB::commit();
                $nextTrackNum = $nextIndex + 1;
                Log::info("Asgn #{$assignment->id}: DB updated — now on track #{$nextTrackNum}.");
                return true;
            }
        } catch (\Exception $e) {
            DB::rollBack();
            $errMsg = "Asgn #{$assignment->id} EXCEPTION: " . $e->getMessage();
            $this->error("  " . $errMsg);
            Log::error($errMsg);
            return false;
        }
    }

    private function completeOpenVendorSessions(DeviceAssignment $assignment, $device): void
    {
        if (! $assignment->campaign_id || ! $device?->user?->isVendor()) {
            return;
        }

        // Allow a small clock/hand-off tolerance: the vendor app can create
        // its session just before the deploy request finishes writing
        // started_at on the assignment.
        $trackStartedAt = ($assignment->started_at ?? now()->subDay())->copy()->subSeconds(30);

        $sessions = DeviceSession::where('device_assignment_id', $assignment->id)
            ->where('status', DeviceSession::STATUS_OPEN)
            ->whereNotNull('started_at')
            ->where('started_at', '>=', $trackStartedAt)
            ->get();

        $fraud = app(FraudEngine::class);
        $maxPerDay = (int) (AppSetting::get('vendor_max_streams_per_device_per_day', 50) ?? 50);

        foreach ($sessions as $session) {
            $elapsed = max(0, now()->timestamp - $session->started_at->timestamp);

            if ($elapsed < $session->min_duration_seconds) {
                continue;
            }

            if ($fraud->hitDeviceDailyLimit($device->id, $maxPerDay)) {
                $session->update([
                    'elapsed_seconds' => $elapsed,
                    'status' => DeviceSession::STATUS_FRAUD,
                    'completed_at' => now(),
                ]);
                continue;
            }

            $checkpoints = $session->checkpoints ?? [];
            $checkpoints[] = [
                'at' => now()->toIso8601String(),
                'elapsed' => $elapsed,
                'source' => 'server_fallback',
            ];

            $session->update([
                'elapsed_seconds' => $elapsed,
                'checkpoints' => $checkpoints,
                'status' => DeviceSession::STATUS_REWARDED,
                'completed_at' => now(),
            ]);

            $fraud->incrementDeviceDailyCount($device->id);

            \App\Jobs\VendorRewardJob::dispatchSync($session->id);

            Log::info("Asgn #{$assignment->id}: completed open vendor session #{$session->id} at {$elapsed}s.");
        }
    }

    private function getMessaging(): mixed
    {
        try {
            return app(\App\Services\FirebaseMessagingService::class)->messaging();
        } catch (\Exception $e) {
            Log::error("ExecuteCampaigns: getMessaging() failed — " . $e->getMessage());
            return null;
        }
    }
}
