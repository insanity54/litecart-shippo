<?php

declare(strict_types=1);

require_once __DIR__ . '/../includes/shippo/autoload.php';

use LiteCartShippo\LiteCart\LabelRepository;
use LiteCartShippo\LiteCart\ModuleSettings;
use LiteCartShippo\LiteCart\OrderStatusUpdater;
use LiteCartShippo\Webhook\WebhookHandler;
use LiteCartShippo\Webhook\WebhookVerifier;

header('Content-Type: application/json; charset=utf-8');

if (($_SERVER['REQUEST_METHOD'] ?? '') !== 'POST') {
    http_response_code(405);
    echo json_encode(['error' => 'Method not allowed']);
    exit;
}

$settings = ModuleSettings::get();
$expectedToken = (string) ($settings['webhook_token'] ?? '');
$providedToken = isset($_GET['token']) ? (string) $_GET['token'] : null;

if (!WebhookVerifier::verify($providedToken, $expectedToken)) {
    http_response_code(403);
    echo json_encode(['error' => 'Forbidden']);
    exit;
}

$payload = json_decode((string) file_get_contents('php://input'), true);

if (!is_array($payload)) {
    http_response_code(400);
    echo json_encode(['error' => 'Invalid JSON']);
    exit;
}

try {
    // Enabled unless explicitly switched off: stores upgraded from a
    // version without the setting have no stored value yet.
    $updateOrderStatus = $settings['webhook_update_order_status'] ?? '1';
    $updateOrderStatus = !($updateOrderStatus === '0' || $updateOrderStatus === 0 || $updateOrderStatus === false);

    $handler = new WebhookHandler(
        new LabelRepository(),
        $updateOrderStatus ? new OrderStatusUpdater() : null
    );
    $event = $handler->handle($payload);

    if (!empty($settings['debug'])) {
        // Raw (envelope-less) deliveries carry the object at top level.
        $data = is_array($payload['data'] ?? null) ? $payload['data'] : $payload;
        $trackingStatus = is_array($data['tracking_status'] ?? null) ? $data['tracking_status'] : [];
        error_log(sprintf(
            'Shippo webhook: event=%s result=%s carrier=%s tracking_number=%s status=%s transaction=%s',
            (string) ($payload['event'] ?? $event),
            $event,
            (string) ($data['carrier'] ?? ''),
            (string) ($data['tracking_number'] ?? ''),
            (string) ($trackingStatus['status'] ?? (is_string($data['tracking_status'] ?? null) ? $data['tracking_status'] : '')),
            (string) ($data['object_id'] ?? $data['transaction'] ?? '')
        ));
    }

    echo json_encode(['ok' => true, 'event' => $event]);
} catch (Throwable $e) {
    if (!empty($settings['debug'])) {
        error_log('Shippo webhook: ' . $e->getMessage());
    }

    http_response_code(500);
    echo json_encode(['error' => 'Webhook processing failed']);
}

exit;
