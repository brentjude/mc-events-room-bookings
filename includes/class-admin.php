<?php
defined('ABSPATH') || exit;

/** Bookings menu: Bookings (filters, search, Confirm / Decline / Delete, receipts), Calendar, Settings. */
class MCERB_Admin {

    public static function init() {
        add_action('admin_menu', [__CLASS__, 'menu']);
        add_action('admin_menu', [__CLASS__, 'menu_order'], 999);
        add_action('admin_post_mcerb_decide', [__CLASS__, 'decide']);
        add_action('admin_post_mcerb_delete', [__CLASS__, 'delete']);
        add_action('admin_post_mcerb_walkin', [__CLASS__, 'walkin_save']);
        add_action('admin_post_mcerb_receipt', ['MCERB_Receipts', 'serve']);
    }

    public static function menu() {
        $waiting = current_user_can('mcerb_manage') ? MCERB_Bookings::counts()['waiting'] : 0;
        $badge = $waiting ? sprintf(' <span class="awaiting-mod count-%1$d"><span class="pending-count">%1$d</span></span>', $waiting) : '';
        add_menu_page(__('Bookings', 'mcerb'), __('Bookings', 'mcerb') . $badge, 'mcerb_manage', 'mcerb', [__CLASS__, 'bookings_page'], 'dashicons-calendar-alt', 26);
        add_submenu_page('mcerb', __('Bookings', 'mcerb'), __('Bookings', 'mcerb') . $badge, 'mcerb_manage', 'mcerb', [__CLASS__, 'bookings_page']);
        add_submenu_page('mcerb', __('Calendar', 'mcerb'), __('Calendar', 'mcerb'), 'mcerb_manage', 'mcerb-calendar', [__CLASS__, 'calendar_page']);
        add_submenu_page('mcerb', __('Booking settings', 'mcerb'), __('Settings', 'mcerb'), 'manage_options', 'mcerb-settings', ['MCERB_Settings', 'render_page']);
    }

    /** Rooms, Events and Blocks attach themselves first; put Bookings and Calendar at the top. */
    public static function menu_order() {
        global $submenu;
        if (empty($submenu['mcerb'])) {
            return;
        }
        $top = array_filter($submenu['mcerb'], function ($item) { return in_array($item[2], ['mcerb', 'mcerb-calendar'], true); });
        $submenu['mcerb'] = array_merge(array_values($top), array_values(array_diff_key($submenu['mcerb'], $top)));
    }

    public static function status_label(string $s): string {
        return [
            'pending' => __('Waiting for payment', 'mcerb'),
            'confirmed' => __('Confirmed', 'mcerb'),
            'declined' => __('Declined', 'mcerb'),
            'expired' => __('Expired', 'mcerb'),
            'cancelled' => __('Cancelled', 'mcerb'),
        ][$s] ?? $s;
    }

    public static function bookings_page() {
        if (!current_user_can('mcerb_manage')) {
            return;
        }
        $filter = isset($_GET['status'], MCERB_Bookings::FILTERS[$_GET['status']]) ? sanitize_key($_GET['status']) : 'waiting';
        $q = trim(sanitize_text_field(wp_unslash($_GET['s'] ?? '')));
        $page = max(1, absint($_GET['paged'] ?? 1));
        [$rows, $total] = MCERB_Bookings::search($filter, $q, $page);
        $counts = MCERB_Bookings::counts();
        $base = admin_url('admin.php?page=mcerb');
        if (isset($_GET['walkin'])) {
            self::walkin_page();
            return;
        }

        echo '<div class="wrap"><h1 class="wp-heading-inline">' . esc_html__('Bookings', 'mcerb') . '</h1>';
        printf(' <a href="%s" class="page-title-action">%s</a>', esc_url(add_query_arg('walkin', 'room', $base)), esc_html__('Add walk-in', 'mcerb'));
        echo '<hr class="wp-header-end">';
        $done = isset($_GET['mcerb_done']) ? sanitize_key($_GET['mcerb_done']) : '';
        $msg = ['confirmed' => __('Booking confirmed.', 'mcerb'), 'declined' => __('Booking declined. Its time or places are free again.', 'mcerb'),
                'deleted' => __('Booking deleted for good. No email was sent.', 'mcerb'), 'failed' => __('That booking is no longer waiting for payment.', 'mcerb'),
                'walkin' => __('Walk-in saved and confirmed.', 'mcerb')][$done] ?? '';
        if ($msg) {
            printf('<div class="notice notice-%s is-dismissible"><p>%s</p></div>', $done === 'failed' ? 'warning' : 'success', esc_html($msg));
        }

        echo '<ul class="subsubsub">';
        $links = [];
        foreach (['waiting' => __('Waiting for payment', 'mcerb'), 'confirmed' => __('Confirmed', 'mcerb'), 'closed' => __('Declined or expired', 'mcerb'), 'all' => __('All', 'mcerb')] as $k => $label) {
            $links[] = sprintf('<li><a href="%s"%s>%s <span class="count">(%d)</span></a>', esc_url(add_query_arg('status', $k, $base)),
                ($q === '' && $k === $filter) ? ' class="current" aria-current="page"' : '', esc_html($label), $counts[$k]);
        }
        echo implode(' |</li>', $links) . '</li></ul>'; // phpcs:ignore WordPress.Security.EscapeOutput -- escaped above

        printf('<form method="get" class="search-form" style="float:right;margin:8px 0"><input type="hidden" name="page" value="mcerb"><input type="hidden" name="status" value="%s"><label class="screen-reader-text" for="mcerb-s">%s</label><input type="search" id="mcerb-s" name="s" value="%s" placeholder="%s" style="width:280px"> <button class="button">%s</button></form><br class="clear">',
            esc_attr($filter), esc_html__('Search bookings', 'mcerb'), esc_attr($q), esc_attr__('Reference, name, email or mobile', 'mcerb'), esc_html__('Search', 'mcerb'));
        if ($q !== '') {
            printf('<p>%s <a href="%s">%s</a></p>', esc_html(sprintf(_n('%1$d booking matches "%2$s", in every status.', '%1$d bookings match "%2$s", in every status.', $total, 'mcerb'), $total, $q)),
                esc_url(add_query_arg('status', $filter, $base)), esc_html__('Clear search', 'mcerb'));
        }

        if (!$rows) {
            echo '<p>' . esc_html($q !== '' ? __('No bookings match that.', 'mcerb') : ($filter === 'waiting' ? __('Nothing is waiting for payment.', 'mcerb') : __('No bookings here yet.', 'mcerb'))) . '</p></div>';
            return;
        }

        echo '<table class="widefat striped mcerb-bookings"><thead><tr>';
        foreach ([__('Reference', 'mcerb'), __('Guest', 'mcerb'), __('Type', 'mcerb'), __('When', 'mcerb'), __('Total', 'mcerb'), __('Status', 'mcerb'), __('Actions', 'mcerb')] as $h) {
            echo '<th scope="col">' . esc_html($h) . '</th>';
        }
        echo '</tr></thead><tbody>';
        $methods = self::method_labels();
        foreach ($rows as $r) {
            $id = (int) $r['id'];
            $start = MCERB_Bookings::ts($r['starts_at']);
            $end = MCERB_Bookings::ts($r['ends_at']);
            $post = function ($action, $fields, $label, $class, $confirm = '', $extra = '') use ($id) {
                $hidden = '';
                foreach ($fields as $k => $v) {
                    $hidden .= sprintf('<input type="hidden" name="%s" value="%s">', esc_attr($k), esc_attr($v));
                }
                return sprintf('<form method="post" action="%s" %s>%s<input type="hidden" name="action" value="%s"><input type="hidden" name="id" value="%d">%s' . $extra . '<button class="%s">%s</button></form> ',
                    esc_url(admin_url('admin-post.php')), $confirm ? 'class="mcerb-del" onsubmit="return confirm(' . esc_attr(wp_json_encode($confirm)) . ')"' : 'style="display:inline"',
                    wp_nonce_field($action . '_' . $id, '_wpnonce', true, false), esc_attr($action), $id, $hidden, esc_attr($class), esc_html($label));
            };
            $type = $r['kind'] === 'event'
                ? '<strong>' . esc_html__('Event', 'mcerb') . '</strong> · ' . esc_html(sprintf(_n('%1$s, %2$d Person', '%1$s, %2$d Persons', (int) $r['persons'], 'mcerb'), get_the_title((int) $r['event_id']), $r['persons']))
                : '<strong>' . esc_html__('Room', 'mcerb') . '</strong> · ' . esc_html(get_the_title((int) $r['room_id']));
            $status = '<span class="mcerb-st mcerb-st-' . esc_attr($r['status']) . '">' . esc_html(self::status_label($r['status'])) . '</span>';
            if ($r['source'] === 'walkin') {
                $status .= ' <span class="mcerb-st">' . esc_html__('Walk-in', 'mcerb') . '</span>';
            }
            if ($r['terms_at']) {
                $status .= '<br><span class="description">' . esc_html(sprintf(__('Agreed to Terms %s', 'mcerb'), wp_date('M j, g:i A', MCERB_Bookings::ts($r['terms_at'])))) . '</span>';
            }
            if ($r['receipt_file']) {
                $status .= '<br><a href="' . esc_url(MCERB_Receipts::url($id)) . '" target="_blank" rel="noopener">' . esc_html__('View receipt', 'mcerb') . '</a>';
            } elseif ($r['status'] === 'pending') {
                $status .= '<br><span class="description">' . esc_html(sprintf(__('No receipt yet. Held until %s', 'mcerb'), wp_date('M j, g:i A', MCERB_Bookings::ts($r['hold_until'])))) . '</span>';
            }
            $actions = '';
            if ($r['status'] === 'pending') {
                $actions .= $post('mcerb_decide', ['status' => 'confirmed'], __('Confirm', 'mcerb'), 'button button-primary') . '<details class="mcerb-decline"><summary>' . esc_html__('Decline', 'mcerb') . '</summary>'
                    . $post('mcerb_decide', ['status' => 'declined'], __('Decline and email the Guest', 'mcerb'), 'button', '', sprintf('<label>%s<input type="text" name="reason" maxlength="300" placeholder="%s"></label>', esc_html__('Reason (optional)', 'mcerb'), esc_attr__('The receipt shows the wrong amount', 'mcerb')))
                    . '</details>';
            }
            $actions .= $post('mcerb_delete', [], __('Delete', 'mcerb'), '', sprintf(__('Delete %s for good? No email is sent. This can\'t be undone.', 'mcerb'), $r['ref']));
            printf('<tr><td><strong>%s</strong></td><td>%s<br>%s<br><a href="mailto:%s">%s</a></td><td>%s</td><td>%s<br>%s to %s</td><td>%s</td><td>%s</td><td>%s</td></tr>',
                esc_html($r['ref']), esc_html($r['guest_name']), esc_html($r['guest_phone']), esc_attr($r['guest_email']), esc_html($r['guest_email']),
                $type, // phpcs:ignore WordPress.Security.EscapeOutput -- escaped above
                esc_html(wp_date('D, M j, Y', $start)), esc_html(MCERB_Rest::time_label($start)), esc_html(MCERB_Rest::time_label($end)),
                esc_html(MCERB_Frontend::money((float) $r['amount']))
                    . ((float) $r['discount'] > 0 ? '<br><span class="description">' . esc_html(sprintf(__('%1$s: -%2$s', 'mcerb'), $r['promo_code'], MCERB_Frontend::money((float) $r['discount']))) . '</span>' : '')
                    . (isset($methods[$r['pay_method']]) ? '<br><span class="description">' . esc_html($methods[$r['pay_method']]) . '</span>' : ''),
                $status, $actions); // phpcs:ignore WordPress.Security.EscapeOutput -- escaped above
        }
        echo '</tbody></table>';
        $pages = (int) ceil($total / 50);
        if ($pages > 1) {
            echo '<div class="tablenav"><div class="tablenav-pages">' . paginate_links(['base' => add_query_arg('paged', '%#%'), 'format' => '', 'current' => $page, 'total' => $pages]) . '</div></div>'; // phpcs:ignore WordPress.Security.EscapeOutput
        }
        echo '<style>.mcerb-st{display:inline-block;padding:2px 8px;border-radius:10px;font-weight:600;font-size:12px;background:#f0f0f1}.mcerb-st-pending{background:#fcf0d0;color:#6b4a00}.mcerb-st-confirmed{background:#d8f0dc;color:#14532d}.mcerb-st-declined,.mcerb-st-expired,.mcerb-st-cancelled{background:#f0f0f1;color:#50575e}.mcerb-bookings td{vertical-align:top}.mcerb-bookings td:first-child{white-space:nowrap}.mcerb-bookings .mcerb-del{display:block;margin-top:6px}.mcerb-decline{display:inline-block;vertical-align:top}.mcerb-decline summary{display:inline-block;cursor:pointer;color:#2271b1;text-decoration:underline;padding:4px 0}.mcerb-decline[open] form{display:block!important;margin-top:6px}.mcerb-decline label{display:block;margin-bottom:6px}.mcerb-decline input[type=text]{display:block;width:100%;max-width:240px}.mcerb-bookings .mcerb-del button{padding:0;border:0;background:none;color:#b32d2e;text-decoration:underline;cursor:pointer;min-height:0}</style></div>';
    }

    public static function method_labels(): array {
        return ['cash' => __('Cash', 'mcerb'), 'gcash' => 'GCash', 'bank' => __('Bank transfer', 'mcerb')];
    }

    /** Add walk-in: a Room booking or Event tickets entered at the counter, Confirmed at once. */
    private static function walkin_page() {
        $kind = $_GET['walkin'] === 'event' ? 'event' : 'room';
        $base = admin_url('admin.php?page=mcerb&walkin=');
        $old = (array) get_transient('mcerb_walkin_' . get_current_user_id());
        delete_transient('mcerb_walkin_' . get_current_user_id());
        $v = function ($k, $d = '') use ($old) { return isset($old[$k]) ? (string) $old[$k] : $d; };
        echo '<div class="wrap"><h1>' . esc_html__('Add walk-in', 'mcerb') . '</h1>';
        if (!empty($old['error'])) {
            printf('<div class="notice notice-error"><p>%s</p></div>', esc_html($old['error']));
        }
        printf('<nav class="nav-tab-wrapper" style="margin-bottom:12px"><a href="%s" class="nav-tab%s">%s</a><a href="%s" class="nav-tab%s">%s</a></nav>',
            esc_url($base . 'room'), $kind === 'room' ? ' nav-tab-active' : '', esc_html__('Room booking', 'mcerb'),
            esc_url($base . 'event'), $kind === 'event' ? ' nav-tab-active' : '', esc_html__('Event tickets', 'mcerb'));
        printf('<form method="post" action="%s"><input type="hidden" name="action" value="mcerb_walkin"><input type="hidden" name="kind" value="%s">', esc_url(admin_url('admin-post.php')), esc_attr($kind));
        wp_nonce_field('mcerb_walkin');
        echo '<table class="form-table">';
        $row = function ($label, $html, $for = '') {
            printf('<tr><th scope="row">%s</th><td>%s</td></tr>', $for ? '<label for="' . esc_attr($for) . '">' . esc_html($label) . '</label>' : esc_html($label), $html); // phpcs:ignore WordPress.Security.EscapeOutput -- callers escape
        };
        if ($kind === 'room') {
            $opts = '';
            foreach (MCERB_Rooms::all() as $rm) {
                $opts .= sprintf('<option value="%d" %s>%s</option>', $rm['id'], selected($v('room'), (string) $rm['id'], false), esc_html($rm['name']));
            }
            $row(__('Room', 'mcerb'), '<select id="mcerb-w-room" name="room">' . $opts . '</select>', 'mcerb-w-room');
            $row(__('Date', 'mcerb'), sprintf('<input id="mcerb-w-date" name="date" type="date" value="%s" required>', esc_attr($v('date', wp_date('Y-m-d')))), 'mcerb-w-date');
            $row(__('From', 'mcerb'), sprintf('<input id="mcerb-w-from" name="from" type="time" step="1800" value="%s" required>', esc_attr($v('from'))), 'mcerb-w-from');
            $row(__('Hours', 'mcerb'), sprintf('<input id="mcerb-w-hours" name="hours" type="number" min="1" max="24" value="%s" required>', esc_attr($v('hours', '1'))), 'mcerb-w-hours');
        } else {
            $dates = MCERB_Events::upcoming();
            $pick = (int) ($_GET['date_id'] ?? $v('date_id', $dates ? (string) $dates[0]['id'] : '0'));
            $opts = '';
            foreach ($dates as $d) {
                $opts .= sprintf('<option value="%d" %s>%s</option>', $d['id'], selected($pick, $d['id'], false), esc_html(get_the_title($d['event_id']) . ' · ' . MCERB_Events::when($d)));
            }
            $row(__('Event date', 'mcerb'), $dates ? '<select id="mcerb-w-date" name="date_id" onchange="location.href=' . esc_attr(wp_json_encode($base . 'event&date_id=')) . '+this.value">' . $opts . '</select>' : esc_html__('No upcoming Events.', 'mcerb'), 'mcerb-w-date');
            $date = $pick ? MCERB_Events::date($pick) : null;
            if ($date) {
                $event = MCERB_Events::config($date['event_id']);
                $left = MCERB_Events::left($event, $pick);
                $html = '';
                foreach ($event['tickets'] as $t) {
                    $html .= sprintf('<p><label><input name="tickets[%1$s]" type="number" min="0" max="50" value="%2$s" style="width:70px"> %3$s, %4$s</label></p>',
                        esc_attr($t['id']), esc_attr($old['tickets'][$t['id']] ?? '0'), esc_html($t['name']), esc_html(MCERB_Frontend::money((float) $t['price'])));
                }
                $html .= $left === null ? '' : '<p class="description">' . esc_html(sprintf(__('%d places left.', 'mcerb'), $left)) . '</p>';
                $row(__('Persons', 'mcerb'), $html);
            }
        }
        $row(__('Name', 'mcerb'), sprintf('<input id="mcerb-w-name" name="name" type="text" class="regular-text" value="%s" required>', esc_attr($v('name'))), 'mcerb-w-name');
        $row(__('Mobile number', 'mcerb'), sprintf('<input id="mcerb-w-phone" name="phone" type="tel" class="regular-text" value="%s" required>', esc_attr($v('phone'))), 'mcerb-w-phone');
        $row(__('Email (optional)', 'mcerb'), sprintf('<input id="mcerb-w-email" name="email" type="email" class="regular-text" value="%s"><p class="description">%s</p>', esc_attr($v('email')), esc_html__('With an email, the Guest gets the confirmed email.', 'mcerb')), 'mcerb-w-email');
        $row(__('Promo code', 'mcerb'), sprintf('<input id="mcerb-w-promo" name="promo" type="text" value="%s" style="text-transform:uppercase">', esc_attr($v('promo'))), 'mcerb-w-promo');
        $m = '';
        foreach (self::method_labels() as $k => $l) {
            $m .= sprintf('<label style="margin-right:16px"><input type="radio" name="method" value="%s" %s> %s</label>', esc_attr($k), checked($v('method', 'cash'), $k, false), esc_html($l));
        }
        $row(__('Paid with', 'mcerb'), $m);
        echo '</table>';
        submit_button(__('Save walk-in', 'mcerb'));
        echo '</form></div>';
    }

    public static function walkin_save() {
        if (!current_user_can('mcerb_manage') || !check_admin_referer('mcerb_walkin')) {
            wp_die(esc_html__('You can\'t do that.', 'mcerb'), '', ['response' => 403]);
        }
        $in = wp_unslash($_POST);
        $kind = ($in['kind'] ?? '') === 'event' ? 'event' : 'room';
        $guest = ['name' => $in['name'] ?? '', 'phone' => $in['phone'] ?? '', 'email' => $in['email'] ?? '', 'promo' => $in['promo'] ?? ''];
        $opts = ['walkin' => true, 'method' => isset(self::method_labels()[$in['method'] ?? '']) ? $in['method'] : 'cash'];
        if ($kind === 'room') {
            $start = DateTimeImmutable::createFromFormat('Y-m-d H:i', ($in['date'] ?? '') . ' ' . ($in['from'] ?? ''), wp_timezone());
            $starts = [];
            for ($i = 0; $start && $i < min(24, max(1, (int) ($in['hours'] ?? 1))); $i++) {
                $starts[] = $start->getTimestamp() + $i * 3600;
            }
            $row = MCERB_Bookings::create_room_booking((int) ($in['room'] ?? 0), (string) ($in['date'] ?? ''), $starts, $guest, $opts);
        } else {
            $date = MCERB_Events::date((int) ($in['date_id'] ?? 0));
            $want = array_filter(array_map('intval', (array) ($in['tickets'] ?? [])));
            $row = $date ? MCERB_Bookings::create_event_purchase($date['event_id'], $date['id'], $want, $guest, $opts) : new WP_Error('mcerb_event', __('Pick an Event date.', 'mcerb'));
        }
        if (is_wp_error($row)) {
            $fields = (array) ($row->get_error_data()['fields'] ?? []);
            $in['error'] = $fields ? implode(' ', $fields) : $row->get_error_message();
            set_transient('mcerb_walkin_' . get_current_user_id(), $in, 300);
            wp_safe_redirect(admin_url('admin.php?page=mcerb&walkin=' . $kind . ($kind === 'event' ? '&date_id=' . (int) ($in['date_id'] ?? 0) : '')));
            exit;
        }
        wp_safe_redirect(admin_url('admin.php?page=mcerb&status=confirmed&mcerb_done=walkin'));
        exit;
    }

    public static function decide() {
        $id = absint($_POST['id'] ?? 0);
        $status = sanitize_key($_POST['status'] ?? '');
        if (!current_user_can('mcerb_manage') || !check_admin_referer('mcerb_decide_' . $id)) {
            wp_die(esc_html__('You can\'t do that.', 'mcerb'), '', ['response' => 403]);
        }
        $ok = MCERB_Bookings::decide($id, $status, $status === 'declined' ? sanitize_text_field(wp_unslash($_POST['reason'] ?? '')) : '');
        wp_safe_redirect(add_query_arg('mcerb_done', $ok ? $status : 'failed', wp_get_referer() ?: admin_url('admin.php?page=mcerb')));
        exit;
    }

    public static function delete() {
        $id = absint($_POST['id'] ?? 0);
        if (!current_user_can('mcerb_manage') || !check_admin_referer('mcerb_delete_' . $id)) {
            wp_die(esc_html__('You can\'t do that.', 'mcerb'), '', ['response' => 403]);
        }
        $ok = MCERB_Bookings::delete($id);
        wp_safe_redirect(add_query_arg('mcerb_done', $ok ? 'deleted' : 'failed', remove_query_arg('mcerb_done', wp_get_referer() ?: admin_url('admin.php?page=mcerb'))));
        exit;
    }

    /** One month; each day lists chips: Room bookings (waiting outlined), Event dates with Persons sold, Private events, Blocks. */
    public static function calendar_page() {
        if (!current_user_can('mcerb_manage')) {
            return;
        }
        global $wpdb;
        $tz = wp_timezone();
        $month = isset($_GET['month']) && preg_match('/^\d{4}-\d{2}$/', $_GET['month']) ? sanitize_text_field($_GET['month']) : wp_date('Y-m');
        $first = new DateTimeImmutable($month . '-01', $tz);
        $next = $first->modify('+1 month');
        [$from, $to] = [$first->getTimestamp(), $next->getTimestamp()];
        $days = [];
        $add = function (int $ts, array $chip) use (&$days) {
            $days[wp_date('Y-m-d', $ts)][] = $chip + ['ts' => $ts];
        };

        MCERB_Bookings::expire_holds();
        $rows = $wpdb->get_results($wpdb->prepare('SELECT * FROM ' . MCERB_Schema::bookings_table() . " WHERE kind = 'room' AND status IN ('pending', 'confirmed') AND starts_at >= %s AND starts_at < %s",
            MCERB_Bookings::utc($from), MCERB_Bookings::utc($to)), ARRAY_A);
        foreach ($rows as $r) {
            $s = MCERB_Bookings::ts($r['starts_at']);
            $add($s, ['kind' => $r['status'] === 'confirmed' ? 'room' : 'room-waiting', 'time' => MCERB_Rest::time_label($s),
                'text' => get_the_title((int) $r['room_id']) . ' · ' . $r['ref'], 'url' => admin_url('admin.php?page=mcerb&status=all&s=' . rawurlencode($r['ref'])),
                'title' => sprintf('%s, %s', $r['guest_name'], self::status_label($r['status']))]);
        }
        $dates = $wpdb->get_results($wpdb->prepare('SELECT d.* FROM ' . MCERB_Schema::dates_table() . " d JOIN {$wpdb->posts} p ON p.ID = d.event_id AND p.post_status = 'publish' WHERE d.starts_at >= %s AND d.starts_at < %s",
            MCERB_Bookings::utc($from), MCERB_Bookings::utc($to)), ARRAY_A);
        foreach ($dates as $r) {
            $d = MCERB_Events::date_row($r);
            $private = MCERB_Events::is_private($d['event_id']);
            $e = MCERB_Events::config($d['event_id']);
            $sold = array_sum(MCERB_Events::sold($d['id']));
            $add($d['start'], ['kind' => $private ? 'private' : 'event', 'time' => MCERB_Rest::time_label($d['start']),
                'text' => ($private ? __('Private: ', 'mcerb') : '') . $e['title'] . ($e['tickets'] && !$private ? ' · ' . ($e['cap'] ? sprintf(__('%1$d/%2$d sold', 'mcerb'), $sold, $e['cap']) : sprintf(__('%d sold', 'mcerb'), $sold)) : ''),
                'url' => get_edit_post_link($d['event_id'], 'raw'), 'title' => MCERB_Events::when($d)]);
        }
        foreach (get_posts(['post_type' => MCERB_Blocks::TYPE, 'post_status' => 'publish', 'numberposts' => -1, 'meta_query' => [['key' => '_mcerb_date', 'value' => [$first->format('Y-m-d'), $next->modify('-1 day')->format('Y-m-d')], 'compare' => 'BETWEEN', 'type' => 'DATE']]]) as $b) {
            $span = MCERB_Blocks::span($b->ID);
            if ($span) {
                $whole = !get_post_meta($b->ID, '_mcerb_to', true);
                $add($span[0], ['kind' => 'block', 'time' => $whole ? __('All day', 'mcerb') : MCERB_Rest::time_label($span[0]), 'text' => get_the_title($b) ?: __('Block', 'mcerb'),
                    'url' => get_edit_post_link($b->ID, 'raw'), 'title' => __('Block', 'mcerb')]);
            }
        }
        foreach ($days as &$list) {
            usort($list, function ($a, $b) { return $a['ts'] <=> $b['ts']; });
        }
        unset($list);

        $url = function ($m) { return admin_url('admin.php?page=mcerb-calendar&month=' . $m); };
        echo '<div class="wrap mcerb-cal"><h1 class="wp-heading-inline">' . esc_html__('Calendar', 'mcerb') . '</h1><hr class="wp-header-end">';
        printf('<div class="mcerb-cal-bar"><h2>%s</h2><p><a class="button" href="%s">&lsaquo; %s</a> <a class="button" href="%s">%s</a> <a class="button" href="%s">%s &rsaquo;</a></p></div>',
            esc_html(wp_date('F Y', $from)), esc_url($url($first->modify('-1 month')->format('Y-m'))), esc_html__('Previous', 'mcerb'),
            esc_url($url(wp_date('Y-m'))), esc_html__('Today', 'mcerb'), esc_url($url($next->format('Y-m'))), esc_html__('Next', 'mcerb'));
        echo '<ul class="mcerb-legend">';
        foreach (['room' => __('Room booking, confirmed', 'mcerb'), 'room-waiting' => __('Room booking, waiting for payment', 'mcerb'), 'event' => __('Event', 'mcerb'), 'private' => __('Private event', 'mcerb'), 'block' => __('Block', 'mcerb')] as $k => $label) {
            printf('<li><span class="mcerb-chip mcerb-chip-%s" aria-hidden="true"></span> %s</li>', esc_attr($k), esc_html($label));
        }
        echo '</ul><div class="mcerb-grid" role="grid">';
        $sow = (int) get_option('start_of_week', 1);
        for ($i = 0; $i < 7; $i++) {
            echo '<div class="mcerb-dow" role="columnheader">' . esc_html($GLOBALS['wp_locale']->get_weekday_abbrev($GLOBALS['wp_locale']->get_weekday(($sow + $i) % 7))) . '</div>';
        }
        $lead = ((int) $first->format('w') - $sow + 7) % 7;
        $count = (int) $first->format('t');
        $today = wp_date('Y-m-d');
        for ($i = 0; $i < $lead; $i++) {
            echo '<div class="mcerb-day is-out"></div>';
        }
        for ($n = 1; $n <= $count; $n++) {
            $key = $first->format('Y-m-') . sprintf('%02d', $n);
            $list = $days[$key] ?? [];
            printf('<div class="mcerb-day%s" role="gridcell"><span class="mcerb-num">%d</span>', $key === $today ? ' is-today' : '', $n);
            foreach ($list as $k => $c) {
                if ($k === 4) {
                    printf('<details><summary>%s</summary>', esc_html(sprintf(__('+%d more', 'mcerb'), count($list) - 4)));
                }
                printf('<a class="mcerb-chip mcerb-chip-%s" href="%s" title="%s"><b>%s</b> %s</a>', esc_attr($c['kind']), esc_url($c['url']), esc_attr($c['title']), esc_html($c['time']), esc_html($c['text']));
            }
            if (count($list) > 4) {
                echo '</details>';
            }
            echo '</div>';
        }
        for ($i = ($lead + $count) % 7; $i && $i < 7; $i++) {
            echo '<div class="mcerb-day is-out"></div>';
        }
        echo '</div></div>';
        ?>
        <style>
        .mcerb-cal-bar{display:flex;flex-wrap:wrap;align-items:center;justify-content:space-between;gap:8px 12px}.mcerb-cal-bar p{margin:0}.mcerb-cal-bar h2{margin:0;font-size:20px}
        .mcerb-legend{display:flex;flex-wrap:wrap;gap:16px;margin:12px 0}.mcerb-legend li{display:flex;align-items:center;gap:6px;margin:0}.mcerb-legend .mcerb-chip{width:14px;height:14px;padding:0;display:inline-block}
        .mcerb-grid{display:grid;grid-template-columns:repeat(7,minmax(0,1fr));border-top:1px solid #dcdcde;border-left:1px solid #dcdcde;background:#fff}
        .mcerb-dow{padding:6px 8px;font-weight:600;background:#f6f7f7;border-right:1px solid #dcdcde;border-bottom:1px solid #dcdcde}
        .mcerb-day{min-height:110px;padding:6px;border-right:1px solid #dcdcde;border-bottom:1px solid #dcdcde;display:flex;flex-direction:column;gap:3px;min-width:0}
        .mcerb-day.is-out{background:#f6f7f7}.mcerb-num{font-weight:600;color:#50575e}.mcerb-day.is-today .mcerb-num{background:#2271b1;color:#fff;border-radius:10px;padding:0 7px;align-self:flex-start}
        .mcerb-chip{display:block;padding:2px 6px;border-radius:4px;font-size:12px;line-height:1.5;text-decoration:none;white-space:nowrap;overflow:hidden;text-overflow:ellipsis;border:1px solid transparent}
        .mcerb-chip:hover{filter:brightness(.92)}.mcerb-chip:focus{box-shadow:0 0 0 2px #2271b1;outline:0}
        .mcerb-chip-room{background:#1e7d3a;color:#fff}.mcerb-chip-room-waiting{background:#ecf7ee;color:#14532d;border:1px dashed #1e7d3a}
        .mcerb-chip-event{background:#1d5fa8;color:#fff}.mcerb-chip-private{background:#8a5a00;color:#fff}.mcerb-chip-private::before{content:"\1F512  "}
        .mcerb-legend .mcerb-chip-private::before{content:none}.mcerb-chip-block{background:#dcdcde;color:#1d2327}
        .mcerb-day summary{font-size:12px;cursor:pointer;color:#2271b1}.mcerb-day details[open] summary{margin-bottom:3px}
        @media (max-width:782px){.mcerb-day{min-height:70px;padding:3px}.mcerb-chip{font-size:11px;padding:1px 3px}.mcerb-chip b{display:none}.mcerb-dow{padding:4px;font-size:11px}}
        </style>
        <?php
    }
}
