<?php

// SPDX-License-Identifier: AGPL-3.0-or-later

declare(strict_types=1);

namespace Sessions\Wp;

use Sessions\Stored;

/**
 * What a course asks about each person who comes, such as an allergy or a size. Written one on each line: choices after a
 * |, and a * at the end of a question that needs an answer.
 */
final class Questions
{
    private const META = '_sessions_questions';
    private const MOST = 20;

    /** Of an answer, in characters. */
    private const LENGTH = 500;

    public static function set(int $product, string $lines): void
    {
        update_post_meta($product, self::META, addslashes(implode("\n", array_slice(self::lines($lines), 0, self::MOST))));
    }

    public static function text(int $product): string
    {
        return Stored::text(get_post_meta($product, self::META, true));
    }

    /**
     * What is still to be answered about somebody who comes.
     *
     * @param array{name: string, email: string, answers: array<array-key, string>} $person
     *
     * @return list<string>
     */
    public static function missing(int $product, array $person): array
    {
        $missing = $person['name'] === '' ? [__('Name', 'wp-woo-bookings')] : [];
        foreach (self::of($product) as [$question, $needed]) {
            if ($needed && ($person['answers'][$question] ?? '') === '') {
                $missing[] = $question;
            }
        }

        return $missing;
    }

    /**
     * @param array<array-key, string> $answers by their question
     * @param string $field the start of the name of each field
     */
    public static function fields(int $product, array $answers, string $field): string
    {
        $html = '';
        foreach (self::of($product) as [$question, $needed, $choices]) {
            $answer = $answers[$question] ?? '';
            $name = $field . '[' . self::key($question) . ']';
            $required = $needed ? ' required' : '';
            $input = "<input type=\"text\" name=\"{$name}\" value=\"" . esc_attr($answer) . '" maxlength="' . self::LENGTH . "\"{$required}>";
            if ($choices !== []) {
                $input = "<select name=\"{$name}\"{$required}><option value=\"\"></option>";
                foreach ($choices as $choice) {
                    $input .= '<option' . selected($choice, $answer, false) . '>' . esc_html($choice) . '</option>';
                }
                $input .= '</select>';
            }
            /* translators: %s: a question */
            $html .= ' <label>' . esc_html($needed ? $question : sprintf(__('%s (optional)', 'wp-woo-bookings'), $question)) . " {$input}</label>";
        }

        return $html;
    }

    /**
     * What was sent, over what was known. An answer to a question that is no longer asked stays.
     *
     * @param array<array-key, mixed> $sent
     * @param array<array-key, string> $known
     *
     * @return array<array-key, string> by their question
     */
    public static function read(int $product, array $sent, array $known): array
    {
        foreach (self::of($product) as [$question, , $choices]) {
            $key = self::key($question);
            if (isset($sent[$key])) {
                $answer = mb_substr(sanitize_text_field(Stored::text($sent[$key])), 0, self::LENGTH);
                $known[$question] = $choices === [] || in_array($answer, $choices, true) ? $answer : '';
            }
        }

        return array_filter($known, static fn(string $answer): bool => $answer !== '');
    }

    /** @return list<array{string, bool, list<string>}> the question, whether it needs an answer, and the choices */
    private static function of(int $product): array
    {
        $all = [];
        foreach (self::lines(self::text($product)) as $line) {
            $parts = array_map(trim(...), explode('|', $line));
            $question = rtrim($parts[0], '* ');
            if ($question !== '') {
                $all[] = [$question, str_ends_with($parts[0], '*'), array_values(array_filter(array_slice($parts, 1), static fn(string $choice): bool => $choice !== ''))];
            }
        }

        return $all;
    }

    /** @return list<string> */
    private static function lines(string $text): array
    {
        return array_values(array_filter(array_map(trim(...), explode("\n", $text)), static fn(string $line): bool => $line !== ''));
    }

    /** Not its place in the list, which may change while somebody fills in the form. */
    private static function key(string $question): string
    {
        return substr(md5($question), 0, 12);
    }
}
