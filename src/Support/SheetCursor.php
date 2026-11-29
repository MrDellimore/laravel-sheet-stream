<?php

declare(strict_types=1);

namespace MrDellimore\SheetStream\Support;

use Closure;
use Generator;

/**
 * Finds a workbook's sheets by index or name, in any order, on top of a source that can
 * only list them front to back.
 *
 * It reads forward only as far as each lookup needs, so sheets asked for in tab order
 * cost one pass. Going back to an earlier sheet starts a new pass, which is free where a
 * sheet is its own part of the file (XLSX, PhpSpreadsheet) and re-reads the file up to
 * that sheet where it is not (.ods through OpenSpout).
 *
 * @internal
 *
 * @template TSheet
 */
final class SheetCursor
{
    /** @var Generator<int, TSheet>|null */
    private ?Generator $pass = null;

    /** @var list<string> the name of every sheet reached so far, by sheet index */
    private array $names = [];

    private bool $reachedEnd = false;

    /**
     * @param  Closure(): iterable<int, TSheet>  $open  a new pass over the sheets, keyed by sheet index
     * @param  Closure(TSheet): string  $nameOf
     */
    public function __construct(
        private readonly Closure $open,
        private readonly Closure $nameOf,
    ) {}

    /**
     * The index of the sheet a WithMultipleSheets key refers to, or null when the workbook
     * has none. An integer is a sheet index; when there is no sheet at that index it is
     * tried as a name, because PHP turns a numeric name used as an array key ('2024')
     * into an integer.
     */
    public function indexOf(int|string $key): ?int
    {
        if (is_int($key) && $this->has($key)) {
            return $key;
        }

        $name = (string) $key;

        for ($index = 0; $this->has($index); $index++) {
            if ($this->names[$index] === $name) {
                return $index;
            }
        }

        return null;
    }

    /**
     * The sheet at an index, ready to read, or null when the workbook has no such sheet.
     *
     * @return TSheet|null
     */
    public function sheet(int $index): mixed
    {
        return $this->has($index) ? $this->moveTo($index) : null;
    }

    /** Whether the workbook has a sheet at this index, reading forward to find out when needed. */
    private function has(int $index): bool
    {
        if ($index < 0) {
            return false;
        }

        while (! isset($this->names[$index]) && ! $this->reachedEnd) {
            $this->moveTo(count($this->names));
        }

        return isset($this->names[$index]);
    }

    /**
     * @param  int  $index  no further than one past the last sheet reached
     * @return TSheet|null
     */
    private function moveTo(int $index): mixed
    {
        if (! $this->pass instanceof Generator || ! $this->pass->valid() || $this->pass->key() > $index) {
            $this->pass = (fn (): Generator => yield from ($this->open)())();
        }

        while ($this->pass->valid() && $this->pass->key() < $index) {
            $this->pass->next();
        }

        if (! $this->pass->valid()) {
            $this->reachedEnd = true;

            return null;
        }

        $sheet = $this->pass->current();
        $this->names[$index] ??= ($this->nameOf)($sheet);

        return $sheet;
    }
}
