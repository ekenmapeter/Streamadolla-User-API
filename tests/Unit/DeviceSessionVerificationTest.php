<?php

namespace Tests\Unit;

use App\Models\DeviceSession;
use PHPUnit\Framework\TestCase;

class DeviceSessionVerificationTest extends TestCase
{
    public function test_a_session_without_verified_time_cannot_earn(): void
    {
        $session = new DeviceSession([
            'min_duration_seconds' => 30,
            'verified_seconds' => 0,
            'account_hint' => DeviceSession::ACCOUNT_UNKNOWN,
        ]);

        $this->assertFalse($session->hasVerifiedPlayback());
    }

    public function test_a_fully_verified_session_can_earn(): void
    {
        $session = new DeviceSession([
            'min_duration_seconds' => 30,
            'verified_seconds' => 30,
            'account_hint' => DeviceSession::ACCOUNT_PREMIUM,
        ]);

        $this->assertTrue($session->hasVerifiedPlayback());
    }

    public function test_free_or_ad_interrupted_playback_never_earns(): void
    {
        $session = new DeviceSession([
            'min_duration_seconds' => 30,
            'verified_seconds' => 60,
            'account_hint' => DeviceSession::ACCOUNT_FREE_OR_ADS,
        ]);

        $this->assertFalse($session->hasVerifiedPlayback());
    }
}
