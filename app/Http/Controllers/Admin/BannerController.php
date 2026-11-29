<?php

namespace App\Http\Controllers\Admin;

use Inertia\Inertia;


use App\Http\Controllers\Controller;
use App\Models\Banner;
use App\Support\MediaLibrary;
use App\Support\PublicUploader;
use App\Support\ThemeManager;
use Illuminate\Http\Request;
use Illuminate\Validation\Rule;

class BannerController extends Controller
{
    public function index(Request $request)
    {
        $theme = $this->selectedTheme($request);

        $banners = Banner::query()
            ->forTheme($theme)
            ->orderBy('placement')->orderBy('position')->orderBy('id')
            ->get();

        return Inertia::render('Admin/Banners/Index', [
            'banners'    => $banners,
            'placements' => Banner::PLACEMENTS,
            'sizeGuides' => Banner::SIZE_GUIDES,
            'theme'      => $theme,
            'themeLabel' => ThemeManager::all()[$theme]['name'] ?? $theme,
        ]);
    }

    public function create(Request $request)
    {
        $theme = $this->selectedTheme($request);

        return Inertia::render('Admin/Banners/Form', [
            'banner'     => new Banner(['is_active' => true, 'placement' => 'hero', 'style' => 'brand', 'position' => 0, 'theme' => $theme]),
            'placements' => Banner::PLACEMENTS,
            'styles'     => Banner::STYLES,
            'sizeGuides' => Banner::SIZE_GUIDES,
            'themeLabel' => ThemeManager::all()[$theme]['name'] ?? $theme,
        ]);
    }

    public function store(Request $request)
    {
        $data = $this->validateData($request);
        $data = $this->sanitizeBannerData($data);
        $data['theme'] = $this->selectedTheme($request);
        $data['is_active'] = $request->boolean('is_active');
        $this->handleImage($request, $data);

        Banner::create($data);

        return redirect()->route('admin.banners.index', ['theme' => $data['theme']])->with('status', 'Banner created.');
    }

    public function edit(Banner $banner)
    {
        return Inertia::render('Admin/Banners/Form', [
            'banner'     => $banner,
            'placements' => Banner::PLACEMENTS,
            'styles'     => Banner::STYLES,
            'sizeGuides' => Banner::SIZE_GUIDES,
            'themeLabel' => ThemeManager::all()[$banner->theme]['name'] ?? $banner->theme,
        ]);
    }

    public function update(Request $request, Banner $banner)
    {
        $data = $this->validateData($request);
        $data = $this->sanitizeBannerData($data);
        $data['theme'] = $banner->theme;
        $data['is_active'] = $request->boolean('is_active');
        $previous = $banner->image;
        $this->handleImage($request, $data);

        $banner->update($data);
        app(MediaLibrary::class)->prune($previous);

        return redirect()->route('admin.banners.index', ['theme' => $banner->theme])->with('status', 'Banner updated.');
    }

    public function toggle(Banner $banner)
    {
        $banner->update(['is_active' => ! $banner->is_active]);

        return back()->with('status', $banner->is_active ? 'Banner is now visible on the storefront.' : 'Banner hidden from the storefront.');
    }

    public function destroy(Banner $banner)
    {
        $image = $banner->image;
        $banner->delete();
        app(MediaLibrary::class)->prune($image);

        return redirect()->route('admin.banners.index', ['theme' => $banner->theme])->with('status', 'Banner deleted.');
    }

    private function selectedTheme(Request $request): string
    {
        return ThemeManager::filterKey($request->input('theme')) ?? ThemeManager::activeKey();
    }

    private function validateData(Request $request): array
    {
        // Normalize empty or whitespace strings to null so optional fields never fail validation
        $request->merge([
            'title'       => filled($request->input('title')) ? trim((string) $request->input('title')) : null,
            'subtitle'    => filled($request->input('subtitle')) ? trim((string) $request->input('subtitle')) : null,
            'badge'       => filled($request->input('badge')) ? trim((string) $request->input('badge')) : null,
            'link_url'    => filled($request->input('link_url')) ? trim((string) $request->input('link_url')) : null,
            'button_text' => filled($request->input('button_text')) ? trim((string) $request->input('button_text')) : null,
            'image_url'   => filled($request->input('image_url')) ? trim((string) $request->input('image_url')) : null,
        ]);

        return $request->validate([
            'title'       => ['nullable', 'string', 'max:180'],
            'subtitle'    => ['nullable', 'string', 'max:400'],
            'badge'       => ['nullable', 'string', 'max:60'],
            'theme'       => ['required', 'string', Rule::in(array_keys(ThemeManager::all()))],
            'link_url'    => ['nullable', 'string', 'max:500'],
            'button_text' => ['nullable', 'string', 'max:60'],
            'placement'   => ['required', 'in:' . implode(',', array_keys(Banner::PLACEMENTS))],
            'style'       => ['required', 'in:' . implode(',', array_keys(Banner::STYLES))],
            'position'    => ['nullable', 'integer', 'min:0'],
            'image_file'  => ['nullable', 'file', 'mimes:jpg,jpeg,png,webp,gif', 'max:5120'],
            'image_media' => ['nullable', 'string', 'max:1000'],
            'image_url'   => ['nullable', 'string', 'max:1000'],
        ]);
    }

    private function handleImage(Request $request, array &$data): void
    {
        unset($data['image_file'], $data['image_media'], $data['image_url']);

        if ($request->boolean('remove_image')) {
            $data['image'] = null;
        } elseif ($path = PublicUploader::storeFromRequest(
            $request,
            'image_file',
            'banners',
            'jpg',
            maxSide: 2560,
            maxBytes: 400 * 1024,
        )) {
            $data['image'] = $path;
        } elseif ($path = app(MediaLibrary::class)->resolve($request->input('image_media'))) {
            $data['image'] = $path;
        } elseif ($request->filled('image_url')) {
            $data['image'] = $request->input('image_url');
        }
    }

    private function sanitizeBannerData(array $data): array
    {
        $data['position'] = (isset($data['position']) && trim((string) $data['position']) !== '')
            ? max(0, (int) $data['position'])
            : 0;

        foreach (['title', 'subtitle', 'badge', 'link_url', 'button_text'] as $field) {
            if (isset($data[$field])) {
                $trimmed = trim((string) $data[$field]);
                $data[$field] = $trimmed !== '' ? $trimmed : null;
            }
        }

        return $data;
    }
}
