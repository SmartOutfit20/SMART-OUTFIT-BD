<?php

namespace App\Services;

use App\Models\Activity;
use App\Models\Entry;
use App\Models\User;
use Illuminate\Validation\Rule;

/**
 * Single place that knows how to validate and persist an Entry.
 * Used by both the regular Inertia controller and the offline-sync endpoint,
 * so queued (offline) writes obey exactly the same rules as online ones.
 */
class EntryService
{
    /** @return array<string, array<int, mixed>> */
    public static function rules(): array
    {
        return [
            'title' => ['required', 'string', 'max:160'],
            'category' => ['required', Rule::in(Entry::CATEGORIES)],
            'amount' => ['required', 'numeric', 'min:0', 'max:9999999999'],
            'status' => ['required', Rule::in(Entry::STATUSES)],
            'entry_date' => ['required', 'date_format:Y-m-d'],
            'notes' => ['nullable', 'string', 'max:2000'],
        ];
    }

    public function create(User $user, array $data, ?string $clientUuid = null, bool $viaSync = false): Entry
    {
        $entry = $user->entries()->create([...$data, 'client_uuid' => $clientUuid]);

        Activity::record(
            $user->id,
            'entry.created',
            sprintf('Created entry “%s”%s', $entry->title, $viaSync ? ' (offline sync)' : ''),
            'success',
            $entry->amount,
        );

        return $entry;
    }

    public function update(Entry $entry, array $data, bool $viaSync = false): Entry
    {
        $entry->update($data);

        Activity::record(
            $entry->user_id,
            'entry.updated',
            sprintf('Updated entry “%s”%s', $entry->title, $viaSync ? ' (offline sync)' : ''),
            'success',
            $entry->amount,
        );

        return $entry;
    }

    public function delete(Entry $entry): void
    {
        Activity::record($entry->user_id, 'entry.deleted', sprintf('Deleted entry “%s”', $entry->title), 'pending');
        $entry->delete();
    }
}
