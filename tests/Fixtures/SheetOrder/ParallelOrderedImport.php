<?php

declare(strict_types=1);

namespace MrDellimore\SheetStream\Tests\Fixtures\SheetOrder;

use MrDellimore\SheetStream\Concerns\ShouldQueue;
use MrDellimore\SheetStream\Concerns\WithParallelSheets;

/** OrderedImport fanned out as one queued job per sheet. */
class ParallelOrderedImport extends OrderedImport implements ShouldQueue, WithParallelSheets {}
