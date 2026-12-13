<?php

declare(strict_types=1);

namespace LiteCartShippo\Tests;

use LiteCartShippo\Tests\Support\FakeOrderStatusUpdater;
use LiteCartShippo\Tests\Support\InMemoryLabelRepository;
use LiteCartShippo\Webhook\WebhookHandler;
use LiteCartShippo\Webhook\WebhookVerifier;
use PHPUnit\Framework\TestCase;

final class WebhookTest extends TestCase
{
    public function testItUpdatesTrackingStatusByTrackingNumber(): void
    {
        $repository = new InMemoryLabelRepository();
        $repository->add([
            'id' => 1,
            'tracking_number' => '9400111899223197428490',
            'status' => 'SUCCESS',
        ]);

        $handler = new WebhookHandler($repository);
        $event = $handler->handle([
            'event' => 'track_updated',
            'data' => [
                'tracking_number' => '9400111899223197428490',
                'tracking_status' => [
                    'status' => 'DELIVERED',
                    'status_details' => 'Delivered to the mailbox.',
                    'status_date' => '2026-01-02T03:04:05Z',
                    'location' => ['city' => 'Austin', 'state' => 'TX', 'country' => 'US', 'zip' => '78701'],
                ],
            ],
        ]);

        self::assertSame('track_updated', $event);
        self::assertSame('DELIVERED', $repository->labels[0]['status']);

        $lastEvent = json_decode((string) $repository->labels[0]['last_event'], true, 512, JSON_THROW_ON_ERROR);
        self::assertSame('Delivered to the mailbox.', $lastEvent['status_details']);
        self::assertSame('Austin', $lastEvent['location']['city']);
    }

    public function testItUpdatesTransactionsByObjectId(): void
    {
        $repository = new InMemoryLabelRepository();
        $repository->add([
            'id' => 1,
            'transaction_id' => 'tx_1',
            'status' => 'SUCCESS',
        ]);

        $handler = new WebhookHandler($repository);
        $event = $handler->handle([
            'event' => 'transaction_updated',
            'data' => [
                'object_id' => 'tx_1',
                'status' => 'SUCCESS',
                'tracking_number' => '123456789',
                'tracking_url_provider' => 'https://carrier.test/track/123456789',
                'label_url' => 'https://labels.test/tx_1.pdf',
                'tracking_status' => 'TRANSIT',
            ],
        ]);

        self::assertSame('transaction_updated', $event);
        self::assertSame('123456789', $repository->labels[0]['tracking_number']);
        self::assertSame('TRANSIT', json_decode((string) $repository->labels[0]['last_event'], true)['tracking_status']);
    }

    public function testItAdvancesOrderStatusesFromTrackUpdated(): void
    {
        $repository = new InMemoryLabelRepository();
        $updater = new FakeOrderStatusUpdater();

        // Webhook payloads carry the substatus as an object with a code.
        $cases = [
            // tracking number, order id, Shippo status, substatus, expected LiteCart state
            ['TRK1', 11, 'TRANSIT', ['code' => 'package_accepted'], 'dispatched'],
            ['TRK2', 12, 'TRANSIT', ['code' => 'package_arrived'], 'in_transit'],
            ['TRK3', 13, 'TRANSIT', ['code' => 'delayed'], 'delayed'],
            ['TRK4', 14, 'DELIVERED', ['code' => 'delivered'], 'delivered'],
            ['TRK5', 15, 'RETURNED', ['code' => 'return_to_sender'], 'returned'],
        ];

        foreach ($cases as [$trackingNumber, $orderId]) {
            $repository->add([
                'id' => $orderId,
                'order_id' => $orderId,
                'tracking_number' => $trackingNumber,
                'status' => 'SUCCESS',
            ]);
        }

        // Carrier has not accepted the package yet: label refresh only.
        $repository->add(['id' => 16, 'order_id' => 16, 'tracking_number' => 'TRK6', 'status' => 'SUCCESS']);

        $handler = new WebhookHandler($repository, $updater);

        foreach ($cases as [$trackingNumber, , $status, $substatus]) {
            $event = $handler->handle([
                'event' => 'track_updated',
                'data' => [
                    'tracking_number' => $trackingNumber,
                    'tracking_status' => ['status' => $status, 'substatus' => $substatus],
                ],
            ]);
            self::assertSame('track_updated', $event);
        }

        $handler->handle([
            'event' => 'track_updated',
            'data' => [
                'tracking_number' => 'TRK6',
                'tracking_status' => ['status' => 'PRE_TRANSIT', 'substatus' => ['code' => 'information_received']],
            ],
        ]);

        self::assertSame([
            ['order_id' => 11, 'target_state' => 'dispatched'],
            ['order_id' => 12, 'target_state' => 'in_transit'],
            ['order_id' => 13, 'target_state' => 'delayed'],
            ['order_id' => 14, 'target_state' => 'delivered'],
            ['order_id' => 15, 'target_state' => 'returned'],
        ], $updater->calls);

        self::assertSame('TRANSIT', $repository->labels[0]['status']);
        self::assertSame('PRE_TRANSIT', $repository->labels[5]['status']);
    }

    public function testTrackUpdatedWithoutOrderUpdaterOnlyRefreshesLabels(): void
    {
        $repository = new InMemoryLabelRepository();
        $repository->add([
            'id' => 1,
            'order_id' => 11,
            'tracking_number' => 'TRK1',
            'status' => 'SUCCESS',
        ]);

        $handler = new WebhookHandler($repository);

        $event = $handler->handle([
            'event' => 'track_updated',
            'data' => [
                'tracking_number' => 'TRK1',
                'tracking_status' => ['status' => 'DELIVERED'],
            ],
        ]);

        self::assertSame('track_updated', $event);
        self::assertSame('DELIVERED', $repository->labels[0]['status']);
    }

    public function testTrackUpdatedForUnknownTrackingNumberChangesNoOrder(): void
    {
        $updater = new FakeOrderStatusUpdater();
        $handler = new WebhookHandler(new InMemoryLabelRepository(), $updater);

        $event = $handler->handle([
            'event' => 'track_updated',
            'data' => [
                'tracking_number' => 'NOT_OURS',
                'tracking_status' => ['status' => 'DELIVERED'],
            ],
        ]);

        self::assertSame('track_updated', $event);
        self::assertSame([], $updater->calls);
    }

    public function testTrackUpdatedAcceptsAStringTrackingStatus(): void
    {
        $repository = new InMemoryLabelRepository();
        $updater = new FakeOrderStatusUpdater();
        $repository->add([
            'id' => 1,
            'order_id' => 11,
            'tracking_number' => 'TRK1',
            'status' => 'TRANSIT',
        ]);

        $handler = new WebhookHandler($repository, $updater);
        $handler->handle([
            'event' => 'track_updated',
            'data' => [
                'tracking_number' => 'TRK1',
                'tracking_status' => 'DELIVERED',
            ],
        ]);

        self::assertSame('DELIVERED', $repository->labels[0]['status']);
        self::assertSame([['order_id' => 11, 'target_state' => 'delivered']], $updater->calls);
    }

    public function testRawTrackingObjectWithoutEnvelopeUpdatesLabelAndOrder(): void
    {
        // Real Shippo deliveries arrive as a bare Tracking object: no
        // event/data envelope (the documented envelope is what the
        // portal sample sender uses, which masked this shape).
        $repository = new InMemoryLabelRepository();
        $updater = new FakeOrderStatusUpdater();
        $repository->add([
            'id' => 1,
            'order_id' => 11,
            'tracking_number' => 'SHIPPO_DELIVERED',
            'status' => 'SUCCESS',
        ]);

        $handler = new WebhookHandler($repository, $updater);
        $event = $handler->handle([
            'carrier' => null,
            'tracking_number' => 'SHIPPO_DELIVERED',
            'tracking_status' => [
                'status' => 'DELIVERED',
                'status_details' => 'Your shipment has been delivered.',
                'status_date' => '2026-12-11T13:41:06Z',
                'location' => ['city' => 'Chicago', 'state' => 'IL', 'country' => 'US', 'zip' => '60611'],
            ],
            'tracking_history' => [
                ['status' => 'UNKNOWN', 'status_details' => 'Electronic shipment information.'],
                ['status' => 'DELIVERED', 'status_details' => 'Your shipment has been delivered.'],
            ],
            'transaction' => null,
            'test' => true,
        ]);

        self::assertSame('track_updated', $event);
        self::assertSame('DELIVERED', $repository->labels[0]['status']);
        self::assertSame([['order_id' => 11, 'target_state' => 'delivered']], $updater->calls);
    }

    public function testRawTransactionObjectWithoutEnvelopeUpdatesByObjectId(): void
    {
        $repository = new InMemoryLabelRepository();
        $repository->add([
            'id' => 1,
            'transaction_id' => 'tx_1',
            'status' => 'CREATED',
        ]);

        $handler = new WebhookHandler($repository);
        $event = $handler->handle([
            'object_id' => 'tx_1',
            'status' => 'SUCCESS',
            'tracking_number' => '123456789',
            'tracking_url_provider' => 'https://carrier.test/track/123456789',
            'label_url' => 'https://labels.test/tx_1.pdf',
            'tracking_status' => 'PRE_TRANSIT',
            'rate' => 'rate_1',
        ]);

        self::assertSame('transaction_updated', $event);
        self::assertSame('SUCCESS', $repository->labels[0]['status']);
        self::assertSame('123456789', $repository->labels[0]['tracking_number']);
    }

    public function testUnknownEventsAreIgnored(): void
    {
        $handler = new WebhookHandler(new InMemoryLabelRepository());

        self::assertSame('ignored', $handler->handle(['event' => 'batch_created', 'data' => []]));
        self::assertSame('ignored', $handler->handle(['event' => 'track_updated', 'data' => []]));
    }

    public function testTheWebhookTokenIsComparedSafely(): void
    {
        self::assertTrue(WebhookVerifier::verify('secret', 'secret'));
        self::assertFalse(WebhookVerifier::verify('wrong', 'secret'));
        self::assertFalse(WebhookVerifier::verify(null, 'secret'));
        self::assertFalse(WebhookVerifier::verify('secret', ''));
    }
}
