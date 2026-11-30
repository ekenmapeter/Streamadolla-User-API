<?php

namespace App\Http\Controllers;

use Illuminate\Http\Request;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\Cache;

/**
 * Web-cron entry point for shared hosting where the cPanel cron cannot run
 * PHP CLI. Protect it with the existing APP_API_KEY.
 */
class CronController extends Controller
{
    public function run(Request $request)
    {
        $expected = (string) config('app.api_key', '');
        $provided = (string) (
            $request->header('X-API-Key')
            ?: $request->query('token', '')
        );

        if ($expected === '' || ! hash_equals($expected, $provided)) {
            abort(403);
        }

        $exitCode = Artisan::call('schedule:run');
        $lastRun = Cache::get('campaigns:last-worker-run');

        return response()->json([
            'success' => $exitCode === 0,
            'exit_code' => $exitCode,
            'campaign_worker_last_run' => $lastRun
                ? now()->setTimestamp((int) $lastRun)->toIso8601String()
                : null,
            'output' => trim(Artisan::output()),
        ]);
    }
}
