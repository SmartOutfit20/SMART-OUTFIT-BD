<?php

namespace App\Services;

use App\Models\Order;
use Illuminate\Http\Client\Pool;
use Illuminate\Http\Client\Response;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Log;

class BdCourierService
{
    private const BASE_URL = 'https://api.bdcourier.com';

    private string $apiKey;

    public function __construct(?string $apiKey = null)
    {
        $this->apiKey = $apiKey ?? (string) setting('fog_bdcourier_api_key', '');
    }

    /** A result saved earlier, without calling the API. */
    public function cached(string $phone): ?array
    {
        $phone = $this->normalize($phone);
        if ($phone === '') {
            return null;
        }

        $cached = Cache::get($this->cacheKey($phone));

        return is_array($cached) ? $cached : null;
    }

    /**
     * Check a phone number against BD Courier fraud database.
     * Returns null on failure (API unreachable, key missing, etc.)
     */
    public function check(string $phone): ?array
    {
        $found = $this->checkMany([$phone]);

        return $found[$phone] ?? $found[array_key_first($found)] ?? null;
    }

    /**
     * Check several phones at once. Cached numbers return immediately.
     * Missing numbers are requested together so one slow call does not stack.
     *
     * @param  array<int, string>  $phones
     * @return array<string, array>
     */
    public function checkMany(array $phones): array
    {
        $results = [];
        $missing = [];
        $seen = [];

        foreach ($phones as $raw) {
            $raw = trim((string) $raw);
            if ($raw === '' || isset($seen[$raw])) {
                continue;
            }
            $seen[$raw] = true;
            $phone = $this->normalize($raw);
            if ($raw === '' || $phone === '') {
                continue;
            }

            $cached = Cache::get($this->cacheKey($phone));
            if (is_array($cached)) {
                $results[$raw] = $cached;
                $this->rememberOnOrders($phone, $cached);
                continue;
            }

            $missing[$raw] = $phone;
        }

        if ($missing === [] || $this->apiKey === '') {
            return $results;
        }

        try {
            $responses = Http::pool(function (Pool $pool) use ($missing) {
                foreach ($missing as $raw => $phone) {
                    $pool->as($raw)
                        ->timeout(6)
                        ->connectTimeout(3)
                        ->withToken($this->apiKey)
                        ->post(self::BASE_URL.'/courier-check', ['phone' => $phone]);
                }
            });
        } catch (\Exception $e) {
            Log::warning('BD Courier check exception: '.$e->getMessage());

            return $results;
        }

        foreach ($missing as $raw => $phone) {
            $parsed = $this->parseResponse($responses[$raw] ?? null, $phone);
            if (! $parsed) {
                continue;
            }

            Cache::put($this->cacheKey($phone), $parsed, now()->addHours(6));
            $this->rememberOnOrders($phone, $parsed);
            $results[$raw] = $parsed;
        }

        return $results;
    }

    public function rememberOnOrders(string $phone, array $result): void
    {
        $variants = $this->phoneVariants($phone);
        if ($variants === []) {
            return;
        }

        Order::query()
            ->whereIn('customer_phone', $variants)
            ->where(function ($query) {
                $query->whereNull('fraud_checked_at')
                    ->orWhere('fraud_checked_at', '<', now()->subHours(6));
            })
            ->update([
            'fraud_success_rate' => round((float) ($result['_success_ratio'] ?? 0), 1),
            'fraud_risk_level' => (string) ($result['_risk_level'] ?? 'unknown'),
            'fraud_risk_label' => (string) ($result['_risk_label'] ?? 'Unknown'),
            'fraud_checked_at' => now(),
        ]);
    }

    public static function badge(array $result): array
    {
        return [
            'success_rate' => round((float) ($result['_success_ratio'] ?? 0), 1),
            'risk_level' => (string) ($result['_risk_level'] ?? 'unknown'),
            'risk_label' => (string) ($result['_risk_label'] ?? 'Unknown'),
            'total' => (int) ($result['data']['summary']['total_parcel'] ?? 0),
        ];
    }

    public function normalize(string $phone): string
    {
        $digits = preg_replace('/\D/', '', $phone) ?? '';
        if (str_starts_with($digits, '880') && strlen($digits) >= 13) {
            $digits = '0'.substr($digits, 3);
        }
        if (strlen($digits) === 10 && str_starts_with($digits, '1')) {
            $digits = '0'.$digits;
        }

        return $digits;
    }

    protected function parseResponse(mixed $response, string $phone): ?array
    {
        if (! $response instanceof Response) {
            return null;
        }

        if ($response->failed()) {
            Log::warning('BD Courier API error', [
                'status' => $response->status(),
                'phone' => $phone,
            ]);

            return null;
        }

        $json = $response->json();
        if (! is_array($json) || ($json['status'] ?? '') !== 'success') {
            return null;
        }

        $json['_phone'] = $phone;
        $json['_risk_level'] = $json['risk_verdict']['level'] ?? 'unknown';
        $json['_risk_label'] = $json['risk_verdict']['label'] ?? 'Unknown';
        $json['_risk_color'] = $this->riskColor($json['_risk_level']);
        $json['_success_ratio'] = (float) ($json['data']['summary']['success_ratio'] ?? 0);

        return $json;
    }

    protected function cacheKey(string $phone): string
    {
        return 'bdcourier:'.$phone;
    }

    /** @return array<int, string> */
    protected function phoneVariants(string $phone): array
    {
        $normalized = $this->normalize($phone);
        if ($normalized === '') {
            return [];
        }

        $local = ltrim($normalized, '0');

        return array_values(array_unique(array_filter([
            $phone,
            $normalized,
            $local,
            '88'.$local,
            '+88'.$local,
            '880'.$local,
        ])));
    }

    /**
     * Map risk level to a Tailwind color name for the UI.
     */
    public static function riskColor(string $level): string
    {
        return match ($level) {
            'safe'   => 'green',
            'low'    => 'blue',
            'medium' => 'amber',
            'high'   => 'red',
            'danger' => 'rose',
            default  => 'gray',
        };
    }

    /**
     * Determine if this risk level should be blocked based on admin settings.
     */
    public function shouldBlock(?array $result): bool
    {
        if (! $result) return false;

        $level = $result['_risk_level'] ?? 'unknown';

        // Check risk level blocklist
        $blockLevels = array_filter(
            array_map('trim', explode(',', (string) setting('fog_bdcourier_block_risk_levels', 'danger,high')))
        );

        if (in_array($level, $blockLevels, true)) {
            return true;
        }

        // Check minimum success rate
        $minRate = (int) setting('fog_bdcourier_min_success_rate', 0);
        if ($minRate > 0) {
            $ratio = $result['_success_ratio'] ?? 100;
            // If the customer has orders and ratio is below threshold
            $totalParcels = (int) ($result['data']['summary']['total_parcel'] ?? 0);
            if ($totalParcels > 0 && $ratio < $minRate) {
                return true;
            }
        }

        return false;
    }

    /**
     * Human-readable block reason for the customer.
     */
    public function blockMessage(?array $result): string
    {
        if (! $result) return 'অর্ডার প্রক্রিয়াকরণে সমস্যা হয়েছে।';

        $level = $result['_risk_level'] ?? '';
        $ratio = number_format($result['_success_ratio'] ?? 0, 1);

        return match ($level) {
            'danger' => "আপনার ফোন নম্বরে অস্বাভাবিক ডেলিভারি রেকর্ড পাওয়া গেছে ({$ratio}% সফলতার হার)। অর্ডার প্রক্রিয়া করা সম্ভব নয়।",
            'high'   => "আপনার ফোন নম্বরে উচ্চ ঝুঁকি চিহ্নিত হয়েছে ({$ratio}% সফলতার হার)। অর্ডার নিশ্চিত করা যাচ্ছে না।",
            default  => "আপনার ফোন নম্বরটি যাচাই করা সম্ভব হয়নি। অনুগ্রহ করে আবার চেষ্টা করুন।",
        };
    }
}
