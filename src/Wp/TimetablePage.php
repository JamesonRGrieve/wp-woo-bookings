<?php

// SPDX-License-Identifier: AGPL-3.0-or-later

declare(strict_types=1);

namespace Sessions\Wp;

use Sessions\Limit;
use Sessions\Room;
use Sessions\Schedule;
use Sessions\Seats;
use Sessions\Session;
use Sessions\Stored;

/** Where the shop owner sets up rooms, plans sessions and sees who booked them. */
final class TimetablePage
{
    public const PAGE = 'sessions';
    private const RIGHT = 'manage_woocommerce';

    public static function register(): void
    {
        add_action('admin_menu', static function (): void {
            add_menu_page(__('Bookings', 'wp-woo-bookings'), __('Bookings', 'wp-woo-bookings'), self::RIGHT, self::PAGE, self::show(...), 'dashicons-calendar-alt', 56);
        });
        self::answer('sessions_room', self::saveRoom(...));
        self::answer('sessions_plan', self::plan(...));
        self::answer('sessions_change', self::change(...));
        self::answer('sessions_remove', self::remove(...));
        self::answer('sessions_rules', self::rules(...));
    }

    /** @param array<string, int|string> $arguments */
    public static function address(array $arguments = []): string
    {
        return add_query_arg($arguments, admin_url('admin.php?page=' . self::PAGE));
    }

    /**
     * What a form sends: only from somebody who may, only from that form, and then back to a page that says how it went.
     *
     * @param non-empty-string $action
     * @param \Closure(): array<string, int|string> $do the page to show
     */
    private static function answer(string $action, \Closure $do): void
    {
        add_action("admin_post_{$action}", static function () use ($action, $do): void {
            $allowed = current_user_can(self::RIGHT) && wp_verify_nonce(Stored::text($_POST['_wpnonce'] ?? ''), $action) !== false;
            wp_safe_redirect(self::address($allowed ? $do() : ['result' => 'refused'])) && exit;
        });
    }

    /** @return array<string, int|string> */
    private static function saveRoom(): array
    {
        $id = Stored::number($_POST['room'] ?? 0);
        $zone = self::zone(self::sent('zone'));
        $name = self::sent('name');
        if ($zone === null || $name === '' || ($id > 0 && Timetable::room($id) === null)) {
            return ['room' => $id, 'result' => 'wrong'];
        }
        $size = Stored::number($_POST['size'] ?? 0);
        if ($id > 0) {
            Timetable::changeRoom(new Room($id, $name, self::sent('address'), $size, $zone));
        } else {
            Timetable::addRoom($name, $size, self::sent('address'), $zone);
        }

        return ['result' => 'saved'];
    }

    /** @return array<string, int|string> */
    private static function plan(): array
    {
        $product = wc_get_product(Stored::number($_POST['product'] ?? 0));
        $days = array_values(array_filter(array_map(Stored::number(...), Stored::list($_POST['days'] ?? null)), static fn(int $day): bool => $day >= 1 && $day <= 7));
        if (!$product instanceof \WC_Product_Simple || $days === []) {
            return ['plan' => 1, 'result' => 'wrong'];
        }
        $except = preg_split('/[\s,;]+/', self::sent('except'), -1, PREG_SPLIT_NO_EMPTY);
        $from = self::sent('from');
        try {
            $schedule = new Schedule($days, self::sent('time'), Stored::number($_POST['length'] ?? 0), $from, self::sent('until') ?: $from, Stored::number($_POST['weeks'] ?? 1), $except === false ? [] : $except);
            $made = Timetable::plan($product->get_id(), Stored::number($_POST['room'] ?? 0), $schedule, self::most(), isset($_POST['over']));
        } catch (\InvalidArgumentException) {
            return ['plan' => 1, 'result' => 'wrong'];
        }

        return ['month' => substr($from, 0, 7), 'result' => 'planned', 'count' => count($made)];
    }

    /** @return array<string, int|string> */
    private static function change(): array
    {
        $id = Stored::number($_POST['session'] ?? 0);
        Timetable::limit($id, self::most(), isset($_POST['over']));

        return ['session' => $id, 'result' => 'saved'];
    }

    /** @return array<string, int|string> */
    private static function remove(): array
    {
        $id = Stored::number($_POST['session'] ?? 0);
        $session = Timetable::session($id);
        if ($session === null || Ledger::remove($id)) {
            return ['result' => 'removed'] + ($session === null ? [] : ['month' => (string) wp_date('Y-m', $session->start())]);
        }

        return ['session' => $id, 'result' => 'booked'];
    }

    /** @return array<string, int|string> */
    private static function rules(): array
    {
        Changes::allow(Changes::MOVE, self::sent('move'));
        Changes::allow(Changes::CANCEL, self::sent('cancel'));

        return ['result' => 'saved'];
    }

    /** Empty for as many as the room is for. */
    private static function most(): ?int
    {
        $most = self::sent('most');

        return $most === '' ? null : Stored::number($most);
    }

    private static function sent(string $field): string
    {
        return sanitize_text_field(Stored::text(wp_unslash($_POST[$field] ?? '')));
    }

    private static function zone(string $name): ?\DateTimeZone
    {
        try {
            return new \DateTimeZone(preg_match('/^UTC([+-])(\d+)(?:\.(\d+))?$/D', $name, $part) === 1 ? sprintf('%s%02d:%02d', $part[1], $part[2], 60 * (float) ('0.' . ($part[3] ?? '0'))) : $name);
        } catch (\Exception) {
            return null;
        }
    }

    private static function show(): void
    {
        echo '<div class="wrap">';
        self::result();
        if (isset($_GET['room'])) {
            self::roomForm(Stored::number($_GET['room']));
        } elseif (isset($_GET['plan'])) {
            self::planForm();
        } elseif (isset($_GET['session'])) {
            self::one(Stored::number($_GET['session']));
        } else {
            self::list();
        }
        echo '</div>';
    }

    private static function result(): void
    {
        $count = Stored::number($_GET['count'] ?? 0);
        [$type, $text] = match (Stored::text($_GET['result'] ?? '')) {
            'saved' => ['success', __('Saved.', 'wp-woo-bookings')],
            'removed' => ['success', __('Removed.', 'wp-woo-bookings')],
            /* translators: %d: a number of sessions */
            'planned' => ['success', sprintf(_n('%d session was added.', '%d sessions were added.', $count, 'wp-woo-bookings'), $count) . ' ' . __('What was planned at the same time already is not added twice.', 'wp-woo-bookings')],
            'booked' => ['error', __('Somebody booked this session or has it in a cart, so it is still there. Cancel or change those orders first.', 'wp-woo-bookings')],
            'wrong' => ['error', __('Nothing was saved. Please check what you filled in.', 'wp-woo-bookings')],
            'refused' => ['error', __('Nothing was saved. Please open the page again and try once more.', 'wp-woo-bookings')],
            default => ['', ''],
        };
        if ($text !== '') {
            wp_admin_notice(esc_html($text), ['type' => $type]);
        }
    }

    private static function list(): void
    {
        $rooms = Timetable::rooms();
        echo '<h1 class="wp-heading-inline">' . esc_html__('Bookings', 'wp-woo-bookings') . '</h1> '
            . ($rooms === [] ? '' : self::link(['plan' => 1], __('Plan sessions', 'wp-woo-bookings'), 'page-title-action'))
            . ' ' . self::link(['room' => 0], __('Add a room', 'wp-woo-bookings'), 'page-title-action');
        if ($rooms === []) {
            echo '<p>' . esc_html__('Start with a room: the place where your sessions happen, and how many people fit in.', 'wp-woo-bookings') . '</p>';

            return;
        }
        $month = self::month();
        $end = $month->modify('+1 month');
        $sessions = Timetable::between($month->getTimestamp(), $end->getTimestamp());
        $seats = Ledger::all($sessions);
        $booked = Ledger::booked($month->getTimestamp(), $end->getTimestamp());
        $names = [];
        $rows = [];
        foreach ($sessions as $session) {
            $names[$session->product] ??= self::product($session->product);
            $room = $rooms[$session->room] ?? null;
            $rows[] = [
                self::link(['session' => $session->id], Words::at($session, $room), 'row-title'),
                esc_html($names[$session->product]),
                esc_html($room->name ?? ''),
                (string) ($booked[$session->id] ?? 0),
                isset($seats[$session->id]) ? esc_html(self::left($session, $seats[$session->id])) : '',
            ];
        }
        echo '<h2>' . esc_html((string) wp_date('F Y', $month->getTimestamp())) . '</h2><p>'
            . self::link(['month' => $month->modify('-1 month')->format('Y-m')], __('Previous month', 'wp-woo-bookings'), 'button') . ' '
            . self::link(['month' => $end->format('Y-m')], __('Next month', 'wp-woo-bookings'), 'button') . '</p>'
            . self::table([__('Date', 'wp-woo-bookings'), __('Product', 'wp-woo-bookings'), __('Room', 'wp-woo-bookings'), __('Booked', 'wp-woo-bookings'), __('Left', 'wp-woo-bookings')], $rows, __('Nothing is planned in this month.', 'wp-woo-bookings'));
        $places = [];
        foreach ($rooms as $room) {
            $places[] = [self::link(['room' => $room->id], $room->name, 'row-title'), esc_html($room->address), (string) $room->size, esc_html($room->zone->getName())];
        }
        echo '<h2>' . esc_html__('Rooms', 'wp-woo-bookings') . '</h2>' . self::table([__('Name', 'wp-woo-bookings'), __('Address', 'wp-woo-bookings'), __('People', 'wp-woo-bookings'), __('Time zone', 'wp-woo-bookings')], $places, '')
            . '<p>' . esc_html__('To show all dates on a page:', 'wp-woo-bookings') . ' <code>[sessions]</code></p>'
            . '<h2>' . esc_html__('Changes by customers', 'wp-woo-bookings') . '</h2><p>' . esc_html__('Customers can do this themselves on the page of their order, until so many hours before the session. Leave it empty if they may not. A cancelled booking is never refunded by itself; you get an email.', 'wp-woo-bookings') . '</p>'
            . self::form('sessions_rules', [], [
                __('Move to another date, hours before', 'wp-woo-bookings') => self::input('move', Changes::hours(Changes::MOVE), 'min="0" class="small-text"', 'number'),
                __('Cancel, hours before', 'wp-woo-bookings') => self::input('cancel', Changes::hours(Changes::CANCEL), 'min="0" class="small-text"', 'number'),
            ]);
    }

    private static function month(): \DateTimeImmutable
    {
        $asked = \DateTimeImmutable::createFromFormat('!Y-m', Stored::text($_GET['month'] ?? ''), wp_timezone());

        return $asked === false ? new \DateTimeImmutable('first day of this month midnight', wp_timezone()) : $asked;
    }

    /** With the reason when it is the room, because then this session alone doesn't explain it. */
    private static function left(Session $session, Seats $seats): string
    {
        if ($seats->limit === Limit::Session || $seats->by === []) {
            return (string) $seats->left;
        }

        /* translators: 1: a number of seats, 2: a number of sessions */
        return sprintf(_n('%1$d (%2$d other session is in the room)', '%1$d (%2$d other sessions are in the room)', count($seats->by), 'wp-woo-bookings'), $seats->left, count($seats->by));
    }

    private static function roomForm(int $id): void
    {
        $room = Timetable::room($id);
        $zone = $room->zone ?? wp_timezone();
        echo '<h1>' . ($room === null ? esc_html__('Add a room', 'wp-woo-bookings') : esc_html__('Edit a room', 'wp-woo-bookings')) . '</h1>'
            . self::form('sessions_room', ['room' => $room->id ?? 0], [
                __('Name', 'wp-woo-bookings') => self::input('name', $room->name ?? '', 'required class="regular-text"'),
                __('Address', 'wp-woo-bookings') => self::input('address', $room->address ?? '', 'class="regular-text"'),
                __('People that fit in', 'wp-woo-bookings') => self::input('size', (string) ($room->size ?? 1), 'min="1" required class="small-text"', 'number'),
                __('Time zone', 'wp-woo-bookings') => '<select name="zone">' . wp_timezone_choice(self::choice($zone), get_user_locale()) . '</select>',
            ]);
    }

    /** WordPress offers hours apart from UTC under a name of its own, such as UTC+5.5. */
    private static function choice(\DateTimeZone $zone): string
    {
        $name = $zone->getName();
        if (preg_match('/^([+-])(\d\d):(\d\d)$/D', $name, $part) !== 1) {
            return $name;
        }
        $hours = (int) $part[2] + (int) $part[3] / 60;

        return $hours <= 0 ? 'UTC+0' : "UTC{$part[1]}{$hours}";
    }

    private static function planForm(): void
    {
        global $wp_locale;
        wp_enqueue_script('wc-enhanced-select');
        wp_enqueue_style('woocommerce_admin_styles');
        $days = '';
        foreach ([1, 2, 3, 4, 5, 6, 7] as $day) {
            $name = $wp_locale instanceof \WP_Locale ? $wp_locale->get_weekday($day % 7) : (string) $day;
            $days .= "<label style=\"display:inline-block;margin:0 1.5em .5em 0\"><input type=\"checkbox\" name=\"days[]\" value=\"{$day}\"> " . esc_html($name) . '</label> ';
        }
        $rooms = '';
        foreach (Timetable::rooms() as $room) {
            $rooms .= "<option value=\"{$room->id}\">" . esc_html($room->name) . '</option>';
        }
        echo '<h1>' . esc_html__('Plan sessions', 'wp-woo-bookings') . '</h1><p>' . esc_html__('Every date becomes a session of its own, which you can change or remove later. For a single session, leave the last day empty.', 'wp-woo-bookings') . '</p>'
            . self::form('sessions_plan', [], [
                __('Product', 'wp-woo-bookings') => '<span style="display:block;width:25em;max-width:100%"><select class="wc-product-search" name="product" required data-action="woocommerce_json_search_products" data-placeholder="' . esc_attr__('Search for a product', 'wp-woo-bookings') . '" style="width:100%"></select></span>',
                __('Room', 'wp-woo-bookings') => "<select name=\"room\">{$rooms}</select>",
                __('Weekdays', 'wp-woo-bookings') => $days,
                __('Starts at', 'wp-woo-bookings') => self::input('time', '09:00', 'required', 'time'),
                __('Length in minutes', 'wp-woo-bookings') => self::input('length', '60', 'min="1" required class="small-text"', 'number'),
                __('First day', 'wp-woo-bookings') => self::input('from', '', 'required', 'date'),
                __('Last day', 'wp-woo-bookings') => self::input('until', '', '', 'date'),
                __('Every how many weeks', 'wp-woo-bookings') => self::input('weeks', '1', 'min="1" required class="small-text"', 'number'),
                __('Not on these days', 'wp-woo-bookings') => self::input('except', '', 'class="regular-text" placeholder="2100-12-25, 2100-12-26"'),
            ] + self::limits(null, false));
    }

    /** @return array<string, string> */
    private static function limits(?int $most, bool $over): array
    {
        return [
            __('Most people (empty for as many as fit in the room)', 'wp-woo-bookings') => self::input('most', (string) $most, 'min="0" class="small-text"', 'number'),
            __('May have more people than fit in the room', 'wp-woo-bookings') => '<input type="checkbox" name="over" value="1"' . ($over ? ' checked' : '') . '>',
        ];
    }

    private static function one(int $id): void
    {
        $session = Timetable::session($id);
        if ($session === null) {
            echo '<h1>' . esc_html__('This session is gone.', 'wp-woo-bookings') . '</h1>';

            return;
        }
        $rows = [];
        foreach (Ledger::orders($id) as $number => $seats) {
            $order = wc_get_order($number);
            if ($order instanceof \WC_Order) {
                $rows[] = [esc_html($order->get_formatted_billing_full_name()), esc_html($order->get_billing_email()), (string) $seats, self::people(Attendees::of($order, $id)), '<a href="' . esc_url($order->get_edit_order_url()) . '">' . esc_html($order->get_order_number()) . '</a>'];
            }
        }
        echo '<h1>' . esc_html(self::product($session->product)) . '</h1><p>' . esc_html(implode(', ', array_column(Words::describe($session), 'value')) . '. ' . __('Seats left:', 'wp-woo-bookings') . ' ' . self::left($session, Ledger::seats($session))) . '</p>'
            . self::form('sessions_change', ['session' => $id], self::limits($session->most, $session->over))
            . '<h2>' . esc_html__('Who booked', 'wp-woo-bookings') . '</h2>'
            . self::table([__('Name', 'wp-woo-bookings'), __('Email', 'wp-woo-bookings'), __('Seats', 'wp-woo-bookings'), __('Who comes', 'wp-woo-bookings'), __('Order', 'wp-woo-bookings')], $rows, __('Nobody yet.', 'wp-woo-bookings'))
            . ($rows === [] ? self::form('sessions_remove', ['session' => $id], [], __('Remove this session', 'wp-woo-bookings')) : '');
    }

    /** @param list<array{name: string, email: string}> $people */
    private static function people(array $people): string
    {
        $names = array_map(static fn(array $one): string => $one['name'] === ''
            ? '<em>' . esc_html__('Not known yet', 'wp-woo-bookings') . '</em>'
            : esc_html($one['name'] . ($one['email'] === '' ? '' : " ({$one['email']})")), $people);

        return implode('<br>', $names);
    }

    private static function product(int $id): string
    {
        $product = wc_get_product($id);

        /* translators: %d: number of a product that was deleted */
        return $product instanceof \WC_Product ? $product->get_name() : sprintf(__('Product %d, which is gone', 'wp-woo-bookings'), $id);
    }

    /** @param array<string, int|string> $arguments */
    private static function link(array $arguments, string $text, string $class): string
    {
        return '<a class="' . $class . '" href="' . esc_url(self::address($arguments)) . '">' . esc_html($text) . '</a>';
    }

    private static function input(string $name, string $value, string $more, string $type = 'text'): string
    {
        return "<input type=\"{$type}\" name=\"{$name}\" value=\"" . esc_attr($value) . "\" {$more}>";
    }

    /**
     * @param array<string, int> $hidden
     * @param array<string, string> $fields by their label
     */
    private static function form(string $action, array $hidden, array $fields, string $button = ''): string
    {
        $rows = '';
        foreach ($fields as $label => $field) {
            $rows .= '<tr><th scope="row">' . esc_html($label) . '</th><td>' . (str_contains($field, '<label') ? $field : '<label><span class="screen-reader-text">' . esc_html($label) . "</span>{$field}</label>") . '</td></tr>';
        }
        $sent = '';
        foreach ($hidden as $name => $value) {
            $sent .= "<input type=\"hidden\" name=\"{$name}\" value=\"{$value}\">";
        }

        return '<form method="post" action="' . esc_url(admin_url('admin-post.php')) . '"><input type="hidden" name="action" value="' . $action . "\">{$sent}" . wp_nonce_field($action, display: false)
            . ($rows === '' ? '' : "<table class=\"form-table\">{$rows}</table>") . get_submit_button($button, $button === '' ? 'primary' : 'delete') . '</form>';
    }

    /**
     * @param list<string> $head
     * @param list<list<string>> $rows already escaped
     */
    private static function table(array $head, array $rows, string $empty): string
    {
        if ($rows === []) {
            return '<p>' . esc_html($empty) . '</p>';
        }
        $html = '<div style="overflow-x:auto"><table class="widefat striped"><thead><tr>';
        foreach ($head as $cell) {
            $html .= '<th scope="col">' . esc_html($cell) . '</th>';
        }
        $html .= '</tr></thead><tbody>';
        foreach ($rows as $row) {
            $html .= '<tr><td>' . implode('</td><td>', $row) . '</td></tr>';
        }

        return $html . '</tbody></table></div>';
    }
}
