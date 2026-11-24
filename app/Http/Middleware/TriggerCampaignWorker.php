<?php

namespace App\Http\Middleware;

use App\Services\CampaignWorker;
use Closure;
use Illuminate\Http\Request;
use Symfony\Component\HttpFoundation\Response;
use Throwable;

/**
 * Keeps campaign tracks advancing from ordinary backend traffic.
 *
 * Runs after the response has been produced so the worker never delays the
 * page or API call that happened to trigger it. The assignments page still
 * nudges the worker directly for instant updates, but it is no longer the
 * only thing keeping campaigns alive.
 */
class TriggerCampaignWorker
{
    public function handle(Request $request, Closure $next): Response
    {
        return $next($request);
    }

    public function terminate(Request $request, Response $response): void
    {
        if (app()->runningUnitTests()) {
            return;
        }

        // Release the client before doing server-side work so a slow FCM
        // batch never holds up the page/API response that triggered it.
        foreach (['fastcgi_finish_request', 'litespeed_finish_request'] as $finish) {
            if (function_exists($finish)) {
                $finish();

                break;
            }
        }

        try {
            CampaignWorker::dispatchDueTracks();
        } catch (Throwable $e) {
            report($e);
        }
    }
}
