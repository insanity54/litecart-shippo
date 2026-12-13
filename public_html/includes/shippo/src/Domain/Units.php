<?php

declare(strict_types=1);

namespace LiteCartShippo\Domain;

final class Units
{
    /** @var array<string, float> */
    private const WEIGHT_FACTORS = [
        'kg' => 1.0,
        'g' => 1000.0,
        'dwt' => 643.01493137256,
        'lb' => 2.2046,
        'oz' => 35.274,
        'st' => 0.1575,
    ];

    /** @var array<string, float> */
    private const LENGTH_FACTORS = [
        'm' => 1.0,
        'cm' => 100.0,
        'dm' => 10.0,
        'mm' => 1000.0,
        'in' => 39.37,
        'ft' => 3.2808,
        'yd' => 1.0936133,
    ];

    /** @var array<string, string> */
    private const WEIGHT_ALIASES = [
        'kilogram' => 'kg',
        'kilograms' => 'kg',
        'gram' => 'g',
        'grams' => 'g',
        'pound' => 'lb',
        'pounds' => 'lb',
        'lbs' => 'lb',
        'ounce' => 'oz',
        'ounces' => 'oz',
    ];

    /** @var array<string, string> */
    private const LENGTH_ALIASES = [
        'meter' => 'm',
        'meters' => 'm',
        'metre' => 'm',
        'metres' => 'm',
        'centimeter' => 'cm',
        'centimeters' => 'cm',
        'centimetre' => 'cm',
        'centimetres' => 'cm',
        'millimeter' => 'mm',
        'millimeters' => 'mm',
        'inch' => 'in',
        'inches' => 'in',
        'foot' => 'ft',
        'feet' => 'ft',
    ];

    public static function convertWeight(float $value, string $from, string $to): float
    {
        $from = self::normalise($from, self::WEIGHT_ALIASES, 'kg');
        $to = self::normalise($to, self::WEIGHT_ALIASES, 'kg');

        if (!isset(self::WEIGHT_FACTORS[$from]) || !isset(self::WEIGHT_FACTORS[$to])) {
            throw new \InvalidArgumentException('Unsupported weight unit: ' . $from . ' -> ' . $to);
        }

        if ($from === $to || $value == 0.0) {
            return $value;
        }

        return $value * (self::WEIGHT_FACTORS[$to] / self::WEIGHT_FACTORS[$from]);
    }

    public static function convertLength(float $value, string $from, string $to): float
    {
        $from = self::normalise($from, self::LENGTH_ALIASES, 'm');
        $to = self::normalise($to, self::LENGTH_ALIASES, 'm');

        if (!isset(self::LENGTH_FACTORS[$from]) || !isset(self::LENGTH_FACTORS[$to])) {
            throw new \InvalidArgumentException('Unsupported length unit: ' . $from . ' -> ' . $to);
        }

        if ($from === $to || $value == 0.0) {
            return $value;
        }

        return $value * (self::LENGTH_FACTORS[$to] / self::LENGTH_FACTORS[$from]);
    }

    public static function isSupportedWeightUnit(string $unit): bool
    {
        $unit = strtolower(trim($unit));

        return isset(self::WEIGHT_FACTORS[self::WEIGHT_ALIASES[$unit] ?? $unit]);
    }

    public static function isSupportedLengthUnit(string $unit): bool
    {
        $unit = strtolower(trim($unit));

        return isset(self::LENGTH_FACTORS[self::LENGTH_ALIASES[$unit] ?? $unit]);
    }

    public static function shippoWeightUnit(string $unit): string
    {
        $unit = strtolower(trim($unit));

        return in_array($unit, ['g', 'kg', 'lb', 'oz'], true) ? $unit : 'lb';
    }

    public static function shippoLengthUnit(string $unit): string
    {
        $unit = strtolower(trim($unit));

        if (in_array($unit, ['cm', 'in', 'ft', 'm', 'mm', 'yd'], true)) {
            return $unit;
        }

        if ($unit === 'dm') {
            return 'cm';
        }

        return in_array($unit, ['cm', 'mm', 'm', 'dm'], true) ? 'cm' : 'in';
    }

    /**
     * @param array<string, string> $aliases
     */
    private static function normalise(string $unit, array $aliases, string $fallback): string
    {
        $unit = strtolower(trim($unit));

        return $aliases[$unit] ?? ($unit !== '' ? $unit : $fallback);
    }
}
