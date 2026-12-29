<?php

// SPDX-License-Identifier: AGPL-3.0-or-later

/*
 * For Psalm alone, over php-stubs/woocommerce-stubs: WooCommerce documents these as floats, but returns what is
 * stored, which is text, or what a filter answers.
 */

abstract class WC_Abstract_Order extends WC_Abstract_Legacy_Order
{
    /**
     * @param string $context
     *
     * @return string|int|float
     */
    public function get_total($context = 'view') {}
}

class WC_Order extends WC_Abstract_Order
{
    /**
     * @param int $item_id
     * @param string $item_type
     *
     * @return string|int|float
     */
    public function get_total_refunded_for_item($item_id, $item_type = 'line_item') {}
}

/**
 * @param WC_Product $product
 * @param array<string, mixed> $args
 *
 * @return string|int|float
 */
function wc_get_price_to_display($product, $args = []) {}
