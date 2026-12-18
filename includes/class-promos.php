<?php
/** Promo codes: kept in one option, keyed by the code in capitals. Uses are counted from the bookings table. */
defined('ABSPATH') || exit;

class MCERB_Promos {
    const OPTION = 'mcerb_promos';

    public static function init() {
        add_action('admin_menu', [__CLASS__, 'menu']);
        add_action('admin_post_mcerb_promo_save', [__CLASS__, 'save']);
        add_action('admin_post_mcerb_promo_delete', [__CLASS__, 'delete']);
    }

    public static function norm(string $code): string {
        return strtoupper(preg_replace('/[^A-Za-z0-9_-]/', '', $code));
    }

    public static function all(): array {
        return (array) get_option(self::OPTION, []);
    }

    public static function find(string $code) {
        return self::all()[self::norm($code)] ?? null;
    }

    /** What a code takes off a subtotal: % or a fixed amount, never more than the subtotal. */
    public static function amount_off(array $p, float $subtotal): float {
        $off = $p['type'] === 'pct' ? $subtotal * min(100, (float) $p['value']) / 100 : (float) $p['value'];
        return round(max(0, min($subtotal, $off)), 2);
    }

    /** Bookings using a code that still hold their place (Waiting for payment or Confirmed); with $email, that Guest's only. */
    public static function uses(string $code, string $email = ''): int {
        global $wpdb;
        $sql = 'SELECT COUNT(*) FROM ' . MCERB_Schema::bookings_table() . " WHERE promo_code = %s AND status IN ('pending','confirmed')";
        $args = [self::norm($code)];
        if ($email !== '') {
            $sql .= ' AND guest_email = %s';
            $args[] = $email;
        }
        return (int) $wpdb->get_var($wpdb->prepare($sql, $args)); // phpcs:ignore WordPress.DB.PreparedSQL
    }

    /**
     * Checks a code for one booking: kind room or event, the Guest's email ('' for a Walk-in with none).
     * Returns [code, amount off] or WP_Error.
     * shortcut: uses are counted, not locked, so two Guests at the same second can both take the last use; lock the row if a venue runs tight caps.
     */
    public static function check(string $code, string $kind, string $email, float $subtotal) {
        MCERB_Bookings::expire_holds(); // an abandoned booking stops counting as a use once its Hold runs out
        $p = self::find($code);
        $today = wp_date('Y-m-d');
        $bad = function ($msg) { return new WP_Error('mcerb_promo', $msg, ['status' => 400, 'fields' => ['promo' => $msg]]); };
        if (!$p || empty($p['active'])) {
            return $bad(__('That promo code isn\'t valid.', 'mcerb'));
        }
        if ($p['scope'] !== 'both' && $p['scope'] !== ($kind === 'event' ? 'events' : 'rooms')) {
            return $bad($kind === 'event' ? __('That promo code is for room bookings only.', 'mcerb') : __('That promo code is for event tickets only.', 'mcerb'));
        }
        if (($p['start'] && $today < $p['start']) || ($p['end'] && $today > $p['end'])) {
            return $bad(__('That promo code isn\'t on right now.', 'mcerb'));
        }
        if ((int) $p['max_uses'] > 0 && self::uses($p['code']) >= (int) $p['max_uses']) {
            return $bad(__('That promo code has been used up.', 'mcerb'));
        }
        if ($email !== '' && self::uses($p['code'], $email) > 0) {
            return $bad(__('You\'ve already used that promo code.', 'mcerb'));
        }
        return [$p['code'], self::amount_off($p, $subtotal)];
    }

    /** "20% off" or "₱100 off" */
    public static function label(array $p): string {
        return $p['type'] === 'pct' ? sprintf(__('%s%% off', 'mcerb'), (float) $p['value']) : sprintf(__('%s off', 'mcerb'), MCERB_Frontend::money((float) $p['value']));
    }

    public static function menu() {
        add_submenu_page('mcerb', __('Promo codes', 'mcerb'), __('Promo codes', 'mcerb'), 'manage_options', 'mcerb-promos', [__CLASS__, 'page']);
    }

    public static function page() {
        $all = self::all();
        $edit = isset($_GET['edit']) ? ($all[self::norm(wp_unslash($_GET['edit']))] ?? null) : null;
        $p = $edit ?: ['code' => '', 'type' => 'pct', 'value' => '', 'scope' => 'both', 'start' => '', 'end' => '', 'max_uses' => 0, 'active' => 1];
        $msg = isset($_GET['mcerb_msg']) ? sanitize_key($_GET['mcerb_msg']) : '';
        $scopes = ['both' => __('Rooms and Events', 'mcerb'), 'rooms' => __('Rooms only', 'mcerb'), 'events' => __('Events only', 'mcerb')];
        echo '<div class="wrap"><h1>' . esc_html__('Promo codes', 'mcerb') . '</h1>';
        $notes = ['saved' => [__('Promo code saved.', 'mcerb'), 'success'], 'deleted' => [__('Promo code deleted.', 'mcerb'), 'success'],
            'taken' => [__('That code already exists. Edit it instead.', 'mcerb'), 'error'], 'bad' => [__('Enter a code and an amount above 0.', 'mcerb'), 'error'],
            'used' => [__('This code has been used, so it can\'t be deleted. Turn it Off instead.', 'mcerb'), 'error']];
        if (isset($notes[$msg])) {
            printf('<div class="notice notice-%s"><p>%s</p></div>', esc_attr($notes[$msg][1]), esc_html($notes[$msg][0]));
        }
        echo '<table class="widefat striped"><thead><tr><th>' . implode('</th><th>', array_map('esc_html', [__('Code', 'mcerb'), __('Takes off', 'mcerb'), __('For', 'mcerb'), __('Dates', 'mcerb'), __('Uses', 'mcerb'), __('Status', 'mcerb'), ''])) . '</th></tr></thead><tbody>';
        if (!$all) {
            echo '<tr><td colspan="7">' . esc_html__('No promo codes yet. Add one below.', 'mcerb') . '</td></tr>';
        }
        foreach ($all as $c) {
            $used = self::uses($c['code']);
            $dates = ($c['start'] ?: '…') . ' – ' . ($c['end'] ?: '…');
            $del = $used ? '' : sprintf(' | <form method="post" action="%s" style="display:inline"><input type="hidden" name="action" value="mcerb_promo_delete"><input type="hidden" name="code" value="%s">%s<button class="button-link" onclick="return confirm(\'%s\')">%s</button></form>',
                esc_url(admin_url('admin-post.php')), esc_attr($c['code']), wp_nonce_field('mcerb_promo', '_wpnonce', true, false), esc_js(__('Delete this promo code?', 'mcerb')), esc_html__('Delete', 'mcerb'));
            printf('<tr><td><strong>%s</strong></td><td>%s</td><td>%s</td><td>%s</td><td>%s</td><td>%s</td><td><a href="%s">%s</a>%s</td></tr>',
                esc_html($c['code']), esc_html(self::label($c)), esc_html($scopes[$c['scope']]), esc_html($dates),
                esc_html((int) $c['max_uses'] ? sprintf(__('%1$d of %2$d', 'mcerb'), $used, (int) $c['max_uses']) : (string) $used),
                esc_html($c['active'] ? __('On', 'mcerb') : __('Off', 'mcerb')),
                esc_url(admin_url('admin.php?page=mcerb-promos&edit=' . rawurlencode($c['code']))), esc_html__('Edit', 'mcerb'), $del); // phpcs:ignore WordPress.Security.EscapeOutput -- $del escaped above
        }
        echo '</tbody></table>';
        echo '<h2>' . esc_html($edit ? sprintf(__('Edit %s', 'mcerb'), $p['code']) : __('Add a promo code', 'mcerb')) . '</h2>';
        printf('<form method="post" action="%s"><input type="hidden" name="action" value="mcerb_promo_save"><input type="hidden" name="editing" value="%s">', esc_url(admin_url('admin-post.php')), esc_attr($edit ? $p['code'] : ''));
        wp_nonce_field('mcerb_promo');
        echo '<table class="form-table">';
        printf('<tr><th scope="row"><label for="mcerb-pc">%s</label></th><td><input id="mcerb-pc" name="code" value="%s" class="regular-text" %s required><p class="description">%s</p></td></tr>',
            esc_html__('Code', 'mcerb'), esc_attr($p['code']), $edit ? 'readonly' : '', esc_html__('Letters and numbers. Guests can type it in small or capital letters.', 'mcerb'));
        printf('<tr><th scope="row">%s</th><td><label><input type="radio" name="type" value="pct" %s> %s</label><br><label><input type="radio" name="type" value="fixed" %s> %s</label></td></tr>',
            esc_html__('Type', 'mcerb'), checked($p['type'], 'pct', false), esc_html__('Percentage off', 'mcerb'), checked($p['type'], 'fixed', false), esc_html(sprintf(__('Fixed amount off (%s)', 'mcerb'), MCERB_Settings::get('currency'))));
        printf('<tr><th scope="row"><label for="mcerb-pv">%s</label></th><td><input id="mcerb-pv" name="value" type="number" min="0" step="0.01" value="%s" required><p class="description">%s</p></td></tr>',
            esc_html__('Amount', 'mcerb'), esc_attr($p['value']), esc_html__('20 means 20% off, or 20 off the total. The total never goes below 0.', 'mcerb'));
        echo '<tr><th scope="row"><label for="mcerb-ps">' . esc_html__('For', 'mcerb') . '</label></th><td><select id="mcerb-ps" name="scope">';
        foreach ($scopes as $k => $l) {
            printf('<option value="%s" %s>%s</option>', esc_attr($k), selected($p['scope'], $k, false), esc_html($l));
        }
        echo '</select></td></tr>';
        printf('<tr><th scope="row">%s</th><td><label>%s <input name="start" type="date" value="%s"></label> <label>%s <input name="end" type="date" value="%s"></label><p class="description">%s</p></td></tr>',
            esc_html__('Dates', 'mcerb'), esc_html__('From', 'mcerb'), esc_attr($p['start']), esc_html__('to', 'mcerb'), esc_attr($p['end']), esc_html__('The days Guests can use it, counted on the day they book. Empty: no limit.', 'mcerb'));
        printf('<tr><th scope="row"><label for="mcerb-pm">%s</label></th><td><input id="mcerb-pm" name="max_uses" type="number" min="0" value="%d"><p class="description">%s</p></td></tr>',
            esc_html__('Total uses', 'mcerb'), (int) $p['max_uses'], esc_html__('0 means no limit. Each Guest email can use a code once.', 'mcerb'));
        printf('<tr><th scope="row">%s</th><td><label><input type="checkbox" name="active" value="1" %s> %s</label></td></tr>',
            esc_html__('Status', 'mcerb'), checked((int) $p['active'], 1, false), esc_html__('On: Guests can use it', 'mcerb'));
        echo '</table>';
        submit_button($edit ? __('Save promo code', 'mcerb') : __('Add promo code', 'mcerb'));
        echo '</form></div>';
    }

    private static function back(string $msg) {
        wp_safe_redirect(admin_url('admin.php?page=mcerb-promos&mcerb_msg=' . $msg));
        exit;
    }

    public static function save() {
        if (!current_user_can('manage_options') || !check_admin_referer('mcerb_promo')) {
            wp_die(esc_html__('You can\'t do that.', 'mcerb'), '', ['response' => 403]);
        }
        $all = self::all();
        $editing = self::norm(wp_unslash($_POST['editing'] ?? ''));
        $code = $editing ?: self::norm(wp_unslash($_POST['code'] ?? ''));
        $value = (float) ($_POST['value'] ?? 0);
        if ($code === '' || $value <= 0) {
            self::back('bad');
        }
        if (!$editing && isset($all[$code])) {
            self::back('taken');
        }
        $date = function ($k) { $d = sanitize_text_field(wp_unslash($_POST[$k] ?? '')); return preg_match('/^\d{4}-\d{2}-\d{2}$/', $d) ? $d : ''; };
        $all[$code] = [
            'code' => $code, 'type' => ($_POST['type'] ?? '') === 'fixed' ? 'fixed' : 'pct', 'value' => $value,
            'scope' => in_array($_POST['scope'] ?? '', ['rooms', 'events'], true) ? $_POST['scope'] : 'both',
            'start' => $date('start'), 'end' => $date('end'), 'max_uses' => max(0, (int) ($_POST['max_uses'] ?? 0)), 'active' => empty($_POST['active']) ? 0 : 1,
        ];
        update_option(self::OPTION, $all, false);
        self::back('saved');
    }

    public static function delete() {
        if (!current_user_can('manage_options') || !check_admin_referer('mcerb_promo')) {
            wp_die(esc_html__('You can\'t do that.', 'mcerb'), '', ['response' => 403]);
        }
        $code = self::norm(wp_unslash($_POST['code'] ?? ''));
        global $wpdb;
        $ever = (int) $wpdb->get_var($wpdb->prepare('SELECT COUNT(*) FROM ' . MCERB_Schema::bookings_table() . ' WHERE promo_code = %s', $code));
        if ($ever) {
            self::back('used'); // any booking ever, so its record keeps a code that exists
        }
        $all = self::all();
        unset($all[$code]);
        update_option(self::OPTION, $all, false);
        self::back('deleted');
    }
}
