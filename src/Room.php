<?php

// SPDX-License-Identifier: AGPL-3.0-or-later

declare(strict_types=1);

namespace Sessions;

/** Where sessions happen, and the clock on its wall. */
final readonly class Room
{
    public function __construct(
        public int $id,
        public string $name,
        public string $address,
        public int $size,
        public \DateTimeZone $zone,
    ) {}

    /** Its name, and its address when that is known. */
    public function place(): string
    {
        return $this->address === '' ? $this->name : "{$this->name}, {$this->address}";
    }
}
