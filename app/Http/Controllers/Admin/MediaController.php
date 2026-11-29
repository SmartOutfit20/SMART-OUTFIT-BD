<?php

namespace App\Http\Controllers\Admin;

use App\Http\Controllers\Controller;
use App\Models\ProductImage;
use App\Support\MediaLibrary;
use App\Support\PublicUploader;
use Illuminate\Http\Request;
use Illuminate\Pagination\LengthAwarePaginator;
use Illuminate\Support\Str;
use Inertia\Inertia;

class MediaController extends Controller
{
    public function index(Request $request, MediaLibrary $library)
    {
        $q = trim((string) $request->input('q', ''));
        $source = (string) $request->input('source', '');

        $all = $library->all();
        $items = $this->filter($all, $q, $source);

        $perPage = 24;
        $page = max(1, (int) $request->input('page', 1));

        $images = new LengthAwarePaginator(
            $items->forPage($page, $perPage)->values(),
            $items->count(),
            $perPage,
            $page,
            ['path' => $request->url(), 'query' => $request->query()],
        );

        return Inertia::render('Admin/Media/Index', [
            'images'       => $images,
            'q'            => $q,
            'source'       => $source,
            'total'        => $all->count(),
            'unusedCount'  => $all->where('usage_count', 0)->count(),
            'sources'      => $this->sources($all),
            'storageLabel' => $library->formatBytes((int) $all->sum('size')),
        ]);
    }

    /** JSON feed for the reusable media picker. */
    public function picker(Request $request, MediaLibrary $library)
    {
        $q = trim((string) $request->input('q', ''));
        $source = (string) $request->input('source', '');

        $all = $library->all();
        $items = $this->filter($all, $q, $source);

        $perPage = 30;
        $page = max(1, (int) $request->input('page', 1));

        return response()->json([
            'data' => $items->forPage($page, $perPage)
                ->map(fn (array $item) => [
                    'key'          => $item['key'],
                    'path'         => $item['path'],
                    'url'          => asset($item['path']),
                    'label'        => $item['label'],
                    'name'         => $item['name'],
                    'source'       => $item['source'],
                    'source_label' => $item['source_label'],
                    'usage_count'  => $item['usage_count'],
                    'is_primary'   => $item['is_primary'],
                    'modified_at'  => $item['modified_at'],
                    'size_label'   => $item['size_label'],
                ])
                ->values(),
            'current_page' => $page,
            'last_page'    => max(1, (int) ceil($items->count() / $perPage)),
            'total'        => $items->count(),
            'sources'      => $this->sources($all),
        ]);
    }

    public function store(Request $request)
    {
        $request->validate([
            'alt' => ['nullable', 'string', 'max:255'],
        ]);

        $path = PublicUploader::storeFromRequest($request, 'image', 'media', 'jpg');
        if (! $path) {
            return back()->withErrors(['image' => 'Please select an image to upload.']);
        }

        $original = (string) ($request->file('image')?->getClientOriginalName() ?? $request->input('image_name', 'media'));
        $alt = trim((string) $request->input('alt'))
            ?: pathinfo($original, PATHINFO_FILENAME);

        ProductImage::create([
            'path' => $path,
            'alt'  => $alt ?: 'Media image',
        ]);

        return back()->with('status', 'Image uploaded successfully.');
    }

    public function destroy(string $key, MediaLibrary $library)
    {
        $path = $library->pathFromKey($key);
        abort_unless($path, 404);

        $usage = $library->delete($path);
        $count = count($usage);

        return back()->with(
            'status',
            $count > 0
                ? "Image deleted and removed from {$count} place" . ($count === 1 ? '.' : 's.')
                : 'Image deleted.',
        );
    }

    private function filter(\Illuminate\Support\Collection $items, string $q, string $source): \Illuminate\Support\Collection
    {
        if ($q !== '') {
            $needle = Str::lower($q);
            $items = $items->filter(fn (array $item) => $this->matchesSearch($item, $needle))->values();
        }

        if ($source === 'unused') {
            return $items->where('usage_count', 0)->values();
        }

        return $source !== '' ? $items->where('source', $source)->values() : $items;
    }

    private function sources(\Illuminate\Support\Collection $all): \Illuminate\Support\Collection
    {
        return $all->groupBy('source')
            ->map(fn ($group, $key) => [
                'key'   => $key,
                'label' => $group->first()['source_label'],
                'count' => $group->count(),
            ])
            ->sortBy('label')
            ->values();
    }

    private function matchesSearch(array $item, string $needle): bool
    {
        foreach (['label', 'name', 'path', 'source_label'] as $field) {
            if (str_contains(Str::lower((string) $item[$field]), $needle)) {
                return true;
            }
        }

        foreach ($item['usage'] as $usage) {
            if (str_contains(Str::lower($usage['label']), $needle)
                || str_contains(Str::lower($usage['detail']), $needle)) {
                return true;
            }
        }

        return false;
    }
}
