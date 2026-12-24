<?php

declare(strict_types=1);

namespace App\Http\Controllers\Health;

use App\Http\Controllers\Controller;
use Illuminate\Http\JsonResponse;

/** Separate from core health: AI being off or broken never means the system is down. */
class AiHealthController extends Controller
{
    public function __invoke(): JsonResponse
    {
        return response()->json(['status' => 'disabled']);
    }
}
