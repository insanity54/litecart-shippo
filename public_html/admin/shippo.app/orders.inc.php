<?php

declare(strict_types=1);

require_once __DIR__ . '/../../includes/shippo/autoload.php';

use LiteCartShippo\LiteCart\LabelRepository;

user::require_login();

document::$snippets['title'][] = language::translate('title_shippo_labels', 'Shippo Labels');
breadcrumbs::add(language::translate('title_shippo', 'Shippo'));
breadcrumbs::add(language::translate('title_shippo_labels', 'Labels'));

$repository = new LabelRepository();
$labels = $repository->findAll(100);
$total = $repository->countAll();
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
          <td><?php echo functions::escape_html($label['carrier']); ?></td>
          <td><?php echo functions::escape_html($label['service_level']); ?></td>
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
