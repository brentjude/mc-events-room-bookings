<?php
// Run: php tests/availability-test.php  (exits 1 if any check fails)
define('MCERB_TEST', true);
require __DIR__ . '/../includes/class-availability.php';

$fails = 0;
function check($ok, $what) {
    global $fails;
    echo ($ok ? 'ok   ' : 'FAIL ') . $what . "\n";
    if (!$ok) { $fails++; }
}

$tz = new DateTimeZone('Asia/Manila');
$at = function ($s) use ($tz) { return (new DateTimeImmutable($s, $tz))->getTimestamp(); };
$room = [
    'start_minute' => 0,
    'hours' => [0 => ['09:00', '21:00'], 1 => null, 2 => ['09:00', '21:00'], 3 => ['09:00', '21:00'],
                4 => ['09:00', '21:00'], 5 => ['09:00', '21:00'], 6 => ['09:00', '21:00']],
    'blocked' => ['2026-12-25'],
];
$now = $at('2026-12-14 08:00'); // a Monday

// Opening hours, Monday closed, blocked date
$d = MCERB_Availability::day($room, '2026-12-15', $tz, $now, [], 120, 60);
check(count($d['hours']) === 12, '12 Hours from 9 AM to 9 PM');
check($d['hours'][0]['start'] === $at('2026-12-15 09:00') && end($d['hours'])['end'] === $at('2026-12-15 21:00'), 'first 9 AM, last ends 9 PM');
check(!MCERB_Availability::day($room, '2026-12-14', $tz, $now, [], 120, 60)['open'], 'Monday is closed');
check(!MCERB_Availability::day($room, '2026-12-25', $tz, $now, [], 120, 60)['open'], 'blocked date is closed');
check(!MCERB_Availability::day($room, '2026-02-30', $tz, $now, [], 120, 60)['open'], 'impossible date is closed');

// Half-hour starts
$half = $room; $half['start_minute'] = 30;
$d = MCERB_Availability::day($half, '2026-12-15', $tz, $now, [], 120, 60);
check($d['hours'][0]['start'] === $at('2026-12-15 09:30') && count($d['hours']) === 11, ':30 room starts 9:30, 11 Hours');

// Lead time and how far ahead
$d = MCERB_Availability::day($room, '2026-12-16', $tz, $at('2026-12-16 10:30'), [], 120, 60);
check($d['hours'][3]['state'] === 'closed' && $d['hours'][4]['state'] === 'free', '2 hours lead: 12 PM closed, 1 PM free at 10:30');
check(MCERB_Availability::day($room, '2027-02-13', $tz, $now, [], 120, 60)['hours'][0]['reason'] === 'too_far', 'day 61 out is too far');
check(MCERB_Availability::day($room, '2027-02-12', $tz, $now, [], 120, 60)['hours'][0]['state'] === 'free', 'day 60 out is open');

// Taken units, including a half-hour overlap from a :30 booking
$taken = [$at('2026-12-15 11:00') => 1, $at('2026-12-15 11:30') => 1, $at('2026-12-15 13:30') => 1];
$d = MCERB_Availability::day($room, '2026-12-15', $tz, $now, $taken, 120, 60);
check($d['hours'][2]['state'] === 'booked', '11 AM booked');
check($d['hours'][4]['state'] === 'booked', '1 PM booked by a 1:30 unit');
check(MCERB_Availability::day_state($d) === 'free', 'day with free Hours is free');

$all = [];
foreach ($d['hours'] as $x) { $all[$x['start']] = 1; $all[$x['start'] + 1800] = 1; }
check(MCERB_Availability::day_state(MCERB_Availability::day($room, '2026-12-15', $tz, $now, $all, 120, 60)) === 'full', 'fully taken day is full');
check(MCERB_Availability::day_state(MCERB_Availability::day($room, '2026-12-14', $tz, $now, [], 120, 60)) === 'closed', 'Monday state is closed');

// Runs of Hours
$h = function ($t) use ($at) { return $at('2026-12-15 ' . $t); };
check(MCERB_Availability::check_run($d, [$h('09:00'), $h('10:00')], 1) === '', '9 to 11 is fine');
check(MCERB_Availability::check_run($d, [$h('10:00'), $h('09:00')], 1) === '', 'order does not matter');
check(MCERB_Availability::check_run($d, [$h('09:00'), $h('12:00')], 1) === 'not_unbroken', '9 and 12 are not unbroken');
check(MCERB_Availability::check_run($d, [$h('10:00'), $h('11:00')], 1) === 'not_free', 'run into a booked Hour is refused');
check(MCERB_Availability::check_run($d, [$h('09:00')], 2) === 'too_short', 'minimum Hours enforced');
check(MCERB_Availability::check_run($d, [], 1) === 'empty', 'empty run refused');
check(MCERB_Availability::check_run($d, [$h('09:15')], 1) === 'not_free', 'a time that is not an Hour start is refused');

// Units and Hold
check(MCERB_Availability::units([$h('10:00'), $h('09:00')]) === [$h('09:00'), $h('09:30'), $h('10:00'), $h('10:30')], 'two Hours are four units, sorted');
check(MCERB_Availability::hold_until($now, $now + 100 * 3600, 24) === $now + 24 * 3600, 'Hold is 24 hours when the start is far');
check(MCERB_Availability::hold_until($now, $now + 5 * 3600, 24) === $now + 4 * 3600, 'Hold ends 1 hour before a near start');

// Who holds an Hour (milestone 2)
$ev = [$h('09:00') => ['reason' => 'event', 'label' => 'Quiz night'], $h('09:30') => ['reason' => 'event', 'label' => 'Quiz night'],
       $h('10:00') => ['reason' => 'block'], $h('10:30') => ['reason' => 'block'],
       $h('11:00') => true, $h('11:30') => ['reason' => 'block'], $h('12:30') => ['reason' => 'event', 'label' => 'Talk']];
$e = MCERB_Availability::day($room, '2026-12-15', $tz, $now, $ev, 120, 60);
check($e['hours'][0]['reason'] === 'event' && $e['hours'][0]['label'] === 'Quiz night', 'an Event Hour shows its name');
check($e['hours'][1]['reason'] === 'block' && $e['hours'][1]['label'] === '', 'a Block shows no name');
check($e['hours'][2]['reason'] === 'booked', 'booking beats Block in a shared Hour');
check($e['hours'][3]['reason'] === 'event' && $e['hours'][3]['state'] === 'booked', 'half an Hour held by an Event makes it Unavailable');
check(MCERB_Availability::check_run($e, [$h('09:00')], 1) === 'not_free', 'an Event Hour cannot be booked');

// Event spans and Persons
check(MCERB_Availability::span_units($h('16:15'), $h('18:50')) === [$h('16:00'), $h('16:30'), $h('17:00'), $h('17:30'), $h('18:00'), $h('18:30')], 'Event time rounds outward to units');
check(MCERB_Availability::span_units($h('16:00'), $h('17:00')) === [$h('16:00'), $h('16:30')], 'an on-the-hour Event takes exactly its units');
$tk = ['a' => ['stock' => 0], 'b' => ['stock' => 5]];
check(MCERB_Availability::check_tickets($tk, ['a' => 2, 'b' => 1], [], 0, 10) === '', 'Persons within limits are fine');
check(MCERB_Availability::check_tickets($tk, ['a' => 0], [], 0, 10) === 'empty', 'no Persons is empty');
check(MCERB_Availability::check_tickets($tk, ['a' => 11], [], 0, 10) === 'too_many', 'per-purchase limit');
check(MCERB_Availability::check_tickets($tk, ['x' => 1], [], 0, 10) === 'unknown', 'unknown Ticket type refused');
check(MCERB_Availability::check_tickets($tk, ['b' => 2], ['b' => 4], 0, 10) === 'ticket_sold_out', 'Ticket type stock');
check(MCERB_Availability::check_tickets($tk, ['a' => 2], ['a' => 3, 'b' => 4], 8, 10) === 'sold_out', 'cap per Event date counts every Ticket type');
check(MCERB_Availability::check_tickets($tk, ['a' => 2], ['a' => 3, 'b' => 4], 9, 10) === '', 'the last places up to the cap can be bought');

echo $fails ? "\n$fails failed\n" : "\nall passed\n";
exit($fails ? 1 : 0);
