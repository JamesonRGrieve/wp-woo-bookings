<?php

// SPDX-License-Identifier: AGPL-3.0-or-later

declare(strict_types=1);

namespace Sessions\Wp;

use Sessions\Stored;

/** The plugin's own tables. Times are seconds since 1970; `clock` is what the clock of the room says when a meeting starts. */
final class Tables
{
    private const VERSION = '10';
    private const OPTION = 'sessions_tables_version';

    /** Also runs after an update, when nothing activates the plugin again. */
    public static function install(): void
    {
        if (get_option(self::OPTION) === self::VERSION) {
            return;
        }
        require_once ABSPATH . 'wp-admin/includes/upgrade.php';
        $columns = [
            'room' => 'id bigint(20) unsigned NOT NULL AUTO_INCREMENT,
                name varchar(200) NOT NULL,
                address text NOT NULL,
                size int(10) unsigned NOT NULL,
                zone varchar(64) NOT NULL,
                PRIMARY KEY  (id)',
            'session' => 'id bigint(20) unsigned NOT NULL AUTO_INCREMENT,
                product bigint(20) unsigned NOT NULL,
                room bigint(20) unsigned NOT NULL,
                most int(10) unsigned DEFAULT NULL,
                over_room tinyint(1) NOT NULL DEFAULT 0,
                secret varchar(32) NOT NULL DEFAULT \'\',
                told tinyint(1) NOT NULL DEFAULT 0,
                PRIMARY KEY  (id),
                KEY product (product),
                KEY room (room)',
            'meeting' => 'session bigint(20) unsigned NOT NULL,
                start_at bigint(20) unsigned NOT NULL,
                end_at bigint(20) unsigned NOT NULL,
                clock varchar(16) NOT NULL DEFAULT \'\',
                PRIMARY KEY  (session, start_at),
                KEY start_at (start_at)',
            'hold' => 'owner varchar(64) NOT NULL,
                session bigint(20) unsigned NOT NULL,
                seats int(10) unsigned NOT NULL,
                until bigint(20) unsigned NOT NULL,
                order_id bigint(20) unsigned NOT NULL DEFAULT 0,
                PRIMARY KEY  (owner, session),
                KEY order_id (order_id),
                KEY session (session)',
            'booking' => 'item bigint(20) unsigned NOT NULL,
                order_id bigint(20) unsigned NOT NULL,
                session bigint(20) unsigned NOT NULL,
                seats int(10) unsigned NOT NULL,
                reminded tinyint(1) NOT NULL DEFAULT 0,
                PRIMARY KEY  (item),
                KEY order_id (order_id),
                KEY session (session)',
            'attendee' => 'item bigint(20) unsigned NOT NULL,
                number int(10) unsigned NOT NULL,
                name varchar(200) NOT NULL,
                email varchar(200) NOT NULL,
                answers text,
                PRIMARY KEY  (item, number)',
            'instructor' => 'id bigint(20) unsigned NOT NULL AUTO_INCREMENT,
                name varchar(200) NOT NULL,
                email varchar(200) NOT NULL,
                PRIMARY KEY  (id)',
            'teaches' => 'session bigint(20) unsigned NOT NULL,
                instructor bigint(20) unsigned NOT NULL,
                roster varchar(32) NOT NULL DEFAULT \'\',
                PRIMARY KEY  (session, instructor),
                KEY instructor (instructor)',
            'waiting' => 'id bigint(20) unsigned NOT NULL AUTO_INCREMENT,
                session bigint(20) unsigned NOT NULL,
                email varchar(200) NOT NULL,
                seats int(10) unsigned NOT NULL,
                code varchar(32) NOT NULL,
                owner varchar(64) NOT NULL DEFAULT \'\',
                until bigint(20) unsigned NOT NULL DEFAULT 0,
                PRIMARY KEY  (id),
                UNIQUE KEY who (session, email)',
            'arrival' => 'session bigint(20) unsigned NOT NULL,
                item bigint(20) unsigned NOT NULL,
                number int(10) unsigned NOT NULL,
                at bigint(20) unsigned NOT NULL,
                PRIMARY KEY  (session, item, number)',
            'kind' => 'id bigint(20) unsigned NOT NULL AUTO_INCREMENT,
                product bigint(20) unsigned NOT NULL,
                name varchar(200) NOT NULL,
                amount decimal(19,4) NOT NULL,
                PRIMARY KEY  (id),
                KEY product (product)',
            'history' => 'id bigint(20) unsigned NOT NULL AUTO_INCREMENT,
                at bigint(20) unsigned NOT NULL,
                person bigint(20) unsigned NOT NULL,
                session bigint(20) unsigned NOT NULL,
                what text NOT NULL,
                PRIMARY KEY  (id),
                KEY session (session)',
            'price' => 'product bigint(20) unsigned NOT NULL,
                room bigint(20) unsigned NOT NULL,
                session bigint(20) unsigned NOT NULL,
                kind bigint(20) unsigned NOT NULL,
                amount decimal(19,4) NOT NULL,
                offered tinyint(1) NOT NULL,
                PRIMARY KEY  (product, room, session, kind),
                KEY session (session)',
        ];
        foreach ($columns as $name => $definition) {
            dbDelta('CREATE TABLE ' . self::name($name) . " ({$definition}) " . self::database()->get_charset_collate() . ';');
        }
        update_option(self::OPTION, self::VERSION);
    }

    public static function name(string $table): string
    {
        return self::database()->prefix . 'sessions_' . $table;
    }

    /**
     * @param literal-string $query with `%i` for each table and `%d` or `%s` for each value
     *
     * @return list<array<array-key, mixed>>
     *
     * @phpstan-impure
     */
    public static function rows(string $query, int|string ...$values): array
    {
        $wpdb = self::database();
        $rows = Stored::list($wpdb->get_results(Stored::text($wpdb->prepare($query, ...$values)), 'ARRAY_A'));
        self::check();

        return array_values(array_map(Stored::list(...), $rows));
    }

    /**
     * @param literal-string $query
     *
     * @return int how many rows it changed
     */
    public static function run(string $query, int|string ...$values): int
    {
        $wpdb = self::database();
        $changed = $wpdb->query(Stored::text($wpdb->prepare($query, ...$values)));
        self::check();

        return (int) $changed;
    }

    /**
     * All of it, or nothing when it throws. WooCommerce's own transactions, because an order may already be inside one.
     * Never inside another call of this: the database ends the first transaction when a second one starts.
     *
     * @template T
     *
     * @param \Closure(): T $change
     *
     * @return T
     */
    public static function together(\Closure $change): mixed
    {
        wc_transaction_query('start');
        try {
            $answer = $change();
            wc_transaction_query('commit');

            return $answer;
        } catch (\RuntimeException $error) {
            wc_transaction_query('rollback');

            throw $error;
        }
    }

    /** WordPress only notes an error, and forgets it at the next query. */
    private static function check(): void
    {
        $error = self::database()->last_error;
        if ($error !== '') {
            throw new \RuntimeException($error);
        }
    }

    public static function database(): \wpdb
    {
        /** @var \wpdb $wpdb */
        global $wpdb;

        return $wpdb;
    }
}
