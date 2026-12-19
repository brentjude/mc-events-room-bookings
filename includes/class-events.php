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
        add_action('init', [__CLASS__, 'rewrite'], 20);
        add_filter('query_vars', function ($v) {
            return array_merge($v, ['mcerb_event', 'mcerb_date']);
        });
        add_filter('redirect_canonical', function ($url) {
            return get_query_var('mcerb_event') ? false : $url; // WordPress would send /events/slug/ back to the Event page
        });
        add_filter('document_title_parts', function ($t) {
            $id = get_query_var('mcerb_event') ? self::by_slug((string) get_query_var('mcerb_event')) : 0;
            if ($id && !self::is_private($id)) {
                $t['title'] = get_the_title($id);
            }
            return $t;
        });
        add_filter('get_canonical_url', function ($url) {
            $id = get_query_var('mcerb_event') ? self::by_slug((string) get_query_var('mcerb_event')) : 0;
            return $id && !self::is_private($id) ? self::url($id, self::find_date($id, (string) get_query_var('mcerb_date'))) : $url; // shared links point at the Event, not the bare Event page
        });
        add_action('template_redirect', [__CLASS__, 'old_links']);
        add_action('edit_form_after_title', [__CLASS__, 'address_box']);
        add_action('add_meta_boxes_' . self::TYPE, function () {
            remove_meta_box('slugdiv', self::TYPE, 'normal'); // the address line under the title edits the slug
            add_meta_box('mcerb-event-dates', __('Event dates', 'mcerb'), [__CLASS__, 'dates_box'], self::TYPE, 'normal', 'high');
            add_meta_box('mcerb-event-tickets', __('Ticket types and places', 'mcerb'), [__CLASS__, 'tickets_box'], self::TYPE, 'normal', 'high');
            add_meta_box('mcerb-event-private', __('Private and fee', 'mcerb'), [__CLASS__, 'private_box'], self::TYPE, 'side', 'high');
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
        add_filter('manage_' . self::TYPE . '_posts_columns', function ($cols) {
            return array_slice($cols, 0, 2, true) + ['mcerb_next' => __('Next date', 'mcerb'), 'mcerb_fee' => __('Event fee', 'mcerb')] + array_slice($cols, 2, null, true);
        });
        add_action('manage_' . self::TYPE . '_posts_custom_column', function ($col, $id) {
            if ($col === 'mcerb_next') {
                $d = self::dates((int) $id, true);
                echo esc_html($d ? self::when($d[0]) : __('No dates coming up', 'mcerb'));
                if (self::is_private((int) $id)) {
                    echo ' <span class="post-state">' . esc_html__('Private', 'mcerb') . '</span>';
                }
            } elseif ($col === 'mcerb_fee') {
                $fee = (float) get_post_meta($id, '_mcerb_fee', true);
                echo $fee ? esc_html(MCERB_Frontend::money($fee)) : '';
            }
        }, 10, 2);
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
            'private' => (bool) $m('private', 0),
            'fee' => (float) $m('fee', 0),
        ];
    }

    /** Private events are never shown to Guests and sell nothing; they still hold Room time. */
    public static function is_private(int $id): bool {
        return (bool) get_post_meta($id, '_mcerb_private', true);
    }

    /** First part of an Event's address: the Event page's parent page, else the Event page. '' without pretty permalinks. */
    public static function base(): string {
        $p = get_post((int) MCERB_Settings::get('event_page_id'));
        if (!$p || $p->post_status !== 'publish' || !get_option('permalink_structure')) {
            return '';
        }
        return get_page_uri($p->post_parent ?: $p);
    }

    /** /events/{slug}/ and /events/{slug}/{2026-12-19 or 2026-12-19-1600}/ show the Event page. */
    public static function rewrite() {
        $page = (int) MCERB_Settings::get('event_page_id');
        $base = self::base();
        if ($base) {
            $own = $page && get_post($page)->post_parent ? '|' . preg_quote(get_post_field('post_name', $page), '#') : ''; // the Event page itself
            $b = '^' . preg_quote($base, '#') . '/(?!(?:page|feed' . $own . ')(?:/|$))([^/]+)'; // WordPress matches without the trailing slash
            add_rewrite_rule($b . '/(\d{4}-\d{2}-\d{2}(?:-\d{4})?)/?$', 'index.php?page_id=' . $page . '&mcerb_event=$matches[1]&mcerb_date=$matches[2]', 'top');
            add_rewrite_rule($b . '/?$', 'index.php?page_id=' . $page . '&mcerb_event=$matches[1]', 'top');
        }
        $sig = $base . '|' . $page . '|' . MCERB_VERSION; // an upload of a new version runs no activation hook
        if (get_option('mcerb_rewrite') !== $sig) {
            flush_rewrite_rules(false);
            update_option('mcerb_rewrite', $sig, true);
        }
    }

    public static function url(int $event_id, int $date_id = 0): string {
        $slug = (string) get_post_field('post_name', $event_id);
        $base = self::base();
        if (!$base || !$slug) {
            $page = (int) MCERB_Settings::get('event_page_id');
            $args = ['event' => $event_id] + ($date_id ? ['date' => $date_id] : []);
            return add_query_arg($args, $page ? get_permalink($page) : home_url('/'));
        }
        $d = $date_id ? self::date($date_id) : null;
        $tail = $d && $d['event_id'] === $event_id ? '/' . self::date_slug($d) : '';
        return home_url(user_trailingslashit('/' . $base . '/' . $slug . $tail));
    }

    /** "2026-12-19", or "2026-12-19-1600" when the Event has two dates that day. In the site's time zone. */
    public static function date_slug(array $d): string {
        $day = wp_date('Y-m-d', $d['start']);
        $n = 0;
        foreach (self::dates($d['event_id']) as $x) {
            $n += wp_date('Y-m-d', $x['start']) === $day ? 1 : 0;
        }
        return $n > 1 ? $day . '-' . wp_date('Hi', $d['start']) : $day;
    }

    /** The Event date an address names: the one at that time, else the first that day; 0 when none. */
    public static function find_date(int $event_id, string $slug): int {
        foreach (self::dates($event_id) as $d) {
            $day = wp_date('Y-m-d', $d['start']);
            if ($slug === $day || $slug === $day . '-' . wp_date('Hi', $d['start'])) {
                return $d['id'];
            }
        }
        return 0;
    }

    public static function by_slug(string $slug): int {
        $ids = get_posts(['name' => sanitize_title($slug), 'post_type' => self::TYPE, 'post_status' => 'publish', 'numberposts' => 1, 'fields' => 'ids']);
        return $ids ? (int) $ids[0] : 0;
    }

    /** Old ?event=ID&date=ID links move to the Event's address for good. Pay links stay where they are. */
    public static function old_links() {
        if (empty($_GET['event']) || !empty($_GET['mcerb_pay']) || get_query_var('mcerb_event') || !is_page((int) MCERB_Settings::get('event_page_id'))) {
            return;
        }
        $id = absint($_GET['event']);
        if (get_post_type($id) !== self::TYPE || get_post_status($id) !== 'publish' || self::is_private($id)) {
            return;
        }
        $to = self::url($id, isset($_GET['date']) ? absint($_GET['date']) : 0);
        if (strpos($to, 'event=') === false) {
            wp_safe_redirect($to, 301);
            exit;
        }
    }

    /** The Event's address under its title: the slug can be edited there, with a View link once published. */
    public static function address_box(WP_Post $post) {
        if ($post->post_type !== self::TYPE) {
            return;
        }
        $base = self::base();
        echo '<p style="margin:10px 0 0">';
        if (!$base) {
            echo esc_html__('Choose the Event page in Bookings > Settings to give each Event its own address.', 'mcerb') . '</p>';
            return;
        }
        printf('<label for="mcerb-slug"><strong>%1$s</strong></label> %2$s<input id="mcerb-slug" name="post_name" value="%3$s" placeholder="%4$s" style="width:18em">/ ',
            esc_html__('Address:', 'mcerb'), esc_html(home_url('/' . $base . '/')), esc_attr($post->post_name), esc_attr__('made from the title', 'mcerb'));
        if (self::is_private($post->ID)) {
            echo esc_html__('Private events have no public page.', 'mcerb');
        } elseif ($post->post_status === 'publish' && $post->post_name) {
            printf('<a class="button button-small" href="%s" target="_blank">%s</a>', esc_url(self::url($post->ID)), esc_html__('View', 'mcerb'));
        }
        echo '</p>';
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
            if (self::is_private((int) $r['event_id'])) {
                continue;
            }
            if ($category === '' || has_term($category, self::TAX, (int) $r['event_id'])) {
                $out[] = self::date_row($r);
            }
        }
        return $out;
    }

    /** Ended events (every date over) of published public Events: each one's last date, most recent first. */
    public static function ended(string $category = '', int $limit = 200): array {
        global $wpdb;
        $t = MCERB_Schema::dates_table();
        $rows = $wpdb->get_results($wpdb->prepare(
            "SELECT d.* FROM $t d JOIN {$wpdb->posts} p ON p.ID = d.event_id
             WHERE p.post_type = %s AND p.post_status = 'publish'
               AND d.id = (SELECT d2.id FROM $t d2 WHERE d2.event_id = d.event_id ORDER BY d2.ends_at DESC LIMIT 1)
               AND d.ends_at <= %s ORDER BY d.starts_at DESC LIMIT %d",
            self::TYPE, MCERB_Bookings::utc(time()), $limit
        ), ARRAY_A); // phpcs:ignore WordPress.DB.PreparedSQL
        $out = [];
        foreach ($rows as $r) {
            if (!self::is_private((int) $r['event_id']) && ($category === '' || has_term($category, self::TAX, (int) $r['event_id']))) {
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
        $row = function ($name, $d = null, $locked = false, $sold = 0) {
            $date = $d ? wp_date('Y-m-d', $d['start']) : '';
            $from = $d ? wp_date('H:i', $d['start']) : '';
            $to = $d ? wp_date('H:i', $d['end']) : '';
            $dis = $locked ? ' disabled' : '';
            $out = sprintf('<tr class="mcerb-row"><td><input type="date" name="%1$s[date]" value="%2$s" aria-label="%5$s"%8$s></td><td><input type="time" name="%1$s[from]" value="%3$s" aria-label="%6$s"%8$s></td><td><input type="time" name="%1$s[to]" value="%4$s" aria-label="%7$s"%8$s></td>',
                esc_attr($name), esc_attr($date), esc_attr($from), esc_attr($to), esc_attr__('Date', 'mcerb'), esc_attr__('Starts', 'mcerb'), esc_attr__('Ends', 'mcerb'), $dis);
            $out .= '<td>' . ($d ? (int) $sold : '') . '</td><td>';
            if ($locked) {
                $out .= '<span class="description">' . esc_html($d['end'] < time() ? __('Over', 'mcerb') : __('Has purchases', 'mcerb')) . '</span>';
            } elseif ($d) {
                $out .= sprintf('<label><input type="checkbox" name="mcerb_remove[]" value="%d"> %s</label>', $d['id'], esc_html__('Remove', 'mcerb'));
            } else {
                $out .= '<button type="button" class="button-link mcerb-row-remove">' . esc_html__('Remove', 'mcerb') . '</button>';
            }
            return $out . '</td></tr>';
        };
        echo '<table class="widefat mcerb-rows"><thead><tr><th>' . esc_html__('Date', 'mcerb') . '</th><th>' . esc_html__('Starts', 'mcerb') . '</th><th>' . esc_html__('Ends', 'mcerb') . '</th><th>' . esc_html__('Persons sold', 'mcerb') . '</th><th><span class="screen-reader-text">' . esc_html__('Remove', 'mcerb') . '</span></th></tr></thead><tbody id="mcerb-dates">';
        $dates = self::dates($post->ID);
        foreach ($dates as $d) {
            $sold = array_sum(self::sold($d['id']));
            echo $row('mcerb_dates[' . $d['id'] . ']', $d, $sold > 0 || $d['end'] < time(), $sold); // phpcs:ignore WordPress.Security.EscapeOutput -- escaped above
        }
        if (!$dates) {
            echo $row('mcerb_new[0]'); // phpcs:ignore WordPress.Security.EscapeOutput -- escaped above
        }
        echo '</tbody></table>';
        printf('<template id="mcerb-date-row">%s</template><p><button type="button" class="button mcerb-row-add" data-tpl="mcerb-date-row" data-into="mcerb-dates">+ %s</button></p>',
            $row('mcerb_new[__i__]'), esc_html__('Add date', 'mcerb')); // phpcs:ignore WordPress.Security.EscapeOutput -- escaped above
        echo '<details class="mcerb-repeat"><summary>' . esc_html__('Repeat weekly…', 'mcerb') . '</summary><p>';
        foreach (MCERB_Rooms::DAYS as $n => $day) {
            printf('<label style="margin-right:12px"><input type="checkbox" name="mcerb_repeat[days][]" value="%d"> %s</label>', $n, esc_html(substr($day, 0, 3)));
        }
        printf('</p><p><label>%s <input type="date" name="mcerb_repeat[from]"></label> <label>%s <input type="date" name="mcerb_repeat[until]"></label></p><p><label>%s <input type="time" name="mcerb_repeat[start]"></label> <label>%s <input type="time" name="mcerb_repeat[end]"></label></p><p class="description">%s</p></details>',
            esc_html__('From', 'mcerb'), esc_html__('until', 'mcerb'), esc_html__('Starts', 'mcerb'), esc_html__('Ends', 'mcerb'), esc_html__('Adds a date on each ticked day between the two dates when you save.', 'mcerb'));
        self::rows_script();
    }

    public static function tickets_box(WP_Post $post) {
        $c = self::config($post->ID);
        $row = function ($i, $t) {
            return sprintf('<tr class="mcerb-row"><td><input type="hidden" name="mcerb_tickets[%1$s][id]" value="%2$s"><input type="text" class="widefat" name="mcerb_tickets[%1$s][name]" value="%3$s" placeholder="%6$s" aria-label="%6$s"></td><td><input type="number" min="0" step="0.01" name="mcerb_tickets[%1$s][price]" value="%4$s" aria-label="%7$s"></td><td><input type="number" min="0" step="1" name="mcerb_tickets[%1$s][stock]" value="%5$s" placeholder="%9$s" aria-label="%8$s"></td><td><button type="button" class="button-link mcerb-row-remove">%10$s</button></td></tr>',
                esc_attr((string) $i), esc_attr($t['id']), esc_attr($t['name']), esc_attr((string) $t['price']), esc_attr($t['stock'] ? (string) $t['stock'] : ''),
                esc_attr__('Ticket type', 'mcerb'), esc_attr__('Price per Person', 'mcerb'), esc_attr__('Stock per date', 'mcerb'), esc_attr__('No limit', 'mcerb'), esc_html__('Remove', 'mcerb'));
        };
        $empty = ['id' => '', 'name' => '', 'price' => '', 'stock' => 0];
        $rows = array_values($c['tickets']) ?: [$empty];
        echo '<p class="description">' . esc_html__('Each Ticket type is priced per Person. A price of 0 confirms straight away.', 'mcerb') . '</p>';
        echo '<table class="widefat mcerb-rows"><thead><tr><th>' . esc_html__('Ticket type', 'mcerb') . '</th><th>' . esc_html(sprintf(__('Price per Person (%s)', 'mcerb'), MCERB_Settings::get('currency'))) . '</th><th>' . esc_html__('Stock per date', 'mcerb') . '</th><th><span class="screen-reader-text">' . esc_html__('Remove', 'mcerb') . '</span></th></tr></thead><tbody id="mcerb-tickets">';
        foreach ($rows as $i => $t) {
            echo $row($i, $t); // phpcs:ignore WordPress.Security.EscapeOutput -- escaped above
        }
        echo '</tbody></table>';
        printf('<template id="mcerb-ticket-row">%s</template><p><button type="button" class="button mcerb-row-add" data-tpl="mcerb-ticket-row" data-into="mcerb-tickets">+ %s</button></p>',
            $row('__i__', $empty), esc_html__('Add ticket type', 'mcerb')); // phpcs:ignore WordPress.Security.EscapeOutput -- escaped above
        printf('<p><label><strong>%s</strong> <input type="number" min="0" step="1" name="mcerb_cap" value="%s" placeholder="%s"></label></p>',
            esc_html__('Persons per date', 'mcerb'), esc_attr($c['cap'] ? (string) $c['cap'] : ''), esc_attr__('No cap', 'mcerb'));
    }

    /** "+ Add" copies a template row (with a fresh index); "Remove" drops an unsaved row. */
    private static function rows_script() {
        ?>
        <style>.mcerb-rows td{vertical-align:middle}.mcerb-rows input[type=number]{width:110px}.mcerb-repeat{margin-top:8px}.mcerb-repeat summary{cursor:pointer;color:#2271b1}</style>
        <script>
        document.addEventListener('click', function (e) {
          var add = e.target.closest('.mcerb-row-add'), rm = e.target.closest('.mcerb-row-remove');
          if (add) {
            var html = document.getElementById(add.dataset.tpl).innerHTML.replace(/__i__/g, 'n' + Date.now());
            var body = document.getElementById(add.dataset.into);
            body.insertAdjacentHTML('beforeend', html);
            body.lastElementChild.querySelector('input:not([type=hidden])').focus();
          } else if (rm) {
            var tr = rm.closest('tr'), body2 = tr.parentNode;
            tr.remove();
            if (body2.id === 'mcerb-tickets' && !body2.children.length) document.querySelector('[data-into="mcerb-tickets"]').click();
          }
        });
        </script>
        <?php
    }

    public static function private_box(WP_Post $post) {
        $c = self::config($post->ID);
        printf('<p><label><input type="checkbox" name="mcerb_private" value="1" %s> <strong>%s</strong></label><br><span class="description">%s</span></p>',
            checked($c['private'], true, false), esc_html__('Private event', 'mcerb'), esc_html__('Hidden from Guests and sells no tickets. Its Rooms still show as Unavailable.', 'mcerb'));
        printf('<p><label for="mcerb-fee"><strong>%s</strong></label><br><input id="mcerb-fee" type="number" min="0" step="0.01" name="mcerb_fee" value="%s" style="width:100%%"><br><span class="description">%s</span></p>',
            esc_html(sprintf(__('Event fee (%s)', 'mcerb'), MCERB_Settings::get('currency'))), esc_attr($c['fee'] ? (string) $c['fee'] : ''), esc_html__('Optional. What the host pays the venue. Only admins see it.', 'mcerb'));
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
            'private' => !empty($in['mcerb_private']),
            'fee' => $in['mcerb_fee'] ?? 0,
            'rooms' => (array) ($in['mcerb_rooms'] ?? []),
            'remove' => (array) ($in['mcerb_remove'] ?? []),
            'edit' => (array) ($in['mcerb_dates'] ?? []),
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
        update_post_meta($id, '_mcerb_private', empty($in['private']) ? 0 : 1);
        update_post_meta($id, '_mcerb_fee', max(0, round((float) ($in['fee'] ?? 0), 2)));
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
        // Changed times on saved dates keep the row (and its id); a date with purchases or already over is left alone
        foreach ((array) ($in['edit'] ?? []) as $date_id => $e) {
            $d = self::date((int) $date_id);
            if (!$d || $d['event_id'] !== $id || $d['end'] < time() || array_sum(self::sold($d['id']))) {
                continue;
            }
            $start = $at((string) ($e['date'] ?? ''), (string) ($e['from'] ?? ''));
            $end = $at((string) ($e['date'] ?? ''), (string) ($e['to'] ?? ''));
            if ($start && $end > $start && ($start !== $d['start'] || $end !== $d['end'])) {
                $wpdb->update(MCERB_Schema::dates_table(), ['starts_at' => MCERB_Bookings::utc($start), 'ends_at' => MCERB_Bookings::utc($end)], ['id' => $d['id']]);
            } elseif (!$start || $end <= $start) {
                MCERB_Units::notice(sprintf(__('%s kept its old time: a date needs a start and an end after it.', 'mcerb'), self::when($d)));
            }
        }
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
