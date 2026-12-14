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
     * $taken: unit start timestamps already held, as array keys.
     * Returns ['open' => bool, 'hours' => [['start','end','state','reason']]], state free|booked|closed.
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
            } elseif (isset($taken[$t]) || isset($taken[$t + self::UNIT])) {
                $state = 'booked';
                $reason = 'booked';
            } else {
                $state = 'free';
                $reason = '';
            }
            $hours[] = ['start' => $t, 'end' => $t + 3600, 'state' => $state, 'reason' => $reason];
        }
        return ['open' => true, 'hours' => $hours];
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
