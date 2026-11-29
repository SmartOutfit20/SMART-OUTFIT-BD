<?php

namespace App\Support\Concerns;

/**
 * Storefront content entered in Bengali lives in the base column; the English
 * version lives in the matching `*_en` column and wins when the active locale
 * is English. Missing English text falls back to the Bengali original.
 */
trait LocalizesContent
{
    protected function localizedContentValue(?string $base, ?string $english): ?string
    {
        if (app()->getLocale() === 'en' && is_string($english) && trim($english) !== '') {
            return $english;
        }

        return $base;
    }
}
