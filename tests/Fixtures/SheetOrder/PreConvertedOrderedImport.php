<?php

declare(strict_types=1);

namespace MrDellimore\SheetStream\Tests\Fixtures\SheetOrder;

use MrDellimore\SheetStream\Concerns\WithCsvPreConversion;

/** OrderedImport whose workbook the staging producer converts to one CSV per sheet first. */
class PreConvertedOrderedImport extends OrderedImport implements WithCsvPreConversion {}
