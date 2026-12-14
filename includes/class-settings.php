<?php
defined('ABSPATH') || exit;

/** One option array, edited on the Bookings > Settings screen. */
class MCERB_Settings {
    const OPTION = 'mcerb_settings';

    public static function defaults(): array {
        return [
            'ref_prefix'        => 'BK',
            'currency'          => '₱',
            'hold_hours'        => 24,
            'ahead_days'        => 60,
            'lead_minutes'      => 120,
            'book_page_id'      => 0,
            'event_page_id'     => 0,
            'max_persons'       => 10,
            'gcash_name'        => '',
            'gcash_number'      => '',
            'bank_name'         => '',
            'bank_account_name' => '',
            'bank_account_no'   => '',
            'gcash_qr_id'       => 0,
            'bank_qr_id'        => 0,
        ];
    }

    public static function get(string $key = '') {
        $s = wp_parse_args((array) get_option(self::OPTION, []), self::defaults());
        return $key === '' ? $s : ($s[$key] ?? null);
    }

    public static function init() {
        add_action('admin_init', function () {
            register_setting('mcerb_settings', self::OPTION, ['sanitize_callback' => [__CLASS__, 'sanitize']]);
        });
    }

    public static function sanitize($in): array {
        $in = (array) $in;
        $out = [];
        foreach (self::defaults() as $k => $v) {
            $val = $in[$k] ?? $v;
            $out[$k] = is_int($v) ? max(0, (int) $val) : sanitize_text_field((string) $val);
        }
        $out['ref_prefix'] = strtoupper(preg_replace('/[^A-Za-z0-9]/', '', $out['ref_prefix'])) ?: 'BK';
        $out['hold_hours'] = max(1, $out['hold_hours']);
        $out['ahead_days'] = max(1, $out['ahead_days']);
        $out['max_persons'] = max(1, $out['max_persons']);
        foreach (['gcash_qr_id', 'bank_qr_id'] as $k) {
            $out[$k] = wp_attachment_is_image($out[$k]) ? $out[$k] : 0;
        }
        return $out;
    }

    public static function render_page() {
        $s = self::get();
        $f = function ($key, $label, $type = 'text', $help = '') use ($s) {
            printf('<tr><th scope="row"><label for="mcerb-%1$s">%2$s</label></th><td><input id="mcerb-%1$s" name="%3$s[%1$s]" type="%4$s" value="%5$s" class="regular-text">%6$s</td></tr>',
                esc_attr($key), esc_html($label), esc_attr(self::OPTION), esc_attr($type), esc_attr($s[$key]),
                $help ? '<p class="description">' . esc_html($help) . '</p>' : '');
        };
        echo '<div class="wrap"><h1>' . esc_html__('Booking settings', 'mcerb') . '</h1><form method="post" action="options.php">';
        settings_fields('mcerb_settings');
        echo '<h2>' . esc_html__('Bookings', 'mcerb') . '</h2><table class="form-table">';
        $f('ref_prefix', __('Reference prefix', 'mcerb'), 'text', __('Room bookings get references like PREFIX-R-0001, Event purchases PREFIX-E-0001.', 'mcerb'));
        $f('currency', __('Currency symbol', 'mcerb'));
        $f('hold_hours', __('Hold (hours)', 'mcerb'), 'number', __('How long a place is kept while waiting for payment. It always ends 1 hour before the start.', 'mcerb'));
        $f('ahead_days', __('Book up to (days ahead)', 'mcerb'), 'number');
        $f('lead_minutes', __('Book at least (minutes before the start)', 'mcerb'), 'number');
        echo '<tr><th scope="row"><label for="mcerb-book_page_id">' . esc_html__('Booking page', 'mcerb') . '</label></th><td>';
        wp_dropdown_pages(['name' => self::OPTION . '[book_page_id]', 'id' => 'mcerb-book_page_id', 'selected' => (int) $s['book_page_id'], 'show_option_none' => __('Choose the page with the booking calendar', 'mcerb'), 'option_none_value' => 0]);
        echo '</td></tr><tr><th scope="row"><label for="mcerb-event_page_id">' . esc_html__('Event page', 'mcerb') . '</label></th><td>';
        wp_dropdown_pages(['name' => self::OPTION . '[event_page_id]', 'id' => 'mcerb-event_page_id', 'selected' => (int) $s['event_page_id'], 'show_option_none' => __('Choose the page with the Event tickets', 'mcerb'), 'option_none_value' => 0]);
        echo '</td></tr>';
        $f('max_persons', __('Persons per Event purchase (most)', 'mcerb'), 'number');
        echo '</table><h2>' . esc_html__('Payment details shown to Guests', 'mcerb') . '</h2><table class="form-table">';
        $f('gcash_name', __('GCash account name', 'mcerb'));
        $f('gcash_number', __('GCash number', 'mcerb'));
        $f('bank_name', __('Bank', 'mcerb'));
        $f('bank_account_name', __('Bank account name', 'mcerb'));
        $f('bank_account_no', __('Bank account number', 'mcerb'));
        wp_enqueue_media();
        foreach (['gcash_qr_id' => __('GCash QR code', 'mcerb'), 'bank_qr_id' => __('Bank QR code', 'mcerb')] as $key => $label) {
            $img = $s[$key] ? wp_get_attachment_image_url((int) $s[$key], 'medium') : '';
            printf('<tr><th scope="row">%1$s</th><td class="mcerb-qr-pick"><input type="hidden" name="%2$s[%3$s]" value="%4$d"><img src="%5$s" alt="" style="display:%6$s;max-width:180px;height:auto;margin-bottom:8px"><br><button type="button" class="button mcerb-qr-choose">%7$s</button> <button type="button" class="button-link mcerb-qr-remove" style="display:%6$s">%8$s</button><p class="description">%9$s</p></td></tr>',
                esc_html($label), esc_attr(self::OPTION), esc_attr($key), (int) $s[$key], esc_url((string) $img), $img ? 'inline-block' : 'none',
                esc_html__('Choose QR image', 'mcerb'), esc_html__('Remove', 'mcerb'), esc_html__('Guests see it on the pay page and can save it to scan in their app.', 'mcerb'));
        }
        echo '</table>';
        ?>
        <script>
        window.addEventListener('load', function () {
          document.querySelectorAll('.mcerb-qr-pick').forEach(function (cell) {
            var input = cell.querySelector('input'), img = cell.querySelector('img'), rm = cell.querySelector('.mcerb-qr-remove'), frame;
            cell.querySelector('.mcerb-qr-choose').addEventListener('click', function () {
              frame = frame || wp.media({ title: <?php echo wp_json_encode(__('Choose QR image', 'mcerb')); ?>, library: { type: 'image' }, multiple: false });
              frame.off('select').on('select', function () {
                var a = frame.state().get('selection').first().toJSON();
                input.value = a.id; img.src = (a.sizes && a.sizes.medium ? a.sizes.medium : a).url;
                img.style.display = rm.style.display = 'inline-block';
              });
              frame.open();
            });
            rm.addEventListener('click', function () { input.value = 0; img.style.display = rm.style.display = 'none'; });
          });
        });
        </script>
        <?php
        submit_button();
        echo '</form></div>';
    }
}
