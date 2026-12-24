<?php

// SPDX-License-Identifier: AGPL-3.0-or-later

declare(strict_types=1);

namespace Sessions\Wp;

use Sessions\Session;
use Sessions\Stored;

/** Who teaches which session. Only a name and an address for email: nobody needs an account for it. */
final class Instructors
{
    private const PERSON = 'sessions_instructor';
    private const TEACH = 'sessions_teach';

    public static function register(): void
    {
        Screen::answer(self::PERSON, self::save(...));
        Screen::answer(self::TEACH, self::teach(...));
    }

    /**
     * @return array<int, array{name: string, email: string}> by id
     *
     * @phpstan-impure
     */
    public static function all(): array
    {
        return self::read(Tables::rows('SELECT * FROM %i ORDER BY name', Tables::name('instructor')));
    }

    /**
     * @return array<int, array{name: string, email: string}> by id
     *
     * @phpstan-impure
     */
    public static function of(int $session): array
    {
        return self::read(Tables::rows('SELECT i.* FROM %i i JOIN %i t ON t.instructor = i.id WHERE t.session = %d ORDER BY i.name', Tables::name('instructor'), Tables::name('teaches'), $session));
    }

    /**
     * The names for a whole month in one query.
     *
     * @return array<int, string> by session
     *
     * @phpstan-impure
     */
    public static function between(int $from, int $until): array
    {
        $names = [];
        foreach (Tables::rows('SELECT DISTINCT t.session, i.name FROM %i t JOIN %i i ON i.id = t.instructor JOIN %i m ON m.session = t.session WHERE m.start_at < %d AND m.end_at > %d ORDER BY i.name', Tables::name('teaches'), Tables::name('instructor'), Tables::name('meeting'), $until, $from) as $row) {
            $session = Stored::number($row['session'] ?? 0);
            $names[$session] = (isset($names[$session]) ? "{$names[$session]}, " : '') . Stored::text($row['name'] ?? '');
        }

        return $names;
    }

    /** @param list<int> $instructors */
    public static function assign(int $session, array $instructors): void
    {
        foreach (array_diff(array_keys(self::of($session)), $instructors) as $gone) {
            Tables::run('DELETE FROM %i WHERE session = %d AND instructor = %d', Tables::name('teaches'), $session, $gone);
        }
        foreach (array_intersect($instructors, array_keys(self::all())) as $id) {
            Tables::run('INSERT IGNORE INTO %i (session, instructor) VALUES (%d, %d)', Tables::name('teaches'), $session, $id);
        }
    }

    public static function show(int $id): void
    {
        $rows = [];
        $all = self::all();
        foreach ($all as $number => $one) {
            $rows[] = [Screen::link(['people' => $number], $one['name'], 'row-title'), esc_html($one['email'])];
        }
        echo '<h1>' . esc_html__('Instructors', 'wp-woo-bookings') . '</h1>'
            . Screen::table([__('Name', 'wp-woo-bookings'), __('Email', 'wp-woo-bookings')], $rows, __('Nobody yet.', 'wp-woo-bookings'))
            . '<h2>' . (isset($all[$id]) ? esc_html__('Change an instructor', 'wp-woo-bookings') : esc_html__('Add an instructor', 'wp-woo-bookings')) . '</h2><p>'
            . esc_html__('Choose who teaches on the page of a session. To remove somebody, empty the name.', 'wp-woo-bookings') . '</p>'
            . Screen::form(self::PERSON, ['instructor' => isset($all[$id]) ? $id : 0], [
                __('Name', 'wp-woo-bookings') => Screen::input('name', $all[$id]['name'] ?? '', 'class="regular-text"'),
                __('Email', 'wp-woo-bookings') => Screen::input('email', $all[$id]['email'] ?? '', 'required class="regular-text"', 'email'),
            ]);
    }

    /** On the page of a session, with whoever has to be somewhere else at the same time. */
    public static function form(Session $session): string
    {
        $all = self::all();
        if ($all === []) {
            return '';
        }
        $there = self::of($session->id);
        $boxes = '';
        foreach ($all as $id => $one) {
            $boxes .= "<label style=\"display:inline-block;margin:0 1.5em .5em 0\"><input type=\"checkbox\" name=\"instructors[]\" value=\"{$id}\"" . (isset($there[$id]) ? ' checked' : '') . '> ' . esc_html($one['name']) . '</label> ';
        }
        $twice = '';
        foreach (Tables::rows('SELECT DISTINCT i.name, o.session FROM %i t JOIN %i o ON o.instructor = t.instructor AND o.session <> t.session JOIN %i i ON i.id = t.instructor JOIN %i m ON m.session = t.session JOIN %i n ON n.session = o.session AND n.start_at < m.end_at AND n.end_at > m.start_at WHERE t.session = %d ORDER BY i.name, o.session', Tables::name('teaches'), Tables::name('teaches'), Tables::name('instructor'), Tables::name('meeting'), Tables::name('meeting'), $session->id) as $row) {
            $id = Stored::number($row['session'] ?? 0);
            $other = Timetable::session($id);
            /* translators: %s: name of an instructor */
            $twice .= '<li>' . esc_html(sprintf(__('%s is also here at that time:', 'wp-woo-bookings'), Stored::text($row['name'] ?? ''))) . ' ' . Screen::link(['session' => $id], $other === null ? (string) $id : implode(', ', array_column(Words::describe($other), 'value')), '') . '</li>';
        }

        return '<h2>' . esc_html__('Who teaches', 'wp-woo-bookings') . '</h2>'
            . ($twice === '' ? '' : "<div class=\"notice notice-warning inline\"><ul>{$twice}</ul></div>")
            . Screen::form(self::TEACH, ['session' => $session->id], [__('Instructors', 'wp-woo-bookings') => $boxes]);
    }

    /** @return array<string, int|string> */
    private static function save(): array
    {
        $id = Stored::number($_POST['instructor'] ?? 0);
        $name = Screen::sent('name');
        $email = sanitize_email(Screen::sent('email'));
        $old = self::all()[$id] ?? null;
        if (($id > 0 && $old === null) || ($name === '' && $id === 0) || ($name !== '' && $email === '')) {
            return ['people' => $id, 'result' => 'wrong'];
        }
        $about = $name === '' ? $old['name'] ?? '' : $name;
        /* translators: %s: name of an instructor */
        History::watch(0, sprintf(__('Instructor %s', 'wp-woo-bookings'), $about), static fn(): array => self::known($id), static function () use ($id, $name, $email): void {
            if ($name === '') {
                Tables::run('DELETE FROM %i WHERE instructor = %d', Tables::name('teaches'), $id);
                Tables::run('DELETE FROM %i WHERE id = %d', Tables::name('instructor'), $id);
            } elseif ($id > 0) {
                Tables::run('UPDATE %i SET name = %s, email = %s WHERE id = %d', Tables::name('instructor'), $name, $email, $id);
            } else {
                Tables::run('INSERT INTO %i (name, email) VALUES (%s, %s)', Tables::name('instructor'), $name, $email);
            }
        });

        return ['people' => 0, 'result' => $name === '' ? 'removed' : 'saved'];
    }

    /** @return array<string, string> what the history says: one, or the names of all for a new one */
    private static function known(int $id): array
    {
        $all = self::all();

        return $id === 0
            ? [__('Instructors', 'wp-woo-bookings') => implode(', ', array_column($all, 'name'))]
            : [__('Name', 'wp-woo-bookings') => $all[$id]['name'] ?? '', __('Email', 'wp-woo-bookings') => $all[$id]['email'] ?? ''];
    }

    /** @return array<string, int|string> */
    private static function teach(): array
    {
        $id = Stored::number($_POST['session'] ?? 0);
        if (Timetable::session($id) === null) {
            return ['session' => $id, 'result' => 'wrong'];
        }
        $chosen = array_values(array_map(Stored::number(...), Stored::list($_POST['instructors'] ?? null)));
        History::watch($id, __('Session', 'wp-woo-bookings'), static fn(): array => [__('Instructors', 'wp-woo-bookings') => implode(', ', array_column(self::of($id), 'name'))], static function () use ($id, $chosen): void {
            self::assign($id, $chosen);
        });

        return ['session' => $id, 'result' => 'saved'];
    }

    /**
     * @param list<array<array-key, mixed>> $rows
     *
     * @return array<int, array{name: string, email: string}>
     */
    private static function read(array $rows): array
    {
        $people = [];
        foreach ($rows as $row) {
            $people[Stored::number($row['id'] ?? 0)] = ['name' => Stored::text($row['name'] ?? ''), 'email' => Stored::text($row['email'] ?? '')];
        }

        return $people;
    }
}
