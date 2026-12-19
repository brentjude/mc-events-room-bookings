<?php
defined('ABSPATH') || exit;

/**
 * Event shortcodes, also wrapped as Elementor widgets:
 * [mcerb_next_event category="" count="1"]  the next Events (one slide each, a carousel above 1), as a hero;
 * [mcerb_events category="" ended="yes"] upcoming Events, then Ended events, with category filters (?category=slug);
 * [mcerb_tickets]                 one Event (/events/slug/date/, or ?event=ID&date=ID): dates, Ticket types, Persons, details. Shows the pay
 *                                 step when the URL carries a pay token, and the Events list when no Event is chosen.
 */
class MCERB_Events_Front {

    public static function init() {
        add_shortcode('mcerb_next_event', [__CLASS__, 'next_event']);
        add_shortcode('mcerb_events', [__CLASS__, 'events']);
        add_shortcode('mcerb_tickets', [__CLASS__, 'tickets']);
    }

    private static function assets(bool $js = false) {
        if (!wp_style_is('mcerb', 'registered')) {
            MCERB_Frontend::register_assets();
        }
        wp_enqueue_style('mcerb');
        if ($js) {
            wp_enqueue_script('mcerb');
        }
    }

    /** "From ₱400 · 6 places left", "Free", "Sold out" */
    private static function price_line(array $e, int $date_id): string {
        $left = MCERB_Events::left($e, $date_id);
        if (!$e['tickets']) {
            return __('Tickets not on sale yet', 'mcerb');
        }
        if ($left === 0) {
            return __('Sold out', 'mcerb');
        }
        $from = MCERB_Events::from_price($e);
        $price = $from > 0 ? sprintf(count($e['tickets']) > 1 ? __('From %s', 'mcerb') : '%s', MCERB_Frontend::money($from)) : __('Free', 'mcerb');
        return $left === null ? $price : $price . ' · ' . sprintf(_n('%d place left', '%d places left', $left, 'mcerb'), $left);
    }

    private static function cats(array $e): string {
        return implode(' · ', wp_list_pluck($e['cats'], 'name'));
    }

    public static function next_event($atts = []): string {
        self::assets(true);
        $atts = shortcode_atts(['category' => '', 'label' => __('Next event', 'mcerb'), 'count' => 1], (array) $atts, 'mcerb_next_event');
        $count = max(1, min(6, (int) $atts['count']));
        $slides = [];
        foreach (MCERB_Events::upcoming(sanitize_title($atts['category'])) as $d) {
            if (!isset($slides[$d['event_id']])) { // one slide per Event: its soonest date
                $slides[$d['event_id']] = $d;
            }
            if (count($slides) === $count) {
                break;
            }
        }
        if (!$slides) {
            return '';
        }
        $n = count($slides);
        ob_start(); ?>
        <section class="mcerb mcerb-next<?php echo $n > 1 ? ' is-carousel' : ''; ?>" aria-roledescription="carousel" aria-label="<?php echo esc_attr($atts['label']); ?>">
          <div class="mcerb-next-track">
          <?php $i = 0; foreach ($slides as $d) : $i++;
            $e = MCERB_Events::config($d['event_id']);
            $url = MCERB_Events::url($e['id'], $d['id']); ?>
            <article class="mcerb-next-slide" aria-roledescription="slide" aria-label="<?php echo esc_attr(sprintf(__('%1$d of %2$d', 'mcerb'), $i, $n)); ?>">
              <?php if ($e['poster']) : ?>
                <div class="mcerb-next-bg" style="background-image:url('<?php echo esc_url($e['poster']); ?>')" aria-hidden="true"></div>
                <a class="mcerb-next-poster" href="<?php echo esc_url($url); ?>" tabindex="-1" aria-hidden="true"><img src="<?php echo esc_url($e['poster']); ?>" alt="" loading="<?php echo $i === 1 ? 'eager' : 'lazy'; ?>"></a>
              <?php endif; ?>
              <div class="mcerb-next-body">
                <p class="mcerb-eyebrow"><?php echo esc_html(implode(' · ', array_filter([$i === 1 ? $atts['label'] : '', self::cats($e)]))); ?></p>
                <h2 class="mcerb-next-title"><a href="<?php echo esc_url($url); ?>"><?php echo esc_html($e['title']); ?></a></h2>
                <p class="mcerb-ev-when"><?php echo esc_html(MCERB_Events::when($d)); ?></p>
                <?php if ($e['excerpt']) : ?><p class="mcerb-next-text"><?php echo esc_html($e['excerpt']); ?></p><?php endif; ?>
                <p class="mcerb-ev-price"><?php echo esc_html(self::price_line($e, $d['id'])); ?></p>
                <p><a class="mcerb-btn" href="<?php echo esc_url($url); ?>"><?php echo esc_html($e['tickets'] ? __('Get tickets', 'mcerb') : __('See details', 'mcerb')); ?></a></p>
              </div>
            </article>
          <?php endforeach; ?>
          </div>
          <?php if ($n > 1) : ?>
            <div class="mcerb-next-nav">
              <button type="button" class="mcerb-next-prev" aria-label="<?php esc_attr_e('Previous event', 'mcerb'); ?>">&#8249;</button>
              <?php for ($k = 1; $k <= $n; $k++) : ?>
                <button type="button" class="mcerb-next-dot" aria-label="<?php echo esc_attr(sprintf(__('Event %d', 'mcerb'), $k)); ?>"<?php echo $k === 1 ? ' aria-current="true"' : ''; ?>></button>
              <?php endfor; ?>
              <button type="button" class="mcerb-next-next" aria-label="<?php esc_attr_e('Next event', 'mcerb'); ?>">&#8250;</button>
            </div>
          <?php endif; ?>
        </section>
        <?php
        return ob_get_clean();
    }

    public static function events($atts = []): string {
        self::assets();
        $atts = shortcode_atts(['category' => '', 'filters' => 'yes', 'limit' => 0, 'ended' => 'yes'], (array) $atts, 'mcerb_events');
        $active = isset($_GET['category']) ? sanitize_title(wp_unslash($_GET['category'])) : sanitize_title($atts['category']);
        // One card per Event, at its soonest upcoming date; then Ended events at their last date
        $first = [];
        $count = [];
        $terms = [];
        $upcoming = MCERB_Events::upcoming();
        foreach ($upcoming as $d) {
            $count[$d['event_id']] = ($count[$d['event_id']] ?? 0) + 1;
        }
        $ended = $atts['ended'] === 'yes' ? MCERB_Events::ended() : [];
        foreach (array_merge($upcoming, $ended) as $d) {
            if (!isset($first[$d['event_id']])) {
                $first[$d['event_id']] = $d;
                $ts = get_the_terms($d['event_id'], MCERB_Events::TAX);
                foreach (is_array($ts) ? $ts : [] as $t) {
                    $terms[$t->slug] = $t->name;
                }
            }
        }
        if ($active !== '') {
            $first = array_filter($first, function ($d) use ($active) {
                return has_term($active, MCERB_Events::TAX, $d['event_id']);
            });
        }
        if ((int) $atts['limit'] > 0) {
            $first = array_slice($first, 0, (int) $atts['limit'], true);
        }
        asort($terms);
        ob_start(); ?>
        <div class="mcerb mcerb-events">
          <?php if ($atts['filters'] === 'yes' && $terms) : ?>
            <nav class="mcerb-filters" aria-label="<?php esc_attr_e('Event categories', 'mcerb'); ?>">
              <a href="<?php echo esc_url(remove_query_arg('category')); ?>" <?php echo $active === '' ? 'aria-current="page"' : ''; ?>><?php esc_html_e('All', 'mcerb'); ?></a>
              <?php foreach ($terms as $slug => $name) : ?>
                <a href="<?php echo esc_url(add_query_arg('category', $slug)); ?>" <?php echo $active === $slug ? 'aria-current="page"' : ''; ?>><?php echo esc_html($name); ?></a>
              <?php endforeach; ?>
            </nav>
          <?php endif; ?>
          <?php if (!$first) : ?>
            <p class="mcerb-note"><?php esc_html_e('No events coming up yet. Check back soon.', 'mcerb'); ?></p>
          <?php else : ?>
            <div class="mcerb-ev-grid">
              <?php foreach ($first as $d) : $e = MCERB_Events::config($d['event_id']); $url = MCERB_Events::url($e['id'], $d['id']); $is_ended = !isset($count[$e['id']]); $more = ($count[$e['id']] ?? 1) - 1; ?>
                <article class="mcerb-ev<?php echo $is_ended ? ' is-ended' : ''; ?>">
                  <?php if ($e['poster']) : ?>
                    <a class="mcerb-ev-poster" href="<?php echo esc_url($url); ?>" tabindex="-1" aria-hidden="true"><img src="<?php echo esc_url($e['poster']); ?>" alt="" loading="lazy"></a>
                  <?php endif; ?>
                  <div class="mcerb-ev-body">
                    <?php if ($e['cats']) : ?><p class="mcerb-eyebrow"><?php echo esc_html(self::cats($e)); ?></p><?php endif; ?>
                    <h3 class="mcerb-ev-title"><a href="<?php echo esc_url($url); ?>"><?php echo esc_html($e['title']); ?></a></h3>
                    <p class="mcerb-ev-when"><?php echo esc_html(MCERB_Events::when($d)); ?></p>
                    <p class="mcerb-ev-price"><?php echo esc_html($is_ended ? __('Ended', 'mcerb') : self::price_line($e, $d['id'])); ?></p>
                    <?php if ($more > 0) : ?><p class="mcerb-help"><?php echo esc_html(sprintf(_n('+%d more date', '+%d more dates', $more, 'mcerb'), $more)); ?></p><?php endif; ?>
                  </div>
                </article>
              <?php endforeach; ?>
            </div>
          <?php endif; ?>
        </div>
        <?php
        return ob_get_clean();
    }

    public static function tickets($atts = []): string {
        self::assets(true);
        if (!empty($_GET['mcerb_pay'])) {
            return MCERB_Frontend::render();
        }
        $slug = (string) get_query_var('mcerb_event');
        $event_id = $slug !== '' ? MCERB_Events::by_slug($slug) : (isset($_GET['event']) ? absint($_GET['event']) : 0);
        if (!$event_id || get_post_type($event_id) !== MCERB_Events::TYPE || get_post_status($event_id) !== 'publish' || MCERB_Events::is_private($event_id)) {
            return self::events();
        }
        $e = MCERB_Events::config($event_id);
        $dates = MCERB_Events::dates($event_id, true);
        $want = $slug !== '' ? MCERB_Events::find_date($event_id, (string) get_query_var('mcerb_date')) : (isset($_GET['date']) ? absint($_GET['date']) : 0);
        $date = $dates[0] ?? null;
        $ended = !$dates ? (array_slice(MCERB_Events::dates($event_id), -1)[0] ?? null) : null; // an Ended event shows its last date
        foreach ($dates as $d) {
            if ($d['id'] === $want) {
                $date = $d;
            }
        }
        $left = $date ? MCERB_Events::left($e, $date['id']) : 0;
        $sold = $date ? MCERB_Events::sold($date['id']) : [];
        $max = (int) MCERB_Settings::get('max_persons');
        ob_start(); ?>
        <div class="mcerb mcerb-tickets" data-event="<?php echo (int) $event_id; ?>" data-date="<?php echo (int) ($date['id'] ?? 0); ?>"
             data-max="<?php echo esc_attr((string) ($left === null ? $max : min($max, $left))); ?>" data-currency="<?php echo esc_attr(MCERB_Settings::get('currency')); ?>">
          <div class="mcerb-tk-head">
            <?php if ($e['poster']) : ?><img class="mcerb-tk-poster" src="<?php echo esc_url($e['poster']); ?>" alt="<?php echo esc_attr(sprintf(__('Poster for %s', 'mcerb'), $e['title'])); ?>"><?php endif; ?>
            <div>
              <?php if ($e['cats']) : ?><p class="mcerb-eyebrow"><?php echo esc_html(self::cats($e)); ?></p><?php endif; ?>
              <h1 class="mcerb-h mcerb-tk-title"><?php echo esc_html($e['title']); ?></h1>
              <?php if ($date || $ended) : ?><p class="mcerb-ev-when"><?php echo esc_html(MCERB_Events::when($date ?: $ended)); ?></p><?php endif; ?>
              <div class="mcerb-tk-text"><?php echo wp_kses_post(wpautop($e['content'])); ?></div>
            </div>
          </div>
          <?php if ($ended) : ?>
            <p class="mcerb-note"><?php esc_html_e('This event has ended. Tickets are closed.', 'mcerb'); ?></p>
          <?php elseif (!$date) : ?>
            <p class="mcerb-note"><?php esc_html_e('This event has no dates coming up.', 'mcerb'); ?></p>
          <?php else : ?>
            <?php if (count($dates) > 1) : ?>
              <h2 class="mcerb-tk-step"><?php esc_html_e('Pick a date', 'mcerb'); ?></h2>
              <div class="mcerb-tk-dates">
                <?php foreach ($dates as $d) : $l = MCERB_Events::left($e, $d['id']); ?>
                  <a class="mcerb-tk-date<?php echo $l === 0 ? ' is-out' : ''; ?>" href="<?php echo esc_url(MCERB_Events::url($event_id, $d['id'])); ?>" <?php echo $d['id'] === $date['id'] ? 'aria-current="true"' : ''; ?>>
                    <strong><?php echo esc_html(wp_date('D, M j', $d['start'])); ?></strong>
                    <span><?php echo esc_html($l === 0 ? __('Sold out', 'mcerb') : MCERB_Rest::time_label($d['start'])); ?></span>
                  </a>
                <?php endforeach; ?>
              </div>
            <?php endif; ?>
            <?php if ($left === 0) : ?>
              <p class="mcerb-note"><?php esc_html_e('This date is sold out.', 'mcerb'); ?></p>
            <?php elseif (!$e['tickets']) : ?>
              <p class="mcerb-note"><?php esc_html_e('Tickets aren\'t on sale yet.', 'mcerb'); ?></p>
            <?php else : ?>
              <form class="mcerb-tk-form" novalidate>
                <h2 class="mcerb-tk-step"><?php esc_html_e('How many Persons?', 'mcerb'); ?></h2>
                <?php if ($left !== null) : ?><p class="mcerb-help"><?php echo esc_html(sprintf(_n('%d place left on this date.', '%d places left on this date.', $left, 'mcerb'), $left)); ?></p><?php endif; ?>
                <?php foreach ($e['tickets'] as $t) :
                    $cap = $t['stock'] ? max(0, $t['stock'] - ($sold[$t['id']] ?? 0)) : $max;
                    $id = 'mcerb-tk-' . $t['id']; ?>
                  <div class="mcerb-tk-row">
                    <label for="<?php echo esc_attr($id); ?>"><strong><?php echo esc_html($t['name']); ?></strong>
                      <span><?php echo esc_html($t['price'] > 0 ? MCERB_Frontend::money($t['price']) . ' ' . __('per Person', 'mcerb') : __('Free', 'mcerb')); ?><?php echo $cap === 0 ? ' · ' . esc_html__('Sold out', 'mcerb') : ''; ?></span></label>
                    <div class="mcerb-stepper">
                      <button type="button" class="mcerb-step" data-step="-1" aria-label="<?php echo esc_attr(sprintf(__('One fewer %s', 'mcerb'), $t['name'])); ?>" <?php disabled($cap, 0); ?>>−</button>
                      <input id="<?php echo esc_attr($id); ?>" type="number" inputmode="numeric" min="0" max="<?php echo (int) min($cap, $max); ?>" value="0"
                             data-ticket="<?php echo esc_attr($t['id']); ?>" data-price="<?php echo esc_attr((string) $t['price']); ?>" <?php disabled($cap, 0); ?>>
                      <button type="button" class="mcerb-step" data-step="1" aria-label="<?php echo esc_attr(sprintf(__('One more %s', 'mcerb'), $t['name'])); ?>" <?php disabled($cap, 0); ?>>+</button>
                    </div>
                  </div>
                <?php endforeach; ?>
                <p class="mcerb-summary-line" aria-live="polite"><strong class="mcerb-tk-count"></strong> <span class="mcerb-tk-total"></span></p>
                <div class="mcerb-details-fields">
                  <?php foreach (['name' => [__('Name', 'mcerb'), 'text', 'name'], 'phone' => [__('Mobile number', 'mcerb'), 'tel', 'tel'], 'email' => [__('Email', 'mcerb'), 'email', 'email']] as $k => $f) : ?>
                    <div class="mcerb-field">
                      <label for="mcerb-tk-f-<?php echo esc_attr($k); ?>"><?php echo esc_html($f[0]); ?></label>
                      <input id="mcerb-tk-f-<?php echo esc_attr($k); ?>" name="<?php echo esc_attr($k); ?>" type="<?php echo esc_attr($f[1]); ?>" autocomplete="<?php echo esc_attr($f[2]); ?>" required aria-describedby="mcerb-tk-f-<?php echo esc_attr($k); ?>-err">
                      <p class="mcerb-error" id="mcerb-tk-f-<?php echo esc_attr($k); ?>-err"></p>
                    </div>
                  <?php endforeach; ?>
                </div>
                <p class="mcerb-error mcerb-tk-error" role="alert"></p>
                <button type="submit" class="mcerb-btn" disabled><?php esc_html_e('Continue', 'mcerb'); ?></button>
              </form>
            <?php endif; ?>
          <?php endif; ?>
        </div>
        <?php
        return ob_get_clean();
    }
}
