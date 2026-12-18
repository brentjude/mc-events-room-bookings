<?php
defined('ABSPATH') || exit;

/**
 * Room bookings in the database. Statuses: pending (waiting for payment), confirmed, declined, expired, cancelled.
 * A pending booking with no receipt after its Hold is expired the next time anyone reads or books that Room.
 */
class MCERB_Bookings {

    public static function utc(int $ts): string {
        return gmdate('Y-m-d H:i:s', $ts);
    }

    public static function ts(string $utc): int {
        return (int) strtotime($utc . ' UTC');
    }

    /** Expires unpaid Holds and frees their units. Runs before every read and every booking. */
    public static function expire_holds(int $room_id = 0) {
        global $wpdb;
        $b = MCERB_Schema::bookings_table();
        $u = MCERB_Schema::units_table();
        $where = $wpdb->prepare("status = 'pending' AND receipt_file = '' AND hold_until < %s", self::utc(time()));
        if ($room_id) {
            $where .= $wpdb->prepare(' AND room_id = %d', $room_id);
        }
        $ids = $wpdb->get_col("SELECT id FROM $b WHERE $where"); // phpcs:ignore WordPress.DB.PreparedSQL
        if (!$ids) {
            return;
        }
        $in = implode(',', array_map('intval', $ids));
        $wpdb->query("DELETE FROM $u WHERE owner_kind = 'booking' AND booking_id IN ($in)"); // phpcs:ignore WordPress.DB.PreparedSQL
        $wpdb->query($wpdb->prepare("UPDATE $b SET status = 'expired', updated_at = %s WHERE id IN ($in)", self::utc(time()))); // phpcs:ignore WordPress.DB.PreparedSQL
    }

    /** Units held in a Room between two times: unit start => true (a booking) or what holds it, as MCERB_Availability::day wants. */
    public static function taken(int $room_id, int $from, int $to): array {
        global $wpdb;
        self::expire_holds($room_id);
        $rows = $wpdb->get_results($wpdb->prepare(
            'SELECT u.unit_start, u.owner_kind, d.event_id FROM ' . MCERB_Schema::units_table() . ' u
             LEFT JOIN ' . MCERB_Schema::dates_table() . " d ON u.owner_kind = 'event_date' AND d.id = u.booking_id
             WHERE u.room_id = %d AND u.unit_start >= %s AND u.unit_start < %s",
            $room_id, self::utc($from), self::utc($to)
        ), ARRAY_A);
        $taken = [];
        foreach ($rows as $r) {
            $t = self::ts($r['unit_start']);
            if ($r['owner_kind'] === 'event_date' && !MCERB_Events::is_private((int) $r['event_id'])) {
                $taken[$t] = ['reason' => 'event', 'label' => get_the_title((int) $r['event_id']), 'event_id' => (int) $r['event_id']];
            } elseif ($r['owner_kind'] !== 'booking') { // a Block, or a Private event: no name for Guests
                $taken[$t] = ['reason' => 'block'];
            } else {
                $taken[$t] = true;
            }
        }
        return $taken;
    }

    /** One Room's day with live availability. */
    /** $lead: minutes before an Hour's start it can still be booked; a Walk-in passes -59 so the Hour already running counts. */
    public static function day(array $room, string $date, ?int $lead = null): array {
        $tz = wp_timezone();
        $start = DateTimeImmutable::createFromFormat('!Y-m-d', $date, $tz);
        if (!$start) {
            return ['open' => false, 'hours' => []];
        }
        $taken = self::taken($room['id'], $start->getTimestamp(), $start->modify('+1 day')->getTimestamp());
        return MCERB_Availability::day($room, $date, $tz, time(), $taken,
            $lead ?? (int) MCERB_Settings::get('lead_minutes'), (int) MCERB_Settings::get('ahead_days'));
    }

    /** Name, mobile and email checked; returns [name, phone, email] or WP_Error with one message per field. */
    public static function guest(array $guest, bool $email_optional = false) {
        $name  = trim(sanitize_text_field($guest['name'] ?? ''));
        $phone = trim(sanitize_text_field($guest['phone'] ?? ''));
        $email = sanitize_email($guest['email'] ?? '');
        $errors = [];
        if ($name === '') {
            $errors['name'] = __('Enter your name.', 'mcerb');
        }
        if (!preg_match('/^[0-9+()\s-]{7,20}$/', $phone)) {
            $errors['phone'] = __('Enter a mobile number we can text.', 'mcerb');
        }
        if (!is_email($email) && !($email_optional && $email === '')) {
            $errors['email'] = __('Enter an email like you@example.com.', 'mcerb');
        }
        return $errors ? new WP_Error('mcerb_fields', __('Check your details.', 'mcerb'), ['status' => 400, 'fields' => $errors]) : [$name, $phone, $email];
    }

    /**
     * The Promo code, Terms and Walk-in parts of a new booking's row. $guest may hold promo and terms;
     * $opts: walkin (bool), method (Payment method of a Walk-in). Returns fields to insert, or WP_Error.
     */
    public static function extras(string $kind, float $subtotal, array $guest, string $email, array $opts) {
        $walkin = !empty($opts['walkin']);
        $code = trim((string) ($guest['promo'] ?? ''));
        $off = 0.0;
        if ($code !== '') {
            $ok = MCERB_Promos::check($code, $kind, $email, $subtotal);
            if (is_wp_error($ok)) {
                return $ok;
            }
            [$code, $off] = $ok;
        }
        $amount = round($subtotal - $off, 2);
        $free = $amount <= 0;
        $agreed = !empty($guest['terms']);
        if (!$walkin && $free && !$agreed && self::terms($kind) !== '') { // nothing to pay, so this is the last step: agree here
            $msg = __('Tick the box to agree to the Terms and conditions.', 'mcerb');
            return new WP_Error('mcerb_terms', $msg, ['status' => 400, 'fields' => ['terms' => $msg]]);
        }
        $now = time();
        return [
            'promo_code' => $code, 'discount' => $off, 'amount' => $amount,
            'terms_at' => $agreed && !$walkin ? self::utc($now) : null,
            'source' => $walkin ? 'walkin' : 'online',
            'pay_method' => $walkin && !$free ? (string) ($opts['method'] ?? 'cash') : '',
            'confirmed' => $walkin || $free,
        ];
    }

    /** The venue's Terms for a kind of booking; '' means no checkbox. */
    public static function terms(string $kind): string {
        return (string) MCERB_Settings::get($kind === 'event' ? 'terms_event' : 'terms_room');
    }

    /**
     * Buys Persons for one Event date. $want: Ticket type id => Persons. The date's row is locked while places are
     * counted, so two Guests can't both take the last places. A total of 0 is confirmed straight away.
     */
    public static function create_event_purchase(int $event_id, int $date_id, array $want, array $guest, array $opts = []) {
        global $wpdb;
        $date = MCERB_Events::date($date_id);
        if (get_post_type($event_id) !== MCERB_Events::TYPE || get_post_status($event_id) !== 'publish' || MCERB_Events::is_private($event_id) || !$date || $date['event_id'] !== $event_id) {
            return new WP_Error('mcerb_event', __('That event isn\'t available.', 'mcerb'), ['status' => 400]);
        }
        if ((empty($opts['walkin']) ? $date['start'] : $date['end']) <= time()) { // a Walk-in can still buy while it runs
            return new WP_Error('mcerb_started', __('This date has already started. Pick another date.', 'mcerb'), ['status' => 409]);
        }
        $g = self::guest($guest, !empty($opts['walkin']));
        if (is_wp_error($g)) {
            return $g;
        }
        list($name, $phone, $email) = $g;
        $event = MCERB_Events::config($event_id);
        $b = MCERB_Schema::bookings_table();

        $wpdb->query('START TRANSACTION');
        $wpdb->get_var($wpdb->prepare('SELECT id FROM ' . MCERB_Schema::dates_table() . ' WHERE id = %d FOR UPDATE', $date_id));
        $sold = MCERB_Events::sold($date_id);
        $problem = MCERB_Availability::check_tickets($event['tickets'], $want, $sold, $event['cap'], (int) MCERB_Settings::get('max_persons'));
        if ($problem) {
            $wpdb->query('ROLLBACK');
            $msg = [
                'empty'           => __('Add at least one Person.', 'mcerb'),
                'too_many'        => sprintf(__('You can buy up to %d Persons at a time.', 'mcerb'), (int) MCERB_Settings::get('max_persons')),
                'unknown'         => __('That ticket isn\'t on sale any more. Reload the page.', 'mcerb'),
                'ticket_sold_out' => __('Not enough of that ticket is left. Pick fewer.', 'mcerb'),
                'sold_out'        => __('Not enough places are left on this date. Pick fewer or another date.', 'mcerb'),
            ][$problem];
            return new WP_Error('mcerb_' . $problem, $msg, ['status' => 409]);
        }
        $items = [];
        $amount = 0.0;
        foreach ($want as $id => $n) {
            if ((int) $n > 0) {
                $t = $event['tickets'][$id];
                $items[] = ['id' => $t['id'], 'name' => $t['name'], 'price' => $t['price'], 'persons' => (int) $n];
                $amount += $t['price'] * (int) $n;
            }
        }
        $x = self::extras('event', $amount, $guest, $email, $opts);
        if (is_wp_error($x)) {
            $wpdb->query('ROLLBACK');
            return $x;
        }
        $now = time();
        $free = $x['confirmed'];
        $ok = $wpdb->insert($b, [
            'token' => bin2hex(random_bytes(16)), 'kind' => 'event', 'event_id' => $event_id, 'date_id' => $date_id,
            'starts_at' => self::utc($date['start']), 'ends_at' => self::utc($date['end']),
            'persons' => array_sum(array_column($items, 'persons')), 'items' => wp_json_encode($items),
            'amount' => $x['amount'], 'discount' => $x['discount'], 'promo_code' => $x['promo_code'], 'terms_at' => $x['terms_at'],
            'source' => $x['source'], 'pay_method' => $x['pay_method'], 'status' => $free ? 'confirmed' : 'pending',
            'hold_until' => self::utc($free ? $now : MCERB_Availability::hold_until($now, $date['start'], (int) MCERB_Settings::get('hold_hours'))),
            'guest_name' => $name, 'guest_phone' => $phone, 'guest_email' => $email, 'user_id' => empty($opts['walkin']) ? (get_current_user_id() ?: null) : null,
            'created_at' => self::utc($now), 'updated_at' => self::utc($now),
        ]);
        if (!$ok) {
            $wpdb->query('ROLLBACK');
            return new WP_Error('mcerb_failed', __('Something went wrong. Try again.', 'mcerb'), ['status' => 500]);
        }
        $id = (int) $wpdb->insert_id;
        $wpdb->update($b, ['ref' => sprintf('%s-E-%04d', MCERB_Settings::get('ref_prefix'), $id)], ['id' => $id]);
        $wpdb->query('COMMIT');
        $row = self::get($id);
        do_action('mcerb_created', $row); // emails listen here
        return $row;
    }

    /**
     * Books a run of Hours. Every rule is checked again here; the price is worked out here.
     * Returns the booking row, or WP_Error.
     */
    public static function create_room_booking(int $room_id, string $date, array $starts, array $guest, array $opts = []) {
        global $wpdb;
        if (get_post_type($room_id) !== MCERB_Rooms::TYPE || get_post_status($room_id) !== 'publish') {
            return new WP_Error('mcerb_room', __('That room is not available.', 'mcerb'), ['status' => 400]);
        }
        $g = self::guest($guest, !empty($opts['walkin']));
        if (is_wp_error($g)) {
            return $g;
        }
        list($name, $phone, $email) = $g;

        $room = MCERB_Rooms::config($room_id);
        $day = self::day($room, $date, empty($opts['walkin']) ? null : -59);
        $starts = array_values(array_unique(array_map('intval', $starts)));
        sort($starts);
        $problem = MCERB_Availability::check_run($day, $starts, $room['min_hours']);
        if ($problem) {
            $msg = [
                'empty'        => __('Pick at least one hour.', 'mcerb'),
                'not_free'     => __('One of those hours was just taken. Pick again.', 'mcerb'),
                'not_unbroken' => __('Pick hours that follow one another.', 'mcerb'),
                'too_short'    => sprintf(_n('Book at least %d hour.', 'Book at least %d hours.', $room['min_hours'], 'mcerb'), $room['min_hours']),
            ][$problem];
            return new WP_Error('mcerb_' . $problem, $msg, ['status' => 409]);
        }

        $now   = time();
        $first = $starts[0];
        $hours = count($starts);
        $x = self::extras('room', round($room['price'] * $hours, 2), $guest, $email, $opts);
        if (is_wp_error($x)) {
            return $x;
        }
        $hold  = $x['confirmed'] ? $now : MCERB_Availability::hold_until($now, $first, (int) MCERB_Settings::get('hold_hours'));
        $b = MCERB_Schema::bookings_table();

        $wpdb->query('START TRANSACTION');
        $ok = $wpdb->insert($b, [
            'token' => bin2hex(random_bytes(16)), 'kind' => 'room', 'room_id' => $room_id,
            'starts_at' => self::utc($first), 'ends_at' => self::utc($first + $hours * 3600), 'hours' => $hours,
            'amount' => $x['amount'], 'discount' => $x['discount'], 'promo_code' => $x['promo_code'], 'terms_at' => $x['terms_at'],
            'source' => $x['source'], 'pay_method' => $x['pay_method'],
            'status' => $x['confirmed'] ? 'confirmed' : 'pending', 'hold_until' => self::utc($hold),
            'guest_name' => $name, 'guest_phone' => $phone, 'guest_email' => $email, 'user_id' => empty($opts['walkin']) ? (get_current_user_id() ?: null) : null,
            'created_at' => self::utc($now), 'updated_at' => self::utc($now),
        ]);
        $id = (int) $wpdb->insert_id;
        $suppress = $wpdb->suppress_errors(true);
        foreach ($ok ? MCERB_Availability::units($starts) : [] as $unit) {
            if (!$wpdb->insert(MCERB_Schema::units_table(), ['room_id' => $room_id, 'unit_start' => self::utc($unit), 'booking_id' => $id])) {
                $ok = false; // the primary key refused it: someone else holds this unit
                break;
            }
        }
        $wpdb->suppress_errors($suppress);
        if (!$ok) {
            $wpdb->query('ROLLBACK');
            return new WP_Error('mcerb_not_free', __('One of those hours was just taken. Pick again.', 'mcerb'), ['status' => 409]);
        }
        $wpdb->update($b, ['ref' => sprintf('%s-R-%04d', MCERB_Settings::get('ref_prefix'), $id)], ['id' => $id]);
        $wpdb->query('COMMIT');
        $row = self::get($id);
        do_action('mcerb_created', $row); // emails listen here
        return $row;
    }

    public static function get(int $id) {
        global $wpdb;
        return $wpdb->get_row($wpdb->prepare('SELECT * FROM ' . MCERB_Schema::bookings_table() . ' WHERE id = %d', $id), ARRAY_A);
    }

    public static function by_token(string $token) {
        global $wpdb;
        if (!preg_match('/^[a-f0-9]{32}$/', $token)) {
            return null;
        }
        self::expire_holds();
        return $wpdb->get_row($wpdb->prepare('SELECT * FROM ' . MCERB_Schema::bookings_table() . ' WHERE token = %s', $token), ARRAY_A);
    }

    /** Pending bookings, receipts first, then by start. */
    public static function waiting(): array {
        global $wpdb;
        self::expire_holds();
        return $wpdb->get_results("SELECT * FROM " . MCERB_Schema::bookings_table() . " WHERE status = 'pending' ORDER BY receipt_file = '' ASC, starts_at ASC LIMIT 200", ARRAY_A); // phpcs:ignore WordPress.DB.PreparedSQL
    }

    /** The Payment method a Guest picked; it can change until the receipt is sent. */
    public static function set_method(int $id, string $method) {
        global $wpdb;
        $wpdb->update(MCERB_Schema::bookings_table(), ['pay_method' => $method, 'updated_at' => self::utc(time())], ['id' => $id]);
    }

    public static function attach_receipt(int $id, string $file, bool $agreed = false) {
        global $wpdb;
        $now = self::utc(time());
        $wpdb->update(MCERB_Schema::bookings_table(), ['receipt_file' => $file, 'receipt_at' => $now, 'updated_at' => $now] + ($agreed ? ['terms_at' => $now] : []), ['id' => $id]);
    }

    public static function set_promo(int $id, string $code, float $off, float $amount) {
        global $wpdb;
        $wpdb->update(MCERB_Schema::bookings_table(), ['promo_code' => $code, 'discount' => $off, 'amount' => max(0, $amount), 'updated_at' => self::utc(time())], ['id' => $id]);
    }

    /** A pending booking a code made free: confirmed now, Terms agreed now (the box is checked before this is called). */
    public static function confirm_free(int $id) {
        global $wpdb;
        $now = self::utc(time());
        $wpdb->update(MCERB_Schema::bookings_table(), ['status' => 'confirmed', 'hold_until' => $now, 'terms_at' => $now, 'updated_at' => $now], ['id' => $id, 'status' => 'pending']);
    }

    /** Confirm or decline a pending booking. Declining frees its Hours. */
    const FILTERS = [
        'waiting' => "status = 'pending'",
        'confirmed' => "status = 'confirmed'",
        'closed' => "status IN ('declined', 'expired', 'cancelled')",
        'all' => '1=1',
    ];

    /** Bookings screen: one status filter, one search over Reference, name, email and mobile. Upcoming soonest first, then past, newest first. */
    public static function search(string $filter, string $q, int $page, int $per = 50): array {
        global $wpdb;
        self::expire_holds();
        $t = MCERB_Schema::bookings_table();
        $where = self::FILTERS[$filter] ?? self::FILTERS['waiting'];
        $args = [];
        if ($q !== '') {
            $like = '%' . $wpdb->esc_like($q) . '%';
            $digits = preg_replace('/\D/', '', $q);
            $where = '(ref LIKE %s OR guest_name LIKE %s OR guest_email LIKE %s OR guest_phone LIKE %s' . ($digits !== '' ? " OR REPLACE(REPLACE(guest_phone, ' ', ''), '-', '') LIKE %s" : '') . ')';
            array_push($args, $like, $like, $like, $like);
            if ($digits !== '') {
                $args[] = '%' . $digits . '%';
            }
        }
        $now = self::utc(time());
        $total = (int) $wpdb->get_var($args ? $wpdb->prepare("SELECT COUNT(*) FROM $t WHERE $where", $args) : "SELECT COUNT(*) FROM $t WHERE $where"); // phpcs:ignore WordPress.DB.PreparedSQL
        $sql = "SELECT * FROM $t WHERE $where ORDER BY (ends_at < %s) ASC, CASE WHEN ends_at < %s THEN -UNIX_TIMESTAMP(starts_at) ELSE UNIX_TIMESTAMP(starts_at) END ASC LIMIT %d OFFSET %d";
        $rows = $wpdb->get_results($wpdb->prepare($sql, array_merge($args, [$now, $now, $per, max(0, $page - 1) * $per])), ARRAY_A); // phpcs:ignore WordPress.DB.PreparedSQL
        return [$rows, $total];
    }

    /** How many Bookings each status filter holds. */
    public static function counts(): array {
        global $wpdb;
        self::expire_holds();
        $t = MCERB_Schema::bookings_table();
        $out = [];
        foreach (self::FILTERS as $k => $where) {
            $out[$k] = (int) $wpdb->get_var("SELECT COUNT(*) FROM $t WHERE $where"); // phpcs:ignore WordPress.DB.PreparedSQL
        }
        return $out;
    }

    /** Delete for good: frees its time or places, removes the receipt file, sends no email. */
    public static function delete(int $id): bool {
        global $wpdb;
        $row = self::get($id);
        if (!$row) {
            return false;
        }
        $wpdb->delete(MCERB_Schema::units_table(), ['booking_id' => $id, 'owner_kind' => 'booking']);
        if ($row['receipt_file']) {
            @unlink(MCERB_Receipts::dir() . '/' . $row['receipt_file']);
        }
        return (bool) $wpdb->delete(MCERB_Schema::bookings_table(), ['id' => $id]);
    }

    /** Confirm or decline a pending booking; the Guest's email listens on mcerb_decided. */
    public static function decide(int $id, string $status, string $reason = ''): bool {
        global $wpdb;
        $row = self::get($id);
        if (!$row || $row['status'] !== 'pending' || !in_array($status, ['confirmed', 'declined'], true)) {
            return false;
        }
        if ($status === 'declined') {
            $wpdb->delete(MCERB_Schema::units_table(), ['booking_id' => $id, 'owner_kind' => 'booking']);
        }
        if (!$wpdb->update(MCERB_Schema::bookings_table(), ['status' => $status, 'updated_at' => self::utc(time())], ['id' => $id])) {
            return false;
        }
        do_action('mcerb_decided', self::get($id), $reason);
        return true;
    }
}
