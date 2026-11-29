<?php

declare(strict_types=1);

namespace MrDellimore\SheetStream\Tests\Fixtures\SheetOrder;

/** What the sheet-order fixtures did, in the order they did it. Static, so queued jobs share it. */
final class SheetOrderLog
{
    /** @var list<string> */
    public static array $entries = [];

    public static function reset(): void
    {
        self::$entries = [];
    }

    public static function add(string $entry): void
    {
        self::$entries[] = $entry;
    }
}
