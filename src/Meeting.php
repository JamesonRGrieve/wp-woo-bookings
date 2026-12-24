<?php

// SPDX-License-Identifier: AGPL-3.0-or-later

declare(strict_types=1);

namespace Sessions;

/** One stretch of time in which a session uses its room. Seconds since 1970, so that no time zone is ever in doubt. */
final readonly class Meeting
{
    public function __construct(
        public int $start,
        public int $end,
    ) {
        if ($end <= $start) {
            throw new \InvalidArgumentException('A meeting ends after it starts.');
        }
    }

    /** One that ends when the other starts is no overlap. */
    public function overlaps(self $other): bool
    {
        return $this->start < $other->end && $other->start < $this->end;
    }
}
