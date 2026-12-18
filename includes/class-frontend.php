<?php
defined('ABSPATH') || exit;

/** The [mcerb_booking] shortcode: the booking calendar, or the pay step when the URL carries a pay token. */
class MCERB_Frontend {

    public static function init() {
        add_action('wp_enqueue_scripts', [__CLASS__, 'register_assets']);
        add_shortcode('mcerb_booking', [__CLASS__, 'render']);
    }

    public static function register_assets() {
        wp_register_style('mcerb', MCERB_URL . 'assets/booking.css', [], MCERB_VERSION);
        wp_register_script('mcerb-selection', MCERB_URL . 'assets/selection.js', [], MCERB_VERSION, true);
        wp_register_script('mcerb', MCERB_URL . 'assets/booking.js', ['mcerb-selection'], MCERB_VERSION, true);
        wp_localize_script('mcerb', 'MCERB', [
            'rest'  => esc_url_raw(rest_url(MCERB_Rest::NS . '/')),
            'nonce' => wp_create_nonce('wp_rest'),
            'text'  => [
                'pick_day'  => __('Pick a day', 'mcerb'),
                'back'      => __('Back to the month', 'mcerb'),
                'prev'      => __('Previous month', 'mcerb'),
                'next'      => __('Next month', 'mcerb'),
                'closed'    => __('Closed', 'mcerb'),
                'full'      => __('Fully booked', 'mcerb'),
                'no_hours'  => __('No hours to book on this day.', 'mcerb'),
                'pick'      => __('Tap the hours you want. Tap an end hour again to remove it.', 'mcerb'),
                'hour'      => __('hour', 'mcerb'),
                'hours'     => __('hours', 'mcerb'),
                'total'     => __('Total', 'mcerb'),
                'continue'  => __('Continue to payment', 'mcerb'),
                'sending'   => __('Booking...', 'mcerb'),
                'error'     => __('Something went wrong. Try again.', 'mcerb'),
                'min'       => __('Minimum %d hours', 'mcerb'),
                'upload_ok' => __('Receipt received. We\'ll confirm your booking soon.', 'mcerb'),
                'uploading' => __('Sending...', 'mcerb'),
                'copied'    => __('Copied', 'mcerb'),
                'has_event' => __('has an event', 'mcerb'),
                'pick_method' => __('Choose how you\'ll pay first.', 'mcerb'),
                'person'    => __('Person', 'mcerb'),
                'persons'   => __('Persons', 'mcerb'),
                'free'      => __('Free', 'mcerb'),
                'sending'   => __('Sending...', 'mcerb'),
                'show'      => __('Show', 'mcerb'),
                'hide'      => __('Hide', 'mcerb'),
                'promo'     => __('Promo code', 'mcerb'),
                'apply'     => __('Apply', 'mcerb'),
                'terms_needed' => __('Tick the box to agree to the Terms and conditions.', 'mcerb'),
                'terms_room'   => self::terms_box('room', 'mcerb-terms-room'),
                'terms_event'  => self::terms_box('event', 'mcerb-terms-event'),
                'weekdays'  => [__('Sun', 'mcerb'), __('Mon', 'mcerb'), __('Tue', 'mcerb'), __('Wed', 'mcerb'), __('Thu', 'mcerb'), __('Fri', 'mcerb'), __('Sat', 'mcerb')],
            ],
        ]);
    }

    /** The booking page (room) or the Event page (event) from Settings, else the home page. */
    public static function page_link(string $kind = 'room'): string {
        $page = (int) MCERB_Settings::get($kind === 'event' ? 'event_page_id' : 'book_page_id');
        return $page ? get_permalink($page) : home_url('/');
    }

    public static function pay_url(string $token, string $kind = 'room'): string {
        return add_query_arg('mcerb_pay', $token, self::page_link($kind));
    }

    /** A payment QR code with a Save link, so a Guest on a phone can scan it from their own gallery. */
    private static function qr(int $id, string $what): string {
        $full = $id ? wp_get_attachment_image_url($id, 'full') : '';
        if (!$full) {
            return '';
        }
        $alt = sprintf(__('%s QR code', 'mcerb'), $what);
        return sprintf('<div class="mcerb-qr"><img src="%1$s" alt="%2$s" width="200" height="200" loading="lazy"><a class="mcerb-copy" href="%3$s" download>%4$s</a></div>',
            esc_url((string) wp_get_attachment_image_url($id, 'medium')), esc_attr($alt), esc_url($full), esc_html__('Save QR', 'mcerb'));
    }

    /** The Terms checkbox with the text it agrees to; '' when the venue set no Terms for this kind. */
    public static function terms_box(string $kind, string $id): string {
        $text = MCERB_Bookings::terms($kind);
        if ($text === '') {
            return '';
        }
        return sprintf('<div class="mcerb-terms"><label><input type="checkbox" name="terms" value="1" id="%1$s" required> %2$s</label><details><summary>%3$s</summary><div class="mcerb-terms-text">%4$s</div></details><p class="mcerb-error" data-for="terms" role="alert"></p></div>',
            esc_attr($id), esc_html__('I agree to the Terms and conditions', 'mcerb'), esc_html__('Read the terms', 'mcerb'), wpautop(esc_html($text)));
    }

    public static function money(float $amount): string {
        return MCERB_Settings::get('currency') . number_format_i18n($amount, floor($amount) == $amount ? 0 : 2);
    }

    /** Shortcode and Elementor widget output. */
    public static function render($atts = []): string {
        if (!wp_style_is('mcerb', 'registered')) {
            self::register_assets();
        }
        wp_enqueue_style('mcerb');
        wp_enqueue_script('mcerb');
        $token = isset($_GET['mcerb_pay']) ? sanitize_key(wp_unslash($_GET['mcerb_pay'])) : '';
        if ($token) {
            return self::pay_view($token);
        }
        $rooms = MCERB_Rooms::all();
        if (!$rooms) {
            return current_user_can('manage_options') ? '<p class="mcerb-note">' . esc_html__('Add a room under Bookings > Rooms first.', 'mcerb') . '</p>' : '';
        }
        $atts = shortcode_atts(['room' => 0], (array) $atts, 'mcerb_booking');
        $room = (int) $atts['room'] ?: $rooms[0]['id'];
        $date = isset($_GET['date']) ? sanitize_text_field(wp_unslash($_GET['date'])) : '';
        $date = preg_match('/^\d{4}-\d{2}-\d{2}$/', $date) ? $date : '';
        $list = array_map(function ($r) {
            return ['id' => $r['id'], 'name' => $r['name'], 'seats' => $r['seats']];
        }, $rooms);
        ob_start(); ?>
        <div class="mcerb mcerb-booking" data-room="<?php echo esc_attr($room); ?>" data-date="<?php echo esc_attr($date); ?>"
             data-rooms="<?php echo esc_attr(wp_json_encode($list)); ?>">
            <noscript><p><?php esc_html_e('Turn on JavaScript to book a room.', 'mcerb'); ?></p></noscript>
        </div>
        <?php
        return ob_get_clean();
    }

    private static function pay_view(string $token): string {
        $b = MCERB_Bookings::by_token($token);
        if (!$b) {
            return '<div class="mcerb"><p class="mcerb-note">' . esc_html__('We can\'t find that booking.', 'mcerb') . '</p></div>';
        }
        $s = MCERB_Settings::get();
        $is_event = $b['kind'] === 'event';
        $room = $is_event ? null : MCERB_Rooms::config((int) $b['room_id']);
        $start = MCERB_Bookings::ts($b['starts_at']);
        $end = MCERB_Bookings::ts($b['ends_at']);
        $book_again = esc_url($is_event ? MCERB_Events::url((int) $b['event_id']) : remove_query_arg('mcerb_pay'));
        ob_start(); ?>
        <div class="mcerb mcerb-pay" data-token="<?php echo esc_attr($b['token']); ?>">
          <div class="mcerb-pay-main">
            <?php if ($b['status'] === 'pending' && !$b['receipt_file'] && (float) $b['amount'] <= 0) : ?>
              <h2 class="mcerb-h"><?php esc_html_e('Nothing to pay', 'mcerb'); ?></h2>
              <p class="mcerb-lede"><?php esc_html_e('Your promo code covers the total. Confirm to finish.', 'mcerb'); ?></p>
              <form class="mcerb-confirm-free" novalidate>
                <?php echo self::terms_box($b['kind'], 'mcerb-terms-free'); // phpcs:ignore WordPress.Security.EscapeOutput -- escaped inside ?>
                <p class="mcerb-error mcerb-form-error" role="alert"></p>
                <button type="submit" class="mcerb-btn"><?php echo esc_html($is_event ? __('Confirm tickets', 'mcerb') : __('Confirm booking', 'mcerb')); ?></button>
              </form>
            <?php elseif ($b['status'] === 'pending' && !$b['receipt_file']) : ?>
              <h2 class="mcerb-h"><?php esc_html_e('Send your payment', 'mcerb'); ?></h2>
              <p class="mcerb-lede"><?php printf(esc_html($is_event ? __('Pay the exact total, then upload the receipt. We hold your tickets until %s.', 'mcerb') : __('Pay the exact total, then upload the receipt. We hold your booking until %s.', 'mcerb')), esc_html(wp_date('D, M j, g:i A', MCERB_Bookings::ts($b['hold_until'])))); ?></p>
              <?php $methods = MCERB_Settings::methods(); $chosen = isset($methods[$b['pay_method']]) ? $b['pay_method'] : (count($methods) === 1 ? key($methods) : ''); // a method removed from Settings since then no longer counts ?>
              <?php if (count($methods) > 1) : ?>
                <fieldset class="mcerb-methods"><legend class="mcerb-tk-step"><?php esc_html_e('Choose how you\'ll pay', 'mcerb'); ?></legend>
                  <?php foreach ($methods as $key => $label) : ?>
                    <label class="mcerb-method-pick"><input type="radio" name="mcerb_method" value="<?php echo esc_attr($key); ?>" <?php checked($chosen, $key); ?>> <span><?php echo esc_html($label); ?></span></label>
                  <?php endforeach; ?>
                  <p class="mcerb-error mcerb-method-error" role="alert"></p>
                </fieldset>
              <?php endif; ?>
              <?php if (isset($methods['gcash'])) : ?>
                <div class="mcerb-card mcerb-method" data-method="gcash"<?php echo $chosen === 'gcash' ? '' : ' hidden'; ?>><h3>GCash</h3><?php if ($s['gcash_number']) : ?><dl>
                  <dt><?php esc_html_e('Account name', 'mcerb'); ?></dt><dd><?php echo esc_html($s['gcash_name']); ?></dd>
                  <dt><?php esc_html_e('GCash number', 'mcerb'); ?></dt><dd><span><?php echo esc_html($s['gcash_number']); ?></span> <button type="button" class="mcerb-copy" data-copy="<?php echo esc_attr($s['gcash_number']); ?>"><?php esc_html_e('Copy', 'mcerb'); ?></button></dd>
                </dl><?php endif; ?><?php echo self::qr((int) $s['gcash_qr_id'], 'GCash'); // phpcs:ignore WordPress.Security.EscapeOutput -- escaped inside ?></div>
              <?php endif; if (isset($methods['bank'])) : ?>
                <div class="mcerb-card mcerb-method" data-method="bank"<?php echo $chosen === 'bank' ? '' : ' hidden'; ?>><h3><?php esc_html_e('Bank transfer', 'mcerb'); ?></h3><?php if ($s['bank_account_no']) : ?><dl>
                  <dt><?php esc_html_e('Bank', 'mcerb'); ?></dt><dd><?php echo esc_html($s['bank_name']); ?></dd>
                  <dt><?php esc_html_e('Account name', 'mcerb'); ?></dt><dd><?php echo esc_html($s['bank_account_name']); ?></dd>
                  <dt><?php esc_html_e('Account number', 'mcerb'); ?></dt><dd><span><?php echo esc_html($s['bank_account_no']); ?></span> <button type="button" class="mcerb-copy" data-copy="<?php echo esc_attr($s['bank_account_no']); ?>"><?php esc_html_e('Copy', 'mcerb'); ?></button></dd>
                </dl><?php endif; ?><?php echo self::qr((int) $s['bank_qr_id'], __('Bank', 'mcerb')); // phpcs:ignore WordPress.Security.EscapeOutput -- escaped inside ?></div>
              <?php endif; ?>
              <div class="mcerb-card"><h3><?php esc_html_e('Put this in the transfer note', 'mcerb'); ?></h3>
                <p class="mcerb-ref"><span><?php echo esc_html($b['ref']); ?></span> <button type="button" class="mcerb-copy" data-copy="<?php echo esc_attr($b['ref']); ?>"><?php esc_html_e('Copy', 'mcerb'); ?></button></p></div>
              <form class="mcerb-upload" novalidate data-method="<?php echo esc_attr($methods ? $chosen : 'none'); ?>">
                <label for="mcerb-receipt"><?php esc_html_e('Upload your receipt', 'mcerb'); ?></label>
                <p class="mcerb-help" id="mcerb-receipt-help"><?php esc_html_e('A screenshot or photo of the receipt: JPG, PNG or PDF, up to 5 MB.', 'mcerb'); ?></p>
                <input id="mcerb-receipt" name="receipt" type="file" accept=".jpg,.jpeg,.png,.pdf,image/jpeg,image/png,application/pdf" aria-describedby="mcerb-receipt-help mcerb-receipt-error" required>
                <p class="mcerb-error" id="mcerb-receipt-error" role="alert"></p>
                <?php echo self::terms_box($b['kind'], 'mcerb-terms-pay'); // phpcs:ignore WordPress.Security.EscapeOutput -- escaped inside ?>
                <button type="submit" class="mcerb-btn"><?php esc_html_e('I\'ve sent the payment', 'mcerb'); ?></button>
              </form>
            <?php elseif ($b['status'] === 'pending') : ?>
              <h2 class="mcerb-h"><?php esc_html_e('Receipt received', 'mcerb'); ?></h2>
              <p class="mcerb-lede"><?php echo esc_html($is_event ? __('We\'ll check your payment and confirm your tickets soon.', 'mcerb') : __('We\'ll check your payment and confirm your booking soon.', 'mcerb')); ?></p>
            <?php elseif ($b['status'] === 'confirmed') : ?>
              <h2 class="mcerb-h"><?php echo esc_html($is_event ? __('Your tickets are confirmed', 'mcerb') : __('You\'re booked', 'mcerb')); ?></h2>
              <p class="mcerb-lede"><?php esc_html_e('Show this reference at the counter.', 'mcerb'); ?></p>
            <?php else : ?>
              <h2 class="mcerb-h"><?php echo esc_html($is_event ? ($b['status'] === 'expired' ? __('This ticket order expired', 'mcerb') : __('This ticket order was declined', 'mcerb')) : ($b['status'] === 'expired' ? __('This booking expired', 'mcerb') : __('This booking was declined', 'mcerb'))); ?></h2>
              <p class="mcerb-lede"><?php echo esc_html($b['status'] === 'expired' ? ($is_event ? __('We didn\'t get a receipt in time, so the places were released.', 'mcerb') : __('We didn\'t get a receipt in time, so the hours were released.', 'mcerb')) : __('We couldn\'t match your payment. Contact us if you\'ve paid.', 'mcerb')); ?></p>
              <p><a class="mcerb-btn" href="<?php echo $book_again; ?>"><?php echo esc_html($is_event ? __('Get tickets again', 'mcerb') : __('Book again', 'mcerb')); ?></a></p>
            <?php endif; ?>
          </div>
          <aside class="mcerb-side">
            <?php if ($b['status'] === 'pending' && !$b['receipt_file'] && $b['promo_code'] === '' && (float) $b['amount'] > 0) : ?>
            <form class="mcerb-promo mcerb-card" novalidate>
              <label for="mcerb-promo-pay"><?php esc_html_e('Promo code', 'mcerb'); ?></label>
              <div class="mcerb-promo-row"><input id="mcerb-promo-pay" name="promo" type="text" autocomplete="off" autocapitalize="characters"> <button type="submit" class="mcerb-btn mcerb-btn-quiet"><?php esc_html_e('Apply', 'mcerb'); ?></button></div>
              <p class="mcerb-error" data-for="promo" role="alert"></p>
            </form>
            <?php endif; ?>
          <div class="mcerb-summary mcerb-card">
            <h3><?php echo esc_html($is_event ? __('Your tickets', 'mcerb') : __('Your booking', 'mcerb')); ?></h3>
            <dl>
              <dt><?php esc_html_e('Reference', 'mcerb'); ?></dt><dd><?php echo esc_html($b['ref']); ?></dd>
              <?php if ($is_event) : ?>
              <dt><?php esc_html_e('Event', 'mcerb'); ?></dt><dd><?php echo esc_html(get_the_title((int) $b['event_id'])); ?></dd>
              <?php else : ?>
              <dt><?php esc_html_e('Room', 'mcerb'); ?></dt><dd><?php echo esc_html($room['name']); ?></dd>
              <?php endif; ?>
              <dt><?php esc_html_e('Date', 'mcerb'); ?></dt><dd><?php echo esc_html(wp_date('D, M j, Y', $start)); ?></dd>
              <dt><?php esc_html_e('Time', 'mcerb'); ?></dt><dd><?php echo esc_html(MCERB_Rest::time_label($start) . ' ' . __('to', 'mcerb') . ' ' . MCERB_Rest::time_label($end)); ?></dd>
              <?php foreach ($is_event ? (array) json_decode((string) $b['items'], true) : [] as $line) : ?>
              <dt><?php echo esc_html($line['name']); ?></dt><dd><?php echo esc_html(sprintf('%d × %s', $line['persons'], self::money((float) $line['price']))); ?></dd>
              <?php endforeach; ?>
              <?php if ((float) $b['discount'] > 0) : ?>
              <dt><?php esc_html_e('Subtotal', 'mcerb'); ?></dt><dd><?php echo esc_html(self::money((float) $b['amount'] + (float) $b['discount'])); ?></dd>
              <dt><?php printf(esc_html__('Promo code %s', 'mcerb'), '<strong>' . esc_html($b['promo_code']) . '</strong>'); ?></dt><dd class="mcerb-discount"><?php echo esc_html('-' . self::money((float) $b['discount'])); ?></dd>
              <?php endif; ?>
              <dt><?php esc_html_e('Total', 'mcerb'); ?></dt><dd class="mcerb-total"><?php echo esc_html(self::money((float) $b['amount'])); ?></dd>
            </dl>
            <?php if (!$is_event && $room['credit'] && (float) $b['amount'] > 0) : ?><p class="mcerb-help"><?php esc_html_e('The full amount is credit: order up to the total in food and drinks during your booking.', 'mcerb'); ?></p><?php endif; ?>
          </div>
          </aside>
        </div>
        <?php
        return ob_get_clean();
    }
}
