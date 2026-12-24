<?php

// SPDX-License-Identifier: AGPL-3.0-or-later

declare(strict_types=1);


namespace Sessions\Wp;

final class Plugin
{
    public static function boot(): void
    {
        add_action('init', Tables::install(...));
    }
}
