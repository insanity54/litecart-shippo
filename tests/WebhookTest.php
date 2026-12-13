<?php

declare(strict_types=1);

namespace LiteCartShippo\Tests;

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
