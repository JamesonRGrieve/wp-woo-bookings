<?php

// SPDX-License-Identifier: AGPL-3.0-or-later

declare(strict_types=1);

namespace Sessions\Wp;

use Sessions\Stored;

/**
 * Some of the people of one line, so that they can go somewhere else: they get a line of their own in the same order. Both
 * lines together cost what the one did, with its discount and its taxes.
 */
final class Split
{
    /** How much of the product's stock a line took, by WooCommerce. */
    private const STOCK = '_reduced_stock';

    /** Whether the people of a line can go apart. After a refund nobody knows whose money it was. */
    public static function can(\WC_Order $order, \WC_Order_Item_Product $item): bool
    {
        $refunded = (float) abs($order->get_qty_refunded_for_item($item->get_id())) + abs((float) $order->get_total_refunded_for_item($item->get_id()));

        return $item->get_quantity() > 1 && Ledger::line($item->get_id()) === $item->get_quantity() && $refunded === 0.0;
    }

    /**
     * @param list<int> $people their numbers in the line
     *
     * @return ?\WC_Order_Item_Product the line that has exactly these people; null when there can't be one
     */
    public static function off(\WC_Order $order, \WC_Order_Item_Product $item, array $people): ?\WC_Order_Item_Product
    {
        $seats = Ledger::line($item->get_id());
        if ($people === [] || max($people) >= $seats) {
            return null;
        }
        if (count($people) === $seats) {
            return $item;
        }
        if (!self::can($order, $item)) {
            return null;
        }
        try {
            $new = Ledger::split($item->get_id(), count($people), static function (int $seats) use ($item, $people): int {
                if ($seats !== $item->get_quantity()) {
                    throw new \RuntimeException('Somebody else has just changed this line.');
                }
                $new = self::line($item, count($people));
                Attendees::part($item->get_id(), $new, $people, $seats);

                return $new;
            });
        } catch (\RuntimeException) {
            return null;
        }
        $line = $order->get_item($new);

        return $line instanceof \WC_Order_Item_Product ? $line : null;
    }

    private static function line(\WC_Order_Item_Product $item, int $seats): int
    {
        $all = $item->get_quantity();
        $new = new \WC_Order_Item_Product();
        $new->set_order_id($item->get_order_id());
        $new->set_name($item->get_name());
        $new->set_product_id($item->get_product_id());
        $new->set_variation_id($item->get_variation_id());
        $new->set_tax_class($item->get_tax_class());
        $known = $item->get_meta_data();
        array_walk($known, static function (mixed $meta) use ($new): void {
            $data = $meta instanceof \WC_Meta_Data ? $meta->get_data() : [];
            $name = Stored::text($data['key'] ?? '');
            if (!in_array($name, ['', Charge::OPEN, self::STOCK], true)) {
                $new->add_meta_data($name, self::value($data['value'] ?? ''));
            }
        });
        $stock = Stored::number($item->get_meta(self::STOCK));
        if ($stock > 0) {
            $new->update_meta_data(self::STOCK, (string) min($seats, $stock));
            $item->update_meta_data(self::STOCK, (string) max(0, $stock - $seats));
        }
        $total = self::share($item->get_total(), $seats, $all);
        $subtotal = self::share($item->get_subtotal(), $seats, $all);
        $taxes = $item->get_taxes();
        $part = [];
        $rest = [];
        foreach (['total', 'subtotal'] as $kind) {
            foreach (array_map(Stored::text(...), Stored::list($taxes[$kind] ?? null)) as $rate => $tax) {
                $part[$kind][$rate] = self::share($tax, $seats, $all);
                $rest[$kind][$rate] = self::rest($tax, $part[$kind][$rate]);
            }
        }
        $new->set_quantity($seats);
        $new->set_subtotal($subtotal);
        $new->set_total($total);
        $new->set_taxes($part);
        $new->save();

        $item->set_quantity($all - $seats);
        $item->set_subtotal(self::rest($item->get_subtotal(), $subtotal));
        $item->set_total(self::rest($item->get_total(), $total));
        $item->set_taxes($rest);
        $item->save();

        return $new->get_id();
    }

    /**
     * Other plugins keep lists on a line too.
     *
     * @return array<array-key, mixed>|string
     */
    private static function value(mixed $value): array|string
    {
        return is_array($value) ? $value : Stored::text($value);
    }

    private static function share(string $amount, int $seats, int $all): string
    {
        return wc_format_decimal((float) $amount * (float) $seats / (float) $all, wc_get_price_decimals());
    }

    /** What is left, so that no cent is lost. */
    private static function rest(string $amount, string $share): string
    {
        return wc_format_decimal((float) $amount - (float) $share, wc_get_rounding_precision());
    }
}
