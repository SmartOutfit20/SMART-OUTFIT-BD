<?php

namespace App\Http\Controllers;

use App\Models\Entry;
use App\Services\EntryService;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Validation\Rule;
use Inertia\Inertia;
use Inertia\Response;

class EntryController extends Controller
{
    public function __construct(private readonly EntryService $entries) {}

    public function index(Request $request): Response
    {
        $filters = $request->validate([
            'q' => ['nullable', 'string', 'max:100'],
            'status' => ['nullable', Rule::in(Entry::STATUSES)],
        ]);

        $query = $request->user()->entries()
            ->when($filters['q'] ?? null, function ($q, $term) {
                $like = '%'.addcslashes($term, '%_\\').'%';
                $q->where(fn ($w) => $w->where('title', 'like', $like)->orWhere('notes', 'like', $like));
            })
            ->when($filters['status'] ?? null, fn ($q, $status) => $q->where('status', $status))
            ->orderByDesc('entry_date')
            ->orderByDesc('id');

        $page = $query->paginate(10)->withQueryString();

        return Inertia::render('Admin/Entries/Index', [
            'entries' => $page->getCollection()->map(fn (Entry $e) => $e->toPayload())->values(),
            'pagination' => [
                'current' => $page->currentPage(),
                'last' => $page->lastPage(),
                'total' => $page->total(),
                'prev' => $page->previousPageUrl(),
                'next' => $page->nextPageUrl(),
            ],
            'filters' => [
                'q' => $filters['q'] ?? '',
                'status' => $filters['status'] ?? '',
            ],
            'categories' => Entry::CATEGORIES,
            'statuses' => Entry::STATUSES,
            'openCreate' => $request->boolean('new'),
        ]);
    }

    public function store(Request $request): RedirectResponse
    {
        $data = $request->validate(EntryService::rules());

        $this->entries->create($request->user(), $data);

        return back()->with('success', 'Entry created.');
    }

    public function update(Request $request, int $entry): RedirectResponse
    {
        $model = $request->user()->entries()->findOrFail($entry);
        $data = $request->validate(EntryService::rules());

        $this->entries->update($model, $data);

        return back()->with('success', 'Entry updated.');
    }

    public function destroy(Request $request, int $entry): RedirectResponse
    {
        $model = $request->user()->entries()->findOrFail($entry);

        $this->entries->delete($model);

        return back()->with('success', 'Entry deleted.');
    }
}
