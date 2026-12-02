<?php
/*
Plugin Name: СДЭК ПВЗ — дополнение к Яндекс ПВЗ 2.9 
Description: Классическое оформление заказа, общий выбор ПВЗ и расчёт СДЭК. отдельная строка доставки
Version: 1.2.5
Author: Dmitriy Ryndin
Author URI: https://t.me/DmitriyRyndin
Requires PHP: 7.4
*/
namespace ClubCdek;
defined('ABSPATH') || exit();

/** 01. Настройки и таблица пунктов выдачи */
const OPT = 'club_cdek_settings';
const METHOD = 'club_cdek_pvz';

function cfg()
{
    $settings = get_option(OPT, []);
    unset($settings['tariff']);
    return $settings + [
        'account' => '',
        'secret' => '',
        'origin' => '',
        'l' => 30,
        'w' => 20,
        'h' => 10,
        'tare' => 0,
    ];
}

function table()
{
    global $wpdb;
    return $wpdb->prefix . 'club_cdek_points';
}

function point($point_id)
{
    global $wpdb;
    return $point_id
        ? $wpdb->get_row(
            $wpdb->prepare('SELECT * FROM ' . table() . ' WHERE id=%s', $point_id),
            ARRAY_A,
        )
        : null;
}
register_activation_hook(__FILE__, function () {
    global $wpdb;
    $t = table();
    $c = $wpdb->get_charset_collate();
    require_once ABSPATH . 'wp-admin/includes/upgrade.php';
    dbDelta("CREATE TABLE $t (
 id varchar(64) NOT NULL,
 title varchar(255) NOT NULL,
 address text NOT NULL,
 city varchar(180) NOT NULL,
 city_code bigint NOT NULL,
 latitude decimal(10,6) NOT NULL,
 longitude decimal(10,6) NOT NULL,
 work_hours text NOT NULL,
 PRIMARY KEY  (id),
 KEY city (city)
) ENGINE=InnoDB $c;");
    if (!wp_next_scheduled('club_cdek_daily')) {
        wp_schedule_event(time() + 600, 'daily', 'club_cdek_daily');
    }
});
register_deactivation_hook(__FILE__, function () {
    wp_clear_scheduled_hook('club_cdek_daily');
});

function fail($msg)
{
    throw new \RuntimeException($msg);
}

function diag($event, $data = [])
{
    if (function_exists('wc_get_logger')) {
        wc_get_logger()->info($event . ' ' . wp_json_encode($data, JSON_UNESCAPED_UNICODE), [
            'source' => 'club-cdek',
        ]);
    }
}

/** 02. API СДЭК: запросы, токен и повторная авторизация */

function request($path, $args)
{
    $response = wp_remote_request(
        'https://api.cdek.ru/v2/' . $path,
        $args + ['timeout' => 25, 'redirection' => 0],
    );
    if (is_wp_error($response)) {
        fail('СДЭК: ошибка соединения.');
    }
    return $response;
}

function token()
{
    if ($cached_token = get_transient('club_cdek_token')) {
        return $cached_token;
    }
    $settings = cfg();
    if (!$settings['account'] || !$settings['secret']) {
        fail('Укажите ключи СДЭК.');
    }
    $response = request('oauth/token', [
        'method' => 'POST',
        'body' => [
            'grant_type' => 'client_credentials',
            'client_id' => $settings['account'],
            'client_secret' => $settings['secret'],
        ],
    ]);
    $payload = json_decode(wp_remote_retrieve_body($response), true);
    if (empty($payload['access_token'])) {
        fail(
            'Авторизация СДЭК не удалась (HTTP ' . wp_remote_retrieve_response_code($response) . ').',
        );
    }
    set_transient(
        'club_cdek_token',
        $payload['access_token'],
        max(1, (int) ($payload['expires_in'] ?? 3600) - 60),
    );
    return $payload['access_token'];
}

function api($path, $body = null)
{
    for ($attempt = 0; $attempt < 2; $attempt++) {
        $options = [
            'method' => $body === null ? 'GET' : 'POST',
            'headers' => [
                'Authorization' => 'Bearer ' . token(),
                'Content-Type' => 'application/json',
            ],
        ];
        if ($body !== null) {
            $options['body'] = wp_json_encode($body);
        }
        $response = request($path, $options);
        $status_code = wp_remote_retrieve_response_code($response);
        if ($status_code != 401) {
            break;
        }
        delete_transient('club_cdek_token');
    }
    if ($path === 'calculator/tarifflist') {
        $parsed = json_decode(wp_remote_retrieve_body($response), true);
        diag('response', [
            'http' => $status_code,
            'fields' => is_array($parsed) ? array_keys($parsed) : [],
            'error_codes' => array_map(function ($v) {
                return substr(
                    preg_replace('/[^a-zA-Z0-9_.-]/', '', (string) ($v['code'] ?? '')),
                    0,
                    100,
                );
            }, (array) ($parsed['errors'] ?? [])),
        ]);
    }
    if ($status_code != 200) {
        fail('СДЭК: HTTP ' . $status_code . '. Проверьте настройки и доступность тарифа.');
    }
    $payload = json_decode(wp_remote_retrieve_body($response), true);
    if (!is_array($payload) || !empty($payload['errors'])) {
        fail('СДЭК не вернул результат.');
    }
    return $payload;
}

/** 03. Синхронизация справочника ПВЗ и постаматов */

function sync()
{
    global $wpdb;
    $live_table = table();
    $lock = 'cc_' . md5($live_table);
    if ((int) $wpdb->get_var($wpdb->prepare('SELECT GET_LOCK(%s,0)', $lock)) !== 1) {
        fail('Синхронизация уже выполняется.');
    }
    $staging_table = $live_table . '_stage';
    $backup_table = $live_table . '_old';
    $sql = function ($q) use ($wpdb) {
        if ($wpdb->query($q) === false) {
            fail('Ошибка базы при обновлении справочника.');
        }
    };
    try {
        $sql("DROP TABLE IF EXISTS $staging_table");
        $sql("CREATE TABLE $staging_table LIKE $live_table");
        if (!$wpdb->get_var("SHOW COLUMNS FROM $staging_table LIKE 'kind'")) {
            $sql(
                "ALTER TABLE $staging_table ADD kind varchar(16) NOT NULL DEFAULT 'PVZ', ADD KEY kind_city (kind,city)",
            );
        }
        if (!$wpdb->get_var("SHOW COLUMNS FROM $staging_table LIKE 'parcel_limits'")) {
            $sql("ALTER TABLE $staging_table ADD parcel_limits text NULL");
        }
        $imported_count = 0;
        foreach (['PVZ', 'POSTAMAT'] as $requested) {
            $previous_signature = '';
            for ($page = 0; $page < 500; $page++) {
                $rows = api(
                    'deliverypoints?type=' .
                        $requested .
                        '&country_code=RU&is_handout=true&size=500&page=' .
                        $page,
                );
                if (!$rows) {
                    break;
                }
                if (!isset($rows[0]['code'])) {
                    fail('Неожиданный формат списка ПВЗ.');
                }
                $page_signature = md5(serialize(array_column($rows, 'code')));
                if ($page && $page_signature === $previous_signature) {
                    fail('API повторил страницу ПВЗ.');
                }
                $previous_signature = $page_signature;
                $values = [];
                $args = [];
                foreach ($rows as $point_data) {
                    $kind = strtoupper(trim($point_data['type'] ?? $requested));
                    if (!in_array($kind, ['PVZ', 'POSTAMAT'], true)) {
                        continue;
                    }
                    $location = $point_data['location'] ?? [];
                    if (
                        empty($location['city_code']) ||
                        empty($location['latitude']) ||
                        empty($location['longitude']) ||
                        empty($location['address']) ||
                        empty($point_data['code'])
                    ) {
                        continue;
                    }
                    $values[] = '(%s,%s,%s,%s,%d,%f,%f,%s,%s,%s)';
                    array_push(
                        $args,
                        $point_data['code'],
                        $point_data['name'] ?? $point_data['code'],
                        $location['address_full'] ?? $location['address'],
                        $location['city'] ?? '',
                        (int) $location['city_code'],
                        $location['latitude'],
                        $location['longitude'],
                        $point_data['work_time'] ?? '',
                        $kind,
                        wp_json_encode([
                            'min' => $point_data['weight_min'] ?? null,
                            'max' => $point_data['weight_max'] ?? null,
                            'cells' => $point_data['dimensions'] ?? [],
                        ]),
                    );
                }
                if ($values) {
                    $sql(
                        $wpdb->prepare(
                            "REPLACE INTO $staging_table (id,title,address,city,city_code,latitude,longitude,work_hours,kind,parcel_limits) VALUES " .
                                implode(',', $values),
                            $args,
                        ),
                    );
                    $imported_count += count($values);
                }
                if (count($rows) < 500) {
                    break;
                }
            }
            if ($page >= 500) {
                fail('Не завершена выгрузка.');
            }
            if ($requested === 'PVZ' && !$imported_count) {
                fail('Пустой список ПВЗ.');
            }
        }
        if (!$imported_count) {
            fail('Неполная или пустая выгрузка.');
        }
        $sql("DROP TABLE IF EXISTS $backup_table");
        $sql("RENAME TABLE $live_table TO $backup_table, $staging_table TO $live_table");
        $sql("DROP TABLE $backup_table");
        update_option('club_cdek_last', current_time('mysql'));
        update_option('club_cdek_error', '');
    } finally {
        $wpdb->get_var($wpdb->prepare('SELECT RELEASE_LOCK(%s)', $lock));
    }
}
add_action('club_cdek_daily', function () {
    try {
        sync();
    } catch (\Throwable $e) {
        update_option('club_cdek_error', $e->getMessage());
    }
});

/** 04. Админка WordPress: настройки и ручное обновление */
add_action('admin_menu', function () {
    add_options_page(
        'СДЭК ПВЗ',
        'СДЭК ПВЗ',
        'manage_options',
        'club-cdek',
        __NAMESPACE__ . '\\admin',
    );
});

function admin()
{
    global $wpdb;
    if (!current_user_can('manage_options')) {
        return;
    }
    $settings = cfg();
    $message = '';
    if (isset($_POST['cc_action'])) {
        check_admin_referer('cc_settings');
        try {
            $action = sanitize_key($_POST['cc_action']);
            if ($action === 'save') {
                foreach ($settings as $key => $v) {
                    $input_value = sanitize_text_field(wp_unslash($_POST[$key] ?? ''));
                    if ($key === 'secret' && $input_value === '') {
                        continue;
                    }
                    $settings[$key] = is_int($v) ? absint($input_value) : $input_value;
                }
                if (min($settings['l'], $settings['w'], $settings['h']) < 1) {
                    fail('Размеры коробки должны быть положительными.');
                }
                update_option(OPT, $settings, false);
                delete_transient('club_cdek_token');
                $message = 'Настройки сохранены.';
            } elseif ($action === 'test') {
                token();
                $message = 'Токен получен.';
            } elseif ($action === 'sync') {
                sync();
                $message = 'Справочник обновлён.';
            }
        } catch (\Throwable $e) {
            $message = $e->getMessage();
        }
    }
    echo '<div class="wrap"><h1>СДЭК — пункты выдачи</h1><p>' .
        esc_html($message) .
        '</p><form method="post">';
    wp_nonce_field('cc_settings');
    foreach (
        [
            'account' => 'Account / Client ID',
            'secret' => 'Client secret (пусто — оставить прежний)',
            'origin' => 'Код ПВЗ отправления, например MSK123',
            'l' => 'Для старых заявок: длина коробки, см',
            'w' => 'Для старых заявок: ширина коробки, см',
            'h' => 'Для старых заявок: высота коробки, см',
            'tare' => 'Для старых заявок: вес пустой коробки, г',
        ]
        as $key => $label
    ) {
        printf(
            '<p><label>%s<br><input class="regular-text" type="%s" name="%s" value="%s" autocomplete="off"></label></p>',
            esc_html($label),
            $key === 'secret' ? 'password' : (is_int($settings[$key]) ? 'number' : 'text'),
            esc_attr($key),
            esc_attr($key === 'secret' ? '' : $settings[$key]),
        );
    }
    echo '<p>Одна стандартная коробка на заказ. Вес товаров берётся из WooCommerce. Сначала сохраните настройки.</p>';
    foreach (
        [
            'save' => 'Сохранить',
            'test' => 'Проверить ключи',
            'sync' => 'Синхронизировать ПВЗ РФ',
        ]
        as $key => $label
    ) {
        echo '<button class="button" name="cc_action" value="' .
            $key .
            '">' .
            $label .
            '</button> ';
    }
    echo '</form><p>ПВЗ: ' .
        (int) $wpdb->get_var('SELECT COUNT(*) FROM ' . table()) .
        ' · Обновлено: ' .
        esc_html(get_option('club_cdek_last', '—')) .
        '</p><p>' .
        esc_html(get_option('club_cdek_error', '')) .
        '</p></div>';
}

/** 05. AJAX: список городов и поиск точек выдачи */

function ajax()
{
    global $wpdb;
    $points_table = table();
    $city = sanitize_text_field(wp_unslash($_POST['city'] ?? ''));
    $term = substr(sanitize_text_field(wp_unslash($_POST['term'] ?? '')), 0, 160);
    $kind = ($_POST['kind'] ?? '') === 'locker' ? 'POSTAMAT' : 'PVZ';
    $typed = $wpdb->get_var("SHOW COLUMNS FROM $points_table LIKE 'kind'");
    if (!$typed && $kind === 'POSTAMAT') {
        wp_send_json([]);
    }
    $cond = $typed ? "kind='$kind'" : '1=1';
    $op = sanitize_key($_POST['op'] ?? '');
    if ($op === 'cities') {
        wp_send_json(
            $wpdb->get_col(
                "SELECT city FROM $points_table WHERE $cond GROUP BY city ORDER BY COUNT(*) DESC",
            ),
        );
    }
    if ($op === 'city' && $city !== '') {
        wp_send_json(
            $wpdb->get_results(
                $wpdb->prepare(
                    "SELECT * FROM $points_table WHERE $cond AND city=%s ORDER BY title",
                    $city,
                ),
                ARRAY_A,
            ),
        );
    }
    if ($op === 'search' && mb_strlen($term) >= 2) {
        $conditions = [];
        $parameters = [];
        foreach (array_slice(preg_split('/\s+/u', trim($term)), 0, 6) as $word) {
            $conditions[] = '(address LIKE %s OR id LIKE %s OR title LIKE %s)';
            $like = '%' . $wpdb->esc_like($word) . '%';
            array_push($parameters, $like, $like, $like);
        }
        wp_send_json(
            $wpdb->get_results(
                $wpdb->prepare(
                    "SELECT * FROM $points_table WHERE $cond AND " .
                        implode(' AND ', $conditions) .
                        ' ORDER BY city,title LIMIT 50',
                    $parameters,
                ),
                ARRAY_A,
            ),
        );
    }
    wp_send_json([]);
}
add_action('wp_ajax_cc_points', __NAMESPACE__ . '\\ajax');
add_action('wp_ajax_nopriv_cc_points', __NAMESPACE__ . '\\ajax');

/** 06. Оформление заказа: выбор клиента и сессия WooCommerce */

function fld($fields, $key)
{
    return isset($fields[$key]) && is_scalar($fields[$key]) ? sanitize_text_field($fields[$key]) : '';
}

function state()
{
    return WC()->session ? WC()->session->get('cc_state', []) : [];
}

function remember($fields)
{
    if (!WC()->session) {
        return;
    }
    $club =
        function_exists('yandex_delivery_has_club_coupon') &&
        WC()->cart &&
        yandex_delivery_has_club_coupon(WC()->cart);
    $pickup =
        $club &&
        (fld($fields, 'club_delivery_method') ?:
            WC()->session->get('club_delivery_method', 'pickup')) === 'pickup';
    $provider = fld($fields, 'cc_provider') === 'cdek' ? 'cdek' : 'yandex';
    WC()->session->set('cc_state', [
        'pickup' => $pickup,
        'provider' => $provider,
        'tariff' => absint(fld($fields, 'cc_tariff')),
        'mode' => in_array(fld($fields, 'cc_mode'), ['door', 'locker'], true)
            ? fld($fields, 'cc_mode')
            : 'office',
        'city_code' => absint(fld($fields, 'cc_city_code')),
        'city_sig' => fld($fields, 'cc_city_sig'),
        'city' => fld($fields, 'cc_city'),
        'street' => fld($fields, 'cc_street'),
        'id' => !$pickup && $provider === 'cdek' ? fld($fields, 'cc_id') : '',
    ]);
}
add_action(
    'woocommerce_checkout_update_order_review',
    function ($raw) {
        parse_str($raw, $a);
        remember($a);
    },
    5,
);
add_filter(
    'woocommerce_checkout_posted_data',
    function ($data) {
        remember(wp_unslash($_POST));
        return $data;
    },
    2,
);

/** 07. Посылка, ограничения пункта выдачи и расчёт тарифа */

function parcel($rows)
{
    $length = $width = $height = 0;
    $grams = 0.0;
    foreach ($rows as $row) {
        $product = $row['data'] ?? null;
        $quantity = (int) ($row['quantity'] ?? 0);
        if (!($product instanceof \WC_Product) || !$product->needs_shipping() || $quantity <= 0) {
            continue;
        }
        $sides = array_map(
            static function ($v) {
                return (float) wc_get_dimension((float) $v, 'cm');
            },
            [$product->get_length(), $product->get_width(), $product->get_height()],
        );
        if (min($sides) <= 0) {
            $sides = [10, 10, 10];
        } else {
            $sides = array_map(static function ($v) {
                return max(1, (int) round($v));
            }, $sides);
            rsort($sides, SORT_NUMERIC);
        }
        $length = max($length, $sides[0]);
        $width = max($width, $sides[1]);
        $height += $sides[2] * $quantity;
        if ((float) $product->get_weight() > 0) {
            $grams += wc_get_weight((float) $product->get_weight(), 'g') * $quantity;
        }
    }
    if (!$height) {
        fail('Нет товаров для отправки СДЭК.');
    }
    return [
        'weight' => max(100, (int) round($grams)),
        'length' => $length,
        'width' => $width,
        'height' => $height,
    ];
}

function check_point_limits($point, $box)
{
    $limits = json_decode((string) ($point['parcel_limits'] ?? ''), true);
    if (!is_array($limits)) {
        return;
    }
    $weight_kg = $box['weight'] / 1000;
    if (
        (!empty($limits['max']) && $weight_kg > $limits['max']) ||
        (!empty($limits['min']) && $weight_kg <= $limits['min'])
    ) {
        fail('Этот пункт СДЭК не принимает посылку такого веса. Выберите другой пункт.');
    }
    $dims = [$box['length'], $box['width'], $box['height']];
    sort($dims, SORT_NUMERIC);
    $known = false;
    foreach ($limits['cells'] ?? [] as $cell) {
        $s = [$cell['depth'] ?? 0, $cell['height'] ?? 0, $cell['width'] ?? 0];
        if (min($s) <= 0) {
            continue;
        }
        $known = true;
        sort($s, SORT_NUMERIC);
        if ($dims[0] <= $s[0] && $dims[1] <= $s[1] && $dims[2] <= $s[2]) {
            return;
        }
    }
    if ($known) {
        fail('Посылка не помещается в ячейку этого постамата. Выберите другой пункт.');
    }
}

function quote($pack, $dest)
{
    $settings = cfg();
    $orig = point($settings['origin']);
    if (!$orig) {
        fail('ПВЗ отправления не найден в справочнике.');
    }
    if (get_woocommerce_currency() !== 'RUB') {
        fail('Для тарифа требуется валюта магазина RUB.');
    }
    $box = parcel($pack['contents']);
    $selection = state();
    $door = $selection['mode'] === 'door';
    if (!$door) {
        check_point_limits($dest, $box);
    }
    $body = [
        'type' => 1,
        'currency' => 1,
        'from_location' => ['code' => (int) $orig['city_code'], 'address' => $orig['address']],
        'to_location' => ['code' => (int) ($door ? $selection['city_code'] : $dest['city_code'])],
        'packages' => [$box],
    ];
    if (!$body['to_location']['code']) {
        fail('Не определён код города СДЭК.');
    }
    $key = 'cc_list123_' . md5(serialize([$settings['account'], $settings['origin'], $selection['mode'], $body]));
    $list = get_transient($key);
    diag('route', [
        'city' => $body['to_location']['code'],
        'mode' => $selection['mode'],
        'parcel' => $box,
        'cache' => $list === false ? 'miss' : 'hit',
    ]);
    if ($list === false) {
        $j = api('calculator/tarifflist', $body);
        $list = $j['tariff_codes'] ?? [];
        if ($list) {
            set_transient($key, $list, 300);
        }
    }
    $mode = ['office' => 4, 'locker' => 7, 'door' => 3][$selection['mode']];
    $rates = [];
    foreach ($list as $tariff) {
        if (
            (int) ($tariff['delivery_mode'] ?? 0) !== $mode ||
            empty($tariff['tariff_code']) ||
            !is_numeric($tariff['delivery_sum'] ?? null) ||
            $tariff['delivery_sum'] <= 0
        ) {
            continue;
        }
        $label = sanitize_text_field($tariff['tariff_name'] ?? 'СДЭК');
        foreach (
            [
                ['calendar_min', 'calendar_max', 'календ. дн.'],
                ['period_min', 'period_max', 'раб. дн.'],
            ]
            as [$minimum_key, $maximum_key, $unit]
        ) {
            if (isset($tariff[$minimum_key], $tariff[$maximum_key])) {
                $minimum = (int) $tariff[$minimum_key];
                $maximum = (int) $tariff[$maximum_key];
                $label .= ' · ' . $minimum . ($minimum !== $maximum ? '–' . $maximum : '') . ' ' . $unit;
                break;
            }
        }
        $rates[(int) $tariff['tariff_code']] = [
            'label' => $label,
            'cost' => (float) $tariff['delivery_sum'],
        ];
    }
    diag('tariffs', [
        'received' => count($list),
        'modes' => array_count_values(
            array_map('intval', array_column($list, 'delivery_mode')),
        ),
        'accepted' => count($rates),
    ]);
    uasort($rates, function ($minimum_key, $maximum_key) {
        return $minimum_key['cost'] <=> $maximum_key['cost'];
    });
    if (!$rates) {
        fail('Для этих параметров СДЭК не предложил тарифов.');
    }
    return $rates;
}

function physical()
{
    if (!function_exists('WC') || !WC()->cart) {
        return false;
    }
    foreach (WC()->cart->get_cart() as $i) {
        if (!$i['data']->is_virtual()) {
            return true;
        }
    }
    return false;
}

function context()
{
    return function_exists('is_checkout') &&
        (is_checkout() ||
            in_array(
                sanitize_key($_GET['wc-ajax'] ?? ''),
                ['checkout', 'update_order_review'],
                true,
            )) &&
        !is_order_received_page() &&
        !is_wc_endpoint_url('order-pay');
}
// This store fulfils classic checkout orders itself. Do not request zone rates.
add_filter(
    'woocommerce_cart_needs_shipping',
    function ($v) {
        return context() && physical() && class_exists('YandexDeliveryCheckoutIntegration')
            ? false
            : $v;
    },
    999,
);

function active_cc()
{
    $s = state();
    return empty($s['pickup']) && ($s['provider'] ?? '') === 'cdek' && physical();
}

function options_now()
{
    if (!active_cc()) {
        return [];
    }
    $s = state();
    $p = null;
    if ($s['mode'] === 'door') {
        if (
            empty($s['city_code']) ||
            !hash_equals(city_sig($s['city_code'], $s['city']), $s['city_sig'] ?? '')
        ) {
            fail('Выберите город из подсказок.');
        }
    } else {
        $p = point($s['id']);
        if (!$p || ($p['kind'] ?? 'PVZ') !== ($s['mode'] === 'locker' ? 'POSTAMAT' : 'PVZ')) {
            fail('Выберите пункт СДЭК.');
        }
    }
    return quote(['contents' => WC()->cart->get_cart()], $p);
}

/** 08. Стоимость доставки в корзине: правила версии 1.2.5 */
const Y_FEE = 'Доставка (заказ менее 1000 ₽)';

function y_goods($cart)
{
    $fees = 0;
    foreach ($cart->get_fees() as $f) {
        if (in_array($f->name ?? '', [Y_FEE, 'Доставка СДЭК'], true)) {
            continue;
        }
        $fees += (float) $f->amount;
    }
    return max(
        0,
        round(min($cart->get_cart_contents_total(), $cart->get_subtotal() + $fees), 2),
    );
}

function y_caption()
{
    $cart = WC()->cart;
    $goods = y_goods($cart);

    $yandex_charge = '';
    $cdek_charge = '';
    $cdek_label = fee_label(0); // В версии 1.2.5 возвращает «Доставка СДЭК».

    foreach ($cart->get_fees() as $fee) {
        $name = $fee->name ?? '';

        if ($name !== Y_FEE && $name !== $cdek_label) {
            continue;
        }

        $amount = html_entity_decode(
            wp_strip_all_tags(wc_price($fee->amount)),
            ENT_QUOTES,
            'UTF-8'
        );

        if ($name === Y_FEE) {
            $yandex_charge = $amount;
        } else {
            $cdek_charge = $amount;
        }
    }

    return '<small id="cc-y-caption"' .
        ' data-fee="' . esc_attr($yandex_charge) . '"' .
        ' data-label="' . esc_attr(Y_FEE) . '"' .
        ' data-cdek-fee="' . esc_attr($cdek_charge) . '"' .
        ' data-cdek-label="' . esc_attr($cdek_label) . '">' .
        'Бесплатно' .
        ($goods > 0 && $goods < 1000 ? '<br><em>при заказе от 1 000 ₽</em>' : '') .
        '</small>';
}

function fee_label($code)
{
    return 'Доставка СДЭК';
}
add_action(
    'woocommerce_cart_calculate_fees',
    function ($cart) {
        if (!context() || !active_cc()) {
            return;
        }
        try {
            $choices = options_now();
            $code = state()['tariff'];
            if (isset($choices[$code])) {
                $cart->add_fee(fee_label($code), $choices[$code]['cost'], false);
            }
        } catch (\Throwable $e) {
            /* displayed by tariff fragment */
        }
    },
    10000,
);
// Remove only the two known delivery fees; do not touch wallet/coupon fees.
add_action(
    'wp_loaded',
    function () {
        global $wp_filter;
        $tag = 'woocommerce_cart_calculate_fees';
        $hook = $wp_filter[$tag] ?? null;
        if (!$hook) {
            return;
        }
        foreach ($hook->callbacks[999] ?? [] as $entry) {
            $fn = $entry['function'];
            if (
                !is_array($fn) ||
                !($fn[0] instanceof \Yandex_PVZ_Fixed_Delivery_Fee) ||
                $fn[1] !== 'add_fixed_fee'
            ) {
                continue;
            }
            remove_action($tag, 'yandex_delivery_add_delivery_fee', 9999);
            remove_action($tag, $fn, 999);
            add_action(
                $tag,
                function ($cart) use ($fn) {
                    if (context()) {
                        $s = state();
                        if (!empty($s['pickup']) || ($s['provider'] ?? 'yandex') === 'cdek') {
                            return;
                        }
                    }
                    call_user_func($fn, $cart);
                },
                999,
            );
            return;
        }
        // Without the separate fixed-fee plugin, use the same v6 formula.
        remove_action($tag, 'yandex_delivery_add_delivery_fee', 9999);
        add_action(
            $tag,
            function ($cart) {
                if (!$cart || !physical()) {
                    return;
                }
                $s = state();
                if (context() && (!empty($s['pickup']) || ($s['provider'] ?? '') === 'cdek')) {
                    return;
                }
                if (
                    function_exists('yandex_delivery_has_club_coupon') &&
                    yandex_delivery_has_club_coupon($cart) &&
                    WC()->session &&
                    WC()->session->get('club_delivery_method', 'pickup') === 'pickup'
                ) {
                    return;
                }
                $sum = y_goods($cart);
                if ($sum > 0 && $sum < 1000) {
                    $cart->add_fee('Доставка (заказ менее 1000 ₽)', 350, false);
                }
            },
            999,
        );
    },
    20,
);

/** 09. Выбор тарифа, проверка заказа и сохранение адреса */

function panel()
{
    ob_start();
    echo '<div id="cc-tariffs" aria-live="polite">';
    if (active_cc()) {
        try {
            $list = options_now();
            echo '<strong>Тариф СДЭК</strong><div class="cc-rate-list">';
            foreach ($list as $code => $rate) {
                printf(
                    '<label><input type="radio" name="cc_tariff" value="%d" %s><span class="cc-rate-body"><span class="cc-rate-name">%s</span><small>%s</small><b>%s</b></span></label>',
                    $code,
                    checked(state()['tariff'], $code, false),
                    esc_html(explode(' · ', $rate['label'], 2)[0]),
                    esc_html(explode(' · ', $rate['label'], 2)[1] ?? ''),
                    esc_html(
                        html_entity_decode(
                            wp_strip_all_tags(wc_price($rate['cost'])),
                            ENT_QUOTES,
                            'UTF-8',
                        ),
                    ),
                );
            }
            echo '</div>';
        } catch (\Throwable $e) {
            echo '<p>' . esc_html($e->getMessage()) . '</p>';
        }
    }
    echo '</div>';
    return ob_get_clean();
}
add_filter('woocommerce_update_order_review_fragments', function ($f) {
    $f['#cc-y-caption'] = y_caption();
    $f['#cc-tariffs'] = panel();
    return $f;
});
add_action(
    'woocommerce_after_checkout_validation',
    function ($data, $errors) {
        if (!physical()) {
            return;
        }
        $s = state();
        if (!empty($s['pickup'])) {
            return;
        }
        if (!active_cc()) {
            global $wpdb;
            $id = fld(wp_unslash($_POST), 'yandex_pvz_id');
            if (
                !$id ||
                !$wpdb->get_var(
                    $wpdb->prepare(
                        'SELECT id FROM ' . $wpdb->prefix . 'yandex_delivery_pvz WHERE id=%s',
                        $id,
                    ),
                )
            ) {
                $errors->add('cc_y', 'Выберите ПВЗ Яндекса.');
            }
            return;
        }
        try {
            if ($s['mode'] === 'door' && !trim($s['street'])) {
                fail('Укажите улицу, дом и квартиру, если она есть.');
            }
            $rates = options_now();
            $code = $s['tariff'];
            if (!isset($rates[$code])) {
                fail('Выберите доступный тариф СДЭК.');
            }
            $ok = false;
            foreach (WC()->cart->get_fees() as $f) {
                if (
                    $f->name === fee_label($code) &&
                    abs($f->amount - $rates[$code]['cost']) < 0.005
                ) {
                    $ok = true;
                }
            }
            if (!$ok) {
                fail('Стоимость изменилась. Обновите расчёт перед оплатой.');
            }
        } catch (\Throwable $e) {
            $errors->add('cc_fee', $e->getMessage());
        }
    },
    20,
    2,
);
add_action(
    'woocommerce_checkout_create_order',
    function ($o) {
        if (!active_cc()) {
            return;
        }
        $s = state();
        $p =
            $s['mode'] === 'door'
                ? ['city' => $s['city'], 'address' => $s['street'], 'id' => '']
                : point($s['id']);
        $o->update_meta_data('_cc_parcel_v1', parcel(WC()->cart->get_cart()));
        $o->set_shipping_country('RU');
        $o->set_shipping_city($p['city']);
        $o->set_shipping_address_1($p['address']);
        $o->set_shipping_first_name($o->get_billing_first_name());
        $o->set_shipping_last_name($o->get_billing_last_name());
        if ($s['mode'] === 'door') {
            $o->set_shipping_postcode('');
            $o->update_meta_data('_cc_city_code', $s['city_code']);
        }
        foreach (
            [
                'mode' => $s['mode'],
                'origin' => cfg()['origin'],
                'tariff' => $s['tariff'],
                'point' => $p['id'],
                'address' => $p['address'],
            ]
            as $k => $v
        ) {
            $o->update_meta_data('_cc_' . $k, $v);
        }
    },
    20,
);
add_action('wp_head', function () {
    if (context()) {
        echo '<style>body.cc-door #billing_city_field,body.cc-door #yandex-pvz-block-wrapper{display:none!important}#cc-tariffs:not(:empty){margin-top:1em}</style>';
    }
});
add_action('woocommerce_admin_order_data_after_shipping_address', function ($o) {
    if ($o->get_meta('_cc_mode') || $o->get_meta('_cc_point')) {
        echo '<p><b>СДЭК:</b> ' .
            esc_html(
                $o->get_meta('_cc_origin') .
                    ' → ' .
                    ($o->get_meta('_cc_point') ?: 'курьер') .
                    ' · тариф ' .
                    $o->get_meta('_cc_tariff'),
            ) .
            '</p>';
    }
});
add_filter(
    'woocommerce_email_order_meta_fields',
    function ($f, $admin, $o) {
        if ($id = $o->get_meta('_cc_point')) {
            $f['cc_point'] = [
                'label' => 'ПВЗ СДЭК',
                'value' => $id . ' — ' . $o->get_meta('_cc_address'),
            ];
        }
        return $f;
    },
    10,
    3,
);
add_action(
    'woocommerce_after_checkout_billing_form',
    function () {
        if (!physical()) {
            return;
        }
        render_delivery_switch();
    },
    12,
);

/** 10. Подключение к карте Яндекс ПВЗ 2.9 и загрузка стилей */
// Адаптер строго для inline-скрипта из Яндекс ПВЗ 2.9. Не создаёт вторую карту.
add_action(
    'wp_enqueue_scripts',
    function () {
        if (!is_checkout() || is_order_received_page() || !WC()->cart || !physical()) {
            return;
        }
        $scripts = wp_scripts();
        $h = 'yandex-pvz-script';
        $after = $scripts->get_data($h, 'after');
        if (!is_array($after)) {
            return;
        }
        foreach ($after as &$js) {
            if (strpos($js, 'function buildPlacemarkFromPvz') === false) {
                continue;
            }
            $adapter = map_adapter_js();
            $js = preg_replace(
                '~\byandexClusterer\s*\.\s*add\s*\(~',
                '(ccClusterStyle(), yandexClusterer).add(',
                $js,
            );
            $js = str_replace('var currentCity =', $adapter . "\n    var currentCity =", $js);
            $js = str_replace(
                'if (!pvz) return null;',
                'if (!pvz) return null; if(ccMode())return ccMarker(pvz);',
                $js,
            );
            $js = str_replace(
                'function renderResults(term) {',
                'function renderResults(term) { var generation=++ccSearch;',
                $js,
            );
            $js = str_replace(
                'var pvzItems = rows.map',
                'if(generation!==ccSearch)return; var pvzItems = rows.map',
                $js,
            );
            $js = str_replace(
                'renderPlacemarksFromList(pvzList || []);',
                'if(this.ccEpoch!==undefined && this.ccEpoch!==ccEpoch)return; renderPlacemarksFromList(pvzList || []);',
                $js,
            );
            $js = str_replace(
                'var pvz = item.pvz;',
                'var pvz = item.pvz; if(ccMode()){ccSelect(pvz); $results.removeClass("open");return;}',
                $js,
            );
            $js = str_replace(
                'function loadPVZ(city) {',
                'function loadPVZ(city) { ++ccEpoch;',
                $js,
            );
            $js = str_replace("type: 'POST',", "ccEpoch: ccEpoch, type: 'POST',", $js);
            $js = str_replace(
                'if (city && normalizeCity(city)',
                'if (city && normalizeCity(city)',
                $js,
            );
        }
        $scripts->add_data($h, 'after', $after);
    },
    99,
);

add_action('wp_enqueue_scripts', function () {
    if (is_checkout()) {
        wp_register_style('cc-controls', false, [], '1.2.5');
        wp_enqueue_style('cc-controls');
        wp_add_inline_style('cc-controls', checkout_css());
    }
});

add_action('wp_enqueue_scripts', function () {
    if (is_checkout() && !is_order_received_page()) {
        wp_register_script('cc-review-fee', false, ['jquery'], '1.2.5', true);
        wp_enqueue_script('cc-review-fee');
        wp_add_inline_script('cc-review-fee', review_fee_js());
    }
});

/**
 * При переносе корзины в заказ помечаем только два известных сбора доставки.
 * Баллы, скидки и прочие сборы не помечаем.
 */
add_action(
    'woocommerce_checkout_create_order_fee_item',
    function ($item, $fee_key, $cart_fee, $order) {
        $name = (string) ($cart_fee->name ?? '');

        if ($name === Y_FEE) {
            $item->set_name('Доставка');
            $item->add_meta_data('_cc_delivery_provider', 'yandex', true);
        } elseif ($name === fee_label(0)) {
            $item->add_meta_data('_cc_delivery_provider', 'cdek', true);
        }
    },
    20,
    4
);

/**
 * Классическое оформление WooCommerce.
 * Заказ и его позиции уже получили ID, но оплата ещё не запущена.
 * Заменяем сбор доставки на штатную строку shipping той же стоимости.
 */
add_action(
    'woocommerce_checkout_order_created',
    function ($order) {
        $providers = [
            'yandex' => [
                'title' => 'Доставка Яндекс',
                'method_id' => 'club_yandex_delivery',
            ],
            'cdek' => [
                'title' => 'Доставка СДЭК',
                'method_id' => METHOD,
            ],
        ];

        $changed = false;

        foreach ($order->get_items('fee') as $fee_id => $fee) {
            $provider = (string) $fee->get_meta('_cc_delivery_provider');

            if (!isset($providers[$provider])) {
                continue;
            }

            // В версии 1.2.5 это положительные сборы без налога.
            // Не преобразуем строку, если другой плагин изменил эти условия.
            if ((float) $fee->get_total() <= 0 || (float) $fee->get_total_tax() !== 0.0) {
                continue;
            }

            $shipping = new \WC_Order_Item_Shipping();
            $shipping->set_method_title($providers[$provider]['title']);
            $shipping->set_method_id($providers[$provider]['method_id']);
            $shipping->set_total($fee->get_total());

            $order->add_item($shipping);
            $order->remove_item($fee_id);
            $changed = true;
        }

        if (!$changed) {
            return;
        }

        // Обновляем поле «Стоимость доставки» по строкам shipping.
        // Общий итог уже включал эту сумму в корзине — второй раз не прибавляем.
        $order->calculate_shipping();
        $order->save();
    },
    20
);

/** 11. Подсказки городов для курьерской доставки */
// Подпись связывает код с названием из ответа СДЭК, включая регион.

function city_sig($code, $label)
{
    return hash_hmac('sha256', $code . '|' . $label, wp_salt('auth'));
}

function door_cities()
{
    check_ajax_referer('cc_door_city', 'nonce');
    $query = sanitize_text_field(wp_unslash($_POST['q'] ?? ''));
    if (mb_strlen($query) < 2 || mb_strlen($query) > 80) {
        wp_send_json([]);
    }
    $cache_key = 'cc_sug_' . md5(mb_strtolower($query));
    $out = get_transient($cache_key);
    if ($out === false) {
        try {
            $rows = api('location/suggest/cities?country_code=RU&name=' . rawurlencode($query));
            $out = [];
            foreach (array_slice($rows, 0, 12) as $city) {
                $code = absint($city['code'] ?? 0);
                $label = sanitize_text_field($city['full_name'] ?? ($city['city'] ?? ''));
                if (!$code || !$label || ($city['country_code'] ?? 'RU') !== 'RU') {
                    continue;
                }
                $out[] = ['code' => $code, 'label' => $label, 'sig' => city_sig($code, $label)];
            }
            set_transient($cache_key, $out, HOUR_IN_SECONDS);
        } catch (\Throwable $e) {
            wp_send_json_error(null, 503);
        }
    }
    wp_send_json($out);
}
add_action('wp_ajax_cc_door_cities', __NAMESPACE__ . '\\door_cities');
add_action('wp_ajax_nopriv_cc_door_cities', __NAMESPACE__ . '\\door_cities');

/** 12. Разметка переключателя доставки на странице оформления. */

function render_delivery_switch()
{
    ?>
<section id="cc-switch">
    <strong>Служба доставки</strong>
    <div class="cc-brands" role="group" aria-label="Служба доставки">
        <label class="cc-brand cc-ya"
            ><input type="radio" name="cc_provider" value="yandex" checked /><span
                class="cc-logo"
                ><img src="<?= esc_url(plugins_url('assets/yandex.svg', __FILE__)) ?>" alt="Яндекс Доставка" /></span
            ><?= y_caption() ?></label
        ><label class="cc-brand cc-cd"
            ><input type="radio" name="cc_provider" value="cdek" /><span class="cc-logo"
                ><img src="<?= esc_url(plugins_url('assets/cdek.jpg', __FILE__)) ?>" alt="СДЭК" /></span
            ><small>Быстро</small></label
        >
    </div>
    <div id="cc-extra" hidden>
        <strong>Куда доставить</strong>
        <div class="cc-segments" role="group" aria-label="Куда доставить">
            <label
                ><input type="radio" name="cc_mode" value="office" checked /><span
                    >В ПВЗ</span
                ></label
            ><label
                ><input type="radio" name="cc_mode" value="locker" /><span
                    >В постамат</span
                ></label
            ><label
                ><input type="radio" name="cc_mode" value="door" /><span>Курьером</span></label
            >
        </div>
        <div id="cc-door-fields" hidden>
            <div class="cc-town">
                <label for="cc-town-input">Город</label
                ><input
                    id="cc-town-input"
                    name="cc_city"
                    placeholder="Начните вводить город"
                    autocomplete="off"
                    role="combobox"
                    aria-expanded="false"
                    aria-autocomplete="list"
                    aria-controls="cc-town-list"
                    data-nonce="<?= esc_attr(wp_create_nonce('cc_door_city')) ?>"
                /><input type="hidden" name="cc_city_code" /><input
                    type="hidden"
                    name="cc_city_sig"
                />
                <div id="cc-town-list" role="listbox" hidden></div>
                <small id="cc-town-msg" aria-live="polite"></small>
            </div>
            <label
                >Улица, дом, квартира<input name="cc_street" autocomplete="street-address"
            /></label>
        </div>
    </div>
    <input type="hidden" id="cc_id" name="cc_id" />
    <p id="cc-hint" aria-live="polite"></p>
    <div id="cc-tariffs"></div>
</section>
    <?php
}

/** 13. JavaScript: карта, выбор ПВЗ и курьерская доставка */


function map_adapter_js()
{
    return <<<'JS'
// Встраивается в замыкание исходного виджета версии 2.9.
var ccEpoch = 0,
    ccSearch = 0,
    ccYCities = (yandex_pvz_ajax.cities || []).slice(),
    ccCities = {};

function ccMode() {
    return $('#cc-switch input[name=cc_provider]:checked').val() === 'cdek';
}

function ccPickup() {
    return $('input[name="club_delivery_method"]:checked').val() === 'pickup';
}

function ccSelect(p) {
    if (!ccMode() || ccPickup()) return;
    $('#cc_id').val(p.id);
    $('#billing_city').val(p.city);
    $('#yandex-pvz-selected-address').text('СДЭК ' + p.id + ' · ' + p.address);
    $('#yandex-pvz-selected-hours')
        .text(p.work_hours || '')
        .toggle(!!p.work_hours);
    $('#yandex-pvz-selected').show();
    $('#cc-hint').text('Стоимость доставки указана в итогах после пересчёта.');
    if (yandexMapInstance) yandexMapInstance.balloon.close();
    $(document.body).trigger('update_checkout');
}
// Do not combine the host widget's red content layout with a green preset.
var ccNativeLayer = null,
    ccGreenLayer = null,
    ccLayerMap = null;

function ccClusterStyle() {
    var map = typeof yandexMapInstance === 'undefined' ? null : yandexMapInstance;
    var layer = typeof yandexClusterer === 'undefined' ? null : yandexClusterer;
    if (!map || !layer || !map.geoObjects) return;
    if (map !== ccLayerMap || (layer !== ccNativeLayer && layer !== ccGreenLayer)) {
        if (ccLayerMap && ccGreenLayer) {
            ccLayerMap.geoObjects.remove(ccGreenLayer);
            ccGreenLayer.removeAll();
        }
        ccLayerMap = map;
        ccNativeLayer = layer;
        ccGreenLayer = null;
    }
    if (!ccMode() && layer === ccNativeLayer) return;
    if (ccMode() && layer === ccGreenLayer) return;
    if (ccMode() && !ccGreenLayer)
        ccGreenLayer = new ymaps.Clusterer({
            preset: 'islands#greenClusterIcons',
            groupByCoordinates: false
        });
    var next = ccMode() ? ccGreenLayer : ccNativeLayer;
    map.geoObjects.remove(layer);
    layer.removeAll();
    yandexClusterer = next;
    map.geoObjects.add(next);
}

function ccMarker(p) {
    ccClusterStyle();
    var lat = Number(p.latitude),
        lng = Number(p.longitude);
    if (!Number.isFinite(lat) || !Number.isFinite(lng)) return null;
    var mark = new ymaps.Placemark(
        [lat, lng],
        {
            hintContent: escapeHtml('СДЭК ' + p.id),
            balloonContent:
                '<b>СДЭК ' +
                escapeHtml(p.id) +
                '</b><p>' +
                escapeHtml(p.address) +
                '</p><p>' +
                escapeHtml(p.work_hours) +
                '</p><button type="button" class="cc-pick-point">Выбрать этот ПВЗ</button>'
        },
        { preset: 'islands#greenDotIcon' }
    );
    mark.properties.set('pvzId', String(p.id));
    mark.events.add('balloonopen', function () {
        ccBalloon = p;
    });
    return mark;
}
var ccBalloon = null;
$(document).on('click', '.cc-pick-point', function () {
    if (ccBalloon) ccSelect(ccBalloon);
});
// Используем уже существующие карту, автокомплит и AJAX-вызовы виджета.
$.ajaxPrefilter(function (opts, orig) {
    var data = orig.data;
    if (!data || !ccMode() || opts.url !== yandex_pvz_ajax.ajax_url) return;
    var op = { yandex_get_pvz: 'city', yandex_search_pvz: 'search' }[data.action];
    if (op)
        opts.data = $.param(
            $.extend({}, data, { action: 'cc_points', op: op, kind: ccKind() })
        );
});

function ccRefreshUI() {
    ccClusterStyle();
    var door = ccMode() && ccKind() === 'door' && !ccPickup();
    $('body')
        .toggleClass('cc-door', door)
        .toggleClass('cc-rates', ccMode() && !ccPickup());
    $('#cc-extra').prop('hidden', !ccMode());
    $('#cc-door-fields').prop('hidden', !door);
    var $sw = $('#cc-switch');
    if (!$sw.length) return;
    $sw.insertBefore('#billing_city_field').toggle(!ccPickup());
    $('#yandex-pvz-block .yandex-pvz-header-logo').toggle(!ccMode());
    $('#yandex-pvz-block .yandex-pvz-title').text(
        ccMode() ? 'Доставка до ПВЗ СДЭК' : 'Доставка до пункта выдачи'
    );
}

function ccChange() {
    if (ccMode() && ccKind() === 'door') $('#billing_city').val($('[name=cc_city]').val());
    ++ccEpoch;
    ++ccSearch;
    ccBalloon = null;
    $('#cc_id,#yandex_pvz_id,#yandex_pvz_title,#yandex_pvz_address').val('');
    $('#yandex-pvz-selected').hide();
    $('#yandex-city-results').empty().removeClass('open');
    clearTimeout(searchDebounceTimer);
    if (yandexMapInstance) yandexMapInstance.balloon.close();
    if (yandexClusterer) yandexClusterer.removeAll();
    allPlacemarks = [];
    ccRefreshUI();
    $('#cc-hint').text(
        ccMode()
            ? ccKind() === 'door'
                ? 'Введите адрес и выберите тариф ниже.'
                : 'Выберите точку и затем тариф ниже.'
            : ''
    );
    yandex_pvz_ajax.cities = ccMode() ? ccCities[ccKind()] || [] : ccYCities;
    var k = ccKind();
    if (ccMode() && !ccCities[k]) {
        $.post(
            yandex_pvz_ajax.ajax_url,
            { action: 'cc_points', op: 'cities', kind: k },
            function (list) {
                if (Array.isArray(list)) {
                    ccCities[k] = list;
                    if (ccMode() && ccKind() === k) yandex_pvz_ajax.cities = list;
                }
            },
            'json'
        );
    }
    currentCity = $.trim($('#billing_city').val() || '');
    if (!ccPickup() && currentCity) loadPVZ(currentCity);
    $(document.body).trigger('update_checkout');
}
$(document).on(
    'change',
    '#cc-switch input[name=cc_mode],#cc-switch input[name=cc_provider],input[name="club_delivery_method"]',
    ccChange
);
$(document).on('click', '#yandex-pvz-reset-btn', function () {
    if (ccMode()) {
        $('#cc_id').val('');
        $('#cc-hint').text('Выберите другой ПВЗ.');
        $(document.body).trigger('update_checkout');
    }
});
$(function () {
    ccRefreshUI();
});
$(document.body).on('updated_checkout', ccRefreshUI);


function ccKind() {
    return $('#cc-switch input[name=cc_mode]:checked').val() || 'office';
}
$(document).on('change', 'input[name=cc_tariff]', function () {
    $(document.body).trigger('update_checkout');
});

(function () {
    var seq = 0,
        timer,
        xhr,
        rows = [],
        active = -1;
    var sel = '#cc-town-input',
        list = '#cc-town-list';
    function close() {
        ++seq;
        clearTimeout(timer);
        if (xhr) xhr.abort();
        rows = [];
        active = -1;
        $(list).empty().prop('hidden', true);
        $(sel).attr('aria-expanded', 'false').removeAttr('aria-activedescendant');
    }
    function pick(i) {
        var v = rows[i];
        if (!v) return;
        close();
        $(sel).val(v.label);
        $('[name=cc_city_code]').val(v.code);
        $('[name=cc_city_sig]').val(v.sig);
        $('#billing_city').val(v.label);
        $('#cc-town-msg').text('');
        $(document.body).trigger('update_checkout');
    }
    $(document).on('input', sel, function () {
        var q = this.value.trim(),
            was = $('[name=cc_city_code]').val();
        close();
        $('[name=cc_city_code],[name=cc_city_sig]').val('');
        $('#billing_city').val('');
        $('#cc-town-msg').text('');
        if (was) {
            $('#cc-tariffs').empty();
            $(document.body).trigger('update_checkout');
        }
        if (q.length < 2) return;
        var rev = seq;
        timer = setTimeout(function () {
            xhr = $.post(
                yandex_pvz_ajax.ajax_url,
                { action: 'cc_door_cities', nonce: $(sel).data('nonce'), q: q },
                null,
                'json'
            )
                .done(function (v) {
                    if (seq !== rev) return;
                    rows = Array.isArray(v) ? v : [];
                    rows.forEach(function (r, i) {
                        $('<div>', {
                            id: 'cc-town-' + i,
                            role: 'option',
                            'data-i': i,
                            text: r.label
                        }).appendTo(list);
                    });
                    $(list).prop('hidden', !rows.length);
                    $(sel).attr('aria-expanded', String(!!rows.length));
                    $('#cc-town-msg').text(
                        rows.length ? '' : 'Город не найден. Уточните название.'
                    );
                })
                .fail(function () {
                    if (seq === rev)
                        $('#cc-town-msg').text('Не удалось получить города. Повторите поиск.');
                });
        }, 300);
    });
    $(document)
        .on('click', list + ' [role=option]', function () {
            pick(Number(this.dataset.i));
        })
        .on('keydown', sel, function (e) {
            if (e.key === 'Escape') {
                close();
                return;
            }
            if (!rows.length) return;
            if (e.key === 'Enter' && active >= 0) {
                e.preventDefault();
                pick(active);
                return;
            }
            if (!['ArrowDown', 'ArrowUp'].includes(e.key)) return;
            e.preventDefault();
            active = Math.min(
                rows.length - 1,
                Math.max(0, active + (e.key === 'ArrowDown' ? 1 : -1))
            );
            $(list)
                .children()
                .attr('aria-selected', 'false')
                .eq(active)
                .attr('aria-selected', 'true')[0]
                .scrollIntoView({ block: 'nearest' });
            $(sel).attr('aria-activedescendant', 'cc-town-' + active);
        })
        .on('pointerdown', function (e) {
            if (!$(e.target).closest('.cc-town').length) close();
        });
})();
JS;
}

/** 14. JavaScript: подписи стоимости в итогах заказа */


function review_fee_js()
{
    return <<<'JS'
(function ($) {
    function showDeliveryRow(table, originalLabel, displayLabel, amount) {
        if (!amount || !originalLabel) {
            return;
        }

        var row = table.find('tr').filter(function () {
            var currentRow = $(this);

            return currentRow.attr('data-cc-original') === originalLabel ||
                currentRow.find('th').first().text().trim() === originalLabel;
        }).first();

        if (!row.length) {
            var totalRow = table.find('tr.order-total').first();

            if (!totalRow.length) {
                return;
            }

            row = $('<tr class="fee cc-delivery-fallback">');
            row.append($('<th scope="row">').text(displayLabel));
            row.append($('<td>').attr('data-title', displayLabel).text(amount));
            row.insertBefore(totalRow);
        } else {
            // У штатной строки WooCommerce оставляем её сумму и форматирование.
            row.find('th').first().text(displayLabel);
            row.find('td').first().attr('data-title', displayLabel);
        }

        // В разделе 15 этот класс уже показывает строки, скрытые темой.
        row.addClass('cc-y-charge').attr('data-cc-original', originalLabel);
    }

    function syncDeliveryRows() {
        var caption = $('#cc-y-caption');

        $('.woocommerce-checkout-review-order-table').each(function () {
            var table = $(this);

            // Удаляем только строки, добавленные нашим скриптом.
            table.find('tr.cc-delivery-fallback, tr.cc-y-fallback').remove();
            table.find('tr.cc-y-charge').removeClass('cc-y-charge');

            showDeliveryRow(
                table,
                caption.attr('data-label'),
                'Доставка',
                caption.attr('data-fee')
            );

            showDeliveryRow(
                table,
                caption.attr('data-cdek-label'),
                'Доставка СДЭК',
                caption.attr('data-cdek-fee')
            );
        });
    }

    $(syncDeliveryRows);
    $(document.body).on('updated_checkout', syncDeliveryRows);
})(jQuery);
JS;
}

/** 15. CSS: оформление переключателя, тарифов и подсказок */


function checkout_css()
{
    return <<<'CSS'
#cc-switch {
    box-sizing: border-box;
    width: 100%;
    min-width: 0;
    margin: 0 0 18px;
    padding: 18px;
    background: #121214;
    color: #f5f5f6;
    border: 1px solid #2c2c30;
    border-radius: 16px;
    font: inherit;
    color-scheme: dark;
}
#cc-switch strong {
    display: block;
    font-size: 0.94em;
    line-height: 1.45;
    margin-bottom: 8px;
}
#cc-switch [hidden] {
    display: none !important;
}
#cc-switch .cc-segments {
    display: flex;
    flex-wrap: wrap;
    gap: 6px;
}
#cc-switch .cc-segments label {
    position: relative;
    flex: 1 1 auto;
    display: block;
    margin: 0;
    cursor: pointer;
}
#cc-switch .cc-segments input {
    position: absolute;
    width: 1px;
    height: 1px;
    clip-path: inset(50%);
    overflow: hidden;
}
#cc-switch .cc-segments span {
    display: grid;
    place-items: center;
    box-sizing: border-box;
    min-height: 44px;
    padding: 7px 10px;
    border: 1px solid #38383d;
    border-radius: 10px;
    background: #1a1a1d;
    color: #c8c8ce;
    font: inherit;
    font-size: 0.9em;
    text-align: center;
}
#cc-switch .cc-segments input:checked + span {
    border-color: #ff7048;
    background: #31201c;
    color: #fff;
}
#cc-switch .cc-segments input:focus-visible + span {
    outline: 2px solid #ff906d;
    outline-offset: 2px;
}
#cc-extra {
    margin-top: 16px;
}
#cc-switch #cc-door-fields {
    display: grid;
    grid-template-columns: minmax(0, 2fr) minmax(0, 1fr);
    gap: 10px;
    margin-top: 14px;
}
#cc-switch #cc-door-fields label {
    display: block;
    margin: 0;
    min-width: 0;
    color: #d4d4d9;
    font-size: 0.9em;
}
#cc-door-fields label:last-child {
    grid-column: 1/-1;
}
#cc-switch #cc-door-fields input {
    appearance: none;
    box-sizing: border-box;
    display: block;
    width: 100%;
    min-width: 0;
    min-height: 44px;
    margin: 4px 0 0;
    padding: 10px 12px;
    border: 1px solid #45454a;
    border-radius: 9px;
    background: #101012;
    color: #fff;
    font: inherit;
}
#cc-switch #cc-door-fields input:focus {
    outline: 2px solid #ff7048;
    outline-offset: 1px;
}
#cc-hint {
    font-size: 0.85em;
    color: #b5b5bd;
    margin: 12px 0 0;
}
#cc-hint:empty {
    display: none;
}
body.cc-rates #shipping_method li {
    margin-bottom: 6px;
}
body.cc-rates #shipping_method label {
    color: inherit;
}
body.cc-rates #shipping_method input {
    accent-color: #ff7048;
}
@media (max-width: 480px) {
    #cc-switch {
        padding: 12px;
    }
    #cc-switch .cc-segments span {
        padding: 6px;
        font-size: 0.84em;
    }
}
#cc-switch #cc-door-fields {
    grid-template-columns: minmax(0, 1fr);
}
.cc-town {
    position: relative;
}
#cc-switch #cc-door-fields input[type='hidden'] {
    display: none !important;
}
#cc-town-list {
    position: absolute;
    z-index: 1100;
    width: 100%;
    max-height: 16rem;
    overflow: auto;
    background: #1a1a1d;
    color: #eee;
    border: 1px solid #45454a;
    border-radius: 10px;
    box-shadow: 0 8px 24px #0008;
}
#cc-town-list [role='option'] {
    padding: 10px 12px;
    cursor: pointer;
}
#cc-town-list [role='option']:hover,
#cc-town-list [aria-selected='true'] {
    background: #333039;
}
#cc-town-msg {
    color: #bbb;
}
.cc-rate-list {
    display: grid;
    gap: 7px;
}
#cc-switch .cc-rate-list label {
    display: block;
    margin: 0;
    position: relative;
    cursor: pointer;
}
#cc-switch .cc-rate-list input {
    position: absolute;
    width: 1px;
    height: 1px;
    clip-path: inset(50%);
    overflow: hidden;
}
#cc-switch .cc-rate-body {
    display: grid;
    grid-template-columns: minmax(0, 1fr) auto;
    align-items: center;
    column-gap: 12px;
    padding: 11px 13px;
    border: 1px solid #38383d;
    border-radius: 10px;
    background: #1a1a1d;
    color: #eee;
    text-align: left;
    line-height: 1.35;
}
#cc-switch .cc-rate-body small {
    grid-column: 1;
    color: #aaa;
}
#cc-switch .cc-rate-body b {
    grid-column: 2;
    grid-row: 1/3;
    white-space: nowrap;
}
#cc-switch .cc-rate-list input:checked + .cc-rate-body {
    border-color: #ff7048;
    background: #31201c;
}
#cc-switch .cc-rate-list input:focus-visible + .cc-rate-body {
    outline: 2px solid #ff906d;
}
#cc-switch .cc-brands {
    display: grid;
    grid-template-columns: repeat(2, minmax(0, 1fr));
    gap: 12px;
}
#cc-switch .cc-brand {
    position: relative;
    display: block;
    min-width: 0;
    margin: 0;
    text-align: center;
    cursor: pointer;
    --cc-accent: #ff6347;
}
#cc-switch .cc-cd {
    --cc-accent: #08a95e;
}
#cc-switch .cc-brand input {
    position: absolute;
    width: 1px;
    height: 1px;
    clip-path: inset(50%);
}
#cc-switch .cc-logo {
    box-sizing: border-box;
    display: grid;
    place-items: center;
    background: #fff;
    height: 64px;
    padding: 12px;
    border-radius: 12px;
    border: 2px solid transparent;
    transition:
        transform 0.18s,
        border-color 0.18s,
        box-shadow 0.18s;
}
#cc-switch .cc-logo img {
    display: block;
    width: 100%;
    max-width: 155px;
    height: 30px;
    object-fit: contain;
}
#cc-switch .cc-cd img {
    max-width: 100px;
}
#cc-switch .cc-brand input:checked + .cc-logo {
    border-color: var(--cc-accent);
    box-shadow: 0 0 0 1px var(--cc-accent);
    transform: translateY(-2px);
}
#cc-switch .cc-brand input:focus-visible + .cc-logo {
    outline: 2px solid white;
    outline-offset: 4px;
}
#cc-switch .cc-brand small {
    display: block;
    color: #fafafa;
    margin-top: 8px;
    font-weight: 600;
    font-size: 14px;
    line-height: 1.35;
}
#cc-switch .cc-brand em {
    font-size: 12px;
    font-weight: 400;
    font-style: normal;
    color: #d3d3d6;
}
@media (prefers-reduced-motion: reduce) {
    #cc-switch .cc-logo {
        transition: none;
    }
}
body.woocommerce-checkout .woocommerce-checkout-review-order-table tbody tr.cc-y-charge,
body.woocommerce-checkout .woocommerce-checkout-review-order-table tfoot tr.cc-y-charge {
    display: table-row !important;
    visibility: visible !important;
}
CSS;
}
