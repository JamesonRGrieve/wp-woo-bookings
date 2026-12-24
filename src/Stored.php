<?php

// SPDX-License-Identifier: AGPL-3.0-or-later

declare(strict_types=1);

namespace Sessions;

/** Reads what was stored without trusting it: anything of another kind counts as empty. */
final class Stored
{
    public static function text(mixed $value): string
    {
        return is_scalar($value) ? (string) $value : '';
    }

    public static function number(mixed $value): int
    {
        return is_numeric($value) ? max(0, (int) $value) : 0;
    }

    /** @return array<array-key, mixed> */
    public static function list(mixed $value): array
    {
        return is_array($value) ? $value : [];
    }
}
