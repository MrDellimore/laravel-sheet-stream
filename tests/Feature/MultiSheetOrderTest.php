<?php

declare(strict_types=1);

/**
 * A WithMultipleSheets import processes its sheets in the order of its sheets() array,
 * whatever order the tabs are in. The reference workbook's tabs are Claims, Notes,
 * Summary; the reference mapping is Summary then Claims, with Notes unmapped in between.
 *
 * Must hold on every reader driver, for the files the rust driver hands to OpenSpout
 * (.ods, a forced 1904 date system), and on every execution path.
 */

use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Bus;
use Illuminate\Support\Facades\File;
use Illuminate\Support\Facades\Schema;
use MrDellimore\SheetStream\Engine\Rust\RustReader;
use MrDellimore\SheetStream\Facades\SheetStream;
use MrDellimore\SheetStream\Imports\ImportRunner;
use MrDellimore\SheetStream\Jobs\QueuedImportJob;
use MrDellimore\SheetStream\Jobs\QueuedSheetImportJob;
use MrDellimore\SheetStream\Jobs\StagingChunkProcessorJob;
use MrDellimore\SheetStream\Jobs\StagingProducerJob;
use MrDellimore\SheetStream\Staging\FileStagingStore;
use MrDellimore\SheetStream\Staging\StagingStore;
use MrDellimore\SheetStream\Support\CsvConverter;
use MrDellimore\SheetStream\Support\SheetResolver;
use MrDellimore\SheetStream\Tests\Fixtures\ReaderDrivers;
use MrDellimore\SheetStream\Tests\Fixtures\SheetOrder\ChunkedOrderedImport;
use MrDellimore\SheetStream\Tests\Fixtures\SheetOrder\CountingReader;
use MrDellimore\SheetStream\Tests\Fixtures\SheetOrder\OrderedCollectionSheet;
use MrDellimore\SheetStream\Tests\Fixtures\SheetOrder\OrderedImport;
use MrDellimore\SheetStream\Tests\Fixtures\SheetOrder\OrderedModelSheet;
use MrDellimore\SheetStream\Tests\Fixtures\SheetOrder\ParallelOrderedImport;
use MrDellimore\SheetStream\Tests\Fixtures\SheetOrder\PreConvertedOrderedImport;
use MrDellimore\SheetStream\Tests\Fixtures\SheetOrder\SheetOrderLog;
use MrDellimore\SheetStream\Tests\Fixtures\SimpleArrayImport;
use MrDellimore\SheetStream\Tests\Fixtures\StubModel;
use OpenSpout\Common\Entity\Row;
use OpenSpout\Reader\XLSX\Options as XlsxOptions;
use OpenSpout\Writer\ODS\Writer as OdsWriter;
use OpenSpout\Writer\XLSX\Writer as XlsxWriter;

uses(RefreshDatabase::class);

// The drivers that read .ods: OpenSpout itself, and the rust driver by handing the file to it.
dataset('ods drivers', ['openspout', 'rust']);

beforeEach(function () {
    SheetOrderLog::reset();
    $this->orderFiles = [];

    Schema::create('stubs', function ($table) {
        $table->id();
        $table->string('name');
        $table->string('email');
    });

    $this->stagingPath = sys_get_temp_dir().'/sheet_stream_order_'.uniqid();
    app()->singleton(StagingStore::class, fn () => new FileStagingStore($this->stagingPath));
});

afterEach(function () {
    array_map(unlink(...), array_filter($this->orderFiles, file_exists(...)));
    File::deleteDirectory($this->stagingPath);
});

/** Tabs in this order: Claims (3 rows), Notes (1 row), Summary (2 rows). */
function orderSheets(): array
{
    return [
        'Claims' => ['C1', 'C2', 'C3'],
        'Notes' => ['N1'],
        'Summary' => ['S1', 'S2'],
    ];
}

/**
 * Write a workbook with a name/email heading row and one row per name on each sheet.
 *
 * @param  array<string, list<string>>|null  $sheets  names per sheet, keyed by sheet name in tab order
 */
function orderWorkbook(?array $sheets = null, string $extension = 'xlsx'): string
{
    $path = sys_get_temp_dir().'/'.uniqid('sheet_order_', true).'.'.$extension;
    test()->orderFiles = [...test()->orderFiles, $path];

    $writer = $extension === 'ods' ? new OdsWriter : new XlsxWriter;
    $writer->openToFile($path);
    $first = true;

    foreach ($sheets ?? orderSheets() as $sheetName => $names) {
        $sheet = $first ? $writer->getCurrentSheet() : $writer->addNewSheetAndMakeItCurrent();
        $sheet->setName((string) $sheetName);
        $first = false;

        $writer->addRow(Row::fromValues(['name', 'email']));

        foreach ($names as $name) {
            $writer->addRow(Row::fromValues([$name, strtolower($name).'@example.com']));
        }
    }

    $writer->close();

    return $path;
}

/** The reference mapping: the last tab first (ToCollection), then the first tab (ToModel). */
function reversedMapping(): array
{
    return [
        'Summary' => new OrderedCollectionSheet('summary'),
        'Claims' => new OrderedModelSheet('claims'),
    ];
}

/** Only what was delivered to the sheet imports, e.g. ['summary:S1,S2', 'claims:C1']. */
function deliveries(): array
{
    return array_values(array_map(
        fn (string $entry): string => substr($entry, strpos($entry, ':') + 1),
        array_filter(SheetOrderLog::$entries, fn (string $entry): bool => str_starts_with($entry, 'rows:') || str_starts_with($entry, 'model:')),
    ));
}

/** Only the sheet events, e.g. ['BeforeSheet:2:Summary', 'AfterChunk:2#0', 'AfterSheet:2:Summary']. */
function sheetEvents(): array
{
    return array_values(array_filter(
        SheetOrderLog::$entries,
        fn (string $entry): bool => preg_match('/^(BeforeSheet|AfterChunk|AfterSheet):/', $entry) === 1,
    ));
}

// ---------------------------------------------------------------------------------------------
// The synchronous import
// ---------------------------------------------------------------------------------------------

it('processes sheets in mapping order, with events in that order carrying the workbook index', function (string $driver) {
    ReaderDrivers::import($driver, new OrderedImport(reversedMapping()), orderWorkbook());

    // Without WithChunkReading a sheet is handed over whole at its end, after AfterChunk.
    expect(SheetOrderLog::$entries)->toBe([
        'BeforeImport',
        'BeforeSheet:2:Summary',
        'AfterChunk:2#0',
        'rows:summary:S1,S2',
        'AfterSheet:2:Summary',
        'BeforeSheet:0:Claims',
        'model:claims:C1',
        'model:claims:C2',
        'model:claims:C3',
        'AfterChunk:0#0',
        'AfterSheet:0:Claims',
        'AfterImport',
    ])->and(StubModel::pluck('name')->all())->toBe(['C1', 'C2', 'C3']);
})->with(ReaderDrivers::ALL);

it('processes sheets in mapping order when the parent reads in chunks', function (string $driver) {
    ReaderDrivers::import($driver, new ChunkedOrderedImport(reversedMapping()), orderWorkbook());

    expect(SheetOrderLog::$entries)->toBe([
        'BeforeImport',
        'BeforeSheet:2:Summary',
        'rows:summary:S1,S2',
        'AfterChunk:2#0',
        'AfterSheet:2:Summary',
        'BeforeSheet:0:Claims',
        'model:claims:C1',
        'model:claims:C2',
        'AfterChunk:0#0',
        'model:claims:C3',
        'AfterChunk:0#1',
        'AfterSheet:0:Claims',
        'AfterImport',
    ])->and(StubModel::pluck('name')->all())->toBe(['C1', 'C2', 'C3']);
})->with(ReaderDrivers::ALL);

it('follows an index-keyed mapping', function (string $driver) {
    $import = new OrderedImport([
        2 => new OrderedCollectionSheet('summary'),
        0 => new OrderedModelSheet('claims'),
    ]);

    ReaderDrivers::import($driver, $import, orderWorkbook());

    expect(deliveries())->toBe(['summary:S1,S2', 'claims:C1', 'claims:C2', 'claims:C3'])
        ->and(sheetEvents())->toBe([
            'BeforeSheet:2:Summary', 'AfterChunk:2#0', 'AfterSheet:2:Summary',
            'BeforeSheet:0:Claims', 'AfterChunk:0#0', 'AfterSheet:0:Claims',
        ]);
})->with(ReaderDrivers::ALL);

it('follows a mapping that mixes names and indexes', function (string $driver) {
    $import = new OrderedImport([
        'Summary' => new OrderedCollectionSheet('summary'),
        1 => new OrderedCollectionSheet('notes'),
        'Claims' => new OrderedCollectionSheet('claims'),
    ]);

    ReaderDrivers::import($driver, $import, orderWorkbook());

    expect(deliveries())->toBe(['summary:S1,S2', 'notes:N1', 'claims:C1,C2,C3'])
        ->and(sheetEvents())->toBe([
            'BeforeSheet:2:Summary', 'AfterChunk:2#0', 'AfterSheet:2:Summary',
            'BeforeSheet:1:Notes', 'AfterChunk:1#0', 'AfterSheet:1:Notes',
            'BeforeSheet:0:Claims', 'AfterChunk:0#0', 'AfterSheet:0:Claims',
        ]);
})->with(ReaderDrivers::ALL);

it('skips a mapped sheet the workbook does not have, wherever it sits in the mapping', function (string $driver, array $keys) {
    $sheets = [
        'Missing' => new OrderedCollectionSheet('missing'),
        7 => new OrderedCollectionSheet('missing index'),
        'Summary' => new OrderedCollectionSheet('summary'),
        'Claims' => new OrderedModelSheet('claims'),
    ];

    $import = new OrderedImport(array_combine($keys, array_map(fn (int|string $key): object => $sheets[$key], $keys)));

    ReaderDrivers::import($driver, $import, orderWorkbook());

    expect(deliveries())->toBe(['summary:S1,S2', 'claims:C1', 'claims:C2', 'claims:C3'])
        ->and(sheetEvents())->toBe([
            'BeforeSheet:2:Summary', 'AfterChunk:2#0', 'AfterSheet:2:Summary',
            'BeforeSheet:0:Claims', 'AfterChunk:0#0', 'AfterSheet:0:Claims',
        ]);
})->with(ReaderDrivers::ALL)->with([
    'missing first' => [['Missing', 7, 'Summary', 'Claims']],
    'missing in between' => [['Summary', 'Missing', 7, 'Claims']],
    'missing last' => [['Summary', 'Claims', 7, 'Missing']],
]);

it('processes a sheet once when both its index and its name are mapped: the index entry handles it, in its place', function (string $driver, array $keys, array $expected) {
    $sheets = [
        'Claims' => new OrderedCollectionSheet('claims by name'),
        'Summary' => new OrderedCollectionSheet('summary'),
        0 => new OrderedCollectionSheet('claims by index'),
    ];

    $import = new OrderedImport(array_combine($keys, array_map(fn (int|string $key): object => $sheets[$key], $keys)));

    ReaderDrivers::import($driver, $import, orderWorkbook());

    expect(deliveries())->toBe($expected);
})->with(ReaderDrivers::ALL)->with([
    'name entry first' => [['Claims', 'Summary', 0], ['summary:S1,S2', 'claims by index:C1,C2,C3']],
    'index entry first' => [[0, 'Summary', 'Claims'], ['claims by index:C1,C2,C3', 'summary:S1,S2']],
]);

it('calls sheets() once per run', function (string $driver) {
    $import = new OrderedImport(reversedMapping());
    ReaderDrivers::import($driver, $import, orderWorkbook());

    ReaderDrivers::configure($driver);
    $counted = new OrderedImport(reversedMapping());
    SheetStream::countRows($counted, orderWorkbook());

    expect($import->sheetsCalls)->toBe(1)
        ->and($counted->sheetsCalls)->toBe(1);
})->with(ReaderDrivers::ALL);

it('behaves as before when the tabs are already in mapping order', function (string $driver, array $mapping) {
    $reader = new CountingReader(ReaderDrivers::open($driver, orderWorkbook()));

    try {
        (new ImportRunner)->run(new OrderedImport($mapping), $reader);
    } finally {
        $reader->close();
    }

    expect(SheetOrderLog::$entries)->toBe([
        'BeforeImport',
        'BeforeSheet:0:Claims',
        'model:claims:C1',
        'model:claims:C2',
        'model:claims:C3',
        'AfterChunk:0#0',
        'AfterSheet:0:Claims',
        'BeforeSheet:2:Summary',
        'AfterChunk:2#0',
        'rows:summary:S1,S2',
        'AfterSheet:2:Summary',
        'AfterImport',
    ])
        // One pass over the workbook, as before: nothing is re-opened or read twice.
        ->and($reader->passes)->toBe(1);
})->with(ReaderDrivers::ALL)->with([
    'by name' => [fn () => ['Claims' => new OrderedModelSheet('claims'), 'Summary' => new OrderedCollectionSheet('summary')]],
    'by index' => [fn () => [0 => new OrderedModelSheet('claims'), 2 => new OrderedCollectionSheet('summary')]],
]);

it('still imports only the first sheet without WithMultipleSheets', function (string $driver) {
    $import = ReaderDrivers::import($driver, new SimpleArrayImport, orderWorkbook());

    expect(array_column($import->result, 'name'))->toBe(['C1', 'C2', 'C3']);
})->with(ReaderDrivers::ALL);

// ---------------------------------------------------------------------------------------------
// Files the streaming drivers cannot open sheet by sheet
// ---------------------------------------------------------------------------------------------

it('reads an .ods workbook in mapping order, going back to an earlier sheet and forward again', function (string $driver) {
    // .ods is one XML stream: reaching Summary means reading past Claims and Notes, and
    // going back to Claims means starting the stream again.
    $import = new OrderedImport([
        'Summary' => new OrderedCollectionSheet('summary'),
        'Claims' => new OrderedModelSheet('claims'),
        'Notes' => new OrderedCollectionSheet('notes'),
    ]);

    ReaderDrivers::import($driver, $import, orderWorkbook(extension: 'ods'));

    expect(deliveries())->toBe(['summary:S1,S2', 'claims:C1', 'claims:C2', 'claims:C3', 'notes:N1'])
        ->and(sheetEvents())->toBe([
            'BeforeSheet:2:Summary', 'AfterChunk:2#0', 'AfterSheet:2:Summary',
            'BeforeSheet:0:Claims', 'AfterChunk:0#0', 'AfterSheet:0:Claims',
            'BeforeSheet:1:Notes', 'AfterChunk:1#0', 'AfterSheet:1:Notes',
        ]);
})->with('ods drivers');

it('counts an .ods workbook in mapping order', function (string $driver) {
    ReaderDrivers::configure($driver);

    expect(SheetStream::countRows(new OrderedImport(reversedMapping()), orderWorkbook(extension: 'ods')))
        ->toBe(['Summary' => 2, 'Claims' => 3]);
})->with('ods drivers');

it('reads in mapping order when the rust driver hands an xlsx to OpenSpout', function () {
    $options = new XlsxOptions(SHOULD_USE_1904_DATES: true);
    $reader = ReaderDrivers::open('rust', orderWorkbook(), $options);

    try {
        expect($reader)->toBeInstanceOf(RustReader::class)
            ->and($reader->usesFallback())->toBeTrue();

        (new ImportRunner)->run(new OrderedImport(reversedMapping()), $reader);
    } finally {
        $reader->close();
    }

    expect(deliveries())->toBe(['summary:S1,S2', 'claims:C1', 'claims:C2', 'claims:C3']);
});

// ---------------------------------------------------------------------------------------------
// countRows() and headers()
// ---------------------------------------------------------------------------------------------

it('returns countRows() entries in mapping order', function (string $driver, array $mapping) {
    ReaderDrivers::configure($driver);

    $counts = SheetStream::countRows(new OrderedImport($mapping), orderWorkbook());

    expect($counts)->toBe(['Summary' => 2, 'Claims' => 3])
        ->and(array_keys($counts))->toBe(['Summary', 'Claims']);
})->with(ReaderDrivers::ALL)->with([
    // Not reversedMapping(...): Pest binds dataset closures, which a function's callable refuses.
    'by name' => [fn () => [...reversedMapping()]],
    'by index' => [fn () => [2 => new OrderedCollectionSheet('summary'), 0 => new OrderedModelSheet('claims')]],
    'with a missing sheet' => [fn () => ['Missing' => new OrderedCollectionSheet('missing'), ...reversedMapping()]],
]);

it('keeps headers() in workbook order', function (string $driver) {
    ReaderDrivers::configure($driver);

    expect(array_keys(SheetStream::headers(orderWorkbook())))->toBe(['Claims', 'Notes', 'Summary']);
})->with(ReaderDrivers::ALL);

// ---------------------------------------------------------------------------------------------
// Queued paths
// ---------------------------------------------------------------------------------------------

it('processes sheets in mapping order in a queued import', function (string $driver) {
    ReaderDrivers::configure($driver);

    new QueuedImportJob(import: new OrderedImport(reversedMapping()), filePath: orderWorkbook())->handle();

    expect(SheetOrderLog::$entries)->toBe([
        'BeforeImport',
        'BeforeSheet:2:Summary',
        'AfterChunk:2#0',
        'rows:summary:S1,S2',
        'AfterSheet:2:Summary',
        'BeforeSheet:0:Claims',
        'model:claims:C1',
        'model:claims:C2',
        'model:claims:C3',
        'AfterChunk:0#0',
        'AfterSheet:0:Claims',
        'AfterImport',
    ]);
})->with(ReaderDrivers::ALL);

it('dispatches the per-sheet jobs of a parallel import in mapping order', function (string $driver) {
    ReaderDrivers::configure($driver);
    Bus::fake([QueuedSheetImportJob::class]);

    $import = new ParallelOrderedImport(reversedMapping());
    new QueuedImportJob(import: $import, filePath: orderWorkbook())->handle();

    $jobs = Bus::dispatched(QueuedSheetImportJob::class)->values();

    expect($jobs->map(fn (QueuedSheetImportJob $job): int => $job->sheetIndex)->all())->toBe([2, 0])
        ->and($jobs->map(fn (QueuedSheetImportJob $job): string => $job->sheetImport->label)->all())->toBe(['summary', 'claims'])
        ->and($import->sheetsCalls)->toBe(1);

    // Each job reads the sheet at its workbook index, so run in dispatch order they
    // process the sheets in mapping order.
    $jobs->each(fn (QueuedSheetImportJob $job) => $job->handle());

    expect(SheetOrderLog::$entries)->toBe([
        'BeforeSheet:2:Summary',
        'AfterChunk:2#0',
        'rows:summary:S1,S2',
        'AfterSheet:2:Summary',
        'BeforeSheet:0:Claims',
        'model:claims:C1',
        'model:claims:C2',
        'model:claims:C3',
        'AfterChunk:0#0',
        'AfterSheet:0:Claims',
    ]);
})->with(ReaderDrivers::ALL);

it('stages sheets and dispatches their chunk jobs in mapping order', function (string $driver) {
    ReaderDrivers::configure($driver);
    Bus::fake([StagingChunkProcessorJob::class]);

    $import = new OrderedImport(reversedMapping());
    new StagingProducerJob(import: $import, filePath: orderWorkbook(), chunkSize: 2, insertBatchSize: 100)->handle();

    // The producer stages one sheet after the other; chunk jobs have not run yet.
    expect(SheetOrderLog::$entries)->toBe([
        'BeforeImport',
        'BeforeSheet:2:Summary',
        'AfterSheet:2:Summary',
        'BeforeSheet:0:Claims',
        'AfterSheet:0:Claims',
        'AfterImport',
    ])->and($import->sheetsCalls)->toBe(1);

    $jobs = Bus::dispatched(StagingChunkProcessorJob::class)->values();

    expect($jobs->map(fn (StagingChunkProcessorJob $job): string => "{$job->sheetIndex}#{$job->chunkNumber}")->all())
        ->toBe(['2#0', '0#0', '0#1']);

    SheetOrderLog::reset();
    $jobs->each(fn (StagingChunkProcessorJob $job) => $job->handle());

    expect(SheetOrderLog::$entries)->toBe([
        'rows:summary:S1,S2',
        'AfterChunk:2#0',
        'model:claims:C1',
        'model:claims:C2',
        'AfterChunk:0#0',
        'model:claims:C3',
        'AfterChunk:0#1',
    ]);
})->with(ReaderDrivers::ALL);

it('stages a pre-converted workbook in mapping order', function () {
    if (! CsvConverter::fromConfig()->isAvailable()) {
        $this->markTestSkipped('No CSV converter binary (ssconvert or xlsx2csv) found on this system.');
    }

    Bus::fake([StagingChunkProcessorJob::class]);

    new StagingProducerJob(import: new PreConvertedOrderedImport(reversedMapping()), filePath: orderWorkbook(), chunkSize: 2, insertBatchSize: 100)->handle();

    expect(SheetOrderLog::$entries)->toBe([
        'BeforeImport',
        'BeforeSheet:2:Summary',
        'AfterSheet:2:Summary',
        'BeforeSheet:0:Claims',
        'AfterSheet:0:Claims',
        'AfterImport',
    ]);

    $jobs = Bus::dispatched(StagingChunkProcessorJob::class)->values();

    expect($jobs->map(fn (StagingChunkProcessorJob $job): string => "{$job->sheetIndex}#{$job->chunkNumber}")->all())
        ->toBe(['2#0', '0#0', '0#1']);

    $jobs->each(fn (StagingChunkProcessorJob $job) => $job->handle());

    // Each sheet's rows came from that sheet's own CSV.
    expect(deliveries())->toBe(['summary:S1,S2', 'claims:C1', 'claims:C2', 'claims:C3']);
});

// ---------------------------------------------------------------------------------------------
// The ordering itself, from sheet names alone (what the CSV pre-conversion path uses)
// ---------------------------------------------------------------------------------------------

/** @return list<string> "index:name:label" per processed sheet */
function orderOfNames(array $sheetNames, array $mapping): array
{
    $order = [];

    foreach (SheetResolver::namesInImportOrder(new OrderedImport($mapping), $sheetNames) as $index => [$name, $sheetImport]) {
        $order[] = "{$index}:{$name}:{$sheetImport->label}";
    }

    return $order;
}

it('orders sheet names by the mapping', function () {
    $names = ['Claims', 'Notes', 'Summary'];
    $sheet = fn (string $label) => new OrderedCollectionSheet($label);

    expect(orderOfNames($names, ['Summary' => $sheet('a'), 'Claims' => $sheet('b')]))->toBe(['2:Summary:a', '0:Claims:b'])
        ->and(orderOfNames($names, [2 => $sheet('a'), 'Missing' => $sheet('x'), 0 => $sheet('b')]))->toBe(['2:Summary:a', '0:Claims:b'])
        ->and(orderOfNames($names, ['Notes' => $sheet('a'), 1 => $sheet('b')]))->toBe(['1:Notes:b'])
        ->and(orderOfNames($names, [-1 => $sheet('x'), 3 => $sheet('y')]))->toBe([])
        ->and(orderOfNames([], ['Summary' => $sheet('a')]))->toBe([]);
});

it('matches a numeric sheet name, which PHP turns into an integer key, when there is no sheet at that index', function () {
    $sheet = fn (string $label) => new OrderedCollectionSheet($label);

    // No sheet 2024 or 2023, so the keys are names. Index 1 exists, so 1 is an index.
    expect(orderOfNames(['2023', '2024'], ['2024' => $sheet('a'), '2023' => $sheet('b')]))->toBe(['1:2024:a', '0:2023:b'])
        ->and(orderOfNames(['1', 'Other'], [1 => $sheet('a')]))->toBe(['1:Other:a']);
});

it('gives only the first sheet without WithMultipleSheets', function () {
    $import = new SimpleArrayImport;

    expect(iterator_to_array(SheetResolver::namesInImportOrder($import, ['Claims', 'Summary'])))->toBe([0 => ['Claims', $import]])
        ->and(iterator_to_array(SheetResolver::namesInImportOrder($import, [])))->toBe([]);
});
