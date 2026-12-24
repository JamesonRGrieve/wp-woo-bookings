<?php

// SPDX-License-Identifier: AGPL-3.0-or-later

declare(strict_types=1);

namespace Sessions;

/** Who a seat is for, such as a child, and what it costs. Number 0 without a name is anybody, for the price of the product. */
final readonly class Kind
{
    public function __construct(
        public int $id,
        public string $name,
        public string $price,
    ) {}
}
