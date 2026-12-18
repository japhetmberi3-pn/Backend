<?php

namespace App\Http\Controllers;

use App\Services\Monitor;
use Illuminate\Http\JsonResponse;

/** Pour un service de surveillance externe (UptimeRobot, Better Stack…) : 200 si tout va bien, 503 sinon. Aucun détail sensible. */
class HealthController extends Controller
{
    public function __invoke(): JsonResponse
    {
        $checks = Monitor::run();
        $ok = !in_array(false, array_column($checks, 'ok'), true);

        return response()->json(['ok' => $ok, 'checks' => array_map(fn ($c) => $c['ok'], $checks)], $ok ? 200 : 503)->header('Cache-Control', 'no-store');
    }
}
