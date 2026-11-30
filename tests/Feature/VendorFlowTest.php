<?php

namespace Tests\Feature;

use App\Console\Commands\ExecuteCampaigns;
use App\Jobs\VendorRewardJob;
use App\Models\Campaign;
use App\Models\Device;
use App\Models\DeviceAssignment;
use App\Models\DeviceSession;
use App\Models\StreamPlay;
use App\Models\Track;
use App\Models\User;
use App\Models\UserDevice;
use App\Models\WalletTransaction;
use App\Services\VendorDeviceService;
use App\Services\VendorSessionService;
use App\Services\WalletService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Cache;
use Tests\TestCase;

class VendorFlowTest extends TestCase
{
    use RefreshDatabase;

    private string $vendorToken = '';

    private array $tokens = [];

    private function seedBase(): void
    {
        $this->seed(\Database\Seeders\AudioReachSeeder::class);
    }

    private function registerVendor(string $email = 'vendor@example.com'): User
    {
        $this->postJson('/api/v1/auth/register', [
            'name' => 'Grace Vendor',
            'email' => $email,
            'password' => 'password123',
            'password_confirmation' => 'password123',
            'role' => 'vendor',
        ])->assertCreated();

        return User::where('email', $email)->firstOrFail();
    }

    private function vendorToken(User $user): string
    {
        if (isset($this->tokens[$user->email])) {
            return $this->tokens[$user->email];
        }

        $entry = Cache::get('email_verify:'.$user->email);
        $this->assertNotNull($entry, 'Verification code missing for '.$user->email);

        $token = $this->postJson('/api/v1/auth/verify-email', [
            'email' => $user->email,
            'code' => $entry['code'],
        ])->json('token');

        $this->tokens[$user->email] = $token;

        return $token;
    }

    private function registerVendorDevice(
        User $user,
        string $fingerprint = 'fp-vendor-1',
        string $token = 'fcm-vendor-1',
        ?string $model = null,
        ?string $osVersion = null,
    ): Device {
        $payload = [
            'fingerprint' => $fingerprint,
            'fcm_token' => $token,
            'platform' => 'android',
            'app_version' => '1.0.0',
        ];

        if ($model !== null) {
            $payload['model'] = $model;
        }

        if ($osVersion !== null) {
            $payload['os_version'] = $osVersion;
        }

        $this->postJson(
            '/api/v1/device/register',
            $payload,
            ['Authorization' => 'Bearer '.$this->vendorToken($user)],
        )->assertOk();

        return Device::where('device_id', 'user-'.$fingerprint)->firstOrFail();
    }

    private function makeTrack(): Track
    {
        $artist = User::firstOrCreate(
            ['email' => 'artist@example.com'],
            ['name' => 'Artist', 'role' => User::ROLE_ARTIST, 'password' => bcrypt('password123')]
        );

        $package = \App\Models\CampaignPackage::create([
            'name' => 'Pack',
            'price_ngn' => 30000,
            'listen_target' => 100,
            'review_target' => 50,
            'margin_pct' => 35,
        ]);

        return Track::create([
            'artist_id' => $artist->id,
            'package_id' => $package->id,
            'title' => 'Vendor Single',
            'artist_name' => 'Artist',
            'platform' => 'youtube',
            'media_url' => 'https://www.youtube.com/watch?v=v123',
            'genre' => 'afrobeats',
            'duration_seconds' => 30,
            'status' => Track::STATUS_LIVE,
            'payment_reference' => 'TR-V-'.strtoupper(uniqid()),
            'amount_paid_ngn' => 30000,
            'stream_budget' => 5,
            'approved_at' => now(),
        ]);
    }

    private function makeAssignment(Device $device, Track $track): DeviceAssignment
    {
        return DeviceAssignment::create([
            'device_id' => $device->id,
            'track_id' => $track->id,
            'platform' => $track->platform,
            'media_url' => $track->media_url,
            'media_title' => $track->title,
            'status' => 'playing',
            'assigned_at' => now(),
            'started_at' => now(),
        ]);
    }

    private function playOutSession(Device $device, DeviceAssignment $assignment, int $elapsed = 45): int
    {
        $this->postJson("/api/v1/vendor/sessions/{$assignment->id}/start", [], [
            'Authorization' => 'Bearer '.$this->vendorToken,
        ])->assertCreated();

        // Simulate real wall-clock time having passed so the too-fast gate
        // does not trip, and record the required two checkpoints. The track
        // was assigned before the session started, so keep that ordering.
        DeviceSession::where('device_assignment_id', $assignment->id)->update([
            'started_at' => now()->subSeconds($elapsed + 5),
        ]);
        $assignment->update(['started_at' => now()->subSeconds($elapsed + 15)]);

        $this->postJson("/api/v1/vendor/sessions/{$assignment->id}/checkpoint", [
            'elapsed_seconds' => 15,
            'verified_seconds' => 15,
            'playback_status' => 'verified',
            'account_hint' => 'premium',
        ], ['Authorization' => 'Bearer '.$this->vendorToken])->assertOk();

        $this->postJson("/api/v1/vendor/sessions/{$assignment->id}/checkpoint", [
            'elapsed_seconds' => $elapsed,
            'verified_seconds' => $elapsed,
            'playback_status' => 'verified',
            'account_hint' => 'premium',
        ], ['Authorization' => 'Bearer '.$this->vendorToken])->assertOk();

        $this->postJson("/api/v1/vendor/sessions/{$assignment->id}/complete", [], [
            'Authorization' => 'Bearer '.$this->vendorToken,
        ])->assertCreated();

        return DeviceSession::where('device_assignment_id', $assignment->id)->value('id');
    }

    // ── Account & device linking ────────────────────────────────────────

    public function test_vendor_can_register_verify_and_login(): void
    {
        $this->seedBase();
        $vendor = $this->registerVendor();

        $this->assertTrue($vendor->isVendor());

        $this->vendorToken($vendor);

        $payload = $this->postJson('/api/v1/auth/login', [
            'email' => $vendor->email,
            'password' => 'password123',
        ])->assertOk()->json();

        $this->assertSame('vendor', $payload['user']['role']);
        $this->assertTrue($payload['user']['vendor']);

        $me = $this->getJson('/api/v1/me', [
            'Authorization' => 'Bearer '.$payload['token'],
        ])->assertOk()->json();

        $this->assertSame('vendor', $me['user']['role']);
    }

    public function test_listener_can_still_login(): void
    {
        $this->seedBase();
        $listener = User::create([
            'name' => 'Listener',
            'email' => 'my-listener@example.com',
            'password' => bcrypt('password123'),
            'role' => User::ROLE_LISTENER,
            'status' => 'active',
        ]);
        $listener->forceFill(['email_verified_at' => now()])->save();

        $resp = $this->postJson('/api/v1/auth/login', [
            'email' => $listener->email,
            'password' => 'password123',
        ])->assertOk();
    }

    public function test_device_register_creates_fleet_device_under_vendor(): void
    {
        $this->seedBase();
        $vendor = $this->registerVendor();
        $this->vendorToken = $this->vendorToken($vendor);

        $this->postJson('/api/v1/device/register', [
            'fingerprint' => 'fp-vendor-1',
            'fcm_token' => 'fcm-vendor-1',
            'platform' => 'android',
        ], ['Authorization' => 'Bearer '.$this->vendorToken])->assertOk();

        $this->assertDatabaseHas('user_devices', ['fingerprint' => 'fp-vendor-1', 'user_id' => $vendor->id]);

        $fleet = Device::where('device_id', 'user-fp-vendor-1')->first();
        $this->assertNotNull($fleet);
        $this->assertSame($vendor->id, $fleet->user_id);
        $this->assertSame('fcm-vendor-1', $fleet->fcm_token);
        $this->assertSame('online', $fleet->status);
    }

    public function test_register_recovers_when_soft_deleted_device_holds_the_token(): void
    {
        $this->seedBase();
        $vendor = $this->registerVendor();
        $this->vendorToken = $this->vendorToken($vendor);

        // A device that was removed from the command center still occupies the
        // unique fcm_token index because soft-deleted rows are not cleared.
        $removed = $this->registerVendorDevice($vendor, 'fp-removed', 'fcm-shared-token');
        $removed->delete();

        $this->postJson('/api/v1/device/register', [
            'fingerprint' => 'fp-replacement',
            'fcm_token' => 'fcm-shared-token',
            'platform' => 'android',
            'app_version' => '1.1.0',
        ], ['Authorization' => 'Bearer '.$this->vendorToken])->assertOk();

        $replacement = Device::where('device_id', 'user-fp-replacement')->first();
        $this->assertNotNull($replacement);
        $this->assertSame('fcm-shared-token', $replacement->fcm_token);
        $this->assertNull($removed->fresh()->fcm_token);
    }

    public function test_registration_succeeds_even_when_fleet_mirroring_fails(): void
    {
        $this->seedBase();
        $vendor = $this->registerVendor();
        $this->vendorToken = $this->vendorToken($vendor);

        $this->mock(VendorDeviceService::class, function ($mock) {
            $mock->shouldReceive('syncFleetDevice')
                ->andThrow(new \RuntimeException('mirror failed'));
        });

        $this->postJson('/api/v1/device/register', [
            'fingerprint' => 'fp-mirror-fail',
            'fcm_token' => 'fcm-mirror-fail',
            'platform' => 'android',
            'app_version' => '1.1.0',
        ], ['Authorization' => 'Bearer '.$this->vendorToken])->assertOk();

        // The phone still saves its identity and can start heartbeating, so
        // the next heartbeat can repair the missing fleet row.
        $this->assertDatabaseHas('user_devices', [
            'fingerprint' => 'fp-mirror-fail',
            'user_id' => $vendor->id,
        ]);
    }

    public function test_vendor_devices_list_and_rename(): void
    {
        $this->seedBase();
        $vendor = $this->registerVendor();
        $this->vendorToken = $this->vendorToken($vendor);
        $device = $this->registerVendorDevice($vendor, 'fp-vendor-2', 'fcm-vendor-2');

        $this->postJson('/api/v1/device/heartbeat', [
            'fingerprint' => 'fp-vendor-2',
        ], ['Authorization' => 'Bearer '.$this->vendorToken])->assertOk();

        $list = $this->getJson('/api/v1/vendor/devices', [
            'Authorization' => 'Bearer '.$this->vendorToken,
        ])->assertOk()->json();

        $this->assertSame(1, $list['summary']['total_devices']);
        $this->assertSame(1, $list['summary']['online_devices']);
        $this->assertSame($device->id, $list['devices'][0]['id']);

        $this->putJson("/api/v1/vendor/devices/{$device->id}", [
            'name' => 'Shop phone',
        ], ['Authorization' => 'Bearer '.$this->vendorToken])->assertOk();

        $this->assertSame('Shop phone', $device->fresh()->name);
    }

    public function test_vendor_devices_are_scoped_to_the_current_phone(): void
    {
        $this->seedBase();
        $vendor = $this->registerVendor();
        $this->vendorToken = $this->vendorToken($vendor);

        $phoneA = $this->registerVendorDevice(
            $vendor,
            'fp-phone-a',
            'fcm-phone-a',
            'Pixel 8',
            'Android 15',
        );
        $phoneB = $this->registerVendorDevice(
            $vendor,
            'fp-phone-b',
            'fcm-phone-b',
            'iPhone 15',
            'iOS 18',
        );

        // Every phone gets its own default name, even on the same fleet.
        $this->assertNotSame($phoneA->name, $phoneB->name);
        $this->assertStringContainsString('Pixel 8', $phoneA->name);
        $this->assertStringContainsString('iPhone 15', $phoneB->name);

        $scoped = $this->getJson('/api/v1/vendor/devices?fingerprint=fp-phone-a', [
            'Authorization' => 'Bearer '.$this->vendorToken,
        ])->assertOk()->json();

        $this->assertSame(1, $scoped['summary']['total_devices']);
        $this->assertSame($phoneA->id, $scoped['devices'][0]['id']);
        $this->assertTrue($scoped['devices'][0]['is_current_device']);
        $this->assertSame('Pixel 8', $scoped['devices'][0]['model']);
        $this->assertSame('Android 15', $scoped['devices'][0]['os_version']);

        $fleet = $this->getJson('/api/v1/vendor/devices', [
            'Authorization' => 'Bearer '.$this->vendorToken,
        ])->assertOk()->json();

        $this->assertSame(2, $fleet['summary']['total_devices']);
        $this->assertCount(2, array_unique(array_column($fleet['devices'], 'name')));

        $fleetWithCurrent = $this->getJson(
            '/api/v1/vendor/devices?fingerprint=fp-phone-a&fleet=1',
            ['Authorization' => 'Bearer '.$this->vendorToken],
        )->assertOk()->json();

        $this->assertSame(2, $fleetWithCurrent['summary']['total_devices']);
        $this->assertCount(1, array_filter(array_column($fleetWithCurrent['devices'], 'is_current_device')));
    }

    public function test_custom_device_name_survives_re_registration(): void
    {
        $this->seedBase();
        $vendor = $this->registerVendor();
        $this->vendorToken = $this->vendorToken($vendor);
        $device = $this->registerVendorDevice($vendor, 'fp-custom-name', 'fcm-custom-name', 'Pixel 8');

        $device->update(['name' => 'Shop phone']);

        $this->postJson('/api/v1/device/register', [
            'fingerprint' => 'fp-custom-name',
            'fcm_token' => 'fcm-custom-name',
            'platform' => 'android',
            'app_version' => '1.0.0',
            'model' => 'Pixel 8',
        ], ['Authorization' => 'Bearer '.$this->vendorToken])->assertOk();

        $this->assertSame('Shop phone', $device->fresh()->name);
    }

    public function test_device_name_upgrades_from_suffix_only_to_model(): void
    {
        $this->seedBase();
        $vendor = $this->registerVendor();
        $this->vendorToken = $this->vendorToken($vendor);

        // An older app version registers without model metadata.
        $device = $this->registerVendorDevice($vendor, 'fp-old-app', 'fcm-old-app');
        $this->assertStringNotContainsString('Pixel 8', $device->name);

        $this->postJson('/api/v1/device/register', [
            'fingerprint' => 'fp-old-app',
            'fcm_token' => 'fcm-old-app',
            'platform' => 'android',
            'app_version' => '1.1.0',
            'model' => 'Pixel 8',
        ], ['Authorization' => 'Bearer '.$this->vendorToken])->assertOk();

        $this->assertStringContainsString('Pixel 8', $device->fresh()->name);
    }

    public function test_generic_device_names_are_backfilled_with_unique_suffixes(): void
    {
        $this->seedBase();
        $vendor = $this->registerVendor();

        $first = Device::create([
            'user_id' => $vendor->id,
            'name' => "Grace Vendor's phone",
            'device_id' => 'user-fp-backfill-a',
            'fcm_token' => 'fcm-backfill-a',
            'status' => 'online',
            'last_seen' => now(),
        ]);
        $second = Device::create([
            'user_id' => $vendor->id,
            'name' => "Grace Vendor's phone",
            'device_id' => 'user-fp-backfill-b',
            'fcm_token' => 'fcm-backfill-b',
            'status' => 'online',
            'last_seen' => now(),
        ]);

        $listener = User::create([
            'name' => 'Listener Person',
            'email' => 'backfill-listener@example.com',
            'password' => bcrypt('password123'),
            'role' => User::ROLE_LISTENER,
            'status' => 'active',
        ]);
        $listenerDevice = Device::create([
            'user_id' => $listener->id,
            'name' => "Listener Person's phone",
            'device_id' => 'user-fp-backfill-listener',
            'fcm_token' => 'fcm-backfill-listener',
            'status' => 'online',
            'last_seen' => now(),
        ]);

        $updated = app(VendorDeviceService::class)->backfillNames();

        $this->assertSame(2, $updated);
        $this->assertNotSame($first->fresh()->name, $second->fresh()->name);
        $this->assertStringContainsString("Grace Vendor's phone", $first->fresh()->name);

        // Listener rental devices are not part of the vendor fleet.
        $this->assertSame("Listener Person's phone", $listenerDevice->fresh()->name);

        // Running again is a no-op: the suffix names are stable.
        $this->assertSame(0, app(VendorDeviceService::class)->backfillNames());
    }

    public function test_heartbeat_self_heal_uses_model_for_unique_name(): void
    {
        $this->seedBase();
        $vendor = $this->registerVendor();
        $this->vendorToken = $this->vendorToken($vendor);
        $device = $this->registerVendorDevice($vendor, 'fp-self-heal-model', 'fcm-self-heal-model', 'Pixel 8');

        $device->delete();

        $this->postJson('/api/v1/device/heartbeat', [
            'fingerprint' => 'fp-self-heal-model',
            'model' => 'Pixel 8',
            'os_version' => 'Android 15',
        ], ['Authorization' => 'Bearer '.$this->vendorToken])->assertOk();

        $fleet = Device::where('device_id', 'user-fp-self-heal-model')->firstOrFail();
        $this->assertStringContainsString('Pixel 8', $fleet->name);
        $this->assertSame('Android 15', $fleet->metadata['os_version']);
    }

    public function test_vendor_cannot_rename_foreign_device(): void
    {
        $this->seedBase();
        $vendorA = $this->registerVendor();
        $vendorB = $this->registerVendor('other@example.com');
        $this->vendorToken = $this->vendorToken($vendorA);

        $device = $this->registerVendorDevice($vendorB, 'fp-other', 'fcm-other');

        // The guard caches the resolved user between requests inside one test,
        // so forget it before switching the acting vendor.
        $this->app['auth']->forgetGuards();

        $this->putJson("/api/v1/vendor/devices/{$device->id}", [
            'name' => 'Hijacked',
        ], ['Authorization' => 'Bearer '.$this->vendorToken])->assertForbidden();

        $this->assertNotSame('Hijacked', $device->fresh()->name);
    }

    // ── Session flow ────────────────────────────────────────────────────

    public function test_session_happy_path_rewards_vendor_wallet(): void
    {
        $this->seedBase();
        $vendor = $this->registerVendor();
        $this->vendorToken = $this->vendorToken($vendor);
        $device = $this->registerVendorDevice($vendor);
        $track = $this->makeTrack();
        $assignment = $this->makeAssignment($device, $track);

        $sessionId = $this->playOutSession($device, $assignment);

        $this->assertSame('rewarded', DeviceSession::find($sessionId)->status);
        $this->assertSame(1, Device::find($device->id)->total_streams);
        $this->assertEqualsWithDelta(0.001, Device::find($device->id)->total_earned, 0.0000001);
        $this->assertSame(1, $track->fresh()->streams_served);

        $play = StreamPlay::where('device_assignment_id', $assignment->id)->first();
        $this->assertNotNull($play);
        $this->assertEqualsWithDelta(0.001, $play->reward_amount, 0.0000001);

        $this->assertEqualsWithDelta(0.001, (new WalletService)->balance($vendor->fresh()), 0.0000001);

        // Earnings record shows the rewarded stream.
        $earnings = $this->getJson('/api/v1/vendor/earnings', [
            'Authorization' => 'Bearer '.$this->vendorToken,
        ])->assertOk()->json();

        $this->assertSame(1, $earnings['summary']['total_streams']);
        $this->assertEqualsWithDelta(0.001, $earnings['summary']['total_earned'], 0.0000001);
        $this->assertSame('Vendor Single', $earnings['streams'][0]['media_title']);
    }

    public function test_complete_before_min_duration_is_rejected(): void
    {
        $this->seedBase();
        $vendor = $this->registerVendor();
        $this->vendorToken = $this->vendorToken($vendor);
        $device = $this->registerVendorDevice($vendor);
        $assignment = $this->makeAssignment($device, $this->makeTrack());

        $this->postJson("/api/v1/vendor/sessions/{$assignment->id}/start", [], [
            'Authorization' => 'Bearer '.$this->vendorToken,
        ])->assertCreated();

        $this->postJson("/api/v1/vendor/sessions/{$assignment->id}/complete", [], [
            'Authorization' => 'Bearer '.$this->vendorToken,
        ])->assertStatus(422);

        $this->assertDatabaseMissing('stream_plays', ['device_assignment_id' => $assignment->id]);
    }

    public function test_campaign_assignment_stays_playing_after_vendor_session_completes(): void
    {
        $this->seedBase();
        $vendor = $this->registerVendor('campaign-vendor@example.com');
        $this->vendorToken = $this->vendorToken($vendor);
        $device = $this->registerVendorDevice($vendor, 'fp-campaign-vendor', 'fcm-campaign-vendor');

        $campaign = Campaign::create([
            'name' => 'Vendor Campaign',
            'platform' => 'spotify',
            'is_active' => true,
        ]);

        $assignment = DeviceAssignment::create([
            'device_id' => $device->id,
            'campaign_id' => $campaign->id,
            'platform' => 'spotify',
            'media_url' => 'https://open.spotify.com/track/example',
            'status' => 'playing',
            'assigned_at' => now(),
            'started_at' => now(),
        ]);

        $this->playOutSession($device, $assignment);

        // The vendor session is rewarded, but the campaign assignment must
        // remain active so the worker can advance to the next track.
        $this->assertSame('playing', $assignment->fresh()->status);
        $this->assertDatabaseHas('stream_plays', ['device_assignment_id' => $assignment->id]);
    }

    public function test_each_campaign_track_session_earns_a_separate_reward(): void
    {
        $this->seedBase();
        $vendor = $this->registerVendor('multi-track-vendor@example.com');
        $this->vendorToken = $this->vendorToken($vendor);
        $device = $this->registerVendorDevice($vendor, 'fp-multi-track', 'fcm-multi-track');

        $campaign = Campaign::create([
            'name' => 'Looping Campaign',
            'platform' => 'spotify',
            'is_active' => true,
        ]);

        $assignment = DeviceAssignment::create([
            'device_id' => $device->id,
            'campaign_id' => $campaign->id,
            'platform' => 'spotify',
            'media_url' => 'https://open.spotify.com/track/first',
            'media_title' => 'First Track',
            'status' => 'playing',
            'assigned_at' => now(),
            'started_at' => now(),
        ]);

        $this->playOutSession($device, $assignment);

        // Simulate the campaign worker advancing to the next track.
        $assignment->update([
            'media_url' => 'https://open.spotify.com/track/second',
            'media_title' => 'Second Track',
            'started_at' => now(),
        ]);

        $this->playOutSession($device, $assignment);

        $this->assertSame(2, StreamPlay::where('device_assignment_id', $assignment->id)->count());
        $this->assertEqualsWithDelta(0.002, (new WalletService)->balance($vendor->fresh()), 0.0000001);
    }

    public function test_track_advance_rejects_an_open_vendor_session_without_playback_proof(): void
    {
        $this->seedBase();
        $vendor = $this->registerVendor('fallback-vendor@example.com');
        $this->vendorToken = $this->vendorToken($vendor);
        $device = $this->registerVendorDevice($vendor, 'fp-fallback', 'fcm-fallback');

        $campaign = Campaign::create([
            'name' => 'Fallback Campaign',
            'platform' => 'spotify',
            'is_active' => true,
        ]);

        $assignment = DeviceAssignment::create([
            'device_id' => $device->id,
            'campaign_id' => $campaign->id,
            'platform' => 'spotify',
            'media_url' => 'https://open.spotify.com/track/fallback',
            'media_title' => 'Fallback Track',
            'status' => 'playing',
            'assigned_at' => now(),
            'started_at' => now()->subSeconds(70),
        ]);

        $session = DeviceSession::create([
            'vendor_id' => $vendor->id,
            'device_id' => $device->id,
            'device_assignment_id' => $assignment->id,
            'min_duration_seconds' => 30,
            'elapsed_seconds' => 0,
            'verified_seconds' => 0,
            'checkpoints' => [],
            'status' => DeviceSession::STATUS_OPEN,
            'started_at' => now()->subSeconds(60),
        ]);

        $command = app(ExecuteCampaigns::class);
        $method = new \ReflectionMethod($command, 'completeOpenVendorSessions');
        $method->setAccessible(true);
        $method->invoke($command, $assignment, $device);

        $this->assertSame(DeviceSession::STATUS_UNVERIFIED, $session->fresh()->status);
        $this->assertDatabaseMissing('stream_plays', ['device_session_id' => $session->id]);
        $this->assertSame(0, (new WalletService)->balance($vendor->fresh()));
    }

    public function test_low_checkpoints_and_too_fast_completion_flagged_fraud(): void
    {
        $this->seedBase();
        $vendor = $this->registerVendor();
        $this->vendorToken = $this->vendorToken($vendor);
        $device = $this->registerVendorDevice($vendor);
        $assignment = $this->makeAssignment($device, $this->makeTrack());

        $this->postJson("/api/v1/vendor/sessions/{$assignment->id}/start", [], [
            'Authorization' => 'Bearer '.$this->vendorToken,
        ])->assertCreated();

        // Only ONE checkpoint, elapsed >= min, but wall-clock still near-zero.
        $this->postJson("/api/v1/vendor/sessions/{$assignment->id}/checkpoint", [
            'elapsed_seconds' => 30,
            'verified_seconds' => 30,
            'playback_status' => 'verified',
            'account_hint' => 'premium',
        ], ['Authorization' => 'Bearer '.$this->vendorToken])->assertOk();

        $response = $this->postJson("/api/v1/vendor/sessions/{$assignment->id}/complete", [], [
            'Authorization' => 'Bearer '.$this->vendorToken,
        ])->assertStatus(422)->json();

        $this->assertArrayHasKey('flags', $response);
        $this->assertContains('missing_checkpoints', $response['flags']);
        $this->assertContains('too_fast', $response['flags']);

        $session = DeviceSession::where('device_assignment_id', $assignment->id)->firstOrFail();
        $this->assertSame('fraud', $session->status);
        $this->assertDatabaseMissing('stream_plays', ['device_assignment_id' => $assignment->id]);
        $this->assertSame(0, (new WalletService)->balance($vendor->fresh()));
    }

    public function test_free_or_ad_interrupted_playback_is_never_rewarded(): void
    {
        $this->seedBase();
        $vendor = $this->registerVendor('free-account-vendor@example.com');
        $this->vendorToken = $this->vendorToken($vendor);
        $device = $this->registerVendorDevice($vendor, 'fp-free-account', 'fcm-free-account');
        $assignment = $this->makeAssignment($device, $this->makeTrack());

        $this->postJson("/api/v1/vendor/sessions/{$assignment->id}/start", [], [
            'Authorization' => 'Bearer '.$this->vendorToken,
        ])->assertCreated();

        DeviceSession::where('device_assignment_id', $assignment->id)->update([
            'started_at' => now()->subSeconds(50),
        ]);
        $assignment->update(['started_at' => now()->subSeconds(60)]);

        $this->postJson("/api/v1/vendor/sessions/{$assignment->id}/checkpoint", [
            'elapsed_seconds' => 45,
            'verified_seconds' => 30,
            'playback_status' => 'ads',
            'account_hint' => 'free_or_ads',
        ], ['Authorization' => 'Bearer '.$this->vendorToken])->assertOk();

        $this->postJson("/api/v1/vendor/sessions/{$assignment->id}/complete", [], [
            'Authorization' => 'Bearer '.$this->vendorToken,
        ])->assertStatus(422);

        $session = DeviceSession::where('device_assignment_id', $assignment->id)->firstOrFail();
        $this->assertSame(DeviceSession::STATUS_UNVERIFIED, $session->status);
        $this->assertDatabaseMissing('stream_plays', ['device_assignment_id' => $assignment->id]);
        $this->assertSame(0, (new WalletService)->balance($vendor->fresh()));
    }

    public function test_daily_per_device_cap_blocks_reward(): void
    {
        $this->seedBase();
        $vendor = $this->registerVendor();
        $this->vendorToken = $this->vendorToken($vendor);
        $device = $this->registerVendorDevice($vendor);
        $assignment = $this->makeAssignment($device, $this->makeTrack());

        Cache::put(
            'vendor_stream_count:'.$device->id.':'.now()->toDateString(),
            50
        );

        $this->postJson("/api/v1/vendor/sessions/{$assignment->id}/start", [], [
            'Authorization' => 'Bearer '.$this->vendorToken,
        ])->assertCreated();

        // Long-enough, well-checkpointed session that only trips the cap.
        DeviceSession::where('device_assignment_id', $assignment->id)->update([
            'started_at' => now()->subSeconds(50),
        ]);
        $assignment->update(['started_at' => now()->subSeconds(60)]);

        $this->postJson("/api/v1/vendor/sessions/{$assignment->id}/checkpoint", [
            'elapsed_seconds' => 15,
            'verified_seconds' => 15,
            'playback_status' => 'verified',
            'account_hint' => 'premium',
        ], ['Authorization' => 'Bearer '.$this->vendorToken])->assertOk();
        $this->postJson("/api/v1/vendor/sessions/{$assignment->id}/checkpoint", [
            'elapsed_seconds' => 45,
            'verified_seconds' => 45,
            'playback_status' => 'verified',
            'account_hint' => 'premium',
        ], ['Authorization' => 'Bearer '.$this->vendorToken])->assertOk();

        $this->postJson("/api/v1/vendor/sessions/{$assignment->id}/complete", [], [
            'Authorization' => 'Bearer '.$this->vendorToken,
        ])->assertStatus(422);

        $session = DeviceSession::where('device_assignment_id', $assignment->id)->firstOrFail();
        $this->assertSame('fraud', $session->status);
        $this->assertDatabaseMissing('stream_plays', ['device_assignment_id' => $assignment->id]);
    }

    public function test_double_completion_and_job_rerun_are_idempotent(): void
    {
        $this->seedBase();
        $vendor = $this->registerVendor();
        $this->vendorToken = $this->vendorToken($vendor);
        $device = $this->registerVendorDevice($vendor);
        $assignment = $this->makeAssignment($device, $this->makeTrack());

        $sessionId = $this->playOutSession($device, $assignment);

        // A second completion attempt finds the session closed.
        $this->postJson("/api/v1/vendor/sessions/{$assignment->id}/complete", [], [
            'Authorization' => 'Bearer '.$this->vendorToken,
        ])->assertForbidden();

        // Re-running the job must not double-pay.
        (new VendorRewardJob($sessionId))->handle(app(WalletService::class));

        $this->assertSame(1, StreamPlay::where('device_assignment_id', $assignment->id)->count());
        $this->assertEqualsWithDelta(0.001, (new WalletService)->balance($vendor->fresh()), 0.0000001);
    }

    public function test_stop_control_abandons_session_without_reward(): void
    {
        $this->seedBase();
        $vendor = $this->registerVendor();
        $this->vendorToken = $this->vendorToken($vendor);
        $device = $this->registerVendorDevice($vendor);
        $assignment = $this->makeAssignment($device, $this->makeTrack());

        $this->postJson("/api/v1/vendor/sessions/{$assignment->id}/start", [], [
            'Authorization' => 'Bearer '.$this->vendorToken,
        ])->assertCreated();

        $this->postJson("/api/v1/vendor/sessions/{$assignment->id}/control", [
            'status' => 'stopped',
        ], ['Authorization' => 'Bearer '.$this->vendorToken])->assertOk();

        $session = DeviceSession::where('device_assignment_id', $assignment->id)->firstOrFail();
        $this->assertSame('abandoned', $session->status);
        $this->assertSame('stopped', $assignment->fresh()->status);
        $this->assertDatabaseMissing('stream_plays', ['device_assignment_id' => $assignment->id]);
    }

    public function test_foreign_vendor_cannot_session_a_device(): void
    {
        $this->seedBase();
        $owner = $this->registerVendor();
        $intruder = $this->registerVendor('intruder@example.com');

        $this->vendorToken = $this->vendorToken($intruder);

        $device = Device::create([
            'user_id' => $owner->id,
            'name' => 'Owner phone',
            'device_id' => 'user-fp-owner',
            'fcm_token' => 'fcm-owner',
            'status' => 'online',
            'last_seen' => now(),
        ]);
        $assignment = $this->makeAssignment($device, $this->makeTrack());

        $this->postJson("/api/v1/vendor/sessions/{$assignment->id}/start", [], [
            'Authorization' => 'Bearer '.$this->vendorToken,
        ])->assertForbidden();
    }

    // ── Admin monitoring ────────────────────────────────────────────────

    public function test_vendor_can_use_shared_me_and_wallet_routes(): void
    {
        $this->seedBase();
        $vendor = $this->registerVendor();
        $this->vendorToken = $this->vendorToken($vendor);

        $this->getJson('/api/v1/wallet', [
            'Authorization' => 'Bearer '.$this->vendorToken,
        ])->assertOk()->assertJson(['success' => true, 'balance' => 0]);

        $this->putJson('/api/v1/me', ['name' => 'Renamed Vendor'], [
            'Authorization' => 'Bearer '.$this->vendorToken,
        ])->assertOk();

        $this->assertSame('Renamed Vendor', $vendor->fresh()->name);
    }

    public function test_track_advance_rewards_the_open_session_for_the_finished_track(): void
    {
        $this->seedBase();
        $vendor = $this->registerVendor();
        $this->vendorToken = $this->vendorToken($vendor);
        $device = $this->registerVendorDevice($vendor, 'fp-advance-reward', 'fcm-advance-reward');
        $assignment = $this->makeAssignment($device, $this->makeTrack());

        $session = DeviceSession::create([
            'vendor_id' => $vendor->id,
            'device_id' => $device->id,
            'device_assignment_id' => $assignment->id,
            'min_duration_seconds' => 30,
            'elapsed_seconds' => 45,
            'verified_seconds' => 45,
            'playback_status' => 'verified',
            'account_hint' => 'premium',
            'checkpoints' => [],
            'status' => DeviceSession::STATUS_OPEN,
            'started_at' => now()->subSeconds(50),
        ]);

        $rewarded = app(VendorSessionService::class)
            ->completeSession($session->fresh(), $device);

        $this->assertTrue($rewarded);
        $this->assertSame(DeviceSession::STATUS_REWARDED, $session->fresh()->status);
        $this->assertDatabaseHas('stream_plays', [
            'device_session_id' => $session->id,
            'status' => StreamPlay::STATUS_REWARDED,
        ]);
        $this->assertEqualsWithDelta(0.001, app(WalletService::class)->balance($vendor->fresh()), 0.0000001);
    }

    public function test_vendor_can_pull_pending_assignment_by_fingerprint(): void
    {
        $this->seedBase();
        $vendor = $this->registerVendor();
        $this->vendorToken = $this->vendorToken($vendor);
        $device = $this->registerVendorDevice($vendor, 'fp-pending-1', 'fcm-pending-1');
        $track = $this->makeTrack();
        $assignment = $this->makeAssignment($device, $track);
        $assignment->update(['status' => 'pending']);

        $this->getJson('/api/v1/vendor/assignments/pending?fingerprint=fp-pending-1', [
            'Authorization' => 'Bearer '.$this->vendorToken,
        ])->assertOk()
            ->assertJsonPath('assignments.0.assignment_id', $assignment->id)
            ->assertJsonPath('assignments.0.media_url', $track->media_url)
            ->assertJsonPath('assignments.0.platform', $track->platform);
    }

    public function test_vendor_device_rekeys_restored_fingerprint_without_losing_assignments(): void
    {
        $this->seedBase();
        $vendor = $this->registerVendor();
        $this->vendorToken = $this->vendorToken($vendor);

        $oldDevice = $this->registerVendorDevice($vendor, 'fp-restored-old', 'fcm-restored-old');
        $assignment = $this->makeAssignment($oldDevice, $this->makeTrack());
        $assignment->update(['status' => 'playing', 'started_at' => now()]);

        // The old install must be quiet before another install may take over
        // its legacy UUID (otherwise this is a clone stealing a live phone).
        $oldDevice->update(['last_seen' => now()->subHour()]);
        UserDevice::where('fingerprint', 'fp-restored-old')->update(['last_seen_at' => now()->subHour()]);

        $this->postJson('/api/v1/device/register', [
            'fingerprint' => 'fp-hardware-new',
            'previous_fingerprint' => 'fp-restored-old',
            'fcm_token' => 'fcm-hardware-new',
            'platform' => 'android',
            'app_version' => '1.0.5',
        ], ['Authorization' => 'Bearer '.$this->vendorToken])->assertOk();

        $this->assertDatabaseMissing('user_devices', ['fingerprint' => 'fp-restored-old']);
        $this->assertDatabaseHas('user_devices', ['fingerprint' => 'fp-hardware-new']);
        $this->assertDatabaseMissing('devices', ['device_id' => 'user-fp-restored-old']);

        $newDevice = Device::where('device_id', 'user-fp-hardware-new')->firstOrFail();
        $this->assertSame($oldDevice->id, $newDevice->id);
        $this->assertSame('fcm-hardware-new', $newDevice->fcm_token);

        $assignment->refresh();
        $this->assertSame('playing', $assignment->status);
        $this->assertSame($newDevice->id, $assignment->device_id);
    }

    public function test_cloned_install_does_not_steal_a_live_device_identity(): void
    {
        $this->seedBase();
        $vendor = $this->registerVendor();
        $this->vendorToken = $this->vendorToken($vendor);

        $victor = $this->registerVendorDevice($vendor, 'hw-victor', 'fcm-victor', 'Pixel 8');
        $victor->update(['name' => 'Victor', 'last_seen' => now()]);
        $assignment = $this->makeAssignment($victor, $this->makeTrack());

        // A cloned install still carries the source phone's prefs, so it sends
        // Victoria's fingerprint as `previous_fingerprint` on first launch.
        $this->postJson('/api/v1/device/register', [
            'fingerprint' => 'hw-clone',
            'previous_fingerprint' => 'hw-victor',
            'fcm_token' => 'fcm-clone',
            'platform' => 'android',
            'app_version' => '1.1.0',
            'model' => 'Pixel 8',
        ], ['Authorization' => 'Bearer '.$this->vendorToken])->assertOk();

        // Both phones must keep their own rows, names and campaigns.
        $this->assertDatabaseHas('user_devices', ['fingerprint' => 'hw-victor', 'user_id' => $vendor->id]);
        $this->assertDatabaseHas('user_devices', ['fingerprint' => 'hw-clone', 'user_id' => $vendor->id]);
        $this->assertDatabaseHas('devices', [
            'device_id' => 'user-hw-victor',
            'name' => 'Victor',
            'fcm_token' => 'fcm-victor',
        ]);
        $this->assertDatabaseHas('devices', [
            'device_id' => 'user-hw-clone',
            'fcm_token' => 'fcm-clone',
        ]);
        $this->assertSame($victor->id, $assignment->fresh()->device_id);
    }

    public function test_vendor_wallet_and_payout_are_denominated_in_usd(): void
    {
        $this->seedBase();
        $vendor = $this->registerVendor();
        $this->vendorToken = $this->vendorToken($vendor);

        app(WalletService::class)->credit($vendor, 2.00, WalletTransaction::TYPE_VENDOR);

        $this->getJson('/api/v1/wallet', [
            'Authorization' => 'Bearer '.$this->vendorToken,
        ])->assertOk()
            ->assertJsonPath('currency', 'USD')
            ->assertJsonPath('balance', 2)
            ->assertJsonPath('min_payout', 1);

        $response = $this->postJson('/api/v1/wallet/payout-request', [
            'amount' => 1.25,
            'method' => 'bank',
            'account' => [
                'bank_code' => '044',
                'account_number' => '0123456789',
                'account_name' => 'Grace Vendor',
            ],
        ], ['Authorization' => 'Bearer '.$this->vendorToken])
            ->assertCreated()
            ->assertJsonPath('payout.currency', 'USD')
            ->assertJsonPath('payout.amount', 1.25);

        $this->assertDatabaseHas('payout_requests', [
            'id' => $response->json('payout.id'),
            'user_id' => $vendor->id,
            'currency' => 'USD',
            'amount' => 1.25,
        ]);

        $this->assertEqualsWithDelta(0.75, app(WalletService::class)->balance($vendor->fresh()), 0.0000001);
    }

    public function test_vendor_heartbeat_recreates_a_missing_fleet_device(): void
    {
        $this->seedBase();
        $vendor = $this->registerVendor();
        $this->vendorToken = $this->vendorToken($vendor);
        $device = $this->registerVendorDevice($vendor, 'fp-self-heal', 'fcm-self-heal');

        $device->delete();
        $this->assertNull(Device::where('device_id', 'user-fp-self-heal')->first());

        $this->postJson('/api/v1/device/heartbeat', [
            'fingerprint' => 'fp-self-heal',
        ], ['Authorization' => 'Bearer '.$this->vendorToken])->assertOk();

        $fleet = Device::where('device_id', 'user-fp-self-heal')->first();
        $this->assertNotNull($fleet);
        $this->assertSame('fcm-self-heal', $fleet->fcm_token);
        $this->assertSame($vendor->id, $fleet->user_id);
    }

    public function test_admin_can_retry_a_stopped_campaign_assignment(): void
    {
        $this->seedBase();

        $admin = User::create([
            'name' => 'Admin',
            'email' => 'retry-admin@example.com',
            'password' => bcrypt('password123'),
            'role' => User::ROLE_ADMIN,
            'status' => 'active',
        ]);
        $admin->forceFill(['email_verified_at' => now()])->save();

        $vendor = $this->registerVendor('retry-vendor@example.com');
        $this->vendorToken = $this->vendorToken($vendor);
        $device = $this->registerVendorDevice($vendor, 'fp-retry', 'fcm-retry');

        $this->mock(\App\Services\FirebaseMessagingService::class, function ($mock) {
            $mock->shouldReceive('sendToToken')->once()->andReturn(true);
        });

        $campaign = Campaign::create([
            'name' => 'Retry Campaign',
            'platform' => 'spotify',
            'is_active' => true,
        ]);
        $track = $campaign->tracks()->create([
            'media_url' => 'https://open.spotify.com/track/retry',
            'media_title' => 'Retry Track',
            'position_order' => 0,
            'duration_seconds' => 180,
        ]);

        $assignment = DeviceAssignment::create([
            'device_id' => $device->id,
            'campaign_id' => $campaign->id,
            'campaign_track_id' => $track->id,
            'platform' => 'spotify',
            'media_url' => $track->media_url,
            'media_title' => $track->media_title,
            'status' => 'stopped',
            'assigned_at' => now()->subHour(),
            'started_at' => now()->subHour(),
        ]);

        $this->actingAs($admin)
            ->post(route('assignments.retry', $assignment))
            ->assertRedirect();

        $assignment->refresh();
        $this->assertSame('pending', $assignment->status);
        $this->assertSame($track->id, $assignment->campaign_track_id);
        $this->assertNull($assignment->started_at);
    }

    public function test_admin_vendor_pages_render(): void
    {
        $this->seedBase();
        $admin = User::create([
            'name' => 'Admin',
            'email' => 'admin@example.com',
            'password' => bcrypt('password123'),
            'role' => User::ROLE_ADMIN,
            'status' => 'active',
        ]);
        $admin->forceFill(['email_verified_at' => now()])->save();

        $vendor = $this->registerVendor();
        $this->vendorToken = $this->vendorToken($vendor);
        $device = $this->registerVendorDevice($vendor, 'fp-admin-1', 'fcm-admin-1');
        $assignment = $this->makeAssignment($device, $this->makeTrack());
        $this->playOutSession($device, $assignment);

        $this->actingAs($admin)
            ->get(route('admin.vendors'))
            ->assertOk()
            ->assertSee('vendor@example.com');

        $this->actingAs($admin)
            ->get(route('admin.vendors.detail', $vendor))
            ->assertOk()
            ->assertSee('Vendor Single')
            ->assertSee('Fleet Devices');

        $this->assertSame(1, WalletTransaction::where('user_id', $vendor->id)
            ->where('type', WalletTransaction::TYPE_VENDOR)
            ->where('status', WalletTransaction::STATUS_CREDITED)
            ->count());
        $this->assertSame(1, UserDevice::where('user_id', $vendor->id)->count());
    }
}
