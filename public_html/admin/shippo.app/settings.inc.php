<?php

declare(strict_types=1);

require_once __DIR__ . '/../../includes/shippo/autoload.php';

use LiteCartShippo\LiteCart\ModuleSettings;

user::require_login();

document::$snippets['title'][] = language::translate('title_shippo_settings', 'Shippo Settings');
breadcrumbs::add(language::translate('title_shippo', 'Shippo'));
breadcrumbs::add(language::translate('title_shippo_settings', 'Settings'));

$settings = ModuleSettings::get();
$token = (string) ($settings['api_token'] ?? '');
$webhookToken = (string) ($settings['webhook_token'] ?? '');
$webhookUrl = $webhookToken !== '' ? document::ilink('shippo/webhook', ['token' => $webhookToken]) : '';
$moduleSettingsUrl = document::link(WS_DIR_ADMIN, [
    'app' => 'modules',
    'doc' => 'edit_shipping',
    'module_id' => 'sm_shippo',
]);
?>
<div class="card card-app">
  <div class="card-header">
    <div class="card-title">
      <?php echo $app_icon; ?> <?php echo language::translate('title_shippo_settings', 'Shippo Settings'); ?>
    </div>
  </div>

  <div class="card-body">
    <p><?php echo language::translate('text_shippo_settings_intro', 'Shipping rates and label settings live in the LiteCart shipping module so the checkout and admin screens share one configuration.'); ?></p>

    <div class="row">
      <div class="col-md-6">
        <h3><?php echo language::translate('title_shippo_connection', 'Connection'); ?></h3>
        <table class="table">
          <tr>
            <th><?php echo language::translate('title_shippo_api_token', 'API Token'); ?></th>
            <td>
              <?php if ($token === '') { ?>
              <span class="text-danger"><?php echo language::translate('text_shippo_not_configured', 'Not configured'); ?></span>
              <?php } else { ?>
              <code><?php echo functions::escape_html(substr($token, 0, 12)); ?>...</code>
              <span class="badge <?php echo str_starts_with($token, 'shippo_test_') ? 'bg-warning' : 'bg-success'; ?>">
                <?php echo str_starts_with($token, 'shippo_test_') ? 'TEST' : 'LIVE'; ?>
              </span>
              <?php } ?>
            </td>
          </tr>
          <tr>
            <th><?php echo language::translate('title_shippo_mode', 'Mode'); ?></th>
            <td><?php echo str_starts_with($token, 'shippo_test_') ? language::translate('text_shippo_test_mode', 'Test mode - labels are free and not valid for shipping.') : language::translate('text_shippo_live_mode', 'Live mode - label purchases are charged to your Shippo account.'); ?></td>
          </tr>
        </table>

        <p>
          <a class="btn btn-primary" href="<?php echo functions::escape_html($moduleSettingsUrl); ?>">
            <?php echo functions::draw_fonticon('fa-cog'); ?> <?php echo language::translate('title_edit_shipping_module', 'Edit shipping module settings'); ?>
          </a>
        </p>
      </div>

      <div class="col-md-6">
        <h3><?php echo language::translate('title_shippo_webhook', 'Webhook'); ?></h3>
        <p><?php echo language::translate('text_shippo_webhook_intro', 'Create a Shippo webhook for track_updated and transaction_updated events using the URL below (token included). track_updated also advances the linked order status (Dispatched, In Transit, Delayed, Delivered, Returned) unless that is switched off in the shipping module settings.'); ?></p>

        <?php if ($webhookUrl === '') { ?>
        <p class="text-danger"><?php echo language::translate('text_shippo_webhook_token_missing', 'Set a webhook token in the shipping module settings first.'); ?></p>
        <?php } else { ?>
        <div class="form-group">
          <label><?php echo language::translate('title_shippo_webhook_url', 'Webhook URL'); ?></label>
          <input class="form-control" type="text" readonly value="<?php echo functions::escape_html($webhookUrl); ?>" onclick="this.select();">
        </div>
        <?php } ?>

        <p class="text-muted small">
          <?php echo language::translate('text_shippo_webhook_events', 'Recommended events: track_updated, transaction_created, transaction_updated.'); ?>
        </p>
      </div>
    </div>
  </div>
</div>
