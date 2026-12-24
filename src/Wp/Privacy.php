<?php

// SPDX-License-Identifier: AGPL-3.0-or-later

declare(strict_types=1);

namespace Sessions\Wp;

use Sessions\Stored;

/** The people who come in WordPress' own tools to export and erase personal data. The buyer is in WooCommerce's part. */
final class Privacy
{
    private const NAME = 'wp-woo-bookings';

    public static function register(): void
    {
        add_filter('wp_privacy_personal_data_exporters', static fn(mixed $all): array => [...Stored::list($all), self::NAME => ['exporter_friendly_name' => __('Bookings', 'wp-woo-bookings'), 'callback' => self::export(...)]]);
        add_filter('wp_privacy_personal_data_erasers', static fn(mixed $all): array => [...Stored::list($all), self::NAME => ['eraser_friendly_name' => __('Bookings', 'wp-woo-bookings'), 'callback' => self::erase(...)]]);
        // When WooCommerce takes the buyer out of an order, whom they brought goes too.
        add_action('woocommerce_privacy_remove_order_personal_data', static function (mixed $order): void {
            Attendees::forget($order instanceof \WC_Order ? $order->get_id() : 0);
        });
    }

    /** @return array{data: list<array<string, mixed>>, done: true} */
    public static function export(mixed $email): array
    {
        $data = [];
        foreach (Tables::rows('SELECT a.item, a.number, a.name, a.email, a.answers, b.session FROM %i a LEFT JOIN %i b ON b.item = a.item WHERE a.email = %s', Tables::name('attendee'), Tables::name('booking'), Stored::text($email)) as $row) {
            $session = Timetable::session(Stored::number($row['session'] ?? 0));
            $fields = [
                ['name' => __('Name', 'wp-woo-bookings'), 'value' => Stored::text($row['name'] ?? '')],
                ['name' => __('Email', 'wp-woo-bookings'), 'value' => Stored::text($row['email'] ?? '')],
            ];
            foreach (Attendees::answers($row['answers'] ?? '') as $question => $answer) {
                $fields[] = ['name' => (string) $question, 'value' => $answer];
            }
            foreach ($session === null ? [] : Words::describe($session) as ['key' => $name, 'value' => $value]) {
                $fields[] = ['name' => $name, 'value' => $value];
            }
            $data[] = ['group_id' => self::NAME, 'group_label' => __('Bookings', 'wp-woo-bookings'), 'item_id' => 'attendee-' . Stored::number($row['item'] ?? 0) . '-' . Stored::number($row['number'] ?? 0), 'data' => $fields];
        }
        foreach (Tables::rows('SELECT id, session, seats FROM %i WHERE email = %s', Tables::name('waiting'), Stored::text($email)) as $row) {
            $session = Timetable::session(Stored::number($row['session'] ?? 0));
            $data[] = ['group_id' => self::NAME, 'group_label' => __('Bookings', 'wp-woo-bookings'), 'item_id' => 'waiting-' . Stored::number($row['id'] ?? 0), 'data' => [
                ['name' => __('Waiting list', 'wp-woo-bookings'), 'value' => $session === null ? '' : Words::when($session)],
                ['name' => __('Places', 'wp-woo-bookings'), 'value' => Stored::text($row['seats'] ?? '')],
            ]];
        }
        foreach (Instructors::all() as $id => $one) {
            if (strcasecmp($one['email'], Stored::text($email)) === 0) {
                $data[] = ['group_id' => self::NAME, 'group_label' => __('Bookings', 'wp-woo-bookings'), 'item_id' => "instructor-{$id}", 'data' => [
                    ['name' => __('Instructor', 'wp-woo-bookings'), 'value' => $one['name']],
                    ['name' => __('Email', 'wp-woo-bookings'), 'value' => $one['email']],
                ]];
            }
        }

        return ['data' => $data, 'done' => true];
    }

    /** @return array{items_removed: int, items_retained: int, messages: list<string>, done: true} the seat stays booked, without a name */
    public static function erase(mixed $email): array
    {
        $email = Stored::text($email);
        $removed = $email === '' ? 0 : Tables::run('DELETE FROM %i WHERE email = %s', Tables::name('attendee'), $email) + Tables::run('DELETE FROM %i WHERE email = %s', Tables::name('waiting'), $email);

        return ['items_removed' => $removed, 'items_retained' => 0, 'messages' => [], 'done' => true];
    }
}
