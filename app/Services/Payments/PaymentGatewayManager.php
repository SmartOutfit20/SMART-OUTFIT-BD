<?php

namespace App\Services\Payments;

class PaymentGatewayManager
{
    /** @var array<string, class-string<PaymentGatewayInterface>> */
    private const DRIVERS = [
        'bkash_merchant' => BkashMerchantGateway::class,
        'nagad_merchant' => NagadMerchantGateway::class,
        'sslcommerz'     => SslcommerzGateway::class,
        'aamarpay'       => AamarpayGateway::class,
        'eps'            => EpsGateway::class,
    ];

    /**
     * Admin-editable metadata. `secret` fields are never echoed back to the browser.
     */
    public const DEFINITIONS = [
        'bkash_merchant' => [
            'label'       => 'bKash Merchant',
            'short'       => 'bKash',
            'brand'       => 'bkash',
            'color'       => '#e2136e',
            'logo'        => '/images/payments/bkash.png',
            'description' => 'Hosted bKash Tokenized Checkout. Customers pay from their bKash wallet or a saved card.',
            'docs'        => 'https://developer.bka.sh/docs/create-payment',
            'note'        => 'Sandbox credentials are pre-filled. The callback URL must be publicly reachable; live payments also require bKash IP whitelisting.',
            'actions'     => ['callback'],
            'fields'      => [
                ['key' => 'app_key', 'label' => 'App Key', 'required' => true],
                ['key' => 'app_secret', 'label' => 'App Secret', 'required' => true, 'secret' => true],
                ['key' => 'username', 'label' => 'Username', 'required' => true],
                ['key' => 'password', 'label' => 'Password', 'required' => true, 'secret' => true],
            ],
        ],

        'nagad_merchant' => [
            'label'       => 'Nagad Merchant',
            'short'       => 'Nagad',
            'brand'       => 'nagad',
            'color'       => '#f36b21',
            'logo'        => '/images/payments/nagad.png',
            'description' => 'Nagad Merchant Checkout with RSA-signed initialization and server-to-server verification.',
            'docs'        => 'https://developer.mynagad.com/',
            'note'        => 'Nagad issues sandbox keys per merchant. Paste the merchant ID, wallet account number and the RSA key pair from the Nagad merchant portal. Server IP whitelisting is required for live.',
            'actions'     => ['callback'],
            'fields'      => [
                ['key' => 'merchant_id', 'label' => 'Merchant ID', 'required' => true],
                ['key' => 'account_number', 'label' => 'Merchant Account Number', 'required' => true],
                ['key' => 'private_key', 'label' => 'Merchant Private Key (PEM)', 'required' => true, 'secret' => true, 'type' => 'textarea'],
                ['key' => 'pg_public_key', 'label' => 'Nagad PG Public Key (PEM)', 'required' => true, 'type' => 'textarea'],
                ['key' => 'base_url', 'label' => 'Custom Sandbox Base URL (optional)', 'required' => false, 'help' => 'Leave blank to use the default Nagad sandbox host.'],
            ],
        ],

        'sslcommerz' => [
            'label'       => 'SSLCommerz',
            'short'       => 'SSLCommerz',
            'brand'       => 'sslcommerz',
            'color'       => '#0f4c81',
            'logo'        => null,
            'description' => 'SSLCommerz hosted checkout with card, mobile banking and internet banking.',
            'docs'        => 'https://developer.sslcommerz.com/doc/v4/',
            'note'        => 'Sandbox store is pre-filled with the public testbox credentials. Switch to live mode and paste your live store credentials before accepting real payments.',
            'actions'     => ['success', 'fail', 'cancel', 'ipn'],
            'fields'      => [
                ['key' => 'store_id', 'label' => 'Store ID', 'required' => true],
                ['key' => 'store_password', 'label' => 'Store Password', 'required' => true, 'secret' => true],
            ],
        ],

        'aamarpay' => [
            'label'       => 'aamarPay',
            'short'       => 'aamarPay',
            'brand'       => 'aamarpay',
            'color'       => '#00a651',
            'logo'        => null,
            'description' => 'aamarPay hosted checkout for cards, bKash, Nagad, Rocket and bank transfers.',
            'docs'        => 'https://aamarpay.readme.io/',
            'note'        => 'Sandbox credentials are pre-filled. Every successful callback is re-checked with the aamarPay trxcheck API before the order is marked paid.',
            'actions'     => ['success', 'fail', 'cancel'],
            'fields'      => [
                ['key' => 'store_id', 'label' => 'Store ID', 'required' => true],
                ['key' => 'signature_key', 'label' => 'Signature Key', 'required' => true, 'secret' => true],
            ],
        ],

        'eps' => [
            'label'       => 'EPS',
            'short'       => 'EPS',
            'brand'       => 'eps',
            'color'       => '#1f6fb2',
            'logo'        => null,
            'description' => 'Easy Payment System (EPS) hosted checkout with cards and internet banking.',
            'docs'        => 'https://www.eps.com.bd/',
            'note'        => 'EPS issues per-merchant sandbox credentials. Paste the username, password, device type, hash key, merchant ID and store ID from EPS. The gateway stays disabled until every field is filled.',
            'actions'     => ['success', 'fail', 'cancel'],
            'fields'      => [
                ['key' => 'username', 'label' => 'Username', 'required' => true],
                ['key' => 'password', 'label' => 'Password', 'required' => true, 'secret' => true],
                ['key' => 'device_type_id', 'label' => 'Device Type ID', 'required' => true],
                ['key' => 'hash_key', 'label' => 'Hash Key', 'required' => true, 'secret' => true],
                ['key' => 'merchant_id', 'label' => 'Merchant ID', 'required' => true],
                ['key' => 'store_id', 'label' => 'Store ID', 'required' => true],
            ],
        ],
    ];

    public function has(string $key): bool
    {
        return isset(self::DRIVERS[$key]);
    }

    /** @return string[] */
    public function keys(): array
    {
        return array_keys(self::DRIVERS);
    }

    public function driver(string $key): PaymentGatewayInterface
    {
        if (! $this->has($key)) {
            throw new PaymentGatewayException('Unknown payment gateway: '.$key);
        }

        return app(self::DRIVERS[$key]);
    }

    public function definition(string $key): array
    {
        return self::DEFINITIONS[$key] ?? throw new PaymentGatewayException('Unknown payment gateway: '.$key);
    }

    /** @return array<string, PaymentGatewayInterface> */
    public function available(): array
    {
        $available = [];

        foreach ($this->keys() as $key) {
            $driver = $this->driver($key);
            if ($driver->isEnabled() && $driver->isConfigured()) {
                $available[$key] = $driver;
            }
        }

        return $available;
    }

    /** Public checkout metadata — never contains credentials. */
    public function checkoutMethods(): array
    {
        return array_values(array_map(function (PaymentGatewayInterface $driver) {
            $definition = $this->definition($driver->key());

            return [
                'key'         => $driver->key(),
                'label'       => $definition['label'],
                'short'       => $definition['short'],
                'brand'       => $definition['brand'],
                'color'       => $definition['color'],
                'logo'        => $definition['logo'],
                'description' => $definition['description'],
                'sandbox'     => $driver->isSandbox(),
            ];
        }, $this->available()));
    }

    /** Full admin payload with masked secret values. */
    public function adminPayload(): array
    {
        return array_values(array_map(function (string $key) {
            $definition = $this->definition($key);
            $driver = $this->driver($key);
            $prefix = 'pay_gateway_'.$this->settingSuffix($key).'_';

            $fields = array_map(function (array $field) use ($prefix) {
                $stored = (string) setting($prefix.$field['key'], '');
                $secret = (bool) ($field['secret'] ?? false);

                return array_merge($field, [
                    'value'     => $secret ? '' : $stored,
                    'has_value' => $stored !== '',
                    'type'      => $field['type'] ?? ($secret ? 'password' : 'text'),
                ]);
            }, $definition['fields']);

            $callbackUrls = [];
            foreach ($definition['actions'] as $action) {
                $callbackUrls[$action] = url('/payment/callback/'.$key.'/'.$action.'/{ORDER_NUMBER}');
            }

            return [
                'key'           => $key,
                'label'         => $definition['label'],
                'short'         => $definition['short'],
                'brand'         => $definition['brand'],
                'color'         => $definition['color'],
                'logo'          => $definition['logo'],
                'description'   => $definition['description'],
                'docs'          => $definition['docs'],
                'note'          => $definition['note'],
                'fields'        => $fields,
                'enabled'       => $driver->isEnabled(),
                'mode'          => $driver->isSandbox() ? 'sandbox' : 'live',
                'configured'    => $driver->isConfigured(),
                'available'     => $driver->isEnabled() && $driver->isConfigured(),
                'callback_urls' => $callbackUrls,
            ];
        }, $this->keys()));
    }

    /** Setting key middle part: pay_gateway_{suffix}_{field}. */
    public function settingSuffix(string $key): string
    {
        return match ($key) {
            'bkash_merchant' => 'bkash',
            'nagad_merchant' => 'nagad',
            default          => $key,
        };
    }

    public function settingPrefix(string $key): string
    {
        return 'pay_gateway_'.$this->settingSuffix($key).'_';
    }

    /** @return string[] */
    public function methodKeys(): array
    {
        return $this->keys();
    }
}
