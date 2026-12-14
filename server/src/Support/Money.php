<?php

namespace Fleetbase\Rentals\Support;

use Money\Currencies\ISOCurrencies;
use Money\Currency;
use Money\Formatter\IntlMoneyFormatter;
use Money\Money as MoneyValue;

/**
 * Amounts in minor units, written for people: "$1,234.50".
 */
class Money
{
    public static function format(?int $amount, ?string $currency, string $locale = 'en_US'): string
    {
        $currency = strtoupper((string) ($currency ?: 'USD'));

        try {
            $formatter = new IntlMoneyFormatter(new \NumberFormatter($locale, \NumberFormatter::CURRENCY), new ISOCurrencies());

            return $formatter->format(new MoneyValue((int) $amount, new Currency($currency)));
        } catch (\Throwable) {
            return sprintf('%s %s', $currency, number_format(((int) $amount) / 100, 2));
        }
    }
}
