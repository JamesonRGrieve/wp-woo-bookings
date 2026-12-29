<?php

// SPDX-License-Identifier: AGPL-3.0-or-later

declare(strict_types=1);

/* A real WordPress with a real WooCommerce on a temporary SQLite database, or on the MariaDB that TEST_DB_HOST names (tools/ci.sh runs both): stand-ins for their functions would only repeat what we believe about them. */

require __DIR__ . '/../vendor/autoload.php';

$content = sys_get_temp_dir() . '/wp-woo-bookings-' . getmypid();
$vendor = (string) realpath(__DIR__ . '/../vendor');
mkdir($content . '/themes', recursive: true);
mkdir($content . '/mu-plugins');
if (getenv('TEST_DB_HOST') === false) {
    file_put_contents($content . '/db.php', "<?php const DB_ENGINE = 'sqlite'; require '{$vendor}/wordpress/sqlite-database-integration/wp-includes/sqlite/db.php';");
}
register_shutdown_function(static function () use ($content): void {
    require_once ABSPATH . 'wp-admin/includes/class-wp-filesystem-base.php';
    require_once ABSPATH . 'wp-admin/includes/class-wp-filesystem-direct.php';
    (new WP_Filesystem_Direct(null))->rmdir($content, true);
});

passthru(escapeshellarg(PHP_BINARY) . ' ' . escapeshellarg(__DIR__ . '/install.php') . ' ' . escapeshellarg($content), $failed);
if ($failed !== 0) {
    throw new RuntimeException('WordPress could not be installed for the tests.');
}
file_put_contents($content . '/mu-plugins/woocommerce.php', "<?php require '{$vendor}/woocommerce/woocommerce/woocommerce.php';");
require __DIR__ . '/wordpress.php';
add_filter('pre_wp_mail', '__return_true');
