<?php

declare(strict_types=1);

namespace MrDellimore\SheetStream\Tests\Fixtures\SheetOrder;

use MrDellimore\SheetStream\Engine\Contracts\Reader;

/** Wraps a reader and counts how many passes over its sheets were started. */
final class CountingReader implements Reader
{
    public int $passes = 0;

    public function __construct(private readonly Reader $reader) {}

    public function open(string $path): void
    {
        $this->reader->open($path);
    }

    public function sheets(): iterable
    {
        $this->passes++;

        yield from $this->reader->sheets();
    }

    public function close(): void
    {
        $this->reader->close();
    }
}
