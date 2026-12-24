<?php

// SPDX-License-Identifier: AGPL-3.0-or-later

declare(strict_types=1);

namespace Sessions\Wp;

use Automattic\WooCommerce\Utilities\FeaturesUtil;

final class Plugin
{
    public static function boot(): void
    {
        add_action('before_woocommerce_init', self::declare(...));
        add_action('init', Tables::install(...));
        // WordPress lets nobody switch the plugin on without WooCommerce, but it can still be missing after a failed update.
        add_action('woocommerce_loaded', Cart::register(...));
        add_action('woocommerce_loaded', Orders::register(...));
        add_action('woocommerce_loaded', Attendees::register(...));
        add_action('woocommerce_loaded', Changes::register(...));
        add_action('woocommerce_loaded', Charge::register(...));
        add_action('woocommerce_loaded', Calendar::register(...));
        add_action('woocommerce_loaded', Privacy::register(...));
        add_action('woocommerce_loaded', Requests::register(...));
        add_action('woocommerce_loaded', Reminders::register(...));
        add_action('woocommerce_loaded', TimetablePage::register(...));
        add_action('woocommerce_loaded', Waiting::register(...));
        add_action('woocommerce_loaded', Tickets::register(...));
        register_deactivation_hook(dirname(__DIR__, 2) . '/wp-woo-bookings.php', Reminders::stop(...));
    }

    /** Without this, WooCommerce keeps a shop on its old way to store orders. */
    private static function declare(): void
    {
        FeaturesUtil::declare_compatibility('custom_order_tables', dirname(__DIR__, 2) . '/wp-woo-bookings.php');
    }
}
