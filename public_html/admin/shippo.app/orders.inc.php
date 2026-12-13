<?php

declare(strict_types=1);

require_once __DIR__ . '/../../includes/shippo/autoload.php';

use LiteCartShippo\Domain\RateFilter;
use LiteCartShippo\LiteCart\LabelRepository;
use LiteCartShippo\LiteCart\ModuleSettings;
use LiteCartShippo\LiteCart\ServiceFactory;

user::require_login();

document::$snippets['title'][] = language::translate('title_shippo_labels', 'Shippo Labels');
breadcrumbs::add(language::translate('title_shippo', 'Shippo'));
breadcrumbs::add(language::translate('title_shippo_labels', 'Labels'));

$repository = new LabelRepository();

if (($_SERVER['REQUEST_METHOD'] ?? '') === 'POST') {
    $action = (string) ($_POST['action'] ?? '');

    if ($action === 'refund') {
        $settings = ModuleSettings::get();

        try {
            if (trim((string) ($settings['api_token'] ?? '')) === '') {
                throw new RuntimeException(language::translate('error_shippo_token_missing', 'Configure a Shippo API token first.'));
            }

            $label = $repository->findById((int) ($_POST['label_id'] ?? 0));
            if ($label === null) {
                throw new RuntimeException(language::translate('error_shippo_label_not_found', 'Label not found.'));
            }

            if ((string) $label['transaction_id'] === '') {
                throw new RuntimeException(language::translate('error_shippo_no_transaction', 'This label has no Shippo transaction to refund.'));
            }

            if (str_starts_with((string) $label['status'], 'REFUND')) {
                throw new RuntimeException(language::translate('error_shippo_refund_already_requested', 'A refund was already requested for this label.'));
            }

            $client = ServiceFactory::client($settings);
            $refund = $client->refund((string) $label['transaction_id']);
            $repository->update((int) $label['id'], [
                'refund_id' => (string) ($refund['object_id'] ?? ''),
                'status' => 'REFUND_' . (string) ($refund['status'] ?? 'PENDING'),
                'last_event' => json_encode($refund, JSON_UNESCAPED_SLASHES),
            ]);
            notices::add('success', language::translate('success_shippo_refund_requested', 'Shippo refund requested.'));

            header('Location: ' . document::link(WS_DIR_ADMIN, ['app' => 'shippo', 'doc' => 'orders']));
            exit;
        } catch (Throwable $e) {
            notices::add('errors', $e->getMessage());
        }
    }
}

$labels = $repository->findAll(100);
$total = $repository->countAll();

// The carrier a label was bought on can differ from the shipping
// option the customer selected at checkout (the synthetic Shippo test
// carrier is backed by the cheapest real test rate). Resolve the
// selected option per order so those rows display what was selected.
$shippingOptionByOrder = [];
$labelOrderIds = array_values(array_unique(array_filter(array_map(
    static fn (array $label): int => (int) $label['order_id'],
    $labels
))));
if ($labelOrderIds !== []) {
    $optionsQuery = database::query(
        "SELECT id, shipping_option_id FROM `" . DB_TABLE_PREFIX . "orders` WHERE id IN (" . implode(',', $labelOrderIds) . ");"
    );
    while ($optionRow = database::fetch($optionsQuery)) {
        $shippingOptionByOrder[(int) $optionRow['id']] = (string) $optionRow['shipping_option_id'];
    }
}
?>
<div class="card card-app">
  <div class="card-header">
    <div class="card-title">
      <?php echo $app_icon; ?> <?php echo language::translate('title_shippo_labels', 'Shippo Labels'); ?>
    </div>
  </div>

  <div class="card-body">
    <p class="text-muted">
      <?php echo language::translate('text_shippo_labels_intro', 'Labels purchased through Shippo. Open an order to quote rates or buy a label.'); ?>
    </p>

    <?php if ($labels === []) { ?>
    <p><?php echo language::translate('text_shippo_no_labels', 'No Shippo labels yet.'); ?></p>
    <?php } else { ?>
    <table class="table table-striped table-hover data-table">
      <thead>
        <tr>
          <th><?php echo language::translate('title_order', 'Order'); ?></th>
          <th><?php echo language::translate('title_status', 'Status'); ?></th>
          <th><?php echo language::translate('title_carrier', 'Carrier'); ?></th>
          <th><?php echo language::translate('title_service', 'Service'); ?></th>
          <th class="text-end"><?php echo language::translate('title_amount', 'Amount'); ?></th>
          <th><?php echo language::translate('title_tracking_id', 'Tracking ID'); ?></th>
          <th><?php echo language::translate('title_date', 'Date'); ?></th>
          <th></th>
        </tr>
      </thead>
      <tbody>
        <?php foreach ($labels as $label) { ?>
        <?php $display = RateFilter::labelDisplayNames($shippingOptionByOrder[(int) $label['order_id']] ?? '', (string) $label['carrier'], (string) $label['service_level']); ?>
        <tr>
          <td>
            <?php if ($label['order_id'] > 0) { ?>
            <a href="<?php echo document::href_link('', ['app' => 'shippo', 'doc' => 'order', 'order_id' => $label['order_id']]); ?>">#<?php echo (int) $label['order_id']; ?></a>
            <?php } else { ?>-<?php } ?>
          </td>
          <td>
            <?php echo functions::escape_html($label['status']); ?>
            <?php if (!empty($label['test'])) { ?><span class="badge bg-secondary">TEST</span><?php } ?>
          </td>
          <td><?php echo functions::escape_html($display['carrier']); ?><?php if ($display['actual_carrier'] !== '' && $display['actual_carrier'] !== $display['carrier']) { ?> <span class="text-muted small">(<?php echo functions::escape_html($display['actual_carrier']); ?>)</span><?php } ?></td>
          <td><?php echo functions::escape_html($display['service']); ?><?php if ($display['actual_service'] !== '' && $display['actual_service'] !== $display['service']) { ?> <span class="text-muted small">(<?php echo functions::escape_html($display['actual_service']); ?>)</span><?php } ?></td>
          <td class="text-end"><?php echo $label['amount'] > 0 ? currency::format($label['amount'], false, $label['currency'] !== '' ? $label['currency'] : null) : '-'; ?></td>
          <td>
            <?php if ($label['tracking_number'] !== '') { ?>
            <?php if ($label['tracking_url'] !== '') { ?>
            <a href="<?php echo functions::escape_html($label['tracking_url']); ?>" target="_blank" rel="noopener"><?php echo functions::escape_html($label['tracking_number']); ?></a>
            <?php } else { ?>
            <?php echo functions::escape_html($label['tracking_number']); ?>
            <?php } ?>
            <?php } else { ?>-<?php } ?>
          </td>
          <td><?php echo !empty($label['date_created']) ? language::strftime(language::$selected['format_datetime'], strtotime($label['date_created'])) : '-'; ?></td>
          <td class="text-end">
            <?php if ($label['label_url'] !== '') { ?>
            <a class="btn btn-default btn-sm" href="<?php echo functions::escape_html($label['label_url']); ?>" target="_blank" rel="noopener" title="<?php echo functions::escape_html(language::translate('title_print', 'Print')); ?>"><?php echo functions::draw_fonticon('fa-print'); ?></a>
            <?php } ?>
            <?php if ($label['transaction_id'] !== '' && str_starts_with($label['status'], 'SUCCESS')) { ?>
            <?php echo functions::form_draw_form_begin('shippo_refund_' . (int) $label['id'], 'post', false, false, 'style="display:inline"'); ?>
              <?php echo functions::form_draw_hidden_field('action', 'refund'); ?>
              <?php echo functions::form_draw_hidden_field('label_id', (string) $label['id']); ?>
              <button class="btn btn-danger btn-sm" type="submit" title="<?php echo functions::escape_attr(language::translate('title_refund_label', 'Refund label')); ?>" onclick="return confirm(<?php echo functions::escape_attr(json_encode(language::translate('text_shippo_confirm_refund', 'Request a refund for this label?'))); ?>);"><?php echo functions::draw_fonticon('fa-undo'); ?></button>
            <?php echo functions::form_draw_form_end(); ?>
            <?php } ?>
            <?php if ($label['order_id'] > 0 && str_starts_with((string) $label['status'], 'REFUND')) { ?>
            <a class="btn btn-success btn-sm" href="<?php echo document::href_link('', ['app' => 'shippo', 'doc' => 'order', 'order_id' => $label['order_id'], 'quote' => 1]); ?>#shippo_rates" title="<?php echo functions::escape_attr(language::translate('text_shippo_buy_replacement_hint', 'Quote fresh rates and buy a replacement label for this order.')); ?>"><?php echo functions::draw_fonticon('fa-shopping-cart'); ?></a>
            <?php } ?>
          </td>
        </tr>
        <?php } ?>
      </tbody>
      <tfoot>
        <tr>
          <td colspan="8"><?php echo language::translate('title_shippo_labels', 'Shippo Labels'); ?>: <?php echo $total; ?></td>
        </tr>
      </tfoot>
    </table>
    <?php } ?>
  </div>
</div>
