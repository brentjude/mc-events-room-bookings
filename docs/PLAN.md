# Plan: MC Events + Room Bookings

Settled on 2026-12-14. Terms as in `GLOSSARY.md`. No venue's details live in the plugin; each venue's values are typed into wp-admin.

## Repo
- `brentjude/mc-events-room-bookings`, **public**, licence GPL-2.0-or-later.
- Nothing venue-specific in it: no GCash or bank details, prices, photos or names.

## Rooms and Room bookings
- Many Rooms are supported; with one Room the picker is hidden.
- Each Room has: name, seats, price per Hour, Credit on or off, minimum Hours, Hours start on :00 or :30, open hours per weekday, blocked dates. No maximum: a booking can run until closing.
- Booking is a calendar:
  - a month view: a dot on days with Events, grey on fully taken days;
  - tap a day to see its Hours as boxes.
- A Room booking is one unbroken run of Hours:
  - tap an Hour to start;
  - tap the next Hour to extend;
  - tap an end Hour again to remove it;
  - tapping a middle Hour removes it and everything after;
  - tapping an Hour that isn't next to the run starts a new run.
- Unavailable Hours show their reason:
  - Booked, with no names;
  - the Event's name, linked;
  - Closed;
  - a Block shows only as "Unavailable".
- Guests can book up to 60 days ahead and up to 2 hours before the start. Admins can change both.

## Events
- An Event has:
  - one or more Event dates, so it can repeat (weekly or on chosen dates); places and sales count per Event date;
  - Event categories, which the admin adds and renames;
  - one or more Ticket types, each priced per Person;
  - an optional cap on Persons per Event date, and an optional stock limit per Ticket type; "Sold out" shows when either runs out;
  - a "blocks rooms" switch, on by default, with the Rooms to block ticked (default: all).
- An Event purchase is any number of Persons across the Ticket types, up to 10 per purchase (editable), for one Event date.
- A ₱0 Ticket type skips payment and confirms straight away.

## Paying
- Manual transfer to GCash or bank, as in the mockups:
  - the Guest uploads the receipt;
  - the place is held (the Hold) for 24 hours, or until 1 hour before the start, whichever comes first;
  - Venue staff or an admin confirms or declines.
- Promo codes:
  - percentage off or fixed amount off;
  - applies to rooms, events or both;
  - start and end date, total uses, one use per Guest;
  - no minimum spend.
- Credit equals what the Guest actually paid, after any Promo code.
- References use a prefix set in Settings: `ABC-R-…` for Room bookings, `ABC-E-…` for Event purchases.
- Refunds happen outside the plugin.

## Guests
- The first booking creates a WordPress account from the Guest's email and emails a "set your password" link. Login and password reset are WordPress's own.
- My bookings shows Upcoming and Past, with each one's status and Reference.
- A Guest can cancel only while the booking is waiting for payment. After it's confirmed they contact the venue; admins can cancel or move it.

## Emails (email only, wording editable)
- To the Guest: received (with payment details), confirmed, declined, Hold expired, reminder the day before.
- To the admin: new booking or purchase, with the receipt attached.

## Admin
- Screens:
  - Calendar: every Room booking, Block and Event;
  - Waiting for payment: each with its receipt and Confirm or Decline;
  - Bookings and purchases: search and CSV export;
  - Rooms;
  - Events;
  - Promo codes;
  - Settings: payment details, Hold, how far ahead, emails, Reference prefix.
- Venue staff role: confirms or declines payments, adds Blocks, books for walk-ins (marked paid at the counter). Can't change prices, Rooms or settings.
- Blocks: admins close Hours on purpose, with a note only admins see. Private events are Blocks.

## On the pages
- The plugin's own UI (HTML, CSS, JS) is wrapped as **Elementor widgets** so pages stay Elementor-only and get styled in the Elementor panel. It also has **shortcodes** for sites without Elementor.
- The widgets:
  - Booking calendar;
  - Next event (the Events page hero);
  - Events list (with the category filters);
  - Event tickets;
  - My bookings.
- Pages:
  - Home: "Check times" sends the Guest to Book a room with the date already picked.
  - Events: a hero showing the next Event, then the Events list.
  - Book a room, and My bookings: the plugin widgets.

## Not in this plan
- Online payment gateways, SMS, refunds in the plugin.
- A home-page events calendar.

## Milestones
1. **Room bookings, manual payment** (done, 0.1.0): Rooms, the availability engine, the calendar (month, day, Hour boxes, name, mobile, email), the pay step (payment details, Reference, receipt upload), the Waiting for payment list with Confirm and Decline, the Unavailable reasons Booked and Closed, the `[mcerb_booking]` shortcode and the Booking calendar Elementor widget.
2. **Blocks and Events** (done, 0.2.0): Events, Event dates (one by one or repeating weekly), Event categories, Ticket types with Persons, the cap and stock rules, Event purchases with the same pay step (a ₱0 purchase confirms straight away), Blocks, Events and Blocks holding Room time (an Event date that clashes with a Room booking doesn't block, and the admin is told which Reference), the Unavailable reasons Event and Blocked, Event dots on the month, the `[mcerb_next_event]`, `[mcerb_events]` and `[mcerb_tickets]` shortcodes and their Elementor widgets.
3. Promo codes, Guest accounts and My bookings, Credit.
4. Emails (receipt attached), Venue staff role, walk-ins, CSV export.

## Running the tests
- `php tests/availability-test.php`
- `node tests/selection-test.js`
