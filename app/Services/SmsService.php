<?php

namespace App\Services;

use App\Models\Order;
use App\Models\Setting;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Log;

class SmsService
{
    private const ENDPOINT = 'https://bulksmsbd.net/api/smsapi';

    private const EVENTS = [
        'placed' => [
            'enabled'  => 'sms_notify_order_placed',
            'template' => 'sms_template_order_placed',
        ],
        'delivered' => [
            'enabled'  => 'sms_notify_order_delivered',
            'template' => 'sms_template_order_delivered',
        ],
        'cancelled' => [
            'enabled'  => 'sms_notify_order_cancelled',
            'template' => 'sms_template_order_cancelled',
        ],
    ];

    private const DEFAULT_TEMPLATES = [
        'placed'    => "Dear {customer_name}, your Order ID: {order_number} has been received successfully. Total: {currency} {order_total}.\nThank you for shopping with {site_name}!",
        'delivered' => "Dear {customer_name}, your Order ID: {order_number} has been delivered successfully. Total: {currency} {order_total}.\nThank you for shopping with {site_name}!",
        'cancelled' => "Dear {customer_name}, your Order ID: {order_number} has been cancelled. Total: {currency} {order_total}.\nIf you have any questions, please contact us at {contact_phone}.\nThank you from {site_name}!",
    ];

    public static function isConfigured(): bool
    {
        return self::getApiKey() !== '' && self::getSenderId() !== '';
    }

    public static function isEnabled(): bool
    {
        return (string) Setting::get('sms_enabled', '0') === '1' && self::isConfigured();
    }

    public static function getApiKey(): string
    {
        return trim((string) Setting::get('sms_api_key', ''));
    }

    public static function getSenderId(): string
    {
        return trim((string) Setting::get('sms_sender_id', ''));
    }

    private const DEFAULT_PASSWORD_RESET_TEMPLATE = 'Dear {customer_name}, your {site_name} password reset code is {code}. It expires in {minutes} minutes. Do not share this code.';

    public static function defaultTemplate(string $event): string
    {
        return self::DEFAULT_TEMPLATES[$event] ?? '';
    }

    public static function defaultPasswordResetTemplate(): string
    {
        return self::DEFAULT_PASSWORD_RESET_TEMPLATE;
    }

    /** Send a password reset OTP over SMS. */
    public static function sendPasswordResetCode(string $number, string $code, ?string $name = null, int $ttlMinutes = 10): array
    {
        $template = trim((string) Setting::get('sms_template_password_reset', ''));
        if ($template === '') {
            $template = self::DEFAULT_PASSWORD_RESET_TEMPLATE;
        }

        $message = str_replace(
            ['{customer_name}', '{site_name}', '{code}', '{minutes}', '{contact_phone}', '{contact_email}'],
            [
                $name ?: 'Valued Customer',
                site_name(),
                $code,
                (string) $ttlMinutes,
                (string) Setting::get('contact_phone', ''),
                (string) Setting::get('contact_email', ''),
            ],
            $template
        );

        return self::send($number, $message);
    }

    public static function sendOrderPlaced(Order $order): bool
    {
        return self::sendOrderEvent($order, 'placed');
    }

    public static function sendOrderDelivered(Order $order): bool
    {
        return self::sendOrderEvent($order, 'delivered');
    }

    public static function sendOrderCancelled(Order $order): bool
    {
        return self::sendOrderEvent($order, 'cancelled');
    }

    /**
     * Send the configured SMS for an order event, if the event is enabled.
     * Never throws so checkout/webhook flows are never interrupted.
     */
    public static function sendOrderEvent(Order $order, string $event): bool
    {
        try {
            if (! isset(self::EVENTS[$event]) || ! self::isEnabled()) {
                return false;
            }

            if ((string) Setting::get(self::EVENTS[$event]['enabled'], '1') === '0') {
                return false;
            }

            $phone = trim((string) $order->customer_phone);
            if ($phone === '') {
                return false;
            }

            $template = trim((string) Setting::get(self::EVENTS[$event]['template'], ''));
            if ($template === '') {
                $template = self::defaultTemplate($event);
            }

            $result = self::send($phone, self::renderTemplate($template, $order));

            return (bool) ($result['success'] ?? false);
        } catch (\Throwable $e) {
            Log::warning("Order SMS ({$event}) failed: " . $e->getMessage());

            return false;
        }
    }

    /**
     * Send a plain SMS through the BulkSMSBD gateway.
     *
     * @return array{success: bool, message: string, response_code?: int|string|null, number?: string}
     */
    public static function send(
        string $number,
        string $message,
        ?string $apiKey = null,
        ?string $senderId = null
    ): array {
        $apiKey   = trim((string) ($apiKey ?? self::getApiKey()));
        $senderId = trim((string) ($senderId ?? self::getSenderId()));
        $message  = trim($message);

        if ($apiKey === '') {
            return ['success' => false, 'message' => 'SMS API key is not configured.'];
        }

        if ($senderId === '') {
            return ['success' => false, 'message' => 'SMS Sender ID is not configured.'];
        }

        $msisdn = self::normalizeNumber($number);
        if ($msisdn === '') {
            return ['success' => false, 'message' => 'A valid customer phone number is required.'];
        }

        if ($message === '') {
            return ['success' => false, 'message' => 'SMS message cannot be empty.'];
        }

        try {
            $response = Http::timeout(15)
                ->connectTimeout(5)
                ->asForm()
                ->post(self::ENDPOINT, [
                    'api_key'  => $apiKey,
                    'type'     => self::isUnicode($message) ? 'unicode' : 'text',
                    'number'   => $msisdn,
                    'senderid' => $senderId,
                    'message'  => $message,
                ]);

            $json = $response->json();
            if (! is_array($json)) {
                $json = [];
            }

            $code    = $json['response_code'] ?? null;
            $success = $response->successful() && (int) $code === 202;

            if ($success) {
                return [
                    'success'       => true,
                    'message'       => (string) ($json['success_message'] ?? '') ?: 'SMS sent successfully.',
                    'response_code' => $code,
                    'number'        => $msisdn,
                ];
            }

            $error = trim((string) ($json['error_message'] ?? ''));
            if ($error === '') {
                $error = trim((string) ($json['success_message'] ?? ''));
            }
            if ($error === '') {
                $error = 'SMS gateway returned HTTP ' . $response->status() . '.';
            }

            Log::warning('[SMS] Gateway rejected message', [
                'number'        => $msisdn,
                'response_code' => $code,
                'error'         => $error,
            ]);

            return [
                'success'       => false,
                'message'       => $error,
                'response_code' => $code,
                'number'        => $msisdn,
            ];
        } catch (\Throwable $e) {
            Log::warning('[SMS] HTTP request error: ' . $e->getMessage());

            return [
                'success' => false,
                'message' => 'Connection error: ' . $e->getMessage(),
                'number'  => $msisdn,
            ];
        }
    }

    public static function sendTest(string $number, ?string $apiKey = null, ?string $senderId = null): array
    {
        $site = site_name();

        return self::send(
            $number,
            "Test SMS from {$site}. Your SMS notification settings are working.",
            $apiKey,
            $senderId
        );
    }

    public static function renderTemplate(string $template, Order $order): string
    {
        $total    = number_format((float) $order->total, 2, '.', '');
        $currency = trim((string) Setting::get('currency_code', 'BDT')) ?: 'BDT';

        $replacements = [
            '{customer_name}'      => (string) ($order->customer_name ?: 'Valued Customer'),
            '{order_number}'       => (string) $order->order_number,
            '{order_total}'        => $total,
            '{currency}'           => $currency,
            '{site_name}'          => site_name(),
            '{customer_phone}'     => (string) $order->customer_phone,
            '{city}'               => (string) ($order->city ?: ''),
            '{payment_method}'     => $order->paymentMethodLabel(),
            '{contact_phone}'      => (string) Setting::get('contact_phone', ''),
            '{contact_email}'      => (string) Setting::get('contact_email', ''),
            '{order_tracking_url}' => url('/track-order?order_number=' . urlencode((string) $order->order_number)),
        ];

        return str_replace(array_keys($replacements), array_values($replacements), $template);
    }

    /** Normalize a BD number to the 8801XXXXXXXXX format expected by BulkSMSBD. */
    private static function normalizeNumber(string $number): string
    {
        $digits = preg_replace('/\D+/', '', $number);
        if ($digits === '') {
            return '';
        }

        if (str_starts_with($digits, '880')) {
            $local = substr($digits, 3);
        } elseif (str_starts_with($digits, '88')) {
            $local = substr($digits, 2);
        } else {
            $local = ltrim($digits, '0');
        }

        if (strlen($local) === 10 && str_starts_with($local, '1')) {
            return '880' . $local;
        }

        return $digits;
    }

    private static function isUnicode(string $message): bool
    {
        return preg_match('/[^\x00-\x7F]/', $message) === 1;
    }
}
