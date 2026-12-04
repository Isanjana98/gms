<?php

namespace App\Http\Controllers\Api;

use App\Http\Controllers\Controller;
use App\Services\SystemHealthService;
use Illuminate\Http\JsonResponse;

/**
 * Whether the automatic side of the system is actually running.
 *
 * Read-only, and behind the settings permission: the cron line it returns
 * contains the installation's own filesystem path, which is not something to
 * hand to every logged-in receptionist.
 */
class SystemHealthController extends Controller
{
    public function __construct(private readonly SystemHealthService $health) {}

    /** GET /api/system/health */
    public function index(): JsonResponse
    {
        return response()->json(['data' => $this->health->report()]);
    }
}
