<?php

namespace MrDellimore\SheetStream\Support;

use Closure;
use Generator;
use MrDellimore\SheetStream\Concerns\WithMultipleSheets;
use MrDellimore\SheetStream\Engine\Contracts\Reader;
use MrDellimore\SheetStream\Engine\Contracts\SheetReader;

/**
 * Decides which sheets of a workbook an import processes, in what order, and which import
 * object handles each.
 *
 * Without WithMultipleSheets that is the first sheet only. With it, the sheets follow the
 * order of the import's sheets() array (as in Laravel Excel), not the order of the tabs:
 *  - an integer key is a zero-based sheet index, a string key is a sheet name;
 *  - a key the workbook has no sheet for is skipped, and so is a sheet no key refers to;
 *  - a sheet is processed once. When both its index and its name are keys, the index entry
 *    handles it, at the index entry's position, and the name entry is ignored.
 */
final class SheetResolver
{
    /**
     * The sheets to process, in processing order.
     *
     * @param  array<int|string, object>|null  $sheets  the import's sheets(), when the caller has already called it
     * @return Generator<int, array{SheetReader, object}> the sheet's index in the workbook => [its reader, the import that handles it]
     */
    public static function inImportOrder(object $import, Reader $reader, ?array $sheets = null): Generator
    {
        return self::order($import, $sheets, $reader->sheets(...), fn (SheetReader $sheet): string => $sheet->name());
    }

    /**
     * The same order, for a workbook known only by its sheet names.
     *
     * @param  list<string>  $sheetNames  in workbook order
     * @param  array<int|string, object>|null  $sheets  the import's sheets(), when the caller has already called it
     * @return Generator<int, array{string, object}> the sheet's index in the workbook => [its name, the import that handles it]
     */
    public static function namesInImportOrder(object $import, array $sheetNames, ?array $sheets = null): Generator
    {
        return self::order($import, $sheets, fn (): array => $sheetNames, fn (string $name): string => $name);
    }

    /**
     * The import that handles one sheet, or null when the sheet is not imported.
     *
     * @deprecated 1.4.0 It answers for one sheet and so cannot give the processing order. Use inImportOrder().
     */
    public static function resolve(object $import, int $sheetIndex, string $sheetName, ?array $cachedSheets = null): ?object
    {
        if ($import instanceof WithMultipleSheets) {
            $sheets = $cachedSheets ?? $import->sheets();

            return $sheets[$sheetIndex] ?? $sheets[$sheetName] ?? null;
        }

        return $sheetIndex === 0 ? $import : null;
    }

    /**
     * @template TSheet
     *
     * @param  array<int|string, object>|null  $sheets
     * @param  Closure(): iterable<int, TSheet>  $open  a new pass over the workbook's sheets, in tab order
     * @param  Closure(TSheet): string  $nameOf
     * @return Generator<int, array{TSheet, object}>
     */
    private static function order(object $import, ?array $sheets, Closure $open, Closure $nameOf): Generator
    {
        $cursor = new SheetCursor($open, $nameOf);

        if (! $import instanceof WithMultipleSheets) {
            $first = $cursor->sheet(0);

            if ($first !== null) {
                yield 0 => [$first, $import];
            }

            return;
        }

        $sheets ??= $import->sheets();
        $processed = [];

        foreach ($sheets as $key => $subImport) {
            $index = $cursor->indexOf($key);

            if ($index === null || isset($processed[$index])) {
                continue;
            }

            // Found by name, but its index is a key too: that entry handles the sheet.
            if ($key !== $index && array_key_exists($index, $sheets)) {
                continue;
            }

            $processed[$index] = true;

            yield $index => [$cursor->sheet($index), $subImport];
        }
    }
}
