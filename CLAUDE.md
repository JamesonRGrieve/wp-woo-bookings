# wp-woo-bookings — Agent Operating Guide

AGPL-3.0-or-later WordPress plugin that sells seats in sessions through WooCommerce. PHP rules: SOP *Stack Standards → PHP*.

## Layout

- `src/` outside `Wp/` — logic without WordPress. `src/Wp/` — asks WordPress and WooCommerce.
- `Session` is what somebody books, `Meeting` when it uses its room, `Seats` how many are left and why.
- `src/Wp/Tables` has the tables, `Timetable` the rooms and sessions, `Ledger` who has seats.
- `tests/bootstrap.php` starts a real WordPress with a real WooCommerce on a temporary SQLite database. The gate runs the tests a second time on MariaDB (`TEST_DB_HOST`).
- `tools/ci.sh` — the gate, on a build runner lane or GitHub Actions, never on the desktop. `tools/ratchet.py` and
  `tools/test_ratchet.py` are shared, byte-identical; change them in opnsense-alloy first.

## Rules

- `Seats::of()` is the only place that counts. A list, a calendar or a checkout that counts by itself will disagree.
- `Ledger` locks the room before it counts, and always before the session. Any other change of seats, rooms or meetings has
  to take the same locks in the same order.
- A hold has a time and stops counting by itself. Nothing may depend on a cleanup, and a cleanup may never touch a booking.
- Nothing is for sale unless there is a session for it. There are no opening rules with priorities.
- Seat numbers are never cached between requests.
- Times are stored in seconds since 1970, and everything counts with those. `meeting.clock` is the time on the wall that was
  planned; `Clocks` moves the seconds when a country changes its rules (Alberta did in 2026). Tests that name an offset use a
  zone whose rules are old, and never depend on the newest time zone data.
- Version stays 0.0.1 until a public release.
