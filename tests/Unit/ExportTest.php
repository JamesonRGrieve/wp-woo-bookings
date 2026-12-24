<?php

// SPDX-License-Identifier: AGPL-3.0-or-later

declare(strict_types=1);

namespace Sessions\Tests\Unit;

use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use Sessions\Export;

final class ExportTest extends TestCase
{
    private const TITLES = 'ID,Status,Start date,End date,Product ID,Order ID,Order item ID';

    /** @return iterable<string, array{string}> */
    public static function marks(): iterable
    {
        yield 'commas' => [','];
        yield 'semicolons' => [';'];
        yield 'tabs' => ["\t"];
    }

    #[DataProvider('marks')]
    public function testEveryRowByTheNameOfItsField(string $mark): void
    {
        $file = Export::of("\u{FEFF}" . str_replace(',', $mark, self::TITLES . ",Note\r\n7,paid,a,b,3,4,5,\"two\nlines\"\r\n\r\n8,confirmed"));

        self::assertSame([], $file->missing);
        self::assertSame([
            ['id' => '7', 'status' => 'paid', 'start' => 'a', 'end' => 'b', 'product_id' => '3', 'order_id' => '4', 'order_item_id' => '5', 'note' => "two\nlines"],
            ['id' => '8', 'status' => 'confirmed', 'start' => '', 'end' => '', 'product_id' => '', 'order_id' => '', 'order_item_id' => '', 'note' => ''],
        ], $file->rows);
    }

    public function testAnotherFile(): void
    {
        $file = Export::of("id,status,start,end,product_id\n1,paid,a,b,3");
        self::assertSame(['order_id', 'order_item_id'], $file->missing);
        self::assertSame([], $file->rows);
        self::assertCount(7, Export::of('')->missing);
    }

    /** @return iterable<string, array{string, ?int}> */
    public static function times(): iterable
    {
        yield 'behind UTC' => ['2100-01-05T04:00:00-05:00', 4102822800];
        yield 'ahead of it' => ['2100-01-05 10:00:00+0100', 4102822800];
        yield 'UTC' => ['2100-01-05T09:00:00Z', 4102822800];
        yield 'on nobody knows which clock' => ['2100-01-05T09:00:00', null];
        yield 'a month that is not there' => ['2100-13-05T09:00:00Z', null];
        yield 'words' => ['tomorrow', null];
    }

    #[DataProvider('times')]
    public function testATime(string $text, ?int $time): void
    {
        self::assertSame($time, Export::time($text));
    }

    /** @return iterable<string, array{array<string, string>, int}> */
    public static function people(): iterable
    {
        yield 'by kind' => [['person_counts' => '{"12":2,"13":1}'], 3];
        yield 'their number' => [['persons_total' => '4'], 4];
        yield 'nothing' => [[], 1];
        yield 'nonsense' => [['person_counts' => '{', 'persons_total' => 'x'], 1];
    }

    /** @param array<string, string> $row */
    #[DataProvider('people')]
    public function testHowManyPeople(array $row, int $people): void
    {
        self::assertSame($people, Export::people($row));
    }
}
