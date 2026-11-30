<?php

namespace App\Http\Controllers;

use App\Models\Campaign;
use App\Models\CampaignTrack;
use App\Models\Device;
use App\Models\DeviceAssignment;
use Illuminate\Http\Request;
use Illuminate\Support\Str;
use Kreait\Firebase\Messaging\CloudMessage;
use Kreait\Firebase\Factory;

class CampaignController extends Controller
{
    public function __construct()
    {
    }

    public function index()
    {
        $campaigns = Campaign::with('tracks')->withCount('assignments')->get();

        return response()->json([
            'success'   => true,
            'campaigns' => $campaigns,
        ]);
    }

    public function store(Request $request)
    {
        $request->validate([
            'name'     => 'required|string|max:255',
            'platform' => 'required|in:spotify,youtube,apple_music,tidal,iheart,audiomack',
            'tracks'   => 'required|array|min:1',
            'tracks.*.media_url'          => 'required|string',
            'tracks.*.media_title'        => 'nullable|string|max:255',
            'tracks.*.duration_seconds'   => 'nullable|integer|min:30|max:7200',
            'tracks.*.track_type'         => 'nullable|in:playlist,channel_video,similar_video',
            'channel_url'                 => 'nullable|string|max:500',
            'interstitial_every'          => 'nullable|integer|min:1|max:100',
            'interstitial_media_url'      => 'nullable|string|max:500',
            'interstitial_duration_seconds' => 'nullable|integer|min:30|max:7200',
        ]);

        $campaign = Campaign::create([
            'name'                       => $request->name,
            'platform'                   => $request->platform,
            'channel_url'                => $request->channel_url,
            'interstitial_every'         => $request->interstitial_every,
            'interstitial_media_url'     => $request->interstitial_media_url,
            'interstitial_duration_seconds' => $request->interstitial_duration_seconds ?? 120,
        ]);

        foreach ($request->tracks as $i => $trackData) {
            CampaignTrack::create([
                'campaign_id'      => $campaign->id,
                'media_url'        => $trackData['media_url'],
                'media_title'      => $trackData['media_title'] ?? null,
                'position_order'   => $i,
                'duration_seconds' => $trackData['duration_seconds'] ?? 180,
                'track_type'       => $trackData['track_type'] ?? 'playlist',
            ]);
        }

        return response()->json([
            'success'  => true,
            'message'  => 'Campaign created with ' . count($request->tracks) . ' tracks',
            'campaign' => $campaign->load('tracks'),
        ]);
    }

    public function update(Request $request, Campaign $campaign)
    {
        $request->validate([
            'name'     => 'sometimes|string|max:255',
            'platform' => 'sometimes|in:spotify,youtube,apple_music,tidal,iheart,audiomack',
            'tracks'   => 'sometimes|array|min:1',
            'tracks.*.media_url'          => 'required_with:tracks|string',
            'tracks.*.media_title'        => 'nullable|string|max:255',
            'tracks.*.duration_seconds'   => 'nullable|integer|min:30|max:7200',
            'tracks.*.track_type'         => 'nullable|in:playlist,channel_video,similar_video',
            'channel_url'                 => 'nullable|string|max:500',
            'interstitial_every'          => 'nullable|integer|min:1|max:100',
            'interstitial_media_url'      => 'nullable|string|max:500',
            'interstitial_duration_seconds' => 'nullable|integer|min:30|max:7200',
        ]);

        if ($request->has('name')) {
            $campaign->name = $request->name;
        }
        if ($request->has('platform')) {
            $campaign->platform = $request->platform;
        }
        if ($request->has('channel_url')) {
            $campaign->channel_url = $request->channel_url;
        }
        if ($request->has('interstitial_every')) {
            $campaign->interstitial_every = $request->interstitial_every;
        }
        if ($request->has('interstitial_media_url')) {
            $campaign->interstitial_media_url = $request->interstitial_media_url;
        }
        if ($request->has('interstitial_duration_seconds')) {
            $campaign->interstitial_duration_seconds = $request->interstitial_duration_seconds;
        }
        $campaign->save();

        // If tracks are provided, replace them all
        if ($request->has('tracks')) {
            $campaign->tracks()->delete();
            foreach ($request->tracks as $i => $trackData) {
                CampaignTrack::create([
                    'campaign_id'      => $campaign->id,
                    'media_url'        => $trackData['media_url'],
                    'media_title'      => $trackData['media_title'] ?? null,
                    'position_order'   => $i,
                    'duration_seconds' => $trackData['duration_seconds'] ?? 180,
                    'track_type'       => $trackData['track_type'] ?? 'playlist',
                ]);
            }
        }

        return response()->json([
            'success'  => true,
            'message'  => 'Campaign updated',
            'campaign' => $campaign->load('tracks'),
        ]);
    }

    public function destroy(Campaign $campaign)
    {
        $this->stopCampaignAssignments($campaign);

        $campaign->delete();

        return response()->json([
            'success' => true,
            'message' => 'Campaign deleted',
        ]);
    }

    public function bulkDestroy(Request $request)
    {
        $ids = $request->input('ids', []);
        if (empty($ids)) {
            return response()->json(['success' => false, 'message' => 'No campaigns selected'], 422);
        }

        $campaigns = Campaign::whereIn('id', $ids)->get();
        $count = 0;

        foreach ($campaigns as $campaign) {
            $this->stopCampaignAssignments($campaign);
            $campaign->delete();
            $count++;
        }

        return response()->json([
            'success' => true,
            'message' => "{$count} campaign(s) deleted",
        ]);
    }

    private function stopCampaignAssignments(Campaign $campaign)
    {
        $activeAssignments = DeviceAssignment::with('device')
            ->where('campaign_id', $campaign->id)
            ->whereIn('status', ['pending', 'playing', 'paused'])
            ->get();

        $messaging = $this->getMessaging();

        foreach ($activeAssignments as $assignment) {
            $device = $assignment->device;
            if ($device && $device->fcm_token) {
                try {
                    if ($messaging) {
                        $message = CloudMessage::withTarget('token', $device->fcm_token)
                            ->withData([
                                'command'       => 'stop',
                                'action'        => 'stop',
                                'assignment_id' => (string) $assignment->id,
                                'timestamp'     => (string) now()->timestamp,
                                'command_id'    => Str::uuid()->toString(),
                            ])
                            ->withAndroidConfig(['priority' => 'high']);
                        $messaging->send($message);
                    }
                } catch (\Exception $e) {}
            }
            $assignment->update(['status' => 'stopped']);
        }

        // Reset device statuses
        $deviceIds = $activeAssignments->pluck('device_id')->unique();
        foreach ($deviceIds as $deviceId) {
            $device = Device::find($deviceId);
            if ($device && $device->assignments()->active()->count() === 0) {
                $device->update(['status' => 'online']);
            }
        }
    }

    public function deploy(Request $request, Campaign $campaign)
    {
        $request->validate([
            'device_ids' => 'required|array|min:1',
            'device_ids.*' => 'exists:devices,id',
        ]);

        $tracks = $campaign->tracks()->orderBy('position_order')->get();
        if ($tracks->isEmpty()) {
            return response()->json([
                'success' => false,
                'message' => 'Campaign has no tracks',
            ], 422);
        }

        $sendResults = ['successful' => 0, 'failed' => 0, 'errors' => []];
        $assignments = [];

        $deviceIds = $request->device_ids;

        foreach ($deviceIds as $deviceId) {
            $device = Device::find($deviceId);
            if (!$device || !$device->fcm_token) continue;

            // Stop any existing active assignments for this device
            DeviceAssignment::where('device_id', $device->id)
                ->whereIn('status', ['pending', 'playing', 'paused'])
                ->update(['status' => 'stopped']);

            // Compute per-device deterministic shuffle (same seed formula as ExecuteCampaigns)
            $assignedAt = now();
            $seed = "{$device->id}_{$campaign->id}_" . (int)$assignedAt->timestamp;
            $shuffledTracks = $tracks->sortBy(fn($t) => md5($seed . $t->id))->values();

            // Pick random starting track for each device
            $startIndex = abs(crc32($seed . '_start')) % $shuffledTracks->count();
            $firstTrack = $shuffledTracks[$startIndex];

            // Create assignment
            $assignment = DeviceAssignment::create([
                'device_id'         => $device->id,
                'campaign_id'       => $campaign->id,
                'campaign_track_id' => $firstTrack->id,
                'shuffled_index'    => $startIndex,
                'cycle_track_count' => 0,
                'is_interstitial'   => false,
                'platform'          => $campaign->platform,
                'media_url'         => $firstTrack->media_url,
                'media_title'       => $firstTrack->media_title ?? $campaign->name . ' - ' . $firstTrack->media_url,
                'status'            => 'pending',
                'assigned_at'       => $assignedAt,
            ]);

            // Send FCM to start playing first track
            try {
                $command = \App\Http\Controllers\Api\AssignmentController::platformCommand($campaign->platform);

                $message = CloudMessage::withTarget('token', $device->fcm_token)
                    ->withData([
                        'command'       => $command,
                        'track_id'        => $firstTrack->media_url,
                        'youtube_url'     => $firstTrack->media_url,
                        'apple_music_url' => $firstTrack->media_url,
                        'media_url'       => $firstTrack->media_url,
                        'media_title'     => (string) ($firstTrack->media_title ?? ''),
                        'duration_seconds' => (string) ($firstTrack->duration_seconds ?? 180),
                        'proxy_url'       => (string)($device->proxy_url ?? ''),
                        'action'          => 'play',
                        'platform'        => $campaign->platform,
                        'assignment_id'   => (string) $assignment->id,
                        'timestamp'       => (string) now()->timestamp,
                        'command_id'    => Str::uuid()->toString(),
                    ])
                    ->withAndroidConfig(['priority' => 'high', 'ttl' => '3600s'])
                    ->withApnsConfig([
                        'headers' => ['apns-priority' => '10', 'apns-push-type' => 'background'],
                        'payload' => ['aps' => ['content-available' => 1]]
                    ]);

                $messaging = $this->getMessaging();
                if (!$messaging) throw new \Exception("Firebase Messaging initialization failed.");
                $messaging->send($message);

                // Vendor phones confirm the start via the session endpoint.
                // Keeping the assignment pending until then lets the app pull
                // it on its next launch/heartbeat if this push is lost.
                $isVendorDevice = (bool) $device->user?->isVendor();

                $assignment->update([
                    'status' => $isVendorDevice ? 'pending' : 'playing',
                    'started_at' => $isVendorDevice ? null : now(),
                ]);
                $device->update(['status' => 'streaming', 'last_seen' => now()]);
                $sendResults['successful']++;
                $assignments[] = $assignment;
            } catch (\Exception $e) {
                $errorText = $e->getMessage();

                // A dead token must be refreshed by the phone. Clearing it
                // makes the next heartbeat return re_register=true.
                if ((bool) $device->user?->isVendor()
                    && (stripos($errorText, 'unregistered') !== false
                        || stripos($errorText, 'not found') !== false
                        || stripos($errorText, 'registration token') !== false)) {
                    $device->update(['fcm_token' => null]);
                }

                // Keep vendor work pending so the app can pull it on reconnect.
                $assignment->update([
                    'status' => $device->user?->isVendor() ? 'pending' : 'failed',
                ]);
                $sendResults['failed']++;
                $sendResults['errors'][] = [
                    'device_id' => $device->id,
                    'error'     => $errorText,
                ];
            }
        }

        $retryNote = $sendResults['failed'] > 0
            ? " {$sendResults['failed']} device(s) are pending and will start when they next reconnect."
            : '';

        return response()->json([
            'success'     => true,
            'message'     => "Campaign '{$campaign->name}' deployed to {$sendResults['successful']} device(s)." . $retryNote,
            'assignments' => $assignments,
            'stats'       => $sendResults,
        ]);
    }

    private function getMessaging()
    {
        try {
            return app(\App\Services\FirebaseMessagingService::class)->messaging();
        } catch (\Exception $e) {
            return null;
        }
    }
}
