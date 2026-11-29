<?php

declare(strict_types=1);

namespace MrDellimore\SheetStream\Tests\Fixtures\SheetOrder;

use Illuminate\Database\Eloquent\Model;
use MrDellimore\SheetStream\Concerns\ToModel;
use MrDellimore\SheetStream\Concerns\WithHeadingRow;
use MrDellimore\SheetStream\Tests\Fixtures\StubModel;

/** Logs "model:{label}:{name}" per model() call and saves a StubModel for the row. */
class OrderedModelSheet implements ToModel, WithHeadingRow
{
    public function __construct(public readonly string $label) {}

    public function model(array $row): Model
    {
        SheetOrderLog::add("model:{$this->label}:{$row['name']}");

        return new StubModel(['name' => $row['name'], 'email' => $row['email']]);
    }
}
