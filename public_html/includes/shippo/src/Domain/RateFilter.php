<?php

declare(strict_types=1);

namespace LiteCartShippo\Domain;

final class RateFilter
{
    /**
     * Shippo's own logo (from their docs site), shown for the synthetic
     * test carrier below. Remote https icons are rendered as-is by the
     * checkout vMod.
     */
    public const TEST_CARRIER_LOGO = 'https://docs.goshippo.com/logo/light.svg';

    public const TEST_CARRIER_NAME = 'Shippo test carrier';

    public const TEST_CARRIER_DESCRIPTION = 'for testing only';

    public static function isTestToken(string $apiToken): bool
    {
        return str_contains($apiToken, 'shippo_test_');
    }

    /**
     * The synthetic "Shippo test carrier" checkout option shown when a
     * test token is configured: Shippo's test-mode rates are placeholder
     * carrier rates, so checkout gets one clearly-labelled test option
     * (backed by the cheapest real test rate for label purchasing).
     *
     * @param array<string, mixed> $settings
     * @return array<string, mixed>
     */
    public static function testCarrierOption(float $cost, array $settings): array
    {
        return [
            'id' => 'test',
            'icon' => self::TEST_CARRIER_LOGO,
            'title' => self::TEST_CARRIER_NAME,
            'name' => self::TEST_CARRIER_NAME,
            'description' => self::TEST_CARRIER_DESCRIPTION,
            'fields' => '',
            'cost' => round($cost, 2),
            'tax_class_id' => (int) ($settings['tax_class_id'] ?? 0),
            'exclude_cheapest' => false,
        ];
    }

    /**
     * Carrier/service names to display for a label row.
     *
     * The synthetic test carrier is only a checkout display: the label
     * behind it is really bought on the cheapest test rate (e.g. USPS),
     * and that actual carrier is what tracking calls need, so it stays
     * in the database column. For orders where the customer selected
     * the test carrier, admin lists therefore show the selected names
     * and keep the actual backing rate available for display alongside.
     *
     * @return array{carrier: string, service: string, actual_carrier: string, actual_service: string}
     */
    public static function labelDisplayNames(string $shippingOptionId, string $carrier, string $serviceLevel): array
    {
        if ($shippingOptionId === 'sm_shippo:test') {
            return [
                'carrier' => self::TEST_CARRIER_NAME,
                'service' => self::TEST_CARRIER_DESCRIPTION,
                'actual_carrier' => $carrier,
                'actual_service' => $serviceLevel,
            ];
        }

        return [
            'carrier' => $carrier,
            'service' => $serviceLevel,
            'actual_carrier' => $carrier,
            'actual_service' => $serviceLevel,
        ];
    }

    /**
     * The amount to record for a checkout-selected ("quoted") rate: the
     * cost the customer was charged for shipping, in the order currency.
     *
     * Prefer the cost captured in the session rate mapping when options()
     * built the option. LiteCart cannot be relied on for the other
     * sources alone: it reloads the saved order before after_process()
     * and the database only stores the shipping option id/name, so
     * shipping_option['cost'] is usually gone by then. The persisted
     * ot_shipping_fee order-total row (the shipping line the customer
     * actually paid) is the fallback.
     *
     * @param array<string, mixed> $recorded           Session rate mapping, if any.
     * @param mixed                $shippingOptionCost $order['shipping_option']['cost'] if present.
     * @param array<int|string, mixed> $orderTotals    $order['order_total'] rows.
     */
    public static function checkoutShippingCost(array $recorded, mixed $shippingOptionCost, array $orderTotals): float
    {
        if (isset($recorded['cost']) && is_numeric($recorded['cost'])) {
            return (float) $recorded['cost'];
        }

        if (is_numeric($shippingOptionCost)) {
            return (float) $shippingOptionCost;
        }

        foreach ($orderTotals as $row) {
            if (!is_array($row)) {
                continue;
            }

            // The first ot_shipping_fee row is the gross shipping cost;
            // a later negative row (free-shipping table) is ignored.
            if (($row['module_id'] ?? '') === 'ot_shipping_fee'
                && is_numeric($row['value'] ?? null)
                && (float) $row['value'] > 0) {
                return (float) $row['value'];
            }
        }

        return 0.0;
    }

    /**
     * @param array<string, mixed> $shipment
     * @param array<string, mixed> $settings
     * @param callable(float, string, string): (float|null)|null $convert
     * @return list<array<string, mixed>>
     */
    public static function build(
        array $shipment,
        array $settings,
        string $currencyCode,
        ?callable $convert = null
    ): array {
        $rates = $shipment['rates'] ?? [];
        if (!is_array($rates)) {
            return [];
        }

        $allowedServices = self::csv((string) ($settings['service_levels'] ?? ''));
        $allowedCarriers = self::csv((string) ($settings['carriers'] ?? ''));
        $markupPercent = max(0.0, (float) ($settings['markup_percent'] ?? 0));
        $handlingFee = (float) ($settings['handling_fee'] ?? 0);
        $currencyMode = (string) ($settings['currency_mode'] ?? 'convert');
        $taxClassId = (int) ($settings['tax_class_id'] ?? 0);
        $defaultIcon = trim((string) ($settings['icon'] ?? ''));
        $sort = (string) ($settings['rate_sort'] ?? 'price');
        $maxOptions = max(1, min(50, (int) ($settings['max_options'] ?? 8)));

        $options = [];

        foreach ($rates as $rate) {
            if (!is_array($rate) || empty($rate['object_id'])) {
                continue;
            }

            $servicelevel = isset($rate['servicelevel']) && is_array($rate['servicelevel']) ? $rate['servicelevel'] : [];
            $token = strtolower((string) ($rate['servicelevel_token'] ?? $servicelevel['token'] ?? ''));
            $provider = (string) ($rate['provider'] ?? '');

            if ($allowedServices !== [] && !in_array($token, $allowedServices, true)) {
                continue;
            }

            if ($allowedCarriers !== [] && !self::carrierAllowed($provider, $token, $allowedCarriers)) {
                continue;
            }

            $amount = (float) ($rate['amount'] ?? 0);
            if ($amount <= 0) {
                continue;
            }

            $rateCurrency = strtoupper((string) ($rate['currency'] ?? $currencyCode));

            if ($rateCurrency !== strtoupper($currencyCode)) {
                if ($currencyMode === 'match' || $convert === null) {
                    continue;
                }

                $converted = $convert($amount, $rateCurrency, $currencyCode);
                if ($converted === null || $converted <= 0) {
                    continue;
                }

                $amount = (float) $converted;
            }

            $cost = round($amount * (1 + ($markupPercent / 100)) + $handlingFee, 2);
            if ($cost < 0) {
                continue;
            }

            $serviceName = trim((string) ($rate['servicelevel_name'] ?? $servicelevel['name'] ?? ''));
            $serviceLabel = self::serviceLabel($provider, $serviceName, $token);

            $estimatedDays = (int) ($rate['estimated_days'] ?? 0);
            $description = trim((string) ($rate['duration_terms'] ?? ''));
            if ($description === '' && $estimatedDays > 0) {
                $description = 'Estimated delivery: ' . $estimatedDays . ' business day' . ($estimatedDays === 1 ? '' : 's');
            }

            $providerIcon = trim((string) ($rate['provider_image_200'] ?? $rate['provider_image_75'] ?? ''));

            $options[] = [
                'id' => (string) $rate['object_id'],
                'icon' => $providerIcon !== '' ? $providerIcon : $defaultIcon,
                'title' => $serviceLabel,
                'name' => $serviceLabel,
                'description' => $description,
                'fields' => '',
                'cost' => $cost,
                'tax_class_id' => $taxClassId,
                'exclude_cheapest' => false,
                'estimated_days' => $estimatedDays,
            ];
        }

        if ($sort === 'speed') {
            usort($options, static function (array $a, array $b): int {
                $aDays = (int) $a['estimated_days'];
                $bDays = (int) $b['estimated_days'];
                if ($aDays === 0) {
                    $aDays = PHP_INT_MAX;
                }
                if ($bDays === 0) {
                    $bDays = PHP_INT_MAX;
                }

                return $aDays <=> $bDays ?: ((float) $a['cost'] <=> (float) $b['cost']);
            });
        } else {
            usort($options, static fn (array $a, array $b): int => (float) $a['cost'] <=> (float) $b['cost']);
        }

        return array_slice($options, 0, $maxOptions);
    }

    /**
     * Stable, short option id for a raw Shippo rate.
     *
     * LiteCart stores shipping option ids as `module_id:option_id` in a
     * varchar(32) column, so the option id must fit alongside the
     * `sm_shippo:` prefix (max 22 chars; 20 here leaves room for a
     * de-duplication suffix). The id is derived from the rate's service
     * and price rather than Shippo's per-shipment object_id, so it is
     * identical when the same quote is regenerated — core order
     * validation re-fetches options on the payment-gateway return and
     * rejects the order if the selected id is no longer present.
     *
     * @param array<string, mixed> $rate
     */
    public static function optionId(array $rate): string
    {
        $servicelevel = isset($rate['servicelevel']) && is_array($rate['servicelevel']) ? $rate['servicelevel'] : [];
        $token = strtolower((string) ($rate['servicelevel_token'] ?? $servicelevel['token'] ?? ''));
        $provider = strtolower((string) ($rate['provider'] ?? ''));
        $amount = number_format((float) ($rate['amount'] ?? 0), 2, '.', '');
        $currency = strtoupper((string) ($rate['currency'] ?? ''));
        $days = (string) (int) ($rate['estimated_days'] ?? 0);

        return substr(hash('sha256', implode('|', [$token, $provider, $amount, $currency, $days])), 0, 20);
    }

    private static function serviceLabel(string $provider, string $serviceName, string $token): string
    {
        $serviceName = trim($serviceName);
        $generic = ['', 'shipping', 'rate', 'standard', 'standard shipping', 'ground shipping'];

        if (in_array(strtolower($serviceName), $generic, true) && $token !== '') {
            $serviceName = self::humanizeToken($token);
        }

        if ($serviceName === '') {
            $serviceName = 'Shipping';
        }

        $providerWords = preg_split('#\s+#', strtolower(trim($provider)), -1, PREG_SPLIT_NO_EMPTY) ?: [];
        $firstServiceWord = strtolower((string) strtok($serviceName, ' '));

        if ($provider !== '' && !in_array($firstServiceWord, $providerWords, true)) {
            return trim($provider . ' ' . $serviceName);
        }

        return $serviceName;
    }

    private static function humanizeToken(string $token): string
    {
        $acronyms = [
            'usps' => 'USPS',
            'ups' => 'UPS',
            'dhl' => 'DHL',
            'fedex' => 'FedEx',
            'dpd' => 'DPD',
            'gls' => 'GLS',
            'tnt' => 'TNT',
            'lso' => 'LSO',
            'ontrac' => 'OnTrac',
        ];

        $words = preg_split('#_+#', strtolower($token), -1, PREG_SPLIT_NO_EMPTY) ?: [];
        $words = array_map(static function (string $word) use ($acronyms): string {
            return $acronyms[$word] ?? ucfirst($word);
        }, $words);

        return trim(implode(' ', $words));
    }

    /**
     * @return list<string>
     */
    private static function csv(string $value): array
    {
        $values = array_map(
            static fn (string $item): string => strtolower(trim($item)),
            explode(',', $value)
        );

        return array_values(array_filter($values, static fn (string $item): bool => $item !== ''));
    }

    /**
     * @param list<string> $allowed
     */
    private static function carrierAllowed(string $provider, string $token, array $allowed): bool
    {
        $provider = strtolower($provider);
        if ($provider !== '' && in_array($provider, $allowed, true)) {
            return true;
        }

        $prefix = strtolower((string) strtok($token, '_'));

        return $prefix !== '' && in_array($prefix, $allowed, true);
    }
}
