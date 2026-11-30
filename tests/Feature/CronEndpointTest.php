<?php

namespace Tests\Feature;

use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\Cache;
use Tests\TestCase;

class CronEndpointTest extends TestCase
{
    public function test_web_cron_rejects_a_missing_or_wrong_key(): void
    {
        config(['app.api_key' => 'test-cron-key']);

        $this->getJson('/cron/run')->assertForbidden();
        $this->getJson('/cron/run', ['X-API-Key' => 'wrong'])->assertForbidden();
    }

    public function test_web_cron_runs_the_scheduler_with_the_app_key(): void
    {
        config(['app.api_key' => 'test-cron-key']);

        Cache::shouldReceive('get')
            ->once()
            ->with('campaigns:last-worker-run')
            ->andReturn(now()->timestamp);

        Artisan::shouldReceive('call')
            ->once()
            ->with('schedule:run')
            ->andReturn(0);
        Artisan::shouldReceive('output')->once()->andReturn('');

        $this->getJson('/cron/run', ['X-API-Key' => 'test-cron-key'])
            ->assertOk()
            ->assertJsonPath('success', true)
            ->assertJsonPath('exit_code', 0);
    }
}
