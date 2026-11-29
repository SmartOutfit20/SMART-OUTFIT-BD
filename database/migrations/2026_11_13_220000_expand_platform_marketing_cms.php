<?php

use App\Models\PlatformPage;
use App\Models\PlatformSetting;
use App\Support\PlatformMarketingDefaults;
use Illuminate\Database\Migrations\Migration;

return new class extends Migration
{
    public function up(): void
    {
        foreach (PlatformMarketingDefaults::settings() as $key => $value) {
            if (PlatformSetting::query()->where('key', $key)->exists()) {
                continue;
            }
            PlatformSetting::put($key, $value);
        }

        $home = PlatformPage::query()->where('slug', 'home')->first();
        if ($home) {
            $home->update([
                'sections' => PlatformMarketingDefaults::mergeHome($home->sections),
            ]);
        } else {
            PlatformPage::query()->create([
                'slug' => 'home',
                'title' => 'Home',
                'sections' => PlatformMarketingDefaults::homeSections(),
                'is_published' => true,
            ]);
        }
    }

    public function down(): void
    {
        // Non-destructive: keep expanded content.
    }
};
