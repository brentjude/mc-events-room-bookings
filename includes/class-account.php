<?php
defined('ABSPATH') || exit;

/**
 * Guest accounts and the My bookings page: [mcerb_account], also an Elementor widget.
 * Logged out it shows Log in, Create account, Forgot password and Reset password (?account=new|forgot|reset);
 * logged in it shows the Guest's bookings. Bookings made while logged in belong to the account; bookings made
 * with the same email before show only once the Guest has confirmed that email (anyone can type any email).
 */
class MCERB_Account {
    const VERIFIED = 'mcerb_email_ok'; // the email address this user proved they own
    const TOKEN = 'mcerb_verify';
    const LIMIT = 5;                   // account and email requests per connection per hour

    private static $error = '';
    private static $notice = '';

    public static function init() {
        add_shortcode('mcerb_account', [__CLASS__, 'render']);
        add_action('template_redirect', [__CLASS__, 'handle']);
        add_filter('show_admin_bar', function ($show) {
            return current_user_can('edit_posts') ? $show : false;
        });
        add_action('admin_init', [__CLASS__, 'keep_out']);
    }

    /** The My bookings page: Settings > General, else the page at /my-bookings/; 0 when there is none. */
    public static function page_id(): int {
        $id = (int) MCERB_Settings::get('account_page_id');
        if (!$id) {
            $p = get_page_by_path('my-bookings');
            $id = $p ? (int) $p->ID : 0;
        }
        return $id;
    }

    public static function page_url(array $args = []): string {
        $id = self::page_id();
        return add_query_arg($args, $id ? get_permalink($id) : home_url('/'));
    }

    /** Guests never see wp-admin; WordPress's own background endpoints stay open. */
    public static function keep_out() {
        global $pagenow;
        if (wp_doing_ajax() || current_user_can('edit_posts') || in_array($pagenow, ['admin-post.php', 'async-upload.php'], true)) {
            return;
        }
        wp_safe_redirect(self::page_url());
        exit;
    }

    public static function verified(WP_User $u): bool {
        return strtolower((string) get_user_meta($u->ID, self::VERIFIED, true)) === strtolower($u->user_email);
    }

    /** Bookings of this account, newest start first. */
    public static function bookings(WP_User $u): array {
        global $wpdb;
        $where = $wpdb->prepare('user_id = %d', $u->ID);
        if (self::verified($u)) {
            $where .= $wpdb->prepare(' OR guest_email = %s', $u->user_email);
        }
        return $wpdb->get_results('SELECT * FROM ' . MCERB_Schema::bookings_table() . " WHERE ($where) ORDER BY starts_at DESC", ARRAY_A); // phpcs:ignore WordPress.DB.PreparedSQL
    }

    /** Counts account and email requests from one connection; false once over the limit. */
    private static function allowed(): bool {
        $key = 'mcerb_acct_' . md5((string) ($_SERVER['REMOTE_ADDR'] ?? ''));
        $n = (int) get_transient($key);
        if ($n >= self::LIMIT) {
            return false;
        }
        set_transient($key, $n + 1, HOUR_IN_SECONDS);
        return true;
    }

    private static function post(string $k): string {
        return isset($_POST[$k]) ? trim(sanitize_text_field(wp_unslash($_POST[$k]))) : ''; // phpcs:ignore WordPress.Security.NonceVerification -- checked in handle()
    }

    private static function go(string $url) {
        wp_safe_redirect($url);
        exit;
    }

    /** Form posts and the email confirmation link, before the page is drawn. Fields are prefixed: WordPress reads a posted "name" as a post slug. */
    public static function handle() {
        if (self::page_id() && is_page(self::page_id())) {
            nocache_headers(); // its forms carry a nonce that a cached copy would serve stale
            if (!defined('DONOTCACHEPAGE')) {
                define('DONOTCACHEPAGE', true);
            }
        }
        if (isset($_GET['mcerb_verify'], $_GET['u'])) {
            $u = get_user_by('id', absint($_GET['u']));
            $t = (string) get_user_meta($u ? $u->ID : 0, self::TOKEN, true);
            if ($u && $t && hash_equals($t, sanitize_key(wp_unslash($_GET['mcerb_verify'])))) {
                update_user_meta($u->ID, self::VERIFIED, $u->user_email);
                delete_user_meta($u->ID, self::TOKEN);
                self::go(self::page_url(['account' => 'confirmed']));
            }
            self::$error = __('That link has expired. Log in and ask for a new one.', 'mcerb');
            return;
        }
        if (empty($_POST['mcerb_account']) || $_SERVER['REQUEST_METHOD'] !== 'POST') {
            return;
        }
        if (!wp_verify_nonce(sanitize_key(wp_unslash($_POST['_mcerb'] ?? '')), 'mcerb_account')) {
            self::$error = __('This form expired. Try again.', 'mcerb');
            return;
        }
        $do = sanitize_key(wp_unslash($_POST['mcerb_account']));
        if ($do === 'login') {
            $u = wp_signon(['user_login' => self::post('mcerb_email'), 'user_password' => (string) wp_unslash($_POST['mcerb_pw'] ?? ''), 'remember' => true], is_ssl());
            if (is_wp_error($u)) {
                self::$error = __('That email and password don\'t match.', 'mcerb');
                return;
            }
            $to = wp_validate_redirect(esc_url_raw(wp_unslash($_POST['redirect_to'] ?? '')), '');
            self::go($to ?: self::page_url());
        }
        if ($do === 'register') {
            self::register();
        } elseif ($do === 'forgot') {
            self::forgot();
        } elseif ($do === 'reset') {
            self::reset();
        } elseif ($do === 'resend' && is_user_logged_in()) {
            if (!self::allowed()) {
                self::$error = __('Too many requests from here. Try again in an hour.', 'mcerb');
                return;
            }
            self::send_verify(wp_get_current_user());
            self::$notice = __('We sent the link again.', 'mcerb');
        }
    }

    private static function register() {
        if (self::post('website') !== '') { // the hidden field only bots fill in
            self::$error = __('Too many new accounts from here. Try again in an hour.', 'mcerb');
            return;
        }
        $g = MCERB_Bookings::guest(['name' => self::post('mcerb_name'), 'phone' => self::post('mcerb_phone'), 'email' => self::post('mcerb_email')]);
        if (is_wp_error($g)) {
            self::$error = $g->get_error_message();
            return;
        }
        list($name, $phone, $email) = $g;
        $pw = (string) wp_unslash($_POST['mcerb_pw'] ?? ''); // phpcs:ignore WordPress.Security.NonceVerification
        if (email_exists($email)) {
            self::$error = __('There\'s already an account with that email. Log in instead.', 'mcerb');
            return;
        }
        if (strlen($pw) < 8) {
            self::$error = __('Use a password of at least 8 characters.', 'mcerb');
            return;
        }
        if (!self::allowed()) { // counted only once the form is valid, so typos don't lock a shared connection out
            self::$error = __('Too many new accounts from here. Try again in an hour.', 'mcerb');
            return;
        }
        $base = sanitize_user(strstr($email, '@', true), true) ?: 'guest';
        $login = $base;
        for ($i = 2; username_exists($login); $i++) {
            $login = $base . $i;
        }
        $id = wp_insert_user(['user_login' => $login, 'user_pass' => $pw, 'user_email' => $email, 'display_name' => $name,
            'first_name' => $name, 'role' => 'subscriber']);
        if (is_wp_error($id)) {
            self::$error = $id->get_error_message();
            return;
        }
        update_user_meta($id, 'mcerb_phone', $phone);
        self::send_verify(get_user_by('id', $id));
        wp_set_current_user($id);
        wp_set_auth_cookie($id, true, is_ssl());
        self::go(self::page_url());
    }

    private static function send_verify(WP_User $u) {
        $t = bin2hex(random_bytes(16));
        update_user_meta($u->ID, self::TOKEN, $t);
        $site = wp_specialchars_decode(get_bloginfo('name'), ENT_QUOTES);
        MCERB_Emails::send([$u->user_email], sprintf(__('Confirm your email for %s', 'mcerb'), $site), [
            sprintf(__('Hi %s,', 'mcerb'), $u->display_name), '',
            __('Open this link to confirm your email. Bookings you made with this email will then show in My bookings:', 'mcerb'),
            self::page_url(['mcerb_verify' => $t, 'u' => $u->ID]), '',
            __('If you didn\'t make an account, ignore this email.', 'mcerb'), '', $site,
        ]);
    }

    private static function forgot() {
        self::$notice = __('If there\'s an account for that email, we sent a link to set a new password.', 'mcerb');
        $u = get_user_by('email', sanitize_email(self::post('mcerb_email')));
        if (!$u || !self::allowed()) {
            return;
        }
        $key = get_password_reset_key($u);
        if (is_wp_error($key)) {
            return;
        }
        $site = wp_specialchars_decode(get_bloginfo('name'), ENT_QUOTES);
        MCERB_Emails::send([$u->user_email], sprintf(__('Set a new password for %s', 'mcerb'), $site), [
            sprintf(__('Hi %s,', 'mcerb'), $u->display_name), '',
            __('Open this link to set a new password. It works once, for 24 hours:', 'mcerb'),
            self::page_url(['account' => 'reset', 'key' => $key, 'login' => rawurlencode($u->user_login)]), '',
            __('If you didn\'t ask for this, ignore this email. Your password stays the same.', 'mcerb'), '', $site,
        ]);
    }

    private static function reset() {
        $u = check_password_reset_key(self::post('key'), self::post('login'));
        if (is_wp_error($u)) {
            self::$error = __('That link has expired. Ask for a new one.', 'mcerb');
            return;
        }
        $pw = (string) wp_unslash($_POST['mcerb_pw'] ?? ''); // phpcs:ignore WordPress.Security.NonceVerification
        if (strlen($pw) < 8) {
            self::$error = __('Use a password of at least 8 characters.', 'mcerb');
            return;
        }
        reset_password($u, $pw);
        update_user_meta($u->ID, self::VERIFIED, $u->user_email); // the link came to this email, so they own it
        wp_set_current_user($u->ID);
        wp_set_auth_cookie($u->ID, true, is_ssl());
        self::go(self::page_url());
    }

    /** Shortcode and Elementor widget output. */
    public static function render($atts = []): string {
        if (!wp_style_is('mcerb', 'registered')) {
            MCERB_Frontend::register_assets();
        }
        wp_enqueue_style('mcerb');
        wp_enqueue_script('mcerb');
        ob_start();
        echo '<div class="mcerb mcerb-account">';
        if (self::$error) {
            echo '<p class="mcerb-alert" role="alert">' . esc_html(self::$error) . '</p>';
        }
        if (self::$notice) {
            echo '<p class="mcerb-ok" role="status">' . esc_html(self::$notice) . '</p>';
        }
        if (is_user_logged_in()) {
            self::mine(wp_get_current_user());
        } else {
            self::forms();
        }
        echo '</div>';
        return ob_get_clean();
    }

    private static function field(string $name, string $label, string $type = 'text', string $auto = '', string $value = '') {
        $id = 'mcerb-acct-' . $name;
        $input = sprintf('<input id="%1$s" name="%2$s" type="%3$s" autocomplete="%4$s" value="%5$s" required>',
            esc_attr($id), esc_attr($name), esc_attr($type), esc_attr($auto), esc_attr($value));
        if ($type === 'password') {
            $input = '<span class="mcerb-pw">' . $input . '<button type="button" class="mcerb-eye" aria-controls="' . esc_attr($id) . '" aria-pressed="false">'
                . esc_html__('Show', 'mcerb') . '</button></span>';
        }
        printf('<div class="mcerb-field"><label for="%s">%s</label>%s</div>', esc_attr($id), esc_html($label), $input); // phpcs:ignore WordPress.Security.EscapeOutput -- built from escaped parts
    }

    private static function form_open(string $do, string $title, string $help = '') {
        echo '<h2 class="mcerb-h">' . esc_html($title) . '</h2>';
        if ($help) {
            echo '<p class="mcerb-note">' . esc_html($help) . '</p>';
        }
        echo '<form class="mcerb-acct-form" method="post" action="">';
        wp_nonce_field('mcerb_account', '_mcerb', false);
        echo '<input type="hidden" name="mcerb_account" value="' . esc_attr($do) . '">';
    }

    private static function forms() {
        $view = isset($_GET['account']) ? sanitize_key(wp_unslash($_GET['account'])) : '';
        if ($view === 'confirmed') {
            echo '<p class="mcerb-ok" role="status">' . esc_html__('Your email is confirmed. Log in to see your bookings.', 'mcerb') . '</p>';
        }
        $link = function (string $to, string $text, string $lead = '') {
            printf('<p class="mcerb-switch">%s<a href="%s">%s</a></p>', $lead ? esc_html($lead) . ' ' : '', esc_url(self::page_url($to ? ['account' => $to] : [])), esc_html($text));
        };
        if ($view === 'new') {
            self::form_open('register', __('Create an account', 'mcerb'), __('See all your bookings in one place.', 'mcerb'));
            self::field('mcerb_name', __('Name', 'mcerb'), 'text', 'name', self::post('mcerb_name'));
            self::field('mcerb_phone', __('Mobile number', 'mcerb'), 'tel', 'tel', self::post('mcerb_phone'));
            self::field('mcerb_email', __('Email', 'mcerb'), 'email', 'email', self::post('mcerb_email'));
            self::field('mcerb_pw', __('Password (8 characters or more)', 'mcerb'), 'password', 'new-password');
            echo '<p class="mcerb-hp" aria-hidden="true"><label>Website <input name="website" type="text" tabindex="-1" autocomplete="off"></label></p>';
            echo '<button type="submit" class="mcerb-btn">' . esc_html__('Create account', 'mcerb') . '</button></form>';
            $link('', __('Log in', 'mcerb'), __('Have an account?', 'mcerb'));
        } elseif ($view === 'forgot') {
            self::form_open('forgot', __('Forgot your password?', 'mcerb'), __('We\'ll email you a link to set a new one.', 'mcerb'));
            self::field('mcerb_email', __('Email', 'mcerb'), 'email', 'email', self::post('mcerb_email'));
            echo '<button type="submit" class="mcerb-btn">' . esc_html__('Send the link', 'mcerb') . '</button></form>';
            $link('', __('Back to log in', 'mcerb'));
        } elseif ($view === 'reset') {
            self::form_open('reset', __('Set a new password', 'mcerb'));
            printf('<input type="hidden" name="key" value="%s"><input type="hidden" name="login" value="%s">',
                esc_attr(isset($_GET['key']) ? sanitize_text_field(wp_unslash($_GET['key'])) : self::post('key')),
                esc_attr(isset($_GET['login']) ? sanitize_text_field(wp_unslash($_GET['login'])) : self::post('login')));
            self::field('mcerb_pw', __('New password (8 characters or more)', 'mcerb'), 'password', 'new-password');
            echo '<button type="submit" class="mcerb-btn">' . esc_html__('Save password', 'mcerb') . '</button></form>';
        } else {
            self::form_open('login', __('Log in to see your bookings', 'mcerb'));
            $to = isset($_GET['redirect_to']) ? esc_url_raw(wp_unslash($_GET['redirect_to'])) : '';
            echo '<input type="hidden" name="redirect_to" value="' . esc_attr($to) . '">';
            self::field('mcerb_email', __('Email', 'mcerb'), 'email', 'email', self::post('mcerb_email'));
            self::field('mcerb_pw', __('Password', 'mcerb'), 'password', 'current-password');
            echo '<button type="submit" class="mcerb-btn">' . esc_html__('Log in', 'mcerb') . '</button></form>';
            $link('forgot', __('Forgot your password?', 'mcerb'));
            $link('new', __('Create one', 'mcerb'), __('No account yet?', 'mcerb'));
        }
    }

    private static function mine(WP_User $u) {
        printf('<div class="mcerb-acct-head"><h2 class="mcerb-h">%s</h2><a href="%s">%s</a></div>',
            esc_html(sprintf(__('Hi, %s', 'mcerb'), $u->display_name)), esc_url(wp_logout_url(self::page_url())), esc_html__('Log out', 'mcerb'));
        if (isset($_GET['account']) && $_GET['account'] === 'confirmed') {
            echo '<p class="mcerb-ok" role="status">' . esc_html__('Your email is confirmed.', 'mcerb') . '</p>';
        }
        if (!self::verified($u)) {
            $sent = (bool) get_user_meta($u->ID, self::TOKEN, true);
            echo '<form class="mcerb-card mcerb-verify" method="post" action=""><p>' . esc_html__('Bookings you made before you had an account show here once you confirm your email.', 'mcerb') . ' '
                . esc_html(sprintf($sent ? __('We sent a link to %s.', 'mcerb') : __('We\'ll send a link to %s.', 'mcerb'), $u->user_email)) . '</p>';
            wp_nonce_field('mcerb_account', '_mcerb', false);
            echo '<input type="hidden" name="mcerb_account" value="resend"><button type="submit" class="mcerb-link">'
                . esc_html($sent ? __('Send the link again', 'mcerb') : __('Send the link', 'mcerb')) . '</button></form>';
        }
        $now = time();
        $up = $past = [];
        foreach (self::bookings($u) as $b) {
            if (MCERB_Bookings::ts($b['ends_at']) > $now) {
                array_unshift($up, $b); // soonest first
            } else {
                $past[] = $b;
            }
        }
        foreach ([[__('Upcoming', 'mcerb'), $up, __('No bookings coming up.', 'mcerb')], [__('Past', 'mcerb'), $past, '']] as list($title, $rows, $empty)) {
            if (!$rows && !$empty) {
                continue;
            }
            echo '<h3>' . esc_html($title) . '</h3>';
            if (!$rows) {
                printf('<p class="mcerb-note">%s <a href="%s">%s</a></p>', esc_html($empty), esc_url(MCERB_Frontend::page_link('room')), esc_html__('Book a room', 'mcerb'));
            }
            echo '<ul class="mcerb-mine">';
            foreach ($rows as $b) {
                $start = MCERB_Bookings::ts($b['starts_at']);
                $pay = $b['status'] === 'pending' ? sprintf(' <a href="%s">%s</a>', esc_url(MCERB_Frontend::pay_url($b['token'], $b['kind'])), esc_html__('Pay or send receipt', 'mcerb')) : '';
                printf('<li class="mcerb-card"><p class="mcerb-eyebrow">%1$s</p><p class="mcerb-mine-what">%2$s</p><p>%3$s</p><p><span class="mcerb-st mcerb-st-%4$s">%5$s</span> %6$s%7$s</p></li>',
                    esc_html($b['ref']), esc_html(MCERB_Emails::what($b)),
                    esc_html(wp_date('D, M j, Y', $start) . ', ' . MCERB_Rest::time_label($start) . ' ' . __('to', 'mcerb') . ' ' . MCERB_Rest::time_label(MCERB_Bookings::ts($b['ends_at']))),
                    esc_attr($b['status']), esc_html(MCERB_Admin::status_label($b['status'])), esc_html(MCERB_Frontend::money((float) $b['amount'])), $pay); // phpcs:ignore WordPress.Security.EscapeOutput -- $pay is escaped above
            }
            echo '</ul>';
        }
    }
}
