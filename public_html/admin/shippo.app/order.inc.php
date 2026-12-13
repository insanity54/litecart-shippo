<?php

declare(strict_types=1);

require_once __DIR__ . '/../../includes/shippo/autoload.php';

use LiteCartShippo\Domain\LabelUrl;
use LiteCartShippo\Domain\MockTracking;
use LiteCartShippo\Domain\OrderShipmentMapper;
use LiteCartShippo\Domain\RateFilter;
use LiteCartShippo\Domain\TrackingStatusMapper;
use LiteCartShippo\LiteCart\LabelRepository;
use LiteCartShippo\LiteCart\ModuleSettings;
use LiteCartShippo\LiteCart\OrderStatusUpdater;
use LiteCartShippo\LiteCart\ServiceFactory;

user::require_login();

$orderId = (int) ($_GET['order_id'] ?? 0);
$repository = new LabelRepository();
$settings = ModuleSettings::get();

document::$snippets['title'][] = language::translate('title_shippo_order', 'Shippo Order') . ' #' . $orderId;
breadcrumbs::add(language::translate('title_shippo', 'Shippo'));
breadcrumbs::add(language::translate('title_shippo_order', 'Order') . ' #' . $orderId);

try {
    $order = new ent_order($orderId);
} catch (Throwable $e) {
    $order = null;
}

if ($order === null || empty($order->data['id'])) {
    echo '<div class="alert alert-danger">' . functions::escape_html(language::translate('error_order_not_found', 'Order not found')) . '</div>';

    return;
}

$preparedShipment = null;
$preparedRates = [];
$postedParcel = ['length' => '', 'width' => '', 'height' => '', 'weight' => ''];

if (($_SERVER['REQUEST_METHOD'] ?? '') === 'POST') {
    $action = (string) ($_POST['action'] ?? '');

    try {
        if (trim((string) ($settings['api_token'] ?? '')) === '') {
            throw new RuntimeException(language::translate('error_shippo_token_missing', 'Configure a Shippo API token first.'));
        }

        $client = ServiceFactory::client($settings);

        switch ($action) {
            case 'quote':
                foreach (array_keys($postedParcel) as $field) {
                    $postedParcel[$field] = trim((string) ($_POST['parcel_' . $field] ?? ''));
                }

                $parcelOverride = in_array('', $postedParcel, true) ? null : $postedParcel;
                $payload = OrderShipmentMapper::build($order->data, $settings, $parcelOverride);
                $preparedShipment = $client->createShipment($payload);
                $preparedRates = isset($preparedShipment['rates']) && is_array($preparedShipment['rates']) ? $preparedShipment['rates'] : [];

                if ($preparedRates === []) {
                    notices::add('warnings', language::translate('warning_shippo_no_rates', 'Shippo returned no rates for this order.'));
                }
                break;

            case 'buy':
                $rateId = trim((string) ($_POST['rate_id'] ?? ''));
                $shipmentId = trim((string) ($_POST['shipment_id'] ?? ''));
                $labelId = (int) ($_POST['label_id'] ?? 0);
                $fileType = (string) ($settings['label_file_type'] ?? 'PDF_4x6');

                if ($rateId === '') {
                    throw new RuntimeException(language::translate('error_shippo_missing_rate', 'Missing Shippo rate. Quote rates again.'));
                }

                $transaction = $client->buyLabel($rateId, $fileType, 'LiteCart order #' . $orderId);

                // The two-call transaction response carries `rate` as an
                // object_id string, not the rate object. Fetch the rate so
                // the label history shows the carrier, service and amount
                // actually purchased. Best effort: the label is already
                // bought, so a failed lookup must not fail the purchase.
                $rate = isset($transaction['rate']) && is_array($transaction['rate']) ? $transaction['rate'] : [];
                if ($rate === []) {
                    $lookupId = isset($transaction['rate']) && is_string($transaction['rate']) && trim($transaction['rate']) !== ''
                        ? trim($transaction['rate'])
                        : $rateId;

                    try {
                        $fetchedRate = $client->getRate($lookupId);
                        if ($fetchedRate !== []) {
                            $rate = $fetchedRate;
                        }
                    } catch (Throwable $e) {
                        if (!empty($settings['debug'])) {
                            error_log('Shippo rate lookup after label purchase: ' . $e->getMessage());
                        }
                    }
                }

                $existing = $labelId > 0 ? $repository->findById($labelId) : null;
                $status = (string) ($transaction['status'] ?? 'UNKNOWN');
                $trackingNumber = (string) ($transaction['tracking_number'] ?? '');
                $trackingUrl = (string) ($transaction['tracking_url_provider'] ?? '');

                $data = [
                    'shipment_id' => $shipmentId,
                    'rate_id' => $rateId,
                    'transaction_id' => (string) ($transaction['object_id'] ?? ''),
                    'status' => $status,
                    'test' => !empty($transaction['test']) || !empty($transaction['was_test']) || !empty($rate['test']),
                    'carrier' => (string) ($rate['provider'] ?? $existing['carrier'] ?? ''),
                    'service_level' => substr((string) ($rate['servicelevel_name'] ?? $rate['servicelevel']['name'] ?? $rate['servicelevel_token'] ?? $rate['servicelevel']['token'] ?? $existing['service_level'] ?? ''), 0, 64),
                    'amount' => (float) ($rate['amount'] ?? $existing['amount'] ?? 0),
                    'currency' => (string) ($rate['currency'] ?? $existing['currency'] ?? $order->data['currency_code']),
                    'tracking_number' => $trackingNumber,
                    'tracking_url' => $trackingUrl,
                    'label_url' => (string) ($transaction['label_url'] ?? ''),
                    'label_file_type' => $fileType,
                    'last_event' => json_encode($transaction['messages'] ?? [], JSON_UNESCAPED_SLASHES),
                ];

                if ($labelId > 0) {
                    $repository->update($labelId, $data);
                } else {
                    $repository->create(array_merge($data, [
                        'order_id' => $orderId,
                        'metadata' => 'LiteCart order #' . $orderId,
                    ]));
                }

                if ($status === 'SUCCESS') {
                    $order->data['shipping_tracking_id'] = $trackingNumber;
                    $order->data['shipping_tracking_url'] = $trackingUrl;
                    $order->save();

                    notices::add('success', language::translate('success_shippo_label_purchased', 'Shippo label purchased.'));
                } else {
                    $message = language::translate('error_shippo_label_failed', 'Shippo could not purchase the label.');
                    if (isset($transaction['messages'][0]['text'])) {
                        $message .= ' ' . $transaction['messages'][0]['text'];
                    }

                    notices::add('errors', $message);
                }

                header('Location: ' . document::link(WS_DIR_ADMIN, ['app' => 'shippo', 'doc' => 'order', 'order_id' => $orderId]));
                exit;

            case 'print':
                $label = $repository->findById((int) ($_POST['label_id'] ?? 0));
                if ($label === null) {
                    throw new RuntimeException(language::translate('error_shippo_label_not_found', 'Label not found.'));
                }

                $url = (string) $label['label_url'];
                if ($url === '' || LabelUrl::isExpired($url)) {
                    // Stored label URLs are signed and expire. Shippo issues
                    // a fresh one from GET /transactions/{id}, but only for
                    // transactions less than a year old (the local
                    // date_created stands in for the transaction's age).
                    if ((string) $label['transaction_id'] === '') {
                        throw new RuntimeException(language::translate('error_shippo_label_unavailable', 'This label has no printable file.'));
                    }

                    if (!LabelUrl::canRefresh((string) $label['date_created'])) {
                        throw new RuntimeException(language::translate('error_shippo_label_expired', 'This label is more than a year old, so Shippo no longer serves its file.'));
                    }

                    $fresh = $client->getTransaction((string) $label['transaction_id']);
                    $url = (string) ($fresh['label_url'] ?? '');
                    if ($url === '') {
                        throw new RuntimeException(language::translate('error_shippo_label_unavailable', 'Shippo returned no label file for this transaction.'));
                    }

                    $repository->update((int) $label['id'], ['label_url' => $url]);
                }

                header('Location: ' . $url);
                exit;

            case 'refund':
                $label = $repository->findById((int) ($_POST['label_id'] ?? 0));
                if ($label === null) {
                    throw new RuntimeException(language::translate('error_shippo_label_not_found', 'Label not found.'));
                }

                $refund = $client->refund((string) $label['transaction_id']);
                $repository->update((int) $label['id'], [
                    'refund_id' => (string) ($refund['object_id'] ?? ''),
                    'status' => 'REFUND_' . (string) ($refund['status'] ?? 'PENDING'),
                    'last_event' => json_encode($refund, JSON_UNESCAPED_SLASHES),
                ]);
                notices::add('success', language::translate('success_shippo_refund_requested', 'Shippo refund requested.'));

                header('Location: ' . document::link(WS_DIR_ADMIN, ['app' => 'shippo', 'doc' => 'order', 'order_id' => $orderId]));
                exit;

            case 'track':
                $label = $repository->findById((int) ($_POST['label_id'] ?? 0));
                if ($label === null || $label['tracking_number'] === '' || $label['carrier'] === '') {
                    throw new RuntimeException(language::translate('error_shippo_tracking_unavailable', 'This label has no tracking information yet.'));
                }

                $tracking = $client->track((string) $label['carrier'], (string) $label['tracking_number']);
                $trackingStatus = isset($tracking['tracking_status']) && is_array($tracking['tracking_status'])
                    ? $tracking['tracking_status']
                    : [];
                $status = $trackingStatus['status'] ?? 'UNKNOWN';
                $repository->update((int) $label['id'], [
                    'status' => (string) $status,
                    'tracking_url' => (string) ($tracking['tracking_url_provider'] ?? $label['tracking_url']),
                    'last_event' => json_encode($trackingStatus, JSON_UNESCAPED_SLASHES),
                ]);

                // A manual refresh applies the same order-status mapping
                // as the track_updated webhook, unless switched off.
                $updateOrderStatus = $settings['webhook_update_order_status'] ?? '1';
                $updateOrderStatus = !($updateOrderStatus === '0' || $updateOrderStatus === 0 || $updateOrderStatus === false);
                $orderStatusChanged = false;

                if ($updateOrderStatus) {
                    $targetState = TrackingStatusMapper::targetStateFor($trackingStatus);
                    if ($targetState !== null) {
                        $orderStatusChanged = (new OrderStatusUpdater())->applyToState($orderId, $targetState);
                    }
                }

                notices::add('success', language::translate(
                    $orderStatusChanged ? 'success_shippo_tracking_and_order_updated' : 'success_shippo_tracking_updated',
                    $orderStatusChanged ? 'Tracking status updated. Order status updated.' : 'Tracking status updated.'
                ));

                header('Location: ' . document::link(WS_DIR_ADMIN, ['app' => 'shippo', 'doc' => 'order', 'order_id' => $orderId]));
                exit;

            case 'simulate_tracking':
                // Test mode only (guarded again here, not just in the
                // UI): point the newest purchased label at a Shippo
                // mock tracking number and register it, so Shippo
                // POSTs a real track_updated webhook to this store.
                // Everything downstream of that POST — token check,
                // parsing, label update, order-status advancement —
                // is the production path. With a live token this must
                // never run: rewriting a real label's tracking number
                // would corrupt real tracking data.
                if (!RateFilter::isTestToken((string) ($settings['api_token'] ?? ''))) {
                    throw new RuntimeException(language::translate('error_shippo_simulate_test_only', 'Simulating tracking events is only available with a Shippo test token (shippo_test_...).'));
                }

                $mockTrackingNumber = MockTracking::trackingNumberFor((string) ($_POST['simulate_status'] ?? ''));
                if ($mockTrackingNumber === null) {
                    throw new RuntimeException(language::translate('error_shippo_simulate_status', 'Unknown simulated tracking status.'));
                }

                $simulationLabel = MockTracking::targetLabel($repository->findByOrder($orderId));
                if ($simulationLabel === null) {
                    throw new RuntimeException(language::translate('error_shippo_simulate_no_label', 'Buy a label for this order first, then simulate a tracking event.'));
                }

                $originalCarrier = (string) $simulationLabel['carrier'];
                $originalTrackingNumber = (string) $simulationLabel['tracking_number'];

                // Point the label at the mock number BEFORE registering
                // it: Shippo fires the webhook immediately upon
                // registration, and the handler looks the label up by
                // tracking number. The webhook then updates the label
                // status and advances the order as usual.
                $repository->update((int) $simulationLabel['id'], [
                    'carrier' => 'shippo',
                    'tracking_number' => $mockTrackingNumber,
                ]);

                try {
                    $client->registerTrack('shippo', $mockTrackingNumber, 'LiteCart order #' . $orderId . ' simulated tracking event');
                } catch (Throwable $e) {
                    // Registration failed, so no webhook is coming:
                    // put the label's real tracking data back.
                    $repository->update((int) $simulationLabel['id'], [
                        'carrier' => $originalCarrier,
                        'tracking_number' => $originalTrackingNumber,
                    ]);
                    throw $e;
                }

                notices::add('success', language::translate('success_shippo_simulate_tracking', 'Mock tracking event registered. Shippo should POST a track_updated webhook within seconds; refresh this page to see the label and order status update.'));

                header('Location: ' . document::link(WS_DIR_ADMIN, ['app' => 'shippo', 'doc' => 'order', 'order_id' => $orderId]));
                exit;
        }
    } catch (Throwable $e) {
        notices::add('errors', $e->getMessage());
    }
}

// Arriving via a refunded label's "Buy replacement" action: quote a
// fresh shipment right away (the refunded rate is consumed and cannot
// be bought again). Buying from these rates appends a new label row.
if ($preparedRates === [] && !empty($_GET['quote']) && trim((string) ($settings['api_token'] ?? '')) !== '') {
    try {
        $client = ServiceFactory::client($settings);
        $payload = OrderShipmentMapper::build($order->data, $settings);
        $preparedShipment = $client->createShipment($payload);
        $preparedRates = isset($preparedShipment['rates']) && is_array($preparedShipment['rates']) ? $preparedShipment['rates'] : [];

        if ($preparedRates === []) {
            notices::add('warnings', language::translate('warning_shippo_no_rates', 'Shippo returned no rates for this order.'));
        }
    } catch (Throwable $e) {
        notices::add('errors', $e->getMessage());
    }
}

$labels = $repository->findByOrder($orderId);
$pending = $repository->findPendingByOrder($orderId);

// The tracking-event simulation is test-mode only and targets the
// newest purchased label; both the panel below and its POST handler
// enforce this.
$isTestToken = RateFilter::isTestToken((string) ($settings['api_token'] ?? ''));
$simulationLabel = MockTracking::targetLabel($labels);

// Quoted rows recorded before the after_process() amount fix stored
// $0.00 because LiteCart strips the shipping option cost before that
// hook runs. Fall back to the shipping fee on the order itself (the
// ot_shipping_fee total the customer actually paid).
$orderShippingFee = RateFilter::checkoutShippingCost(
    [],
    null,
    is_array($order->data['order_total'] ?? null) ? $order->data['order_total'] : []
);
$quotedAmount = $pending !== null && (float) $pending['amount'] > 0
    ? (float) $pending['amount']
    : $orderShippingFee;

// Display names follow the shipping option selected at checkout: for
// the synthetic Shippo test carrier the stored carrier is the actual
// backing rate (e.g. USPS), which tracking needs, so only the display
// switches to the selected carrier.
$orderShippingOptionId = (string) ($order->data['shipping_option']['id'] ?? '');
$pendingDisplay = $pending !== null
    ? RateFilter::labelDisplayNames($orderShippingOptionId, (string) $pending['carrier'], (string) $pending['service_level'])
    : null;

// Prefill the parcel fields with the parcel the mapper would build
// from the order items; staff can adjust to the box actually used.
// After a quote POST, redisplay what was submitted instead.
$parcelDefaults = ['length' => '', 'width' => '', 'height' => '', 'weight' => ''];
$parcelDimUnit = '';
$parcelWeightUnit = '';
try {
    $defaultParcel = OrderShipmentMapper::defaultParcel($order->data, $settings);
    $parcelDefaults = [
        'length' => $defaultParcel['length'],
        'width' => $defaultParcel['width'],
        'height' => $defaultParcel['height'],
        'weight' => $defaultParcel['weight'],
    ];
    $parcelDimUnit = $defaultParcel['distance_unit'];
    $parcelWeightUnit = $defaultParcel['mass_unit'];
} catch (Throwable $e) {
    // Leave the fields blank; quoting will surface the mapper error.
}

if (in_array('', $postedParcel, true) === false) {
    $parcelDefaults = $postedParcel;
}

$shipping = $order->data['customer']['shipping_address'] ?? [];
if (!is_array($shipping) || empty($shipping['address1'])) {
    $shipping = $order->data['customer'] ?? [];
}
?>
<div class="card card-app">
  <div class="card-header">
    <div class="card-title">
      <?php echo $app_icon; ?> <?php echo language::translate('title_shippo_order', 'Shippo Order'); ?> #<?php echo $orderId; ?>
    </div>
    <div class="card-action">
      <a class="btn btn-default btn-sm" href="<?php echo document::href_link('', ['app' => 'orders', 'doc' => 'edit_order', 'order_id' => $orderId]); ?>">
        <?php echo functions::draw_fonticon('fa-pencil'); ?> <?php echo language::translate('title_edit_order', 'Edit Order'); ?>
      </a>
    </div>
  </div>

  <div class="card-body">
    <?php if (trim((string) ($settings['api_token'] ?? '')) === '') { ?>
    <div class="alert alert-warning">
      <?php echo language::translate('warning_shippo_token_missing', 'Shippo is not configured yet.'); ?>
      <a href="<?php echo document::href_link('', ['app' => 'shippo', 'doc' => 'settings']); ?>"><?php echo language::translate('title_shippo_settings', 'Shippo Settings'); ?></a>
    </div>
    <?php } ?>

    <div class="row">
      <div class="col-md-6">
        <h3><?php echo language::translate('title_shipping_address', 'Shipping Address'); ?></h3>
        <address>
          <?php echo functions::escape_html(trim((string) ($shipping['firstname'] ?? '') . ' ' . (string) ($shipping['lastname'] ?? ''))); ?><br>
          <?php if (!empty($shipping['company'])) { ?><?php echo functions::escape_html($shipping['company']); ?><br><?php } ?>
          <?php echo functions::escape_html((string) ($shipping['address1'] ?? '')); ?><br>
          <?php if (!empty($shipping['address2'])) { ?><?php echo functions::escape_html($shipping['address2']); ?><br><?php } ?>
          <?php echo functions::escape_html(trim((string) ($shipping['postcode'] ?? '') . ' ' . (string) ($shipping['city'] ?? ''))); ?><br>
          <?php echo functions::escape_html((string) ($shipping['country_code'] ?? '')); ?>
        </address>
        <p>
          <?php echo language::translate('title_weight', 'Weight'); ?>:
          <strong><?php echo weight::format((float) $order->data['weight_total'], (string) $order->data['weight_class']); ?></strong>
        </p>
      </div>

      <div class="col-md-6">
        <h3><?php echo language::translate('title_shippo_quote', 'Quote Rates'); ?></h3>
        <p><?php echo language::translate('text_shippo_quote_intro', 'Create a fresh Shippo shipment from this order and show the available rates.'); ?></p>

        <?php echo functions::form_draw_form_begin('shippo_quote', 'post'); ?>
          <?php echo functions::form_draw_hidden_field('action', 'quote'); ?>
          <p><?php echo language::translate('text_shippo_parcel_hint', 'Adjust the parcel to the box you will actually pack, then quote. Dimensions are prefilled from the order items.'); ?></p>
          <div class="row">
            <div class="col-sm-3">
              <div class="form-group">
                <label for="parcel_length"><?php echo language::translate('title_length', 'Length'); ?><?php echo $parcelDimUnit !== '' ? ' (' . functions::escape_html($parcelDimUnit) . ')' : ''; ?></label>
                <input class="form-control" type="text" inputmode="decimal" id="parcel_length" name="parcel_length" value="<?php echo functions::escape_attr($parcelDefaults['length']); ?>">
              </div>
            </div>
            <div class="col-sm-3">
              <div class="form-group">
                <label for="parcel_width"><?php echo language::translate('title_width', 'Width'); ?><?php echo $parcelDimUnit !== '' ? ' (' . functions::escape_html($parcelDimUnit) . ')' : ''; ?></label>
                <input class="form-control" type="text" inputmode="decimal" id="parcel_width" name="parcel_width" value="<?php echo functions::escape_attr($parcelDefaults['width']); ?>">
              </div>
            </div>
            <div class="col-sm-3">
              <div class="form-group">
                <label for="parcel_height"><?php echo language::translate('title_height', 'Height'); ?><?php echo $parcelDimUnit !== '' ? ' (' . functions::escape_html($parcelDimUnit) . ')' : ''; ?></label>
                <input class="form-control" type="text" inputmode="decimal" id="parcel_height" name="parcel_height" value="<?php echo functions::escape_attr($parcelDefaults['height']); ?>">
              </div>
            </div>
            <div class="col-sm-3">
              <div class="form-group">
                <label for="parcel_weight"><?php echo language::translate('title_weight', 'Weight'); ?><?php echo $parcelWeightUnit !== '' ? ' (' . functions::escape_html($parcelWeightUnit) . ')' : ''; ?></label>
                <input class="form-control" type="text" inputmode="decimal" id="parcel_weight" name="parcel_weight" value="<?php echo functions::escape_attr($parcelDefaults['weight']); ?>">
              </div>
            </div>
          </div>
          <button class="btn btn-primary" type="submit"><?php echo functions::draw_fonticon('fa-refresh'); ?> <?php echo language::translate('title_get_rates', 'Get Rates'); ?></button>
        <?php echo functions::form_draw_form_end(); ?>
      </div>
    </div>

    <?php if ($preparedRates !== []) { ?>
    <h3 id="shippo_rates"><?php echo language::translate('title_shippo_available_rates', 'Available Rates'); ?></h3>
    <table class="table table-striped">
      <thead>
        <tr>
          <th><?php echo language::translate('title_carrier', 'Carrier'); ?></th>
          <th><?php echo language::translate('title_service', 'Service'); ?></th>
          <th><?php echo language::translate('title_transit_time', 'Transit Time'); ?></th>
          <th class="text-end"><?php echo language::translate('title_amount', 'Amount'); ?></th>
          <th></th>
        </tr>
      </thead>
      <tbody>
        <?php foreach ($preparedRates as $rate) { ?>
        <?php if (!is_array($rate) || empty($rate['object_id'])) { continue; } ?>
        <tr>
          <td><?php echo functions::escape_html((string) ($rate['provider'] ?? '')); ?></td>
          <td><?php echo functions::escape_html((string) ($rate['servicelevel_name'] ?? $rate['servicelevel']['name'] ?? $rate['servicelevel_token'] ?? $rate['servicelevel']['token'] ?? '')); ?></td>
          <td><?php echo !empty($rate['duration_terms']) ? functions::escape_html((string) $rate['duration_terms']) : (!empty($rate['estimated_days']) ? (int) $rate['estimated_days'] . ' ' . language::translate('text_days', 'day(s)') : '-'); ?></td>
          <td class="text-end"><?php echo currency::format((float) ($rate['amount'] ?? 0), false, (string) ($rate['currency'] ?? $order->data['currency_code'])); ?></td>
          <td class="text-end">
            <?php echo functions::form_draw_form_begin('shippo_buy_' . (string) $rate['object_id'], 'post'); ?>
              <?php echo functions::form_draw_hidden_field('action', 'buy'); ?>
              <?php echo functions::form_draw_hidden_field('rate_id', (string) $rate['object_id']); ?>
              <?php echo functions::form_draw_hidden_field('shipment_id', (string) ($preparedShipment['object_id'] ?? '')); ?>
              <button class="btn btn-success btn-sm" type="submit" onclick="return confirm(<?php echo functions::escape_attr(json_encode(language::translate('text_shippo_confirm_purchase', 'Purchase this label? The carrier account will be charged.'))); ?>);">
                <?php echo functions::draw_fonticon('fa-shopping-cart'); ?> <?php echo language::translate('title_buy_label', 'Buy Label'); ?>
              </button>
            <?php echo functions::form_draw_form_end(); ?>
          </td>
        </tr>
        <?php } ?>
      </tbody>
    </table>
    <?php } ?>

    <?php if ($pending !== null) { ?>
    <h3><?php echo language::translate('title_shippo_quoted_rate', 'Quoted Rate'); ?></h3>
    <p><?php echo language::translate('text_shippo_quoted_rate', 'The customer selected this rate at checkout. Buy it while it is still valid (Shippo rates expire after about 7 days).'); ?></p>
    <table class="table">
      <tr>
        <th><?php echo language::translate('title_rate_id', 'Rate ID'); ?></th>
        <td><code><?php echo functions::escape_html($pending['rate_id']); ?></code></td>
        <?php if ($pendingDisplay !== null && $pendingDisplay['carrier'] !== '') { ?>
        <th><?php echo language::translate('title_carrier', 'Carrier'); ?></th>
        <td><?php echo functions::escape_html($pendingDisplay['carrier']); ?><?php if ($pendingDisplay['actual_carrier'] !== '' && $pendingDisplay['actual_carrier'] !== $pendingDisplay['carrier']) { ?> <span class="text-muted small">(<?php echo functions::escape_html($pendingDisplay['actual_carrier']); ?>)</span><?php } ?></td>
        <th><?php echo language::translate('title_service', 'Service'); ?></th>
        <td><?php echo functions::escape_html($pendingDisplay['service']); ?><?php if ($pendingDisplay['actual_service'] !== '' && $pendingDisplay['actual_service'] !== $pendingDisplay['service']) { ?> <span class="text-muted small">(<?php echo functions::escape_html($pendingDisplay['actual_service']); ?>)</span><?php } ?></td>
        <?php } ?>
        <th><?php echo language::translate('title_amount', 'Amount'); ?></th>
        <td><?php echo currency::format($quotedAmount, false, (string) ($pending['currency'] !== '' ? $pending['currency'] : $order->data['currency_code'])); ?></td>
        <td class="text-end">
          <?php echo functions::form_draw_form_begin('shippo_buy_pending', 'post'); ?>
            <?php echo functions::form_draw_hidden_field('action', 'buy'); ?>
            <?php echo functions::form_draw_hidden_field('rate_id', (string) $pending['rate_id']); ?>
            <?php echo functions::form_draw_hidden_field('shipment_id', (string) $pending['shipment_id']); ?>
            <?php echo functions::form_draw_hidden_field('label_id', (string) $pending['id']); ?>
            <button class="btn btn-success btn-sm" type="submit" onclick="return confirm(<?php echo functions::escape_attr(json_encode(language::translate('text_shippo_confirm_purchase', 'Purchase this label? The carrier account will be charged.'))); ?>);">
              <?php echo functions::draw_fonticon('fa-shopping-cart'); ?> <?php echo language::translate('title_buy_label', 'Buy Label'); ?>
            </button>
          <?php echo functions::form_draw_form_end(); ?>
        </td>
      </tr>
    </table>
    <?php } ?>

    <h3><?php echo language::translate('title_shippo_labels', 'Labels'); ?></h3>
    <?php if ($labels === []) { ?>
    <p><?php echo language::translate('text_shippo_no_labels_for_order', 'No labels or quotes for this order yet.'); ?></p>
    <?php } else { ?>
    <table class="table table-striped">
      <thead>
        <tr>
          <th><?php echo language::translate('title_status', 'Status'); ?></th>
          <th><?php echo language::translate('title_carrier', 'Carrier'); ?></th>
          <th><?php echo language::translate('title_service', 'Service'); ?></th>
          <th class="text-end"><?php echo language::translate('title_amount', 'Amount'); ?></th>
          <th><?php echo language::translate('title_tracking_id', 'Tracking ID'); ?></th>
          <th><?php echo language::translate('title_date', 'Date'); ?></th>
          <th class="text-end"><?php echo language::translate('title_actions', 'Actions'); ?></th>
        </tr>
      </thead>
      <tbody>
        <?php foreach ($labels as $label) { ?>
        <?php $labelAmount = (float) $label['amount']; ?>
        <?php if ($labelAmount <= 0 && $label['status'] === 'quoted') { $labelAmount = $orderShippingFee; } ?>
        <?php $display = RateFilter::labelDisplayNames($orderShippingOptionId, (string) $label['carrier'], (string) $label['service_level']); ?>
        <tr>
          <td>
            <?php echo functions::escape_html($label['status']); ?>
            <?php if (!empty($label['test'])) { ?><span class="badge bg-secondary">TEST</span><?php } ?>
          </td>
          <td><?php echo functions::escape_html($display['carrier']); ?><?php if ($display['actual_carrier'] !== '' && $display['actual_carrier'] !== $display['carrier']) { ?> <span class="text-muted small">(<?php echo functions::escape_html($display['actual_carrier']); ?>)</span><?php } ?></td>
          <td><?php echo functions::escape_html($display['service']); ?><?php if ($display['actual_service'] !== '' && $display['actual_service'] !== $display['service']) { ?> <span class="text-muted small">(<?php echo functions::escape_html($display['actual_service']); ?>)</span><?php } ?></td>
          <td class="text-end"><?php echo $labelAmount > 0 ? currency::format($labelAmount, false, $label['currency'] !== '' ? $label['currency'] : null) : '-'; ?></td>
          <td>
            <?php if ($label['tracking_number'] !== '') { ?>
            <?php if ($label['tracking_url'] !== '') { ?>
            <a href="<?php echo functions::escape_html($label['tracking_url']); ?>" target="_blank" rel="noopener"><?php echo functions::escape_html($label['tracking_number']); ?></a>
            <?php } else { ?>
            <?php echo functions::escape_html($label['tracking_number']); ?>
            <?php } ?>
            <?php } else { ?>-<?php } ?>
          </td>
          <td><?php echo language::strftime(language::$selected['format_datetime'], strtotime($label['date_created'])); ?></td>
          <td class="text-end">
            <?php if ($label['label_url'] !== '') { ?>
            <?php echo functions::form_draw_form_begin('shippo_print_' . (int) $label['id'], 'post', false, false, 'style="display:inline"'); ?>
              <?php echo functions::form_draw_hidden_field('action', 'print'); ?>
              <?php echo functions::form_draw_hidden_field('label_id', (string) $label['id']); ?>
              <button class="btn btn-default btn-sm" type="submit" title="<?php echo functions::escape_attr(language::translate('text_shippo_print_hint', 'Opens a fresh label download (stored label links expire).')); ?>"><?php echo functions::draw_fonticon('fa-print'); ?> <?php echo language::translate('title_print', 'Print'); ?></button>
            <?php echo functions::form_draw_form_end(); ?>
            <?php } ?>

            <?php if ($label['tracking_number'] !== '' && $label['carrier'] !== '') { ?>
            <?php echo functions::form_draw_form_begin('shippo_track_' . (int) $label['id'], 'post', false, false, 'style="display:inline"'); ?>
              <?php echo functions::form_draw_hidden_field('action', 'track'); ?>
              <?php echo functions::form_draw_hidden_field('label_id', (string) $label['id']); ?>
              <button class="btn btn-default btn-sm" type="submit"><?php echo functions::draw_fonticon('fa-search'); ?></button>
            <?php echo functions::form_draw_form_end(); ?>
            <?php } ?>

            <?php if ($label['transaction_id'] !== '' && str_starts_with($label['status'], 'SUCCESS')) { ?>
            <?php echo functions::form_draw_form_begin('shippo_refund_' . (int) $label['id'], 'post', false, false, 'style="display:inline"'); ?>
              <?php echo functions::form_draw_hidden_field('action', 'refund'); ?>
              <?php echo functions::form_draw_hidden_field('label_id', (string) $label['id']); ?>
              <button class="btn btn-danger btn-sm" type="submit" onclick="return confirm(<?php echo functions::escape_attr(json_encode(language::translate('text_shippo_confirm_refund', 'Request a refund for this label?'))); ?>);"><?php echo functions::draw_fonticon('fa-undo'); ?></button>
            <?php echo functions::form_draw_form_end(); ?>
            <?php } ?>

            <?php if (str_starts_with((string) $label['status'], 'REFUND')) { ?>
            <a class="btn btn-success btn-sm" href="<?php echo document::href_link('', ['app' => 'shippo', 'doc' => 'order', 'order_id' => $orderId, 'quote' => 1]); ?>#shippo_rates" title="<?php echo functions::escape_attr(language::translate('text_shippo_buy_replacement_hint', 'Quote fresh rates and buy a replacement label for this order.')); ?>"><?php echo functions::draw_fonticon('fa-shopping-cart'); ?> <?php echo language::translate('title_buy_replacement_label', 'Buy new label'); ?></a>
            <?php } ?>
          </td>
        </tr>
        <?php } ?>
      </tbody>
    </table>
    <?php } ?>

    <?php if ($isTestToken && $simulationLabel !== null) { ?>
    <h3><?php echo language::translate('title_shippo_simulate_tracking', 'Simulate Tracking Event'); ?> <span class="badge bg-secondary">TEST MODE</span></h3>
    <p>
      <?php echo language::translate('text_shippo_simulate_tracking', 'Registers a Shippo mock tracking number, which makes Shippo POST a real track_updated webhook to this store — the same delivery a production carrier scan produces — so webhook handling and order-status updates can be verified before going live.'); ?><br>
      <?php echo language::translate('text_shippo_simulate_label', 'Target label'); ?>:
      #<?php echo (int) $simulationLabel['id']; ?>
      (<?php echo functions::escape_html((string) $simulationLabel['tracking_number']); ?>)
      <?php echo language::translate('text_shippo_simulate_label_action', 'will be pointed at the mock number.'); ?>
    </p>
    <?php echo functions::form_draw_form_begin('shippo_simulate_tracking', 'post'); ?>
      <?php echo functions::form_draw_hidden_field('action', 'simulate_tracking'); ?>
      <div class="form-group">
        <label for="shippo_simulate_status"><?php echo language::translate('title_shippo_simulate_status', 'Mock tracking status'); ?></label>
        <select class="form-control" id="shippo_simulate_status" name="simulate_status">
          <?php foreach (MockTracking::scenarios() as $simulateStatus => $simulateLabel) { ?>
          <option value="<?php echo functions::escape_attr($simulateStatus); ?>"><?php echo functions::escape_html($simulateLabel); ?></option>
          <?php } ?>
        </select>
      </div>
      <button class="btn btn-warning" type="submit" onclick="return confirm(<?php echo functions::escape_attr(json_encode(language::translate('text_shippo_confirm_simulate', 'Point this order\'s newest purchased label at a mock Shippo tracking number and register it? Shippo will send a real webhook to your store.'))); ?>);">
        <?php echo functions::draw_fonticon('fa-bolt'); ?> <?php echo language::translate('title_shippo_simulate_tracking_button', 'Simulate Tracking Event'); ?>
      </button>
    <?php echo functions::form_draw_form_end(); ?>
    <?php } ?>
  </div>
</div>
