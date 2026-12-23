<?php

namespace Yajra\DataTables\Buttons\Tests;

use Illuminate\Database\Eloquent\Builder;
use Illuminate\Support\Collection;
use PHPUnit\Framework\Attributes\RequiresMethod;
use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\Attributes\TestWith;
use Yajra\DataTables\Buttons\Tests\DataTables\UsersDataTable;
use Yajra\DataTables\Buttons\Tests\Models\User;
use Yajra\DataTables\CollectionDataTable;
use Yajra\DataTables\DataTableAbstract;
use Yajra\DataTables\EloquentDataTable;
use Yajra\DataTables\Html\Builder as HtmlBuilder;
use Yajra\DataTables\Html\Column;
use Yajra\DataTables\Services\DataTable;

#[RequiresMethod(Column::class, 'applyCallbacks')]
class ColumnCallbacksTest extends TestCase
{
    #[Test]
    public function it_applies_column_callbacks_to_the_ajax_response(): void
    {
        $this->app['router']->get('column-callbacks', CallbackUsersDataTable::class);

        $this->getAjax('column-callbacks?'.http_build_query($this->parameters()))
            ->assertOk()
            ->assertJsonPath('recordsTotal', 20)
            ->assertJsonPath('recordsFiltered', 12)
            ->assertJsonPath('data.0.name', 'RECORD-9')
            ->assertJsonPath('data.1.name', 'RECORD-10')
            ->assertJsonPath('data.0.DT_RowId', 9);
    }

    #[Test]
    public function it_skips_callback_registration_when_a_column_is_no_longer_authorized(): void
    {
        request()->merge($this->parameters());
        $column = new class(['data' => 'label', 'name' => 'name']) extends Column
        {
            public int $registrations = 0;

            public function applyCallbacks(DataTableAbstract $dataTable): void
            {
                $this->registrations++;
                parent::applyCallbacks($dataTable);
            }
        };
        $column->editColumn(fn (User $user) => strtoupper($user->name))
            ->filterColumn(fn (Builder $query, $keyword) => $query->where('id', '>=', $keyword))
            ->orderColumn(fn (Builder $query, $direction) => $query->orderBy('id', $direction));
        $table = (new UsersDataTable)->withHtml(fn (HtmlBuilder $builder) => $builder->add($column));

        $allowed = $table->ajax()->getData(true);
        $this->assertSame(12, $allowed['recordsFiltered']);
        $this->assertSame('RECORD-9', $allowed['data'][0]['label']);
        $this->assertSame(1, $column->registrations);

        $column->authorized(false);
        $denied = $table->ajax()->getData(true);
        $this->assertSame(2, $denied['recordsFiltered']);
        $this->assertSame([19, 9], array_column($denied['data'], 'id'));
        $this->assertArrayNotHasKey('label', $denied['data'][0]);
        $this->assertSame(1, $column->registrations);
    }

    #[Test]
    public function it_uses_get_columns_when_the_service_relies_on_the_default_builder(): void
    {
        $table = new class extends CollectionUsersDataTable
        {
            public function getColumns(): array
            {
                $suffix = $this->suffix;

                return [Column::make('name')->edit(fn (array $row) => strtoupper($row['name']).$suffix)];
            }
        };

        $table->html();
        $this->assertSame('ADA', $table->ajax()->getData(true)['data'][0]['name']);
        $this->assertSame('ADA!', $table->with('suffix', '!')->ajax()->getData(true)['data'][0]['name']);
    }

    #[Test]
    public function it_keeps_html_customizations_local_to_one_response(): void
    {
        $table = new class extends CollectionUsersDataTable
        {
            private ?Column $column = null;

            public function getColumns(): array
            {
                return [$this->column ??= Column::make('name')];
            }
        };
        $table->withHtml(fn (HtmlBuilder $builder) => $builder->getColumns()->first()->edit(fn () => 'Masked'));
        $table->render('tests::users');
        $this->assertSame('Masked', $table->ajax()->getData(true)['data'][0]['name']);

        $table->withHtml(fn () => null);
        $this->assertSame('Ada', $table->ajax()->getData(true)['data'][0]['name']);
    }

    #[Test]
    #[TestWith([['name'], ['Name' => 'Ada']])]
    #[TestWith([[], []])]
    public function it_preserves_explicit_selections_made_through_html(array $selection, array $expected): void
    {
        $table = new class extends CollectionUsersDataTable
        {
            public function getColumns(): array
            {
                return [Column::make('name')->edit(fn () => 'Default')];
            }
        };
        $table->html()->columns($selection);

        $this->assertSame('Ada', $table->ajax()->getData(true)['data'][0]['name']);
        $this->assertSame($expected, $table->printPreview()->getData()['data'][0]);
    }

    #[Test]
    public function it_lets_a_custom_html_method_create_its_own_builder(): void
    {
        $table = new class extends CollectionUsersDataTable
        {
            public function html(): HtmlBuilder
            {
                return $this->htmlBuilder([Column::make('name')->edit(fn (array $row) => strtoupper($row['name']))]);
            }

            protected function htmlBuilder(array $columns): HtmlBuilder
            {
                return app(HtmlBuilder::class)->columns($columns);
            }
        };

        $view = $table->render('tests::users');
        $this->assertSame('name', $view->getData()['dataTable']->getColumns()->first()->data);
        $this->assertSame('ADA', $table->ajax()->getData(true)['data'][0]['name']);
        $this->assertSame(['Name' => 'ADA'], $table->printPreview()->getData()['data'][0]);
    }

    #[Test]
    public function it_only_uses_a_private_html_builder_when_the_service_calls_it(): void
    {
        $table = new class extends CollectionUsersDataTable
        {
            public function html(): HtmlBuilder
            {
                return $this->maskNames ? $this->htmlBuilder() : parent::html();
            }

            private function htmlBuilder(): HtmlBuilder
            {
                return app(HtmlBuilder::class)->columns([Column::make('name')->edit(fn () => 'Masked')]);
            }
        };

        $this->assertSame('Ada', $table->ajax()->getData(true)['data'][0]['name']);
        $this->assertSame('Masked', $table->with('maskNames', true)->ajax()->getData(true)['data'][0]['name']);
    }

    #[Test]
    public function it_keeps_a_shared_html_builder_free_of_previous_export_additions(): void
    {
        $table = new class extends UsersDataTable
        {
            private ?HtmlBuilder $shared = null;

            public function htmlBuilder(): HtmlBuilder
            {
                return $this->shared ??= app(HtmlBuilder::class)->columns(['id']);
            }

            public function html(): HtmlBuilder
            {
                return $this->builder()->add(Column::make('name')->authorized($this->includeDetails));
            }
        };
        $table->withHtml(fn (HtmlBuilder $builder) => $builder->add(
            Column::make('email')->authorized($table->includeDetails)
        ));

        $this->assertSame(['Id', 'Name', 'Email'], array_keys($table->with('includeDetails', true)->exportRows()[0]));
        $this->assertSame(['Id' => 1], $table->with('includeDetails', false)->exportRows()[0]);
    }

    #[Test]
    #[TestWith([true])]
    #[TestWith([false])]
    public function it_does_not_replace_a_denied_column_with_a_default_definition(bool $add): void
    {
        $table = new class extends CollectionUsersDataTable
        {
            public function getColumns(): array
            {
                return [Column::make('name')];
            }
        };
        $denied = Column::make('name')->authorized(false);
        if ($add) {
            $table->builder()->add($denied);
        } else {
            $table->builder()->columns([$denied]);
        }

        $this->assertSame([], $table->printPreview()->getData()['data'][0]);
    }

    #[Test]
    public function it_applies_html_customizations_before_the_existing_response_hooks(): void
    {
        $table = (new UsersDataTable)
            ->withHtml(fn (HtmlBuilder $builder) => $builder->add(
                Column::make('email')
                    ->editColumn(fn (User $user) => strtolower($user->email))
                    ->filterColumn(fn ($query, $keyword) => $query->where('email', $keyword))
            ))
            ->before(function (EloquentDataTable $dataTable) {
                $this->assertTrue($dataTable->hasFilterColumn('email'));
                $dataTable->editColumn('name', fn (User $user) => strtoupper($user->name));
            })
            ->response(fn (Collection $data) => $data['data'][0]);

        $row = $table->ajax()->getData(true);
        $this->assertSame('email-1@example.com', $row['email']);
        $this->assertSame('RECORD-1', $row['name']);
    }

    #[Test]
    public function it_applies_column_filters_and_ordering_to_streamed_exports(): void
    {
        $this->app['router']->get('column-callbacks', CallbackUsersDataTable::class);

        $response = $this->get('column-callbacks?action=csv&'.http_build_query($this->parameters()));
        $response->assertOk();
        $lines = explode("\n", trim($response->streamedContent()));

        $this->assertCount(13, $lines);
        $this->assertSame('Record-9', trim($lines[1]));
        $this->assertSame('Record-10', trim($lines[2]));
    }

    #[Test]
    public function it_registers_each_edit_once_when_exporting_columns_added_to_the_builder(): void
    {
        $table = new class extends UsersDataTable
        {
            public int $edits = 0;

            public function html(): HtmlBuilder
            {
                return $this->builder()->add(Column::make('name')->editColumn(function (User $user) {
                    $this->edits++;

                    return strtoupper($user->name);
                }));
            }
        };

        $rows = $table->exportRows();

        $this->assertSame('RECORD-1', $rows[0]['Name']);
        $this->assertSame(count($rows), $table->edits);
    }

    #[Test]
    public function it_keeps_filters_when_export_and_print_exclude_different_columns(): void
    {
        request()->merge($this->parameters());

        $table = new class extends CallbackUsersDataTable
        {
            protected array $excludeFromExport = ['name'];

            protected array $excludeFromPrint = ['id'];

            public function getColumns(): array
            {
                return [...parent::getColumns(), Column::make('id')];
            }
        };

        $rows = $table->exportRows();

        $this->assertCount(12, $rows);
        $this->assertSame(['Id' => 9], $rows[0]);

        $printRows = $table->printPreview()->getData()['data'];
        $this->assertCount(12, $printRows);
        $this->assertSame(['Name' => 'RECORD-9'], $printRows[0]);
    }

    private function parameters(): array
    {
        return [
            'columns' => [['data' => 'name', 'search' => ['value' => '9']]],
            'order' => [['column' => 0, 'dir' => 'asc']],
        ];
    }
}

class CollectionUsersDataTable extends DataTable
{
    public function dataTable(): CollectionDataTable
    {
        return new CollectionDataTable(collect([['name' => 'Ada']]));
    }
}

class CallbackUsersDataTable extends UsersDataTable
{
    protected bool $fastExcel = true;

    public function html(): HtmlBuilder
    {
        return $this->builder()->columns($this->getColumns());
    }

    public function getColumns(): array
    {
        return [
            Column::make('name')
                ->editColumn(fn (User $user) => strtoupper($user->name))
                ->filterColumn(fn (Builder $query, $keyword) => $query->where('id', '>=', $keyword))
                ->orderColumn(fn (Builder $query, $direction) => $query->orderBy('id', $direction)),
        ];
    }
}
