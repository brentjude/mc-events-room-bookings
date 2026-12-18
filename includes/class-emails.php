<?php
defined('ABSPATH') || exit;

/**
 * "New booking" to the admin addresses, and the Booking emails to the Guest: received (or "You're booked" when
 * there's nothing to pay), confirmed and declined. The venue edits each Booking email's subject, message and note
 * in Settings > Notifications; the booking details are always filled in here. Sent with wp_mail, so an SMTP plugin carries them.
 */
class MCERB_Emails {

    const SWITCHES = ['received' => 'mail_guest_new', 'booked' => 'mail_guest_booked', 'confirmed' => 'mail_guest_confirmed', 'declined' => 'mail_guest_declined'];

    public static function init() {
        add_action('mcerb_created', [__CLASS__, 'created']);
        add_action('mcerb_decided', [__CLASS__, 'decided'], 10, 2);
        add_action('admin_post_mcerb_test_mail', [__CLASS__, 'test']);
    }

    public static function created(array $b) {
        if ($b['source'] === 'walkin') { // entered by an admin and paid at the counter: only the Guest hears, as Confirmed
            self::to_guest('confirmed', $b);
            return;
        }
        $paid = $b['status'] === 'confirmed';
        if (MCERB_Settings::get('mail_admin_new')) {
            $lines = [
                sprintf(__('%1$s booked %2$s.', 'mcerb'), $b['guest_name'], self::what($b)),
                '',
                __('Reference', 'mcerb') . ': ' . $b['ref'],
                __('When', 'mcerb') . ': ' . self::when($b),
                __('Total', 'mcerb') . ': ' . MCERB_Frontend::money((float) $b['amount']) . ((float) $b['discount'] > 0 ? ' (' . $b['promo_code'] . ')' : '') . ($paid ? ' (' . __('nothing to pay, confirmed', 'mcerb') . ')' : ''),
                __('Guest', 'mcerb') . ': ' . $b['guest_name'] . ', ' . $b['guest_phone'] . ', ' . $b['guest_email'],
            ];
            if (!$paid) {
                $lines[] = '';
                $lines[] = __('Waiting for payment', 'mcerb') . ': ' . admin_url('admin.php?page=mcerb');
            }
            self::send(MCERB_Settings::admin_emails(), sprintf(__('[%1$s] New booking %2$s', 'mcerb'), self::site(), $b['ref']), $lines, $b['guest_email']);
        }
        self::to_guest($paid ? 'booked' : 'received', $b);
    }

    /** "You're booked" after a code brought a waiting booking to 0 on the pay page. */
    public static function booked(array $b) {
        self::to_guest('booked', $b);
    }

    /** After an admin confirms or declines; $reason is the optional note typed with Decline. */
    public static function decided(array $b, string $reason = '') {
        self::to_guest($b['status'] === 'confirmed' ? 'confirmed' : 'declined', $b, $reason);
    }

    private static function to_guest(string $k, array $b, string $reason = '') {
        if ($b['guest_email'] !== '' && MCERB_Settings::get(self::SWITCHES[$k])) { // a Walk-in may have no email
            [$subject, $lines] = self::guest($k, $b, $reason);
            self::send([$b['guest_email']], $subject, $lines);
        }
    }

    /** [subject, lines] of one Booking email: the venue's message, the details, the venue's note. */
    public static function guest(string $k, array $b, string $reason = ''): array {
        $map = ['{name}' => $b['guest_name'], '{what}' => self::what($b), '{ref}' => $b['ref']];
        $t = function ($part) use ($k, $map, $b) {
            return trim(strtr((string) MCERB_Settings::get(($b['kind'] === 'event' ? 'te_' : 't_') . $k . '_' . $part), $map));
        };
        $lines = explode("\n", $t('msg'));
        if ($reason !== '') {
            $lines[] = '';
            $lines[] = __('Reason', 'mcerb') . ': ' . $reason;
        }
        $lines[] = '';
        $lines[] = __('Reference', 'mcerb') . ': ' . $b['ref'];
        $lines[] = __('When', 'mcerb') . ': ' . self::when($b);
        if ((float) $b['discount'] > 0) {
            $lines[] = sprintf(__('Promo code %1$s: -%2$s', 'mcerb'), $b['promo_code'], MCERB_Frontend::money((float) $b['discount']));
        }
        $lines[] = ($k === 'confirmed' ? __('Paid', 'mcerb') : __('Total', 'mcerb')) . ': ' . MCERB_Frontend::money((float) $b['amount']);
        if ($k === 'received') {
            $lines[] = '';
            $lines[] = sprintf(__('Pay the total and send your receipt by %s, or the place is let go:', 'mcerb'), wp_date('D, M j, g:i A', MCERB_Bookings::ts($b['hold_until'])));
            $lines[] = MCERB_Frontend::pay_url($b['token'], $b['kind']);
            $lines[] = '';
            $lines[] = __('Put the Reference in the transfer note.', 'mcerb');
        }
        if ($k !== 'declined' && MCERB_Account::page_id()) {
            $lines[] = '';
            $lines[] = __('See all your bookings in one place: log in, or create an account with this email, at', 'mcerb');
            $lines[] = MCERB_Account::page_url();
        }
        if (($note = $t('note')) !== '') {
            $lines[] = '';
            $lines = array_merge($lines, explode("\n", $note));
        }
        $lines[] = '';
        $lines[] = self::site();
        return [$t('subject'), $lines];
    }

    /** Settings > Notifications "Send a test to me": each Guest email, as saved, about the newest booking, to the admin addresses. */
    public static function test() {
        if (!current_user_can('manage_options') || !check_admin_referer('mcerb_test_mail')) {
            wp_die(esc_html__('You can\'t do that.', 'mcerb'), '', ['response' => 403]);
        }
        global $wpdb;
        $sent = false;
        foreach (['room', 'event'] as $kind) { // the newest of each kind, so both email sets are tried
            $b = $wpdb->get_row($wpdb->prepare('SELECT * FROM ' . MCERB_Schema::bookings_table() . ' WHERE kind = %s ORDER BY id DESC LIMIT 1', $kind), ARRAY_A);
            foreach ($b ? array_keys(self::SWITCHES) : [] as $k) {
                [$subject, $lines] = self::guest($k, $b, $k === 'declined' ? __('Your reason shows here when you type one.', 'mcerb') : '');
                self::send(MCERB_Settings::admin_emails(), '[' . __('Test', 'mcerb') . '] ' . $subject, $lines);
                $sent = true;
            }
        }
        $b = $sent;
        wp_safe_redirect(admin_url('admin.php?page=mcerb-settings&tab=notifications&mcerb_test=' . ($b ? 'sent' : 'none')));
        exit;
    }

    private static function when(array $b): string {
        return wp_date('D, M j, Y', MCERB_Bookings::ts($b['starts_at'])) . ', ' . MCERB_Rest::time_label(MCERB_Bookings::ts($b['starts_at']))
            . ' ' . __('to', 'mcerb') . ' ' . MCERB_Rest::time_label(MCERB_Bookings::ts($b['ends_at']));
    }

    private static function site(): string {
        return wp_specialchars_decode(get_bloginfo('name'), ENT_QUOTES);
    }

    /** "Studio Room" or "2 Persons at Paint Your Mug" */
    public static function what(array $b): string {
        if ($b['kind'] === 'event') {
            return sprintf(_n('%1$d Person at %2$s', '%1$d Persons at %2$s', (int) $b['persons'], 'mcerb'), (int) $b['persons'], get_the_title((int) $b['event_id']));
        }
        return get_the_title((int) $b['room_id']);
    }

    public static function send(array $to, string $subject, array $lines, string $reply_to = '') {
        $name = MCERB_Settings::get('from_name') ?: wp_specialchars_decode(get_bloginfo('name'), ENT_QUOTES);
        $from = MCERB_Settings::get('from_email');
        $headers = ['Content-Type: text/plain; charset=UTF-8'];
        if ($from) {
            $headers[] = sprintf('From: %s <%s>', str_replace(['<', '>', "\r", "\n"], '', $name), $from);
        }
        if ($reply_to && is_email($reply_to)) {
            $headers[] = 'Reply-To: ' . $reply_to;
        }
        wp_mail($to, $subject, implode("\n", $lines), $headers);
    }
}
