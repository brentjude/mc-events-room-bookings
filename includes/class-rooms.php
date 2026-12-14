<?php
defined('ABSPATH') || exit;

/** Rooms are a private post type with one settings box. */
class MCERB_Rooms {
    const TYPE = 'mcerb_room';
    const DAYS = [1 => 'Monday', 2 => 'Tuesday', 3 => 'Wednesday', 4 => 'Thursday', 5 => 'Friday', 6 => 'Saturday', 0 => 'Sunday'];

    public static function init() {
        add_action('init', [__CLASS__, 'register']);
        add_action('add_meta_boxes_' . self::TYPE, function () {
            add_meta_box('mcerb-room', __('Room settings', 'mcerb'), [__CLASS__, 'box'], self::TYPE, 'normal', 'high');
        });
        add_action('save_post_' . self::TYPE, [__CLASS__, 'save'], 10, 2);
    }

    public static function register() {
        register_post_type(self::TYPE, [
            'labels' => ['name' => __('Rooms', 'mcerb'), 'singular_name' => __('Room', 'mcerb'), 'add_new_item' => __('Add room', 'mcerb'), 'edit_item' => __('Edit room', 'mcerb')],
            'public' => false,
            'show_ui' => true,
            'show_in_menu' => 'mcerb',
            'supports' => ['title'],
            'capability_type' => 'post',
            'capabilities' => ['edit_posts' => 'manage_options', 'edit_others_posts' => 'manage_options', 'publish_posts' => 'manage_options', 'delete_posts' => 'manage_options'],
            'map_meta_cap' => true,
        ]);
    }

    /** Settings of one Room, in the shape MCERB_Availability expects plus price and seats. */
    public static function config(int $id): array {
        $m = function ($k, $d) use ($id) {
            $v = get_post_meta($id, '_mcerb_' . $k, true);
            return $v === '' ? $d : $v;
        };
        $hours = $m('hours', null);
        if (!is_array($hours)) {
            $hours = array_fill(0, 7, ['09:00', '21:00']);
        }
        return [
            'id'           => $id,
            'name'         => get_the_title($id),
            'seats'        => (int) $m('seats', 0),
            'price'        => (float) $m('price', 0),
            'credit'       => (bool) $m('credit', 1),
            'min_hours'    => max(1, (int) $m('min_hours', 1)),
            'start_minute' => (int) $m('start_minute', 0) === 30 ? 30 : 0,
            'hours'        => $hours,
            'blocked'      => (array) $m('blocked', []),
        ];
    }

    /** Published Rooms, oldest first. */
    public static function all(): array {
        $ids = get_posts(['post_type' => self::TYPE, 'post_status' => 'publish', 'numberposts' => 50, 'orderby' => 'date', 'order' => 'ASC', 'fields' => 'ids']);
        return array_map([__CLASS__, 'config'], $ids);
    }

    public static function box(WP_Post $post) {
        $c = self::config($post->ID);
        wp_nonce_field('mcerb_room', 'mcerb_room_nonce');
        $num = function ($k, $label, $step = '1') use ($c) {
            printf('<p><label>%s<br><input type="number" min="0" step="%s" name="mcerb[%s]" value="%s"></label></p>', esc_html($label), esc_attr($step), esc_attr($k), esc_attr($c[$k]));
        };
        $num('seats', __('Seats', 'mcerb'));
        $num('price', __('Price per hour', 'mcerb'), '0.01');
        $num('min_hours', __('Minimum hours per booking', 'mcerb'));
        printf('<p><label><input type="checkbox" name="mcerb[credit]" value="1" %s> %s</label></p>', checked($c['credit'], true, false), esc_html__('The amount paid is credit for food and drinks', 'mcerb'));
        printf('<p><label>%s<br><select name="mcerb[start_minute]"><option value="0" %s>%s</option><option value="30" %s>%s</option></select></label></p>',
            esc_html__('Hours start', 'mcerb'), selected($c['start_minute'], 0, false), esc_html__('on the hour (9:00)', 'mcerb'), selected($c['start_minute'], 30, false), esc_html__('on the half hour (9:30)', 'mcerb'));
        echo '<h4>' . esc_html__('Open hours', 'mcerb') . '</h4><table>';
        foreach (self::DAYS as $d => $name) {
            $span = $c['hours'][$d] ?? null;
            printf('<tr><th style="text-align:left;padding-right:12px">%1$s</th><td><label><input type="checkbox" name="mcerb[closed][%2$d]" value="1" %3$s> %4$s</label></td><td><input type="time" name="mcerb[open][%2$d]" value="%5$s"> to <input type="time" name="mcerb[close][%2$d]" value="%6$s"></td></tr>',
                esc_html($name), $d, checked(!$span, true, false), esc_html__('Closed', 'mcerb'), esc_attr($span[0] ?? '09:00'), esc_attr($span[1] ?? '21:00'));
        }
        echo '</table><h4>' . esc_html__('Closed dates', 'mcerb') . '</h4>';
        printf('<p><textarea name="mcerb[blocked]" rows="4" cols="30" placeholder="2026-12-25">%s</textarea><br><span class="description">%s</span></p>',
            esc_textarea(implode("\n", $c['blocked'])), esc_html__('One date per line, as YYYY-MM-DD.', 'mcerb'));
    }

    public static function save(int $id, WP_Post $post) {
        if (!isset($_POST['mcerb_room_nonce']) || !wp_verify_nonce(sanitize_key($_POST['mcerb_room_nonce']), 'mcerb_room')
            || (defined('DOING_AUTOSAVE') && DOING_AUTOSAVE) || !current_user_can('manage_options')) {
            return;
        }
        $in = wp_unslash((array) ($_POST['mcerb'] ?? []));
        $time = function ($v, $d) {
            return preg_match('/^([01]\d|2[0-3]):[0-5]\d$/', (string) $v) ? (string) $v : $d;
        };
        $hours = [];
        foreach (array_keys(self::DAYS) as $d) {
            $open = $time($in['open'][$d] ?? '', '09:00');
            $close = $time($in['close'][$d] ?? '', '21:00');
            $hours[$d] = !empty($in['closed'][$d]) || $close <= $open ? null : [$open, $close];
        }
        ksort($hours);
        $blocked = array_values(array_filter(array_map('trim', preg_split('/\R/', (string) ($in['blocked'] ?? ''))), function ($d) {
            $dt = DateTime::createFromFormat('!Y-m-d', $d);
            return $dt && $dt->format('Y-m-d') === $d;
        }));
        update_post_meta($id, '_mcerb_seats', max(0, (int) ($in['seats'] ?? 0)));
        update_post_meta($id, '_mcerb_price', max(0, round((float) ($in['price'] ?? 0), 2)));
        update_post_meta($id, '_mcerb_min_hours', max(1, (int) ($in['min_hours'] ?? 1)));
        update_post_meta($id, '_mcerb_credit', empty($in['credit']) ? 0 : 1);
        update_post_meta($id, '_mcerb_start_minute', (int) ($in['start_minute'] ?? 0) === 30 ? 30 : 0);
        update_post_meta($id, '_mcerb_hours', $hours);
        update_post_meta($id, '_mcerb_blocked', $blocked);
    }
}
