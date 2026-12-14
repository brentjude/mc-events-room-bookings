<?php
defined('ABSPATH') || exit;

/**
 * Events: a private post type (shown through the Event page set in Settings), Event categories, Ticket types and
 * Event dates. Each Event date is a row in the dates table; when the Event blocks Rooms, its date holds units.
 */
class MCERB_Events {
    const TYPE = 'mcerb_event';
    const TAX = 'mcerb_event_cat';

    public static function init() {
        add_action('init', [__CLASS__, 'register']);
        add_action('add_meta_boxes_' . self::TYPE, function () {
            add_meta_box('mcerb-event-dates', __('Event dates', 'mcerb'), [__CLASS__, 'dates_box'], self::TYPE, 'normal', 'high');
            add_meta_box('mcerb-event-tickets', __('Ticket types and places', 'mcerb'), [__CLASS__, 'tickets_box'], self::TYPE, 'normal', 'high');
            add_meta_box('mcerb-event-rooms', __('Rooms', 'mcerb'), [__CLASS__, 'rooms_box'], self::TYPE, 'side');
        });
        add_action('save_post_' . self::TYPE, [__CLASS__, 'save'], 10, 2);
        add_action('transition_post_status', function ($new, $old, $post) {
            // the edit screen's own save syncs right after, with the new settings; this covers trash, quick edit and schedules
            if ($post->post_type === self::TYPE && $new !== $old && empty($_POST['mcerb_event_nonce'])) {
                self::sync_units($post->ID);
            }
        }, 10, 3);
        add_action('before_delete_post', [__CLASS__, 'deleted']);
        add_action('admin_notices', ['MCERB_Units', 'show_notices']);
    }

    public static function register() {
        $caps = ['edit_posts' => 'manage_options', 'edit_others_posts' => 'manage_options', 'publish_posts' => 'manage_options', 'delete_posts' => 'manage_options'];
        register_post_type(self::TYPE, [
            'labels' => ['name' => __('Events', 'mcerb'), 'singular_name' => __('Event', 'mcerb'), 'add_new_item' => __('Add event', 'mcerb'),
                         'edit_item' => __('Edit event', 'mcerb'), 'featured_image' => __('Poster', 'mcerb'), 'set_featured_image' => __('Set poster', 'mcerb')],
            'public' => false,
            'show_ui' => true,
            'show_in_menu' => 'mcerb',
            'supports' => ['title', 'editor', 'thumbnail', 'excerpt'],
            'capability_type' => 'post',
            'capabilities' => $caps,
            'map_meta_cap' => true,
        ]);
        register_taxonomy(self::TAX, self::TYPE, [
            'labels' => ['name' => __('Event categories', 'mcerb'), 'singular_name' => __('Event category', 'mcerb')],
            'public' => false,
            'show_ui' => true,
            'show_admin_column' => true,
            'hierarchical' => true,
            'capabilities' => ['manage_terms' => 'manage_options', 'edit_terms' => 'manage_options', 'delete_terms' => 'manage_options', 'assign_terms' => 'manage_options'],
        ]);
    }

    /** Everything the pages need about one Event. */
    public static function config(int $id): array {
        $m = function ($k, $d) use ($id) {
            $v = get_post_meta($id, '_mcerb_' . $k, true);
            return $v === '' ? $d : $v;
        };
        $tickets = [];
        foreach ((array) $m('tickets', []) as $t) {
            $tickets[$t['id']] = ['id' => $t['id'], 'name' => $t['name'], 'price' => (float) $t['price'], 'stock' => (int) $t['stock']];
        }
        $cats = get_the_terms($id, self::TAX);
        return [
            'id' => $id,
            'title' => get_the_title($id),
            'excerpt' => get_the_excerpt($id),
            'content' => get_post_field('post_content', $id),
            'poster' => get_the_post_thumbnail_url($id, 'large') ?: '',
            'poster_id' => (int) get_post_thumbnail_id($id),
            'cats' => is_array($cats) ? $cats : [],
            'tickets' => $tickets,
            'cap' => (int) $m('cap', 0),
            'blocks_rooms' => (bool) $m('blocks_rooms', 1),
            'rooms' => array_map('intval', (array) $m('rooms', [])),
        ];
    }

    public static function url(int $event_id, int $date_id = 0): string {
        $page = (int) MCERB_Settings::get('event_page_id');
        $args = ['event' => $event_id] + ($date_id ? ['date' => $date_id] : []);
        return add_query_arg($args, $page ? get_permalink($page) : home_url('/'));
    }

    /** Dates of one Event, oldest first; $upcoming leaves out those already over. */
    public static function dates(int $event_id, bool $upcoming = false): array {
        global $wpdb;
        $sql = $wpdb->prepare('SELECT * FROM ' . MCERB_Schema::dates_table() . ' WHERE event_id = %d', $event_id);
        if ($upcoming) {
            $sql .= $wpdb->prepare(' AND ends_at > %s', MCERB_Bookings::utc(time()));
        }
        return array_map([__CLASS__, 'date_row'], $wpdb->get_results($sql . ' ORDER BY starts_at', ARRAY_A)); // phpcs:ignore WordPress.DB.PreparedSQL
    }

    public static function date(int $date_id) {
        global $wpdb;
        $r = $wpdb->get_row($wpdb->prepare('SELECT * FROM ' . MCERB_Schema::dates_table() . ' WHERE id = %d', $date_id), ARRAY_A);
        return $r ? self::date_row($r) : null;
    }

    public static function date_row(array $r): array {
        return ['id' => (int) $r['id'], 'event_id' => (int) $r['event_id'], 'start' => MCERB_Bookings::ts($r['starts_at']), 'end' => MCERB_Bookings::ts($r['ends_at'])];
    }

    /** Upcoming Event dates of published Events, soonest first, optionally in one category (term slug). */
    public static function upcoming(string $category = '', int $limit = 200): array {
        global $wpdb;
        $rows = $wpdb->get_results($wpdb->prepare(
            'SELECT d.* FROM ' . MCERB_Schema::dates_table() . " d JOIN {$wpdb->posts} p ON p.ID = d.event_id
             WHERE p.post_type = %s AND p.post_status = 'publish' AND d.ends_at > %s ORDER BY d.starts_at LIMIT %d",
            self::TYPE, MCERB_Bookings::utc(time()), $limit
        ), ARRAY_A);
        $out = [];
        foreach ($rows as $r) {
            if ($category === '' || has_term($category, self::TAX, (int) $r['event_id'])) {
                $out[] = self::date_row($r);
            }
        }
        return $out;
    }

    /** Persons held for one Event date (waiting for payment or confirmed), per Ticket type. */
    public static function sold(int $date_id): array {
        global $wpdb;
        MCERB_Bookings::expire_holds();
        $sold = [];
        foreach ($wpdb->get_col($wpdb->prepare("SELECT items FROM " . MCERB_Schema::bookings_table() . " WHERE kind = 'event' AND date_id = %d AND status IN ('pending','confirmed')", $date_id)) as $json) {
            foreach ((array) json_decode((string) $json, true) as $line) {
                $sold[$line['id']] = ($sold[$line['id']] ?? 0) + (int) $line['persons'];
            }
        }
        return $sold;
    }

    /** Places left on a date: null when there is no cap. */
    public static function left(array $event, int $date_id) {
        if (!$event['cap']) {
            return null;
        }
        return max(0, $event['cap'] - array_sum(self::sold($date_id)));
    }

    public static function from_price(array $event): float {
        return $event['tickets'] ? (float) min(array_column($event['tickets'], 'price')) : 0.0;
    }

    /** "Thu, Dec 18 · 4:30 PM to 7 PM" */
    public static function when(array $date): string {
        return wp_date('D, M j', $date['start']) . ' · ' . MCERB_Rest::time_label($date['start']) . ' ' . __('to', 'mcerb') . ' ' . MCERB_Rest::time_label($date['end']);
    }

    // ---------- admin ----------

    public static function dates_box(WP_Post $post) {
        wp_nonce_field('mcerb_event', 'mcerb_event_nonce');
        echo '<p>' . esc_html__('Add one date at a time, or many at once with Repeat weekly. To change a time, remove the date and add it again.', 'mcerb') . '</p>';
        $dates = self::dates($post->ID);
        if ($dates) {
            echo '<table class="widefat striped" style="margin-bottom:16px"><thead><tr><th>' . esc_html__('Date and time', 'mcerb') . '</th><th>' . esc_html__('Persons sold', 'mcerb') . '</th><th>' . esc_html__('Remove', 'mcerb') . '</th></tr></thead><tbody>';
            foreach ($dates as $d) {
                $sold = array_sum(self::sold($d['id']));
                printf('<tr><td>%s%s</td><td>%d</td><td>%s</td></tr>', esc_html(self::when($d) . ', ' . wp_date('Y', $d['start'])),
                    $d['end'] < time() ? ' <em>(' . esc_html__('over', 'mcerb') . ')</em>' : '', $sold,
                    $sold ? esc_html__('Has purchases', 'mcerb') : '<label><input type="checkbox" name="mcerb_remove[]" value="' . (int) $d['id'] . '"> ' . esc_html__('Remove', 'mcerb') . '</label>');
            }
            echo '</tbody></table>';
        }
        echo '<h4>' . esc_html__('Add dates', 'mcerb') . '</h4><table class="form-table" role="presentation"><tbody>';
        for ($i = 0; $i < 3; $i++) {
            printf('<tr><th scope="row">%1$s</th><td><input type="date" name="mcerb_new[%2$d][date]" aria-label="%3$s"> <input type="time" name="mcerb_new[%2$d][from]" aria-label="%4$s"> %5$s <input type="time" name="mcerb_new[%2$d][to]" aria-label="%6$s"></td></tr>',
                esc_html(sprintf(__('Date %d', 'mcerb'), $i + 1)), $i, esc_attr__('Date', 'mcerb'), esc_attr__('Starts', 'mcerb'), esc_html__('to', 'mcerb'), esc_attr__('Ends', 'mcerb'));
        }
        echo '</tbody></table><h4>' . esc_html__('Repeat weekly', 'mcerb') . '</h4><p>';
        foreach (MCERB_Rooms::DAYS as $n => $day) {
            printf('<label style="margin-right:12px"><input type="checkbox" name="mcerb_repeat[days][]" value="%d"> %s</label>', $n, esc_html(substr($day, 0, 3)));
        }
        printf('</p><p><label>%s <input type="date" name="mcerb_repeat[from]"></label> <label>%s <input type="date" name="mcerb_repeat[until]"></label></p><p><label>%s <input type="time" name="mcerb_repeat[start]"></label> <label>%s <input type="time" name="mcerb_repeat[end]"></label></p>',
            esc_html__('From', 'mcerb'), esc_html__('until', 'mcerb'), esc_html__('Starts', 'mcerb'), esc_html__('Ends', 'mcerb'));
    }

    public static function tickets_box(WP_Post $post) {
        $c = self::config($post->ID);
        $rows = array_values($c['tickets']);
        for ($i = 0; $i < 2; $i++) {
            $rows[] = ['id' => '', 'name' => '', 'price' => '', 'stock' => 0];
        }
        echo '<p>' . esc_html__('Each Ticket type is priced per Person. Leave a name empty to remove that row. A price of 0 confirms straight away.', 'mcerb') . '</p>';
        echo '<table class="widefat"><thead><tr><th>' . esc_html__('Ticket type', 'mcerb') . '</th><th>' . esc_html__('Price per Person', 'mcerb') . '</th><th>' . esc_html__('Stock per date (empty: no limit)', 'mcerb') . '</th></tr></thead><tbody>';
        foreach ($rows as $i => $t) {
            printf('<tr><td><input type="hidden" name="mcerb_tickets[%1$d][id]" value="%2$s"><input type="text" class="widefat" name="mcerb_tickets[%1$d][name]" value="%3$s" aria-label="%6$s"></td><td><input type="number" min="0" step="0.01" name="mcerb_tickets[%1$d][price]" value="%4$s" aria-label="%7$s"></td><td><input type="number" min="0" step="1" name="mcerb_tickets[%1$d][stock]" value="%5$s" aria-label="%8$s"></td></tr>',
                $i, esc_attr($t['id']), esc_attr($t['name']), esc_attr((string) $t['price']), esc_attr($t['stock'] ? (string) $t['stock'] : ''),
                esc_attr__('Ticket type', 'mcerb'), esc_attr__('Price per Person', 'mcerb'), esc_attr__('Stock per date', 'mcerb'));
        }
        printf('</tbody></table><p><label>%s <input type="number" min="0" step="1" name="mcerb_cap" value="%s"></label> %s</p>',
            esc_html__('Persons per date:', 'mcerb'), esc_attr($c['cap'] ? (string) $c['cap'] : ''), esc_html__('Empty: no cap.', 'mcerb'));
    }

    public static function rooms_box(WP_Post $post) {
        $c = self::config($post->ID);
        printf('<p><label><input type="checkbox" name="mcerb_blocks_rooms" value="1" %s> %s</label></p>', checked($c['blocks_rooms'], true, false), esc_html__('Rooms can\'t be booked while it runs', 'mcerb'));
        echo '<p>' . esc_html__('Which Rooms (none ticked: all):', 'mcerb') . '</p>';
        foreach (MCERB_Rooms::all() as $r) {
            printf('<label style="display:block"><input type="checkbox" name="mcerb_rooms[]" value="%d" %s> %s</label>', $r['id'], checked(in_array($r['id'], $c['rooms'], true), true, false), esc_html($r['name']));
        }
    }

    public static function save(int $id, WP_Post $post) {
        if (!isset($_POST['mcerb_event_nonce']) || !wp_verify_nonce(sanitize_key($_POST['mcerb_event_nonce']), 'mcerb_event')
            || (defined('DOING_AUTOSAVE') && DOING_AUTOSAVE) || !current_user_can('manage_options')) {
            return;
        }
        $in = wp_unslash($_POST);
        $tickets = [];
        foreach ((array) ($in['mcerb_tickets'] ?? []) as $t) {
            $tickets[] = $t;
        }
        self::store($id, [
            'tickets' => $tickets,
            'cap' => $in['mcerb_cap'] ?? 0,
            'blocks_rooms' => !empty($in['mcerb_blocks_rooms']),
            'rooms' => (array) ($in['mcerb_rooms'] ?? []),
            'remove' => (array) ($in['mcerb_remove'] ?? []),
            'new' => (array) ($in['mcerb_new'] ?? []),
            'repeat' => (array) ($in['mcerb_repeat'] ?? []),
        ]);
    }

    /**
     * Saves an Event's settings and dates from plain values (the edit screen and site setup scripts both use it).
     * new: [['date' => 'Y-m-d', 'from' => 'H:i', 'to' => 'H:i']]; repeat: days[] (0 = Sun), from, until, start, end.
     */
    public static function store(int $id, array $in) {
        global $wpdb;
        $tickets = [];
        foreach ((array) ($in['tickets'] ?? []) as $t) {
            $name = sanitize_text_field($t['name'] ?? '');
            if ($name === '') {
                continue;
            }
            $tid = preg_match('/^[a-z0-9]{4,16}$/', (string) ($t['id'] ?? '')) ? $t['id'] : strtolower(wp_generate_password(8, false));
            $tickets[] = ['id' => $tid, 'name' => $name, 'price' => max(0, round((float) ($t['price'] ?? 0), 2)), 'stock' => max(0, (int) ($t['stock'] ?? 0))];
        }
        update_post_meta($id, '_mcerb_tickets', $tickets);
        update_post_meta($id, '_mcerb_cap', max(0, (int) ($in['cap'] ?? 0)));
        update_post_meta($id, '_mcerb_blocks_rooms', empty($in['blocks_rooms']) ? 0 : 1);
        update_post_meta($id, '_mcerb_rooms', array_values(array_filter(array_map('intval', (array) ($in['rooms'] ?? [])))));

        foreach ((array) ($in['remove'] ?? []) as $date_id) {
            $d = self::date((int) $date_id);
            if ($d && $d['event_id'] === $id && !array_sum(self::sold($d['id']))) { // a date with purchases stays
                MCERB_Units::release('event_date', $d['id']);
                $wpdb->delete(MCERB_Schema::dates_table(), ['id' => $d['id']]);
            }
        }

        $tz = wp_timezone();
        $at = function ($date, $time) use ($tz) {
            $d = DateTimeImmutable::createFromFormat('!Y-m-d H:i', "$date $time", $tz);
            return $d ? $d->getTimestamp() : 0;
        };
        $new = [];
        foreach ((array) ($in['new'] ?? []) as $n) {
            $new[] = [(string) ($n['date'] ?? ''), (string) ($n['from'] ?? ''), (string) ($n['to'] ?? '')];
        }
        $rep = (array) ($in['repeat'] ?? []);
        $days = array_map('intval', (array) ($rep['days'] ?? []));
        $from = DateTimeImmutable::createFromFormat('!Y-m-d', (string) ($rep['from'] ?? ''), $tz);
        $until = DateTimeImmutable::createFromFormat('!Y-m-d', (string) ($rep['until'] ?? ''), $tz);
        if ($days && $from && $until) {
            for ($d = $from, $n = 0; $d <= $until && $n < 366; $d = $d->modify('+1 day'), $n++) {
                if (in_array((int) $d->format('w'), $days, true)) {
                    $new[] = [$d->format('Y-m-d'), (string) ($rep['start'] ?? ''), (string) ($rep['end'] ?? '')];
                }
            }
        }
        $have = array_column(self::dates($id), 'start');
        $bad = 0;
        foreach ($new as list($date, $t1, $t2)) {
            if ($date === '' && $t1 === '' && $t2 === '') {
                continue;
            }
            $start = $at($date, $t1);
            $end = $at($date, $t2);
            if (!$start || $end <= $start) {
                $bad++;
                continue;
            }
            if (!in_array($start, $have, true)) {
                $wpdb->insert(MCERB_Schema::dates_table(), ['event_id' => $id, 'starts_at' => MCERB_Bookings::utc($start), 'ends_at' => MCERB_Bookings::utc($end)]);
                $have[] = $start;
            }
        }
        if ($bad) {
            MCERB_Units::notice(sprintf(_n('%d date was skipped: it needs a date, a start and an end after the start.', '%d dates were skipped: each needs a date, a start and an end after the start.', $bad, 'mcerb'), $bad));
        }
        self::sync_units($id);
    }

    /** Makes every upcoming date of a published Event that blocks Rooms hold its Rooms' units, and no other date hold any. */
    public static function sync_units(int $id) {
        $c = self::config($id);
        $rooms = $c['rooms'] ?: array_column(MCERB_Rooms::all(), 'id');
        $block = get_post_status($id) === 'publish' && $c['blocks_rooms'] && $rooms;
        foreach (self::dates($id) as $d) {
            if ($d['end'] < time()) {
                continue; // past dates keep what they held
            }
            if (!$block) {
                MCERB_Units::release('event_date', $d['id']);
                continue;
            }
            $clash = MCERB_Units::replace('event_date', $d['id'], $rooms, $d['start'], $d['end']);
            if ($clash) {
                MCERB_Units::notice(sprintf(__('%1$s: the date %2$s doesn\'t block Rooms. %3$s', 'mcerb'), $c['title'], self::when($d), $clash));
            }
        }
    }

    public static function deleted(int $id) {
        global $wpdb;
        if (get_post_type($id) !== self::TYPE) {
            return;
        }
        foreach (self::dates($id) as $d) {
            MCERB_Units::release('event_date', $d['id']);
            if (!array_sum(self::sold($d['id']))) {
                $wpdb->delete(MCERB_Schema::dates_table(), ['id' => $d['id']]);
            }
        }
    }
}
