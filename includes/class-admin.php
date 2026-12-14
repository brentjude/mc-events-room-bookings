<?php
defined('ABSPATH') || exit;

/** Bookings menu: Waiting for payment (Confirm or Decline, receipt), Rooms, Settings. */
class MCERB_Admin {

    public static function init() {
        add_action('admin_menu', [__CLASS__, 'menu']);
        add_action('admin_post_mcerb_decide', [__CLASS__, 'decide']);
        add_action('admin_post_mcerb_receipt', ['MCERB_Receipts', 'serve']);
    }

    public static function menu() {
        add_menu_page(__('Bookings', 'mcerb'), __('Bookings', 'mcerb'), 'mcerb_manage', 'mcerb', [__CLASS__, 'waiting_page'], 'dashicons-calendar-alt', 26);
        add_submenu_page('mcerb', __('Waiting for payment', 'mcerb'), __('Waiting for payment', 'mcerb'), 'mcerb_manage', 'mcerb', [__CLASS__, 'waiting_page']);
        add_submenu_page('mcerb', __('Booking settings', 'mcerb'), __('Settings', 'mcerb'), 'manage_options', 'mcerb-settings', ['MCERB_Settings', 'render_page']);
    }

    public static function waiting_page() {
        if (!current_user_can('mcerb_manage')) {
            return;
        }
        $rows = MCERB_Bookings::waiting();
        $done = isset($_GET['mcerb_done']) ? sanitize_key($_GET['mcerb_done']) : '';
        echo '<div class="wrap"><h1>' . esc_html__('Waiting for payment', 'mcerb') . '</h1>';
        if ($done) {
            $msg = ['confirmed' => __('Booking confirmed.', 'mcerb'), 'declined' => __('Booking declined. Its hours are free again.', 'mcerb'), 'failed' => __('That booking is no longer waiting for payment.', 'mcerb')][$done] ?? '';
            if ($msg) {
                printf('<div class="notice notice-%s is-dismissible"><p>%s</p></div>', $done === 'failed' ? 'warning' : 'success', esc_html($msg));
            }
        }
        if (!$rows) {
            echo '<p>' . esc_html__('Nothing is waiting for payment.', 'mcerb') . '</p></div>';
            return;
        }
        echo '<table class="widefat striped"><thead><tr>';
        foreach ([__('Reference', 'mcerb'), __('Guest', 'mcerb'), __('Room or Event, and time', 'mcerb'), __('Total', 'mcerb'), __('Receipt', 'mcerb'), __('Held until', 'mcerb'), ''] as $h) {
            echo '<th scope="col">' . esc_html($h) . '</th>';
        }
        echo '</tr></thead><tbody>';
        foreach ($rows as $r) {
            $start = MCERB_Bookings::ts($r['starts_at']);
            $end = MCERB_Bookings::ts($r['ends_at']);
            $form = function ($status, $label, $class) use ($r) {
                return sprintf('<form method="post" action="%s" style="display:inline">%s<input type="hidden" name="action" value="mcerb_decide"><input type="hidden" name="id" value="%d"><input type="hidden" name="status" value="%s"><button class="button %s">%s</button></form> ',
                    esc_url(admin_url('admin-post.php')), wp_nonce_field('mcerb_decide_' . $r['id'], '_wpnonce', true, false), (int) $r['id'], esc_attr($status), esc_attr($class), esc_html($label));
            };
            printf('<tr><td><strong>%s</strong></td><td>%s<br>%s<br><a href="mailto:%s">%s</a></td><td>%s<br>%s, %s to %s</td><td>%s</td><td>%s</td><td>%s</td><td>%s%s</td></tr>',
                esc_html($r['ref']),
                esc_html($r['guest_name']), esc_html($r['guest_phone']), esc_attr($r['guest_email']), esc_html($r['guest_email']),
                esc_html($r['kind'] === 'event' ? sprintf(__('%1$s, %2$d Persons', 'mcerb'), get_the_title((int) $r['event_id']), $r['persons']) : get_the_title((int) $r['room_id'])), esc_html(wp_date('D, M j', $start)), esc_html(MCERB_Rest::time_label($start)), esc_html(MCERB_Rest::time_label($end)),
                esc_html(MCERB_Frontend::money((float) $r['amount'])) . ($r['pay_method'] ? '<br><span class="description">' . esc_html(MCERB_Settings::methods()[$r['pay_method']] ?? ($r['pay_method'] === 'gcash' ? 'GCash' : __('Bank transfer', 'mcerb'))) . '</span>' : ''),
                $r['receipt_file'] ? '<a href="' . esc_url(MCERB_Receipts::url((int) $r['id'])) . '" target="_blank" rel="noopener">' . esc_html__('Open receipt', 'mcerb') . '</a>' : esc_html__('Not sent yet', 'mcerb'),
                $r['receipt_file'] ? esc_html__('Until you decide', 'mcerb') : esc_html(wp_date('M j, g:i A', MCERB_Bookings::ts($r['hold_until']))),
                $form('confirmed', __('Confirm', 'mcerb'), 'button-primary'), $form('declined', __('Decline', 'mcerb'), ''));
        }
        echo '</tbody></table></div>';
    }

    public static function decide() {
        $id = absint($_POST['id'] ?? 0);
        $status = sanitize_key($_POST['status'] ?? '');
        if (!current_user_can('mcerb_manage') || !check_admin_referer('mcerb_decide_' . $id)) {
            wp_die(esc_html__('You can\'t do that.', 'mcerb'), '', ['response' => 403]);
        }
        $ok = MCERB_Bookings::decide($id, $status);
        wp_safe_redirect(add_query_arg('mcerb_done', $ok ? $status : 'failed', admin_url('admin.php?page=mcerb')));
        exit;
    }
}
