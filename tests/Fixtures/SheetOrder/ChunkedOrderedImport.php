<?php

declare(strict_types=1);

namespace MrDellimore\SheetStream\Tests\Fixtures\SheetOrder;

use MrDellimore\SheetStream\Concerns\WithChunkReading;

/** OrderedImport whose sheets are read in chunks of two rows. */
class ChunkedOrderedImport extends OrderedImport implements WithChunkReading
{
    public function chunkSize(): int
    {
        return 2;
    }
}
