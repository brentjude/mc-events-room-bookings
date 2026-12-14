<?php
defined('ABSPATH') || exit;

/**
 * The first two emails: "New booking or purchase" to the admin addresses and "We got your booking" to the Guest.
 * Sent with wp_mail, so an SMTP plugin on the site carries them. Each can be switched off in Settings > Notifications.
 */
class MCERB_Emails {

    public static function init() {
        add_action('mcerb_created', [__CLASS__, 'created']);
    }

    public static function created(array $b) {
        $what = self::what($b);
        $when = wp_date('D, M j, Y', MCERB_Bookings::ts($b['starts_at'])) . ', ' . MCERB_Rest::time_label(MCERB_Bookings::ts($b['starts_at']))
            . ' ' . __('to', 'mcerb') . ' ' . MCERB_Rest::time_label(MCERB_Bookings::ts($b['ends_at']));
        $total = MCERB_Frontend::money((float) $b['amount']);
        $site = wp_specialchars_decode(get_bloginfo('name'), ENT_QUOTES);
        $paid = $b['status'] === 'confirmed';

        if (MCERB_Settings::get('mail_admin_new')) {
            $lines = [
                sprintf(__('%1$s booked %2$s.', 'mcerb'), $b['guest_name'], $what),
                '',
                __('Reference', 'mcerb') . ': ' . $b['ref'],
                __('When', 'mcerb') . ': ' . $when,
                __('Total', 'mcerb') . ': ' . $total . ($paid ? ' (' . __('nothing to pay, confirmed', 'mcerb') . ')' : ''),
                __('Guest', 'mcerb') . ': ' . $b['guest_name'] . ', ' . $b['guest_phone'] . ', ' . $b['guest_email'],
            ];
            if (!$paid) {
                $lines[] = '';
                $lines[] = __('Waiting for payment', 'mcerb') . ': ' . admin_url('admin.php?page=mcerb');
            }
            self::send(MCERB_Settings::admin_emails(), sprintf(__('[%1$s] New booking %2$s', 'mcerb'), $site, $b['ref']), $lines, $b['guest_email']);
        }

        if (MCERB_Settings::get('mail_guest_new')) {
            $lines = [
                sprintf(__('Hi %s,', 'mcerb'), $b['guest_name']),
                '',
                $paid ? sprintf(__('You\'re booked for %s. There\'s nothing to pay.', 'mcerb'), $what)
                      : sprintf(__('We got your booking for %s.', 'mcerb'), $what),
                '',
                __('Reference', 'mcerb') . ': ' . $b['ref'],
                __('When', 'mcerb') . ': ' . $when,
                __('Total', 'mcerb') . ': ' . $total,
            ];
            if (!$paid) {
                $lines[] = '';
                $lines[] = sprintf(__('Pay the total and send your receipt by %s, or the place is let go:', 'mcerb'), wp_date('D, M j, g:i A', MCERB_Bookings::ts($b['hold_until'])));
                $lines[] = MCERB_Frontend::pay_url($b['token'], $b['kind']);
                $lines[] = '';
                $lines[] = __('Put the Reference in the transfer note.', 'mcerb');
            }
            if (MCERB_Account::page_id()) {
                $lines[] = '';
                $lines[] = __('See all your bookings in one place: log in, or create an account with this email, at', 'mcerb');
                $lines[] = MCERB_Account::page_url();
            }
            $lines[] = '';
            $lines[] = $site;
            self::send([$b['guest_email']], $paid ? sprintf(__('You\'re booked: %s', 'mcerb'), $b['ref']) : sprintf(__('We got your booking: %s', 'mcerb'), $b['ref']), $lines);
        }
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
