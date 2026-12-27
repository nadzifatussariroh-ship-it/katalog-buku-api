<?php

namespace App\Http\Controllers;

use App\Jobs\SyncBooksJob;
use App\Models\SyncLog;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

class SyncController extends Controller
{
    public function syncBooks(Request $request): JsonResponse
    {
        $validated = $request->validate([
            'q' => ['required', 'string', 'min:1', 'max:255'],
            'limit' => ['sometimes', 'integer', 'min:1', 'max:50'],
            'page' => ['sometimes', 'integer', 'min:1', 'max:100'],
            'source_timestamp' => ['sometimes', 'nullable', 'date'],
        ]);

        $query = $validated['q'];
        $limit = (int) ($validated['limit'] ?? 10);
        $page = (int) ($validated['page'] ?? 1);
        $sourceTimestamp = $validated['source_timestamp'] ?? null;

        SyncBooksJob::dispatch($query, $limit, $page, $sourceTimestamp);

        return response()->json([
            'message' => 'Permintaan sinkronisasi telah masuk ke antrean (queue).',
            'data' => [
                'q' => $query,
                'limit' => $limit,
                'page' => $page,
                'source_timestamp' => $sourceTimestamp,
            ],
        ], 202);
    }

    public function logs(Request $request): JsonResponse
    {
        $perPage = min(max((int) $request->input('per_page', 15), 1), 100);

        $logs = SyncLog::query()
            ->withCount('books')
            ->latest('id')
            ->paginate($perPage);

        return response()->json($logs);
    }
}