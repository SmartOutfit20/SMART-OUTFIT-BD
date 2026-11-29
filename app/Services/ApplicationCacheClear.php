<?php

namespace App\Services;

use App\Models\Setting;
use Illuminate\Support\Facades\Artisan;

class ApplicationCacheClear
{
    /** @var array<string, string> */
    private const COMMANDS = [
        'cache:clear'  => 'Application cache (data, settings, API responses)',
        'config:clear' => 'Config cache',
        'route:clear'  => 'Route cache',
        'view:clear'   => 'Compiled Blade views',
        'event:clear'  => 'Event cache',
    ];

    /**
     * @return array<string, mixed>|null
     */
    public function lastRun(): ?array
    {
        $raw = Setting::get('application_cache_clear_last_run');
        if (! is_string($raw) || $raw === '') {
            return null;
        }

        $decoded = json_decode($raw, true);

        return is_array($decoded) ? $decoded : null;
    }

    /**
     * @return array<string, mixed>
     */
    public function run(): array
    {
        $steps = [];

        foreach (self::COMMANDS as $command => $label) {
            $steps[] = $this->runCommand($command, $label);
        }

        Setting::forgetCache();

        $payload = [
            'at'       => now()->toIso8601String(),
            'at_label' => now()->translatedFormat('d M Y, h:i A'),
            'steps'    => $steps,
            'driver'   => (string) config('cache.default'),
        ];

        Setting::put('application_cache_clear_last_run', json_encode($payload));

        return $payload;
    }

    /**
     * @return list<array{command: string, label: string, success: bool, error?: string}>
     */
    public function plannedSteps(): array
    {
        return collect(self::COMMANDS)
            ->map(fn (string $label, string $command) => [
                'command' => $command,
                'label'   => $label,
            ])
            ->values()
            ->all();
    }

    /** @return array{command: string, label: string, success: bool, error?: string} */
    private function runCommand(string $command, string $label): array
    {
        try {
            Artisan::call($command);

            return [
                'command' => $command,
                'label'   => $label,
                'success' => true,
            ];
        } catch (\Throwable $e) {
            return [
                'command' => $command,
                'label'   => $label,
                'success' => false,
                'error'   => $e->getMessage(),
            ];
        }
    }
}
