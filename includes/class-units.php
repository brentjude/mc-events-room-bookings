<?php
defined('ABSPATH') || exit;

/**
 * Room time held by Event dates and Blocks, in the same units table as Room bookings, so the primary key
 * refuses every clash. Each owner's units are replaced all at once, or not at all.
 */
class MCERB_Units {

    /**
     * Makes $kind/$id hold exactly start..end in each Room. Returns '' or a sentence naming what is already there,
     * in which case nothing changed.
     */
    public static function replace(string $kind, int $id, array $room_ids, int $start, int $end): string {
        global $wpdb;
        $u = MCERB_Schema::units_table();
        foreach ($room_ids as $room) {
            MCERB_Bookings::expire_holds((int) $room); // an unpaid Hold past its time must not block an Event or Block
        }
        $wpdb->query('START TRANSACTION');
        $wpdb->delete($u, ['owner_kind' => $kind, 'booking_id' => $id]);
        $suppress = $wpdb->suppress_errors(true);
        $clash = '';
        foreach ($room_ids as $room) {
            foreach (MCERB_Availability::span_units($start, $end) as $t) {
                if (!$wpdb->insert($u, ['room_id' => (int) $room, 'unit_start' => MCERB_Bookings::utc($t), 'booking_id' => $id, 'owner_kind' => $kind])) {
                    $clash = self::holder((int) $room, $t);
                    break 2;
                }
            }
        }
        $wpdb->suppress_errors($suppress);
        $wpdb->query($clash ? 'ROLLBACK' : 'COMMIT');
        return $clash;
    }

    public static function release(string $kind, int $id) {
        global $wpdb;
        $wpdb->delete(MCERB_Schema::units_table(), ['owner_kind' => $kind, 'booking_id' => $id]);
    }

    /** Who holds one unit, in words for an admin notice. */
    private static function holder(int $room, int $t): string {
        global $wpdb;
        $row = $wpdb->get_row($wpdb->prepare('SELECT booking_id, owner_kind FROM ' . MCERB_Schema::units_table() . ' WHERE room_id = %d AND unit_start = %s',
            $room, MCERB_Bookings::utc($t)), ARRAY_A);
        $when = wp_date('D, M j, g:i A', $t);
        $where = get_the_title($room);
        if (!$row) {
            return sprintf(__('%1$s at %2$s was taken a moment ago. Save again.', 'mcerb'), $where, $when);
        }
        if ($row['owner_kind'] === 'booking') {
            $b = MCERB_Bookings::get((int) $row['booking_id']);
            return sprintf(__('%1$s is already booked at %2$s (%3$s).', 'mcerb'), $where, $when, $b['ref'] ?? '');
        }
        if ($row['owner_kind'] === 'event_date') {
            $event = (int) $wpdb->get_var($wpdb->prepare('SELECT event_id FROM ' . MCERB_Schema::dates_table() . ' WHERE id = %d', $row['booking_id']));
            return sprintf(__('%1$s is already taken at %2$s by the event "%3$s".', 'mcerb'), $where, $when, get_the_title($event));
        }
        return sprintf(__('%1$s is already blocked at %2$s ("%3$s").', 'mcerb'), $where, $when, get_the_title((int) $row['booking_id']));
    }

    /** Admin notices that survive the redirect after saving a post. */
    public static function notice(string $msg) {
        $key = 'mcerb_notice_' . get_current_user_id();
        $all = (array) get_transient($key);
        $all[] = $msg;
        set_transient($key, array_values(array_unique(array_filter($all))), 120);
    }

    public static function show_notices() {
        $key = 'mcerb_notice_' . get_current_user_id();
        foreach ((array) get_transient($key) as $msg) {
            if ($msg) {
                printf('<div class="notice notice-warning is-dismissible"><p>%s</p></div>', esc_html($msg));
            }
        }
        delete_transient($key);
    }
}
