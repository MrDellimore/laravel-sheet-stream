<?php

declare(strict_types=1);

namespace MrDellimore\SheetStream\Tests\Fixtures\SheetOrder;

use MrDellimore\SheetStream\Concerns\WithEvents;
use MrDellimore\SheetStream\Concerns\WithMultipleSheets;
use MrDellimore\SheetStream\Events\AfterChunk;
use MrDellimore\SheetStream\Events\AfterImport;
use MrDellimore\SheetStream\Events\AfterSheet;
use MrDellimore\SheetStream\Events\BeforeImport;
use MrDellimore\SheetStream\Events\BeforeSheet;

/**
 * A multi-sheet import with whatever mapping the test gives it. Logs every import event,
 * the sheet events with the sheet index (and name) they carry.
 */
class OrderedImport implements WithEvents, WithMultipleSheets
{
    public int $sheetsCalls = 0;

    /** @param  array<int|string, object>  $sheets */
    public function __construct(private readonly array $sheets) {}

    public function sheets(): array
    {
        $this->sheetsCalls++;

        return $this->sheets;
    }

    public function registerEvents(): array
    {
        return [
            BeforeImport::class => fn () => SheetOrderLog::add('BeforeImport'),
            BeforeSheet::class => fn (BeforeSheet $event) => SheetOrderLog::add("BeforeSheet:{$event->sheetIndex}:{$event->sheetName}"),
            AfterChunk::class => fn (AfterChunk $event) => SheetOrderLog::add("AfterChunk:{$event->sheetIndex}#{$event->chunkNumber}"),
            AfterSheet::class => fn (AfterSheet $event) => SheetOrderLog::add("AfterSheet:{$event->sheetIndex}:{$event->sheetName}"),
            AfterImport::class => fn () => SheetOrderLog::add('AfterImport'),
        ];
    }
}
