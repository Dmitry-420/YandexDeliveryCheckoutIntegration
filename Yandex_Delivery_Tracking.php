<?php
/*
Plugin Name: Yandex Delivery Tracking Buttons
Description: Отслеживание Яндекс Доставки для покупателя и менеджера, запрос ссылки и ручная отмена заявки из карточки заказа.
Version: 2.2.0
Author: Dmitriy Ryndin
Author URI: https://t.me/DmitriyRyndin
Requires Plugins: woocommerce
*/

if (!defined('ABSPATH')) {
    exit;
}

// Плагин работает с заказами через WooCommerce CRUD, в том числе при HPOS.
add_action('before_woocommerce_init', function () {
    if (class_exists('\Automattic\WooCommerce\Utilities\FeaturesUtil')) {
        \Automattic\WooCommerce\Utilities\FeaturesUtil::declare_compatibility(
            'custom_order_tables',
            __FILE__,
            true
        );
    }
});

if (!class_exists('WC_Yandex_Delivery_Tracking_Buttons')) {

    final class WC_Yandex_Delivery_Tracking_Buttons
    {
        const META_REQUEST_ID     = '_ydr_request_id';
        const META_TRACKING_URL   = '_ydr_tracking_url';
        const META_CANCEL_PENDING = '_ydrtb_cancel_pending_id';
        const META_LAST_CANCELLED = '_ydr_last_cancelled_request_id';

        public function __construct()
        {
            add_filter(
                'woocommerce_my_account_my_orders_actions',
                [$this, 'add_customer_tracking_button'],
                20,
                2
            );

            add_action('add_meta_boxes', [$this, 'add_admin_metabox'], 40);

            // Собственные имена действий: не конфликтуют с основным плагином.
            add_action('wp_ajax_ydrtb_fetch_tracking', [$this, 'ajax_fetch_tracking']);
            add_action('wp_ajax_ydrtb_cancel_request', [$this, 'ajax_cancel_request']);
        }

        // ==================== ЛИЧНЫЙ КАБИНЕТ ====================

        public function add_customer_tracking_button($actions, $order)
        {
            if (!$order instanceof WC_Order) {
                return $actions;
            }

            $url = $this->tracking_url($order);

            if ($url === '') {
                return $actions;
            }

            $button = [
                'url'  => $url,
                'name' => 'Отследить',
            ];

            $result = [];

            foreach ($actions as $key => $action) {
                $result[$key] = $action;

                if ($key === 'view') {
                    $result['yandex_track'] = $button;
                }
            }

            if (!isset($result['yandex_track'])) {
                $result['yandex_track'] = $button;
            }

            return $result;
        }

        // ==================== КАРТОЧКА ЗАКАЗА ====================

        public function add_admin_metabox()
        {
            $screens = ['shop_order'];

            if (function_exists('wc_get_page_screen_id')) {
                $screens[] = wc_get_page_screen_id('shop-order');
            }

            foreach (array_unique(array_filter($screens)) as $screen) {
                add_meta_box(
                    'yandex_delivery_tracking_buttons_box',
                    'Отслеживание Яндекс Доставки',
                    [$this, 'render_admin_metabox'],
                    $screen,
                    'side',
                    'default'
                );
            }
        }

        public function render_admin_metabox($object)
        {
            if ($object instanceof WC_Order) {
                $order = $object;
            } elseif ($object instanceof WP_Post) {
                $order = wc_get_order($object->ID);
            } else {
                $order = is_numeric($object) ? wc_get_order($object) : false;
            }

            if (!$order instanceof WC_Order) {
                echo '<p>Заказ не найден.</p>';
                return;
            }

            $order_id   = $order->get_id();
            $request_id = trim((string) $order->get_meta(self::META_REQUEST_ID));

            if ($request_id === '') {
                $last_id = (string) $order->get_meta(self::META_LAST_CANCELLED);

                if ($last_id !== '') {
                    echo '<p><strong>Заявка аннулирована.</strong></p>';
                    echo '<p>Прежний Request ID:<br><code>'
                        . esc_html($last_id) . '</code></p>';
                } else {
                    echo '<p>Нет активной заявки Яндекс Доставки.</p>';
                }

                return;
            }

            $tracking_url = $this->tracking_url($order);
            $pending = (string) $order->get_meta(self::META_CANCEL_PENDING) === $request_id;
            $can_edit = current_user_can('edit_shop_order', $order_id);
            $can_cancel = $can_edit
    && current_user_can('manage_woocommerce')
    && $this->is_cancel_status_allowed($order);

            ?>
            <div id="ydrtb-controls"
                 data-url="<?php echo esc_url(admin_url('admin-ajax.php')); ?>"
                 data-order="<?php echo esc_attr($order_id); ?>"
                 data-request="<?php echo esc_attr($request_id); ?>">

                <p><strong>Request ID:</strong><br>
                    <code><?php echo esc_html($request_id); ?></code>
                </p>

                <?php if ($pending) : ?>
                    <p><strong>Отмена запрошена.</strong> Яндекс ещё не подтвердил
                        завершение. Request ID пока сохранён.</p>
                <?php endif; ?>

                <?php if ($tracking_url !== '') : ?>
                    <p>
                        <a class="button button-primary"
                           style="width:100%;text-align:center;"
                           href="<?php echo esc_url($tracking_url); ?>"
                           target="_blank"
                           rel="noopener noreferrer">Отследить заказ</a>
                    </p>
                <?php elseif ($can_edit) : ?>
                    <p>Ссылка на отслеживание ещё не получена.</p>
                    <p>
                        <button type="button"
                                class="button button-primary"
                                style="width:100%;"
                                data-action="ydrtb_fetch_tracking"
                                data-nonce="<?php echo esc_attr(wp_create_nonce(
                                    $this->nonce_key('track', $order_id, $request_id)
                                )); ?>">Запросить ссылку у Яндекса</button>
                    </p>
                <?php endif; ?>

                <?php if ($can_cancel) : ?>
                    <p>
                        <button type="button"
                                class="button"
                                style="width:100%;color:#b32d2e;border-color:#b32d2e;"
                                data-action="ydrtb_cancel_request"
                                data-nonce="<?php echo esc_attr(wp_create_nonce(
                                    $this->nonce_key('cancel', $order_id, $request_id)
                                )); ?>"><?php echo $pending
                                    ? 'Повторить запрос отмены'
                                    : 'Аннулировать заявку'; ?></button>
                    </p>
                <?php endif; ?>

                <p class="ydrtb-result" role="status" aria-live="polite"></p>
            </div>

            <script>
            (function () {
                var box = document.getElementById('ydrtb-controls');
                if (!box || box.dataset.bound) return;
                box.dataset.bound = '1';

                box.addEventListener('click', async function (event) {
                    var btn = event.target.closest('button[data-action]');
                    if (!btn || btn.disabled || !box.contains(btn)) return;

                    event.preventDefault();

                    var cancel = btn.dataset.action === 'ydrtb_cancel_request';
                    if (cancel && !window.confirm(
                        'Отправить в Яндекс запрос на отмену заявки ' +
                        box.dataset.request +
                        '? Сам заказ WooCommerce отменён не будет.'
                    )) return;

                    var buttons = box.querySelectorAll('button[data-action]');
                    var result = box.querySelector('.ydrtb-result');

                    buttons.forEach(function (button) { button.disabled = true; });
                    result.style.color = '';
                    result.textContent = cancel
                        ? 'Отправляем запрос на отмену…'
                        : 'Запрашиваем ссылку…';

                    try {
                        var body = new URLSearchParams({
                            action: btn.dataset.action,
                            order_id: box.dataset.order,
                            request_id: box.dataset.request,
                            _ajax_nonce: btn.dataset.nonce
                        });

                        var response = await fetch(box.dataset.url, {
                            method: 'POST',
                            credentials: 'same-origin',
                            body: body
                        });

                        var json = await response.json();
                        if (!json || !json.success) {
                            throw new Error(
                                (json && json.data && json.data.message) ||
                                'Не удалось выполнить запрос. Обновите страницу заказа.'
                            );
                        }

                        var data = json.data;

                        if (cancel && data.cancelled) {
                            // Страницу не перезагружаем: менеджер мог редактировать заказ.
                            box.textContent = '';
                            var note = document.createElement('p');
                            note.textContent = data.message;
                            box.appendChild(note);
                            return;
                        }

                        if (cancel) {
                            btn.textContent = 'Повторить запрос отмены';
                        } else {
                            var link = document.createElement('a');
                            link.href = data.url;
                            link.target = '_blank';
                            link.rel = 'noopener noreferrer';
                            link.className = 'button button-primary';
                            link.style.cssText = 'width:100%;text-align:center;';
                            link.textContent = 'Отследить заказ';
                            btn.replaceWith(link);
                        }

                        result.textContent = data.message;
                    } catch (err) {
                        result.style.color = '#b32d2e';
                        result.textContent = err.message || 'Ошибка соединения.';
                    } finally {
                        buttons.forEach(function (button) { button.disabled = false; });
                    }
                });
            })();
            </script>
            <?php
        }

        // ==================== ЗАПРОС ТРЕКИНГА ====================

        public function ajax_fetch_tracking()
        {
            list($order, $request_id) = $this->check_action('track');

            $url = $this->tracking_url($order);

            if ($url === '') {
                try {
                    $data = $this->api_request('GET', '/request/info', [
                        'request_id' => $request_id,
                        'slim'       => 'false',
                    ]);
                } catch (Exception $e) {
                    wp_send_json_error(['message' => $e->getMessage()], 502);
                }

                $url = $this->clean_url($data['sharing_url'] ?? '');

                if ($url === '') {
                    $url = $this->clean_url($data['tracking_url'] ?? '');
                }

                if ($url === '') {
                    wp_send_json_error([
                        'message' => 'Яндекс пока не вернул ссылку на отслеживание. Попробуйте позже.',
                    ], 409);
                }

                // Пока ждали API, другой менеджер мог отменить заявку.
                $this->check_current_request($order, $request_id);

                $order->update_meta_data(self::META_TRACKING_URL, $url);

                foreach ([
                    'status'      => '_ydr_last_status',
                    'description' => '_ydr_last_status_desc',
                ] as $field => $meta_key) {
                    if (!empty($data['state'][$field]) && is_string($data['state'][$field])) {
                        $order->update_meta_data(
                            $meta_key,
                            sanitize_text_field($data['state'][$field])
                        );
                    }
                }

                $order->save_meta_data();
            }

            wp_send_json_success([
                'url'     => $url,
                'message' => 'Ссылка на отслеживание получена.',
            ]);
        }

        // ==================== ОТМЕНА ЗАЯВКИ ====================

        public function ajax_cancel_request()
        {
            list($order, $request_id) = $this->check_action('cancel');
if (!$this->is_cancel_status_allowed($order)) {
    wp_send_json_error([
        'message' => 'Аннулировать заявку можно только для заказа в статусе '
            . '«Оплачен» или «В обработке». Обновите карточку заказа.',
    ], 409);
}
            try {
                $data = $this->api_request('POST', '/request/cancel', [
                    'request_id' => $request_id,
                ]);
            } catch (Exception $e) {
                $message = 'Не удалось подтвердить отмену заявки '
                    . $request_id . ': ' . $e->getMessage();

                $order->add_order_note('Яндекс Доставка: ' . $message);
                wp_send_json_error(['message' => $message], 502);
            }

            $status = $this->text_field($data, 'status');
            $reason = $this->text_field($data, 'reason');
            $desc   = $this->text_field($data, 'description');

            $details = implode(' — ', array_filter([$reason, $desc]));
            $suffix  = $details !== '' ? ' Ответ Яндекса: ' . $details : '';

            // Не очищаем данные новой заявки, если заказ изменился за время запроса.
            $this->check_current_request($order, $request_id);

            if ($status === 'SUCCESS' || ($status === 'CREATED' && $reason === 'already_cancelled')) {
                // Этот ключ также читает основной плагин с защитой от автопересоздания.
                $order->update_meta_data(self::META_LAST_CANCELLED, $request_id);

                foreach ([
                    self::META_REQUEST_ID,
                    self::META_TRACKING_URL,
                    self::META_CANCEL_PENDING,
                    '_ydr_offer_id',
                    '_ydr_last_status',
                    '_ydr_last_status_desc',
                    '_ydr_last_error',
                ] as $key) {
                    $order->delete_meta_data($key);
                }

                // Метаполе ПВЗ и статус самого заказа не меняем.
                $order->save_meta_data();

                $message = 'Заявка аннулирована. Прежний Request ID: ' . $request_id . '.';
                $order->add_order_note('Яндекс Доставка: ' . $message . $suffix);

                wp_send_json_success([
                    'cancelled' => true,
                    'message'   => $message,
                ]);
            }

            if ($status === 'CREATED') {
                // Яндекс принял запрос, но ещё не подтвердил фактическую отмену.
                $order->update_meta_data(self::META_CANCEL_PENDING, $request_id);
                $order->save_meta_data();

                $message = 'Яндекс принял запрос на отмену. Request ID сохранён. '
                    . 'Повторите запрос позже для подтверждения результата.';

                $order->add_order_note(
                    'Яндекс Доставка, заявка ' . $request_id . ': ' . $message . $suffix
                );

                wp_send_json_success([
                    'cancelled' => false,
                    'message'   => $message,
                ]);
            }

            $message = 'Отмена не подтверждена. Request ID сохранён. Статус: '
                . ($status !== '' ? $status : 'не указан') . '.' . $suffix;

            $order->add_order_note('Яндекс Доставка, заявка ' . $request_id . ': ' . $message);
            wp_send_json_error(['message' => $message], 409);
        }
private function is_cancel_status_allowed(WC_Order $order)
{
    return $order->has_status(['processing', 'paid']);
}
        // ==================== ПРОВЕРКА ПРАВ И ЗАЯВКИ ====================

        private function check_action($operation)
        {
            if (($_SERVER['REQUEST_METHOD'] ?? '') !== 'POST') {
                wp_send_json_error(['message' => 'Требуется POST-запрос.'], 405);
            }

            $order_id = isset($_POST['order_id']) && is_string($_POST['order_id'])
                ? absint($_POST['order_id'])
                : 0;

            $request_id = isset($_POST['request_id']) && is_string($_POST['request_id'])
                ? sanitize_text_field(wp_unslash($_POST['request_id']))
                : '';

            if (!$order_id || $request_id === '') {
                wp_send_json_error(['message' => 'Не передан ID заказа или заявки.'], 400);
            }

            if (
                !current_user_can('edit_shop_order', $order_id)
                || ($operation === 'cancel' && !current_user_can('manage_woocommerce'))
            ) {
                wp_send_json_error(['message' => 'Недостаточно прав для этого действия.'], 403);
            }

            if (!check_ajax_referer(
                $this->nonce_key($operation, $order_id, $request_id),
                '_ajax_nonce',
                false
            )) {
                wp_send_json_error([
                    'message' => 'Проверка безопасности не пройдена. Обновите страницу заказа.',
                ], 403);
            }

            $order = wc_get_order($order_id);
            if (!$order instanceof WC_Order) {
                wp_send_json_error(['message' => 'Заказ не найден.'], 404);
            }

            $this->check_current_request($order, $request_id);

            return [$order, $request_id];
        }

        private function check_current_request($order, $request_id)
        {
            $order->read_meta_data(true);

            if (trim((string) $order->get_meta(self::META_REQUEST_ID)) !== $request_id) {
                wp_send_json_error([
                    'message' => 'Активная заявка заказа изменилась. Обновите страницу.',
                ], 409);
            }
        }

        private function nonce_key($operation, $order_id, $request_id)
        {
            return 'ydrtb_' . $operation . '_' . $order_id . '_' . $request_id;
        }

        // ==================== API ЯНДЕКСА ====================

        private function api_request($method, $path, array $params)
        {
            $token = trim((string) get_option('yandex_delivery_token', ''));

            if ($token === '') {
                throw new Exception('Не указан токен в настройках Yandex Delivery Russia.');
            }

            $base = (int) get_option('ydr_test_mode', 1) === 1
                ? 'https://b2b.taxi.tst.yandex.net'
                : 'https://b2b-authproxy.taxi.yandex.net';

            $url = $base . '/api/b2b/platform' . $path;

            $args = [
                'method'      => $method,
                'timeout'     => 30,
                'redirection' => 0,
                'headers'     => [
                    'Authorization' => 'Bearer ' . $token,
                    'Accept'        => 'application/json',
                ],
            ];

            if ($method === 'GET') {
                $url = add_query_arg($params, $url);
            } else {
                $args['headers']['Content-Type'] = 'application/json';
                $args['body'] = wp_json_encode($params);
            }

            $response = wp_remote_request($url, $args);

            if (is_wp_error($response)) {
                throw new Exception('Ошибка соединения: ' . $response->get_error_message());
            }

            $code = (int) wp_remote_retrieve_response_code($response);
            $data = json_decode(wp_remote_retrieve_body($response), true);

            if ($code < 200 || $code >= 300) {
                $detail = '';

                if (is_array($data)) {
                    $detail = $this->text_field($data, 'message');
                    if ($detail === '') {
                        $detail = $this->text_field($data, 'code');
                    }
                }

                throw new Exception('Яндекс вернул HTTP ' . $code
                    . ($detail !== '' ? ': ' . $detail : '.'));
            }

            if (!is_array($data)) {
                throw new Exception('Яндекс вернул некорректный ответ.');
            }

            return $data;
        }

        private function text_field(array $data, $key)
        {
            return isset($data[$key]) && is_string($data[$key])
                ? sanitize_text_field($data[$key])
                : '';
        }

        private function tracking_url($order)
        {
            return $this->clean_url($order->get_meta(self::META_TRACKING_URL));
        }

        private function clean_url($value)
        {
            if (!is_string($value)) {
                return '';
            }

            $value = trim($value);
            if (!preg_match('~^https?://~i', $value) || !wp_parse_url($value, PHP_URL_HOST)) {
                return '';
            }

            return esc_url_raw($value, ['http', 'https']);
        }
    }

    add_action('plugins_loaded', function () {
        if (class_exists('WooCommerce')) {
            new WC_Yandex_Delivery_Tracking_Buttons();
        }
    });
}