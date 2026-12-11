<?php

namespace App\Http\Controllers\Api\V1\Admin;

use App\Http\Controllers\Controller;
use App\Services\InternLogService;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

class InternLogController extends Controller
{
    public function __construct(
        protected InternLogService $internLogService
    ) {}

    public function dates(): JsonResponse
    {
        return response()->json([
            'status' => 'success',
            'data' => $this->internLogService->listDates(),
        ]);
    }

    public function index(Request $request): JsonResponse
    {
        $filters = $request->validate([
            'date' => ['nullable', 'date_format:Y-m-d'],
            'level' => ['nullable', 'string', 'max:20'],
            'channel' => ['nullable', 'string', 'max:50'],
            'document_number' => ['nullable', 'string', 'max:50'],
            'search' => ['nullable', 'string', 'max:200'],
            'page' => ['nullable', 'integer', 'min:1'],
            'per_page' => ['nullable', 'integer', 'min:1', 'max:200'],
        ]);

        $result = $this->internLogService->query($filters);

        return response()->json([
            'status' => 'success',
            'data' => $result,
        ]);
    }
}
