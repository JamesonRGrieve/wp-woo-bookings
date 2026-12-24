<?php

// SPDX-License-Identifier: AGPL-3.0-or-later

declare(strict_types=1);

namespace Sessions\Wp;

use Sessions\Stored;

/** What the shop owner's pages are made of. */
final class Screen
{
    public const PAGE = 'sessions';
    public const RIGHT = 'manage_woocommerce';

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
    public static function answer(string $action, \Closure $do): void
    {
        add_action("admin_post_{$action}", static function () use ($action, $do): void {
            $allowed = current_user_can(self::RIGHT) && wp_verify_nonce(Stored::text($_POST['_wpnonce'] ?? ''), $action) !== false;
            wp_safe_redirect(self::address($allowed ? $do() : ['result' => 'refused'])) && exit;
        });
    }

    public static function sent(string $field): string
    {
        return sanitize_text_field(Stored::text(wp_unslash($_POST[$field] ?? '')));
    }

    /** @param array<string, int|string> $arguments */
    public static function link(array $arguments, string $text, string $class): string
    {
        return '<a class="' . $class . '" href="' . esc_url(self::address($arguments)) . '">' . esc_html($text) . '</a>';
    }

    public static function input(string $name, string $value, string $more, string $type = 'text'): string
    {
        return "<input type=\"{$type}\" name=\"{$name}\" value=\"" . esc_attr($value) . "\" {$more}>";
    }

    /**
     * @param array<string, int> $hidden
     * @param array<string, string> $fields by their label
     * @param string $body below the fields, already escaped
     */
    public static function form(string $action, array $hidden, array $fields, string $button = '', string $body = ''): string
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
            . ($rows === '' ? '' : "<table class=\"form-table\">{$rows}</table>") . $body . get_submit_button($button, $button === '' ? 'primary' : 'delete') . '</form>';
    }

    /**
     * @param list<string> $head
     * @param list<list<string>> $rows already escaped
     */
    public static function table(array $head, array $rows, string $empty): string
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
