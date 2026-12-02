<?php
/**
 * Plugin Name: Отслеживание доставок (Яндекс и СДЭК)
 * Description: Общая таблица WooCommerce и проверка статусов отправлений каждые два часа.
 * Version: 1.0.0
 * Requires PHP: 7.4
 * Requires Plugins: woocommerce
 */
namespace ClubDeliveryTracking;

defined('ABSPATH') || exit;

const WAIT = 'ydr-await-pvz';
const TITLE = 'Ожидает в пункте выдачи';
// Сохраняем имена и аргументы задач прежних трекеров.
const QUEUES = [
    'yandex' => ['ydrss_scan_orders', 'ydrss_check_order', 'ydr-status-sync'],
    'cdek'   => ['ccss_scan', 'ccss_check', 'club-cdek-status'],
];

function register_status() {
    register_post_status('wc-' . WAIT, [
        'label' => TITLE, 'public' => true, 'exclude_from_search' => false,
        'show_in_admin_all_list' => true, 'show_in_admin_status_list' => true,
        'label_count' => _n_noop('Ожидает в пункте выдачи <span class="count">(%s)</span>', 'Ожидают в пункте выдачи <span class="count">(%s)</span>'),
    ]);
}

function statuses($all) {
    $out = [];
    foreach ($all as $key => $label) {
        $out[$key] = $label;
        if ($key === 'wc-in-delivery') $out['wc-' . WAIT] = TITLE;
    }
    $out['wc-' . WAIT] = TITLE;
    return $out;
}

function route($o) {
    if (function_exists('ClubDispatch\\route')) return \ClubDispatch\route($o);
    $r = $o->get_meta('_cd_route');
    $cdek = $r === 'cdek' || $o->get_meta('_cc_mode') || $o->get_meta('_cd_uuid');
    $rid = $o->get_meta('_ydr_request_id');
    if ($r === 'pickup') return 'pickup';
    if ($rid && $cdek) return 'conflict';
    if ($cdek) return 'cdek';
    foreach ($o->get_shipping_methods() as $s) {
        if ($s->get_method_id() === 'local_pickup') return 'pickup';
    }
    return ($rid || $o->get_meta('_yandex_pvz_id')) ? 'yandex' : 'none';
}

function query($page, $limit, $paginate = false) {
    return wc_get_orders([
        'type' => 'shop_order', 'status' => ['wc-in-delivery', 'wc-' . WAIT],
        'orderby' => 'ID', 'order' => 'ASC', 'page' => $page,
        'limit' => $limit, 'paginate' => $paginate,
    ]);
}

function reference($o, $carrier) {
    return trim((string) $o->get_meta($carrier === 'cdek' ? '_cd_uuid' : '_ydr_request_id'));
}

function eligible($o, $carrier) {
    if (!$o instanceof \WC_Order || $o->get_type() !== 'shop_order' ||
        !in_array($o->get_status(), ['in-delivery', WAIT], true) || route($o) !== $carrier) return false;
    $ref = reference($o, $carrier);
    return $carrier === 'cdek' ? wp_is_uuid($ref) && !$o->get_meta('_cd_cancel') : $ref !== '';
}

function available($carrier) {
    if ($carrier === 'yandex') return trim((string) get_option('yandex_delivery_token', '')) !== '';
    return function_exists('ClubCdek\\token') && function_exists('ClubCdek\\request') &&
        function_exists('ClubDispatch\\api') && function_exists('ClubDispatch\\newest');
}

function schedule() {
    foreach (QUEUES as [$tick, $job, $group]) {
        if (!as_has_scheduled_action($tick, [], $group)) {
            as_schedule_recurring_action(time() + 60, 2 * HOUR_IN_SECONDS, $tick, [], $group, true);
        }
    }
}

function scan($carrier) {
    if (!available($carrier)) return;
    [, $job, $group] = QUEUES[$carrier];
    $page = 1;
    $delay = 0;
    do {
        $orders = query($page++, 100);
        foreach ($orders as $o) {
            if (!eligible($o, $carrier)) continue;
            $args = [(int) $o->get_id()];
            if ($carrier === 'cdek') $args[] = reference($o, $carrier);
            if (!as_has_scheduled_action($job, $args, $group)) {
                as_schedule_single_action(time() + $delay++, $job, $args, $group, true);
            }
        }
    } while (count($orders) === 100);
}

function valid_code($code) {
    return is_string($code) && preg_match('/^[A-Z0-9_]{1,100}$/D', $code);
}

function yandex_status($ref) {
    $host = (int) get_option('ydr_test_mode', 1) === 1 ? 'https://b2b.taxi.tst.yandex.net' : 'https://b2b-authproxy.taxi.yandex.net';
    $response = wp_remote_get($host . '/api/b2b/platform/request/info?request_id=' . rawurlencode($ref), [
        'redirection' => 0, 'timeout' => 15,
        'headers' => ['Authorization' => 'Bearer ' . trim((string) get_option('yandex_delivery_token')), 'Accept' => 'application/json'],
    ]);
    if (is_wp_error($response)) throw new \RuntimeException('Ошибка соединения с Яндексом.');
    $http = (int) wp_remote_retrieve_response_code($response);
    if ($http !== 200) throw new \RuntimeException('Яндекс: HTTP ' . $http);
    $body = json_decode(wp_remote_retrieve_body($response), true);
    if (($body['request_id'] ?? null) !== $ref || !valid_code($body['state']['status'] ?? null)) {
        throw new \RuntimeException('Яндекс: неверный ID или статус.');
    }
    return $body['state']['status'];
}

function latest_status($history) {
    $latest = null;
    $result = '';
    foreach ($history as $row) {
        if (!empty($row['deleted'])) continue;
        $time = is_string($row['date_time'] ?? null) ? strtotime($row['date_time']) : false;
        $code = $row['code'] ?? null;
        if ($time === false || !valid_code($code)) return '';
        if ($latest === null || $time > $latest) {
            $latest = $time;
            $result = $code;
        } elseif ($time === $latest && $result !== $code) {
            $result = '';
        }
    }
    return $result;
}

function check($carrier, $id, $scheduled_uuid = null) {
    if (!available($carrier)) return;
    $o = wc_get_order($id);
    if (!eligible($o, $carrier)) return;
    $ref = reference($o, $carrier);
    $number = '';
    try {
        if ($carrier === 'yandex') {
            $code = yandex_status($ref);
        } else {
            if ($scheduled_uuid !== $ref) return;
            $body = \ClubDispatch\api('GET', 'orders/' . rawurlencode($ref));
            $entity = $body['entity'] ?? [];
            if (($entity['uuid'] ?? null) !== $ref || !empty($entity['is_return']) || !empty($entity['is_reverse'])) return;
            $delete = \ClubDispatch\newest($body['requests'] ?? [], 'DELETE');
            if (in_array($delete['state'] ?? '', ['ACCEPTED', 'WAITING', 'SUCCESSFUL'], true)) return;
            $number = (string) ($entity['cdek_number'] ?? '');
            $code = latest_status($entity['statuses'] ?? []);
            if ($code === '') throw new \RuntimeException('Не определён текущий статус СДЭК.');
        }
    } catch (\Throwable $e) {
        $reason = $carrier === 'cdek' ? 'Ошибка проверки СДЭК (код ' . (int) $e->getCode() . ').' : $e->getMessage();
        wc_get_logger()->warning('Заказ #' . (int) $id . ': ' . $reason, ['source' => QUEUES[$carrier][2]]);
        return;
    }

    // Проверяем заказ повторно: во время запроса менеджер мог заменить заявку.
    $o = wc_get_order($id);
    if (!eligible($o, $carrier) || reference($o, $carrier) !== $ref) return;
    if ($carrier === 'cdek') {
        $saved = (string) $o->get_meta('_cd_number');
        if ($saved !== '' && $saved !== $number) return;
        $o->update_meta_data('_ccss_last', ['uuid' => $ref, 'code' => $code, 'at' => time()]);
        $delivered = $code === 'DELIVERED';
        $pickup = in_array($code, ['READY_FOR_PICKUP', 'POSTOMAT_POSTED'], true) && in_array($o->get_meta('_cc_mode'), ['office', 'locker'], true);
    } else {
        $o->update_meta_data('_ydrss_api_status', $code);
        $o->update_meta_data('_ydrss_checked', time());
        $delivered = in_array($code, ['DELIVERY_TRANSMITTED_TO_RECIPIENT', 'DELIVERY_DELIVERED'], true);
        $pickup = $code === 'DELIVERY_ARRIVED_PICKUP_POINT';
    }
    $o->save_meta_data();
    $target = $delivered ? 'completed' : ($pickup && $o->get_status() === 'in-delivery' ? WAIT : '');
    if ($target && !$o->update_status($target, ($carrier === 'cdek' ? 'СДЭК: ' : 'Яндекс Доставка: ') . $code . '.')) {
        wc_get_logger()->warning('Заказ #' . (int) $id . ': не удалось изменить статус.', ['source' => QUEUES[$carrier][2]]);
    }
}

// Единственный владелец страницы ydrss: подмена чужого callback не требуется.
function screen() {
    if (!current_user_can('manage_woocommerce')) return;
    $page = max(1, absint($_GET['paged'] ?? 1));
    $list = query($page, 30, true);
    $names = ['cdek' => 'СДЭК', 'yandex' => 'Яндекс', 'conflict' => 'Конфликт служб', 'pickup' => 'Самовывоз'];
    echo '<div class="wrap"><h1>Отслеживание доставок</h1>';
    foreach (QUEUES as $carrier => [$tick, $job, $group]) {
        $next = function_exists('as_next_scheduled_action') ? as_next_scheduled_action($tick, [], $group) : false;
        $label = is_numeric($next) ? wp_date('d.m.Y H:i', (int) $next) : 'ожидает планирования';
        if (!available($carrier)) $label = $carrier === 'cdek' ? 'опрос недоступен: проверьте club-cdek и club-dispatch' : 'опрос недоступен: не задан токен Яндекса';
        echo '<p>' . esc_html($names[$carrier] . ' — ' . $label) . '</p>';
    }
    if (!isset(wc_get_order_statuses()['wc-in-delivery'])) echo '<p>Внимание: статус wc-in-delivery не зарегистрирован.</p>';
    echo '<table class="widefat striped"><thead><tr><th>Заказ</th><th>WooCommerce</th><th>Служба</th><th>Заявка / накладная</th><th>Статус API</th><th>Успешная проверка</th></tr></thead><tbody>';
    foreach ($list->orders as $o) {
        $carrier = route($o);
        $ref = $code = '';
        $at = 0;
        if ($carrier === 'cdek') {
            $uuid = reference($o, $carrier);
            $ref = $o->get_meta('_cd_number') ?: $uuid;
            $last = $o->get_meta('_ccss_last');
            if ($uuid !== '' && ($last['uuid'] ?? null) === $uuid) {
                $code = $last['code'] ?? '';
                $at = (int) ($last['at'] ?? 0);
            }
            if ($o->get_meta('_cd_cancel')) $code = 'Запрошена отмена';
        } elseif ($carrier === 'yandex') {
            $ref = reference($o, $carrier);
            $code = $o->get_meta('_ydrss_api_status');
            $at = (int) $o->get_meta('_ydrss_checked');
        }
        printf('<tr><td><a href="%s">#%s</a></td>', esc_url($o->get_edit_order_url()), esc_html($o->get_order_number()));
        foreach ([wc_get_order_status_name($o->get_status()), $names[$carrier] ?? '—', $ref ?: 'Нет активной заявки', $code ?: '—', $at ? wp_date('d.m.Y H:i', $at) : '—'] as $value) {
            echo '<td>' . esc_html($value) . '</td>';
        }
        echo '</tr>';
    }
    if (!$list->orders) echo '<tr><td colspan="6">Нет заказов для отслеживания.</td></tr>';
    echo '</tbody></table>';
    echo wp_kses_post((string) paginate_links(['base' => admin_url('admin.php?page=ydrss&paged=%#%'), 'format' => '', 'current' => $page, 'total' => $list->max_num_pages]));
    echo '</div>';
}

add_action('before_woocommerce_init', static function () {
    if (class_exists(\Automattic\WooCommerce\Utilities\FeaturesUtil::class)) {
        \Automattic\WooCommerce\Utilities\FeaturesUtil::declare_compatibility('custom_order_tables', __FILE__, true);
    }
});

function legacy_active() {
    return class_exists('YDR_Order_Status_Sync') || function_exists('ClubCdekStatus\\ready');
}

add_action('plugins_loaded', static function () {
    if (legacy_active() || !function_exists('wc_get_orders')) {
        add_action('admin_notices', static function () {
            if (!current_user_can('activate_plugins')) return;
            echo '<div class="notice notice-warning"><p>Общий трекер не запущен. Включите WooCommerce и отключите оба старых плагина отслеживания статусов.</p></div>';
        });
        return;
    }
    add_action('init', __NAMESPACE__ . '\\register_status');
    add_filter('wc_order_statuses', __NAMESPACE__ . '\\statuses', 30);
    add_action('admin_menu', static function () {
        add_submenu_page('woocommerce', 'Отслеживание доставок', 'Отслеживание доставок', 'manage_woocommerce', 'ydrss', __NAMESPACE__ . '\\screen');
    }, 99);
    add_action('action_scheduler_init', __NAMESPACE__ . '\\schedule');
    foreach (QUEUES as $carrier => [$tick, $job, $group]) {
        add_action($tick, static function () use ($carrier) { scan($carrier); });
        add_action($job, static function ($id, $uuid = null) use ($carrier) { check($carrier, $id, $uuid); }, 10, 2);
    }
}, 30);

register_deactivation_hook(__FILE__, static function () {
    if (legacy_active() || !function_exists('as_unschedule_all_actions')) return;
    foreach (QUEUES as [$tick, $job, $group]) {
        as_unschedule_all_actions($tick, null, $group);
        as_unschedule_all_actions($job, null, $group);
    }
});
