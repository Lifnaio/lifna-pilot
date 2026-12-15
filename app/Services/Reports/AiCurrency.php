<?php

namespace App\Services\Reports;

use Illuminate\Support\Number;

/** The currency AI costs and budgets are shown and entered in. Anthropic's prices are in US dollars. */
class AiCurrency
{
    public static function code(): string
    {
        return strtoupper((string) config('pilot.ai.currency', 'usd')) ?: 'USD';
    }

    public static function rate(): float
    {
        $rate = (float) config('pilot.ai.usd_rate', 1);

        return self::code() === 'USD' || $rate <= 0 ? 1.0 : $rate;
    }

    public static function format(float $amount, int $decimals = 2): string
    {
        return Number::currency($amount, in: self::code(), locale: self::locale(), precision: $decimals);
    }

    /** "US dollars", "pounds sterling": for sentences such as "in pounds sterling". */
    public static function name(): string
    {
        return match (self::code()) {
            'USD' => 'US dollars',
            'GBP' => 'pounds sterling',
            'EUR' => 'euros',
            default => self::code(),
        };
    }

    private static function locale(): string
    {
        return match (self::code()) {
            'GBP' => 'en_GB',
            'EUR' => 'en_IE',
            default => 'en_US',
        };
    }
}
