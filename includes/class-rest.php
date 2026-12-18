<?php
defined('ABSPATH') || exit;

/** Public REST API under mcerb/v1. Everything a Guest sends is checked again on the server. */
class MCERB_Rest {
    const NS = 'mcerb/v1';

    public static function init() {
        add_action('rest_api_init', [__CLASS__, 'routes']);
    }

    public static function routes() {
        $public = '__return_true';
        register_rest_route(self::NS, '/rooms', ['methods' => 'GET', 'callback' => [__CLASS__, 'rooms'], 'permission_callback' => $public]);
        register_rest_route(self::NS, '/month', ['methods' => 'GET', 'callback' => [__CLASS__, 'month'], 'permission_callback' => $public,
            'args' => ['room' => ['required' => true, 'type' => 'integer'], 'month' => ['required' => true, 'type' => 'string', 'pattern' => '^\d{4}-\d{2}$']]]);
        register_rest_route(self::NS, '/day', ['methods' => 'GET', 'callback' => [__CLASS__, 'day'], 'permission_callback' => $public,
            'args' => ['room' => ['required' => true, 'type' => 'integer'], 'date' => ['required' => true, 'type' => 'string', 'pattern' => '^\d{4}-\d{2}-\d{2}$']]]);
        register_rest_route(self::NS, '/bookings', ['methods' => 'POST', 'callback' => [__CLASS__, 'book'], 'permission_callback' => $public]);
        register_rest_route(self::NS, '/purchases', ['methods' => 'POST', 'callback' => [__CLASS__, 'purchase'], 'permission_callback' => $public]);
        register_rest_route(self::NS, '/pay/(?P<token>[a-f0-9]{32})/method', ['methods' => 'POST', 'callback' => [__CLASS__, 'method'], 'permission_callback' => $public]);
        register_rest_route(self::NS, '/promo', ['methods' => 'GET', 'callback' => [__CLASS__, 'promo_preview'], 'permission_callback' => $public]);
        register_rest_route(self::NS, '/pay/(?P<token>[a-f0-9]{32})/promo', ['methods' => 'POST', 'callback' => [__CLASS__, 'promo_apply'], 'permission_callback' => $public]);
        register_rest_route(self::NS, '/pay/(?P<token>[a-f0-9]{32})/confirm', ['methods' => 'POST', 'callback' => [__CLASS__, 'confirm_free'], 'permission_callback' => $public]);
        register_rest_route(self::NS, '/pay/(?P<token>[a-f0-9]{32})/receipt', ['methods' => 'POST', 'callback' => [__CLASS__, 'receipt'], 'permission_callback' => $public]);
    }

    private static function room(int $id) {
        if (get_post_type($id) !== MCERB_Rooms::TYPE || get_post_status($id) !== 'publish') {
            return new WP_Error('mcerb_room', __('That room is not available.', 'mcerb'), ['status' => 404]);
        }
        return MCERB_Rooms::config($id);
    }

    public static function time_label(int $ts): string {
        return wp_date((int) wp_date('i', $ts) ? 'g:i A' : 'g A', $ts);
    }

    public static function rooms() {
        return array_map(function ($r) {
            return ['id' => $r['id'], 'name' => $r['name'], 'seats' => $r['seats'], 'price' => $r['price'], 'min_hours' => $r['min_hours'], 'credit' => $r['credit']];
        }, MCERB_Rooms::all());
    }

    /** Each date of a month: free, full or closed. One query for the whole month. */
    public static function month(WP_REST_Request $req) {
        $room = self::room((int) $req['room']);
        if (is_wp_error($room)) {
            return $room;
        }
        $tz = wp_timezone();
        $first = DateTimeImmutable::createFromFormat('!Y-m-d', $req['month'] . '-01', $tz);
        if (!$first) {
            return new WP_Error('mcerb_month', __('Bad month.', 'mcerb'), ['status' => 400]);
        }
        $next = $first->modify('first day of next month');
        $taken = MCERB_Bookings::taken($room['id'], $first->getTimestamp(), $next->getTimestamp());
        $lead = (int) MCERB_Settings::get('lead_minutes');
        $ahead = (int) MCERB_Settings::get('ahead_days');
        $days = [];
        for ($d = $first; $d < $next; $d = $d->modify('+1 day')) {
            $date = $d->format('Y-m-d');
            $days[$date] = MCERB_Availability::day_state(MCERB_Availability::day($room, $date, $tz, time(), $taken, $lead, $ahead));
        }
        $events = [];
        foreach (MCERB_Events::upcoming() as $d) {
            $events[wp_date('Y-m-d', $d['start'])] = true;
        }
        return ['month' => $req['month'], 'today' => wp_date('Y-m-d'), 'days' => $days, 'events' => array_keys($events)];
    }

    public static function day(WP_REST_Request $req) {
        $room = self::room((int) $req['room']);
        if (is_wp_error($room)) {
            return $room;
        }
        $day = MCERB_Bookings::day($room, $req['date']);
        $reasons = ['booked' => __('Booked', 'mcerb'), 'block' => __('Unavailable', 'mcerb'), 'too_soon' => __('Closed', 'mcerb'), 'too_far' => __('Closed', 'mcerb')];
        $hours = array_map(function ($h) use ($reasons) {
            return ['start' => $h['start'], 'label' => self::time_label($h['start']), 'end_label' => self::time_label($h['end']),
                    'state' => $h['state'], 'reason' => $h['reason'] === 'event' ? $h['label'] : ($reasons[$h['reason']] ?? '')];
        }, $day['hours']);
        $d = DateTimeImmutable::createFromFormat('!Y-m-d', $req['date'], wp_timezone());
        return [
            'date' => $req['date'],
            'label' => $d ? wp_date('l, M j, Y', $d->getTimestamp()) : '',
            'open' => $day['open'],
            'hours' => $hours,
            'price' => $room['price'],
            'min_hours' => $room['min_hours'],
            'currency' => MCERB_Settings::get('currency'),
        ];
    }

    public static function book(WP_REST_Request $req) {
        $p = $req->get_json_params() ?: $req->get_body_params();
        $row = MCERB_Bookings::create_room_booking((int) ($p['room'] ?? 0), (string) ($p['date'] ?? ''), (array) ($p['starts'] ?? []), [
            'name' => $p['name'] ?? '', 'phone' => $p['phone'] ?? '', 'email' => $p['email'] ?? '',
            'promo' => $p['promo'] ?? '', 'terms' => !empty($p['terms']),
        ]);
        if (is_wp_error($row)) {
            return $row;
        }
        return ['ref' => $row['ref'], 'pay_url' => MCERB_Frontend::pay_url($row['token'])];
    }

    public static function purchase(WP_REST_Request $req) {
        $p = $req->get_json_params() ?: $req->get_body_params();
        $row = MCERB_Bookings::create_event_purchase((int) ($p['event'] ?? 0), (int) ($p['date'] ?? 0), (array) ($p['tickets'] ?? []), [
            'name' => $p['name'] ?? '', 'phone' => $p['phone'] ?? '', 'email' => $p['email'] ?? '',
            'promo' => $p['promo'] ?? '', 'terms' => !empty($p['terms']),
        ]);
        if (is_wp_error($row)) {
            return $row;
        }
        return ['ref' => $row['ref'], 'pay_url' => MCERB_Frontend::pay_url($row['token'], 'event')];
    }

    /** The form's Apply button: what a code takes off a subtotal. Checked again when the booking is made. */
    public static function promo_preview(WP_REST_Request $req) {
        $kind = $req->get_param('kind') === 'event' ? 'event' : 'room';
        $subtotal = max(0, (float) $req->get_param('subtotal'));
        $ok = MCERB_Promos::check((string) $req->get_param('code'), $kind, sanitize_email((string) $req->get_param('email')), $subtotal);
        if (is_wp_error($ok)) {
            return $ok;
        }
        $p = MCERB_Promos::find($ok[0]);
        $total = max(0, $subtotal - $ok[1]);
        return ['code' => $ok[0], 'label' => MCERB_Promos::label($p), 'off' => $ok[1], 'off_text' => '-' . MCERB_Frontend::money($ok[1]),
            'total' => $total, 'total_text' => MCERB_Frontend::money($total), 'terms' => $total <= 0 && MCERB_Bookings::terms($kind) !== ''];
    }

    private static function waiting_row(WP_REST_Request $req) {
        $row = MCERB_Bookings::by_token($req['token']);
        if (!$row) {
            return new WP_Error('mcerb_token', __('We can\'t find that booking.', 'mcerb'), ['status' => 404]);
        }
        if ($row['status'] !== 'pending' || $row['receipt_file']) {
            return new WP_Error('mcerb_status', __('This booking is no longer waiting for payment.', 'mcerb'), ['status' => 409]);
        }
        return $row;
    }

    /** A code typed on the pay page, when none was typed on the form. */
    public static function promo_apply(WP_REST_Request $req) {
        $row = self::waiting_row($req);
        if (is_wp_error($row)) {
            return $row;
        }
        if ($row['promo_code'] !== '') {
            return new WP_Error('mcerb_promo', __('This booking already has a promo code.', 'mcerb'), ['status' => 409]);
        }
        $ok = MCERB_Promos::check((string) $req->get_param('code'), $row['kind'], $row['guest_email'], (float) $row['amount']);
        if (is_wp_error($ok)) {
            return $ok;
        }
        MCERB_Bookings::set_promo((int) $row['id'], $ok[0], $ok[1], round((float) $row['amount'] - $ok[1], 2));
        return ['ok' => true];
    }

    /** "Confirm booking" when a code brought the total to 0 on the pay page. */
    public static function confirm_free(WP_REST_Request $req) {
        $row = self::waiting_row($req);
        if (is_wp_error($row)) {
            return $row;
        }
        if ((float) $row['amount'] > 0) {
            return new WP_Error('mcerb_not_free', __('This booking still has a total to pay.', 'mcerb'), ['status' => 409]);
        }
        if (MCERB_Bookings::terms($row['kind']) !== '' && !$req->get_param('terms')) {
            return new WP_Error('mcerb_terms', __('Tick the box to agree to the Terms and conditions.', 'mcerb'), ['status' => 400]);
        }
        MCERB_Bookings::confirm_free((int) $row['id']);
        MCERB_Emails::booked(MCERB_Bookings::get((int) $row['id']));
        return ['ok' => true];
    }

    public static function method(WP_REST_Request $req) {
        $row = MCERB_Bookings::by_token($req['token']);
        $method = (string) $req->get_param('method');
        if (!$row) {
            return new WP_Error('mcerb_token', __('We can\'t find that booking.', 'mcerb'), ['status' => 404]);
        }
        if ($row['status'] !== 'pending' || $row['receipt_file']) {
            return new WP_Error('mcerb_status', __('The payment method can\'t change after the receipt is sent.', 'mcerb'), ['status' => 409]);
        }
        if (!isset(MCERB_Settings::methods()[$method])) {
            return new WP_Error('mcerb_method', __('Choose GCash or Bank transfer.', 'mcerb'), ['status' => 400]);
        }
        MCERB_Bookings::set_method((int) $row['id'], $method);
        return ['ok' => true];
    }

    public static function receipt(WP_REST_Request $req) {
        $row = MCERB_Bookings::by_token($req['token']);
        if (!$row) {
            return new WP_Error('mcerb_token', __('We can\'t find that booking.', 'mcerb'), ['status' => 404]);
        }
        if ($row['status'] !== 'pending') {
            return new WP_Error('mcerb_status', __('This booking is no longer waiting for payment.', 'mcerb'), ['status' => 409]);
        }
        if (MCERB_Bookings::terms($row['kind']) !== '' && !$req->get_param('terms')) {
            return new WP_Error('mcerb_terms', __('Tick the box to agree to the Terms and conditions.', 'mcerb'), ['status' => 400]);
        }
        $methods = MCERB_Settings::methods();
        $method = isset($methods[$row['pay_method']]) ? $row['pay_method'] : (count($methods) === 1 ? key($methods) : '');
        if ($methods && !isset($methods[$method])) {
            return new WP_Error('mcerb_method', __('Choose how you\'ll pay first.', 'mcerb'), ['status' => 400]);
        }
        $files = $req->get_file_params();
        $name = MCERB_Receipts::store((array) ($files['receipt'] ?? []));
        if (is_wp_error($name)) {
            return $name;
        }
        if ($row['receipt_file']) {
            @unlink(MCERB_Receipts::dir() . '/' . $row['receipt_file']); // a resend replaces the earlier receipt
        }
        if ($method !== $row['pay_method']) {
            MCERB_Bookings::set_method((int) $row['id'], $method);
        }
        MCERB_Bookings::attach_receipt((int) $row['id'], $name, (bool) $req->get_param('terms'));
        return ['ok' => true];
    }
}
