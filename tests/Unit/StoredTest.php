<?php

// SPDX-License-Identifier: AGPL-3.0-or-later

declare(strict_types=1);

namespace Sessions\Tests\Unit;

use PHPUnit\Framework\TestCase;
use Sessions\Stored;

final class StoredTest extends TestCase
{
    public function testAnythingOfAnotherKindIsEmpty(): void
    {
        self::assertSame(['7', ''], [Stored::text(7), Stored::text(['a'])]);
        self::assertSame([7, 0, 0], [Stored::number('7'), Stored::number(-7), Stored::number('seven')]);
        self::assertSame([['a'], []], [Stored::list(['a']), Stored::list('a')]);
    }
}
