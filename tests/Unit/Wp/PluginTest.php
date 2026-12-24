<?php

// SPDX-License-Identifier: AGPL-3.0-or-later

declare(strict_types=1);

namespace Sessions\Tests\Unit\Wp;

use PHPUnit\Framework\TestCase;
use Sessions\Wp\Plugin;

final class PluginTest extends TestCase
{
    public function testItStartsWithWordPressAndWooCommerce(): void
    {
        self::assertSame('11.4.1', WC()->version);
        self::assertSame([false, 1], [has_action('woocommerce_loaded'), did_action('woocommerce_loaded')]);
        Plugin::boot();
        self::assertTrue(has_action('woocommerce_loaded'));
    }
}
