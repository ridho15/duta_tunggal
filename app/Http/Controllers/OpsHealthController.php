<?php

namespace App\Http\Controllers;

use App\Support\HealthReport;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

/** Endpoint pemantauan (uptime monitor / Grafana). Mati (404) bila HEALTH_TOKEN kosong. */
class OpsHealthController extends Controller
{
    public function __invoke(Request $request): JsonResponse
    {
        $token = (string) config('ops.health_token');
        abort_if($token === '', 404);
        abort_unless(hash_equals($token, (string) $request->bearerToken()), 401, 'Token health salah. Solusi: kirim header Authorization: Bearer <HEALTH_TOKEN>.');

        $report = HealthReport::run();

        return response()->json($report + ['time' => now()->toIso8601String()], $report['status'] === 'fail' ? 503 : 200)
            ->header('Cache-Control', 'no-store');
    }
}
