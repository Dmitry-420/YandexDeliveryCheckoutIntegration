<?php
/*
Plugin Name: Яндекс Доставка ПВЗ (classic checkout + city filter)
Description: Синхронизация ПВЗ Яндекс Доставки с выбором на карте для классического checkout WooCommerce. Поддержка виртуальных товаров.
Author: Dmitriy Ryndin
Author URI: https://t.me/DmitriyRyndin
Version: 2.9
*/

if (!defined('ABSPATH')) exit;

// Чекбокс "Зарегистрировать вас?" включен по умолчанию
add_filter('woocommerce_create_account_default_checked', '__return_true');

// ========== 0. СОЗДАНИЕ ТАБЛИЦЫ ==========
register_activation_hook(__FILE__, 'yandex_delivery_create_table');
function yandex_delivery_create_table() {
    global $wpdb;
    $table_name = $wpdb->prefix . 'yandex_delivery_pvz';
    $charset_collate = $wpdb->get_charset_collate();

    $sql = "CREATE TABLE {$table_name} (
        id VARCHAR(100) NOT NULL,
        title VARCHAR(255) NOT NULL,
        address TEXT NOT NULL,
        latitude DECIMAL(10,6) NOT NULL DEFAULT 0,
        longitude DECIMAL(10,6) NOT NULL DEFAULT 0,
        phone VARCHAR(100) DEFAULT '',
        email VARCHAR(100) DEFAULT '',
        work_hours TEXT,
        city VARCHAR(255) DEFAULT '',
        region VARCHAR(255) DEFAULT '',
        operator_id VARCHAR(50) DEFAULT '',
        type VARCHAR(50) DEFAULT '',
        payment_methods TEXT,
        is_yandex_branded TINYINT(1) DEFAULT 0,
        updated_at DATETIME DEFAULT CURRENT_TIMESTAMP,
        PRIMARY KEY (id),
        KEY city (city),
        KEY updated_at (updated_at)
    ) {$charset_collate};";

    require_once ABSPATH . 'wp-admin/includes/upgrade.php';
    dbDelta($sql);

    if (!wp_next_scheduled('yandex_delivery_daily_sync')) {
        wp_schedule_event(time(), 'daily', 'yandex_delivery_daily_sync');
    }
}

register_deactivation_hook(__FILE__, 'yandex_delivery_deactivate');
function yandex_delivery_deactivate() {
    wp_clear_scheduled_hook('yandex_delivery_daily_sync');
}

// ========== 1. АДМИНКА ==========
add_action('admin_menu', 'yandex_delivery_admin_menu');
function yandex_delivery_admin_menu() {
    add_options_page(
        'Яндекс Доставка ПВЗ',        // title страницы
        'Яндекс Доставка',            // название в меню
        'manage_options',
        'yandex-delivery-pvz',
        'yandex_delivery_admin_page'
    );
}

function yandex_delivery_admin_page() {
    if (!current_user_can('manage_options')) return;

    if (isset($_POST['yandex_save_settings']) && check_admin_referer('yandex_action', 'yandex_nonce')) {
        $token = isset($_POST['api_token']) ? sanitize_text_field(wp_unslash($_POST['api_token'])) : '';
        $maps_api_key = isset($_POST['maps_api_key']) ? sanitize_text_field(wp_unslash($_POST['maps_api_key'])) : '';

        update_option('yandex_delivery_token', $token);
        update_option('yandex_maps_api_key', $maps_api_key);

        echo '<div class="notice notice-success"><p>Настройки сохранены</p></div>';
    }

    if (isset($_POST['yandex_sync_now']) && check_admin_referer('yandex_action', 'yandex_nonce')) {
        yandex_delivery_sync_pvz(true);
    }

    $token = get_option('yandex_delivery_token', '');
    $maps_api_key = get_option('yandex_maps_api_key', '');

    global $wpdb;
    $table_name = $wpdb->prefix . 'yandex_delivery_pvz';
    $count = (int) $wpdb->get_var("SELECT COUNT(*) FROM {$table_name}");
    $last_updated = $wpdb->get_var("SELECT MAX(updated_at) FROM {$table_name}");
    $cities = $wpdb->get_col("SELECT DISTINCT city FROM {$table_name} WHERE city != '' ORDER BY city ASC");
    $next_cron = wp_next_scheduled('yandex_delivery_daily_sync');
    ?>
    <div class="wrap">
        <h1>Яндекс Доставка — Пункты выдачи</h1>

        <form method="post" action="">
            <?php wp_nonce_field('yandex_action', 'yandex_nonce'); ?>

            <table class="form-table">
                <tr>
                    <th><label for="api_token">OAuth-токен Яндекс Доставки</label></th>
                    <td>
                        <input type="password" name="api_token" id="api_token" class="regular-text" value="<?php echo esc_attr($token); ?>">
                        <p class="description">Получите токен в личном кабинете Яндекс Доставки → Интеграция.</p>
                    </td>
                </tr>
                <tr>
                    <th><label for="maps_api_key">API-ключ Яндекс Карт</label></th>
                    <td>
                        <input type="text" name="maps_api_key" id="maps_api_key" class="regular-text" value="<?php echo esc_attr($maps_api_key); ?>">
                        <p class="description">Ключ для JavaScript API Яндекс Карт.</p>
                    </td>
                </tr>
            </table>

            <p class="submit">
                <button type="submit" name="yandex_save_settings" class="button button-primary">Сохранить настройки</button>
                <button type="submit" name="yandex_sync_now" class="button button-secondary">Синхронизировать ПВЗ сейчас</button>
            </p>
        </form>

        <div class="card" style="max-width:900px;">
            <h2>Статистика</h2>
            <p>ПВЗ в базе: <strong><?php echo esc_html($count); ?></strong></p>
            <p>Городов: <strong><?php echo esc_html(count($cities)); ?></strong></p>
            <p>Последнее обновление: <strong><?php echo esc_html($last_updated ? $last_updated : 'Никогда'); ?></strong></p>
            <p>Следующая автосинхронизация:
                <strong><?php echo $next_cron ? esc_html(date_i18n('d.m.Y H:i', $next_cron)) : 'Не запланирована'; ?></strong>
            </p>
        </div>
    </div>
    <?php
}

// ========== 2. СИНХРОНИЗАЦИЯ ==========
add_action('yandex_delivery_daily_sync', 'yandex_delivery_sync_pvz');

function yandex_delivery_sync_pvz($show_notice = false) {
    $token = get_option('yandex_delivery_token', '');

    if (empty($token)) {
        if ($show_notice && is_admin()) {
            echo '<div class="notice notice-error"><p>Укажите OAuth-токен Яндекс Доставки.</p></div>';
        }
        return false;
    }

    $response = wp_remote_post('https://b2b-authproxy.taxi.yandex.net/api/b2b/platform/pickup-points/list', [
        'headers' => [
            'Authorization' => 'Bearer ' . $token,
            'Content-Type'  => 'application/json',
        ],
        'body'    => '{}',
        'timeout' => 120,
    ]);

    if (is_wp_error($response)) {
        if ($show_notice && is_admin()) {
            echo '<div class="notice notice-error"><p>Ошибка запроса: ' . esc_html($response->get_error_message()) . '</p></div>';
        }
        return false;
    }

    $http_code = (int) wp_remote_retrieve_response_code($response);
    $body = wp_remote_retrieve_body($response);

    if ($http_code !== 200) {
        if ($show_notice && is_admin()) {
            echo '<div class="notice notice-error"><p>HTTP ошибка: ' . esc_html($http_code) . '</p></div>';
        }
        return false;
    }

    $data = json_decode($body, true);
    if (json_last_error() !== JSON_ERROR_NONE) {
        if ($show_notice && is_admin()) {
            echo '<div class="notice notice-error"><p>Ошибка обработки данных.</p></div>';
        }
        return false;
    }

    $points = [];
    if (isset($data['points']) && is_array($data['points'])) {
        $points = $data['points'];
    } elseif (is_array($data) && isset($data[0]['id'])) {
        $points = $data;
    }

    if (empty($points)) {
        if ($show_notice && is_admin()) {
            echo '<div class="notice notice-error"><p>Пункты выдачи не найдены.</p></div>';
        }
        return false;
    }

    global $wpdb;
    $table_name = $wpdb->prefix . 'yandex_delivery_pvz';
    $wpdb->query("TRUNCATE TABLE {$table_name}");

    $total_points = count($points);
    $skipped = 0;
    $inserted = 0;

    foreach ($points as $point) {
        if (empty($point['id'])) continue;

        $type = isset($point['type']) ? (string) $point['type'] : '';
        $operator_id = isset($point['operator_id']) ? (string) $point['operator_id'] : '';
        $name = isset($point['name']) ? (string) $point['name'] : '';

        if ($type && $type !== 'pickup_point') { $skipped++; continue; }
        if ($operator_id === '5post' || stripos($operator_id, '5post') !== false) { $skipped++; continue; }
        if (stripos($name, 'постамат') !== false || stripos($name, 'postamat') !== false || stripos($name, '5post') !== false) { $skipped++; continue; }

        $address = '';
        $city = '';
        $region = '';

        if (!empty($point['address']) && is_array($point['address'])) {
            $addr = $point['address'];
            $city = isset($addr['locality']) ? (string) $addr['locality'] : '';
            $region = isset($addr['region']) ? (string) $addr['region'] : '';

            if (!empty($addr['full_address'])) {
                $address = (string) $addr['full_address'];
            } else {
                $address_parts = [];
                if (!empty($addr['locality'])) $address_parts[] = $addr['locality'];
                if (!empty($addr['street'])) $address_parts[] = $addr['street'];
                if (!empty($addr['house'])) $address_parts[] = 'д.' . $addr['house'];
                $address = implode(', ', $address_parts);
            }
        }

        $work_hours = '';
        if (!empty($point['schedule']['restrictions']) && is_array($point['schedule']['restrictions'])) {
            $days_map = [1 => 'Пн', 2 => 'Вт', 3 => 'Ср', 4 => 'Чт', 5 => 'Пт', 6 => 'Сб', 7 => 'Вс'];
            $hours = [];
            foreach ($point['schedule']['restrictions'] as $restriction) {
                if (empty($restriction['days']) || !is_array($restriction['days'])) continue;
                $days_str = implode(',', array_map(function($d) use ($days_map) {
                    return isset($days_map[$d]) ? $days_map[$d] : $d;
                }, $restriction['days']));
                $from = isset($restriction['time_from']) ? sprintf('%02d:%02d', (int) ($restriction['time_from']['hours'] ?? 0), (int) ($restriction['time_from']['minutes'] ?? 0)) : '—';
                $to = isset($restriction['time_to']) ? sprintf('%02d:%02d', (int) ($restriction['time_to']['hours'] ?? 0), (int) ($restriction['time_to']['minutes'] ?? 0)) : '—';
                $hours[] = $days_str . ': ' . $from . '–' . $to;
            }
            $work_hours = implode('; ', $hours);
        }

        $lat = isset($point['position']['latitude']) ? (float) $point['position']['latitude'] : 0;
        $lng = isset($point['position']['longitude']) ? (float) $point['position']['longitude'] : 0;
        $phone = isset($point['contact']['phone']) ? (string) $point['contact']['phone'] : '';
        $email = isset($point['contact']['email']) ? (string) $point['contact']['email'] : '';
        $payment_methods = isset($point['payment_methods']) && is_array($point['payment_methods']) ? implode(',', $point['payment_methods']) : '';

        $result = $wpdb->insert(
            $table_name,
            [
                'id' => (string) $point['id'],
                'title' => $name ?: 'ПВЗ',
                'address' => (string) $address,
                'latitude' => $lat,
                'longitude' => $lng,
                'phone' => $phone,
                'email' => $email,
                'work_hours' => $work_hours,
                'city' => $city,
                'region' => $region,
                'operator_id' => $operator_id,
                'type' => $type,
                'payment_methods' => $payment_methods,
                'is_yandex_branded' => !empty($point['is_yandex_branded']) ? 1 : 0,
                'updated_at' => current_time('mysql'),
            ],
            ['%s','%s','%s','%f','%f','%s','%s','%s','%s','%s','%s','%s','%s','%d','%s']
        );

        if ($result) $inserted++;
    }

    if ($show_notice && is_admin()) {
        echo '<div class="notice notice-success"><p>Синхронизировано ПВЗ: <strong>' . esc_html($inserted) . '</strong> из ' . esc_html($total_points) . '. Пропущено: ' . esc_html($skipped) . '</p></div>';
    }

    yandex_delivery_flush_pvz_cache();

    return true;
}

/**
 * Сбрасывает все transient-кэши ПВЗ (per-city).
 */
function yandex_delivery_flush_pvz_cache() {
    global $wpdb;
    $wpdb->query(
        "DELETE FROM {$wpdb->options}
         WHERE option_name LIKE '_transient_yandex_pvz_city_%'
            OR option_name LIKE '_transient_timeout_yandex_pvz_city_%'"
    );
        delete_transient('yandex_pvz_cities_sorted');
}

// ========== 3. ВСПОМОГАТЕЛЬНАЯ ФУНКЦИЯ ==========
/**
 * Проверяет, все ли товары в корзине виртуальные
 */
function yandex_delivery_is_cart_virtual_only() {
    if (!WC()->cart || WC()->cart->is_empty()) return false;
    
    foreach (WC()->cart->get_cart() as $cart_item) {
        $product = $cart_item['data'];
        if (!$product->is_virtual()) {
            return false;
        }
    }
    
    return true;
}

// ========== 4. ПОЛЯ CHECKOUT ==========
add_filter('woocommerce_checkout_fields', function($fields) {
    if (isset($fields['billing']['billing_country'])) {
        $fields['billing']['billing_country']['type'] = 'hidden';
        $fields['billing']['billing_country']['default'] = 'RU';
        $fields['billing']['billing_country']['required'] = false;
    }

    if (isset($fields['billing']['billing_postcode'])) {
        unset($fields['billing']['billing_postcode']);
    }

    if (isset($fields['billing']['billing_state'])) {
        unset($fields['billing']['billing_state']);
    }

    if (isset($fields['billing']['billing_company'])) {
        unset($fields['billing']['billing_company']);
    }

    if (isset($fields['billing']['billing_address_1'])) {
        unset($fields['billing']['billing_address_1']);
    }

    if (isset($fields['billing']['billing_address_2'])) {
        unset($fields['billing']['billing_address_2']);
    }

    if (isset($fields['billing']['billing_first_name'])) {
        $fields['billing']['billing_first_name']['priority'] = 10;
        $fields['billing']['billing_first_name']['required'] = true;
        $fields['billing']['billing_first_name']['label'] = 'Имя';
    }

    if (isset($fields['billing']['billing_last_name'])) {
        $fields['billing']['billing_last_name']['priority'] = 20;
        $fields['billing']['billing_last_name']['label'] = 'Фамилия';
    }

    if (isset($fields['billing']['billing_phone'])) {
        $fields['billing']['billing_phone']['priority'] = 30;
        $fields['billing']['billing_phone']['required'] = true;
        $fields['billing']['billing_phone']['label'] = 'Телефон';
    }

    if (isset($fields['billing']['billing_email'])) {
        $fields['billing']['billing_email']['priority'] = 40;
        $fields['billing']['billing_email']['required'] = true;
        $fields['billing']['billing_email']['label'] = 'Email';
    }

    // Проверка на виртуальные товары
    $is_virtual = yandex_delivery_is_cart_virtual_only();

    if (isset($fields['billing']['billing_city'])) {
        if ($is_virtual) {
            // Для виртуальных товаров скрываем город
            $fields['billing']['billing_city']['type'] = 'hidden';
            $fields['billing']['billing_city']['required'] = false;
        } else {
            $fields['billing']['billing_city']['label'] = 'Выберете пункт выдачи заказа';
            $fields['billing']['billing_city']['placeholder'] = 'Начните вводить адрес или город';
            $fields['billing']['billing_city']['description'] = 'Найдите свой пункт выдачи на карте ниже или введите адрес';
            $fields['billing']['billing_city']['autocomplete'] = 'new-password';
            $fields['billing']['billing_city']['custom_attributes'] = [
                'autocomplete'       => 'new-password',
                'autocorrect'        => 'off',
                'autocapitalize'     => 'off',
                'spellcheck'         => 'false',
                'data-lpignore'      => 'true',
                'data-form-type'     => 'other',
                'data-1p-ignore'     => 'true',
                'aria-autocomplete'  => 'none',
//                'name'               => 'ydr_billing_city_noac_' . wp_rand(1000, 9999),
            ];
            $fields['billing']['billing_city']['required'] = true;
        }
        $fields['billing']['billing_city']['priority'] = 50;
    }

    return $fields;
}, 999);

add_filter('default_checkout_billing_country', function() {
    return 'RU';
});

add_action('woocommerce_checkout_update_order_review', function() {
    if (!WC()->customer) return;
    if (WC()->customer->get_billing_country() !== 'RU') {
        WC()->customer->set_billing_country('RU');
    }
});

add_filter('woocommerce_checkout_posted_data', function($data) {
    if (isset($data['yandex_pvz_id']) && !empty($data['yandex_pvz_id'])) {
        if (empty($data['billing_address_1'])) {
            $data['billing_address_1'] = 'ПВЗ Яндекс Доставки';
        }
    }
    return $data;
});

add_action('woocommerce_checkout_process', function() {
    if (isset($_POST['yandex_pvz_id']) && !empty($_POST['yandex_pvz_id'])) {
        add_filter('woocommerce_checkout_required_field_notice', function($notice, $field_label) {
            if ($field_label === 'billing_address_1') {
                return '';
            }
            return $notice;
        }, 10, 2);
    }
}, 5);

// ========== 5. МЕТОД ДОСТАВКИ ==========
add_action('woocommerce_shipping_init', 'yandex_delivery_shipping_init');
function yandex_delivery_shipping_init() {
    if (!class_exists('WC_Shipping_Method')) return;

    class WC_Shipping_Yandex_PVZ extends WC_Shipping_Method {
        public function __construct($instance_id = 0) {
            $this->id = 'yandex_delivery_pvz';
            $this->instance_id = absint($instance_id);
            $this->method_title = 'Яндекс Доставка ПВЗ';
            $this->method_description = 'Доставка до пункта выдачи Яндекс с выбором на карте';
            $this->supports = ['shipping-zones', 'instance-settings'];
            $this->init();
            $this->enabled = $this->get_option('enabled', 'yes');
            $this->title = $this->get_option('title', 'Доставка до ПВЗ Яндекс');
        }

        public function init() {
            $this->instance_form_fields = [
                'enabled' => [
                    'title'   => 'Включить',
                    'type'    => 'checkbox',
                    'label'   => 'Включить метод',
                    'default' => 'yes',
                ],
                'title' => [
                    'title'   => 'Название',
                    'type'    => 'text',
                    'default' => 'Доставка до ПВЗ Яндекс',
                ],
                'cost' => [
                    'title'             => 'Стоимость',
                    'type'              => 'number',
                    'default'           => 0,
                    'custom_attributes' => [
                        'step' => '0.01',
                        'min'  => '0',
                    ],
                ],
            ];

            $this->init_settings();
            add_action('woocommerce_update_options_shipping_' . $this->id, [$this, 'process_admin_options']);
        }

public function calculate_shipping($package = []) {
    $this->add_rate([
        'id'    => $this->id,
        'label' => $this->title,
        'cost'  => 0,
    ]);
}
    }
}

add_filter('woocommerce_shipping_methods', 'yandex_delivery_shipping_methods');
function yandex_delivery_shipping_methods($methods) {
    $methods['yandex_delivery_pvz'] = 'WC_Shipping_Yandex_PVZ';
    return $methods;
}

// ========== 6. ОТКЛЮЧЕНИЕ ДОСТАВКИ ДЛЯ ВИРТУАЛЬНЫХ ТОВАРОВ ==========
add_filter('woocommerce_package_rates', 'yandex_delivery_hide_shipping_for_virtual', 100, 2);
function yandex_delivery_hide_shipping_for_virtual($rates, $package) {
    if (yandex_delivery_is_cart_virtual_only()) {
        foreach ($rates as $rate_id => $rate) {
            // Оставляем только бесплатную доставку и самовывоз
            if ($rate->method_id !== 'free_shipping' && $rate->method_id !== 'local_pickup') {
                unset($rates[$rate_id]);
            }
        }
    }
    return $rates;
}

// ========== 7. CHECKOUT CLASSIC ==========
if (!class_exists('YandexDeliveryCheckoutIntegration')) {
    class YandexDeliveryCheckoutIntegration {
        private $table_name;

        public function __construct() {
            global $wpdb;
            $this->table_name = $wpdb->prefix . 'yandex_delivery_pvz';

            add_action('woocommerce_after_checkout_billing_form', [$this, 'checkout_ui']);
            add_action('wp_enqueue_scripts', [$this, 'checkout_scripts']);

            add_action('woocommerce_checkout_process', [$this, 'validate']);
            add_action('woocommerce_checkout_create_order', [$this, 'save_to_order'], 10, 2);
            add_action('woocommerce_checkout_update_order_meta', [$this, 'save_order_meta_fallback']);

            add_action('woocommerce_admin_order_data_after_shipping_address', [$this, 'admin_display']);
            add_filter('woocommerce_email_order_meta_fields', [$this, 'email_display'], 10, 3);

            add_action('wp_ajax_yandex_get_pvz', [$this, 'get_pvz_ajax']);
            add_action('wp_ajax_nopriv_yandex_get_pvz', [$this, 'get_pvz_ajax']);

            add_action('wp_ajax_yandex_search_pvz', [$this, 'search_pvz_ajax']);
            add_action('wp_ajax_nopriv_yandex_search_pvz', [$this, 'search_pvz_ajax']);
        }

        /**
         * Проверяет, все ли товары в корзине виртуальные
         */
        private function is_cart_virtual_only() {
            return yandex_delivery_is_cart_virtual_only();
        }

        public function checkout_ui() {
            if (!is_checkout() || is_order_received_page()) return;
            
            // Для виртуальных товаров не показываем карту
            if ($this->is_cart_virtual_only()) {
                echo '<div id="yandex-pvz-block-wrapper" style="display:none;"></div>';
                return;
            }
            
            echo '<div id="yandex-pvz-block-wrapper" style="display:none;">';
            echo $this->get_pvz_html();
            echo '</div>';
        }

        private function get_pvz_html() {
            ob_start();
            ?>
            <div id="yandex-pvz-block" class="yandex-pvz-container">
                <div class="yandex-pvz-header">
                    <div class="yandex-pvz-header-text">
                        <div class="yandex-pvz-title">Доставка до пункта выдачи</div>
                        <div class="yandex-pvz-hint">Выберите город выше и укажите точку на карте</div>
                    </div>
                    <div class="yandex-pvz-header-logo" style="width:160px;flex-shrink:0;">
                            <img src="<?php echo esc_url( plugins_url( 'assets/jandeks-dostavka-logo.png', __FILE__ ) ); ?>"
                             alt="Яндекс Доставка"
                             class="yandex-pvz-logo-img">
                    </div>
                </div>

                <div id="yandex-pvz-selected" class="yandex-pvz-selected" style="display:none;">
                    <div class="yandex-pvz-selected-header">
                        <div class="yandex-pvz-selected-info">
                        <div class="yandex-pvz-selected-address" id="yandex-pvz-selected-address"></div>

                            <div id="yandex-pvz-eta"
                                 role="status"
                                 aria-live="polite"
                                 style="display:none; margin:4px 0; font-size:14px; color:#fff;">
                            </div>

                        <div class="yandex-pvz-selected-hours" id="yandex-pvz-selected-hours"></div>
                        </div>
                        <button type="button" class="yandex-pvz-reset-btn" id="yandex-pvz-reset-btn">
                            <span class="reset-icon">✕</span> Сбросить
                        </button>
                    </div>
                </div>

                <input type="hidden" name="yandex_pvz_id" id="yandex_pvz_id" value="">
                <input type="hidden" name="yandex_pvz_title" id="yandex_pvz_title" value="">
                <input type="hidden" name="yandex_pvz_address" id="yandex_pvz_address" value="">

                <div id="yandex-map-checkout" class="yandex-pvz-map"></div>
            </div>
            <?php
            return ob_get_clean();
        }

        public function checkout_scripts() {
            if (!is_checkout() || is_order_received_page()) return;

            $api_key = trim((string) get_option('yandex_maps_api_key', ''));

$cities = get_transient('yandex_pvz_cities_sorted');

if ($cities === false) {
    global $wpdb;
    $city_rows = $wpdb->get_results("
        SELECT city, COUNT(*) AS cnt
        FROM {$this->table_name}
        WHERE city != ''
        GROUP BY city
        ORDER BY cnt DESC, city ASC
    ", ARRAY_A);

    $cities = array_map(function($row) { return $row['city']; }, $city_rows);

    set_transient('yandex_pvz_cities_sorted', $cities, HOUR_IN_SECONDS);
}

            wp_register_style('yandex-pvz-style', false);
            wp_enqueue_style('yandex-pvz-style');
            $is_virtual = $this->is_cart_virtual_only();
            wp_add_inline_style('yandex-pvz-style', '
            /* Скрываем старую строку доставки WooCommerce в оформлении заказа. */
.woocommerce-checkout-review-order-table tr.woocommerce-shipping-totals {
    display: none !important;
}
                .yandex-pvz-container {
                    margin: 0 0 24px 0;
                    background: #121214;
                    border-radius: 16px;
                    padding: 20px;
                    border: 1px solid #222;
                    box-shadow: 0 8px 32px rgba(0,0,0,0.4);
                    font-family: -apple-system, BlinkMacSystemFont, "Segoe UI", Roboto, sans-serif;
                    color: #fff;
                    position: relative;
                }
                .woocommerce-billing-fields h3:contains("Детали") {
                    display: none !important;
                }
                #billing_country_field {
                    display: none !important;
                }
                ' . ($is_virtual ? '
/* Скрываем город и заголовки для виртуальных товаров */
#billing_city_field,
.woocommerce-billing-fields h3,
.woocommerce-shipping-fields {
    display: none !important;
}
' : '') . '
                .yandex-pvz-header {
                    margin-bottom: 16px;
                }
.yandex-pvz-city-hint {
    padding: 12px 15px;
    font-size: 13px;
    color: #666;
    text-align: center;
    border-top: 1px solid #2a2a2e;
    background: #16171a;
}
                .yandex-pvz-title {
                    font-size: 18px;
                    font-weight: 700;
                    color: #fff;
                    margin: 0 0 4px 0;
                    line-height: 1.3;
                }

                .yandex-pvz-hint {
                    font-size: 13px;
                    color: #888;
                    margin: 0;
                }

                .yandex-pvz-selected {
                    margin-bottom: 12px;
                    padding: 14px 16px;
                    background: #1a1a1d;
                    border-radius: 12px;
                    border: 1px solid #2a2a2e;
                    transition: all 0.2s ease;
                }

                .yandex-pvz-selected-header {
                    display: flex;
                    justify-content: space-between;
                    align-items: flex-start;
                    gap: 12px;
                }

                .yandex-pvz-selected-info {
                    flex: 1;
                    min-width: 0;
                }

                .yandex-pvz-selected-address {
                    font-size: 15px;
                    font-weight: 600;
                    color: #fff;
                    margin-bottom: 4px;
                    word-break: break-word;
                }

                .yandex-pvz-selected-hours {
                    font-size: 13px;
                    color: #888;
                    line-height: 1.4;
                }

                .yandex-pvz-reset-btn {
                    background: transparent;
                    border: 1px solid #333;
                    color: #999;
                    padding: 6px 14px;
                    border-radius: 8px;
                    cursor: pointer;
                    font-size: 13px;
                    font-weight: 500;
                    transition: all 0.2s ease;
                    white-space: nowrap;
                    flex-shrink: 0;
                    display: flex;
                    align-items: center;
                    gap: 6px;
                }

                .reset-icon {
                    font-size: 11px;
                    line-height: 1;
                }

                .yandex-pvz-reset-btn:hover {
                    background: #2a2a2e;
                    color: #fff;
                    border-color: #555;
                }

                .yandex-pvz-reset-btn:active {
                    background: #333;
                    transform: scale(0.97);
                }

                .yandex-pvz-map {
                    width: 100%;
                    height: 420px;
                    border-radius: 12px;
                    overflow: hidden;
                    background: #0d0d0f;
                    border: 1px solid #222;
                }

                .yandex-pvz-map [class*="-ground-pane"] {
                    filter: grayscale(100%) !important;
                    -webkit-filter: grayscale(100%) !important;
                }
                .yandex-pvz-city-wrap { position: relative; }

                .yandex-pvz-city-results {
                    position: absolute;
                    top: calc(100% + 6px);
                    left: 0;
                    right: 0;
                    background: #1a1a1d;
                    border: 1px solid #2a2a2e;
                    border-radius: 12px;
                    max-height: 260px;
                    overflow-y: auto;
                    z-index: 1000;
                    display: none;
                    box-shadow: 0 18px 40px -14px rgba(0,0,0,0.8);
                }

                .yandex-pvz-city-results.open { display: block; }

                .yandex-pvz-city-item {
                    padding: 11px 15px;
                    cursor: pointer;
                    transition: 0.15s;
                    font-size: 14.5px;
                    color: #d5dae8;
                }

                .yandex-pvz-city-item:hover,
                .yandex-pvz-city-item.active {
                    background: #1f2330;
                    color: #fff;
                }

                .yandex-pvz-city-item .match {
                    color: #FF4112;
                    font-weight: 700;
                }

                .yandex-pvz-city-empty {
                    padding: 16px;
                    text-align: center;
                    color: #888;
                    font-size: 14px;
                }

                .yandex-pvz-popup {
                    min-width: 220px;
                    color: #333;
                    padding: 8px;
                }

                .yandex-pvz-popup-title {
                    font-weight: 700;
                    font-size: 15px;
                    margin-bottom: 6px;
                    color: #111;
                }

                .yandex-pvz-popup-address {
                    font-size: 13px;
                    color: #444;
                    margin-bottom: 4px;
                    line-height: 1.4;
                }

                .yandex-pvz-popup-hours {
                    font-size: 12px;
                    color: #666;
                    margin-bottom: 4px;
                    line-height: 1.4;
                }

                .yandex-pvz-popup-btn {
                    display: inline-block;
                    margin-top: 10px;
                    padding: 8px 18px;
                    background: #FF4112;
                    color: #fff;
                    text-decoration: none;
                    border-radius: 8px;
                    font-size: 13px;
                    font-weight: 600;
                    border: none;
                    cursor: pointer;
                    transition: background 0.2s;
                    width: 100%;
                    text-align: center;
                    box-sizing: border-box;
                }

                .yandex-pvz-popup-btn:hover {
                    background: #e63900;
                }

                @media (max-width: 768px) {
                    .yandex-pvz-container {
                        padding: 16px;
                        border-radius: 12px;
                        border: none;
                        box-shadow: none;
                        margin: 0 -16px 24px -16px;
                    }

                    .yandex-pvz-title {
                        font-size: 16px;
                    }

                    .yandex-pvz-map {
                        height: 350px;
                        border-radius: 8px;
                    }

                    .yandex-pvz-selected-header {
                        flex-direction: column;
                        gap: 8px;
                    }

                    .yandex-pvz-reset-btn {
                        align-self: flex-start;
                        padding: 8px 16px;
                        font-size: 14px;
                    }
                }

                @media (max-width: 480px) {
                    .yandex-pvz-container {
                        padding: 12px;
                        margin: 0 -12px 20px -12px;
                    }

                    .yandex-pvz-map {
                        height: 300px;
                    }

                    .yandex-pvz-selected {
                        padding: 12px;
                    }
                }
            ');
wp_add_inline_style('yandex-pvz-style', '
    @media (max-width: 768px) {
        #yandex-map-checkout {
            height: 460px;
            height: clamp(360px, 60svh, 540px);
        }

        #yandex-map-checkout .yandex-pvz-popup {
            box-sizing: border-box;
            width: 100%;
            min-width: 0 !important;
            padding: 8px 12px 10px !important;
            white-space: normal;
            overflow-wrap: anywhere;
        }

        /* Логотип уже есть над картой. В карточке важнее адрес и кнопка. */
        #yandex-map-checkout .yandex-pvz-popup-logo {
            display: none;
        }

        #yandex-map-checkout .yandex-pvz-popup-address {
            font-size: 16px !important;
            font-weight: 600;
            line-height: 1.35 !important;
        }

        #yandex-map-checkout .yandex-pvz-popup-hours {
            font-size: 13px !important;
            line-height: 1.35 !important;
        }

        #yandex-map-checkout .yandex-pvz-popup-eta {
            margin: 6px 0 !important;
            font-size: 14px !important;
        }

        #yandex-map-checkout .yandex-pvz-popup-btn {
            display: block !important;
            width: 100%;
            min-height: 44px;
            margin-top: 8px !important;
            padding: 10px 12px !important;
            font-size: 15px !important;
        }
    }
');
            wp_register_script('yandex-pvz-script', '', ['jquery'], '2.9', true);
            wp_enqueue_script('yandex-pvz-script');

            wp_localize_script('yandex-pvz-script', 'yandex_pvz_ajax', [
                'ajax_url' => admin_url('admin-ajax.php'),
                'api_key'  => $api_key,
                'cities'   => array_values($cities),
                'eta_nonce' => wp_create_nonce('ydp_get_eta'),
            ]);

            wp_add_inline_script(
                'yandex-pvz-script',
                'window.YD_LOGO_MARKET = ' . wp_json_encode(
                    plugins_url( 'assets/pvz-ja-market-dostavka-do-punkta-vydachi-logo.png', __FILE__ )
                ) . ';',
                'before'
            );
            wp_add_inline_script('yandex-pvz-script', $this->get_inline_js(), 'after');
        }

        private function get_inline_js() {
            return <<<'JS'
(function($){
    var yandexMapInstance = null;
    var yandexClusterer = null;
    var yandexMapInited = false;
    var yandexApiLoading = false;
    var allPlacemarks = [];
    var currentCity = '';
    var searchDebounceTimer = null;

    function escapeHtml(str) {
        if (!str) return '';
        return String(str).replace(/[&<>"']/g, function(m) {
            switch (m) {
                case '&': return '&amp;';
                case '<': return '&lt;';
                case '>': return '&gt;';
                case '"': return '&quot;';
                case "'": return '&#39;';
                default: return m;
            }
        });
    }

    function jsStringEscape(str) {
        return String(str || '')
            .replace(/\\/g, '\\\\')
            .replace(/'/g, "\\'")
            .replace(/\r?\n/g, ' ');
    }

    function normalizeCity(value) {
        return String(value || '').trim().toLowerCase();
    }

    function loadYandexMapsApi(callback) {
        if (typeof ymaps !== 'undefined') { callback(); return; }
        if (!yandex_pvz_ajax.api_key) return;

        if (yandexApiLoading) {
            var wait = setInterval(function() {
                if (typeof ymaps !== 'undefined') {
                    clearInterval(wait);
                    callback();
                }
            }, 200);
            return;
        }

        yandexApiLoading = true;
        var script = document.createElement('script');
        script.src = 'https://api-maps.yandex.ru/2.1/?apikey=' + encodeURIComponent(yandex_pvz_ajax.api_key) + '&lang=ru_RU';
        script.async = true;
        script.onload = function() { yandexApiLoading = false; callback(); };
        script.onerror = function() { yandexApiLoading = false; };
        document.head.appendChild(script);
    }

    function formatWorkHours(raw) {
        if (!raw) return '';
        var parts = raw.split(';').map(function(p) { return p.trim(); }).filter(Boolean);
        if (parts.length === 0) return raw;

        var times = parts.map(function(p) {
            var match = p.match(/:\s*(.+)/);
            return match ? match[1].trim() : '';
        }).filter(Boolean);

        var allSame = times.length >= 5 && times.every(function(t) { return t === times[0]; });
        if (allSame) return 'Ежедневно: ' + times[0];

        var days = ['Пн', 'Вт', 'Ср', 'Чт', 'Пт', 'Сб', 'Вс'];
        var schedule = {};

        parts.forEach(function(p) {
            var match = p.match(/^([\w,]+):\s*(.+)/);
            if (!match) return;
            var dayList = match[1].split(',');
            var time = match[2].trim();
            dayList.forEach(function(d) {
                d = d.trim();
                if (days.indexOf(d) >= 0) schedule[d] = time;
            });
        });

        var groups = {};
        days.forEach(function(d) {
            if (schedule[d]) {
                if (!groups[schedule[d]]) groups[schedule[d]] = [];
                groups[schedule[d]].push(d);
            }
        });

        var result = [];
        for (var time in groups) {
            var dayArr = groups[time];
            if (dayArr.length === 1) {
                result.push(dayArr[0] + ': ' + time);
            } else if (dayArr.length >= 3 && dayArr.length === days.indexOf(dayArr[dayArr.length-1]) - days.indexOf(dayArr[0]) + 1) {
                result.push(dayArr[0] + '–' + dayArr[dayArr.length - 1] + ': ' + time);
            } else {
                result.push(dayArr.join(', ') + ': ' + time);
            }
        }

        return result.join('; ');
    }

    /* ===== ТОКЕНИЗАЦИЯ И НЕЧЁТКИЙ ПОИСК ===== */
    var STOP_WORDS = {
        'ул': 1, 'улица': 1, 'улице': 1, 'улицу': 1, 'улицы': 1,
        'пр': 1, 'пр-т': 1, 'пр-кт': 1, 'просп': 1, 'проспект': 1,
        'пер': 1, 'переулок': 1, 'переулке': 1,
        'ш': 1, 'шоссе': 1,
        'б-р': 1, 'бульвар': 1,
        'наб': 1, 'набережная': 1,
        'пл': 1, 'площадь': 1,
        'проезд': 1, 'проезде': 1, 'проезда': 1,
        'аллея': 1, 'аллее': 1,
        'туп': 1, 'тупик': 1,
        'тракт': 1,
        'д': 1, 'дом': 1, 'корп': 1, 'корпус': 1, 'стр': 1, 'строение': 1,
        'кв': 1, 'квартира': 1, 'офис': 1, 'помещение': 1,
        'им': 1, 'имени': 1,
        'г': 1, 'город': 1,
        'п': 1, 'пос': 1, 'поселок': 1, 'посёлок': 1,
        'с': 1, 'село': 1, 'ст': 1, 'станица': 1,
        'обл': 1, 'область': 1, 'об-ть': 1,
        'р-н': 1, 'район': 1, 'р-он': 1,
        'мкр': 1, 'микрорайон': 1,
        'рп': 1, 'нп': 1,
        'я': 1
    };

    function tokenize(str) {
        return String(str || '')
            .toLowerCase()
            .replace(/ё/g, 'е')
            .replace(/[.,;:!?"'`()\[\]{}\/\\|<>@#$%^&*+=~_—–]+/g, ' ')
            .replace(/-/g, ' ')
            .split(/\s+/)
            .filter(function(t) {
                if (!t) return false;
                if (STOP_WORDS[t]) return false;
                return true;
            });
    }

    function matchesTokens(haystack, queryTokens) {
        if (!queryTokens.length) return true;

        var hayTokens = tokenize(haystack);
        if (!hayTokens.length) return false;

        for (var i = 0; i < queryTokens.length; i++) {
            var q = queryTokens[i];
            var found = false;
            for (var j = 0; j < hayTokens.length; j++) {
                if (hayTokens[j].indexOf(q) === 0) {
                    found = true;
                    break;
                }
            }
            if (!found) return false;
        }

        return true;
    }

    function scoreMatch(haystack, queryTokens) {
        if (!queryTokens.length) return 0;
        var hayTokens = tokenize(haystack);
        var score = 0;
        queryTokens.forEach(function(q) {
            for (var j = 0; j < hayTokens.length; j++) {
                if (hayTokens[j].indexOf(q) === 0) {
                    score += (hayTokens[j] === q) ? 3 : 1;
                    break;
                }
            }
        });
        return score;
    }

    /* ===== ВЫБОР МЕТОДА ДОСТАВКИ ===== */
    function getChosenShippingMethod() {
        var $checked = $('input[name^="shipping_method"]:checked');
        if (!$checked.length) return '';
        return $checked.val() || '';
    }

    function isYandexShippingChosen() {
        return getChosenShippingMethod().indexOf('yandex_delivery_pvz') !== -1;
    }

    /* ===== КАРТА ПВЗ ===== */
    function shouldShowMap() {
        if ($('#yandex-pvz-block-wrapper').children().length === 0) return false;

        var $radioButtons = $('input[name="club_delivery_method"]');
        if ($radioButtons.length > 0 && $radioButtons.filter(':checked').val() === 'pickup') {
            return false;
        }

        return true;
    }

    window.yandexSelectPVZ = function(id, title, address, hours, city) {
        $('#yandex_pvz_id').val(id).trigger('change');
        $('#yandex_pvz_title').val(title).trigger('change');
        $('#yandex_pvz_address').val(address).trigger('change');

        $('#yandex-pvz-selected-address').text(address);

        if (hours) {
            $('#yandex-pvz-selected-hours').text(formatWorkHours(hours)).show();
        } else {
            $('#yandex-pvz-selected-hours').hide();
        }

        $('#yandex-pvz-selected').show();

        if (city) {
            $('#billing_city').val(city).trigger('change');
        }

        $(document.body).trigger('update_checkout');

        if (yandexMapInstance) {
            yandexMapInstance.balloon.close();
        }
    };

    window.yandexResetPVZ = function() {
        $('#yandex_pvz_id').val('').trigger('change');
        $('#yandex_pvz_title').val('').trigger('change');
        $('#yandex_pvz_address').val('').trigger('change');

        $('#yandex-pvz-selected').hide();
        $('#yandex-pvz-selected-address').text('');
        $('#yandex-pvz-selected-hours').text('');

        $(document.body).trigger('update_checkout');

        if (yandexMapInstance) {
            yandexMapInstance.balloon.close();
        }
    };
/* ===== СРОК ДОСТАВКИ: БАЛУН И ВЫБРАННЫЙ ПВЗ ===== */
var etaCache = Object.create(null);      // Успешный срок по городу
var etaPending = Object.create(null);    // Выполняющийся запрос по городу
var etaMiss = Object.create(null);       // Короткий кеш ошибки по ПВЗ
var etaGroupById = Object.create(null);  // ID точки → ключ города
var etaUnavailable = 'Срок доставки пока недоступен.';

function rememberEtaGroup(pvz) {
    var id = String(pvz.id);
    var city = normalizeCity(pvz.city).replace(/\s+/g, ' ');
    var region = normalizeCity(pvz.region).replace(/\s+/g, ' ');

    etaGroupById[id] = city && region
        ? JSON.stringify(['city', region, city])
        : JSON.stringify(['pvz', id]);
}

function getPvzEta(id) {
    id = String(id);
    var key = etaGroupById[id] || JSON.stringify(['pvz', id]);
    var now = Date.now();

    function ready(text) {
        return $.Deferred().resolve(text).promise();
    }

    if (etaCache[key] && etaCache[key].until > now) {
        return ready(etaCache[key].text);
    }

    if (etaMiss[id] && etaMiss[id].until > now) {
        return ready(etaMiss[id].text);
    }

    var pending = etaPending[key];

    if (pending) {
        if (pending.id === id) return pending.promise;

        // Другой ПВЗ этого города уже считает срок.
        // При успехе берём его дату. Если интервалов у той точки нет,
        // даём текущей точке возможность получить собственный прогноз.
        return pending.promise.then(function() {
            return getPvzEta(id);
        });
    }

    var result = $.Deferred();
    var promise = result.promise();
    etaPending[key] = { id: id, promise: promise };

    function finish(text, success) {
        if (success) {
            etaCache[key] = { text: text, until: Date.now() + 5 * 60 * 1000 };
        } else {
            etaMiss[id] = { text: text, until: Date.now() + 15000 };
        }

        delete etaPending[key];
        result.resolve(text);
    }

    $.ajax({
        url: yandex_pvz_ajax.ajax_url,
        type: 'POST',
        dataType: 'json',
        timeout: 12000,
        data: {
            action: 'ydp_get_eta',
            nonce: yandex_pvz_ajax.eta_nonce,
            pvz_id: id
        }
    }).done(function(response) {
        var data = (response && response.data) || {};

        if (response && response.success && data.text) {
            finish(data.text, true);
        } else {
            finish(data.message || etaUnavailable, false);
        }
    }).fail(function() {
        finish(etaUnavailable, false);
    });

    return promise;
}

/* После нажатия «Выбрать этот пункт» выводим тот же срок под адресом. */
$(document).on('change', '#yandex_pvz_id', function() {
    var id = String($(this).val() || '');
    var $eta = $('#yandex-pvz-eta');

    if (!id) {
        $eta.empty().hide();
        return;
    }

    $eta.text('Уточняем срок доставки…').show();

    getPvzEta(id).done(function(text) {
        // Пока шёл запрос, покупатель мог выбрать другую точку или самовывоз.
        if (String($('#yandex_pvz_id').val() || '') === id) {
            $eta.text(text).show();
        }
    });
});

/*
 * Яндекс Карты сами вставляют HTML балуна в страницу.
 * Следим за появлением нашей строки и запрашиваем срок только тогда,
 * когда она становится видимой. Работает и при открытии точки из поиска.
 */
$(function() {
    if (!document.getElementById('yandex-map-checkout')) return;

    var selector = '.yandex-pvz-popup-eta[data-pvz-id]';

    function fillBalloon(el) {
        var id = el.getAttribute('data-pvz-id');
        if (!id) return;

        getPvzEta(id).done(function(text) {
            if (el.isConnected && el.getAttribute('data-pvz-id') === id) {
                el.textContent = text;
            }
        });
    }

    var visible = window.IntersectionObserver
        ? new IntersectionObserver(function(entries) {
            entries.forEach(function(entry) {
                if (!entry.isIntersecting) return;
                visible.unobserve(entry.target);
                fillBalloon(entry.target);
            });
        })
        : null;

    function visit(node, fn) {
        if (node.nodeType !== 1) return;
        if (node.matches(selector)) fn(node);
        node.querySelectorAll(selector).forEach(fn);
    }

    function watch(el) {
        if (visible) visible.observe(el);
        else fillBalloon(el);
    }

    var observer = new MutationObserver(function(changes) {
        changes.forEach(function(change) {
            if (visible) {
                change.removedNodes.forEach(function(node) {
                    visit(node, function(el) { visible.unobserve(el); });
                });
            }
            change.addedNodes.forEach(function(node) {
                visit(node, watch);
            });
        });
    });

    observer.observe(document.body, { childList: true, subtree: true });
    document.querySelectorAll(selector).forEach(watch);
});
    /* ===== SVG-ИКОНКА (одна, оранжевая) ===== */
    var PIN_DEFAULT_SVG = '<svg width="60" height="68" viewBox="0 0 60 68" xmlns="http://www.w3.org/2000/svg">' +
        '<defs>' +
        '<path d="M23.51 51.523a.5.5 0 0 1-.5.477c-.29 0-.51-.21-.52-.477-.145-3.168-1.756-5.217-4.832-6.147C7.53 42.968 0 33.863 0 23 0 10.297 10.297 0 23 0s23 10.297 23 23c0 10.863-7.53 19.968-17.658 22.376-3.076.93-4.687 2.98-4.83 6.147z" id="b"/>' +
        '<filter x="-21.7%" y="-15.4%" width="143.5%" height="138.5%" filterUnits="objectBoundingBox" id="a">' +
        '<feGaussianBlur in="SourceGraphic" stdDeviation="3"/>' +
        '<feOffset dy="2"/>' +
        '<feComponentTransfer><feFuncA type="linear" slope=".3"/></feComponentTransfer>' +
        '</filter>' +
        '</defs>' +
        '<g fill="none" fill-rule="evenodd">' +
        '<g fill-rule="nonzero" transform="translate(7 5)" fill="#FF4112">' +
        '<use filter="url(#a)" href="#b"/>' +
        '<use href="#b"/>' +
        '</g>' +
        '<path d="M30 68c-2.21 0-4-1.79-4-4s1.79-4 4-4 4 1.79 4 4-1.79 4-4 4z" fill="#fff"/>' +
        '<path d="M30 66a2 2 0 1 0 .001-3.999A2 2 0 0 0 30 66z" fill="#FF4112"/>' +
        '<g transform="translate(18 16)">' +
        '<path d="M16 4a4 4 0 1 0-8 0v1h1V4c0-1.105 1-2.6 3-2.6s3 1.495 3 2.6v1h1V4z" fill="#FF4112"/>' +
        '<path fill-rule="evenodd" clip-rule="evenodd" d="M2.998 6.802c.001-.283.002-.424.057-.53a.499.499 0 0 1 .218-.218C3.38 6 3.52 6 3.8 6h16.4c.28 0 .42 0 .527.054.094.048.17.124.218.218.055.106.056.247.057.53.04 8.25.678 13.543.949 15.427.04.277.06.415.023.527a.497.497 0 0 1-.18.245c-.094.07-.227.093-.492.139-1.598.275-5.45.86-9.302.86-3.852 0-7.704-.585-9.302-.86-.265-.046-.398-.069-.493-.139a.498.498 0 0 1-.179-.245c-.037-.112-.017-.25.023-.527.271-1.884.91-7.177.95-15.427zM9 8.5a.5.5 0 0 0-.5-.5h-1a.5.5 0 1 0 0 1H8v.5a4 4 0 0 0 8 0V9h.5a.5.5 0 1 0 0-1h-1a.5.5 0 0 0-.5.5V9c0 1.38-1 3-3 3s-3-1.62-3-3v-.5z" fill="#fff"/>' +
        '</g></g></svg>';

    /* ===== СОЗДАНИЕ ПЛЕЙСМАРКА ===== */
    function buildPlacemarkFromPvz(pvz) {
        if (!pvz) return null;
        if (typeof ymaps === 'undefined') return null;

        var lat = parseFloat(pvz.latitude);
        var lng = parseFloat(pvz.longitude);
        if (isNaN(lat) || isNaN(lng)) return null;
        rememberEtaGroup(pvz); 

        var safeId = jsStringEscape(pvz.id);
        var safeTitle = jsStringEscape(pvz.title);
        var safeAddress = jsStringEscape(pvz.address);
        var safeHours = jsStringEscape(pvz.work_hours || '');
        var safeCity = jsStringEscape(pvz.city || '');

        var popupContent =
            '<div class="yandex-pvz-popup" style="padding: 8px; min-width: 220px; color: #333;">' +
            '<div class="yandex-pvz-popup-logo" style="margin-bottom: 8px; text-align: center;">' +
            '<img src="' + window.YD_LOGO_MARKET + '" alt="Яндекс Маркет" style="height: 24px; width: auto; display: inline-block;">' +
            '</div>' +
            '<div class="yandex-pvz-popup-address" style="font-size: 13px; color: #444; margin-bottom: 4px; line-height: 1.4;">' + escapeHtml(pvz.address) + '</div>' +
            (pvz.work_hours ? '<div class="yandex-pvz-popup-hours" style="font-size: 12px; color: #666; margin-bottom: 4px; line-height: 1.4;">' + escapeHtml(formatWorkHours(pvz.work_hours)) + '</div>' : '') +
            '<div class="yandex-pvz-popup-eta" data-pvz-id="' + escapeHtml(pvz.id) + '" ' +
    'role="status" aria-live="polite" ' +
    'style="margin:6px 0; font-size:13px; font-weight:600; color:#333;">' +
    'Уточняем срок доставки…' +
'</div>' +
            '<button class="yandex-pvz-popup-btn" onclick="yandexSelectPVZ(\'' + safeId + '\', \'' + safeTitle + '\', \'' + safeAddress + '\', \'' + safeHours + '\', \'' + safeCity + '\'); return false;" style="display: inline-block; margin-top: 10px; padding: 8px 18px; background: #FF4112; color: #fff; text-decoration: none; border-radius: 8px; font-size: 13px; font-weight: 600; border: none; cursor: pointer; transition: background 0.2s; width: 100%; text-align: center; box-sizing: border-box;">Выбрать этот пункт</button>' +
            '</div>';

        var placemark = new ymaps.Placemark(
            [lat, lng],
            { balloonContent: popupContent, hintContent: pvz.title },
            {
            // На телефоне — нижняя панель карты вместо узкого плавающего балуна.
balloonPanelMaxMapArea: window.matchMedia('(max-width: 768px)').matches
    ? Infinity
    : 0,
                iconLayout: 'default#image',
                iconImageHref: 'data:image/svg+xml,' + encodeURIComponent(PIN_DEFAULT_SVG),
                iconImageSize: [60, 68],
                iconImageOffset: [-30, -68]
            }
        );

        try {
            placemark.properties.set('pvzId', String(pvz.id));
        } catch (e) {}

        return placemark;
    }

    function renderPlacemarksFromList(list) {
        if (!yandexClusterer) return;
        yandexClusterer.removeAll();
        allPlacemarks = [];

        list.forEach(function(pvz) {
            var placemark = buildPlacemarkFromPvz(pvz);
            if (!placemark) return;
            allPlacemarks.push({ city: normalizeCity(pvz.city), placemark: placemark });
        });

        var placemarks = allPlacemarks.map(function(item) { return item.placemark; });
        if (!placemarks.length) return;

        yandexClusterer.add(placemarks);

        try {
            var bounds = yandexClusterer.getBounds();
            if (bounds) {
                yandexMapInstance.setBounds(bounds, { checkZoomRange: true, zoomMargin: 30 });
            }
        } catch (e) {}
    }

    function filterMapByCity(city) {
        currentCity = city || '';
        loadPVZ(currentCity);
    }

    /* ===== ФОКУС НА ПВЗ С ФОЛБЭКОМ ===== */
    function focusPvzBalloon(pvz) {
        if (!yandexMapInstance || !yandexClusterer) return;
        if (!pvz) return;

        var lat = parseFloat(pvz.latitude);
        var lng = parseFloat(pvz.longitude);
        if (isNaN(lat) || isNaN(lng)) return;

        yandexClusterer.removeAll();
        yandexClusterer.add(allPlacemarks.map(function(x){ return x.placemark; }));

        var target = null;
        for (var i = 0; i < allPlacemarks.length; i++) {
            var c = allPlacemarks[i].placemark.geometry.getCoordinates();
            if (Math.abs(c[0] - lat) < 1e-6 && Math.abs(c[1] - lng) < 1e-6) {
                target = allPlacemarks[i].placemark;
                break;
            }
        }

        // Фолбэк: плейсмарка нет — ищем по pvzId или создаём на лету
        if (!target) {
            var alreadyAdded = false;
            for (var k = 0; k < allPlacemarks.length; k++) {
                try {
                    if (String(allPlacemarks[k].placemark.properties.get('pvzId')) === String(pvz.id)) {
                        alreadyAdded = true;
                        target = allPlacemarks[k].placemark;
                        break;
                    }
                } catch (e) {}
            }

            if (!alreadyAdded) {
                target = buildPlacemarkFromPvz(pvz);
                if (!target) return;

                allPlacemarks.push({
                    city: normalizeCity(pvz.city),
                    placemark: target
                });

                yandexClusterer.add(target);
            }
        }

        if (!target) return;

        function tryOpenBalloon(attemptsLeft) {
            var state = yandexClusterer.getObjectState(target);

            if (state && state.isClustered) {
                if (attemptsLeft <= 0) {
                    try {
                        if (state.cluster) state.cluster.balloon.open();
                    } catch (e) {}
                    return;
                }

                var currentZoom = yandexMapInstance.getZoom();
                var p = yandexMapInstance.setCenter([lat, lng], Math.min(currentZoom + 2, 19), { duration: 250 });

                if (p && typeof p.then === 'function') {
                    p.then(function() {
                        setTimeout(function() { tryOpenBalloon(attemptsLeft - 1); }, 100);
                    });
                } else {
                    setTimeout(function() { tryOpenBalloon(attemptsLeft - 1); }, 400);
                }
                return;
            }

            try {
                target.balloon.open();
            } catch (e) {}
        }

        var movePromise = yandexMapInstance.setCenter([lat, lng], 17, { duration: 300 });

        if (movePromise && typeof movePromise.then === 'function') {
            movePromise.then(function() {
                setTimeout(function() { tryOpenBalloon(3); }, 200);
            });
        } else {
            setTimeout(function() { tryOpenBalloon(3); }, 600);
        }
    }

    /* ===== АВТОКОМПЛИТ ===== */
    function initAddressAutocomplete() {
        var $city = $('#billing_city');
        if (!$city.length) return;
        if ($city.data('ydr-autocomplete')) return;
        $city.data('ydr-autocomplete', true);

        $city.wrap('<div class="yandex-pvz-city-wrap"></div>');
        $city.after('<div class="yandex-pvz-city-results" id="yandex-city-results"></div>');

        // Жёстко давим автокомплит браузера (Chrome/Firefox/Safari/1Password/LastPass)
        function killAutocomplete() {
            $city.attr({
                'autocomplete':      'new-password',
                'autocorrect':       'off',
                'autocapitalize':    'off',
                'spellcheck':        'false',
                'data-lpignore':     'true',
                'data-form-type':    'other',
                'data-1p-ignore':    'true',
                'aria-autocomplete': 'none'
            });
            // name ломаем рандомом — Chrome не узнаёт поле
            //if (!$city.attr('name') || $city.attr('name').indexOf('noac_') === -1) {
              //  $city.attr('name', 'ydr_billing_city_noac_' + Math.floor(Math.random() * 9000 + 1000));
            //}
        }
        killAutocomplete();

        var $results = $('#yandex-city-results');
        var activeIndex = -1;
        var currentItems = [];

        function escapeRegex(str) {
            return String(str).replace(/[.*+?^${}()|[\]\\]/g, '\\$&');
        }

        function fetchPvzSuggestions(term, callback) {
            $.ajax({
                url: yandex_pvz_ajax.ajax_url,
                type: 'POST',
                dataType: 'json',
                data: { action: 'yandex_search_pvz', term: term },
                success: function(rows) { callback(rows || []); },
                error: function() { callback([]); }
            });
        }

        function buildCitySuggestions(term) {
            var queryTokens = tokenize(term);
            var out = [];
            var seen = {};

            var cities = yandex_pvz_ajax.cities || [];
            cities.forEach(function(c) {
                if (queryTokens.length && !matchesTokens(c, queryTokens)) return;

                var key = c.toLowerCase();
                if (seen[key]) return;
                seen[key] = true;

                out.push({
                    type: 'city',
                    value: c,
                    label: c,
                    pvz: null,
                    score: 1000 + scoreMatch(c, queryTokens)
                });
            });

            // Если поиск пустой — сохраняем порядок из PHP (по количеству ПВЗ)
if (queryTokens.length) {
    out.sort(function(a, b) { return (b.score || 0) - (a.score || 0); });
}
            return out.slice(0, 20);
        }

        function highlightTokens(text, queryTokens) {
            var safe = escapeHtml(text);
            if (!queryTokens || !queryTokens.length) return safe;

            queryTokens.forEach(function(q) {
                if (!q) return;
                try {
                    var re = new RegExp('(' + escapeRegex(q) + ')', 'gi');
                    safe = safe.replace(re, '<span class="match">$1</span>');
                } catch (e) {}
            });
            return safe;
        }

        function paintResults(items, term) {
            currentItems = items;
            var queryTokens = tokenize(term);

            if (!currentItems.length) {
                $results.html('<div class="yandex-pvz-city-empty">Ничего не найдено</div>');
                $results.addClass('open');
                activeIndex = -1;
                return;
            }

var html = '';
currentItems.forEach(function(item, idx) {
    var display = highlightTokens(item.label, queryTokens);
    var sub = '';
    if (item.type === 'pvz' && item.pvz.city && item.pvz.city !== item.label) {
        sub = '<div class="yandex-pvz-city-sub">' + escapeHtml(item.pvz.city) + '</div>';
    }
    html += '<div class="yandex-pvz-city-item" data-index="' + idx + '">' +
            '<div class="yandex-pvz-city-main">' + display + '</div>' +
            sub +
            '</div>';
});

// Подсказка внизу списка
html += '<div class="yandex-pvz-city-hint">Показаны популярные города. Начните вводить название, чтобы найти свой</div>';

$results.html(html);
$results.addClass('open');
activeIndex = -1;
        }

        function renderResults(term) {
            var raw = String(term || '').trim();
            var cityItems = buildCitySuggestions(raw);

            paintResults(cityItems, raw);

            if (searchDebounceTimer) clearTimeout(searchDebounceTimer);
            if (raw.length < 2) return;

            searchDebounceTimer = setTimeout(function() {
                fetchPvzSuggestions(raw, function(rows) {
                    var pvzItems = rows.map(function(pvz) {
                        return {
                            type: 'pvz',
                            value: pvz.address || pvz.title,
                            label: pvz.address || pvz.title,
                            pvz: pvz,
                            score: 0
                        };
                    });
                    paintResults(cityItems.concat(pvzItems), raw);
                });
            }, 300);
        }

        function selectItem(item) {
            if (!item) return;

            if (item.type === 'city') {
                $city.val(item.value).trigger('change');
                $results.removeClass('open');
                filterMapByCity(item.value);
                return;
            }

            if (item.type === 'pvz' && item.pvz) {
                var pvz = item.pvz;
                $city.val(pvz.address || pvz.title || '').trigger('change');
                $results.removeClass('open');

                var lat = parseFloat(pvz.latitude);
                var lng = parseFloat(pvz.longitude);
                if (isNaN(lat) || isNaN(lng) || !yandexMapInstance) return;

                var pvzCity = pvz.city || '';

                if (pvzCity && normalizeCity(pvzCity) !== normalizeCity(currentCity)) {
                    currentCity = pvzCity;
                    $.ajax({
                        url: yandex_pvz_ajax.ajax_url,
                        type: 'POST',
                        dataType: 'json',
                        data: { action: 'yandex_get_pvz', city: pvzCity },
                        success: function(pvzList) {
                            renderPlacemarksFromList(pvzList || []);
                            setTimeout(function() { focusPvzBalloon(pvz); }, 150);
                        },
                        error: function() {
                            setTimeout(function() { focusPvzBalloon(pvz); }, 150);
                        }
                    });
                } else {
                    focusPvzBalloon(pvz);
                }
            }
        }

        $results.on('click', '.yandex-pvz-city-item', function() {
            var idx = parseInt($(this).data('index'), 10);
            selectItem(currentItems[idx]);
        });

        $city.on('input focus', function() {
            renderResults($(this).val());
        });

        $city.on('keydown', function(e) {
            var $items = $results.find('.yandex-pvz-city-item');

            if (!$results.hasClass('open')) {
                if (e.key === 'ArrowDown' || e.key === 'Enter') {
                    e.preventDefault();
                    renderResults($(this).val());
                }
                return;
            }

            if (e.key === 'ArrowDown') {
                e.preventDefault();
                activeIndex = Math.min(activeIndex + 1, $items.length - 1);
                updateActive($items);
            } else if (e.key === 'ArrowUp') {
                e.preventDefault();
                activeIndex = Math.max(activeIndex - 1, 0);
                updateActive($items);
            } else if (e.key === 'Enter' && activeIndex >= 0) {
                e.preventDefault();
                selectItem(currentItems[activeIndex]);
            } else if (e.key === 'Escape') {
                $results.removeClass('open');
                activeIndex = -1;
            }
        });

        function updateActive($items) {
            $items.removeClass('active');
            if (activeIndex >= 0 && $items.eq(activeIndex).length) {
                $items.eq(activeIndex).addClass('active');
                var el = $items.eq(activeIndex)[0];
                if (el.scrollIntoView) el.scrollIntoView({ block: 'nearest' });
            }
        }

        $(document).on('click.ydrCityClose', function(e) {
            if (!$(e.target).closest('.yandex-pvz-city-wrap').length) {
                $results.removeClass('open');
            }
        });

        // WooCommerce / сторонние скрипты иногда перезаписывают name — следим
        var nameGuard = setInterval(killAutocomplete, 1500);
        $city.one('remove', function() { clearInterval(nameGuard); });
        // Если поле уже заполнено (автозаполнение браузера, возврат на страницу) —
// показываем результаты сразу, чтобы пользователь видел, что поиск работает
var preValue = $.trim($city.val());
if (preValue.length >= 2) {
    setTimeout(function() {
        renderResults(preValue);
    }, 300);
}
        
    }

    function loadPVZ(city) {
        if (!city) {
            if (yandexClusterer) yandexClusterer.removeAll();
            allPlacemarks = [];
            return;
        }

        $.ajax({
            url: yandex_pvz_ajax.ajax_url,
            type: 'POST',
            dataType: 'json',
            data: { action: 'yandex_get_pvz', city: city },
            success: function(pvzList) {
                renderPlacemarksFromList(pvzList || []);
            },
            error: function(xhr) {}
        });
    }

    function initYandexMap() {
        loadYandexMapsApi(function() {
            if (typeof ymaps === 'undefined') return;

            ymaps.ready(function() {
                var container = document.getElementById('yandex-map-checkout');
                if (!container) return;

                try {
                    if (yandexMapInstance) yandexMapInstance.destroy();
                } catch(e) {}

                yandexMapInstance = new ymaps.Map('yandex-map-checkout', {
                    center: [55.7558, 37.6173],
                    zoom: 5,
                    controls: ['zoomControl']
                });

                yandexClusterer = new ymaps.Clusterer({
                    gridSize: 64,
                    clusterDisableClickZoom: false,
                    clusterIcons: [{
                        href: 'data:image/svg+xml;base64,' + btoa(
                            '<svg width="48" height="48" viewBox="0 0 48 48" xmlns="http://www.w3.org/2000/svg">' +
                            '<circle cx="24" cy="24" r="24" fill="#FF4112"/>' +
                            '<circle cx="24" cy="24" r="20" fill="white"/>' +
                            '</svg>'
                        ),
                        size: [48, 48],
                        offset: [-24, -24]
                    }],
                    clusterNumbers: [10, 100],
                    clusterIconContentLayout: ymaps.templateLayoutFactory.createClass(
                        '<div style="background:#FF4112;color:#fff;font-weight:bold;font-size:14px;border-radius:50%;width:48px;height:48px;line-height:48px;text-align:center;border:3px solid #fff;box-shadow:0 2px 8px rgba(255,65,18,0.4);">{{ properties.geoObjects.length }}</div>'
                    )
                });

                yandexMapInstance.geoObjects.add(yandexClusterer);
                if (currentCity) loadPVZ(currentCity);
            });
        });
    }

    function movePvzBlock() {
        var $cityField = $('#billing_city_field');
        var $pvzBlock = $('#yandex-pvz-block-wrapper');

        if ($cityField.length && $pvzBlock.length) {
            $pvzBlock.insertAfter($cityField);
            $pvzBlock.show();
        }
    }

    function showMap() {
        if (!shouldShowMap()) {
            $('#yandex-pvz-block-wrapper').hide();
            $('#yandex_pvz_id').val('');
            $('#yandex_pvz_title').val('');
            $('#yandex_pvz_address').val('');
            $('#yandex-pvz-selected').hide();
            return;
        }

        movePvzBlock();
        if (!yandexMapInited) {
            yandexMapInited = true;
            setTimeout(initYandexMap, 300);
        }
    }

    function autoSelectShipping() {
        var radio = $('input[name^="shipping_method"]');
        if (radio.length === 1 && !radio.prop('checked')) {
            radio.prop('checked', true).trigger('change');
        }
    }

    $(document).ready(function() {
        initAddressAutocomplete();
        showMap();
        autoSelectShipping();

        $(document).on('click', '#yandex-pvz-reset-btn', function(e) {
            e.preventDefault();
            window.yandexResetPVZ();
        });

        $(document).on('change', 'input[name="club_delivery_method"]', function() {
            var method = $(this).val();

            if (method === 'pickup') {
                $('#yandex-pvz-block-wrapper').hide();
                $('#yandex_pvz_id').val('').trigger('change');
                $('#yandex_pvz_title').val('').trigger('change');
                $('#yandex_pvz_address').val('').trigger('change');
                $('#yandex-pvz-selected').hide();
            } else {
                showMap();
            }

            $(document.body).trigger('update_checkout');
        });
    });

    $(document.body).on('updated_checkout', function() {
        var $city = $('#billing_city');
        if ($city.length) {
            $city.attr({
                'autocomplete':      'new-password',
                'autocorrect':       'off',
                'autocapitalize':    'off',
                'spellcheck':        'false',
                'data-lpignore':     'true',
                'data-form-type':    'other',
                'data-1p-ignore':    'true',
                'aria-autocomplete': 'none'
            });
        }
        if ($city.length && !$city.data('ydr-autocomplete')) {
            $('.yandex-pvz-city-wrap').each(function() {
                var $wrap = $(this);
                if (!$wrap.find('#billing_city').length) {
                    $wrap.find('.yandex-pvz-city-results').remove();
                    $wrap.contents().unwrap();
                }
            });
            initAddressAutocomplete();
        }

        showMap();
        autoSelectShipping();

        var city = $('#billing_city').val() || '';
        if (city && normalizeCity(city) !== normalizeCity(currentCity)) {
            filterMapByCity(city);
        }
    });

})(jQuery);
JS;
        }

        public function validate() {
    if (!function_exists('WC') || !WC()->session) return;
    
    // Если все товары виртуальные — не требуем выбора ПВЗ
    if ($this->is_cart_virtual_only()) return;

    // Если выбран самовывоз (кубок клуба) — не требуем ПВЗ Яндекс.Доставки
    $club_method = isset($_POST['club_delivery_method']) ? sanitize_text_field(wp_unslash($_POST['club_delivery_method'])) : '';
    if ($club_method === 'pickup') return;

    // Проверяем, есть ли физические товары в корзине
    $has_physical = false;
    foreach (WC()->cart->get_cart() as $cart_item) {
        $product = $cart_item['data'];
        if (!$product->is_virtual()) {
            $has_physical = true;
            break;
        }
    }

    // Если есть физические товары и метод доставки требует ПВЗ — проверяем
    if ($has_physical) {
        // Проверяем выбранный метод доставки
        $chosen_methods = WC()->session->get('chosen_shipping_methods');
        $chosen_method = is_array($chosen_methods) ? reset($chosen_methods) : '';
        
        // Если выбран метод Яндекс.Доставки — требуем ПВЗ
        if (strpos($chosen_method, 'yandex_delivery_pvz') !== false) {
            $pvz_id = isset($_POST['yandex_pvz_id']) ? sanitize_text_field(wp_unslash($_POST['yandex_pvz_id'])) : '';
            if (empty($pvz_id)) {
                wc_add_notice('Выберите пункт выдачи на карте для продолжения оформления заказа', 'error');
            }
        }
    }
}

        public function save_to_order($order, $data) {
            $pvz_id = isset($_POST['yandex_pvz_id']) ? sanitize_text_field(wp_unslash($_POST['yandex_pvz_id'])) : '';
            $pvz_title = isset($_POST['yandex_pvz_title']) ? sanitize_text_field(wp_unslash($_POST['yandex_pvz_title'])) : '';
            $pvz_address = isset($_POST['yandex_pvz_address']) ? sanitize_text_field(wp_unslash($_POST['yandex_pvz_address'])) : '';

            if (!$pvz_id) {
                return;
            }

            global $wpdb;
            $pvz = $wpdb->get_row(
                $wpdb->prepare("SELECT * FROM {$this->table_name} WHERE id = %s", $pvz_id),
                ARRAY_A
            );

            if ($pvz) {
                $pvz_title = $pvz['title'];
                $pvz_address = $pvz['address'];
            }

            $order->update_meta_data('_yandex_pvz_id', $pvz_id);
            $order->update_meta_data('_yandex_pvz_title', $pvz_title);
            $order->update_meta_data('_yandex_pvz_address', $pvz_address);

            if ($pvz_address) {
                $order->set_shipping_address_1($pvz_address);

                if (empty($order->get_billing_address_1())) {
                    $order->set_billing_address_1($pvz_address);
                }
            }
        }

        public function save_order_meta_fallback($order_id) {
            $pvz_id = isset($_POST['yandex_pvz_id']) ? sanitize_text_field(wp_unslash($_POST['yandex_pvz_id'])) : '';
            $pvz_title = isset($_POST['yandex_pvz_title']) ? sanitize_text_field(wp_unslash($_POST['yandex_pvz_title'])) : '';
            $pvz_address = isset($_POST['yandex_pvz_address']) ? sanitize_text_field(wp_unslash($_POST['yandex_pvz_address'])) : '';

            if (!$pvz_id) {
                return;
            }

            update_post_meta($order_id, '_yandex_pvz_id', $pvz_id);
            update_post_meta($order_id, '_yandex_pvz_title', $pvz_title);
            update_post_meta($order_id, '_yandex_pvz_address', $pvz_address);
        }

        public function admin_display($order) {
            $title = $order->get_meta('_yandex_pvz_title');
            $address = $order->get_meta('_yandex_pvz_address');

            if ($title) {
                echo '<p><strong>Яндекс Доставка ПВЗ:</strong><br>' . esc_html($title) . '<br>' . esc_html($address) . '</p>';
            }
        }

        public function email_display($fields, $sent_to_admin, $order) {
            $title = $order->get_meta('_yandex_pvz_title');
            $address = $order->get_meta('_yandex_pvz_address');

            if ($title) {
                $fields['yandex_pvz'] = [
                    'label' => 'Яндекс Доставка ПВЗ',
                    'value' => $title . ($address ? "\n" . $address : ''),
                ];
            }

            return $fields;
        }

        public function get_pvz_ajax() {
            $city = isset($_POST['city']) ? sanitize_text_field(wp_unslash($_POST['city'])) : '';

            if ($city === '') {
                wp_send_json([]);
            }

            $cache_key = 'yandex_pvz_city_v2_' . md5(mb_strtolower($city));
            $pvz_list = get_transient($cache_key);

            if ($pvz_list === false) {
                global $wpdb;
                $table = $wpdb->prefix . 'yandex_delivery_pvz';

                $pvz_list = $wpdb->get_results(
                    $wpdb->prepare(
                        "SELECT id, title, address, latitude, longitude, work_hours, city, region
                         FROM {$table}
                         WHERE city = %s
                           AND latitude IS NOT NULL
                           AND longitude IS NOT NULL
                           AND latitude != 0
                           AND longitude != 0
                         ORDER BY title ASC
                         LIMIT 2000",
                        $city
                    ),
                    ARRAY_A
                );

                set_transient($cache_key, $pvz_list, DAY_IN_SECONDS);
            }

            wp_send_json($pvz_list ?: []);
        }

        /**
         * AJAX: серверный поиск ПВЗ по адресу/названию.
         * Токенизация + AND-логика. Лимит 50.
         */
        public function search_pvz_ajax() {
            $term = isset($_POST['term']) ? sanitize_text_field(wp_unslash($_POST['term'])) : '';
            $city = isset($_POST['city']) ? sanitize_text_field(wp_unslash($_POST['city'])) : '';

            $term = trim($term);
            if (mb_strlen($term) < 2) {
                wp_send_json([]);
            }

            $stop_words = ['ул','улица','пр','просп','проспект','пер','переулок','ш','шоссе',
                'б-р','бульвар','наб','набережная','пл','площадь','проезд','д','дом','корп',
                'корпус','стр','строение','кв','квартира','г','город','п','пос','поселок',
                'посёлок','с','село','обл','область','р-н','район','мкр','микрорайон'];

            $raw_words = preg_split('/[\s,.\-]+/u', mb_strtolower($term), -1, PREG_SPLIT_NO_EMPTY);
            $words = [];
            foreach ($raw_words as $w) {
                if ($w === '' || in_array($w, $stop_words, true)) continue;
                $words[] = $w;
            }
            if (empty($words)) {
                $words = $raw_words;
            }

            global $wpdb;
            $table = $wpdb->prefix . 'yandex_delivery_pvz';

            $where_parts = [];
            $params = [];
            foreach ($words as $w) {
                $like = '%' . $wpdb->esc_like($w) . '%';
                $where_parts[] = '(address LIKE %s OR title LIKE %s OR city LIKE %s)';
                $params[] = $like;
                $params[] = $like;
                $params[] = $like;
            }
            $words_sql = implode(' AND ', $where_parts);

            if ($city !== '') {
                $sql = "SELECT id, title, address, latitude, longitude, work_hours, city, region
                        FROM {$table}
                        WHERE city = %s
                          AND {$words_sql}
                          AND latitude != 0 AND longitude != 0
                        ORDER BY title ASC
                        LIMIT 50";
                $rows = $wpdb->get_results(
                    $wpdb->prepare($sql, array_merge([$city], $params)),
                    ARRAY_A
                );
            } else {
                $sql = "SELECT id, title, address, latitude, longitude, work_hours, city, region
                        FROM {$table}
                        WHERE {$words_sql}
                          AND latitude != 0 AND longitude != 0
                        ORDER BY city ASC, title ASC
                        LIMIT 50";
                $rows = $wpdb->get_results(
                    $wpdb->prepare($sql, $params),
                    ARRAY_A
                );
            }

            wp_send_json($rows ?: []);
        }
    }
}
// ========== СТОИМОСТЬ ЯНДЕКС ДОСТАВКИ ==========

/**
 * Запоминаем выбор самовывоза при обновлении классического checkout.
 *
 * WooCommerce передаёт поля формы в строке $post_data.
 */
add_action(
    'woocommerce_checkout_update_order_review',
    'yandex_delivery_remember_club_method',
    10,
    1
);

function yandex_delivery_remember_club_method($post_data) {
    if (!function_exists('WC') || !WC()->session) {
        return;
    }

    $fields = [];
    parse_str($post_data, $fields);

    $method = isset($fields['club_delivery_method'])
        ? sanitize_text_field(wp_unslash($fields['club_delivery_method']))
        : '';

    WC()->session->set('yandex_delivery_club_method', $method);
}

/**
 * Определяем, выбран ли самовывоз.
 */
function yandex_delivery_is_club_pickup() {
    if (!function_exists('WC') || !WC()->session) {
        return false;
    }

    /*
     * При финальной отправке заказа берём актуальное значение
     * непосредственно из формы.
     */
    if (isset($_POST['club_delivery_method'])) {
        $method = sanitize_text_field(
            wp_unslash($_POST['club_delivery_method'])
        );

        return $method === 'pickup';
    }

    /*
     * При промежуточном пересчёте checkout используем значение,
     * сохранённое из woocommerce_checkout_update_order_review.
     */
    return WC()->session->get('yandex_delivery_club_method', '') === 'pickup';
}

/**
 * Добавляем 350 ₽, если сумма после купонов и списания баллов
 * меньше 1 000 ₽.
 *
 * Приоритет 9999 нужен, чтобы кошелёк сначала добавил свой
 * отрицательный fee с приоритетом 20.
 */
add_action(
    'woocommerce_cart_calculate_fees',
    'yandex_delivery_add_delivery_fee',
    9999,
    1
);
/**
 * Проверяет, применён ли промокод пользователя с признаком клуба.
 *
 * Используются те же метаполя, что и в плагине клубного самовывоза.
 */
function yandex_delivery_has_club_coupon($cart) {
    if (!$cart) {
        return false;
    }

    foreach ($cart->get_applied_coupons() as $code) {
        $users = get_users([
            'meta_key'   => 'pp_amb_coupon_code',
            'meta_value' => $code,
            'fields'     => ['ID'],
            'number'     => 1,
        ]);

        if (empty($users)) {
            continue;
        }

        $user_id = (int) $users[0]->ID;

        if ((int) get_user_meta($user_id, 'pp_is_club', true) === 1) {
            return true;
        }
    }

    return false;
}
function yandex_delivery_add_delivery_fee($cart) {
    if (!$cart || $cart->is_empty()) {
        return;
    }

    // Виртуальным товарам доставка не нужна.
    if (yandex_delivery_is_cart_virtual_only()) {
        return;
    }

    // При выборе самовывоза стоимость Яндекс Доставки не добавляем.
    if (yandex_delivery_is_club_pickup()) {
        return;
    }
// С клубным промокодом доставка всегда бесплатная.
if (yandex_delivery_has_club_coupon($cart)) {
    return;
}
    /*
     * Стоимость товаров после купонов.
     * Налог товаров добавлен отдельно; при отключённых налогах он равен нулю.
     */
    $amount_before_delivery = (float) $cart->get_cart_contents_total()
        + (float) $cart->get_cart_contents_tax();

    /*
     * Учитываем уже добавленные сборы и скидки, в том числе
     * отрицательный fee «Списание баллов».
     */
    foreach ($cart->get_fees() as $fee) {
        $amount_before_delivery += (float) $fee->amount;
    }

    $amount_before_delivery = max(
        0,
        round($amount_before_delivery, wc_get_price_decimals())
    );

    if ($amount_before_delivery < 1000) {
        $cart->add_fee(
            'Яндекс Доставка',
            350,
            false
        );
    }
}
// ========== 8. ЗАПУСК ==========
// ========== ОРИЕНТИРОВОЧНЫЙ СРОК ДОСТАВКИ ДО ПВЗ ==========

/**
 * Грузоместо для offers/info.
 * Используем тот же расчёт, что и при создании реальной заявки.
 * Для прогноза штрихкод не нужен.
 */
function ydp_eta_places($cart) {
    $dx = 0;
    $dy = 0;
    $dz = 0;
    $grams = 0.0;

    foreach ($cart->get_cart() as $item) {
        $product = $item['data'] ?? null;
        $qty = (int) ($item['quantity'] ?? 0);

        if (!($product instanceof WC_Product) || $qty <= 0) {
            continue;
        }

        $sides = [
            (float) wc_get_dimension((float) $product->get_length(), 'cm'),
            (float) wc_get_dimension((float) $product->get_width(), 'cm'),
            (float) wc_get_dimension((float) $product->get_height(), 'cm'),
        ];

        // Как в плагине заявок: если нет хотя бы одной стороны,
        // для этой единицы товара берём 10 × 10 × 10 см.
        if (min($sides) <= 0) {
            $sides = [10, 10, 10];
        } else {
            $sides = array_map(function ($side) {
                return max(1, (int) round($side));
            }, $sides);

            rsort($sides, SORT_NUMERIC);
        }

        $dx = max($dx, $sides[0]);
        $dy = max($dy, $sides[1]);
        $dz += $sides[2] * $qty;

        $weight = (float) $product->get_weight();
        if ($weight > 0) {
            $grams += (float) wc_get_weight($weight, 'g') * $qty;
        }
    }

    if ($dz === 0) {
        return []; // Нет товаров для расчёта прогноза.
    }

    return [[
        'physical_dims' => [
            'dx'           => $dx,
            'dy'           => $dy,
            'dz'           => $dz,
            'weight_gross' => max(100, (int) round($grams)),
        ],
    ]];
}

/**
 * Выбираем ближайший ещё не закончившийся интервал.
 * Дни считаем по календарю в часовом поясе магазина.
 */
function ydp_eta_format(array $offers) {
    $tz   = wp_timezone();
    $now  = new DateTimeImmutable('now', $tz);
    $best = null;

    foreach ($offers as $offer) {
        if (empty($offer['from']) || !is_string($offer['from'])
            || empty($offer['to']) || !is_string($offer['to'])) {
            continue;
        }

        try {
            $from = (new DateTimeImmutable($offer['from']))->setTimezone($tz);
            $to   = (new DateTimeImmutable($offer['to']))->setTimezone($tz);
        } catch (Exception $e) {
            continue;
        }

        if ($to < $now || $to < $from) {
            continue;
        }

        if ($best === null || $from < $best) {
            $best = $from;
        }
    }

    if ($best === null) {
        return '';
    }

    // Если интервал уже начался, не показываем покупателю вчерашнюю дату.
    $date = $best < $now ? $now : $best;

    $months = [
        1 => 'января', 2 => 'февраля', 3 => 'марта', 4 => 'апреля',
        5 => 'мая', 6 => 'июня', 7 => 'июля', 8 => 'августа',
        9 => 'сентября', 10 => 'октября', 11 => 'ноября', 12 => 'декабря',
    ];

    $day  = (int) $date->format('j');
    $prep = ($day === 2) ? 'со' : 'с';

    return 'Доставим ' . $prep . ' ' . $day . ' ' . $months[(int) $date->format('n')];
}

add_action('wp_ajax_ydp_get_eta',        'ydp_get_eta');
add_action('wp_ajax_nopriv_ydp_get_eta', 'ydp_get_eta');

function ydp_get_eta() {
    check_ajax_referer('ydp_get_eta', 'nonce');

    $unavailable = 'Срок доставки пока недоступен.';

    if (!function_exists('WC') || !WC()->cart || WC()->cart->is_empty()
        || !class_exists('WC_Yandex_Delivery_Russia_Plugin')
        || yandex_delivery_is_cart_virtual_only()) {
        wp_send_json_error(['message' => $unavailable]);
    }

    // Те же опции и тот же default тестового режима, что в api_request().
    $source = trim((string) get_option(
        WC_Yandex_Delivery_Russia_Plugin::OPTION_SOURCE_PLATFORM_ID, ''
    ));
    $token = trim((string) get_option(
        WC_Yandex_Delivery_Russia_Plugin::OPTION_TOKEN, ''
    ));
    $test = (int) get_option(
        WC_Yandex_Delivery_Russia_Plugin::OPTION_TEST_MODE, 1
    ) === 1;

    $host = $test
        ? 'https://b2b.taxi.tst.yandex.net'
        : 'https://b2b-authproxy.taxi.yandex.net';

    $pvz_id = isset($_POST['pvz_id']) && is_string($_POST['pvz_id'])
        ? sanitize_text_field(wp_unslash($_POST['pvz_id']))
        : '';

    if ($source === '' || $token === '' || $pvz_id === '' || strlen($pvz_id) > 100) {
        wp_send_json_error(['message' => $unavailable]);
    }

    // Не отправляем внешние запросы для произвольных ID из браузера.
    global $wpdb;
    $table = $wpdb->prefix . 'yandex_delivery_pvz';

    $point = $wpdb->get_row(
    $wpdb->prepare(
        "SELECT id, city, region FROM {$table} WHERE id = %s LIMIT 1",
        $pvz_id
    ),
    ARRAY_A
);

if (!$point) {
    wp_send_json_error(['message' => $unavailable]);
}

$pvz_id = (string) $point['id'];

$normalize = static function ($value) {
    return mb_strtolower(
        trim(preg_replace('/\s+/u', ' ', (string) $value)),
        'UTF-8'
    );
};

$city   = $normalize($point['city']);
$region = $normalize($point['region']);

// Если населённый пункт нельзя надёжно определить,
// не объединяем его с другими точками.
$destination_group = ($city !== '' && $region !== '')
    ? ['city', $region, $city]
    : ['pvz', $pvz_id];

    $places = ydp_eta_places(WC()->cart);

    if (!$places) {
        wp_send_json_error(['message' => $unavailable]);
    }

    // У offers/info другая структура source/destination, чем у offers/create.
    $payload = [
        'source'      => ['platform_station_id' => $source],
        'destination' => ['platform_station_id' => $pvz_id],
        'places'      => $places,
    ];

// В запрос Яндексу по-прежнему уходит ID реального открытого ПВЗ.
$json = wp_json_encode($payload);

// В ключе успешного прогноза вместо ID точки — регион и город.
// Склад, тестовый/боевой режим и параметры посылки остаются в ключе.
$context = [$host, $source, $places];

$cache_key = 'ydp_eta_v3_' . md5(
    wp_json_encode([$context, $destination_group])
);

$miss_key = 'ydp_eta_miss_v3_' . md5(
    wp_json_encode([$context, $pvz_id])
);

$offers = get_transient($cache_key);

if ($offers === false && get_transient($miss_key) !== false) {
    $offers = [];
}
    if ($offers === false) {
        $url = $host . '/api/b2b/platform/offers/info'
             . '?last_mile_policy=self_pickup&send_unix=false';

        $response = wp_remote_post($url, [
            'timeout' => 8,
            'headers' => [
                'Authorization' => 'Bearer ' . $token,
                'Content-Type'  => 'application/json',
                'Accept'        => 'application/json',
            ],
            'body' => $json,
        ]);

        if (is_wp_error($response)) {
            wc_get_logger()->warning(
                'offers/info: ' . $response->get_error_code(),
                ['source' => 'yandex-pvz-eta']
            );
            wp_send_json_error(['message' => $unavailable]);
        }

        $status = (int) wp_remote_retrieve_response_code($response);
        $body   = json_decode(wp_remote_retrieve_body($response), true);

        if ($status === 200 && isset($body['offers']) && is_array($body['offers'])) {
            $offers = $body['offers'];
        } elseif ($status === 400 && ($body['code'] ?? '') === 'no_delivery_options') {
            $offers = [];
        } else {
            wc_get_logger()->warning(
                'offers/info: HTTP ' . $status
                    . '; code=' . sanitize_text_field((string) ($body['code'] ?? 'unknown')),
                ['source' => 'yandex-pvz-eta']
            );
            wp_send_json_error(['message' => $unavailable]);
        }

if (ydp_eta_format($offers) !== '') {
    set_transient($cache_key, $offers, 10 * MINUTE_IN_SECONDS);
} else {
    // Не распространяем неудачный расчёт одного пункта на весь город.
    set_transient($miss_key, 1, MINUTE_IN_SECONDS);
}
    }

    $text = ydp_eta_format($offers);

    if ($text === '') {
        wp_send_json_error([
            'message' => 'Для этого ПВЗ пока нет доступных интервалов доставки.',
        ]);
    }

    wp_send_json_success(['text' => $text]);
}
add_action('plugins_loaded', 'yandex_delivery_bootstrap');
function yandex_delivery_bootstrap() {
    if (class_exists('WooCommerce')) {
        new YandexDeliveryCheckoutIntegration();
    }
}