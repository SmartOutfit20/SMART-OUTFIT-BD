<?php

namespace App\Http\Controllers;

use App\Models\Entry;
use App\Services\EntryService;
use Carbon\CarbonImmutable;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Http\Response;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Validator;
use Illuminate\Validation\Rule;
use Throwable;

/**
 * Receives the operations queued in the browser's IndexedDB while the user was offline.
 *
 * Contract (per operation result):
 *   applied    – change stored
 *   duplicate  – this operation uuid was already applied earlier (safe replay) → client drops it
 *   stale      – the server copy is newer than the queued edit (last-write-wins) → client drops it
 *   not_found  – target no longer exists → client drops it
 *   invalid    – validation failed; `errors` explains why → client keeps it as "failed" for review
 *   error      – unexpected failure → client keeps it pending and retries later
 */
class SyncController extends Controller
{
    public function __construct(private readonly EntryService $entries) {}

    public function push(Request $request): JsonResponse
    {
        $data = $request->validate([
            'operations' => ['required', 'array', 'min:1', 'max:100'],
            'operations.*.uuid' => ['required', 'uuid'],
            'operations.*.type' => ['required', Rule::in(['entry.create', 'entry.update'])],
            'operations.*.target_id' => ['nullable', 'integer'],
            'operations.*.queued_at' => ['required', 'date'],
            'operations.*.payload' => ['required', 'array'],
        ]);

        $user = $request->user();
        $results = [];

        // Order matters (an update may follow a create), so apply sequentially.
        foreach ($data['operations'] as $op) {
            try {
                $results[] = DB::transaction(fn () => $this->apply($user, $op));
            } catch (Throwable $e) {
                report($e);
                $results[] = ['uuid' => $op['uuid'], 'status' => 'error', 'message' => 'Unexpected server error.'];
            }
        }

        return response()->json([
            'results' => $results,
            'synced_at' => now()->toIso8601String(),
        ]);
    }

    /** Lightweight no-content endpoint: connectivity probe + fresh XSRF cookie. */
    public function ping(): Response
    {
        return response()->noContent();
    }

    private function apply($user, array $op): array
    {
        $validator = Validator::make($op['payload'], EntryService::rules());

        return match ($op['type']) {
            'entry.create' => $this->applyCreate($user, $op, $validator),
            'entry.update' => $this->applyUpdate($user, $op, $validator),
        };
    }

    private function applyCreate($user, array $op, $validator): array
    {
        $existing = $user->entries()->where('client_uuid', $op['uuid'])->first();

        if ($existing) {
            return ['uuid' => $op['uuid'], 'status' => 'duplicate', 'entry' => $existing->toPayload()];
        }

        if ($validator->fails()) {
            return ['uuid' => $op['uuid'], 'status' => 'invalid', 'errors' => $validator->errors()->toArray()];
        }

        $entry = $this->entries->create($user, $validator->validated(), $op['uuid'], viaSync: true);

        return ['uuid' => $op['uuid'], 'status' => 'applied', 'entry' => $entry->toPayload()];
    }

    private function applyUpdate($user, array $op, $validator): array
    {
        /** @var Entry|null $entry */
        $entry = $user->entries()->find($op['target_id'] ?? 0);

        if (! $entry) {
            return ['uuid' => $op['uuid'], 'status' => 'not_found'];
        }

        // Last-write-wins: skip edits made before the server copy last changed.
        if (CarbonImmutable::parse($op['queued_at'])->lt($entry->updated_at)) {
            return ['uuid' => $op['uuid'], 'status' => 'stale', 'entry' => $entry->toPayload()];
        }

        if ($validator->fails()) {
            return ['uuid' => $op['uuid'], 'status' => 'invalid', 'errors' => $validator->errors()->toArray()];
        }

        $this->entries->update($entry, $validator->validated(), viaSync: true);

        return ['uuid' => $op['uuid'], 'status' => 'applied', 'entry' => $entry->fresh()->toPayload()];
    }
}
