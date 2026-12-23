# Laravel DataTables Buttons Plugin

[![Laravel 12.x](https://img.shields.io/badge/Laravel-12.x-orange.svg)](http://laravel.com)
[![Latest Stable Version](https://img.shields.io/packagist/v/yajra/laravel-datatables-buttons.svg)](https://packagist.org/packages/yajra/laravel-datatables-buttons)
[![License](https://img.shields.io/github/license/mashape/apistatus.svg)](https://packagist.org/packages/yajra/laravel-datatables-buttons)

[![Continuous Integration](https://github.com/yajra/laravel-datatables-buttons/actions/workflows/continuous-integration.yml/badge.svg)](https://github.com/yajra/laravel-datatables-buttons/actions/workflows/continuous-integration.yml)
[![Static Analysis](https://github.com/yajra/laravel-datatables-buttons/actions/workflows/static-analysis.yml/badge.svg)](https://github.com/yajra/laravel-datatables-buttons/actions/workflows/static-analysis.yml)
[![Scrutinizer Code Quality](https://scrutinizer-ci.com/g/yajra/laravel-datatables-buttons/badges/quality-score.png?b=master)](https://scrutinizer-ci.com/g/yajra/laravel-datatables-buttons/?branch=master)
[![Total Downloads](https://img.shields.io/packagist/dt/yajra/laravel-datatables-buttons.svg)](https://packagist.org/packages/yajra/laravel-datatables-buttons)

This package is a plugin of [Laravel DataTables](https://github.com/yajra/laravel-datatables) for handling server-side function of exporting the table as csv, excel, pdf and printing.

## Requirements

- [PHP >= 8.3](http://php.net/)
- [Laravel 13.x](https://github.com/laravel/framework)
- [Laravel DataTables](https://github.com/yajra/laravel-datatables)
- [DataTables >= 2.3](http://datatables.net/)
- [DataTables Buttons Extension](https://datatables.net/reference/button/)

## Documentations

- [Laravel DataTables Documentation](http://yajrabox.com/docs/laravel-datatables)

## Laravel Version Compatibility

| Laravel       | Package |
|:--------------|:--------|
| 8.x and below | 4.x     |
| 9.x           | 9.x     |
| 10.x          | 10.x    |
| 11.x          | 11.x    |
| 12.x          | 12.x    |
| 13.x          | 13.x    |

## Quick Installation

`composer require yajra/laravel-datatables-buttons:^13`

#### Service Provider (Optional on Laravel 5.5)

`Yajra\DataTables\ButtonsServiceProvider::class`

#### Configuration and Assets (Optional)

`$ php artisan vendor:publish --tag=datatables-buttons --force`

And that's it! Start building out some awesome DataTables!

## HTML Builder Resolution

`DataTableHtml::make()` resolves the HTML builder through Laravel's service container, whether or not constructor arguments are provided. Explicit positional arguments are passed to the resolved class as constructor overrides.

Because container resolution happens before `handle()` builds the table, applications can use container bindings and `resolving` or `afterResolving` callbacks to configure or extend the HTML builder consistently.

## Server-side column callbacks

With a version of [Laravel DataTables HTML that supports column callbacks](https://github.com/yajra/laravel-datatables-html#server-side-column-callbacks), define `editColumn()`, `filterColumn()`, and `orderColumn()` in `getColumns()` or on columns added to the HTML builder.

```php
public function getColumns(): array
{
    return [
        Column::make('name')
            ->editColumn(fn (User $user) => strtoupper($user->name))
            ->filterColumn(fn ($query, $keyword) => $query->where('name', 'like', $keyword.'%'))
            ->orderColumn(fn ($query, $direction) => $query->orderBy('name', $direction)->orderBy('id')),
    ];
}
```

The service calls `dataTable()`, registers callbacks from the configured columns, then runs your `before()` hook. With a compatible HTML version, `html()` and `withHtml()` also run for Ajax and exports.

When preparing a response, the default `html()` uses `getColumns()` if you haven't configured the builder's columns. Calling `$table->html()->columns(...)` or `$table->builder()->columns(...)` sets the selection for subsequent responses. An explicit selection stays empty if you remove or deny all its columns.

The service can call public or protected `getColumns()` and `htmlBuilder()` methods without required arguments. Return an array from `getColumns()` and a builder from `htmlBuilder()`. A custom `html()` can create its own builder, including through a helper that takes arguments.

Each print or export operation shares its column definitions with the underlying query. Columns marked `authorized(false)` are omitted from builder-based print and export output. Excluding a column from the output with `exportable(false)` or `printable(false)` keeps its query callbacks active.

Streamed OpenSpout exports use the same query filters and ordering. Use `exportRender()` to format cells read directly from the query cursor.

## Contributing

Please see [CONTRIBUTING](https://github.com/yajra/laravel-datatables-buttons/blob/master/.github/CONTRIBUTING.md) for details.

## Security

If you discover any security related issues, please email [aqangeles@gmail.com](mailto:aqangeles@gmail.com) instead of using the issue tracker.

## Credits

- [Arjay Angeles](https://github.com/yajra)
- [All Contributors](https://github.com/yajra/laravel-datatables-buttons/graphs/contributors)

## License

The MIT License (MIT). Please see [License File](https://github.com/yajra/laravel-datatables-buttons/blob/master/LICENSE.md) for more information.
