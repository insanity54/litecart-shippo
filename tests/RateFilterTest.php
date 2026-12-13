<?php

declare(strict_types=1);

namespace LiteCartShippo\Tests;

use LiteCartShippo\Domain\RateFilter;
use PHPUnit\Framework\TestCase;

final class RateFilterTest extends TestCase
{
    /**
     * @return array<string, mixed>
     */
    private function shipment(): array
    {
        return [
            'object_id' => 'shipment_1',
            'rates' => [
                [
                    'object_id' => 'rate_usps',
                    'provider' => 'USPS',
                    'servicelevel_token' => 'usps_ground_advantage',
                    'servicelevel_name' => 'Shipping',
                    'amount' => '5.00',
                    'currency' => 'USD',
                    'estimated_days' => 5,
                    'provider_image_200' => 'https://cdn.test/usps.png',
                ],
                [
                    'object_id' => 'rate_ups',
                    'provider' => 'UPS',
                    'servicelevel_token' => 'ups_ground',
                    'servicelevel_name' => 'Ground',
                    'amount' => '10.00',
                    'currency' => 'USD',
                    'estimated_days' => 2,
                ],
                [
                    'object_id' => 'rate_dhl',
                    'provider' => 'DHL',
                    'servicelevel_token' => 'dhl_express',
                    'servicelevel_name' => 'Express',
                    'amount' => '8.00',
                    'currency' => 'EUR',
                    'estimated_days' => 1,
                ],
            ],
        ];
    }

    public function testItAppliesMarkupHandlingAndCurrencyConversion(): void
    {
        $options = RateFilter::build(
            $this->shipment(),
            [
                'markup_percent' => '10',
                'handling_fee' => '1',
                'currency_mode' => 'convert',
                'icon' => 'images/shipping.png',
            ],
            'USD',
            static fn (float $amount, string $from, string $to): float => $from === 'EUR' && $to === 'USD' ? $amount * 1.1 : $amount
        );

        self::assertCount(3, $options);
        self::assertSame('rate_usps', $options[0]['id']);
        self::assertSame('USPS Ground Advantage', $options[0]['title']);
        self::assertSame('USPS Ground Advantage', $options[0]['name']);
        self::assertSame('https://cdn.test/usps.png', $options[0]['icon']);
        self::assertSame('Estimated delivery: 5 business days', $options[0]['description']);
        self::assertSame(6.50, $options[0]['cost']);
        self::assertSame('rate_dhl', $options[1]['id']);
        self::assertSame('DHL Express', $options[1]['title']);
        self::assertSame('images/shipping.png', $options[1]['icon']);
        self::assertSame(10.68, $options[1]['cost']);
        self::assertSame('rate_ups', $options[2]['id']);
        self::assertSame('UPS Ground', $options[2]['title']);
        self::assertSame(12.00, $options[2]['cost']);
    }

    public function testItFiltersByServiceAndCarrier(): void
    {
        $options = RateFilter::build(
            $this->shipment(),
            [
                'service_levels' => 'usps_ground_advantage,ups_ground',
                'carriers' => 'usps',
            ],
            'USD'
        );

        self::assertCount(1, $options);
        self::assertSame('rate_usps', $options[0]['id']);
    }

    public function testItCanHideForeignCurrencyRates(): void
    {
        $options = RateFilter::build(
            $this->shipment(),
            ['currency_mode' => 'match'],
            'USD'
        );

        self::assertSame(['rate_usps', 'rate_ups'], array_column($options, 'id'));
    }

    public function testItSortsByEstimatedDaysWhenRequested(): void
    {
        $options = RateFilter::build(
            $this->shipment(),
            ['rate_sort' => 'speed'],
            'USD',
            static fn (float $amount, string $from, string $to): float => $amount
        );

        self::assertSame(['rate_dhl', 'rate_ups', 'rate_usps'], array_column($options, 'id'));
    }

    public function testItLimitsTheNumberOfOptions(): void
    {
        $options = RateFilter::build(
            $this->shipment(),
            ['max_options' => '1'],
            'USD'
        );

        self::assertCount(1, $options);
        self::assertSame('rate_usps', $options[0]['id']);
    }

    public function testItSkipsRatesWithoutIdsOrAmounts(): void
    {
        $shipment = [
            'rates' => [
                ['provider' => 'USPS', 'amount' => '4.00', 'currency' => 'USD'],
                ['object_id' => 'zero', 'amount' => '0', 'currency' => 'USD'],
                ['object_id' => 'valid', 'provider' => 'USPS', 'amount' => '4.00', 'currency' => 'USD'],
            ],
        ];

        $options = RateFilter::build($shipment, [], 'USD');

        self::assertSame(['valid'], array_column($options, 'id'));
    }

    public function testItReadsNestedServicelevelFromRealShippoPayload(): void
    {
        // Shape returned by the Shippo API (verified against cached live
        // responses): service name/token live in the nested `servicelevel`
        // object, and test-mode `estimated_days` is a uniform placeholder
        // while `duration_terms` carries the per-service transit wording.
        $shipment = [
            'object_id' => 'shipment_real',
            'rates' => [
                [
                    'object_id' => 'rate_ga',
                    'provider' => 'USPS',
                    'servicelevel' => ['name' => 'Ground Advantage', 'token' => 'usps_ground_advantage'],
                    'amount' => '5.47',
                    'currency' => 'USD',
                    'estimated_days' => 2,
                    'duration_terms' => 'Delivery in 2 to 5 days.',
                    'provider_image_200' => 'https://cdn.test/USPS.png',
                ],
                [
                    'object_id' => 'rate_pm',
                    'provider' => 'USPS',
                    'servicelevel' => ['name' => 'Priority Mail', 'token' => 'usps_priority'],
                    'amount' => '8.41',
                    'currency' => 'USD',
                    'estimated_days' => 2,
                    'duration_terms' => 'Delivery within 1, 2, or 3 days based on origin and destination.',
                    'provider_image_200' => 'https://cdn.test/USPS.png',
                ],
                [
                    'object_id' => 'rate_pme',
                    'provider' => 'USPS',
                    'servicelevel' => ['name' => 'Priority Mail Express', 'token' => 'usps_priority_express'],
                    'amount' => '32.51',
                    'currency' => 'USD',
                    'estimated_days' => 2,
                    'duration_terms' => 'Overnight delivery to most U.S. locations.',
                    'provider_image_200' => 'https://cdn.test/USPS.png',
                ],
            ],
        ];

        $options = RateFilter::build($shipment, [], 'USD');

        self::assertSame(
            ['USPS Ground Advantage', 'USPS Priority Mail', 'USPS Priority Mail Express'],
            array_column($options, 'title')
        );
        self::assertSame(
            [
                'Delivery in 2 to 5 days.',
                'Delivery within 1, 2, or 3 days based on origin and destination.',
                'Overnight delivery to most U.S. locations.',
            ],
            array_column($options, 'description')
        );

        $filtered = RateFilter::build($shipment, ['service_levels' => 'usps_priority'], 'USD');

        self::assertSame(['rate_pm'], array_column($filtered, 'id'));
    }

    public function testOptionIdIsStableAcrossShipmentsAndFitsLiteCartColumn(): void
    {
        // Regenerated Shippo shipments mint new rate object ids. The
        // checkout option id must survive that (core validation
        // re-fetches options after the payment redirect) and must fit
        // in LiteCart's "sm_shippo:<id>" varchar(32) column.
        $first = [
            'object_id' => '11111111-2222-3333-4444-555555555555',
            'provider' => 'USPS',
            'servicelevel' => ['name' => 'Ground Advantage', 'token' => 'usps_ground_advantage'],
            'amount' => '5.47',
            'currency' => 'USD',
            'estimated_days' => 2,
        ];
        $regenerated = $first;
        $regenerated['object_id'] = '99999999-8888-7777-6666-555555555555';

        $otherService = $first;
        $otherService['servicelevel'] = ['name' => 'Priority Mail', 'token' => 'usps_priority'];
        $otherService['amount'] = '8.41';

        self::assertSame(RateFilter::optionId($first), RateFilter::optionId($regenerated));
        self::assertSame(20, strlen(RateFilter::optionId($first)));
        self::assertNotSame(RateFilter::optionId($first), RateFilter::optionId($otherService));
    }
}
