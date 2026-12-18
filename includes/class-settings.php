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
            'account_page_id'   => 0,
            'max_persons'       => 10,
            'gcash_name'        => '',
            'gcash_number'      => '',
            'bank_name'         => '',
            'bank_account_name' => '',
            'bank_account_no'   => '',
            'gcash_qr_id'       => 0,
            'bank_qr_id'        => 0,
            'notify_to'         => '',
            'from_name'         => '',
            'from_email'        => '',
            'mail_admin_new'    => 1,
            'mail_guest_new'    => 1,
            'mail_guest_booked' => 1,
            'mail_guest_confirmed' => 1,
            'mail_guest_declined'  => 1,
            'terms_room'        => '',
            'terms_event'       => '',
        ] + self::texts();
    }

    /**
     * The Booking emails' editable parts, as first written: t_ for Room bookings, te_ for Event purchases (ticket wording).
     * {name}, {what} and {ref} are filled in when sent.
     */
    public static function texts(): array {
        $hi = __('Hi {name},', 'mcerb') . "\n\n";
        return [
            't_received_subject'  => __('We got your booking: {ref}', 'mcerb'),
            't_received_msg'      => $hi . __('We got your booking for {what}.', 'mcerb'),
            't_received_note'     => '',
            't_booked_subject'    => __('You\'re booked: {ref}', 'mcerb'),
            't_booked_msg'        => $hi . __('You\'re booked for {what}. There\'s nothing to pay.', 'mcerb'),
            't_booked_note'       => '',
            't_confirmed_subject' => __('Booking confirmed: {ref}', 'mcerb'),
            't_confirmed_msg'     => $hi . __('We got your payment. You\'re booked for {what}.', 'mcerb'),
            't_confirmed_note'    => '',
            't_declined_subject'  => __('Booking declined: {ref}', 'mcerb'),
            't_declined_msg'      => $hi . __('We couldn\'t confirm your booking for {what}, so its place is free again. Message us if you have questions.', 'mcerb'),
            't_declined_note'     => '',
            'te_received_subject'  => __('We got your ticket order: {ref}', 'mcerb'),
            'te_received_msg'      => $hi . __('We got your ticket order for {what}.', 'mcerb'),
            'te_received_note'     => '',
            'te_booked_subject'    => __('Your tickets: {ref}', 'mcerb'),
            'te_booked_msg'        => $hi . __('You\'re going to {what}. There\'s nothing to pay.', 'mcerb'),
            'te_booked_note'       => '',
            'te_confirmed_subject' => __('Tickets confirmed: {ref}', 'mcerb'),
            'te_confirmed_msg'     => $hi . __('We got your payment. Your tickets for {what} are confirmed.', 'mcerb'),
            'te_confirmed_note'    => '',
            'te_declined_subject'  => __('Ticket order declined: {ref}', 'mcerb'),
            'te_declined_msg'      => $hi . __('We couldn\'t confirm your ticket order for {what}, so the places are free again. Message us if you have questions.', 'mcerb'),
            'te_declined_note'     => '',
        ];
    }

    /** Payment methods that have details or a QR set, keyed gcash / bank. */
    public static function methods(): array {
        $s = self::get();
        $out = [];
        if ($s['gcash_number'] || $s['gcash_qr_id']) {
            $out['gcash'] = 'GCash';
        }
        if ($s['bank_account_no'] || $s['bank_qr_id']) {
            $out['bank'] = __('Bank transfer', 'mcerb');
        }
        return $out;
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
        $now = self::get(); // each tab sends only its own fields; the rest keep their saved values
        foreach (self::defaults() as $k => $v) {
            $val = $in[$k] ?? $now[$k];
            if (strpos($k, 'terms_') === 0) { // Terms text: may be empty (no checkbox then)
                $out[$k] = trim(str_replace("\r", '', sanitize_textarea_field((string) $val)));
                continue;
            }
            if (preg_match('/^te?_/', $k)) { // email text: lines kept; an empty subject or message goes back to the first wording
                $val = str_replace("\r", '', preg_match('/_(msg|note)$/', $k) ? sanitize_textarea_field((string) $val) : sanitize_text_field((string) $val));
                $out[$k] = trim($val) === '' ? $v : $val;
                continue;
            }
            $out[$k] = is_int($v) ? max(0, (int) $val) : sanitize_text_field((string) $val);
        }
        $out['ref_prefix'] = strtoupper(preg_replace('/[^A-Za-z0-9]/', '', $out['ref_prefix'])) ?: 'BK';
        $out['hold_hours'] = max(1, $out['hold_hours']);
        $out['ahead_days'] = max(1, $out['ahead_days']);
        $out['max_persons'] = max(1, $out['max_persons']);
        foreach (['gcash_qr_id', 'bank_qr_id'] as $k) {
            $out[$k] = wp_attachment_is_image($out[$k]) ? $out[$k] : 0;
        }
        $out['notify_to'] = implode(', ', array_filter(array_map('sanitize_email', preg_split('/[\s,;]+/', $out['notify_to'])), 'is_email'));
        $out['from_email'] = is_email($out['from_email']) ? sanitize_email($out['from_email']) : '';
        return $out;
    }

    /** Where admin emails go: the Notifications list, else the site admin email. */
    public static function admin_emails(): array {
        $list = array_filter(array_map('trim', explode(',', (string) self::get('notify_to'))));
        return $list ?: [get_option('admin_email')];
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
        $tabs = ['general' => __('General', 'mcerb'), 'payment' => __('Payment', 'mcerb'), 'notifications' => __('Notifications', 'mcerb'), 'terms' => __('Terms', 'mcerb')];
        $tab = isset($_GET['tab'], $tabs[$_GET['tab']]) ? sanitize_key($_GET['tab']) : 'general';
        echo '<nav class="nav-tab-wrapper" style="margin-bottom:8px">';
        foreach ($tabs as $k => $label) {
            printf('<a href="%s" class="nav-tab%s"%s>%s</a>', esc_url(add_query_arg(['page' => 'mcerb-settings', 'tab' => $k], admin_url('admin.php'))),
                $k === $tab ? ' nav-tab-active' : '', $k === $tab ? ' aria-current="page"' : '', esc_html($label));
        }
        echo '</nav>';
        if ($tab === 'notifications') {
            $test = isset($_GET['mcerb_test']) ? sanitize_key($_GET['mcerb_test']) : '';
            if ($test) {
                printf('<div class="notice notice-%s"><p>%s</p></div>', $test === 'sent' ? 'success' : 'warning', esc_html($test === 'sent'
                    ? sprintf(__('Sent the test emails to %s. If they don\'t arrive, check your SMTP plugin\'s email log.', 'mcerb'), implode(', ', self::admin_emails()))
                    : __('There\'s no booking yet to fill the test emails with. Make one booking first.', 'mcerb')));
            }
        }
        if ($tab === 'general') :
        echo '<table class="form-table">';
        $f('ref_prefix', __('Reference prefix', 'mcerb'), 'text', __('Room bookings get references like PREFIX-R-0001, Event purchases PREFIX-E-0001.', 'mcerb'));
        $f('currency', __('Currency symbol', 'mcerb'));
        $f('hold_hours', __('Hold (hours)', 'mcerb'), 'number', __('How long a place is kept while waiting for payment. It always ends 1 hour before the start.', 'mcerb'));
        $f('ahead_days', __('Book up to (days ahead)', 'mcerb'), 'number');
        $f('lead_minutes', __('Book at least (minutes before the start)', 'mcerb'), 'number');
        echo '<tr><th scope="row"><label for="mcerb-book_page_id">' . esc_html__('Booking page', 'mcerb') . '</label></th><td>';
        wp_dropdown_pages(['name' => self::OPTION . '[book_page_id]', 'id' => 'mcerb-book_page_id', 'selected' => (int) $s['book_page_id'], 'show_option_none' => __('Choose the page with the booking calendar', 'mcerb'), 'option_none_value' => 0]);
        echo '</td></tr><tr><th scope="row"><label for="mcerb-event_page_id">' . esc_html__('Event page', 'mcerb') . '</label></th><td>';
        wp_dropdown_pages(['name' => self::OPTION . '[event_page_id]', 'id' => 'mcerb-event_page_id', 'selected' => (int) $s['event_page_id'], 'show_option_none' => __('Choose the page with the Event tickets', 'mcerb'), 'option_none_value' => 0]);
        echo '<p class="description">' . esc_html__('Events get addresses like /events/paint-your-mug/: the Event page\'s parent page, else the Event page itself, then the Event\'s slug.', 'mcerb') . '</p>';
        echo '</td></tr><tr><th scope="row"><label for="mcerb-account_page_id">' . esc_html__('My bookings page', 'mcerb') . '</label></th><td>';
        wp_dropdown_pages(['name' => self::OPTION . '[account_page_id]', 'id' => 'mcerb-account_page_id', 'selected' => (int) $s['account_page_id'], 'show_option_none' => __('The page at /my-bookings/', 'mcerb'), 'option_none_value' => 0]);
        echo '<p class="description">' . esc_html__('The page with the My bookings widget: log in, create an account, and the Guest\'s bookings.', 'mcerb') . '</p>';
        echo '</td></tr>';
        $f('max_persons', __('Persons per Event purchase (most)', 'mcerb'), 'number');
        echo '</table>';
        elseif ($tab === 'payment') :
        echo '<p>' . esc_html__('Guests choose one of the methods that has details or a QR code here.', 'mcerb') . '</p><table class="form-table">';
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
        elseif ($tab === 'terms') :
        echo '<p>' . esc_html__('Guests tick "I agree to the Terms and conditions" before they pay, or before they confirm when there\'s nothing to pay. Leave a box empty for no checkbox. Walk-ins skip it.', 'mcerb') . '</p><table class="form-table">';
        foreach (['terms_room' => __('Room booking terms', 'mcerb'), 'terms_event' => __('Event ticket terms', 'mcerb')] as $key => $label) {
            printf('<tr><th scope="row"><label for="mcerb-%1$s">%2$s</label></th><td><textarea id="mcerb-%1$s" name="%3$s[%1$s]" rows="10" class="large-text">%4$s</textarea></td></tr>',
                esc_attr($key), esc_html($label), esc_attr(self::OPTION), esc_textarea($s[$key]));
        }
        echo '</table>';
        else :
        echo '<table class="form-table">';
        $f('notify_to', __('Send admin emails to', 'mcerb'), 'text', sprintf(__('One or more addresses, separated by commas. Empty: %s', 'mcerb'), get_option('admin_email')));
        $f('from_name', __('Sender name', 'mcerb'), 'text', sprintf(__('Empty: %s', 'mcerb'), get_bloginfo('name')));
        $f('from_email', __('Sender address', 'mcerb'), 'email', __('Empty: WordPress\'s own sender. Use an address your SMTP plugin is allowed to send from.', 'mcerb'));
        printf('<tr><th scope="row">%1$s</th><td><input type="hidden" name="%2$s[mail_admin_new]" value="0"><label><input type="checkbox" name="%2$s[mail_admin_new]" value="1" %3$s> %4$s</label></td></tr>',
            esc_html__('New booking or purchase', 'mcerb'), esc_attr(self::OPTION), checked((int) $s['mail_admin_new'], 1, false), esc_html__('To the admin addresses, with a link to Waiting for payment.', 'mcerb'));
        echo '</table><p class="description">' . esc_html__('Emails go out through WordPress, so an SMTP plugin (such as FluentSMTP) on the site carries them.', 'mcerb') . '</p>';
        echo '<h2>' . esc_html__('Emails to the Guest', 'mcerb') . '</h2><p>' . esc_html__('Edit the subject, the message at the top and the note at the bottom. The Reference, date and time, total, pay link and My bookings link are added for you. Type {name}, {what} or {ref} to fill in the Guest\'s name, what they booked, and the Reference.', 'mcerb') . '</p>';
        $first = self::texts();
        $emails = [
            'received'  => [__('Booking received', 'mcerb'), __('When a Guest books and has to pay. Adds the total, the pay link and the Hold time.', 'mcerb')],
            'booked'    => [__('You\'re booked (nothing to pay)', 'mcerb'), __('When a Guest books something free. It\'s confirmed at once.', 'mcerb')],
            'confirmed' => [__('Booking confirmed', 'mcerb'), __('When you click Confirm on a booking waiting for payment.', 'mcerb')],
            'declined'  => [__('Booking declined', 'mcerb'), __('When you click Decline. The reason you type, if any, goes under the message.', 'mcerb')],
        ];
        $sets = ['t' => __('Room bookings', 'mcerb'), 'te' => __('Event purchases (tickets)', 'mcerb')];
        foreach ($sets as $pre => $set_label) {
        echo '<h2>' . esc_html($set_label) . '</h2>';
        foreach ($emails as $k => $m) {
            $sw = MCERB_Emails::SWITCHES[$k];
            $key = function ($part) use ($pre, $k) { return $pre . '_' . $k . '_' . $part; };
            $name = function ($part) use ($key) { return esc_attr(self::OPTION . '[' . $key($part) . ']'); };
            $id = $pre . '-' . $k;
            printf('<div class="mcerb-mail" data-first="%s"><h3>%s</h3><table class="form-table">', esc_attr(wp_json_encode(['subject' => $first[$key('subject')], 'msg' => $first[$key('msg')], 'note' => ''])), esc_html($m[0]));
            if ($pre === 't') { // one switch per email covers both sets
                printf('<tr><th scope="row">%1$s</th><td><input type="hidden" name="%2$s[%3$s]" value="0"><label><input type="checkbox" name="%2$s[%3$s]" value="1" %4$s> %5$s</label></td></tr>',
                    esc_html__('Send it', 'mcerb'), esc_attr(self::OPTION), esc_attr($sw), checked((int) $s[$sw], 1, false), esc_html($m[1] . ' ' . __('Also turns the Event purchase one on or off.', 'mcerb')));
            }
            printf('<tr><th scope="row"><label for="mcerb-%1$s-subject">%2$s</label></th><td><input id="mcerb-%1$s-subject" data-part="subject" name="%3$s" type="text" value="%4$s" class="large-text"></td></tr>',
                esc_attr($id), esc_html__('Subject', 'mcerb'), $name('subject'), esc_attr($s[$key('subject')]));
            printf('<tr><th scope="row"><label for="mcerb-%1$s-msg">%2$s</label></th><td><textarea id="mcerb-%1$s-msg" data-part="msg" name="%3$s" rows="4" class="large-text">%4$s</textarea></td></tr>',
                esc_attr($id), esc_html__('Message', 'mcerb'), $name('msg'), esc_textarea($s[$key('msg')]));
            printf('<tr><th scope="row"><label for="mcerb-%1$s-note">%2$s</label></th><td><textarea id="mcerb-%1$s-note" data-part="note" name="%3$s" rows="2" class="large-text" placeholder="%4$s">%5$s</textarea><p><button type="button" class="button-link mcerb-reset">%6$s</button></p></td></tr></table></div>',
                esc_attr($id), esc_html__('Note', 'mcerb'), $name('note'), esc_attr__('Optional, for example: Please arrive 10 minutes early.', 'mcerb'), esc_textarea($s[$key('note')]), esc_html__('Reset to the original wording', 'mcerb'));
        }
        }
        ?>
        <script>
        document.querySelectorAll('.mcerb-mail').forEach(function (box) {
          box.querySelector('.mcerb-reset').addEventListener('click', function () {
            var first = JSON.parse(box.dataset.first);
            box.querySelectorAll('[data-part]').forEach(function (el) { el.value = first[el.dataset.part]; });
          });
        });
        </script>
        <?php
        endif;
        submit_button();
        echo '</form>';
        if ($tab === 'notifications') {
            printf('<form method="post" action="%s"><input type="hidden" name="action" value="mcerb_test_mail">%s<h2>%s</h2><p>%s</p><p><button class="button">%s</button></p></form>',
                esc_url(admin_url('admin-post.php')), wp_nonce_field('mcerb_test_mail', '_wpnonce', true, false), esc_html__('Test the emails', 'mcerb'),
                esc_html(sprintf(__('Sends each Guest email, as saved, about the newest Room booking and the newest Event purchase, to %s. Save your changes first.', 'mcerb'), implode(', ', self::admin_emails()))),
                esc_html__('Send a test to me', 'mcerb'));
        }
        echo '</div>';
    }
}
