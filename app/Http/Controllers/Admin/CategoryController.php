<?php

namespace App\Http\Controllers\Admin;

use Inertia\Inertia;

use App\Http\Controllers\Controller;
use App\Models\Category;
use App\Support\MediaLibrary;
use App\Support\PublicUploader;
use App\Support\ThemeManager;
use Illuminate\Http\Request;
use Illuminate\Support\Str;
use Illuminate\Validation\Rule;

class CategoryController extends Controller
{
    public function index(Request $request)
    {
        $theme = ThemeManager::filterKey($request->input('theme'));

        return Inertia::render('Admin/Categories/Index', [
            'categories' => Category::with('parent')->withCount('products')
                ->when($theme, fn ($q) => $q->forTheme($theme))
                ->orderBy('position')->get(),
            'themes'       => ThemeManager::options(),
            'activeFilter' => $theme,
            'activeTheme'  => ThemeManager::activeKey(),
        ]);
    }

    public function create()
    {
        return Inertia::render('Admin/Categories/Form', [
            'category' => new Category(['is_active' => true, 'theme' => ThemeManager::DEFAULT_THEME]),
            'parents'  => Category::whereNull('parent_id')->orderBy('position')->get(['id', 'name', 'theme']),
            'themes'   => ThemeManager::options(),
        ]);
    }

    public function store(Request $request)
    {
        $data = $this->validateData($request);
        $data = $this->sanitizeCategoryData($data);
        $data['slug'] = $this->uniqueSlug(($data['slug'] ?? '') ?: $data['name']);
        $data['is_active'] = $request->boolean('is_active');
        $this->handleImage($request, $data);

        Category::create($data);

        return redirect()->route('admin.categories.index')->with('status', 'Category created.');
    }

    public function edit(Category $category)
    {
        $payload = $category->toArray();
        foreach (['name', 'description', 'meta_title', 'meta_description', 'meta_keywords'] as $field) {
            $payload[$field] = $category->getRawOriginal($field);
        }

        return Inertia::render('Admin/Categories/Form', [
            'category' => $payload,
            'parents'  => Category::whereNull('parent_id')->where('id', '!=', $category->id)->orderBy('position')->get(['id', 'name', 'theme']),
            'themes'   => ThemeManager::options(),
        ]);
    }

    public function update(Request $request, Category $category)
    {
        $data = $this->validateData($request, $category);
        if ($category->theme !== $data['theme']
            && ($category->children()->exists() || $category->products()->exists())) {
            return back()->withInput()->withErrors([
                'theme' => 'This category has subcategories or products — delete or move them before switching its theme.',
            ]);
        }
        $data = $this->sanitizeCategoryData($data);
        $data['slug'] = $this->uniqueSlug(($data['slug'] ?? '') ?: $data['name'], $category->id);
        $data['is_active'] = $request->boolean('is_active');
        $previous = $category->image;
        $previousIcon = $category->icon_image;
        $this->handleImage($request, $data);

        $category->update($data);
        app(MediaLibrary::class)->prune($previous);
        app(MediaLibrary::class)->prune($previousIcon);

        return redirect()->route('admin.categories.index')->with('status', 'Category updated.');
    }

    public function destroy(Category $category)
    {
        $image = $category->image;
        $icon = $category->icon_image;
        $category->delete();
        app(MediaLibrary::class)->prune($image);
        app(MediaLibrary::class)->prune($icon);

        return redirect()->route('admin.categories.index')->with('status', 'Category deleted.');
    }

    public function bulk(Request $request)
    {
        $data = $request->validate([
            'ids'         => ['required', 'array', 'min:1'],
            'ids.*'       => ['integer', 'exists:categories,id'],
            'bulk_action' => ['required', 'in:activate,deactivate,delete'],
        ]);

        $ids = $data['ids'];
        $count = count($ids);

        if ($data['bulk_action'] === 'activate') {
            Category::whereIn('id', $ids)->update(['is_active' => true]);

            return back()->with('status', "{$count} categor" . ($count === 1 ? 'y' : 'ies') . ' set to Active.');
        }

        if ($data['bulk_action'] === 'deactivate') {
            Category::whereIn('id', $ids)->update(['is_active' => false]);

            return back()->with('status', "{$count} categor" . ($count === 1 ? 'y' : 'ies') . ' set to Hidden.');
        }

        $categories = Category::whereIn('id', $ids)->get();
        foreach ($categories as $category) {
            $image = $category->image;
            $icon = $category->icon_image;
            $category->delete();
            app(MediaLibrary::class)->prune($image);
            app(MediaLibrary::class)->prune($icon);
        }

        return back()->with('status', "{$count} categor" . ($count === 1 ? 'y' : 'ies') . ' deleted.');
    }

    private function validateData(Request $request, ?Category $category = null): array
    {
        return $request->validate([
            'name'             => ['required', 'string', 'max:120'],
            'name_en'          => ['nullable', 'string', 'max:120'],
            'slug'             => ['nullable', 'string', 'max:120'],
            'theme'            => ['required', 'string', Rule::in(array_keys(ThemeManager::all()))],
            'parent_id'        => [
                'nullable', 'integer',
                Rule::exists('categories', 'id')->where(fn ($q) => $q->where('theme', $request->input('theme'))),
            ],
            'icon'             => ['nullable', 'string', 'max:16'],
            'description'      => ['nullable', 'string', 'max:500'],
            'description_en'   => ['nullable', 'string', 'max:500'],
            'position'         => ['nullable', 'integer', 'min:0'],
            'meta_title'       => ['nullable', 'string', 'max:180'],
            'meta_title_en'    => ['nullable', 'string', 'max:180'],
            'meta_description' => ['nullable', 'string', 'max:500'],
            'meta_description_en' => ['nullable', 'string', 'max:500'],
            'meta_keywords'    => ['nullable', 'string', 'max:500'],
            'meta_keywords_en' => ['nullable', 'string', 'max:500'],
            'image_file'       => ['nullable', 'file', 'extensions:jpg,jpeg,png,webp,gif', 'max:5120'],
            'image_media'      => ['nullable', 'string', 'max:1000'],
            'icon_image_file'  => ['nullable', 'file', 'extensions:jpg,jpeg,png,webp,gif,svg', 'max:2048'],
            'icon_image_media' => ['nullable', 'string', 'max:1000'],
            'remove_icon_image' => ['nullable', 'boolean'],
        ]);
    }

    private function handleImage(Request $request, array &$data): void
    {
        unset($data['image_file'], $data['image_media'], $data['icon_image_file'], $data['icon_image_media'], $data['remove_icon_image']);

        $path = PublicUploader::storeFromRequest($request, 'image_file', 'categories', 'jpg')
            ?? app(MediaLibrary::class)->resolve($request->input('image_media'));

        if ($path) {
            $data['image'] = $path;
        }

        if ($request->boolean('remove_icon_image')) {
            $data['icon_image'] = null;
        } else {
            $iconPath = PublicUploader::storeFromRequest($request, 'icon_image_file', 'categories/icons', 'png')
                ?? app(MediaLibrary::class)->resolve($request->input('icon_image_media'));

            if ($iconPath) {
                $data['icon_image'] = $iconPath;
            }
        }
    }

    private function sanitizeCategoryData(array $data): array
    {
        $data['name'] = trim((string) ($data['name'] ?? ''));
        $data['parent_id'] = (! empty($data['parent_id']) && is_numeric($data['parent_id']))
            ? (int) $data['parent_id']
            : null;
        $data['position'] = (isset($data['position']) && trim((string) $data['position']) !== '')
            ? max(0, (int) $data['position'])
            : 0;

        foreach (['name_en', 'icon', 'description', 'description_en', 'meta_title', 'meta_title_en', 'meta_description', 'meta_description_en', 'meta_keywords', 'meta_keywords_en'] as $field) {
            if (isset($data[$field])) {
                $trimmed = trim((string) $data[$field]);
                $data[$field] = $trimmed !== '' ? $trimmed : null;
            }
        }

        return $data;
    }

    private function uniqueSlug(string $value, ?int $ignoreId = null): string
    {
        $base = Str::slug($value) ?: Str::random(8);
        $base = Str::limit($base, 100, '');
        $slug = $base;
        $i = 2;
        while (Category::where('slug', $slug)->when($ignoreId, fn ($q) => $q->where('id', '!=', $ignoreId))->exists()) {
            $slug = $base . '-' . $i++;
        }

        return $slug;
    }
}
