<?php

declare(strict_types=1);

namespace LiteCartShippo\Tests;

use InvalidArgumentException;
use LiteCartShippo\Domain\OrderShipmentMapper;
use PHPUnit\Framework\TestCase;

final class OrderShipmentMapperTest extends TestCase
{
    /**
     * @return array<string, mixed>
     */
    private function settings(): array
    {
        return [
            'weight_unit' => 'lb',
            'dim_unit' => 'in',
            'from_name' => 'Warehouse',
            'from_company' => 'Example Store',
            'from_address1' => '500 Industrial Way',
            'from_address2' => 'Suite 2',
            'from_city' => 'San Jose',
            'from_zone_code' => 'CA',
            'from_postcode' => '95122',
            'from_country_code' => 'US',
            'from_phone' => '+1 555 0100',
            'from_email' => 'ship@example.test',
            'default_length' => '10',
            'default_width' => '8',
            'default_height' => '4',
            'default_weight' => '0.5',
            'customs_enabled' => '1',
            'customs_signer' => 'Warehouse Manager',
        ];
    }

    /**
     * @return array<string, mixed>
     */
    private function order(string $countryCode = 'US'): array
    {
        return [
            'id' => 42,
            'currency_code' => 'USD',
            'weight_class' => 'kg',
            'items' => [
                [
                    'name' => 'Cotton Shirt',
                    'sku' => 'SHIRT-1',
                    'quantity' => 2,
                    'price' => 12.50,
                    'weight' => 0.5,
                    'weight_class' => 'kg',
                    'dim_x' => 30,
                    'dim_y' => 20,
                    'dim_z' => 5,
                    'dim_class' => 'cm',
                    'taric' => '6109.10',
                ],
            ],
            'customer' => [
                'firstname' => 'Ada',
                'lastname' => 'Lovelace',
                'company' => 'Analytical Engines',
                'address1' => '1 Main Street',
                'address2' => 'Apt 4',
                'city' => 'Austin',
                'zone_code' => 'TX',
                'postcode' => '78701',
                'country_code' => $countryCode,
                'phone' => '+1 555 0199',
                'email' => 'ada@example.test',
            ],
        ];
    }

    public function testItMapsAddressesParcelAndMetadata(): void
    {
        $payload = OrderShipmentMapper::build($this->order(), $this->settings());

        self::assertSame('Warehouse', $payload['address_from']['name']);
        self::assertSame('US', $payload['address_from']['country']);
        self::assertSame('1 Main Street', $payload['address_to']['street1']);
        self::assertSame('TX', $payload['address_to']['state']);
        self::assertSame('78701', $payload['address_to']['zip']);
        self::assertSame('LiteCart order #42', $payload['metadata']);
        self::assertFalse($payload['async']);

        $parcel = $payload['parcels'][0];
        self::assertSame('lb', $parcel['mass_unit']);
        self::assertSame('in', $parcel['distance_unit']);
        self::assertEqualsWithDelta(2.2, (float) $parcel['weight'], 0.0001);
        self::assertEqualsWithDelta(11.81, (float) $parcel['length'], 0.01);
        self::assertEqualsWithDelta(7.87, (float) $parcel['width'], 0.01);
        self::assertEqualsWithDelta(1.97, (float) $parcel['height'], 0.01);

        self::assertArrayNotHasKey('customs_declaration', $payload);
    }

    public function testItBuildsCustomsForCrossBorderShipments(): void
    {
        $payload = OrderShipmentMapper::build($this->order('DE'), $this->settings());

        self::assertArrayHasKey('customs_declaration', $payload);

        $declaration = $payload['customs_declaration'];
        self::assertSame('MERCHANDISE', $declaration['contents_type']);
        self::assertSame('RETURN', $declaration['non_delivery_option']);
        self::assertTrue($declaration['certify']);
        self::assertSame('Warehouse Manager', $declaration['certify_signer']);

        $item = $declaration['items'][0];
        self::assertSame('Cotton Shirt', $item['description']);
        self::assertSame(2, $item['quantity']);
        self::assertSame('US', $item['origin_country']);
        self::assertSame('12.50', $item['value_amount']);
        self::assertSame('6109.10', $item['tariff_number']);
    }

    public function testItFallsBackToDefaultParcelDimensions(): void
    {
        $order = $this->order();
        $order['items'][0]['weight'] = 0;
        $order['items'][0]['dim_x'] = 0;
        $order['items'][0]['dim_y'] = 0;
        $order['items'][0]['dim_z'] = 0;

        $payload = OrderShipmentMapper::build($order, $this->settings());
        $parcel = $payload['parcels'][0];

        self::assertSame('0.50', $parcel['weight']);
        self::assertSame('10.00', $parcel['length']);
        self::assertSame('8.00', $parcel['width']);
        self::assertSame('4.00', $parcel['height']);
    }

    public function testItUsesACallerSuppliedParcelOverride(): void
    {
        $payload = OrderShipmentMapper::build($this->order(), $this->settings(), [
            'length' => '12',
            'width' => '9',
            'height' => '6',
            'weight' => '3.25',
        ]);

        $parcel = $payload['parcels'][0];
        self::assertSame('12.00', $parcel['length']);
        self::assertSame('9.00', $parcel['width']);
        self::assertSame('6.00', $parcel['height']);
        self::assertSame('3.25', $parcel['weight']);
        self::assertSame('in', $parcel['distance_unit']);
        self::assertSame('lb', $parcel['mass_unit']);
    }

    public function testItRejectsANonPositiveParcelOverride(): void
    {
        $this->expectException(InvalidArgumentException::class);
        $this->expectExceptionMessage('Parcel length must be a positive number.');

        OrderShipmentMapper::build($this->order(), $this->settings(), [
            'length' => '0',
            'width' => '9',
            'height' => '6',
            'weight' => '3',
        ]);
    }

    public function testItRejectsAnIncompleteOriginAddress(): void
    {
        $settings = $this->settings();
        $settings['from_address1'] = '';

        $this->expectException(InvalidArgumentException::class);

        OrderShipmentMapper::build($this->order(), $settings);
    }

    public function testItRejectsAnIncompleteDestinationAddress(): void
    {
        $order = $this->order();
        $order['customer']['city'] = '';

        $this->expectException(InvalidArgumentException::class);

        OrderShipmentMapper::build($order, $this->settings());
    }
}
