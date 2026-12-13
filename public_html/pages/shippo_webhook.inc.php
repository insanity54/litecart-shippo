<?php

declare(strict_types=1);

require_once __DIR__ . '/../includes/shippo/autoload.php';

use LiteCartShippo\LiteCart\LabelRepository;
use LiteCartShippo\LiteCart\ModuleSettings;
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
    $handler = new WebhookHandler(new LabelRepository());
    $event = $handler->handle($payload);

    echo json_encode(['ok' => true, 'event' => $event]);
} catch (Throwable $e) {
    if (!empty($settings['debug'])) {
        error_log('Shippo webhook: ' . $e->getMessage());
    }

    http_response_code(500);
    echo json_encode(['error' => 'Webhook processing failed']);
}

exit;
