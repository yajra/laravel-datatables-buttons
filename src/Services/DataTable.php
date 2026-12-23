<?php

namespace Yajra\DataTables\Services;

use BackedEnum;
use Barryvdh\Snappy\PdfWrapper;
use Closure;
use Illuminate\Contracts\Support\Renderable;
use Illuminate\Contracts\View\View;
use Illuminate\Database\Eloquent\Builder as EloquentBuilder;
use Illuminate\Database\Eloquent\Relations\Relation as EloquentRelation;
use Illuminate\Database\Query\Builder as QueryBuilder;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Resources\Json\AnonymousResourceCollection;
use Illuminate\Http\Response;
use Illuminate\Support\Arr;
use Illuminate\Support\Collection;
use Illuminate\Support\LazyCollection;
use Illuminate\Support\Traits\Macroable;
use Maatwebsite\Excel\ExcelServiceProvider;
use ReflectionMethod;
use stdClass;
use Symfony\Component\HttpFoundation\BinaryFileResponse;
use Symfony\Component\HttpFoundation\StreamedResponse;
use Yajra\DataTables\Contracts\DataTableButtons;
use Yajra\DataTables\Contracts\DataTableScope;
use Yajra\DataTables\DataTableAbstract;
use Yajra\DataTables\Exceptions\Exception;
use Yajra\DataTables\Exports\OpenSpoutStreamExporter;
use Yajra\DataTables\Html\Builder;
use Yajra\DataTables\Html\Column;
use Yajra\DataTables\Html\HasColumnCallbacks;
use Yajra\DataTables\QueryDataTable;
use Yajra\DataTables\Transformers\DataArrayTransformer;
use Yajra\DataTables\Utilities\Request;

abstract class DataTable implements DataTableButtons
{
    use Macroable;

    /**
     * DataTables print preview view.
     *
     * @phpstan-var view-string
     */
    protected string $printPreview = 'datatables::print';

    /**
     * Name of the dataTable variable.
     */
    protected string $dataTableVariable = 'dataTable';

    /**
     * List of columns to be excluded from export.
     */
    protected array $excludeFromExport = [];

    /**
     * List of columns to be excluded from printing.
     */
    protected array $excludeFromPrint = [];

    /**
     * List of columns to be exported.
     */
    protected string|array $exportColumns = '*';

    /**
     * List of columns to be printed.
     */
    protected string|array $printColumns = '*';

    /**
     * Query scopes.
     *
     * @var DataTableScope[]
     */
    protected array $scopes = [];

    /**
     * Html builder.
     */
    protected ?Builder $htmlBuilder = null;

    private ?Builder $activeBuilder = null;

    private bool $resolvingHtml = false;

    /**
     * Html builder extension callback.
     *
     * @var callable|null
     */
    protected $htmlCallback;

    /**
     * Export filename.
     */
    protected string $filename = '';

    /**
     * Custom attributes set on the class.
     */
    protected array $attributes = [];

    /**
     * Callback before sending the response.
     *
     * @var callable|null
     */
    protected $beforeCallback;

    /**
     * Callback after processing the response.
     *
     * @var callable|null
     */
    protected $responseCallback;

    /**
     * Available button actions. When calling an action, the value will be used
     * as the function name (so it should be available)
     * If you want to add or disable an action, overload and modify this property.
     */
    protected array $actions = ['print', 'csv', 'excel', 'pdf'];

    protected ?Request $request = null;

    /**
     * Flag to use OpenSpout streaming writers for Excel/CSV export.
     */
    protected bool $fastExcel = false;

    /**
     * Flag to enable/disable export column mapping callback.
     * Note: Disabling this flag can improve your export time.
     * Enabled by default to emulate the same output as laravel-excel.
     */
    protected bool $fastExcelCallback = true;

    /**
     * Export class handler.
     *
     * @var class-string
     */
    protected string $exportClass = DataTablesExportHandler::class;

    /**
     * CSV export typewriter.
     */
    protected string $csvWriter = 'Csv';

    /**
     * Excel export typewriter.
     */
    protected string $excelWriter = 'Xlsx';

    /**
     * PDF export typewriter.
     */
    protected string $pdfWriter = 'Dompdf';

    /**
     * @phpstan-var view-string|null
     */
    protected ?string $view = null;

    public function __construct()
    {
        /** @var Request $request */
        $request = app('datatables.request');

        /** @var Builder $builder */
        $builder = app('datatables.html');

        $this->request = $request;
        $this->htmlBuilder = $builder;
    }

    public function __invoke(): mixed
    {
        return $this->render($this->view, $this->viewData(), $this->viewMergeData());
    }

    /**
     * Process dataTables needed render output.
     *
     * @phpstan-param view-string|null $view
     *
     * @return mixed
     */
    public function render(?string $view = null, array $data = [], array $mergeData = [])
    {
        /** @var string $action */
        $action = $this->request()->action;
        $actionMethod = $action === 'print' ? 'printPreview' : $action;

        if (in_array($action, $this->actions) && method_exists($this, $actionMethod)) {
            /** @var callable $callback */
            $callback = [$this, $actionMethod];

            return app()->call($callback);
        }

        if ($this->request()->ajax() && $this->request()->wantsJson()) {
            return app()->call($this->ajax(...));
        }

        /** @phpstan-ignore-next-line  */
        return view($view, $data, $mergeData)->with($this->dataTableVariable, $this->responseBuilder());
    }

    /**
     * Get DataTables Request instance.
     */
    public function request(): Request
    {
        if (! $this->request) {
            $this->request = app(Request::class);
        }

        return $this->request;
    }

    /**
     * Display ajax response.
     */
    public function ajax(): JsonResponse
    {
        $dataTable = $this->makeDataTable();

        if (is_callable($this->beforeCallback)) {
            app()->call($this->beforeCallback, compact('dataTable'));
        }

        if (is_callable($this->responseCallback)) {
            $data = new Collection($dataTable->toArray());

            $response = app()->call($this->responseCallback, compact('data'));

            return new JsonResponse($response);
        }

        return $dataTable->toJson();
    }

    private function makeDataTable(): DataTableAbstract
    {
        $query = null;
        if (method_exists($this, 'query')) {
            /** @var EloquentBuilder|QueryBuilder|EloquentRelation $query */
            $query = app()->call([$this, 'query']);
            $query = $this->applyScopes($query);
        }

        /** @var DataTableAbstract $dataTable */
        // @phpstan-ignore-next-line
        $dataTable = app()->call([$this, 'dataTable'], compact('query'));

        if ($this->supportsColumnCallbacks()) {
            foreach ($this->authorizedColumns() as $column) {
                $column->applyCallbacks($dataTable);
            }
        }

        return $dataTable;
    }

    private function supportsColumnCallbacks(): bool
    {
        // Published HTML 13.0 predates the callback API and explicit column selections.
        return trait_exists(HasColumnCallbacks::class);
    }

    /**
     * Display printable view of datatables.
     *
     * @return View
     */
    public function printPreview(): Renderable
    {
        $data = $this->getDataForPrint();

        return view($this->printPreview, compact('data'));
    }

    /**
     * Get mapped columns versus final decorated output.
     */
    protected function getDataForPrint(): array
    {
        return $this->withExportBuilder(fn () => $this->mapResponseToColumns($this->printColumns(), 'printable'));
    }

    /**
     * Get printable columns.
     */
    protected function printColumns(): array|Collection
    {
        return is_array($this->printColumns) ? $this->toColumnsCollection($this->printColumns) : $this->getPrintColumnsFromBuilder();
    }

    /**
     * Get filtered print columns definition from html builder.
     */
    protected function getPrintColumnsFromBuilder(): Collection
    {
        return $this->outputColumns($this->excludeFromPrint);
    }

    /**
     * Get filtered export columns definition from html builder.
     */
    protected function getExportColumnsFromBuilder(): Collection
    {
        return $this->outputColumns($this->excludeFromExport);
    }

    private function outputColumns(array $excluded): Collection
    {
        return $this->authorizedColumns()
            ->whereNotInStrict('name', $excluded)
            ->values();
    }

    private function authorizedColumns(): Collection
    {
        return $this->getColumnsFromBuilder()
            ->filter(fn (Column $column) => $column->isAuthorized());
    }

    protected function getColumnsFromBuilder(): Collection
    {
        $builder = $this->supportsColumnCallbacks() ? $this->responseBuilder() : $this->html();

        return $builder->getColumns();
    }

    /**
     * Resolve additive HTML definitions once for the mapping and query of one export.
     */
    private function withExportBuilder(Closure $callback): mixed
    {
        if (! $this->supportsColumnCallbacks()) {
            return $callback();
        }

        $previous = $this->activeBuilder;
        try {
            $this->activeBuilder = $this->responseBuilder();

            return $callback();
        } finally {
            $this->activeBuilder = $previous;
        }
    }

    private function responseBuilder(): Builder
    {
        if (! $this->supportsColumnCallbacks()) {
            return $this->getHtmlBuilder();
        }

        if ($this->activeBuilder) {
            return $this->activeBuilder;
        }

        // A custom html() may supply its own builder without calling builder().
        $this->resolvingHtml = true;
        try {
            return $this->getHtmlBuilder();
        } finally {
            $this->activeBuilder = null;
            $this->resolvingHtml = false;
        }
    }

    private function copyBuilder(Builder $builder): Builder
    {
        $copy = clone $builder;
        // Preserve denied definitions so an empty builder cannot trigger getColumns() again.
        $copy->collection = $builder->getColumns()->map(fn (Column $column) => clone $column);

        return $copy;
    }

    /**
     * Optional method if you want to use html builder.
     *
     * @return Builder
     */
    public function html()
    {
        $builder = $this->builder();
        // Direct html() calls configure the service. Resolve defaults only for a response.
        if (! $this->resolvingHtml || ! empty($builder->columnsConfigured) || $builder->getColumns()->isNotEmpty()) {
            return $builder;
        }

        $columns = $this->callBuilderHook('getColumns');

        return is_array($columns) ? $builder->columns($columns) : $builder;
    }

    private function callBuilderHook(string $name): mixed
    {
        if (! method_exists($this, $name)) {
            return null;
        }

        $method = new ReflectionMethod($this, $name);
        if ($method->isPrivate() || $method->getNumberOfRequiredParameters() > 0) {
            return null;
        }

        return $this->{$name}();
    }

    /**
     * Get DataTables Html Builder instance.
     */
    public function builder(): Builder
    {
        if ($this->activeBuilder) {
            return $this->activeBuilder;
        }

        $builder = $this->callBuilderHook('htmlBuilder');
        if ($builder instanceof Builder) {
            $this->htmlBuilder = $builder;
        }

        $this->htmlBuilder ??= app(Builder::class);
        if ($this->resolvingHtml) {
            return $this->activeBuilder = $this->copyBuilder($this->htmlBuilder);
        }

        return $this->htmlBuilder;
    }

    /**
     * Map ajax response to columns definition.
     */
    protected function mapResponseToColumns(array|Collection $columns, string $type): array
    {
        $transformer = new DataArrayTransformer;

        return array_map(fn ($row) => $transformer->transform($row, $columns, $type), $this->getAjaxResponseData());
    }

    /**
     * Get decorated data as defined in datatables ajax response.
     */
    protected function getAjaxResponseData(): array
    {
        // An export contains every filtered record, so the length configured
        // via datatables.max_length must not cap the response.
        $this->request()->ignoreMaxLength();

        $this->request()->merge([
            'start' => 0,
            'length' => -1,
        ]);

        /** @var JsonResponse $response */
        $response = app()->call($this->ajax(...));

        /** @var array{data: array} $data */
        $data = $response->getData(true);

        return $data['data'];
    }

    protected function getHtmlBuilder(): Builder
    {
        $builder = $this->html();
        if (is_callable($this->htmlCallback)) {
            // html() may return a cached builder or reuse columns owned by the service.
            if ($this->resolvingHtml) {
                $builder = $this->activeBuilder = $this->copyBuilder($builder);
            }

            app()->call($this->htmlCallback, compact('builder'));
        }

        return $builder;
    }

    /**
     * Add html builder callback hook.
     *
     * @return $this
     */
    public function withHtml(callable $callback): static
    {
        $this->htmlCallback = $callback;

        return $this;
    }

    /**
     * Add callback before sending the response.
     *
     * @return $this
     */
    public function before(callable $callback): static
    {
        $this->beforeCallback = $callback;

        return $this;
    }

    /**
     * Add callback after the response was processed.
     *
     * @return $this
     */
    public function response(callable $callback): static
    {
        $this->responseCallback = $callback;

        return $this;
    }

    /**
     * Export results to Excel file.
     *
     * @return string|BinaryFileResponse|StreamedResponse
     *
     * @throws \Exception
     */
    public function excel()
    {
        set_time_limit(3600);

        if ($this->fastExcel) {
            return $this->streamOpenSpoutExport(false);
        }

        $path = $this->getFilename().'.'.strtolower($this->excelWriter);

        $excelFile = $this->buildExcelFile();

        // @phpstan-ignore-next-line
        return $excelFile->download($path, $this->excelWriter);
    }

    /**
     * Build Maatwebsite/Laravel Excel export instance.
     *
     * @throws \Exception
     */
    protected function buildExcelFile(): object
    {
        if (! class_exists(ExcelServiceProvider::class)) {
            throw new Exception('Please `composer require maatwebsite/excel` to be able to use this function.');
        }

        if (! new $this->exportClass instanceof DataTablesExportHandler) {
            $collection = $this->getAjaxResponseData();

            return new $this->exportClass($this->convertToLazyCollection($collection));
        }

        $collection = $this->getDataForExport();

        return new $this->exportClass($this->convertToLazyCollection($collection));
    }

    /**
     * Get export filename.
     */
    public function getFilename(): string
    {
        return $this->filename ?: $this->filename();
    }

    /**
     * Set export filename.
     *
     * @return $this
     */
    public function setFilename(string $filename): static
    {
        $this->filename = $filename;

        return $this;
    }

    /**
     * Get filename for export.
     */
    protected function filename(): string
    {
        return class_basename($this).'_'.date('YmdHis');
    }

    /**
     * Get mapped columns versus final decorated output.
     */
    protected function getDataForExport(): array
    {
        return $this->withExportBuilder(fn () => $this->mapResponseToColumns($this->exportColumns(), 'exportable'));
    }

    /**
     * Get export columns definition.
     *
     * @return Collection<int, Column>
     */
    protected function exportColumns(): Collection
    {
        return is_array($this->exportColumns) ? $this->toColumnsCollection($this->exportColumns) : $this->getExportColumnsFromBuilder();
    }

    /**
     * Convert array to collection of Column class.
     */
    private function toColumnsCollection(array $columns): Collection
    {
        $collection = new Collection;

        foreach ($columns as $column) {
            if (isset($column['data'])) {
                $column['title'] ??= $column['data'];
                $collection->push(new Column($column));
            } else {
                $data = [];
                $data['data'] = $column;
                $data['title'] = $column;
                $collection->push(new Column($data));
            }
        }

        return $collection;
    }

    /**
     * Export results to CSV file.
     *
     * @return string|StreamedResponse
     *
     * @throws \Exception
     */
    public function csv()
    {
        set_time_limit(3600);

        if ($this->fastExcel) {
            return $this->streamOpenSpoutExport(true);
        }

        $path = $this->getFilename().'.'.strtolower($this->csvWriter);

        $excelFile = $this->buildExcelFile();

        // @phpstan-ignore-next-line
        return $excelFile->download($path, $this->csvWriter);
    }

    /**
     * Export results to PDF file.
     *
     * @return Response|string|StreamedResponse
     *
     * @throws \Exception
     */
    public function pdf()
    {
        if (config('datatables-buttons.pdf_generator', 'snappy') == 'snappy') {
            return $this->snappyPdf();
        }

        // @phpstan-ignore-next-line
        return $this->buildExcelFile()->download($this->getFilename().'.pdf', $this->pdfWriter);
    }

    /**
     * Stream Excel or CSV export using OpenSpout (memory-efficient).
     *
     * @throws Exception
     */
    protected function streamOpenSpoutExport(bool $asCsv): StreamedResponse
    {
        $response = (new OpenSpoutStreamExporter)->streamDownload(
            $asCsv,
            $this->getFilename(),
            $this->csvWriter,
            $this->excelWriter,
            fn (): Collection => $this->exportColumns()
                ->reject(fn (Column $column) => $column->exportable === false)
                ->values(),
            fn (): iterable => $this->iterateRowsForOpenSpoutExport(),
            fn (mixed $row, Collection $cols): array => $this->mapSourceRowToExportValues($row, $cols),
        );

        $stream = $response->getCallback();

        return $response->setCallback(fn () => $this->withExportBuilder($stream));
    }

    /**
     * PDF version of the table using print preview blade template.
     *
     *
     * @throws Exception
     */
    public function snappyPdf(): Response
    {
        if (! class_exists(PdfWrapper::class)) {
            throw new Exception('Please `composer require barryvdh/laravel-snappy` to be able to use this feature.');
        }

        /** @var PdfWrapper $snappy */
        $snappy = app('snappy.pdf.wrapper');
        $options = (array) config('datatables-buttons.snappy.options');

        /** @var string $orientation */
        $orientation = config('datatables-buttons.snappy.orientation');

        $snappy->setOptions($options)->setOrientation($orientation);

        return $snappy->loadHTML($this->printPreview())->download($this->getFilename().'.pdf');
    }

    /**
     * Add basic array query scopes.
     *
     * @return $this
     */
    public function addScope(DataTableScope $scope): static
    {
        $this->scopes[] = $scope;

        return $this;
    }

    /**
     * Push multiples scopes to array query scopes.
     *
     * @return $this
     */
    public function addScopes(array $scopes): static
    {
        $this->scopes = array_merge($this->scopes, $scopes);

        return $this;
    }

    /**
     * Set a custom class attribute.
     *
     * @return $this
     */
    public function with(array|string $key, mixed $value = null): static
    {
        if (is_array($key)) {
            $this->attributes = array_merge($this->attributes, $key);
        } else {
            $this->attributes[$key] = $value;
        }

        return $this;
    }

    /**
     * Dynamically retrieve the value of an attribute.
     *
     * @return mixed|null
     */
    public function __get(string $key)
    {
        if (array_key_exists($key, $this->attributes)) {
            return $this->attributes[$key];
        }

        return null;
    }

    /**
     * Apply query scopes.
     */
    protected function applyScopes(
        EloquentBuilder|QueryBuilder|EloquentRelation|Collection|AnonymousResourceCollection $query
    ): EloquentBuilder|QueryBuilder|EloquentRelation|Collection|AnonymousResourceCollection {
        foreach ($this->scopes as $scope) {
            $scope->apply($query);
        }

        return $query;
    }

    /**
     * Determine if the DataTable has scopes.
     */
    protected function hasScopes(array $scopes, bool $validateAll = false): bool
    {
        $filteredScopes = array_filter($this->scopes, fn ($scope) => in_array($scope::class, $scopes));

        return $validateAll ? count($filteredScopes) === count($scopes) : ! empty($filteredScopes);
    }

    /**
     * Get default builder parameters.
     */
    protected function getBuilderParameters(): array
    {
        /** @var array $defaults */
        $defaults = config('datatables-buttons.parameters', []);

        return $defaults;
    }

    protected function convertToLazyCollection(array|Collection $collection): LazyCollection
    {
        if (is_array($collection)) {
            $collection = collect($collection);
        }

        return $collection->lazy();
    }

    /**
     * @return iterable<mixed>
     */
    protected function iterateRowsForOpenSpoutExport(): iterable
    {
        $dataTable = $this->makeDataTable()->skipPaging();

        if ($dataTable instanceof QueryDataTable) {
            foreach ($dataTable->getFilteredQuery()->cursor() as $row) {
                yield $row;
            }

            return;
        }

        foreach ($dataTable->toArray()['data'] as $row) {
            yield $row;
        }
    }

    /**
     * OpenSpout (fast Excel) iterates Eloquent models from cursor without DataProcessor; enum casts
     * must be reduced to scalars before writing cells.
     *
     * @param  Collection<int, Column>  $exportableColumns
     * @return list<mixed>
     */
    protected function mapSourceRowToExportValues(mixed $row, Collection $exportableColumns): array
    {
        $values = [];

        foreach ($exportableColumns as $column) {
            $callback = $column->exportRender ?? null;
            $data = $this->exportCellData($row, $column);

            $cell = ($this->fastExcelCallback && is_callable($callback))
                ? $callback($row, $data)
                : $data;

            $values[] = $this->normalizeOpenSpoutCellValue($cell);
        }

        return $values;
    }

    private function exportCellData(mixed $row, Column $column): mixed
    {
        $data = $column->data;
        $key = is_array($data) ? ($data['_'] ?? null) : $data;
        if ($key === null) {
            return null;
        }

        // Query builder cursors yield flat objects whose aliases may contain literal dots.
        return $row instanceof stdClass ? ($row->{$key} ?? null) : Arr::get($row, $key);
    }

    private function normalizeOpenSpoutCellValue(mixed $value): mixed
    {
        if ($value instanceof BackedEnum) {
            return $value->value;
        }

        return $value;
    }

    public function fastExcelCallback(): Closure
    {
        return function ($row) {
            $mapped = [];

            $this->exportColumns()
                ->reject(fn (Column $column) => $column->exportable === false)
                ->each(function (Column $column) use (&$mapped, $row) {
                    $callback = $column->exportRender ?? null;
                    $data = $this->exportCellData($row, $column);

                    if (is_callable($callback)) {
                        $mapped[$column->title] = $callback($row, $data);
                    } else {
                        $mapped[$column->title] = $data;
                    }
                });

            return $mapped;
        };
    }

    /**
     * @return array<string, mixed>
     */
    protected function viewData(): array
    {
        return [];
    }

    /**
     * @return array<string, mixed>
     */
    protected function viewMergeData(): array
    {
        return [];
    }
}
