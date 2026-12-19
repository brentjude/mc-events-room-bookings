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
  - a "blocks rooms" switch, on by default, with the Rooms to block ticked (default: all);
  - a Private switch: a Private event is hidden from every public page (no Event dot either) and sells no tickets, but still blocks its Rooms, shown as plain Unavailable (user, 2026-12-14);
  - an optional Event fee on any Event, admin-only: what the host pays the venue, recorded, not paid through the plugin (user, 2026-12-14).
- The Event edit screen: a table of saved Event dates with "+ Add date" (one row at a time; unsold dates editable in place, sold ones locked) and a "Repeat weekly" helper that opens on demand; Ticket types as rows with "+ Add ticket type" and a remove on each row, starting with one empty row; the cap as one field under them (user, 2026-12-14).
- An Event purchase is any number of Persons across the Ticket types, up to 10 per purchase (editable), for one Event date.
- A ₱0 Ticket type skips payment and confirms straight away.

## Paying
- Manual transfer to GCash or bank, as in the mockups:
  - the Guest first chooses a Payment method (GCash or Bank transfer; only methods with details in Settings show, and a lone one is picked for them), and the pay step shows only that method's details and QR;
  - the choice is saved on the booking and can change until the receipt is sent; the upload waits for a choice; admins see it in Waiting for payment (user, 2026-12-14);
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
- No account is ever made for a Guest by a booking. The Guest email links to My bookings, where the Guest logs in or makes a Guest account themself (user, 2026-12-14, replaces the earlier "set your password" account).
- Log in, Create account, Forgot password and Reset password all happen on the My bookings page, never on WordPress's own login screen; after logging in or making an account the Guest lands on My bookings (user, 2026-12-14).
- A booking made while logged in belongs to that account. A booking made while logged out shows in the account with the same email only once that email is a Verified email, so nobody can see another person's bookings by typing their email (2026-12-14).
- Guest accounts are Subscribers: no admin bar, and wp-admin sends them back to My bookings. Create account has a hidden field for bots and a limit of 5 account or email requests an hour from one connection.
- Logged-in Guests get the booking form filled in with their name, mobile and email.
- A Guest's own cancel (only while waiting for payment) frees the Hours or places at once; the booking shows as Cancelled to the Guest and in the admin lists (user, 2026-12-14).
- No separate Customers screen: the Bookings and purchases screen searches by name, email or mobile (user, 2026-12-14).
- My bookings shows Upcoming and Past, with each one's status and Reference.
- A Guest can cancel only while the booking is waiting for payment. After it's confirmed they contact the venue; admins can cancel or move it.

## Emails (email only, wording editable)
- Sent with WordPress's own `wp_mail`, so any SMTP plugin the site uses carries them; the plugin has no SMTP settings of its own (user, 2026-12-14).
- Settings is split into tabs: General (Reference prefix, Hold, pages), Payment (GCash, bank, QR codes), Notifications (admin recipients, defaulting to the site admin email; sender name and address; an on/off switch per email) (user, 2026-12-14).
- First two emails, in 0.3.0: to the admin, "New booking or purchase" (Reference, Guest, what, total, link to Waiting for payment); to the Guest, "We got your booking" (Reference, total, pay link, Hold deadline). The rest come later (user, 2026-12-14).
- Live sites send through an SMTP plugin such as FluentSMTP; tests catch the emails in code (user, 2026-12-14).
- Booking emails to the Guest, in 0.6.0: Booking received (or "You're booked" when there's nothing to pay), Booking confirmed, Booking declined. Each has an on/off switch and an editable subject, message and note in Settings > Notifications, with {name}, {what} and {ref}; the details (Reference, when, total, pay link, My bookings link) are always added by the plugin. Plain text. Decline has an optional reason that goes under the message. "Send a test to me" sends all four, as saved, to the admin addresses (user, 2026-12-14).
- Later: Hold expired, reminder the day before.
- To the admin: new booking or purchase, with the receipt attached.

## Admin
- Screens:
  - Bookings (was Waiting for payment, 2026-12-14): Room bookings and Event purchases in one table (Reference, Guest, Type, When, Total with Payment method, Status with the receipt, actions), status filters with counts (Waiting for payment first, Confirmed, Declined or expired, All), one search over Reference, name, email and mobile, soonest first, 50 a page; the menu shows how many are waiting. Confirm, Decline, and Delete (for good, with the receipt, no email, after a confirm box). CSV export later;
  - Calendar (2026-12-14): one month, Previous / Today / Next; each day lists chips with the time: Room bookings (confirmed solid, waiting outlined), Events (with Persons sold), Private events (locked), Blocks; declined and expired left out; a chip opens the booking or the edit screen; a legend; "+N more" when a day is full;
  - Rooms;
  - Events;
  - Promo codes;
  - Settings: payment details, Hold, how far ahead, emails, Reference prefix.
- Venue staff role: confirms or declines payments, adds Blocks, books for walk-ins (marked paid at the counter). Can't change prices, Rooms or settings.
- Blocks: admins close Hours on purpose, with a note only admins see. Private events are Events with the Private switch (user, 2026-12-14).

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
3. **Event screen and Payment method** (done, 0.3.0): Private events, Event fee, the new Event edit screen (dates and Ticket types as rows with "+"), Payment method on the pay step, Settings in tabs with Notifications, the two first emails.
4. **Admin Bookings and Calendar** (done, 0.4.0): the Bookings screen, Delete, the Calendar screen.
5. **Guest accounts and Event addresses** (done, 0.5.0): My bookings with Log in, Create account, Forgot and Reset password, the Verified email link, Event addresses with redirects from the old links.
6. **Booking emails** (done, 0.6.0): Booking confirmed and Booking declined (with an optional reason), and the editable Booking emails with a test send.
7. Promo codes, Guest cancel, Credit, the booking form filled in for logged-in Guests.
8. Emails (receipt attached, Hold expired, reminder), Venue staff role, walk-ins, CSV export.

## Running the tests
- `php tests/availability-test.php`
- `node tests/selection-test.js`

## 0.7.0 (settled 2026-12-18)

- **Wording:** Event purchases say tickets ("Your tickets", ticket order), Room bookings say booking, on the pay page, My bookings and emails. The Notifications tab has two sets of the 4 Guest emails: Room bookings and Event purchases.
- **Promo codes:** a field with Apply on the details form of Book a room and Event tickets; if none was entered, the same field above the Your booking / Your tickets card on the pay page. The card shows the code, what it took off and the new total, refreshed at once. Rules as in GLOSSARY (whole total, never below ₱0, one per booking, use counts while Waiting for payment or Confirmed). Credit = what was paid after the code.
- **₱0 after a code:** confirmed straight away, no admin check. On the form it skips the pay step; on the pay page "Choose how you'll pay" and the receipt upload hide and a Confirm booking button shows.
- **Promo codes screen** under Bookings: list (code, % or ₱, Rooms/Events, dates, uses "3 of 20", On/Off), add, edit; delete only if never used, else turn Off. Code and amount off shown on each Booking and in emails.
- **Terms:** Settings > Terms tab, one text box for Room bookings and one for Event purchases. Checkbox "I agree to the Terms and conditions" with Read the terms opening the text in place, required before Upload receipt, before Confirm booking (₱0 on the pay page), or on the form when the form's code makes it ₱0. Time agreed saved and shown to admins. Empty box = no checkbox. Not in emails.
- **Walk-ins:** Add walk-in on the Bookings screen (admins for now): Room booking or Event tickets, name and mobile required, email optional, Promo code, Payment method incl. Cash (walk-ins only). Confirmed at once, no Hold, no receipt, no Terms. Same clash and sold-out rules. Booking confirmed email only when an email is given.
- **Release:** one version 0.7.0, tested on the local site, pushed only on the user's OK, zip for live (replaces the uninstalled 0.6.0).

## 0.7.1 (settled 2026-12-19)

- **Ended events stay visible.** The Events list shows upcoming Events first (soonest first), then Ended events (most recent first), no time limit. An Ended event's card reads "Ended" and still opens its page.
- The Events list widget and `[mcerb_events]` get "Show ended events" (`ended="yes"`), on by default.
- An Ended event's page keeps its poster, date and details, and shows "This event has ended. Tickets are closed." in place of the ticket form. Purchases were already refused once a date starts.
- An Event with several dates: the card uses its soonest upcoming date; only when every date is over does it show the last date as Ended. Past dates leave "Pick a date" while any upcoming one remains.
- The "Next event" hero stays upcoming only.
