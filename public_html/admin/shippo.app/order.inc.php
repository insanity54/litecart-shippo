<?php

declare(strict_types=1);

require_once __DIR__ . '/../../includes/shippo/autoload.php';

use LiteCartShippo\Domain\OrderShipmentMapper;
use LiteCartShippo\LiteCart\LabelRepository;
use LiteCartShippo\LiteCart\ModuleSettings;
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

if (($_SERVER['REQUEST_METHOD'] ?? '') === 'POST') {
    $action = (string) ($_POST['action'] ?? '');

    try {
        if (trim((string) ($settings['api_token'] ?? '')) === '') {
            throw new RuntimeException(language::translate('error_shippo_token_missing', 'Configure a Shippo API token first.'));
        }

        $client = ServiceFactory::client($settings);

        switch ($action) {
            case 'quote':
                $payload = OrderShipmentMapper::build($order->data, $settings);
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
                $rate = isset($transaction['rate']) && is_array($transaction['rate']) ? $transaction['rate'] : [];
                $status = (string) ($transaction['status'] ?? 'UNKNOWN');
                $trackingNumber = (string) ($transaction['tracking_number'] ?? '');
                $trackingUrl = (string) ($transaction['tracking_url_provider'] ?? '');

                $data = [
                    'shipment_id' => $shipmentId,
                    'rate_id' => $rateId,
                    'transaction_id' => (string) ($transaction['object_id'] ?? ''),
                    'status' => $status,
                    'test' => !empty($transaction['test']),
                    'carrier' => (string) ($rate['provider'] ?? ''),
                    'service_level' => substr((string) ($rate['servicelevel_name'] ?? $rate['servicelevel']['name'] ?? $rate['servicelevel_token'] ?? $rate['servicelevel']['token'] ?? ''), 0, 64),
                    'amount' => (float) ($rate['amount'] ?? 0),
                    'currency' => (string) ($rate['currency'] ?? $order->data['currency_code']),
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
                $status = $tracking['tracking_status']['status'] ?? 'UNKNOWN';
                $repository->update((int) $label['id'], [
                    'status' => (string) $status,
                    'tracking_url' => (string) ($tracking['tracking_url_provider'] ?? $label['tracking_url']),
                    'last_event' => json_encode($tracking['tracking_status'] ?? [], JSON_UNESCAPED_SLASHES),
                ]);
                notices::add('success', language::translate('success_shippo_tracking_updated', 'Tracking status updated.'));

                header('Location: ' . document::link(WS_DIR_ADMIN, ['app' => 'shippo', 'doc' => 'order', 'order_id' => $orderId]));
                exit;
        }
    } catch (Throwable $e) {
        notices::add('errors', $e->getMessage());
    }
}

$labels = $repository->findByOrder($orderId);
$pending = $repository->findPendingByOrder($orderId);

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
          <button class="btn btn-primary" type="submit"><?php echo functions::draw_fonticon('fa-refresh'); ?> <?php echo language::translate('title_get_rates', 'Get Rates'); ?></button>
        <?php echo functions::form_draw_form_end(); ?>
      </div>
    </div>

    <?php if ($preparedRates !== []) { ?>
    <h3><?php echo language::translate('title_shippo_available_rates', 'Available Rates'); ?></h3>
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
        <th><?php echo language::translate('title_amount', 'Amount'); ?></th>
        <td><?php echo currency::format((float) $pending['amount'], false, (string) $pending['currency']); ?></td>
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
        <tr>
          <td>
            <?php echo functions::escape_html($label['status']); ?>
            <?php if (!empty($label['test'])) { ?><span class="badge bg-secondary">TEST</span><?php } ?>
          </td>
          <td><?php echo functions::escape_html($label['carrier']); ?></td>
          <td><?php echo functions::escape_html($label['service_level']); ?></td>
          <td class="text-end"><?php echo $label['amount'] > 0 ? currency::format((float) $label['amount'], false, $label['currency'] !== '' ? $label['currency'] : null) : '-'; ?></td>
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
            <a class="btn btn-default btn-sm" href="<?php echo functions::escape_html($label['label_url']); ?>" target="_blank" rel="noopener"><?php echo functions::draw_fonticon('fa-print'); ?> <?php echo language::translate('title_print', 'Print'); ?></a>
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
          </td>
        </tr>
        <?php } ?>
      </tbody>
    </table>
    <?php } ?>
  </div>
</div>
