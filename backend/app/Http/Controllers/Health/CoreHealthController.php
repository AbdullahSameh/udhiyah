<?php

declare(strict_types=1);

namespace App\Http\Controllers\Health;

use App\Http\Controllers\Controller;
use App\Monitoring\HealthChecks;
use Illuminate\Http\JsonResponse;

class CoreHealthController extends Controller
{
    public function __invoke(HealthChecks $checks): JsonResponse
    {
        $report = $checks->run();

        return response()->json(['status' => $report->status, 'checks' => $report->checks], $report->isDown() ? 503 : 200);
    }
}
