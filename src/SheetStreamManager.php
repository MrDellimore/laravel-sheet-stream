<?php

namespace MrDellimore\SheetStream;

use Illuminate\Contracts\Foundation\Application;
use Illuminate\Foundation\Bus\PendingDispatch;
use Illuminate\Support\Facades\Storage;
use MrDellimore\SheetStream\Concerns\FromView;
use MrDellimore\SheetStream\Concerns\ShouldQueue;
use MrDellimore\SheetStream\Concerns\UsesStagingTable;
use MrDellimore\SheetStream\Concerns\WithCalculatedFormulas;
use MrDellimore\SheetStream\Concerns\WithFormatData;
use MrDellimore\SheetStream\Concerns\WithMultipleSheets;
use MrDellimore\SheetStream\Concerns\WithReaderOptions;
use MrDellimore\SheetStream\Concerns\WithWriterOptions;
use MrDellimore\SheetStream\Engine\EngineFactory;
use MrDellimore\SheetStream\Engine\Rust\RustReader;
use MrDellimore\SheetStream\Events\AfterWriting;
use MrDellimore\SheetStream\Events\ImportFailed;
use MrDellimore\SheetStream\Exceptions\UnsupportedByEngine;
use MrDellimore\SheetStream\Exports\ExportRunner;
use MrDellimore\SheetStream\Imports\FileInspector;
use MrDellimore\SheetStream\Imports\ImportRunner;
use MrDellimore\SheetStream\Jobs\QueuedExportJob;
use MrDellimore\SheetStream\Jobs\QueuedImportJob;
use MrDellimore\SheetStream\Jobs\StagingProducerJob;
use MrDellimore\SheetStream\Support\CellNormalizer;
use MrDellimore\SheetStream\Support\CollectionRows;
use MrDellimore\SheetStream\Support\EventBus;
use MrDellimore\SheetStream\Support\RowHelper;
use MrDellimore\SheetStream\Support\TempFileResolver;
use Symfony\Component\HttpFoundation\StreamedResponse;

class SheetStreamManager
{
    public function __construct(
        protected Application $app,
    ) {}

    public function import(object $import, string $path, ?string $disk = null): ?PendingDispatch
    {
        if ($import instanceof ShouldQueue) {
            return $this->queueImport($import, $path, $disk);
        }

        $driver = (string) ($this->app['config']['sheet-stream.default_reader'] ?? 'openspout');
        $nativeOptions = $import instanceof WithReaderOptions ? $import->readerOptions() : null;
        $reader = EngineFactory::reader($driver, $this->readerOptions($import), $nativeOptions);

        // A file on a filesystem disk (e.g. s3) is streamed to a local temp file first;
        // the engines can only open real local paths.
        $localPath = TempFileResolver::localPath($path, $disk, 'sheet_stream_import_');

        try {
            $reader->open($localPath);
        } catch (\Throwable $e) {
            TempFileResolver::cleanup($localPath, $disk);

            throw $e;
        }

        $bus = EventBus::for($import);

        try {
            $runner = new ImportRunner(
                (int) ($this->app['config']['sheet-stream.batch_size'] ?? 1000),
                $this->headingFormatter(),
                collectionRows: $this->collectionRows(),
                blankCellsAsNull: $this->blankCellsAsNull(),
            );
            $runner->run($import, $reader, $bus);
        } catch (\Throwable $e) {
            $bus?->dispatch(new ImportFailed($import, $e));

            throw $e;
        } finally {
            $reader->close();
            TempFileResolver::cleanup($localPath, $disk);
        }

        return null;
    }

    /**
     * The first row of every sheet, keyed by sheet name in workbook order, read through the
     * configured reader driver without reading the rest of the file. Row 1 is the header
     * even when it is blank; a blank first row and an empty sheet both give [].
     *
     * @param  bool  $formatted  Return the headings as WithHeadingRow keys them
     *                           (sheet-stream.heading_formatter) instead of the raw cell values.
     * @return array<string, array<int, mixed>>
     */
    public function headers(string $path, ?string $disk = null, bool $formatted = false): array
    {
        return $this->inspector()->headers($path, $disk, $this->readerOptions(), $formatted);
    }

    /**
     * How many rows importing this file would hand to the import class, per sheet the
     * import processes, keyed by sheet name: the heading row is left out under
     * WithHeadingRow, and so are the rows SkipsEmptyRows drops. The entries are in the
     * order the import processes the sheets, which for a WithMultipleSheets import is the
     * order of its sheets() array, not the order of the tabs.
     *
     * @return array<string, int>
     */
    public function countRows(object $import, string $path, ?string $disk = null): array
    {
        return $this->inspector()->countRows($import, $path, $disk, $this->readerOptions($import));
    }

    public function download(object $export, string $filename): StreamedResponse
    {
        $extension = $this->extension($filename);
        $this->validateExportFormat($export, $extension);

        // Write to temp before opening the HTTP response so exceptions propagate
        // normally rather than mid-stream after headers are sent.
        $tmp = $this->runExportToTemp($export, $extension);

        return new StreamedResponse(function () use ($tmp): void {
            try {
                $handle = fopen($tmp, 'rb');

                if ($handle === false) {
                    return;
                }

                while (! feof($handle)) {
                    echo fread($handle, 65536);
                    flush();
                }

                fclose($handle);
            } finally {
                @unlink($tmp);
            }
        }, 200, [
            'Content-Type' => $this->mimeType($extension),
            'Content-Disposition' => 'attachment; filename="'.$filename.'"',
            'Content-Length' => (string) (filesize($tmp) ?: 0),
        ]);
    }

    public function store(object $export, string $path, ?string $disk = null): bool|PendingDispatch
    {
        if ($export instanceof ShouldQueue) {
            return $this->queueExport($export, $path, $disk);
        }

        $extension = $this->extension($path);
        $this->validateExportFormat($export, $extension);

        $tmp = $this->runExportToTemp($export, $extension);

        try {
            $disk ??= (string) ($this->app['config']['filesystems.default'] ?? 'local');
            $handle = fopen($tmp, 'rb');

            if ($handle === false) {
                throw new \RuntimeException("Failed to open temp export file for reading: {$tmp}");
            }

            try {
                $result = Storage::disk($disk)->writeStream($path, $handle);
            } finally {
                if (is_resource($handle)) {
                    fclose($handle);
                }
            }

            return (bool) $result;
        } finally {
            @unlink($tmp);
        }
    }

    public function queueImport(object $import, string $path, ?string $disk = null): PendingDispatch
    {
        if ($import instanceof UsesStagingTable) {
            return new PendingDispatch(new StagingProducerJob(
                import: $import,
                filePath: $path,
                disk: $disk,
                readerOptions: $this->readerOptions($import),
                chunkSize: (int) ($this->app['config']['sheet-stream.chunk_size'] ?? 1000),
                insertBatchSize: (int) ($this->app['config']['sheet-stream.staging.insert_batch_size'] ?? 500),
                headingFormatter: $this->headingFormatter(),
                collectionRows: $this->collectionRows(),
                blankCellsAsNull: $this->blankCellsAsNull(),
            ));
        }

        return new PendingDispatch(new QueuedImportJob(
            import: $import,
            filePath: $path,
            disk: $disk,
            readerOptions: $this->readerOptions($import),
            batchSize: (int) ($this->app['config']['sheet-stream.batch_size'] ?? 1000),
            headingFormatter: $this->headingFormatter(),
            collectionRows: $this->collectionRows(),
            blankCellsAsNull: $this->blankCellsAsNull(),
        ));
    }

    public function queueExport(object $export, string $path, ?string $disk = null): PendingDispatch
    {
        $extension = $this->extension($path);
        $this->validateExportFormat($export, $extension);

        return new PendingDispatch(new QueuedExportJob(
            export: $export,
            storagePath: $path,
            disk: $disk,
            extension: $extension,
            chunkSize: (int) ($this->app['config']['sheet-stream.chunk_size'] ?? 1000),
        ));
    }

    /**
     * Auto-select the phpspreadsheet driver when any sheet uses FromView.
     */
    private function resolveWriterDriver(object $export): string
    {
        $configured = (string) ($this->app['config']['sheet-stream.default_writer'] ?? 'openspout');

        if ($this->requiresPhpSpreadsheet($export)) {
            return 'phpspreadsheet';
        }

        return $configured;
    }

    private function requiresPhpSpreadsheet(object $export): bool
    {
        if ($export instanceof FromView) {
            return true;
        }

        if ($export instanceof WithMultipleSheets) {
            foreach ($export->sheets() as $sheet) {
                if ($sheet instanceof FromView) {
                    return true;
                }
            }
        }

        return false;
    }

    private function extension(string $filename): string
    {
        return strtolower(pathinfo($filename, PATHINFO_EXTENSION) ?: 'xlsx');
    }

    private function runExportToTemp(object $export, string $extension): string
    {
        $driver = $this->resolveWriterDriver($export);
        $nativeOptions = $export instanceof WithWriterOptions ? $export->writerOptions() : null;
        $writer = EngineFactory::writer($driver, $extension, $this->writerOptions(), $nativeOptions);
        $tmp = tempnam($this->tempPath(), 'sheet_stream_');
        $writer->openToFile($tmp);

        try {
            $runner = new ExportRunner((int) ($this->app['config']['sheet-stream.chunk_size'] ?? 1000));
            $runner->run($export, $writer);
            $writer->close();
        } catch (\Throwable $e) {
            $writer->close();
            @unlink($tmp);

            throw $e;
        }

        try {
            EventBus::for($export)?->dispatch(new AfterWriting($export, $tmp));
        } catch (\Throwable $e) {
            @unlink($tmp);

            throw $e;
        }

        return $tmp;
    }

    private function readerOptions(?object $import = null): array
    {
        return [
            'dates' => [
                'import_as' => (string) ($this->app['config']['sheet-stream.dates.import_as'] ?? CellNormalizer::DATES_AS_SERIAL),
                'timezone' => $this->app['config']['sheet-stream.dates.timezone'] ?? null,
            ],
            'calculateFormulas' => $import instanceof WithCalculatedFormulas,
            'formatData' => $import instanceof WithFormatData,
            'formulasWithoutCachedValue' => RustReader::assertValidFormulaCacheMode(
                (string) ($this->app['config']['sheet-stream.formulas_without_cached_value'] ?? RustReader::FORMULA_CACHE_NULL)
            ),
        ];
    }

    private function inspector(): FileInspector
    {
        return new FileInspector(
            (string) ($this->app['config']['sheet-stream.default_reader'] ?? 'openspout'),
            $this->headingFormatter(),
        );
    }

    private function writerOptions(): array
    {
        return [
            'dates' => [
                'format' => (string) ($this->app['config']['sheet-stream.dates.format'] ?? 'yyyy-mm-dd'),
                'datetime_format' => (string) ($this->app['config']['sheet-stream.dates.datetime_format'] ?? 'yyyy-mm-dd hh:mm:ss'),
            ],
        ];
    }

    private function validateExportFormat(object $export, string $extension): void
    {
        if ($export instanceof WithMultipleSheets && in_array($extension, ['csv', 'tsv'], true)) {
            throw new UnsupportedByEngine(
                'The CSV/TSV format does not support multiple sheets. Use .xlsx or .ods instead.'
            );
        }
    }

    private function headingFormatter(): string
    {
        return (string) ($this->app['config']['sheet-stream.heading_formatter'] ?? 'slug');
    }

    /** What each row handed to ToCollection::collection() is: 'collection' or 'array'. */
    private function collectionRows(): string
    {
        return CollectionRows::assertValid(
            (string) ($this->app['config']['sheet-stream.collection_rows'] ?? CollectionRows::AS_COLLECTION)
        );
    }

    private function blankCellsAsNull(): bool
    {
        return RowHelper::blankCellsAsNull($this->app['config']['sheet-stream.blank_cells'] ?? null);
    }

    private function tempPath(): string
    {
        return (string) ($this->app['config']['sheet-stream.temp_path'] ?? sys_get_temp_dir());
    }

    private function mimeType(string $extension): string
    {
        return match ($extension) {
            'xlsx' => 'application/vnd.openxmlformats-officedocument.spreadsheetml.sheet',
            'ods' => 'application/vnd.oasis.opendocument.spreadsheet',
            'csv', 'tsv' => 'text/csv',
            default => 'application/octet-stream',
        };
    }
}
