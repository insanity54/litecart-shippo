<?php

declare(strict_types=1);

namespace LiteCartShippo\Domain;

use InvalidArgumentException;

final class OrderShipmentMapper
{
    /**
     * @param array<string, mixed> $order
     * @param array<string, mixed> $settings
     * @param array<string, mixed>|null $parcelOverride length/width/height/weight
     *        in the settings' dim/weight units, e.g. entered by staff on the
     *        admin order screen when the actual box differs from the items.
     * @return array<string, mixed>
     */
    public static function build(array $order, array $settings, ?array $parcelOverride = null): array
    {
        $items = $order['items'] ?? null;
        if (!is_array($items) || $items === []) {
            throw new InvalidArgumentException('Cannot build a Shippo shipment for an order without items.');
        }

        $from = self::fromAddress($settings);
        $to = self::destinationAddress($order['customer'] ?? []);

        if ($to['street1'] === '' || $to['city'] === '' || $to['country'] === '') {
            throw new InvalidArgumentException('The shipping address is incomplete.');
        }

        [$weightUnit, $dimensionUnit] = self::units($order, $settings);

        $parcel = $parcelOverride !== null
            ? self::parcelOverride($parcelOverride, $weightUnit, $dimensionUnit)
            : self::parcel($items, $settings, $weightUnit, $dimensionUnit);

        $payload = [
            'address_from' => $from,
            'address_to' => $to,
            'parcels' => [$parcel],
            'async' => false,
        ];

        $orderId = isset($order['id']) && (int) $order['id'] > 0 ? (int) $order['id'] : 0;
        if ($orderId > 0) {
            $payload['metadata'] = substr('LiteCart order #' . $orderId, 0, 100);
        }

        if (!empty($settings['customs_enabled']) && $from['country'] !== $to['country']) {
            $payload['customs_declaration'] = self::customsDeclaration(
                $items,
                $settings,
                $from,
                (string) ($order['currency_code'] ?? 'USD'),
                $weightUnit
            );
        }

        return $payload;
    }

    /**
     * The single parcel build() would create from the order items:
     * summed weights, largest item dimensions, module defaults as
     * fallback. Used to prefill the admin parcel fields.
     *
     * @param array<string, mixed> $order
     * @param array<string, mixed> $settings
     * @return array<string, string>
     */
    public static function defaultParcel(array $order, array $settings): array
    {
        $items = $order['items'] ?? null;
        if (!is_array($items) || $items === []) {
            throw new InvalidArgumentException('Cannot build a Shippo parcel for an order without items.');
        }

        [$weightUnit, $dimensionUnit] = self::units($order, $settings);

        return self::parcel($items, $settings, $weightUnit, $dimensionUnit);
    }

    /**
     * @param array<string, mixed> $order
     * @param array<string, mixed> $settings
     * @return array{0: string, 1: string} Shippo weight and length units
     */
    private static function units(array $order, array $settings): array
    {
        $weightUnit = (string) ($settings['weight_unit'] ?? '');
        if ($weightUnit === '') {
            $weightUnit = (string) ($order['weight_class'] ?? 'lb');
        }

        $dimensionUnit = (string) ($settings['dim_unit'] ?? 'in');

        return [
            Units::shippoWeightUnit($weightUnit),
            Units::shippoLengthUnit($dimensionUnit),
        ];
    }

    /**
     * @param array<string, mixed> $override length/width/height/weight in
     *        the $weightUnit/$dimensionUnit units
     * @return array<string, string>
     */
    private static function parcelOverride(array $override, string $weightUnit, string $dimensionUnit): array
    {
        $values = [];
        foreach (['length', 'width', 'height', 'weight'] as $field) {
            $raw = $override[$field] ?? null;
            if (!is_numeric($raw) || (float) $raw <= 0.0) {
                throw new InvalidArgumentException('Parcel ' . $field . ' must be a positive number.');
            }

            $values[$field] = self::decimal((float) $raw);
        }

        return [
            'length' => $values['length'],
            'width' => $values['width'],
            'height' => $values['height'],
            'distance_unit' => $dimensionUnit,
            'weight' => $values['weight'],
            'mass_unit' => $weightUnit,
        ];
    }

    /**
     * @param array<string, mixed> $settings
     * @return array<string, string>
     */
    private static function fromAddress(array $settings): array
    {
        $address = [
            'name' => trim((string) ($settings['from_name'] ?? '')),
            'company' => trim((string) ($settings['from_company'] ?? '')),
            'street1' => trim((string) ($settings['from_address1'] ?? '')),
            'street2' => trim((string) ($settings['from_address2'] ?? '')),
            'city' => trim((string) ($settings['from_city'] ?? '')),
            'state' => trim((string) ($settings['from_zone_code'] ?? '')),
            'zip' => trim((string) ($settings['from_postcode'] ?? '')),
            'country' => strtoupper(trim((string) ($settings['from_country_code'] ?? ''))),
            'phone' => trim((string) ($settings['from_phone'] ?? '')),
            'email' => trim((string) ($settings['from_email'] ?? '')),
        ];

        foreach (['name', 'street1', 'city', 'zip', 'country'] as $required) {
            if ($address[$required] === '') {
                throw new InvalidArgumentException('The Shippo origin address is incomplete (missing ' . $required . ').');
            }
        }

        return $address;
    }

    /**
     * @param array<string, mixed> $customer
     * @return array<string, string>
     */
    private static function destinationAddress(array $customer): array
    {
        $shipping = $customer['shipping_address'] ?? [];
        if (!is_array($shipping) || empty($shipping['address1'])) {
            $shipping = $customer;
        }

        $firstname = trim((string) ($shipping['firstname'] ?? $customer['firstname'] ?? ''));
        $lastname = trim((string) ($shipping['lastname'] ?? $customer['lastname'] ?? ''));
        $company = trim((string) ($shipping['company'] ?? $customer['company'] ?? ''));
        $name = trim($firstname . ' ' . $lastname);

        if ($name === '') {
            $name = $company;
        }

        return [
            'name' => $name,
            'company' => $company,
            'street1' => trim((string) ($shipping['address1'] ?? '')),
            'street2' => trim((string) ($shipping['address2'] ?? '')),
            'city' => trim((string) ($shipping['city'] ?? '')),
            'state' => trim((string) ($shipping['zone_code'] ?? '')),
            'zip' => trim((string) ($shipping['postcode'] ?? '')),
            'country' => strtoupper(trim((string) ($shipping['country_code'] ?? ''))),
            'phone' => trim((string) ($shipping['phone'] ?? $customer['phone'] ?? '')),
            'email' => trim((string) ($shipping['email'] ?? $customer['email'] ?? '')),
        ];
    }

    /**
     * @param array<mixed> $items
     * @param array<string, mixed> $settings
     * @return array<string, string>
     */
    private static function parcel(array $items, array $settings, string $weightUnit, string $dimensionUnit): array
    {
        $totalWeight = 0.0;
        $length = 0.0;
        $width = 0.0;
        $height = 0.0;

        foreach ($items as $item) {
            if (!is_array($item)) {
                continue;
            }

            $quantity = max(1, (int) ($item['quantity'] ?? 1));
            $itemWeightUnit = (string) ($item['weight_class'] ?? $weightUnit);
            if (!Units::isSupportedWeightUnit($itemWeightUnit)) {
                $itemWeightUnit = $weightUnit;
            }

            $totalWeight += Units::convertWeight(
                (float) ($item['weight'] ?? 0) * $quantity,
                $itemWeightUnit,
                $weightUnit
            );

            $itemUnit = (string) ($item['dim_class'] ?? $dimensionUnit);
            if (!Units::isSupportedLengthUnit($itemUnit)) {
                $itemUnit = $dimensionUnit;
            }

            $length = max($length, Units::convertLength((float) ($item['dim_x'] ?? 0), $itemUnit, $dimensionUnit));
            $width = max($width, Units::convertLength((float) ($item['dim_y'] ?? 0), $itemUnit, $dimensionUnit));
            $height = max($height, Units::convertLength((float) ($item['dim_z'] ?? 0), $itemUnit, $dimensionUnit));
        }

        if ($totalWeight <= 0.0) {
            $totalWeight = (float) ($settings['default_weight'] ?? 0.1);
        }

        if ($length <= 0.0) {
            $length = (float) ($settings['default_length'] ?? 10);
        }

        if ($width <= 0.0) {
            $width = (float) ($settings['default_width'] ?? 8);
        }

        if ($height <= 0.0) {
            $height = (float) ($settings['default_height'] ?? 4);
        }

        return [
            'length' => self::decimal(max(0.01, $length)),
            'width' => self::decimal(max(0.01, $width)),
            'height' => self::decimal(max(0.01, $height)),
            'distance_unit' => $dimensionUnit,
            'weight' => self::decimal(max(0.01, $totalWeight)),
            'mass_unit' => $weightUnit,
        ];
    }

    /**
     * @param array<mixed> $items
     * @param array<string, mixed> $settings
     * @param array<string, string> $from
     * @return array<string, mixed>
     */
    private static function customsDeclaration(
        array $items,
        array $settings,
        array $from,
        string $currencyCode,
        string $weightUnit
    ): array {
        $customsItems = [];

        foreach ($items as $item) {
            if (!is_array($item)) {
                continue;
            }

            $itemWeightUnit = (string) ($item['weight_class'] ?? $weightUnit);
            if (!Units::isSupportedWeightUnit($itemWeightUnit)) {
                $itemWeightUnit = $weightUnit;
            }

            $customsItem = [
                'description' => substr(trim((string) ($item['name'] ?? 'Merchandise')), 0, 100),
                'quantity' => max(1, (int) ($item['quantity'] ?? 1)),
                'net_weight' => self::decimal(max(0.01, Units::convertWeight((float) ($item['weight'] ?? 0), $itemWeightUnit, $weightUnit))),
                'mass_unit' => $weightUnit,
                'value_amount' => self::decimal(max(0.01, (float) ($item['price'] ?? 0))),
                'value_currency' => strtoupper($currencyCode),
                'origin_country' => $from['country'],
            ];

            $sku = trim((string) ($item['sku'] ?? ''));
            if ($sku !== '') {
                $customsItem['sku_code'] = substr($sku, 0, 100);
            }

            $tariff = trim((string) ($item['taric'] ?? ''));
            if ($tariff !== '') {
                $customsItem['tariff_number'] = substr($tariff, 0, 12);
            }

            $customsItems[] = $customsItem;
        }

        $contentsType = (string) ($settings['customs_contents_type'] ?? 'MERCHANDISE');
        $allowedContents = [
            'DOCUMENTS',
            'GIFT',
            'SAMPLE',
            'MERCHANDISE',
            'HUMANITARIAN_DONATION',
            'RETURN_MERCHANDISE',
            'OTHER',
        ];

        if (!in_array($contentsType, $allowedContents, true)) {
            $contentsType = 'MERCHANDISE';
        }

        return [
            'contents_type' => $contentsType,
            'non_delivery_option' => 'RETURN',
            'certify' => true,
            'certify_signer' => (string) ($settings['customs_signer'] ?? $from['name']),
            'items' => $customsItems,
        ];
    }

    private static function decimal(float $value): string
    {
        return number_format($value, 2, '.', '');
    }
}
