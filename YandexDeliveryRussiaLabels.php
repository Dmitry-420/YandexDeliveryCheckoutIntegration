<?php
/*
Plugin Name: Yandex Delivery Label Print
Description: Кнопка печати HTML-этикетки Яндекс в заказе WooCommerce.
Version: 1.0.3
Author: Dmitriy Ryndin
Author URI: https://t.me/DmitriyRyndin
*/

if (!defined('ABSPATH')) {
    exit;
}

if (!class_exists('WC_Yandex_Delivery_Label_Print')) {

    final class WC_Yandex_Delivery_Label_Print
    {
        const META_REQUEST_ID   = '_ydr_request_id';
        const META_PVZ_ID       = '_yandex_pvz_id';
        const META_PVZ_TITLE    = '_yandex_pvz_title';
        const META_PVZ_ADDRESS  = '_yandex_pvz_address';

        public function __construct()
        {
            add_action('add_meta_boxes', [$this, 'add_metabox'], 30);
            add_action('admin_post_yandex_delivery_print_label', [$this, 'render_label_page']);
        }

        public function add_metabox()
        {
            $screens = ['shop_order'];

            if (function_exists('wc_get_page_screen_id')) {
                $hpos_screen = wc_get_page_screen_id('shop-order');
                if ($hpos_screen) {
                    $screens[] = $hpos_screen;
                }
            }

            foreach (array_unique($screens) as $screen) {
                add_meta_box(
                    'yandex_delivery_print_label_box',
                    'Яндекс Доставка',
                    [$this, 'render_metabox'],
                    $screen,
                    'side',
                    'default'
                );
            }
        }

        public function render_metabox($post_or_order_object)
        {
            $order = $this->get_order_object($post_or_order_object);

            if (!$order) {
                echo '<p>Заказ не найден.</p>';
                return;
            }

            $request_id = trim((string) $order->get_meta(self::META_REQUEST_ID));

            if ($request_id === '') {
                echo '<p>У заказа нет request_id.</p>';
                return;
            }

            $print_url = wp_nonce_url(
                admin_url('admin-post.php?action=yandex_delivery_print_label&order_id=' . $order->get_id()),
                'yandex_delivery_print_label_' . $order->get_id()
            );

            echo '<p><strong>Request ID:</strong><br><code>' . esc_html($request_id) . '</code></p>';
            echo '<p><a href="' . esc_url($print_url) . '" target="_blank" class="button button-primary">Печать</a></p>';
        }

        public function render_label_page()
        {
            if (!current_user_can('manage_woocommerce')) {
                wp_die('Недостаточно прав');
            }

            $order_id = isset($_GET['order_id']) ? absint($_GET['order_id']) : 0;
            if (!$order_id) {
                wp_die('Не передан order_id');
            }

            check_admin_referer('yandex_delivery_print_label_' . $order_id);

            $order = wc_get_order($order_id);
            if (!$order) {
                wp_die('Заказ не найден');
            }

            $request_id = trim((string) $order->get_meta(self::META_REQUEST_ID));
            if ($request_id === '') {
                wp_die('У заказа отсутствует request_id');
            }

            $token = trim((string) get_option('yandex_delivery_token', ''));
            if ($token === '') {
                wp_die('Не найден OAuth-токен в опции yandex_delivery_token');
            }

            $response = $this->fetch_request_info($request_id, $token);
            if (is_wp_error($response)) {
                wp_die('Ошибка запроса к Яндекс: ' . esc_html($response->get_error_message()));
            }

            $http_code = (int) wp_remote_retrieve_response_code($response);
            if ($http_code !== 200) {
                wp_die('Яндекс вернул HTTP ' . esc_html($http_code) . ': ' . esc_html(wp_remote_retrieve_body($response)));
            }

            $data = json_decode(wp_remote_retrieve_body($response), true);
            if (!is_array($data)) {
                wp_die('Некорректный ответ Яндекс');
            }

            $label_data = $this->build_label_data($order, $data);

            nocache_headers();
            header('Content-Type: text/html; charset=utf-8');

            echo $this->get_label_html($label_data);
            exit;
        }

        private function fetch_request_info($request_id, $token)
        {
            return wp_remote_get(
                'https://b2b-authproxy.taxi.yandex.net/api/b2b/platform/request/info?request_id=' . rawurlencode($request_id) . '&slim=true',
                [
                    'headers' => [
                        'Authorization' => 'Bearer ' . $token,
                        'Accept'        => 'application/json',
                    ],
                    'timeout' => 60,
                ]
            );
        }

        private function build_label_data(WC_Order $order, array $data)
        {
            $request = isset($data['request']) && is_array($data['request']) ? $data['request'] : [];

            $request_id = trim((string) ($data['request_id'] ?? $order->get_meta(self::META_REQUEST_ID)));
            $courier_order_id = trim((string) ($data['courier_order_id'] ?? ''));
            $sharing_url = trim((string) ($data['sharing_url'] ?? ''));

            $operator_request_id = '';
            if (!empty($request['info']) && is_array($request['info']) && !empty($request['info']['operator_request_id'])) {
                $operator_request_id = trim((string) $request['info']['operator_request_id']);
            }

            $places = [];
            if (!empty($request['places']) && is_array($request['places'])) {
                $places = $request['places'];
            } elseif (!empty($request['return_places']) && is_array($request['return_places'])) {
                $places = $request['return_places'];
            }

            $first_place_barcode = '';
            $places_count = 0;
            $weight_kg = '';

            if (!empty($places)) {
                $places_count = count($places);

                if (!empty($places[0]['barcode'])) {
                    $first_place_barcode = trim((string) $places[0]['barcode']);
                }

                if (!empty($places[0]['physical_dims']) && is_array($places[0]['physical_dims'])) {
                    $weight_grams = isset($places[0]['physical_dims']['weight_gross']) ? (int) $places[0]['physical_dims']['weight_gross'] : 0;
                    if ($weight_grams > 0) {
                        $weight_kg = rtrim(rtrim(number_format($weight_grams / 1000, 3, '.', ''), '0'), '.');
                    }
                }
            }

            if ($places_count < 1) {
                $places_count = 1;
            }

            if ($first_place_barcode === '') {
                $first_place_barcode = $request_id !== '' ? $request_id : ('ORDER-' . $order->get_id());
            }

            $top_code = $courier_order_id !== '' ? 'LO-' . $courier_order_id : '';

            $recipient_name = trim($order->get_formatted_shipping_full_name());
            if ($recipient_name === '') {
                $recipient_name = trim($order->get_formatted_billing_full_name());
            }

            $address = trim($order->get_shipping_address_1());
            if ($address === '') {
                $address = trim((string) $order->get_meta(self::META_PVZ_ADDRESS));
            }

            $city = trim($order->get_shipping_city());
            if ($city === '') {
                $city = trim($order->get_billing_city());
            }

            $full_address = trim($city . ($city && $address ? ', ' : '') . $address);
            if ($full_address === '') {
                $full_address = trim((string) $order->get_meta(self::META_PVZ_ADDRESS));
            }

            $phone = trim((string) $order->get_billing_phone());

            $seller = wp_specialchars_decode(get_bloginfo('name'), ENT_QUOTES);

            $bottom_code = $operator_request_id !== '' ? $operator_request_id : ('woo_' . $order->get_id());

            return [
                'top_code'            => $top_code,
                'middle_code'         => $first_place_barcode,
                'places_text'         => $places_count . ' / ' . $places_count,
                'weight_text'         => ($weight_kg !== '' ? $weight_kg : '1') . ' кг',
                'recipient_name'      => $recipient_name !== '' ? $recipient_name : '—',
                'recipient_address'   => $full_address !== '' ? $full_address : '—',
                'recipient_phone'     => $phone !== '' ? $phone : '—',
                'seller'              => $seller !== '' ? $seller : 'Магазин',
                'bottom_code'         => $bottom_code,
                'sharing_url'         => $sharing_url,
                'request_id'          => $request_id,
                'courier_order_id'    => $courier_order_id,
                'operator_request_id' => $operator_request_id,
            ];
        }

        private function get_label_html(array $d)
{
    $top_code          = esc_html($d['top_code']);
    $middle_code       = esc_html($d['middle_code']);
    $places_text       = esc_html($d['places_text']);
    $weight_text       = esc_html($d['weight_text']);
    $recipient_name    = esc_html($d['recipient_name']);
    $recipient_address = esc_html($d['recipient_address']);
    $recipient_phone   = esc_html($d['recipient_phone']);
    $seller            = esc_html($d['seller']);
    $bottom_code       = esc_html($d['bottom_code']);
    $jsbarcode_url = esc_url( plugins_url( 'assets/JsBarcode.all.min.js', __FILE__ ) );
    $top_code_json    = wp_json_encode($d['top_code']);
    $middle_code_json = wp_json_encode($d['middle_code']);
    $bottom_code_json = wp_json_encode($d['bottom_code']);

    return '<!DOCTYPE html>
<html lang="ru">
<head>
    <meta charset="UTF-8">
    <meta name="viewport" content="width=device-width, initial-scale=1.0">
    <title>Yandex Label</title>

    <style>
        @page {
            size: 74mm 120mm;
            margin: 0;
        }

        * {
            box-sizing: border-box;
        }

        html,
        body {
            width: 74mm;
            height: 120mm;
            margin: 0;
            padding: 0;
            background: #fff;
            color: #111;
            font-family: Arial, Helvetica, sans-serif;
            -webkit-print-color-adjust: exact;
            print-color-adjust: exact;
        }

        body {
            overflow: hidden;
        }

        .print-actions {
            width: 74mm;
            margin: 4mm auto;
            text-align: center;
        }

        .print-btn {
            display: inline-block;
            border: 1px solid #111;
            padding: 6px 12px;
            text-decoration: none;
            color: #111;
            font-weight: 700;
            font-size: 13px;
            background: #fff;
        }

        .label {
            width: 74mm;
            height: 120mm;
            background: #fff;
            overflow: hidden;
            border: 0.25mm solid #111;
        }

        .section {
            border-top: 0.25mm solid #111;
            width: 100%;
        }

        .section:first-child {
            border-top: none;
        }

        .center {
            text-align: center;
        }

        .top-section {
            height: 17mm;
            padding-top: 0.7mm;
        }

        .grid-section {
            height: 18mm;
            padding: 0;
        }

        .middle-section {
            height: 23mm;
            padding-top: 2.2mm;
        }

        .recipient-section {
            height: 14mm;
            padding: 2mm 0 0 0;
        }

        .bottom-section {
            height: 48mm;
            padding-top: 3mm;
        }

        .barcode-wrap {
            display: flex;
            justify-content: center;
            align-items: center;
            overflow: hidden;
            width: 100%;
        }

        .barcode-wrap svg {
            display: block;
            shape-rendering: crispEdges;
        }

        .barcode-top {
            height: 10mm;
            margin-bottom: 0.8mm;
        }

        .barcode-top svg {
            width: 50mm;
            height: 10mm;
        }

        .barcode-middle {
            height: 10mm;
            margin-bottom: 1.8mm;
        }

        .barcode-middle svg {
            width: 74mm;
            height: 10mm;
        }

        .barcode-bottom {
            height: 13mm;
            margin-bottom: 1.2mm;
        }

        .barcode-bottom svg {
            width: 42mm;
            height: 13mm;
        }

        .code-text {
            font-size: 3.4mm;
            line-height: 3.8mm;
            font-weight: 700;
            text-align: center;
            letter-spacing: 0.15mm;
            white-space: nowrap;
        }

        .top-grid {
            display: grid;
            grid-template-columns: 1fr 1fr;
            width: 100%;
            height: 100%;
        }

        .top-cell {
            padding: 2.2mm 1.5mm 1mm;
        }

        .top-cell.right {
            border-left: 0.25mm solid #111;
        }

        .label-small {
            font-size: 2.35mm;
            line-height: 2.7mm;
            margin-bottom: 1mm;
            text-align: left;
        }

        .label-big {
            font-size: 3.9mm;
            line-height: 4.7mm;
            font-weight: 700;
            text-align: center;
        }

        .cargo-info {
            text-align: center;
            font-size: 2.5mm;
            line-height: 3mm;
            margin-bottom: 0.8mm;
            font-weight: 400;
        }

        .cargo-info b {
            font-weight: 700;
        }

        .recipient {
            padding: 0 1.5mm;
            font-size: 2.45mm;
            line-height: 3.2mm;
        }

        .recipient b {
            font-weight: 700;
        }

        .seller {
            text-align: center;
            font-size: 2.5mm;
            line-height: 3mm;
            margin-bottom: 0.8mm;
        }

        .seller b {
            font-weight: 700;
        }

        .bottom-code {
            font-size: 3.2mm;
            line-height: 3.8mm;
            font-weight: 700;
            text-align: center;
            letter-spacing: 0.15mm;
        }

        @media print {
            html,
            body {
                width: 74mm;
                height: 120mm;
            }

            .print-actions {
                display: none;
            }

            .label {
                margin: 0;
                border: 0.25mm solid #111;
            }
        }
    </style>
</head>

<body>
    <div class="print-actions">
        <a href="#" class="print-btn" onclick="window.print();return false;">Печать</a>
    </div>

    <div class="label">
        <div class="section top-section center">' .
            ($top_code !== '' ? '
                <div class="barcode-wrap barcode-top">
                    <svg id="barcode-top"></svg>
                </div>
                <div class="code-text">' . $top_code . '</div>
            ' : '
                <div class="code-text">Номер отправления не найден</div>
            ') .
        '</div>

        <div class="section grid-section">
            <div class="top-grid">
                <div class="top-cell left">
                    <div class="label-small">Сортировочный центр:</div>
                    <div class="label-big">Яндекс Доставка</div>
                </div>

                <div class="top-cell right">
                    <div class="label-small">Исполнитель заказа:</div>
                    <div class="label-big">ООО<br>&quot;Яндекс.Доставка&quot;</div>
                </div>
            </div>
        </div>

        <div class="section middle-section center">
            <div class="cargo-info">Кол-во грузовых мест: <b>' . $places_text . '</b> Вес: <b>' . $weight_text . '</b></div>

            <div class="barcode-wrap barcode-middle">
                <svg id="barcode-middle"></svg>
            </div>

            <div class="code-text">' . $middle_code . '</div>
        </div>

        <div class="section recipient-section">
            <div class="recipient">
                <div><b>Получатель:</b> ' . $recipient_name . '</div>
                <div><b>Адрес:</b> ' . $recipient_address . '</div>
                <div><b>Телефон:</b> ' . $recipient_phone . '</div>
            </div>
        </div>

        <div class="section bottom-section center">
            <div class="seller"><b>Продавец:</b> ' . $seller . '</div>

            <div class="barcode-wrap barcode-bottom">
                <svg id="barcode-bottom"></svg>
            </div>

            <div class="bottom-code">' . $bottom_code . '</div>
        </div>
    </div>

    <script src="' . $jsbarcode_url . '"></script>

    <script>
        (function() {
            function renderBarcode(selector, value, heightPx) {
                if (!value) {
                    return;
                }

                try {
                    JsBarcode(selector, value, {
                        format: "CODE128",
                        lineColor: "#000",
                        background: "#fff",
                        width: 2,
                        height: heightPx,
                        displayValue: false,
                        margin: 0
                    });
                } catch (error) {
                    console.error("Barcode render error:", error);
                }
            }

            renderBarcode("#barcode-top", ' . $top_code_json . ', 38);
            renderBarcode("#barcode-middle", ' . $middle_code_json . ', 38);
            renderBarcode("#barcode-bottom", ' . $bottom_code_json . ', 49);
        })();
    </script>
</body>
</html>';
}

        private function get_order_object($post_or_order_object)
        {
            if ($post_or_order_object instanceof WC_Order) {
                return $post_or_order_object;
            }

            if (is_object($post_or_order_object) && isset($post_or_order_object->ID)) {
                return wc_get_order($post_or_order_object->ID);
            }

            if (is_numeric($post_or_order_object)) {
                return wc_get_order($post_or_order_object);
            }

            return false;
        }
    }

    add_action('plugins_loaded', function () {
        if (!class_exists('WooCommerce')) {
            return;
        }

        new WC_Yandex_Delivery_Label_Print();
    });
}