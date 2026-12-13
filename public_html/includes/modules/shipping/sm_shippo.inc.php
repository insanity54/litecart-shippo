<?php

declare(strict_types=1);

require_once __DIR__ . '/../../shippo/autoload.php';

use LiteCartShippo\Domain\OrderShipmentMapper;
use LiteCartShippo\Domain\RateFilter;
use LiteCartShippo\LiteCart\LabelRepository;
use LiteCartShippo\LiteCart\ModuleSettings;
use LiteCartShippo\LiteCart\RateCache;
use LiteCartShippo\LiteCart\ServiceFactory;

#[AllowDynamicProperties]
class sm_shippo
{
    public $id = __CLASS__;
    public $name = 'Shippo Integration';
    public $description = '';
    public $author = 'insanity54';
    public $version = '0.1.0';
    public $website = 'https://github.com/insanity54/litecart-shippo';
    public $settings = [];

    public function __construct()
    {
        $this->name = language::translate(__CLASS__ . ':title', 'Shippo Integration');

        // Stores installed before the rename have 'Shippo Live Rates'
        // seeded into the translations table, which wins over the new
        // default above. Migrate that old default; titles customized
        // by the merchant are left alone.
        if ($this->name === 'Shippo Live Rates') {
            $this->name = 'Shippo Integration';
        }
    }

    /**
     * @param array<int, array<string, mixed>> $items
     * @param float $subtotal
     * @param float $tax
     * @param string $currency_code
     * @param array<string, mixed> $customer
     * @return array<string, mixed>|null
     */
    public function options($items, $subtotal, $tax, $currency_code, $customer)
    {
        if (empty($this->settings['status'])) {
            return null;
        }

        if (trim((string) ($this->settings['api_token'] ?? '')) === '') {
            return null;
        }

        $order = [
            'id' => 0,
            'currency_code' => $currency_code,
            'weight_class' => settings::get('store_weight_class'),
            'items' => $items,
            'customer' => $customer,
        ];

        try {
            $payload = OrderShipmentMapper::build($order, $this->settings);
            $cacheKey = RateCache::key($payload, $currency_code);

            // Memoize the quoted shipment in the session. Checkout
            // validation re-runs options() after the payment gateway
            // redirect; if the file cache has been invalidated by then
            // (TTL expiry, system cache clear), a freshly created
            // shipment would carry new rate object ids and the
            // customer's selection would no longer exist.
            if (!isset(session::$data['shippo']['shipments']) || !is_array(session::$data['shippo']['shipments'])) {
                session::$data['shippo']['shipments'] = [];
            }

            $shipment = session::$data['shippo']['shipments'][$cacheKey] ?? null;

            if (!is_array($shipment)) {
                $shipment = RateCache::get($cacheKey);

                if ($shipment === null) {
                    $shipment = ServiceFactory::client($this->settings)->createShipment($payload);
                    RateCache::set($cacheKey, $shipment);
                }

                session::$data['shippo']['shipments'][$cacheKey] = $shipment;

                while (count(session::$data['shippo']['shipments']) > 5) {
                    unset(session::$data['shippo']['shipments'][array_key_first(session::$data['shippo']['shipments'])]);
                }
            }

            // Checkout option ids must be short (LiteCart stores
            // "sm_shippo:<id>" in a varchar(32) column) and stable
            // across regenerated shipments, so map each real Shippo
            // rate id to a deterministic short id and remember the
            // real ids for label purchasing in after_process().
            $shortByRealId = [];

            if (isset($shipment['object_id']) && isset($shipment['rates']) && is_array($shipment['rates'])) {
                if (!isset(session::$data['shippo']['rates']) || !is_array(session::$data['shippo']['rates'])) {
                    session::$data['shippo']['rates'] = [];
                }

                foreach ($shipment['rates'] as $rate) {
                    if (!is_array($rate) || empty($rate['object_id'])) {
                        continue;
                    }

                    $realId = (string) $rate['object_id'];
                    $baseId = RateFilter::optionId($rate);
                    $shortId = $baseId;
                    $suffix = 2;

                    while (in_array($shortId, $shortByRealId, true)) {
                        $shortId = $baseId . '-' . $suffix;
                        $suffix++;
                    }

                    $shortByRealId[$realId] = $shortId;
                    session::$data['shippo']['rates'][$shortId] = [
                        'rate_id' => $realId,
                        'shipment_id' => (string) $shipment['object_id'],
                    ];
                }
            }

            $options = RateFilter::build(
                $shipment,
                $this->settings,
                $currency_code,
                static function (float $amount, string $from, string $to): ?float {
                    if (!class_exists('currency')) {
                        return null;
                    }

                    if (empty(currency::$currencies[$from]) || empty(currency::$currencies[$to])) {
                        return null;
                    }

                    return (float) currency::convert($amount, $from, $to);
                }
            );

            // Identify the cheapest built option (by its real rate id,
            // before remapping) for the test-carrier mapping below.
            $cheapestRateId = '';
            $cheapestCost = null;
            foreach ($options as $builtOption) {
                $builtCost = (float) ($builtOption['cost'] ?? 0);
                if ($cheapestCost === null || $builtCost < $cheapestCost) {
                    $cheapestCost = $builtCost;
                    $cheapestRateId = (string) ($builtOption['id'] ?? '');
                }
            }

            foreach ($options as &$option) {
                $realId = (string) ($option['id'] ?? '');
                if (isset($shortByRealId[$realId])) {
                    $shortId = $shortByRealId[$realId];
                    $option['id'] = $shortId;

                    // Remember the checkout cost alongside the rate ids:
                    // after_process() cannot recover it from the order,
                    // because LiteCart reloads the saved order (which
                    // only persists the shipping option id/name) before
                    // calling it.
                    if (isset(session::$data['shippo']['rates'][$shortId]) && is_array(session::$data['shippo']['rates'][$shortId])) {
                        session::$data['shippo']['rates'][$shortId]['cost'] = (float) ($option['cost'] ?? 0);
                        session::$data['shippo']['rates'][$shortId]['currency'] = $currency_code;
                    }
                }
            }
            unset($option);

            // Test tokens: show a clearly-labelled Shippo test carrier
            // first, backed by the cheapest real test rate so that label
            // purchasing from the admin screen still works.
            if (RateFilter::isTestToken((string) ($this->settings['api_token'] ?? ''))) {
                $testCost = $cheapestCost ?? (float) ($this->settings['fallback_cost'] ?? 0);

                if ($cheapestRateId !== '') {
                    session::$data['shippo']['rates']['test'] = [
                        'rate_id' => $cheapestRateId,
                        'shipment_id' => (string) ($shipment['object_id'] ?? ''),
                        'cost' => $testCost,
                        'currency' => $currency_code,
                    ];
                }

                array_unshift($options, RateFilter::testCarrierOption($testCost, $this->settings));
            }

            if ($options === []) {
                return $this->fallbackOption($currency_code);
            }

            return [
                'title' => $this->name,
                'options' => $options,
            ];
        } catch (Throwable $e) {
            if (!empty($this->settings['debug'])) {
                error_log('Shippo checkout rates: ' . $e->getMessage());
            }

            // In test mode the synthetic test carrier needs no API
            // response, so it can still be shown when the API fails.
            if (RateFilter::isTestToken((string) ($this->settings['api_token'] ?? ''))) {
                return [
                    'title' => $this->name,
                    'options' => [
                        RateFilter::testCarrierOption((float) ($this->settings['fallback_cost'] ?? 0), $this->settings),
                    ],
                ];
            }

            return $this->fallbackOption($currency_code);
        }
    }

    /**
     * @param array<string, mixed> $order
     * @return string|false
     */
    public function validate($order)
    {
        $selected = (string) ($order->data['shipping_option']['id'] ?? '');
        if (!str_starts_with($selected, 'sm_shippo:')) {
            return false;
        }

        $address = $order->data['customer']['shipping_address'] ?? [];
        if (!is_array($address) || empty($address['address1'])) {
            $address = $order->data['customer'] ?? [];
        }

        if (empty($address['address1']) || empty($address['city']) || empty($address['postcode']) || empty($address['country_code'])) {
            return language::translate(__CLASS__ . ':error_incomplete_address', 'The shipping address is incomplete.');
        }

        return false;
    }

    public function after_process($order)
    {
        $selected = (string) ($order->data['shipping_option']['id'] ?? '');
        if (!str_starts_with($selected, 'sm_shippo:')) {
            return;
        }

        $rateId = substr($selected, strlen('sm_shippo:'));
        if ($rateId === '' || $rateId === 'fallback') {
            return;
        }

        try {
            $repository = new LabelRepository();
            if ($repository->findPendingByOrder((int) $order->data['id']) !== null) {
                return;
            }

            $shipmentId = '';
            $realRateId = $rateId;
            $recorded = session::$data['shippo']['rates'][$rateId] ?? null;

            if (is_array($recorded)) {
                $realRateId = (string) ($recorded['rate_id'] ?? $rateId);
                $shipmentId = (string) ($recorded['shipment_id'] ?? '');
            } elseif (is_string($recorded)) {
                // Legacy session mapping from before short option ids.
                $shipmentId = $recorded;
            }

            // The synthetic test carrier is only backed by a real test
            // rate when options() registered one this session; without
            // it there is nothing purchasable to hand off.
            if ($rateId === 'test' && $recorded === null) {
                return;
            }

            // Amount the customer was charged for shipping. LiteCart
            // reloads the saved order before after_process(), and only
            // the shipping option id/name survive that reload, so the
            // cost has to come from the session mapping captured in
            // options() -- with the persisted ot_shipping_fee order
            // total as fallback. ($order->data['shipping_option']
            // ['cost'] alone recorded $0.00 for every quoted rate.)
            $amount = RateFilter::checkoutShippingCost(
                is_array($recorded) ? $recorded : [],
                $order->data['shipping_option']['cost'] ?? null,
                is_array($order->data['order_total'] ?? null) ? $order->data['order_total'] : []
            );

            $repository->create([
                'order_id' => (int) $order->data['id'],
                'shipment_id' => $shipmentId,
                'rate_id' => $realRateId,
                'status' => 'quoted',
                'test' => !empty($this->settings['api_token']) && str_starts_with((string) $this->settings['api_token'], 'shippo_test_'),
                'amount' => $amount,
                'currency' => (string) ((is_array($recorded) && !empty($recorded['currency'])) ? $recorded['currency'] : $order->data['currency_code']),
                'metadata' => 'LiteCart order #' . (int) $order->data['id'],
                'label_file_type' => (string) ($this->settings['label_file_type'] ?? 'PDF_4x6'),
            ]);
        } catch (Throwable $e) {
            if (!empty($this->settings['debug'])) {
                error_log('Shippo order hand-off: ' . $e->getMessage());
            }
        }
    }

    /**
     * @param string $currency_code
     * @return array<string, mixed>|null
     */
    private function fallbackOption($currency_code)
    {
        $cost = (float) ($this->settings['fallback_cost'] ?? 0);
        if ($cost <= 0) {
            return null;
        }

        return [
            'title' => $this->name,
            'options' => [
                [
                    'id' => 'fallback',
                    'icon' => (string) ($this->settings['icon'] ?? ''),
                    'title' => (string) ($this->settings['fallback_title'] ?? 'Shipping'),
                    'name' => (string) ($this->settings['fallback_title'] ?? 'Shipping'),
                    'description' => 'Flat rate',
                    'fields' => '',
                    'cost' => $cost,
                    'tax_class_id' => (int) ($this->settings['tax_class_id'] ?? 0),
                    'exclude_cheapest' => false,
                ],
            ],
        ];
    }

    public function settings()
    {
        $weightUnit = settings::get('store_weight_class');
        if (!in_array($weightUnit, ['g', 'kg', 'lb', 'oz'], true)) {
            $weightUnit = 'lb';
        }

        $lengthUnit = settings::get('store_length_class');
        if (!in_array($lengthUnit, ['cm', 'in', 'ft', 'm', 'mm', 'yd'], true)) {
            $lengthUnit = 'in';
        }

        $metricDimensions = in_array($lengthUnit, ['cm', 'mm', 'm'], true);

        return [
            [
                'key' => 'status',
                'default_value' => '1',
                'title' => language::translate(__CLASS__ . ':title_status', 'Status'),
                'description' => language::translate(__CLASS__ . ':description_status', ''),
                'function' => 'toggle("e/d")',
            ],
            [
                'key' => 'api_token',
                'default_value' => '',
                'title' => language::translate(__CLASS__ . ':title_api_token', 'Shippo API Token'),
                'description' => language::translate(__CLASS__ . ':description_api_token', 'Use a shippo_test_ token while testing. Live tokens purchase real labels.'),
                'function' => 'password()',
            ],
            [
                'key' => 'api_base_url',
                'default_value' => 'https://api.goshippo.com',
                'title' => language::translate(__CLASS__ . ':title_api_base_url', 'API Base URL'),
                'description' => language::translate(__CLASS__ . ':description_api_base_url', 'Only change this for a proxy or mock server.'),
                'function' => 'text()',
            ],
            [
                'key' => 'request_timeout',
                'default_value' => '15',
                'title' => language::translate(__CLASS__ . ':title_request_timeout', 'Request Timeout (seconds)'),
                'description' => language::translate(__CLASS__ . ':description_request_timeout', 'How long to wait for Shippo before falling back.'),
                'function' => 'number()',
            ],
            [
                'key' => 'service_levels',
                'default_value' => '',
                'title' => language::translate(__CLASS__ . ':title_service_levels', 'Service Levels'),
                'description' => language::translate(__CLASS__ . ':description_service_levels', 'Comma-separated Shippo service level tokens, e.g. usps_ground_advantage,usps_priority. Leave empty for all.'),
                'function' => 'text()',
            ],
            [
                'key' => 'carriers',
                'default_value' => '',
                'title' => language::translate(__CLASS__ . ':title_carriers', 'Carriers'),
                'description' => language::translate(__CLASS__ . ':description_carriers', 'Comma-separated carrier tokens, e.g. usps,ups,fedex. Leave empty for all.'),
                'function' => 'text()',
            ],
            [
                'key' => 'max_options',
                'default_value' => '8',
                'title' => language::translate(__CLASS__ . ':title_max_options', 'Maximum Rates'),
                'description' => language::translate(__CLASS__ . ':description_max_options', 'Maximum number of checkout options to display.'),
                'function' => 'number()',
            ],
            [
                'key' => 'currency_mode',
                'default_value' => 'convert',
                'title' => language::translate(__CLASS__ . ':title_currency_mode', 'Foreign Currency Rates'),
                'description' => language::translate(__CLASS__ . ':description_currency_mode', 'Convert foreign rates with the store exchange rate, or hide them.'),
                'function' => 'select("convert","match")',
            ],
            [
                'key' => 'rate_sort',
                'default_value' => 'price',
                'title' => language::translate(__CLASS__ . ':title_rate_sort', 'Sort Rates By'),
                'description' => language::translate(__CLASS__ . ':description_rate_sort', ''),
                'function' => 'select("price","speed")',
            ],
            [
                'key' => 'markup_percent',
                'default_value' => '0',
                'title' => language::translate(__CLASS__ . ':title_markup_percent', 'Markup (%)'),
                'description' => language::translate(__CLASS__ . ':description_markup_percent', 'Percentage added to each Shippo rate.'),
                'function' => 'decimal()',
            ],
            [
                'key' => 'handling_fee',
                'default_value' => '0',
                'title' => language::translate(__CLASS__ . ':title_handling_fee', 'Handling Fee'),
                'description' => language::translate(__CLASS__ . ':description_handling_fee', 'Fixed amount added to each Shippo rate.'),
                'function' => 'decimal()',
            ],
            [
                'key' => 'fallback_cost',
                'default_value' => '0',
                'title' => language::translate(__CLASS__ . ':title_fallback_cost', 'Fallback Rate'),
                'description' => language::translate(__CLASS__ . ':description_fallback_cost', 'Flat rate shown if Shippo is unavailable. 0 disables.'),
                'function' => 'decimal()',
            ],
            [
                'key' => 'fallback_title',
                'default_value' => 'Shipping',
                'title' => language::translate(__CLASS__ . ':title_fallback_title', 'Fallback Rate Name'),
                'description' => language::translate(__CLASS__ . ':description_fallback_title', ''),
                'function' => 'text()',
            ],
            [
                'key' => 'icon',
                'default_value' => '',
                'title' => language::translate(__CLASS__ . ':title_icon', 'Icon'),
                'description' => language::translate(__CLASS__ . ':description_icon', 'Path to an image shown next to the shipping option.'),
                'function' => 'text()',
            ],
            [
                'key' => 'tax_class_id',
                'default_value' => '',
                'title' => language::translate(__CLASS__ . ':title_tax_class', 'Tax Class'),
                'description' => language::translate(__CLASS__ . ':description_tax_class', 'Tax class applied to shipping costs.'),
                'function' => 'tax_class()',
            ],
            [
                'key' => 'weight_unit',
                'default_value' => $weightUnit,
                'title' => language::translate(__CLASS__ . ':title_weight_unit', 'Weight Unit'),
                'description' => language::translate(__CLASS__ . ':description_weight_unit', 'Unit sent to Shippo. Product weights are converted.'),
                'function' => 'select("g","kg","lb","oz")',
            ],
            [
                'key' => 'dim_unit',
                'default_value' => $lengthUnit,
                'title' => language::translate(__CLASS__ . ':title_dim_unit', 'Dimension Unit'),
                'description' => language::translate(__CLASS__ . ':description_dim_unit', 'Unit sent to Shippo. Product dimensions are converted.'),
                'function' => 'select("cm","in","ft","m","mm","yd")',
            ],
            [
                'key' => 'default_length',
                'default_value' => $metricDimensions ? '25' : '10',
                'title' => language::translate(__CLASS__ . ':title_default_length', 'Default Length'),
                'description' => language::translate(__CLASS__ . ':description_default_length', 'Used when a product has no dimensions.'),
                'function' => 'decimal()',
            ],
            [
                'key' => 'default_width',
                'default_value' => $metricDimensions ? '20' : '8',
                'title' => language::translate(__CLASS__ . ':title_default_width', 'Default Width'),
                'description' => language::translate(__CLASS__ . ':description_default_width', 'Used when a product has no dimensions.'),
                'function' => 'decimal()',
            ],
            [
                'key' => 'default_height',
                'default_value' => $metricDimensions ? '10' : '4',
                'title' => language::translate(__CLASS__ . ':title_default_height', 'Default Height'),
                'description' => language::translate(__CLASS__ . ':description_default_height', 'Used when a product has no dimensions.'),
                'function' => 'decimal()',
            ],
            [
                'key' => 'default_weight',
                'default_value' => '0.1',
                'title' => language::translate(__CLASS__ . ':title_default_weight', 'Default Weight'),
                'description' => language::translate(__CLASS__ . ':description_default_weight', 'Used when the cart total weight is zero.'),
                'function' => 'decimal()',
            ],
            [
                'key' => 'from_name',
                'default_value' => settings::get('store_name'),
                'title' => language::translate(__CLASS__ . ':title_from_name', 'Origin Name'),
                'description' => language::translate(__CLASS__ . ':description_from_name', ''),
                'function' => 'text()',
            ],
            [
                'key' => 'from_company',
                'default_value' => settings::get('store_name'),
                'title' => language::translate(__CLASS__ . ':title_from_company', 'Origin Company'),
                'description' => language::translate(__CLASS__ . ':description_from_company', ''),
                'function' => 'text()',
            ],
            [
                'key' => 'from_address1',
                'default_value' => '',
                'title' => language::translate(__CLASS__ . ':title_from_address1', 'Origin Street'),
                'description' => language::translate(__CLASS__ . ':description_from_address1', 'Required before checkout rates can be requested.'),
                'function' => 'text()',
            ],
            [
                'key' => 'from_address2',
                'default_value' => '',
                'title' => language::translate(__CLASS__ . ':title_from_address2', 'Origin Street 2'),
                'description' => language::translate(__CLASS__ . ':description_from_address2', ''),
                'function' => 'text()',
            ],
            [
                'key' => 'from_city',
                'default_value' => '',
                'title' => language::translate(__CLASS__ . ':title_from_city', 'Origin City'),
                'description' => language::translate(__CLASS__ . ':description_from_city', ''),
                'function' => 'text()',
            ],
            [
                'key' => 'from_zone_code',
                'default_value' => settings::get('store_zone_code'),
                'title' => language::translate(__CLASS__ . ':title_from_zone_code', 'Origin State/Province'),
                'description' => language::translate(__CLASS__ . ':description_from_zone_code', ''),
                'function' => 'text()',
            ],
            [
                'key' => 'from_postcode',
                'default_value' => settings::get('store_postcode'),
                'title' => language::translate(__CLASS__ . ':title_from_postcode', 'Origin Postcode'),
                'description' => language::translate(__CLASS__ . ':description_from_postcode', ''),
                'function' => 'text()',
            ],
            [
                'key' => 'from_country_code',
                'default_value' => settings::get('store_country_code'),
                'title' => language::translate(__CLASS__ . ':title_from_country_code', 'Origin Country'),
                'description' => language::translate(__CLASS__ . ':description_from_country_code', ''),
                'function' => 'country()',
            ],
            [
                'key' => 'from_phone',
                'default_value' => settings::get('store_phone'),
                'title' => language::translate(__CLASS__ . ':title_from_phone', 'Origin Phone'),
                'description' => language::translate(__CLASS__ . ':description_from_phone', ''),
                'function' => 'text()',
            ],
            [
                'key' => 'from_email',
                'default_value' => settings::get('store_email'),
                'title' => language::translate(__CLASS__ . ':title_from_email', 'Origin Email'),
                'description' => language::translate(__CLASS__ . ':description_from_email', ''),
                'function' => 'email()',
            ],
            [
                'key' => 'customs_enabled',
                'default_value' => '1',
                'title' => language::translate(__CLASS__ . ':title_customs_enabled', 'International Customs'),
                'description' => language::translate(__CLASS__ . ':description_customs_enabled', 'Build a basic customs declaration for cross-border shipments.'),
                'function' => 'toggle("e/d")',
            ],
            [
                'key' => 'customs_contents_type',
                'default_value' => 'MERCHANDISE',
                'title' => language::translate(__CLASS__ . ':title_customs_contents_type', 'Customs Contents Type'),
                'description' => language::translate(__CLASS__ . ':description_customs_contents_type', ''),
                'function' => 'select("MERCHANDISE","GIFT","SAMPLE","DOCUMENTS","RETURN_MERCHANDISE","OTHER")',
            ],
            [
                'key' => 'customs_signer',
                'default_value' => settings::get('store_name'),
                'title' => language::translate(__CLASS__ . ':title_customs_signer', 'Customs Certifier'),
                'description' => language::translate(__CLASS__ . ':description_customs_signer', 'Name of the person certifying the customs declaration.'),
                'function' => 'text()',
            ],
            [
                'key' => 'label_file_type',
                'default_value' => 'PDF_4x6',
                'title' => language::translate(__CLASS__ . ':title_label_file_type', 'Label Format'),
                'description' => language::translate(__CLASS__ . ':description_label_file_type', ''),
                'function' => 'select("PDF_4x6","PDF","PNG","ZPLII")',
            ],
            [
                'key' => 'webhook_token',
                'default_value' => '',
                'title' => language::translate(__CLASS__ . ':title_webhook_token', 'Webhook Token'),
                'description' => language::translate(__CLASS__ . ':description_webhook_token', 'Append ?token=... to the Shippo webhook URL.'),
                'function' => 'password()',
            ],
            [
                'key' => 'webhook_update_order_status',
                'default_value' => '1',
                'title' => language::translate(__CLASS__ . ':title_webhook_update_order_status', 'Update Order Statuses from Webhooks'),
                'description' => language::translate(__CLASS__ . ':description_webhook_update_order_status', 'Advance the linked order status when Shippo sends track_updated (Dispatched / In Transit / Delayed / Delivered / Returned). Disable to only refresh label statuses.'),
                'function' => 'toggle("e/d")',
            ],
            [
                'key' => 'debug',
                'default_value' => '0',
                'title' => language::translate(__CLASS__ . ':title_debug', 'Debug Logging'),
                'description' => language::translate(__CLASS__ . ':description_debug', 'Write API and database errors to the PHP error log.'),
                'function' => 'toggle("e/d")',
            ],
            [
                'key' => 'priority',
                'default_value' => '0',
                'title' => language::translate(__CLASS__ . ':title_priority', 'Priority'),
                'description' => language::translate(__CLASS__ . ':description_priority', 'Process this module by the given priority value.'),
                'function' => 'number()',
            ],
        ];
    }

    public function install()
    {
        new LabelRepository();
    }

    public function uninstall()
    {
    }
}
