<?php
/**
 * Availability rules as pure functions over plain arrays: no WordPress, no database.
 * A Room's day is a list of one-hour Hours; each Hour is two 30-minute units.
 * Times in and out are Unix timestamps; the date maths runs in the venue's time zone.
 */

defined('ABSPATH') || defined('MCERB_TEST') || exit;

class MCERB_Availability {
    const UNIT = 1800;

    /**
     * Hours of one Room on one local date.
     * $room: start_minute (0|30), hours (weekday 0=Sun => ['09:00','21:00'] or null), blocked (Y-m-d list).
     * $taken: unit start timestamp => who holds it: true (a Room booking), or ['reason' => 'event', 'label' => name]
     *         or ['reason' => 'block'].
     * Returns ['open' => bool, 'hours' => [['start','end','state','reason','label']]], state free|booked|closed,
     * reason ''|booked|event|block|too_soon|too_far.
     */
    public static function day(array $room, string $date, DateTimeZone $tz, int $now, array $taken, int $lead_minutes, int $ahead_days): array {
        $day = DateTimeImmutable::createFromFormat('!Y-m-d', $date, $tz);
        if (!$day || $day->format('Y-m-d') !== $date) {
            return ['open' => false, 'hours' => []];
        }
        $span = $room['hours'][(int) $day->format('w')] ?? null;
        if (!$span || in_array($date, $room['blocked'] ?? [], true)) {
            return ['open' => false, 'hours' => []];
        }
        $open  = self::at($day, $span[0]);
        $close = self::at($day, $span[1])->getTimestamp();
        $start = self::first_start($open, (int) ($room['start_minute'] ?? 0));

        $earliest = $now + $lead_minutes * 60;
        $last_day = (new DateTimeImmutable('@' . $now))->setTimezone($tz)->setTime(0, 0)->modify('+' . $ahead_days . ' days');
        $too_far  = $day > $last_day;

        $hours = [];
        for ($t = $start; $t + 3600 <= $close; $t += 3600) {
            if ($too_far || $t < $earliest) {
                $state = 'closed';
                $reason = $too_far ? 'too_far' : 'too_soon';
                $label = '';
            } elseif (isset($taken[$t]) || isset($taken[$t + self::UNIT])) {
                $state = 'booked';
                $hold = self::holder($taken[$t] ?? null, $taken[$t + self::UNIT] ?? null);
                $reason = $hold['reason'];
                $label = $hold['label'];
            } else {
                $state = 'free';
                $reason = '';
                $label = '';
            }
            $hours[] = ['start' => $t, 'end' => $t + 3600, 'state' => $state, 'reason' => $reason, 'label' => $label];
        }
        return ['open' => true, 'hours' => $hours];
    }

    /** Units covering start..end, rounded outward to the half hour (an Event at 4:15 to 6:50 takes 4:00 to 7:00). */
    public static function span_units(int $start, int $end): array {
        $out = [];
        for ($t = intdiv($start, self::UNIT) * self::UNIT; $t < $end; $t += self::UNIT) {
            $out[] = $t;
        }
        return $out;
    }

    /**
     * Can a Guest buy these Persons for one Event date? Returns '' or an error code:
     * empty, too_many (over the per-purchase limit), unknown, ticket_sold_out, sold_out (the date's cap).
     * $tickets: id => ['stock' => int, 0 = no limit]; $want: id => Persons; $sold: id => Persons already held;
     * $cap: Persons per Event date, 0 = no cap; $max: Persons per purchase.
     */
    public static function check_tickets(array $tickets, array $want, array $sold, int $cap, int $max): string {
        $want = array_filter(array_map('intval', $want), function ($n) { return $n > 0; });
        $total = array_sum($want);
        if (!$total) {
            return 'empty';
        }
        if ($total > $max) {
            return 'too_many';
        }
        foreach ($want as $id => $n) {
            if (!isset($tickets[$id])) {
                return 'unknown';
            }
            $stock = (int) ($tickets[$id]['stock'] ?? 0);
            if ($stock && ($sold[$id] ?? 0) + $n > $stock) {
                return 'ticket_sold_out';
            }
        }
        if ($cap && array_sum($sold) + $total > $cap) {
            return 'sold_out';
        }
        return '';
    }

    /** What to show for an Hour whose two halves may be held by different things. An Event's name wins, then Booked. */
    private static function holder($a, $b): array {
        $out = ['reason' => 'block', 'label' => ''];
        foreach ([$a, $b] as $h) {
            if ($h === null) {
                continue;
            }
            if (!is_array($h)) {
                $h = ['reason' => 'booked'];
            }
            $r = $h['reason'] ?? 'booked';
            if ($r === 'event') {
                return ['reason' => 'event', 'label' => (string) ($h['label'] ?? '')];
            }
            if ($r === 'booked') {
                $out = ['reason' => 'booked', 'label' => ''];
            }
        }
        return $out;
    }

    /** free: at least one free Hour; full: some Hours booked, none free; closed: nothing bookable. */
    public static function day_state(array $day): string {
        if (!$day['open'] || !$day['hours']) {
            return 'closed';
        }
        $booked = false;
        foreach ($day['hours'] as $h) {
            if ($h['state'] === 'free') {
                return 'free';
            }
            $booked = $booked || $h['state'] === 'booked';
        }
        return $booked ? 'full' : 'closed';
    }

    /**
     * Checks a chosen run of Hours against a day from day(). Returns '' when fine, else an error code:
     * empty, not_free, not_unbroken, too_short.
     */
    public static function check_run(array $day, array $starts, int $min_hours): string {
        if (!$starts) {
            return 'empty';
        }
        $starts = array_values(array_unique(array_map('intval', $starts)));
        sort($starts);
        $free = [];
        foreach ($day['hours'] as $h) {
            if ($h['state'] === 'free') {
                $free[$h['start']] = true;
            }
        }
        foreach ($starts as $i => $s) {
            if (!isset($free[$s])) {
                return 'not_free';
            }
            if ($i > 0 && $s !== $starts[$i - 1] + 3600) {
                return 'not_unbroken';
            }
        }
        return count($starts) < max(1, $min_hours) ? 'too_short' : '';
    }

    /** The 30-minute unit starts a run of Hours holds. */
    public static function units(array $starts): array {
        $units = [];
        foreach ($starts as $s) {
            $units[] = (int) $s;
            $units[] = (int) $s + self::UNIT;
        }
        $units = array_values(array_unique($units));
        sort($units);
        return $units;
    }

    /** The Hold ends after $hold_hours or 1 hour before the start, whichever comes first. */
    public static function hold_until(int $now, int $start, int $hold_hours): int {
        return min($now + $hold_hours * 3600, $start - 3600);
    }

    private static function at(DateTimeImmutable $day, string $hm): DateTimeImmutable {
        $parts = explode(':', $hm);
        return $day->setTime((int) $parts[0], (int) ($parts[1] ?? 0));
    }

    /** The first Hour starts at the opening time, moved forward to the Room's :00 or :30. */
    private static function first_start(DateTimeImmutable $open, int $start_minute): int {
        $minute = (int) $open->format('i');
        $delta = ($start_minute - $minute + 60) % 60;
        return $open->getTimestamp() + $delta * 60;
    }
}
