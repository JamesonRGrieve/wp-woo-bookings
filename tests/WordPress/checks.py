# SPDX-License-Identifier: AGPL-3.0-or-later
# Copyright (C) 2026 Jameson Grieve
"""Many visitors who want the last seats at the same moment, on a real WordPress, WooCommerce and MariaDB.

python3 checks.py <site url> <port of the second server> <port of its cache>, with WP set to the wp command.

The second server has the same address for its visitors, as behind a load balancer that keeps everybody where they are.
"""

import http.client
import json
import os
import re
import shlex
import socket
import subprocess
import sys
import urllib.error
import urllib.parse
import urllib.request
from collections.abc import Callable
from concurrent.futures import ThreadPoolExecutor
from threading import Barrier

VISITORS = 12
CART = "/?rest_route=/wc/store/v1/cart"
CHECKOUT = "/?rest_route=/wc/store/v1/checkout"
ADDRESS = {
    "first_name": "Alex",
    "last_name": "Demo",
    "address_1": "12 Sample Street",
    "city": "Regina",
    "state": "SK",
    "postcode": "S4P 3Y2",
    "country": "CA",
}
SETUP = r"""
use Sessions\Meeting;
use Sessions\Wp\Timetable;
$product = new WC_Product_Simple();
$product->set_name('First aid');
$product->set_regular_price('120');
$product->set_virtual(true);
$course = $product->save();
$at = static fn(int $day): array => [new Meeting(4102822800 + $day * 86400, 4102833600 + $day * 86400)];
$hall = Timetable::addRoom('Hall', 5);
$ids = ['cart' => [Timetable::addSession($course, $hall, $at(0), 4)]];
foreach (['one', 'two', 'three'] as $day => $name) { // two sessions in one room at the same time
    $times = $at($day + 1);
    $ids[$name] = [Timetable::addSession($course, $hall, $times), Timetable::addSession($course, $hall, $times, 5)];
}
$ids['free'] = [Timetable::addSession($course, $hall, $at(9))];
update_option('sessions_move_hours', '0');
update_option('woocommerce_coming_soon', 'no');
update_option('woocommerce_default_country', 'CA:SK');
update_option('woocommerce_bacs_settings', ['enabled' => 'yes', 'title' => 'Bank transfer']);
wp_insert_post(['post_type' => 'page', 'post_status' => 'publish', 'post_name' => 'dates', 'post_title' => 'Dates',
    'post_content' => '[sessions]']);
echo wp_json_encode($ids);
"""

# Customers move within the next year. Made late, because the page of the dates opens on the first month that has some.
GOAL = r"""
use Sessions\Meeting;
use Sessions\Wp\Timetable;
$old = Timetable::session(%d);
$day = time() + %d * 86400;
echo Timetable::addSession($old->product, $old->room, [new Meeting($day, $day + 3600)], 2);
"""

# A course that staff confirm first, with two seats.
ASKS = r"""
use Sessions\Meeting;
use Sessions\Wp\Requests;
use Sessions\Wp\Timetable;
$product = new WC_Product_Simple();
$product->set_name('Private lesson');
$product->set_regular_price('80');
$product->set_virtual(true);
$course = $product->save();
Requests::set($course, true);
echo Timetable::addSession($course, Timetable::addRoom('Studio', 2), [new Meeting(4102822800, 4102833600)]);
"""
READ = "echo wp_json_encode(Sessions\\Wp\\Orders::seats(wc_get_order(%d)));"
MOVE = r"""
use Sessions\Wp\Timetable;
$lines = wc_get_order(%d)->get_items();
Sessions\Wp\Orders::move(reset($lines), Timetable::session(%d), Timetable::session(%d), 'Moved.');
"""
ORDER = """
$order = wc_get_order(%d);
echo wp_json_encode([$order->get_status(), $order->get_date_paid() === null, $order->get_checkout_payment_url()]);
"""
# Where to pay for moving the only line of an order.
EXTRA = """
$lines = wc_get_order(%d)->get_items();
echo wc_get_order((int) reset($lines)->get_meta('_sessions_move_open'))->get_checkout_payment_url();
"""
HIDE = r"""
Sessions\Wp\Timetable::hide(%d, true);
echo Sessions\Wp\Calendar::address(Sessions\Wp\Timetable::session(%d));
"""
OFFER = "do_action('sessions_offer');"
CODES = """
SELECT code FROM wp_sessions_waiting WHERE session = %d AND until > 0 ORDER BY id
"""
LOFT = """
echo Sessions\\Wp\\Timetable::addRoom('Loft', 1);
"""
# As the form on the page of the session sends it: the same time, in another room.
RETIME = r"""
wp_set_current_user(get_user_by('login', 'morgan')->ID);
$one = Sessions\Wp\Timetable::session(%d);
$start = (new DateTimeImmutable("@{$one->start()}"))->setTimezone(wp_timezone());
$_POST = ['_wpnonce' => wp_create_nonce('sessions_retime'), 'session' => $one->id, 'room' => %d,
    'day' => [$start->format('Y-m-d')], 'time' => [$start->format('H:i')], 'length' => ['60']];
do_action('admin_post_sessions_retime');
"""
ROOM = r"""
echo Sessions\Wp\Timetable::session(%d)->room;
"""
AMOUNTS = """
$order = wc_get_order(%d);
$lines = array_map(static fn($line): float => (float) $line->get_total(), $order->get_items());
echo wp_json_encode([(float) $order->get_total(), array_sum($lines), $order->get_item_count()]);
"""
# As the form on the page of the session sends it.
CONFIRM = """
wp_set_current_user(get_user_by('login', 'morgan')->ID);
$_POST = ['_wpnonce' => wp_create_nonce('sessions_answer'), 'session' => %d, 'order' => %d, 'answer' => 'yes'];
do_action('admin_post_sessions_answer');
"""
# Somebody signed in, as the browser of the shop owner.
SIGNED_IN = """
$user = get_user_by('login', 'morgan')->ID;
$end = time() + 3600;
$token = WP_Session_Tokens::get_instance($user)->create($end);
echo AUTH_COOKIE . '=' . wp_generate_auth_cookie($user, $end, 'auth', $token) . '; '
    . LOGGED_IN_COOKIE . '=' . wp_generate_auth_cookie($user, $end, 'logged_in', $token);
"""
# An order of another plugin, and the row about it in the file of that one: one of a product, for two people.
SOLD = r"""
$one = Sessions\Wp\Timetable::session(%d);
$order = wc_create_order(['status' => 'processing']);
$item = $order->add_product(wc_get_product($one->product));
$times = [gmdate('c', $one->start()), gmdate('c', $one->end())];
echo implode(',', [77, 'paid', ...$times, $one->product, $order->get_id(), $item, 2]);
"""
TICKETS = """
echo Sessions\\Wp\\Tickets::address(wc_get_order(%d));
"""
# As the button does that staff see after a scan. Says where it leads.
ARRIVE = """
wp_set_current_user(get_user_by('login', 'morgan')->ID);
add_filter('wp_redirect', static function ($to) { echo $to; exit; }, 1);
$_POST = ['_wpnonce' => wp_create_nonce('sessions_arrive'), 'back' => 'ticket', 'here' => '%s'];
do_action('admin_post_sessions_arrive');
"""


class Door(urllib.request.HTTPHandler):
    """The way to one of the servers, whatever the address says."""

    def __init__(self, port: int) -> None:
        """Remember which one."""
        super().__init__()
        self.port = port

    def http_open(self, req: urllib.request.Request) -> http.client.HTTPResponse:
        """Connect to that server; it still hears the address of the site."""
        port = self.port

        class Connection(http.client.HTTPConnection):
            def connect(self) -> None:
                self.sock = socket.create_connection(("127.0.0.1", port), 120)

        return self.do_open(Connection, req)


class Visitor:
    """One person's browser, with its own cookies and so its own cart."""

    def __init__(self, site: str, port: int) -> None:
        """Start with an empty cart."""
        self.site = site
        self.opener = urllib.request.build_opener(Door(port), urllib.request.HTTPCookieProcessor())

    def ask(self, path: str, data: bytes | None = None, headers: dict[str, str] | None = None) -> tuple[int, str, str]:
        """GET an address or POST to it: the status, the page, and the token WooCommerce wants with the next POST."""
        request = urllib.request.Request(self.site + path, data, headers or {})
        try:
            with self.opener.open(request, timeout=120) as answer:
                return answer.status, answer.read().decode(), answer.headers.get("Nonce") or ""
        except urllib.error.HTTPError as answer:
            return answer.code, answer.read().decode(), ""

    def choose(self, session: int, seats: int) -> None:
        """Send the form with one date and a number of seats."""
        self.ask("/", urllib.parse.urlencode({"sessions_session": session, "sessions_seats": seats}).encode())

    def seats(self) -> int:
        """Read how many seats the cart holds."""
        return int(json.loads(self.ask(CART)[1])["items_count"])

    def nonce(self) -> str:
        """Get the token for a checkout; a real page has it long before the button is pressed."""
        return self.ask(CART)[2]

    def pay(self, nonce: str, method: str = "bacs") -> tuple[int, str]:
        """Send the block checkout, to be paid by bank transfer or, when there is nothing to pay yet, by nothing."""
        order = {"billing_address": ADDRESS | {"email": "alex@example.com"}, "payment_method": method}
        headers = {"Content-Type": "application/json", "Nonce": nonce}
        status, text, _ = self.ask(CHECKOUT, json.dumps(order).encode(), headers)
        return status, text

    def order(self, session: int, seats: int = 1) -> dict[str, str]:
        """Buy seats; what the form to move them needs."""
        self.choose(session, seats)
        answer = json.loads(self.pay(self.nonce())[1])
        address = urllib.parse.urlsplit(str(answer["payment_result"]["redirect_url"]))
        line = re.search(r'name="sessions_line" value="(\d+)"', self.ask(f"{address.path}?{address.query}")[1])
        return {"order": answer["order_id"], "key": answer["order_key"], "sessions_line": line[1] if line else ""}

    def move(self, booking: dict[str, str], to: int) -> str:
        """Move it, and read the page that says how it went."""
        return self.ask("/", urllib.parse.urlencode(booking | {"sessions_to": to}).encode())[1]

    def settle(self, address: str) -> str:
        """Pay on the page for an order that was made earlier, by bank transfer."""
        link = urllib.parse.urlsplit(address)
        path = f"{link.path}?{link.query}"
        token = re.search(r'name="woocommerce-pay-nonce" value="(\w+)"', self.ask(path)[1])
        form = {"woocommerce_pay": 1, "payment_method": "bacs", "woocommerce-pay-nonce": token[1] if token else ""}
        return self.ask(path, urllib.parse.urlencode(form).encode())[1]


def together[T](jobs: list[Callable[[], T]]) -> list[T]:
    """Do everything at the same moment."""
    start = Barrier(len(jobs))

    def run(job: Callable[[], T]) -> T:
        start.wait()
        return job()

    with ThreadPoolExecutor(len(jobs)) as pool:
        return list(pool.map(run, jobs))


class Checks:
    """The site and what went wrong so far."""

    def __init__(self, site: str, second: int, cache: str) -> None:
        """Make the shop."""
        self.failed = 0
        self.site = site
        self.doors = [urllib.parse.urlsplit(site).port or 80, second]
        self.cache = cache
        self.sessions: dict[str, list[int]] = json.loads(self.wp("eval", SETUP))
        self.forget()

    def wp(self, *args: str, second: bool = False) -> str:
        """Run a wp command, on the first server or on the second one."""
        command = [*shlex.split(os.environ["WP"]), *args]
        env = os.environ | ({"CACHE_PORT": self.cache} if second else {})
        done = subprocess.run(command, env=env, capture_output=True, text=True, check=False)
        if done.returncode:
            sys.exit(f"wp {args[0]}: {done.stderr}")
        return done.stdout.strip()

    def forget(self) -> None:
        """Empty the cache of the second server, as WordPress needs it after new settings."""
        self.wp("cache", "flush", second=True)

    def setting(self, name: str, value: str) -> None:
        """Change a setting, and let both servers know."""
        self.wp("option", "update", name, value)
        self.forget()

    def check(self, what: str, *, passed: bool, found: object = "") -> None:
        """Report one check."""
        self.failed += not passed
        print(f"ok    {what}" if passed else f"FAIL  {what}\n      found: {str(found)[:600]}")

    def visitors(self) -> list[Visitor]:
        """Let new people in, every other one on the second server."""
        return [Visitor(self.site, self.doors[number % 2]) for number in range(VISITORS)]

    def booked(self, sessions: list[int]) -> int:
        """Count the seats that were sold."""
        count = "static fn(int $id): int => array_sum(Sessions\\Wp\\Ledger::orders($id))"
        return int(self.wp("eval", f"echo array_sum(array_map({count}, {sessions}));"))

    def run_out(self) -> None:
        """Let the time of every cart pass."""
        self.wp("db", "query", "UPDATE wp_sessions_hold SET until = 1")

    def carts(self) -> None:
        """Everybody wants one of four seats."""
        people = self.visitors()
        together([lambda who=who: who.choose(self.sessions["cart"][0], 1) for who in people])
        carts = [who.seats() for who in people]
        self.check("four of twelve get a seat", passed=sorted(carts) == [0] * 8 + [1] * 4, found=carts)

    def orders(self, name: str, seats: int) -> None:
        """Everybody has seats in an old cart, for one of two sessions in a room for five, and pays at once."""
        people = self.visitors()
        sessions = self.sessions[name]
        nonces: list[str] = []
        carts: list[int] = []
        for number, who in enumerate(people):
            who.choose(sessions[number % 2], seats)
            carts.append(who.seats())
            nonces.append(who.nonce())
            self.run_out()
        self.check(f"{name}: all twelve have {seats} in a cart", passed=carts == [seats] * VISITORS, found=carts)
        jobs = [lambda who=who, nonce=nonce: who.pay(nonce) for who, nonce in zip(people, nonces, strict=True)]
        answers = together(jobs)
        sold = [text for status, text in answers if status == 200]
        most = 5 // seats
        self.check(f"{name}: {most} of twelve can order", passed=len(sold) == most, found=answers)
        refused = {(status, str(json.loads(text).get("message"))) for status, text in answers if status != 200}
        told = bool(refused) and all(status == 409 and "not enough places left" in why for status, why in refused)
        self.check(f"{name}: the others are told why", passed=told, found=refused)
        booked = self.booked(sessions)
        self.check(f"{name}: the room is not overbooked", passed=booked == most * seats, found=booked)

    def page(self) -> None:
        """Read the page as somebody new."""
        page = self.visitors()[0].ask("/?pagename=dates")[1]
        lines = re.findall(r'value="(\d+)"( disabled)?>', page)
        shown = {int(number): not full for number, full in lines}
        full = self.sessions["one"] + self.sessions["two"]
        self.check("the page shows what is full", passed=[shown.get(one) for one in full] == [False] * 4, found=lines)
        self.check("and what is free", passed=shown.get(self.sessions["free"][0]) is True, found=lines)

    def servers(self) -> None:
        """See at once on one server what happens on the other, also after reading the page before."""
        session = int(self.wp("eval", GOAL % (self.sessions["free"][0], 1)))
        buyer, reader = self.visitors()[:2]

        def free() -> bool:
            line = re.search(rf'value="{session}"([^>]*)>', reader.ask("/?pagename=dates")[1])
            return line is not None and "disabled" not in line[1]

        before = free()
        order = int(buyer.order(session, 2)["order"])
        sold = free()
        self.wp("eval", f"wc_get_order({order})->update_status('cancelled');")
        found = [before, sold, free()]
        self.check(
            "the other server sees what is sold and given back", passed=found == [True, False, True], found=found
        )

    def moved(self) -> None:
        """Move a booking on one server and change its order on the other, which had read it before."""
        old, new = (int(self.wp("eval", GOAL % (self.sessions["free"][0], day))) for day in (3, 4))
        order = int(self.visitors()[0].order(old, 2)["order"])
        self.wp("eval", READ % order)
        self.wp("eval", MOVE % (order, old, new), second=True)
        self.wp("eval", f"wc_get_order({order})->update_status('processing');")
        found = [self.booked([old]), self.booked([new])]
        self.check("a booking moved there isn't booked again here", passed=found == [0, 2], found=found)

    def moves(self) -> None:
        """Five people have booked and all want to move to a session with two seats."""
        old = self.sessions["free"][0]
        new = int(self.wp("eval", GOAL % (old, 7)))
        people = self.visitors()[:5]
        bookings = [who.order(old) for who in people]
        pairs = zip(people, bookings, strict=True)
        pages = together([lambda who=who, booking=booking: who.move(booking, new) for who, booking in pairs])
        found = [self.booked([new]), self.booked([old])]
        self.check("two of five can move, the others keep their seat", passed=found == [2, 3], found=found)
        told = ["not enough places left on that date" in page for page in pages].count(True)
        self.check("and the others are told why", passed=told == 3, found=told)
        apart = self.wp("eval", "echo wp_json_encode(Sessions\\Wp\\Check::differences());")
        self.check("every order has the seats it says", passed=apart == "[]", found=apart)

    def fees(self) -> None:
        """Three people want to move to a session with two seats, and moving costs something."""
        self.setting("sessions_move_fee", "15")
        self.run_out()
        old = self.sessions["cart"][0]
        new = int(self.wp("eval", GOAL % (old, 7)))
        people = self.visitors()[:3]
        bookings = [who.order(old) for who in people]
        both = list(zip(people, bookings, strict=True))
        pages = together([lambda who=who, booking=booking: who.move(booking, new) for who, booking in both])
        asked = ["woocommerce-pay-nonce" in page for page in pages]
        self.check(
            "two of three are asked to pay for it", passed=asked.count(True) == 2, found=[asked, pages[0][-600:]]
        )
        found = [self.booked([new]), self.booked([old])]
        self.check("nobody has moved before that", passed=found == [0, 3], found=found)
        payers = [one for one, pays in zip(both, asked, strict=True) if pays]
        links = [self.wp("eval", EXTRA % int(booking["order"])) for _, booking in payers]
        ends = together(
            [lambda who=who, link=link: who.settle(link) for (who, _), link in zip(payers, links, strict=True)]
        )
        found = [self.booked([new]), self.booked([old])]
        self.check("whoever paid has moved, the third stays", passed=found == [2, 1], found=[found, ends[0][-600:]])
        apart = self.wp("eval", "echo wp_json_encode(Sessions\\Wp\\Check::differences());")
        self.check("and every order still has the seats it says", passed=apart == "[]", found=apart)
        self.setting("sessions_move_fee", "")

    def parts(self) -> None:
        """Somebody with two seats moves one of them, and presses the button twice."""
        old, new = (int(self.wp("eval", GOAL % (self.sessions["free"][0], day))) for day in (8, 9))
        who = self.visitors()[0]
        booking = who.order(old, 2) | {"sessions_who[]": "0"}
        together([lambda: who.move(booking, new)] * 2)
        found = [self.booked([old]), self.booked([new])]
        self.check("one of two people moves, and no seat is made up", passed=found in ([1, 1], [0, 2]), found=found)
        amounts = json.loads(self.wp("eval", AMOUNTS % int(booking["order"])))
        self.check("the order costs what it did", passed=amounts == [240, 240, 2], found=amounts)
        apart = self.wp("eval", "echo wp_json_encode(Sessions\\Wp\\Check::differences());")
        self.check("and has the seats it says", passed=apart == "[]", found=apart)

    def update(self) -> None:
        """Go back to the tables of the version before private sessions, and let the plugin update them."""
        self.wp("db", "query", "ALTER TABLE wp_sessions_session DROP COLUMN secret, DROP COLUMN told")
        self.wp(
            "db",
            "query",
            "DROP TABLE wp_sessions_instructor, wp_sessions_teaches, wp_sessions_waiting, wp_sessions_arrival",
        )
        self.wp("option", "update", "sessions_tables_version", "4")
        self.visitors()[0].ask("/")
        columns = self.wp(
            "db",
            "query",
            "SHOW COLUMNS FROM wp_sessions_session WHERE Field IN ('secret', 'told')",
            "--skip-column-names",
        )
        self.check("an update adds what is missing", passed=len(columns.splitlines()) == 2, found=columns)
        tables = self.wp("db", "query", "SHOW TABLES LIKE 'wp_sessions_teach%'", "--skip-column-names")
        self.check("and a new table", passed=tables == "wp_sessions_teaches", found=tables)
        kept = int(self.wp("db", "query", "SELECT COUNT(*) FROM wp_sessions_session", "--skip-column-names"))
        self.check("and keeps the sessions", passed=kept >= sum(map(len, self.sessions.values())), found=kept)

    def private(self) -> None:
        """Only who has the link sees a private session and can book it."""
        session = int(self.wp("eval", GOAL % (self.sessions["free"][0], 10)))
        link = urllib.parse.urlsplit(self.wp("eval", HIDE % (session, session)))
        stranger, guest = self.visitors()[:2]
        radio = f'name="sessions_session" value="{session}"'
        listed = [radio in stranger.ask(path)[1] for path in ("/?pagename=dates", link.path)]
        self.check("nobody sees a private session", passed=listed == [False, False], found=listed)
        page = guest.ask(f"{link.path}?{link.query}")[1]
        self.check("except with its link", passed=radio in page, found=page[-600:])
        stranger.choose(session, 1)
        secret = urllib.parse.parse_qs(link.query).get("sessions_key", [""])[0]
        form = {"sessions_session": session, "sessions_seats": 1, "sessions_key": secret}
        guest.ask("/", urllib.parse.urlencode(form).encode())
        carts = [stranger.seats(), guest.seats()]
        self.check("and books it only with that", passed=carts == [0, 1], found=carts)

    def retime(self) -> None:
        """Staff move a session to a room for one, while two people pay for it."""
        session = int(self.wp("eval", GOAL % (self.sessions["free"][0], 11)))
        loft = int(self.wp("eval", LOFT))
        people = self.visitors()[:2]
        nonces: list[str] = []
        for who in people:
            who.choose(session, 1)
            nonces.append(who.nonce())
        self.run_out()

        def move() -> int:
            self.wp("eval", RETIME % (session, loft))
            return 0

        jobs = [lambda who=who, nonce=nonce: who.pay(nonce)[0] for who, nonce in zip(people, nonces, strict=True)]
        answers = together([*jobs, move])
        found = [int(self.wp("eval", ROOM % session)) == loft, self.booked([session])]
        self.check(
            "a room that is too small is refused, or not overbooked",
            passed=found in ([True, 1], [False, 2]),
            found=[found, answers],
        )
        self.wp("eval", RETIME % (session, loft))
        after = [int(self.wp("eval", ROOM % session)) == loft, self.booked([session])]
        self.check("and stays like that", passed=after == found, found=after)

    def waiting(self) -> None:
        """Two wait for a full session. Its seats come free, and ten others want them too."""
        self.setting("sessions_wait_hours", "2")
        session = int(self.wp("eval", GOAL % (self.sessions["free"][0], 12)))
        holder, scanner, *people = self.visitors()
        holder.choose(session, 2)
        for number, who in enumerate(people[:2]):
            form = {"sessions_wait": session, "sessions_wait_seats": 1, "sessions_wait_email": f"w{number}@example.org"}
            who.ask("/", urllib.parse.urlencode(form).encode())
        self.run_out()
        together([lambda: self.wp("eval", OFFER)] * 2)
        codes = self.wp("db", "query", CODES % session, "--skip-column-names").split()
        self.check("both who wait get an offer", passed=len(codes) == 2, found=codes)
        together([lambda who=who: who.choose(session, 1) for who in people[2:]])
        carts = [who.seats() for who in people[2:]]
        self.check("and nobody else gets their seats", passed=not any(carts), found=carts)
        for who, code in zip([scanner, *people[:2]], [*codes[:1], *codes], strict=True):
            who.ask(f"/?sessions_offer={code}")
        orders = [who.order(session) for who in people[:2]]
        self.check(
            "they book them, also when a mail program looked first", passed=self.booked([session]) == 2, found=orders
        )
        self.setting("sessions_wait_hours", "")

    def tickets(self) -> None:
        """One ticket is scanned at four doors at once."""
        self.setting("sessions_tickets", "1")
        session = int(self.wp("eval", GOAL % (self.sessions["free"][0], 14)))
        buyer, stranger = self.visitors()[:2]
        order = buyer.order(session, 2)
        link = urllib.parse.urlsplit(self.wp("eval", TICKETS % int(order["order"])).strip())
        status, page, _ = stranger.ask(f"{link.path}?{link.query}")
        codes = re.findall(r"<figcaption>([^<]+)<", page)
        self.check(
            "two places have a ticket each", passed=[status, len(set(codes))] == [200, 2], found=[status, page[-600:]]
        )
        status, page, _ = stranger.ask(f"/?sessions_ticket={codes[0]}")
        self.check("a scanned one shows only itself", passed=page.count("<svg") == 1, found=[status, page[-600:]])
        status = stranger.ask(f"/?sessions_ticket={codes[0]}x")[0]
        self.check("a made up one is not valid", passed=status == 404, found=status)
        answers = together([lambda: self.wp("eval", ARRIVE % codes[0])] * 4)
        here = [answer.count("result=here") for answer in answers]
        twice = [answer.count("result=twice") for answer in answers]
        self.check("it lets one person in", passed=[sum(here), sum(twice)] == [1, 3], found=answers)

    def takeover(self) -> None:
        """Send the file of another plugin as the shop owner does: a trial, then for good, then once more."""
        session = int(self.wp("eval", GOAL % (self.sessions["free"][0], 21)))
        titles = "ID,Status,Start,End,Product ID,Order ID,Order item ID,Persons total"
        text = f"{titles}\n{self.wp('eval', SOLD % session)}"
        cookies = {"Cookie": self.wp("eval", SIGNED_IN).strip()}
        owner = self.visitors()[0]
        page = owner.ask("/wp-admin/admin.php?page=sessions&takeover=1", headers=cookies)[1]
        nonce = re.search(r'name="_wpnonce" value="([^"]+)"', page)
        fields = {
            "action": "sessions_takeover",
            "_wpnonce": nonce[1] if nonce else "",
            "room": self.wp("eval", ROOM % session).strip(),
        }

        def send(more: dict[str, str]) -> str:
            parts = [f'name="{key}"\r\n\r\n{value}' for key, value in (fields | more).items()]
            parts.append(f'name="file"; filename="bookings.csv"\r\nContent-Type: text/csv\r\n\r\n{text}')
            body = "".join(f"--edge\r\nContent-Disposition: form-data; {part}\r\n" for part in parts) + "--edge--\r\n"
            kind = {"Content-Type": "multipart/form-data; boundary=edge"}
            return owner.ask("/wp-admin/admin-post.php", body.encode(), cookies | kind)[1]

        trial = send({"trial": "1"})
        self.check("a trial of the importer", passed="brought over: 1, with 2 places" in trial, found=trial[-3000:])
        self.check("saves nothing", passed=self.booked([session]) == 0, found=self.booked([session]))
        real = send({})
        self.check("then the booking comes over", passed="brought over: 1, with 2 places" in real, found=real[-3000:])
        again = send({})
        self.check("and only once", passed="Here already: 1." in again, found=again[-3000:])
        self.check("with its two places", passed=self.booked([session]) == 2, found=self.booked([session]))

    def requests(self) -> None:
        """Three people want one of two seats that staff confirm first."""
        session = int(self.wp("eval", ASKS))
        people = self.visitors()[:3]
        nonces: list[str] = []
        for who in people:
            who.choose(session, 1)
            nonces.append(who.nonce())
            self.run_out()
        cart = json.loads(people[2].ask(CART)[1])
        self.check("the cart asks for no payment", passed=cart["needs_payment"] is False, found=cart["needs_payment"])
        pairs = zip(people, nonces, strict=True)
        answers = together([lambda who=who, nonce=nonce: who.pay(nonce, "") for who, nonce in pairs])
        orders = [int(json.loads(text)["order_id"]) for status, text in answers if status == 200]
        self.check("two of three can ask for a seat", passed=len(orders) == 2, found=answers)
        states = [json.loads(self.wp("eval", ORDER % one))[:2] for one in orders]
        self.check("they wait and have paid nothing", passed=states == [["on-hold", True]] * 2, found=states)
        self.wp("eval", CONFIRM % (session, orders[0]))
        status, unpaid, address = json.loads(self.wp("eval", ORDER % orders[0]))
        self.check("after a yes it can be paid", passed=[status, unpaid] == ["pending", True], found=[status, unpaid])
        link = urllib.parse.urlsplit(str(address))
        page = people[0].ask(f"{link.path}?{link.query}")[1]
        self.check("with the link in the email", passed="Bank transfer" in page, found=page[-600:])
        self.check("and both keep their seats", passed=self.booked([session]) == 2, found=self.booked([session]))

    def log(self) -> None:
        """Look for our plugin in the error log."""
        read = "$log = WP_CONTENT_DIR . '/debug.log'; echo is_file($log) ? file_get_contents($log) : '';"
        text = self.wp("eval", read)
        ours = [line for line in text.splitlines() if "sessions" in line.lower() or "wp-woo-bookings" in line]
        self.check("nothing of ours in the error log", passed=not ours, found=ours)


def main() -> int:
    """Run every check; 1 when one failed."""
    checks = Checks(sys.argv[1], int(sys.argv[2]), sys.argv[3])
    checks.carts()
    checks.orders("one", 1)
    checks.orders("two", 1)
    checks.orders("three", 2)
    checks.page()
    checks.servers()
    checks.moved()
    checks.moves()
    checks.fees()
    checks.parts()
    checks.update()
    checks.private()
    checks.retime()
    checks.waiting()
    checks.tickets()
    checks.takeover()
    checks.requests()
    checks.log()
    print(f"{checks.failed} failed")
    return 1 if checks.failed else 0


if __name__ == "__main__":
    sys.exit(main())
