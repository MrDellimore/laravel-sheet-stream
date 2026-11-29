<?php

declare(strict_types=1);

namespace MrDellimore\SheetStream\Tests\Fixtures\SheetOrder;

use Illuminate\Support\Collection;
use MrDellimore\SheetStream\Concerns\ToCollection;
use MrDellimore\SheetStream\Concerns\WithHeadingRow;

/** Logs "rows:{label}:{names}" per collection() call. */
class OrderedCollectionSheet implements ToCollection, WithHeadingRow
{
    public function __construct(public readonly string $label) {}

    public function collection(Collection $collection): void
    {
        SheetOrderLog::add("rows:{$this->label}:".$collection->pluck('name')->implode(','));
    }
}
