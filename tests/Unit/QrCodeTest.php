<?php

// SPDX-License-Identifier: AGPL-3.0-or-later

declare(strict_types=1);

namespace Sessions\Tests\Unit;

use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use Sessions\QrCode;

final class QrCodeTest extends TestCase
{
    private const TEXT = 'https://shop.example.org/?sessions_ticket=48213-1-Zk3a9Q7xT2-xx';

    /** Each was the same as that of python-qrcode 8.2 with the same version, correction and mask. */
    #[DataProvider('codes')]
    public function testTheSameAsAnotherGenerator(int $length, int $size, string $hash): void
    {
        $code = QrCode::of(substr(str_repeat(self::TEXT, 3), 0, $length));
        self::assertNotNull($code);
        self::assertCount($size, $code->rows);
        self::assertSame($hash, md5(implode('', $code->rows)));
    }

    /** @return iterable<string, array{int, int, string}> */
    public static function codes(): iterable
    {
        yield 'version 1' => [14, 21, '2b224c14b1df12ed6a9538a16c5f182f'];
        yield 'version 4, in blocks' => [62, 33, 'e677cca33cbb2713d425746b7833c024'];
        yield 'version 6, with filling' => [85, 41, '479b8b9b5141444d51705c9cf97d6b95'];
        yield 'version 7, which names itself' => [122, 45, '5a730ab4c198fe8d71a467e2395c1122'];
        yield 'version 8, blocks of two sizes' => [152, 49, 'a32cb2288dfa67d785303384c837c505'];
        yield 'version 9' => [153, 53, '86b6d4c41ebc180a7d90369dec98462c'];
    }

    public function testTooLong(): void
    {
        self::assertNotNull(QrCode::of(str_repeat('a', 180)));
        self::assertNull(QrCode::of(str_repeat('a', 181)));
    }

    public function testThePicture(): void
    {
        $svg = (string) QrCode::of('a')?->svg('"Ann" & Bob');
        self::assertStringContainsString('viewBox="0 0 29 29"', $svg);
        self::assertStringContainsString('aria-label="&quot;Ann&quot; &amp; Bob"', $svg);
        self::assertStringContainsString('<path d="M4 4h1v1h-1z', $svg, 'the corner, after a border of four');
    }
}
