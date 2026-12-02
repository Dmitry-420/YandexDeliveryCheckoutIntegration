<?php
/**
 * Plugin Name: Yandex Delivery Russia for WooCommerce
 * Description: Интеграция WooCommerce с API Яндекс Доставки по России. Только доставка до ПВЗ (self_pickup).
 * Version: 1.0.3
 *Author: Dmitriy Ryndin
 *Author URI: https://t.me/DmitriyRyndin
 * Requires Plugins: woocommerce
 */

if (!defined('ABSPATH')) {
    exit;
}

if (!class_exists('WC_Yandex_Delivery_Russia_Plugin')) {

    final class WC_Yandex_Delivery_Russia_Plugin
    {
        const OPTION_TOKEN = 'yandex_delivery_token';

        const OPTION_TEST_MODE = 'ydr_test_mode';
        const OPTION_SOURCE_PLATFORM_ID = 'ydr_source_platform_id';
        const OPTION_AUTO_CREATE = 'ydr_auto_create_on_processing';

        const META_REQUEST_ID = '_ydr_request_id';
        const META_OFFER_ID = '_ydr_offer_id';
        const META_TRACKING_URL = '_ydr_tracking_url';
        const META_LAST_STATUS = '_ydr_last_status';
        const META_LAST_STATUS_DESC = '_ydr_last_status_desc';
        const META_LAST_ERROR = '_ydr_last_error';

        const META_PICKUP_POINT_ID = '_yandex_pvz_id';

        /** @var string Префикс для operator_request_id */
        const OPERATOR_REQUEST_PREFIX = 'woo_';

        public function __construct()
        {
            add_action('admin_menu', [$this, 'add_admin_menu']);
            add_action('admin_init', [$this, 'register_settings']);

            // Создание заявки при переходе в processing
            add_action('woocommerce_order_status_processing', [$this, 'maybe_auto_create_request'], 20, 1);

            add_action('add_meta_boxes', [$this, 'add_order_metabox']);

            // Ручные действия
            add_action('admin_post_ydr_create_request', [$this, 'handle_create_request']);
            add_action('admin_post_ydr_refresh_request', [$this, 'handle_refresh_request']);
        }

        // ==================== АДМИНКА ====================

        public function add_admin_menu()
        {
            add_submenu_page(
                'woocommerce',
                'Yandex Delivery Russia',
                'Yandex Delivery Russia',
                'manage_woocommerce',
                'ydr-settings',
                [$this, 'render_settings_page']
            );
        }

        public function register_settings()
        {
            register_setting('ydr_settings_group', self::OPTION_TOKEN, [
                'type' => 'string',
                'sanitize_callback' => 'sanitize_text_field',
                'default' => '',
            ]);

            register_setting('ydr_settings_group', self::OPTION_TEST_MODE, [
                'type' => 'boolean',
                'sanitize_callback' => [$this, 'sanitize_checkbox'],
                'default' => 1,
            ]);

            register_setting('ydr_settings_group', self::OPTION_SOURCE_PLATFORM_ID, [
                'type' => 'string',
                'sanitize_callback' => 'sanitize_text_field',
                'default' => '',
            ]);

            register_setting('ydr_settings_group', self::OPTION_AUTO_CREATE, [
                'type' => 'boolean',
                'sanitize_callback' => [$this, 'sanitize_checkbox'],
                'default' => 0,
            ]);
        }

        public function sanitize_checkbox($value)
        {
            return !empty($value) ? 1 : 0;
        }

        public function render_settings_page()
        {
            if (!current_user_can('manage_woocommerce')) {
                return;
            }

            $token = get_option(self::OPTION_TOKEN, '');
            ?>
            <div class="wrap">
                <h1>Yandex Delivery Russia — Доставка в ПВЗ</h1>

                <div class="notice notice-info">
                    <p><strong>Плагин работает только с доставкой в пункты выдачи (ПВЗ) через платформенное API.</strong> Курьерская доставка до адреса не поддерживается.</p>
                </div>

                <form method="post" action="options.php">
                    <?php settings_fields('ydr_settings_group'); ?>

                    <table class="form-table" role="presentation">
                        <tr>
                            <th scope="row">
                                <label for="<?php echo esc_attr(self::OPTION_TOKEN); ?>">Bearer токен</label>
                            </th>
                            <td>
                                <input
                                    type="password"
                                    id="<?php echo esc_attr(self::OPTION_TOKEN); ?>"
                                    name="<?php echo esc_attr(self::OPTION_TOKEN); ?>"
                                    value="<?php echo esc_attr($token); ?>"
                                    class="regular-text"
                                    autocomplete="off"
                                />
                                <p class="description">
                                    Bearer токен Яндекс Доставки (логистическая платформа).
                                    <?php if (!empty($token)): ?>
                                        Текущий: <code><?php echo esc_html(substr($token, 0, 8) . '...'); ?></code>
                                    <?php else: ?>
                                        <strong style="color:#b32d2e;">Не указан</strong>
                                    <?php endif; ?>
                                </p>
                            </td>
                        </tr>

                        <tr>
                            <th scope="row">
                                <label for="<?php echo esc_attr(self::OPTION_TEST_MODE); ?>">Тестовый режим</label>
                            </th>
                            <td>
                                <label>
                                    <input
                                        type="checkbox"
                                        id="<?php echo esc_attr(self::OPTION_TEST_MODE); ?>"
                                        name="<?php echo esc_attr(self::OPTION_TEST_MODE); ?>"
                                        value="1"
                                        <?php checked((int) get_option(self::OPTION_TEST_MODE, 1), 1); ?>
                                    />
                                    Использовать тестовое окружение
                                </label>
                                <p class="description">
                                    <?php if ((int) get_option(self::OPTION_TEST_MODE, 1)): ?>
                                        Сейчас: <strong style="color:#856404;">тестовое</strong> (b2b.taxi.<strong>tst</strong>.yandex.net)
                                    <?php else: ?>
                                        Сейчас: <strong style="color:#b32d2e;">боевое</strong> (b2b-authproxy.taxi.yandex.net)
                                    <?php endif; ?>
                                </p>
                            </td>
                        </tr>

                        <tr>
                            <th scope="row">
                                <label for="<?php echo esc_attr(self::OPTION_SOURCE_PLATFORM_ID); ?>">ID точки отправления Яндекс</label>
                            </th>
                            <td>
                                <input
                                    type="text"
                                    id="<?php echo esc_attr(self::OPTION_SOURCE_PLATFORM_ID); ?>"
                                    name="<?php echo esc_attr(self::OPTION_SOURCE_PLATFORM_ID); ?>"
                                    value="<?php echo esc_attr(get_option(self::OPTION_SOURCE_PLATFORM_ID, '')); ?>"
                                    class="regular-text"
                                    placeholder="Например: fbed3aa1-2cc6-4370-ab4d-59c5cc9bb924"
                                />
                                <p class="description">
                                    Platform ID склада / ПВЗ отправления в логистической платформе Яндекса.
                                </p>
                            </td>
                        </tr>

                        <tr>
                            <th scope="row">
                                <label for="<?php echo esc_attr(self::OPTION_AUTO_CREATE); ?>">Автосоздание заявки</label>
                            </th>
                            <td>
                                <label>
                                    <input
                                        type="checkbox"
                                        id="<?php echo esc_attr(self::OPTION_AUTO_CREATE); ?>"
                                        name="<?php echo esc_attr(self::OPTION_AUTO_CREATE); ?>"
                                        value="1"
                                        <?php checked((int) get_option(self::OPTION_AUTO_CREATE, 0), 1); ?>
                                    />
                                    Автоматически создавать заявку при переходе заказа в processing
                                </label>
                                <p class="description">
                                    Если включено, заявка будет создана автоматически при смене статуса заказа на "В обработке".
                                </p>
                            </td>
                        </tr>
                    </table>

                    <?php submit_button('Сохранить настройки'); ?>
                </form>

                <div class="card" style="max-width:600px; margin-top:20px;">
                    <h3>Информация о плагине</h3>
                    <p><strong>Тип доставки:</strong> только в пункты выдачи (ПВЗ) — self_pickup</p>
                    <p><strong>API:</strong> платформенное (логистическая платформа)</p>
                    <p><strong>Эндпоинты:</strong></p>
                    <ul>
                        <li>Создание оффера: <code>/api/b2b/platform/offers/create</code></li>
                        <li>Подтверждение: <code>/api/b2b/platform/offers/confirm</code></li>
                        <li>Информация: <code>/api/b2b/platform/request/info</code></li>
                    </ul>
                    <p><strong>Формат токена:</strong> <code>Bearer {токен}</code></p>
                    <p><strong>Назначение:</strong> <code>platform_station</code> (ID ПВЗ из метаполя заказа)</p>
                    <p><strong>Габариты грузоместа:</strong> рассчитываются автоматически на основе товаров (макс. длина × макс. ширина × сумма высот)</p>
                </div>
            </div>
            <?php
        }

        // ==================== МЕТАБОКС ЗАКАЗА ====================

        public function add_order_metabox()
        {
            add_meta_box(
                'ydr_order_box',
                'Yandex Delivery Russia — ПВЗ',
                [$this, 'render_order_metabox'],
                'shop_order',
                'side',
                'default'
            );
        }

        public function render_order_metabox($post)
        {
            $order = wc_get_order($post->ID);
            if (!$order) {
                echo '<p>Заказ не найден.</p>';
                return;
            }

            $request_id = $order->get_meta(self::META_REQUEST_ID);
            $offer_id = $order->get_meta(self::META_OFFER_ID);
            $tracking = $order->get_meta(self::META_TRACKING_URL);
            $status = $order->get_meta(self::META_LAST_STATUS);
            $status_desc = $order->get_meta(self::META_LAST_STATUS_DESC);
            $error = $order->get_meta(self::META_LAST_ERROR);
            $pickup_point_id = $order->get_meta(self::META_PICKUP_POINT_ID);

            if ($request_id) {
                echo '<div style="background:#f0f6fc;padding:8px;border-radius:4px;margin-bottom:8px;">';
                echo '<strong style="color:#2271b1;">Заявка создана</strong>';
                echo '</div>';
            }

            echo '<p><strong>Request ID:</strong><br>' . esc_html($request_id ?: '—') . '</p>';
            echo '<p><strong>Offer ID:</strong><br>' . esc_html($offer_id ?: '—') . '</p>';
            echo '<p><strong>ПВЗ назначения:</strong><br>' . esc_html($pickup_point_id ?: '—') . '</p>';
            echo '<p><strong>Статус:</strong><br>' . esc_html($status ?: '—') . '</p>';

            if (!empty($status_desc)) {
                echo '<p><strong>Описание:</strong><br>' . esc_html($status_desc) . '</p>';
            }

            if (!empty($tracking)) {
                echo '<p><a href="' . esc_url($tracking) . '" target="_blank" rel="noopener noreferrer" class="button button-small">Открыть трекинг</a></p>';
            }

            if (!empty($error)) {
                echo '<div style="background:#fcf0f0;padding:8px;border-radius:4px;margin-top:8px;">';
                echo '<p style="color:#b32d2e;margin:0;"><strong>Ошибка:</strong><br>' . esc_html($error) . '</p>';
                echo '</div>';
            }

            $create_url = wp_nonce_url(
                admin_url('admin-post.php?action=ydr_create_request&order_id=' . $order->get_id()),
                'ydr_create_request_' . $order->get_id()
            );

            $refresh_url = wp_nonce_url(
                admin_url('admin-post.php?action=ydr_refresh_request&order_id=' . $order->get_id()),
                'ydr_refresh_request_' . $order->get_id()
            );

            if (!$request_id) {
                echo '<p><a class="button button-primary" href="' . esc_url($create_url) . '">Создать заявку</a></p>';
            } else {
                echo '<p><a class="button" href="' . esc_url($refresh_url) . '">бновить статус</a></p>';
            }
        }

        // ==================== АВТОСОЗДАНИЕ ====================

        public function maybe_auto_create_request($order_id)
        {
            if (!(int) get_option(self::OPTION_AUTO_CREATE, 0)) {
                return;
            }

            $order = wc_get_order($order_id);
            if (!$order) {
                return;
            }

            // Проверяем, не создана ли уже заявка
            if ($order->get_meta(self::META_REQUEST_ID)) {
                $this->log('Заказ #' . $order_id . ': заявка уже существует, пропускаем');
                return;
            }

            try {
                $request_id = $this->create_request_for_order($order);
                $order->add_order_note('Yandex Delivery Russia: заявка создана автоматически. Request ID: ' . $request_id);
                $this->log('Заказ #' . $order_id . ': автосоздание заявки успешно. Request ID: ' . $request_id);
            } catch (Exception $e) {
                $this->save_order_error($order, $e->getMessage());
                $order->add_order_note('Yandex Delivery Russia: ошибка автосоздания заявки — ' . $e->getMessage());
                $this->log('Заказ #' . $order_id . ': ошибка автосоздания — ' . $e->getMessage());
            }
        }

        // ==================== РУЧНЫЕ ДЕЙСТВИЯ ====================

        public function handle_create_request()
        {
            if (!current_user_can('manage_woocommerce')) {
                wp_die('Недостаточно прав');
            }

            $order_id = isset($_GET['order_id']) ? absint($_GET['order_id']) : 0;
            check_admin_referer('ydr_create_request_' . $order_id);

            $order = wc_get_order($order_id);
            if (!$order) {
                wp_die('Заказ не найден');
            }

            // Защита от повторного создания
            $existing_request_id = $order->get_meta(self::META_REQUEST_ID);
            if ($existing_request_id) {
                $order->add_order_note('Yandex Delivery Russia: заявка уже существует. Request ID: ' . $existing_request_id);
                wp_safe_redirect(wp_get_referer() ?: admin_url('post.php?post=' . $order_id . '&action=edit'));
                exit;
            }

            try {
                $request_id = $this->create_request_for_order($order);
                $order->add_order_note('Yandex Delivery Russia: заявка создана вручную. Request ID: ' . $request_id);
                $this->log('Заказ #' . $order_id . ': ручное создание заявки успешно. Request ID: ' . $request_id);
            } catch (Exception $e) {
                $this->save_order_error($order, $e->getMessage());
                $order->add_order_note('Yandex Delivery Russia: ошибка создания заявки — ' . $e->getMessage());
                $this->log('Заказ #' . $order_id . ': ошибка ручного создания — ' . $e->getMessage());
            }

            wp_safe_redirect(wp_get_referer() ?: admin_url('post.php?post=' . $order_id . '&action=edit'));
            exit;
        }

        public function handle_refresh_request()
        {
            if (!current_user_can('manage_woocommerce')) {
                wp_die('Недостаточно прав');
            }

            $order_id = isset($_GET['order_id']) ? absint($_GET['order_id']) : 0;
            check_admin_referer('ydr_refresh_request_' . $order_id);

            $order = wc_get_order($order_id);
            if (!$order) {
                wp_die('Заказ не найден');
            }

            try {
                $info = $this->get_request_info($order);
                $status = isset($info['state']['status']) ? $info['state']['status'] : '';
                $status_desc = isset($info['state']['description']) ? $info['state']['description'] : '';

                $order->add_order_note(
                    'Yandex Delivery Russia: статус обновлён' .
                    ($status ? ' — ' . $status : '') .
                    ($status_desc ? ' (' . $status_desc . ')' : '')
                );
            } catch (Exception $e) {
                $this->save_order_error($order, $e->getMessage());
                $order->add_order_note('Yandex Delivery Russia: ошибка обновления статуса — ' . $e->getMessage());
            }

            wp_safe_redirect(wp_get_referer() ?: admin_url('post.php?post=' . $order_id . '&action=edit'));
            exit;
        }

        // ==================== БИЗНЕС-ЛОГИКА ====================

        /**
         * Основной метод создания заявки.
         *
         * @param WC_Order $order
         * @return string Request ID
         * @throws Exception
         */
/**
 * Основной метод создания заявки.
 *
 * @param WC_Order $order
 * @return string Request ID
 * @throws Exception
 */
private function create_request_for_order(WC_Order $order)
{
    // Дополнительная проверка на случай прямого вызова
    if ($order->get_meta(self::META_REQUEST_ID)) {
        throw new Exception('Заявка для этого заказа уже создана');
    }

    // Шаг 1: Создаём оффер
    $offer_response = $this->create_offer($order);

    if (empty($offer_response['offers']) || !is_array($offer_response['offers'])) {
        throw new Exception('Яндекс не вернул доступные офферы');
    }

    $offer = reset($offer_response['offers']);
    $offer_id = isset($offer['offer_id']) ? (string) $offer['offer_id'] : '';

    if (empty($offer_id)) {
        throw new Exception('В ответе Яндекс отсутствует offer_id');
    }

    $order->update_meta_data(self::META_OFFER_ID, $offer_id);
    $order->save();

    // Шаг 2: Подтверждаем оффер
    $confirm_response = $this->confirm_offer($offer_id);

    $request_id = isset($confirm_response['request_id']) ? (string) $confirm_response['request_id'] : '';
    if (empty($request_id)) {
        throw new Exception('Яндекс не вернул request_id после подтверждения оффера');
    }

    // Сохраняем успешный результат
    $order->update_meta_data(self::META_REQUEST_ID, $request_id);
    $order->delete_meta_data(self::META_LAST_ERROR);
    $order->save();

    // Шаг 3: Получаем информацию о заявке (трекинг, статус) — с ретраем на sharing_url
    $this->get_request_info($order);

    // Проверяем, что ссылка на трекинг сохранена
    $tracking_url = trim((string) $order->get_meta(self::META_TRACKING_URL));

    if ($tracking_url === '') {
        $order->add_order_note(
            'Yandex Delivery Russia: заявка создана (Request ID: ' . $request_id . '), ' .
            'но sharing_url пока не получен. Ссылка появится после обновления статуса.'
        );
        $this->log(
            'Заказ #' . $order->get_id() . ': заявка создана, но sharing_url не получен сразу после создания'
        );
    } else {
        $order->add_order_note(
            'Yandex Delivery Russia: заявка создана (Request ID: ' . $request_id . '). ' .
            'Ссылка на отслеживание сохранена.'
        );
    }

    return $request_id;
}

        private function create_offer(WC_Order $order)
        {
            $payload = $this->build_offer_payload($order);

            $this->log('Создание оффера для заказа #' . $order->get_id() . ': ' . wp_json_encode($payload, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES));

            return $this->api_request('/api/b2b/platform/offers/create', 'POST', $payload, [
                'send_unix' => 'false',
            ]);
        }

        private function confirm_offer($offer_id)
        {
            $this->log('Подтверждение оффера: ' . $offer_id);

            return $this->api_request('/api/b2b/platform/offers/confirm', 'POST', [
                'offer_id' => $offer_id,
            ]);
        }

private function get_request_info(WC_Order $order)
{
    $request_id = $order->get_meta(self::META_REQUEST_ID);
    if (empty($request_id)) {
        throw new Exception('У заказа отсутствует request_id');
    }

    $response = $this->api_request('/api/b2b/platform/request/info', 'GET', null, [
        'request_id' => $request_id,
        'slim'       => 'false',
    ]);

    // sharing_url может появиться не сразу после confirm — делаем несколько попыток
    $attempts = 0;
    while (empty($response['sharing_url']) && $attempts < 3) {
        $attempts++;
        sleep(1); // 1 сек между попытками
        $response = $this->api_request('/api/b2b/platform/request/info', 'GET', null, [
            'request_id' => $request_id,
            'slim'       => 'false',
        ]);
    }

    if (!empty($response['sharing_url'])) {
        $order->update_meta_data(self::META_TRACKING_URL, esc_url_raw($response['sharing_url']));
    }

    if (!empty($response['state']['status'])) {
        $order->update_meta_data(self::META_LAST_STATUS, $response['state']['status']);
    }

    if (!empty($response['state']['description'])) {
        $order->update_meta_data(self::META_LAST_STATUS_DESC, $response['state']['description']);
    }

    $order->delete_meta_data(self::META_LAST_ERROR);
    $order->save();

    return $response;
}

        // ==================== ФОРМИРОВАНИЕ PAYLOAD (ТОЛЬКО ПВЗ) ====================

        private function build_offer_payload(WC_Order $order)
        {
            // Проверка точки отправления
            $source_platform_id = trim((string) get_option(self::OPTION_SOURCE_PLATFORM_ID, ''));
            if ($source_platform_id === '') {
                throw new Exception('Не указан ID точки отправления Яндекс в настройках');
            }

            // Назначение: только ПВЗ (жёсткое требование)
            $pickup_point_id = trim((string) $order->get_meta(self::META_PICKUP_POINT_ID));
            if ($pickup_point_id === '') {
                throw new Exception('В заказе отсутствует ID ПВЗ назначения (метаполе _yandex_platform_pickup_point_id)');
            }

            // Получатель
            $recipient_phone = $this->normalize_phone($order->get_billing_phone());
            if (empty($recipient_phone)) {
                throw new Exception('У заказа отсутствует или некорректный телефон получателя');
            }

            $recipient_name = trim((string) $order->get_shipping_first_name());
            if ($recipient_name === '') {
                $recipient_name = trim((string) $order->get_billing_first_name());
            }
            if ($recipient_name === '') {
                $recipient_name = 'Получатель';
            }

            $recipient_last_name = trim((string) $order->get_shipping_last_name());
            if ($recipient_last_name === '') {
                $recipient_last_name = trim((string) $order->get_billing_last_name());
            }

            $email = $order->get_billing_email();
            if (empty($email) || !is_email($email)) {
                throw new Exception('У заказа отсутствует или некорректный email получателя');
            }

            // Товары и грузоместа
            $place_barcode = $this->generate_place_barcode($order);
            $places = $this->build_places($order, $place_barcode);
            $items = $this->build_items($order, $place_barcode);
            // Оплата
            $payment_method = $this->detect_payment_method($order);
            $billing_info = [
                'payment_method' => $payment_method,
            ];

            if (in_array($payment_method, ['card_on_receipt', 'postpay'], true)) {
                $shipping_total = (int) round((float) $order->get_shipping_total() * 100);
                if ($shipping_total > 0) {
                    $billing_info['delivery_cost'] = $shipping_total;
                }
            }

            // Собираем payload: ТОЛЬКО self_pickup с platform_station
            return [
                'billing_info' => $billing_info,
                'info' => [
                    'operator_request_id' => self::OPERATOR_REQUEST_PREFIX . $order->get_id(),
                    'comment' => 'Заказ #' . $order->get_order_number(),
                ],
                'items' => $items,
                'places' => $places,
                'recipient_info' => [
                    'first_name' => $recipient_name,
                    'last_name'  => $recipient_last_name,
                    'phone'      => $recipient_phone,
                    'email'      => $email,
                ],
                'source' => [
                    'platform_station' => [
                        'platform_id' => $source_platform_id,
                    ],
                ],
                'destination' => [
                    'type' => 'platform_station',
                    'platform_station' => [
                        'platform_id' => $pickup_point_id,
                    ],
                ],
                'last_mile_policy' => 'self_pickup',
                'forbid_unboxing' => false,
                'particular_items_refuse' => false,
            ];
        }

        /**
         * Рассчитывает габариты общего грузоместа на основе товаров в заказе.
         * 
         * Логика:
         * - Находим максимальную длину среди всех товаров
         * - Находим максимальную ширину среди всех товаров
         * - Суммируем высоты всех товаров (складываем коробки друг на друга по меньшей стороне)
         *
         * @param WC_Order $order
         * @return array
         */
        private function build_places(WC_Order $order, $place_barcode)
{
    $weight_grams = $this->get_order_weight_grams($order);
    $dimensions = $this->calculate_total_dimensions($order);

    return [
        [
            'barcode' => (string) $place_barcode,
            'physical_dims' => [
                'dx' => $dimensions['length'],
                'dy' => $dimensions['width'],
                'dz' => $dimensions['height'],
                'weight_gross' => max(1, $weight_grams),
            ],
        ],
    ];
}
private function generate_place_barcode(WC_Order $order)
{
    return 'YDR-' . $order->get_id() . '-' . time();
}
        /**
         * Вычисляет общие габариты грузоместа.
         * 
         * Для каждого товара извлекаем габариты (длина/ширина/высота),
         * сортируем по убыванию и определяем какие стороны являются длиной/шириной/высотой.
         * Затем:
         * - Длина грузоместа = max(всех длин)
         * - Ширина грузоместа = max(всех ширин)
         * - Высота грузоместа = сумма(всех высот)
         *
         * @param WC_Order $order
         * @return array ['length' => int, 'width' => int, 'height' => int]
         */
        private function calculate_total_dimensions(WC_Order $order)
        {
            $max_length = 0;
            $max_width = 0;
            $total_height = 0;
            $has_dimensions = false;

            foreach ($order->get_items() as $item) {
                if (!$item instanceof WC_Order_Item_Product) {
                    continue;
                }

                $product = $item->get_product();
                if (!$product) {
                    continue;
                }

                $qty = max(1, (int) $item->get_quantity());

                // Получаем габариты товара в см
                $length = (float) wc_get_dimension($product->get_length(), 'cm');
                $width  = (float) wc_get_dimension($product->get_width(), 'cm');
                $height = (float) wc_get_dimension($product->get_height(), 'cm');

                // Если габариты не указаны, используем значения по умолчанию
                if ($length <= 0 || $width <= 0 || $height <= 0) {
                    $this->log('Товар "' . $product->get_name() . '" не имеет габаритов, используются 10x10x10');
                    $dims = [10, 10, 10];
                } else {
                    // Приводим к целым числам
                    $dims = [
                        max(1, (int) round($length)),
                        max(1, (int) round($width)),
                        max(1, (int) round($height)),
                    ];

                    // Сортируем по убыванию: [0] = самая большая сторона, [2] = самая маленькая
                    rsort($dims, SORT_NUMERIC);
                }

                // Раскладываем по логике:
                // dims[0] = самая большая сторона → это "длина" товара
                // dims[1] = средняя сторона → это "ширина" товара
                // dims[2] = самая маленькая сторона → это "высота" товара (по ней складываем)
                $item_length = $dims[0];
                $item_width  = $dims[1];
                $item_height = $dims[2];

                // Учитываем количество: высота умножается на количество
                $total_height += ($item_height * $qty);

                // Длина и ширина — берём максимум
                if ($item_length > $max_length) {
                    $max_length = $item_length;
                }
                if ($item_width > $max_width) {
                    $max_width = $item_width;
                }

                $has_dimensions = true;
            }

            // Если ни один товар не имеет габаритов — используем значения по умолчанию
            if (!$has_dimensions) {
                $this->log('Заказ #' . $order->get_id() . ': ни один товар не имеет габаритов, используются 30x20x10');
                return [
                    'length' => 30,
                    'width'  => 20,
                    'height' => 10,
                ];
            }

            // Минимальные значения
            $max_length = max(1, $max_length);
            $max_width  = max(1, $max_width);
            $total_height = max(1, $total_height);

            $this->log(sprintf(
                'Заказ #%d: рассчитаны габариты грузоместа — %d×%d×%d см (вес: %d г)',
                $order->get_id(),
                $max_length,
                $max_width,
                $total_height,
                $this->get_order_weight_grams($order)
            ));

            return [
                'length' => $max_length,
                'width'  => $max_width,
                'height' => $total_height,
            ];
        }

        private function build_items(WC_Order $order, $place_barcode)
{
    $items = [];

    foreach ($order->get_items() as $item_id => $item) {
        if (!$item instanceof WC_Order_Item_Product) {
            continue;
        }

        $product = $item->get_product();
        $name = $item->get_name();
        $qty = (int) $item->get_quantity();
        $line_total = (float) $item->get_total();
        $unit_price = $qty > 0 ? (int) round(($line_total / $qty) * 100) : 0;

        $article = '';
        $dims = [
            'dx' => 10,
            'dy' => 10,
            'dz' => 10,
        ];

        if ($product) {
            $article = $product->get_sku() ?: (string) $product->get_id();

            $length = (float) wc_get_dimension($product->get_length(), 'cm');
            $width  = (float) wc_get_dimension($product->get_width(), 'cm');
            $height = (float) wc_get_dimension($product->get_height(), 'cm');

            $dims['dx'] = max(1, (int) round($length ?: 10));
            $dims['dy'] = max(1, (int) round($width ?: 10));
            $dims['dz'] = max(1, (int) round($height ?: 10));
        }

        $items[] = [
            'article' => (string) $article,
            'count' => max(1, $qty),
            'name' => (string) $name,
            'place_barcode' => (string) $place_barcode,
            'billing_details' => [
                'assessed_unit_price' => max(0, $unit_price),
                'unit_price' => max(0, $unit_price),
                'nds' => -1,
            ],
            'physical_dims' => $dims,
            'fitting' => false,
        ];
    }

    if (empty($items)) {
        $items[] = [
            'article' => (string) $order->get_id(),
            'count' => 1,
            'name' => 'Товары заказа #' . $order->get_order_number(),
            'place_barcode' => (string) $place_barcode,
            'billing_details' => [
                'assessed_unit_price' => (int) round($order->get_total() * 100),
                'unit_price' => (int) round($order->get_total() * 100),
                'nds' => -1,
            ],
            'physical_dims' => [
                'dx' => 10,
                'dy' => 10,
                'dz' => 10,
            ],
            'fitting' => false,
        ];

        $this->log('Заказ #' . $order->get_id() . ': товары не найдены, создан fallback-товар');
    }

    return $items;
}
        private function get_order_weight_grams(WC_Order $order)
        {
            $total_grams = 0;

            foreach ($order->get_items() as $item) {
                if (!$item instanceof WC_Order_Item_Product) {
                    continue;
                }

                $product = $item->get_product();
                if (!$product) {
                    continue;
                }

                $weight = (float) $product->get_weight();
                $qty = (int) $item->get_quantity();

                if ($weight > 0 && $qty > 0) {
                    $grams = (float) wc_get_weight($weight, 'g');
                    $total_grams += ($grams * $qty);
                }
            }

            if ($total_grams <= 0) {
                $this->log('Заказ #' . $order->get_id() . ': вес товаров не указан, используется 100 г');
            }

            return max(100, (int) round($total_grams));
        }

        /**
         * Определяет метод оплаты для Яндекс Доставки.
         *
         * @param WC_Order $order
         * @return string already_paid | card_on_receipt | postpay
         */
        private function detect_payment_method(WC_Order $order)
        {
            if ($order->get_date_paid()) {
                return 'already_paid';
            }

            $gateway = (string) $order->get_payment_method();

            $cod_gateways = ['cod'];

            if (in_array($gateway, $cod_gateways, true)) {
                return 'card_on_receipt';
            }

            return 'already_paid';
        }

        // ==================== API-КЛИЕНТ ====================

        /**
         * Выполняет запрос к API Яндекс Доставки.
         *
         * @param string $path   Путь (например, /api/b2b/platform/offers/create)
         * @param string $method GET | POST
         * @param mixed  $body   Тело запроса (для POST)
         * @param array  $query  Query-параметры
         * @return array
         * @throws Exception
         */
        private function api_request($path, $method = 'POST', $body = null, $query = [])
        {
            $token = trim((string) get_option(self::OPTION_TOKEN, ''));
            if ($token === '') {
                throw new Exception('Не указан Bearer токен Яндекс Доставки');
            }

            // Определяем окружение
            $base = ((int) get_option(self::OPTION_TEST_MODE, 1) === 1)
                ? 'https://b2b.taxi.tst.yandex.net'
                : 'https://b2b-authproxy.taxi.yandex.net';

            $url = $base . $path;

            if (!empty($query)) {
                $url = add_query_arg($query, $url);
            }

            $args = [
                'method' => strtoupper($method),
                'timeout' => 60,
                'headers' => [
                    'Authorization' => 'Bearer ' . $token,
                    'Content-Type' => 'application/json',
                    'Accept' => 'application/json',
                ],
            ];

            if ($body !== null) {
                $args['body'] = wp_json_encode($body, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);
            }

            $this->log('API запрос: ' . strtoupper($method) . ' ' . $url);

            $response = wp_remote_request($url, $args);

            if (is_wp_error($response)) {
                $this->log('Ошибка HTTP: ' . $response->get_error_message());
                throw new Exception('Ошибка запроса к Яндекс: ' . $response->get_error_message());
            }

            $code = (int) wp_remote_retrieve_response_code($response);
            $raw_body = wp_remote_retrieve_body($response);
            $data = json_decode($raw_body, true);

            $this->log('API ответ: HTTP ' . $code . ' | Body: ' . substr($raw_body, 0, 500));

            if ($code < 200 || $code >= 300) {
                $message = 'HTTP ' . $code;
                if (is_array($data)) {
                    if (!empty($data['message'])) {
                        $message .= ': ' . $data['message'];
                    } elseif (!empty($data['code'])) {
                        $message .= ': ' . $data['code'];
                    }
                } elseif (!empty($raw_body)) {
                    $message .= ': ' . mb_substr($raw_body, 0, 200);
                }

                throw new Exception($message);
            }

            if ($data === null && !empty($raw_body)) {
                throw new Exception('Некорректный JSON в ответе Яндекс');
            }

            return is_array($data) ? $data : [];
        }

        // ==================== ВСПОМОГАТЕЛЬНЫЕ МЕТОДЫ ====================

        /**
         * Нормализует телефон в формат +7XXXXXXXXXX.
         *
         * @param string $phone
         * @return string
         */
        private function normalize_phone($phone)
        {
            $phone = trim((string) $phone);
            if ($phone === '') {
                return '';
            }

            $clean = preg_replace('/[^\d+]/', '', $phone);

            if (strpos($clean, '+') !== 0) {
                $digits = preg_replace('/\D/', '', $clean);

                if (strlen($digits) === 11 && $digits[0] === '8') {
                    $digits[0] = '7';
                }

                if (strlen($digits) === 10) {
                    $digits = '7' . $digits;
                }

                $clean = '+' . $digits;
            }

            return $clean;
        }

        private function save_order_error(WC_Order $order, $message)
        {
            $order->update_meta_data(self::META_LAST_ERROR, (string) $message);
            $order->save();
        }

        private function log($message)
        {
            if (defined('WP_DEBUG') && WP_DEBUG) {
                error_log('[Yandex Delivery Russia] ' . $message);
            }
        }
    }

    // ==================== ЗАПУСК ====================

    add_action('plugins_loaded', function () {
        if (!class_exists('WooCommerce')) {
            return;
        }

        new WC_Yandex_Delivery_Russia_Plugin();
    });
}