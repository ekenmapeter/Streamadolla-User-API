<?php

namespace Tests\Unit;

use App\Services\CampaignWorker;
use Illuminate\Contracts\Cache\Lock;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\Cache;
use Mockery;
use Tests\TestCase;

class CampaignWorkerTest extends TestCase
{
    private function expectLock(bool $acquired = true): void
    {
        $lock = Mockery::mock(Lock::class);
        $lock->shouldReceive('get')->once()->andReturn($acquired);
        $lock->shouldReceive('release')->once();

        Cache::shouldReceive('lock')
            ->once()
            ->with('campaigns:http-worker', 120)
            ->andReturn($lock);
    }

    public function test_it_skips_the_worker_when_it_ran_recently(): void
    {
        Cache::shouldReceive('get')
            ->once()
            ->with('campaigns:last-worker-run', 0)
            ->andReturn(now()->timestamp);

        Artisan::shouldReceive('call')->never();

        $this->assertFalse(CampaignWorker::dispatchDueTracks());
    }

    public function test_it_runs_the_worker_when_it_is_due(): void
    {
        Cache::shouldReceive('get')
            ->twice()
            ->with('campaigns:last-worker-run', 0)
            ->andReturn(0);

        $this->expectLock();

        Artisan::shouldReceive('call')
            ->once()
            ->with('campaigns:execute', [])
            ->andReturn(0);

        $this->assertTrue(CampaignWorker::dispatchDueTracks());
    }

    public function test_a_forced_run_can_target_one_device(): void
    {
        $this->expectLock();

        Artisan::shouldReceive('call')
            ->once()
            ->with('campaigns:execute', ['--device' => 42])
            ->andReturn(0);

        $this->assertTrue(CampaignWorker::dispatchDueTracks(42, force: true));
    }

    public function test_the_http_kernel_registers_the_auto_worker(): void
    {
        $middleware = app(\Illuminate\Contracts\Http\Kernel::class)
            ->getGlobalMiddleware();

        $this->assertContains(
            \App\Http\Middleware\TriggerCampaignWorker::class,
            $middleware,
        );
    }
}
