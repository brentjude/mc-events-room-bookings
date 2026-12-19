# MC Events + Room Bookings

A WordPress plugin that lets a venue sell places at events and rent rooms by the hour, paid by manual transfer and confirmed by hand. Made to be reused across venues.

## Rooms

**Room**:
A space a **Guest** can rent by the hour. A venue has one or more; with one, the Guest never picks it.
_Avoid_: Space, venue, studio

**Hour**:
One bookable box on a **Room**'s day. Hours start on the hour or on the half hour (9:00 or 9:30), as the Room is set up, and are always one hour long.
_Avoid_: Slot, time slot, session

**Room booking**:
One unbroken run of **Hours** in one **Room** on one day, made by one **Guest**. Hours that aren't next to each other are separate Room bookings.
_Avoid_: Reservation, rental, appointment

**Unavailable**:
An **Hour** a Guest can't pick, shown with its reason: Booked, an **Event**'s name, or Closed. A **Block** shows as plain Unavailable with no name.
_Avoid_: Crash out, taken, struck out

**Block**:
Hours an admin closes on purpose, with a note only admins see, for anything that isn't an **Event** (maintenance, a staff meeting).
_Avoid_: Hold, blackout

## Events

**Event**:
A happening at the venue with one or more **Event dates**, one or more **Ticket types** and a cap on **Persons**. It can make chosen **Rooms**' Hours Unavailable while it runs. Public unless it is a **Private event**.
_Avoid_: Activity, class, workshop (as the general term)

**Event address**:
The web address of one **Event**, made from its name: /events/paint-your-mug/, and /events/paint-your-mug/2026-12-19/ for one **Event date** (with the time added when the Event runs twice that day). The name part can be edited on the Event screen.
_Avoid_: Event link, URL, slug (in Guest-facing text)

**Event date**:
One date and time an **Event** runs. A repeating Event has many; places and sales count per Event date.
_Avoid_: Occurrence, instance, session

**Ended event**:
An **Event** whose every **Event date** is over. It stays on the Events list and its own page so people can see what ran, but tickets are closed.
_Avoid_: Past event, archived event, expired event

**Private event**:
An **Event** Guests never see and that sells no tickets, such as a birthday a host has booked. It still makes its **Rooms**' Hours Unavailable, shown as plain Unavailable with no name.
_Avoid_: Block (for an event), closed event, exclusive

**Event fee**:
What the host pays the venue for an **Event**, recorded by an admin and seen only by admins. Not paid through the plugin.
_Avoid_: Event price, cost, rental

**Event category**:
A label that groups **Events** for filtering, such as Workshops or Talks.
_Avoid_: Tag, type, genre

**Ticket type**:
One priced option for an **Event**, charged per **Person**, such as "Mug + coffee combo, ₱450". Simple Events have one.
_Avoid_: Pack, package, tier

**Person**:
One place at an **Event date**. A **Guest** buys one or more Persons of one or more **Ticket types**.
_Avoid_: Seat, pax, head, ticket

**Event purchase**:
The Persons one **Guest** buys for one **Event date** in one go.
_Avoid_: Order, event booking, registration

## Paying

**Payment method**:
How a **Guest** pays a booking or purchase: GCash or Bank transfer, or Cash for a **Walk-in** only. The Guest picks one on the pay step, which then shows only that method's details, and it is kept on the booking.
_Avoid_: Payment option, channel, mode

**Promo code**:
A code a Guest types to lower the price of one **Room booking** or **Event purchase**, either a percentage off or a fixed amount off the whole total, never below ₱0. One per booking. It works for Rooms, Events or both, between a start and end date, up to a total number of uses and once per Guest email. A use counts while the booking is Waiting for payment or Confirmed.
_Avoid_: Coupon, voucher, discount code

**Walk-in**:
A **Room booking** or **Event purchase** an admin enters for a Guest at the counter. It is Confirmed at once, paid in Cash or another **Payment method**, and follows the same rules for taken Hours and sold-out Event dates.
_Avoid_: Manual booking, internal booking, counter sale

**Terms**:
The venue's rules a **Guest** must agree to before paying, or before confirming when there's nothing to pay. Room bookings and Event purchases each have their own. The time the Guest agreed is kept on the booking. **Walk-ins** skip it.
_Avoid_: Policy, T&C (in Guest-facing text), agreement

**Booking** (admin screens only):
Either a **Room booking** or an **Event purchase**, when admins see them together, as on the Bookings screen and the Calendar. Guest pages keep the two names apart.
_Avoid_: Order, reservation, entry

**Booking status**:
Where a **Booking** stands: Waiting for payment, Confirmed, Declined, or Expired (its **Hold** ran out). Only Waiting for payment and Confirmed hold time or places.
_Avoid_: Pending (in admin text), state

**Delete** (a Booking):
Removing a **Booking** for good, with its receipt, sending no email. Unlike Decline, which keeps it as Declined and tells the Guest.
_Avoid_: Remove, purge, cancel

**Hold**:
The time a **Room booking** or **Event purchase** keeps its place while the venue waits for payment: 24 hours, or until 1 hour before the start, whichever comes first.
_Avoid_: Reservation window, pending period

**Credit**:
The amount a **Guest** can spend on food and drinks during a **Room booking**, equal to what they actually paid.
_Avoid_: Consumable, voucher, balance

**Reference**:
The code that identifies one booking or purchase, shown to the Guest and typed in the transfer note.
_Avoid_: Booking ID, order number

**Guest**:
The person who books a **Room** or makes an **Event purchase**.
_Avoid_: Customer, client, user, member

**Guest account**:
A login a **Guest** makes themself on the My bookings page with their name, mobile, email and a password. Never made for them by a booking. Optional: Guests can always book without one.
_Avoid_: Customer account, member, profile, user (in Guest-facing text)

**My bookings**:
The page where a Guest logs in, makes a **Guest account** or resets a password, and then sees their **Room bookings** and **Event purchases**, Upcoming and Past.
_Avoid_: My account, dashboard, profile

**Verified email**:
The email of a **Guest account** once the Guest has opened the link sent to it. Bookings made with that email before the account existed show in My bookings only after this; bookings made while logged in show at once.
_Avoid_: Confirmed email (that word belongs to bookings), activated account

**Booking email**:
An email to the **Guest** about one **Room booking** or **Event purchase**: Booking received (waiting for payment, or "You're booked" when there's nothing to pay), Booking confirmed, or Booking declined. The venue edits each one's subject, message and note; the booking details in it are always filled in by the plugin.
_Avoid_: Notification, receipt, template

**Venue staff**:
A person at the venue who confirms or declines payments, adds **Blocks** and books for walk-ins, but can't change prices, Rooms or settings.
_Avoid_: Admin, cashier, moderator
