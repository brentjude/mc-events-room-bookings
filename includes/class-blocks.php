<?php
defined('ABSPATH') || exit;

/** Blocks: Hours an admin closes on purpose. The title is a note only admins see; Guests see "Unavailable". */
class MCERB_Blocks {
    const TYPE = 'mcerb_block';

    public static function init() {
        add_action('init', [__CLASS__, 'register']);
        add_action('add_meta_boxes_' . self::TYPE, function () {
            add_meta_box('mcerb-block', __('When and where', 'mcerb'), [__CLASS__, 'box'], self::TYPE, 'normal', 'high');
        });
        add_action('save_post_' . self::TYPE, [__CLASS__, 'save'], 10, 2);
        add_action('transition_post_status', function ($new, $old, $post) {
            // the edit screen's own save syncs right after, with the new settings; this covers trash, quick edit and schedules
            if ($post->post_type === self::TYPE && $new !== $old && empty($_POST['mcerb_block_nonce'])) {
                self::sync((int) $post->ID);
            }
        }, 10, 3);
        add_action('before_delete_post', function ($id) {
            if (get_post_type($id) === self::TYPE) {
                MCERB_Units::release('block', (int) $id);
            }
        });
        add_filter('enter_title_here', function ($t, $post) {
            return $post->post_type === self::TYPE ? __('Note for admins, e.g. Private birthday', 'mcerb') : $t;
        }, 10, 2);
    }

    public static function register() {
        register_post_type(self::TYPE, [
            'labels' => ['name' => __('Blocks', 'mcerb'), 'singular_name' => __('Block', 'mcerb'), 'add_new_item' => __('Add block', 'mcerb'), 'edit_item' => __('Edit block', 'mcerb')],
            'public' => false,
            'show_ui' => true,
            'show_in_menu' => 'mcerb',
            'supports' => ['title'],
            'capability_type' => 'post',
            'capabilities' => ['edit_posts' => 'manage_options', 'edit_others_posts' => 'manage_options', 'publish_posts' => 'manage_options', 'delete_posts' => 'manage_options'],
            'map_meta_cap' => true,
        ]);
    }

    /** [start, end] timestamps, or null when not set. Empty times mean the whole day. */
    public static function span(int $id) {
        $date = (string) get_post_meta($id, '_mcerb_date', true);
        $from = (string) get_post_meta($id, '_mcerb_from', true) ?: '00:00';
        $to = (string) get_post_meta($id, '_mcerb_to', true);
        $tz = wp_timezone();
        $start = DateTimeImmutable::createFromFormat('!Y-m-d H:i', "$date $from", $tz);
        if (!$start) {
            return null;
        }
        $end = $to ? DateTimeImmutable::createFromFormat('!Y-m-d H:i', "$date $to", $tz) : $start->setTime(0, 0)->modify('+1 day');
        return $end && $end > $start ? [$start->getTimestamp(), $end->getTimestamp()] : null;
    }

    public static function box(WP_Post $post) {
        wp_nonce_field('mcerb_block', 'mcerb_block_nonce');
        $rooms = array_map('intval', (array) get_post_meta($post->ID, '_mcerb_rooms', true));
        printf('<p><label>%s <input type="date" name="mcerb_date" value="%s" required></label> <label>%s <input type="time" name="mcerb_from" value="%s"></label> <label>%s <input type="time" name="mcerb_to" value="%s"></label></p><p class="description">%s</p>',
            esc_html__('Date', 'mcerb'), esc_attr(get_post_meta($post->ID, '_mcerb_date', true)),
            esc_html__('From', 'mcerb'), esc_attr(get_post_meta($post->ID, '_mcerb_from', true)),
            esc_html__('to', 'mcerb'), esc_attr(get_post_meta($post->ID, '_mcerb_to', true)),
            esc_html__('Leave both times empty to block the whole day.', 'mcerb'));
        echo '<p>' . esc_html__('Rooms (none ticked: all):', 'mcerb') . '</p>';
        foreach (MCERB_Rooms::all() as $r) {
            printf('<label style="display:block"><input type="checkbox" name="mcerb_rooms[]" value="%d" %s> %s</label>', $r['id'], checked(in_array($r['id'], $rooms, true), true, false), esc_html($r['name']));
        }
    }

    public static function save(int $id, WP_Post $post) {
        if (!isset($_POST['mcerb_block_nonce']) || !wp_verify_nonce(sanitize_key($_POST['mcerb_block_nonce']), 'mcerb_block')
            || (defined('DOING_AUTOSAVE') && DOING_AUTOSAVE) || !current_user_can('manage_options')) {
            return;
        }
        $in = wp_unslash($_POST);
        self::store($id, (string) ($in['mcerb_date'] ?? ''), (string) ($in['mcerb_from'] ?? ''), (string) ($in['mcerb_to'] ?? ''), (array) ($in['mcerb_rooms'] ?? []));
    }

    /** Saves a Block's date, times and Rooms, then claims its units. */
    public static function store(int $id, string $date, string $from, string $to, array $rooms) {
        $time = function ($v) {
            return preg_match('/^([01]\d|2[0-3]):[0-5]\d$/', $v) ? $v : '';
        };
        update_post_meta($id, '_mcerb_date', preg_match('/^\d{4}-\d{2}-\d{2}$/', $date) ? $date : '');
        update_post_meta($id, '_mcerb_from', $time($from));
        update_post_meta($id, '_mcerb_to', $time($to));
        update_post_meta($id, '_mcerb_rooms', array_values(array_filter(array_map('intval', $rooms))));
        self::sync($id);
    }

    /** A published Block with a valid span holds its Rooms' units; anything else holds none. */
    public static function sync(int $id) {
        $span = self::span($id);
        if (get_post_status($id) !== 'publish' || !$span) {
            MCERB_Units::release('block', $id);
            if (get_post_status($id) === 'publish' && !$span) {
                MCERB_Units::notice(__('This Block needs a date, and an end after the start. It blocks nothing yet.', 'mcerb'));
            }
            return;
        }
        $rooms = array_filter(array_map('intval', (array) get_post_meta($id, '_mcerb_rooms', true))) ?: array_column(MCERB_Rooms::all(), 'id');
        $clash = MCERB_Units::replace('block', $id, $rooms, $span[0], $span[1]);
        if ($clash) {
            MCERB_Units::notice(sprintf(__('This Block blocks nothing yet. %s Move or decline that first, or pick other times.', 'mcerb'), $clash));
        }
    }
}
