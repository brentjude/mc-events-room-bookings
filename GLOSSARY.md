# Modern Chameleon Events + Room Bookings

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
Hours an admin closes on purpose, with a note only admins see. Private events are Blocks.
_Avoid_: Private event, hold, blackout

## Events

**Event**:
A public happening at the venue with one or more **Event dates**, one or more **Ticket types** and a cap on **Persons**. It can make chosen **Rooms**' Hours Unavailable while it runs.
_Avoid_: Activity, class, workshop (as the general term)

**Event date**:
One date and time an **Event** runs. A repeating Event has many; places and sales count per Event date.
_Avoid_: Occurrence, instance, session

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

**Promo code**:
A code a Guest types to lower the price, either a percentage off or a fixed amount off.
_Avoid_: Coupon, voucher, discount code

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

**Venue staff**:
A person at the venue who confirms or declines payments, adds **Blocks** and books for walk-ins, but can't change prices, Rooms or settings.
_Avoid_: Admin, cashier, moderator
