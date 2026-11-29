<?php

/*
|--------------------------------------------------------------------------
| Selectable currencies (General Settings)
|--------------------------------------------------------------------------
| Only the display symbol/format changes – stored amounts are never converted.
*/
return [
    'default' => 'USD',

    'list' => [
        'USD' => ['name' => 'US Dollar', 'symbol' => '$', 'decimals' => 2],
        'EUR' => ['name' => 'Euro', 'symbol' => '€', 'decimals' => 2],
        'GBP' => ['name' => 'British Pound', 'symbol' => '£', 'decimals' => 2],
        'BDT' => ['name' => 'Bangladeshi Taka', 'symbol' => '৳', 'decimals' => 2],
        'INR' => ['name' => 'Indian Rupee', 'symbol' => '₹', 'decimals' => 2],
        'PKR' => ['name' => 'Pakistani Rupee', 'symbol' => '₨', 'decimals' => 2],
        'NPR' => ['name' => 'Nepalese Rupee', 'symbol' => 'रू', 'decimals' => 2],
        'LKR' => ['name' => 'Sri Lankan Rupee', 'symbol' => 'Rs', 'decimals' => 2],
        'AED' => ['name' => 'UAE Dirham', 'symbol' => 'د.إ', 'decimals' => 2],
        'SAR' => ['name' => 'Saudi Riyal', 'symbol' => '﷼', 'decimals' => 2],
        'QAR' => ['name' => 'Qatari Riyal', 'symbol' => 'QR', 'decimals' => 2],
        'KWD' => ['name' => 'Kuwaiti Dinar', 'symbol' => 'KD', 'decimals' => 3],
        'MYR' => ['name' => 'Malaysian Ringgit', 'symbol' => 'RM', 'decimals' => 2],
        'SGD' => ['name' => 'Singapore Dollar', 'symbol' => 'S$', 'decimals' => 2],
        'AUD' => ['name' => 'Australian Dollar', 'symbol' => 'A$', 'decimals' => 2],
        'CAD' => ['name' => 'Canadian Dollar', 'symbol' => 'C$', 'decimals' => 2],
        'JPY' => ['name' => 'Japanese Yen', 'symbol' => '¥', 'decimals' => 0],
        'CNY' => ['name' => 'Chinese Yuan', 'symbol' => 'CN¥', 'decimals' => 2],
        'TRY' => ['name' => 'Turkish Lira', 'symbol' => '₺', 'decimals' => 2],
        'CHF' => ['name' => 'Swiss Franc', 'symbol' => 'CHF', 'decimals' => 2],
    ],
];
