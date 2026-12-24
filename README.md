# wp-woo-bookings

Classes, courses, workshops and appointments for WooCommerce: customers choose a date, say how many places they want and
pay like for any other product. No seat is sold twice. Free, without a paid tier, adverts or notices.

## What it does

- **Sessions**: each date is a session of its own, with its product, its room and its number of seats. Plan a single one,
  or a whole season from weekdays and times, also many on one day with a break between them, such as appointments of half
  an hour with one seat each. After that you can change or remove every session by itself.
- **Private sessions** for a company or a school: nobody sees them without the link, which you find on the page of the session.
- **Rooms** with a number of people, an address and a time zone. Two classes in one room at the same time share its seats.
- **Prices for each kind of person**, such as adult and child, and others for a room or a single session.
- **Who comes**: the buyer gives the names after paying, or later through a link in the email. A course can ask more about
  each person, such as an allergy or a size, and you see whose answers are missing.
  Everybody can get a letter of their own with the date and the place, without prices. Nobody has to have an account.
- **Customers help themselves**, if you allow it: move to another date or cancel, until as many hours before as you say.
  A fee for moving, or a higher price on the new date, is paid first: the places there are held meanwhile, and the booking
  only moves once it is paid. When only some of the people move, the order gets a second line for them.
- **Bookings that you confirm first**, for the products you choose. The places are kept at once; the customer gets a link to
  pay when you say yes, and pays nothing when you say no.
- **Reminders** by email the day before, to the buyer and to everybody who comes, with a file for their calendar
  and a text of your own, such as your terms for cancelling.
- **Staff** book for somebody who calls or stands at the desk, and move a booking to another date.
- **Change the day, the time or the room** of a session that people booked already, or give it more days: everybody keeps
  their places, their orders say the new time, and they get an email.
- **Many sessions at once**: paste them from a spreadsheet or a CSV file, or copy what is planned in one room to another,
  with its limits and prices.
- **Tickets** with a code for each place, if you want them. Any phone that is signed in to your site scans them with its
  camera, and a ticket works once. You can also check people in from a list.
- **A waiting list** for full sessions: places that come free are kept for the next in line for as many hours as you choose,
  and they get an email with a link to book them.
- **Instructors**: choose who teaches each session. You see when somebody has to be in two places at once, and they get the
  list of who comes by email, and again when it changes.
- **An email to you** when a session has only a few seats left, and when it is full. Seats in a cart don't count.
- **A history** of who changed what, and **a check** that every order has the seats it says.
- **Coming from WooCommerce Bookings?** The bookings that aren't over yet come along, from the CSV file that it exports.
- **For everybody**: the list of dates works with a keyboard, a screen reader and without JavaScript.

## No seat is sold twice

Seats stay in a cart for 15 minutes. After that somebody else may take them; if nobody does, they stay with whoever had
them. When the order is placed, they are held for another hour until it is paid, and then they are booked for good. An
order that waits for a bank transfer has its seats too, until you cancel it.

Every change locks the room in the database and counts again. So this holds for people who click at the same moment, for
both checkouts of WooCommerce and for a shop that runs on several servers.

- Orders nobody paid within the hour are cancelled, and their seats are for sale again.
- So are the seats of orders you cancel or refund, also when you refund only some of them.
- If a payment arrives after its seats went to somebody else, the order gets a note and you get an email.

## How to use it

1. Make a simple product for each class, such as "Pottery for beginners". Its price is that of one seat.
2. Go to *Bookings → Add a room*: a name, and how many people fit in.
3. Go to *Bookings → Plan sessions*: the product, the room, weekdays, a time and the first and last day.
4. The dates are on the page of the product. To show them elsewhere: `[sessions]` for all, `[sessions product=12]` or
   `[sessions room=3]` for some.

Click a product in *Bookings* to give it prices for each kind of person or room, or to confirm its bookings yourself. An
order with such a product waits as a whole, also for what else is in it. The page of a session has its number of
seats, its own prices, who booked, who comes, and forms to book for somebody and to move a booking. At the bottom of *Bookings* you say how early
and how late customers can book, move and cancel.

Times are those on the clock of the room. When a country changes its rules for summer time, a class at 9 stays at 9, within
an hour after your server has the new rules; calendar files that people saved before can't change. A shop that runs on several servers
needs the same time zone data on all of them.

A product with sessions can't be bought without a date any more. A session that somebody booked can't be removed; move or
cancel those orders first.

A shop on several web servers can have one object cache for all, or one on each. Orders and their lines are not kept in it,
so that every server knows of a change at once. With a cache on each, empty them all after you change a setting, a price of a
product or a plugin, and let your load balancer keep a visitor on one server: WordPress and WooCommerce need both.

If a page cache keeps the page with the dates, visitors may see seats that are gone. They hear so when they choose them.
Leave that page out of the cache to spare them that.

## Coming from WooCommerce Bookings

1. Add a room here for each resource there, with the same name.
2. Export the bookings there as a CSV file, and choose it in *Bookings → Bring bookings over*. The first run is a trial: it
   saves nothing and lists each booking that it would leave out, with the reason.
3. Run it again without the trial. Each booking that is paid or confirmed gets its places here, on the order it has already.
   Nothing changes in WooCommerce Bookings, and you can send the same file again.

The file doesn't have your opening hours, your prices or the names of who comes, and bookings without an order are only
listed. Switch WooCommerce Bookings off when you are done, or customers get reminders from both. This was made from its
documentation and tested with files made after that, not yet with one from a real shop.

## What it doesn't do

- Refund by itself. When a customer cancels, you get an email and decide.
- Send money back when a new date is cheaper: the email tells you the difference. When staff move a booking, the order keeps
  its amount, and you change it yourself.
- Split a booking after a part of it was refunded: it then moves as a whole.
- Rentals by the day or night, Google Calendar and deposits.

## For developers

- `sessions_cart_seconds` (900): how long seats stay in a cart.
- `sessions_order_seconds` (3600): how long an order can take to be paid.
- `sessions_confirmed_seconds` (172800): how long a customer can take to pay after staff confirmed.
- `sessions_reminder_seconds` (86400): how long before a session the reminder goes out, 0 for none.

## Requirements

WordPress 7.0, WooCommerce and PHP 8.3 or newer.

## Licence

AGPL-3.0-or-later
