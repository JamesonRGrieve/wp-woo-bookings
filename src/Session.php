<?php

// SPDX-License-Identifier: AGPL-3.0-or-later

declare(strict_types=1);

namespace Sessions;

/** What somebody can book: a course of three evenings is one session with three meetings. */
final readonly class Session
{
    /**
     * @param int|null $most seats for this session alone; without it, the room decides
     * @param bool $over it may have more people than the room is for, because staff said so
     * @param non-empty-list<Meeting> $meetings
     */
    public function __construct(
        public int $id,
        public int $product,
        public int $room,
        public ?int $most,
        public bool $over,
        public array $meetings,
    ) {}

    public function start(): int
    {
        return min(array_map(static fn(Meeting $meeting): int => $meeting->start, $this->meetings));
    }

    public function end(): int
    {
        return max(array_map(static fn(Meeting $meeting): int => $meeting->end, $this->meetings));
    }
}
