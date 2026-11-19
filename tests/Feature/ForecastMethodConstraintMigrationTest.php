<?php

use App\Models\Forecast;
use App\Models\Product;
use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\QueryException;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

function forecastMethodMigration(): Migration
{
    return require database_path('migrations/2026_10_05_154202_allow_additive_holt_winters_forecast_method.php');
}

function forecastPeriodMigration(): Migration
{
    return require database_path('migrations/2026_10_29_165720_allow_rolling_three_month_forecast_periods.php');
}

function customForecastPeriodMigration(): Migration
{
    return require database_path('migrations/2026_11_19_062308_allow_custom_monthly_forecast_periods.php');
}

test('custom period migration preserves quarter and rolling rows and guards rollback', function () {
    forecastMethodMigration()->up();
    forecastPeriodMigration()->up();
    $product = Product::factory()->create();
    $legacy = Forecast::factory()->for($product)->create(['method' => 'moving_average']);
    $rolling = Forecast::factory()->for($product)->create(['method' => 'additive_holt_winters', 'forecast_quarter' => '2026-11/2027-01']);
    $original = [$legacy->refresh()->getAttributes(), $rolling->refresh()->getAttributes()];

    $migration = customForecastPeriodMigration();
    $migration->up();
    expect([$legacy->refresh()->getAttributes(), $rolling->refresh()->getAttributes()])->toBe(
        array_map(fn (array $attributes): array => [...$attributes, 'training_end_exclusive' => null], $original)
    );
    $migration->down();
    expect([$legacy->refresh()->getAttributes(), $rolling->refresh()->getAttributes()])->toBe($original);
    expect(fn () => $rolling->update(['forecast_quarter' => '2026-11/2027-10']))->toThrow(QueryException::class);

    $migration->up();
    $single = Forecast::factory()->for($product)->create(['method' => 'additive_holt_winters', 'forecast_quarter' => '2026-11/2026-11']);
    expect(fn () => $migration->down())->toThrow(RuntimeException::class, 'Cannot narrow forecast periods');
    $single->update(['forecast_quarter' => '2026-10/2026-12']);
    DB::table('forecasts')->where('id', $rolling->id)->update(['training_end_exclusive' => '2026-11-01']);
    expect(fn () => $migration->down())->toThrow(RuntimeException::class, 'discard recorded training dates');
    $single->update(['forecast_quarter' => '2026-11/2027-10']);
    $duplicate = $single->refresh()->getAttributes();
    unset($duplicate['id']);
    expect(fn () => DB::table('forecasts')->insert($duplicate))->toThrow(QueryException::class);
});

test('custom period constraints reject invalid inserts and updates', function (array $invalid) {
    forecastMethodMigration()->up();
    forecastPeriodMigration()->up();
    customForecastPeriodMigration()->up();
    $forecast = Forecast::factory()->create(['method' => 'additive_holt_winters', 'forecast_quarter' => '2026-11/2027-10']);
    $snapshot = $forecast->refresh()->getAttributes();
    $attributes = array_replace($snapshot, ['forecast_quarter' => '2027-11/2027-11'], $invalid);
    unset($attributes['id']);
    expect(fn () => DB::table('forecasts')->insert($attributes))->toThrow(QueryException::class);
    expect(fn () => DB::table('forecasts')->where('id', $forecast->id)->update($invalid))->toThrow(QueryException::class);
    expect($forecast->refresh()->getAttributes())->toBe($snapshot);
})->with([
    '13 months' => [['forecast_quarter' => '2026-11/2027-11']],
    'reversed' => [['forecast_quarter' => '2027-01/2026-12']],
    'bad month' => [['forecast_quarter' => '2026-11/2026-13']],
    'year zero' => [['forecast_quarter' => '0000-11/0001-01']],
    'malformed' => [['forecast_quarter' => '2026-11-2027-01']],
    'trailing newline' => [['forecast_quarter' => "2026-12/2027-11\n"]],
    'negative demand' => [['predicted_demand' => '-1.00']],
    'method case' => [['method' => 'ADDITIVE_HOLT_WINTERS']],
    'foreign key' => [['product_id' => 999999]],
]);

test('rolling period migration preserves all quarter rows uniqueness and guarded rollback', function () {
    forecastMethodMigration()->up();
    $product = Product::factory()->create();
    $legacy = Forecast::factory()->for($product)->count(3)->sequence(
        ['method' => 'moving_average'], ['method' => 'linear_trend'], ['method' => 'additive_holt_winters'],
    )->create();
    $snapshots = $legacy->map(fn (Forecast $forecast): array => $forecast->refresh()->getAttributes())->all();
    $migration = forecastPeriodMigration();
    $migration->up();
    $rolling = Forecast::factory()->for($product)->create(['method' => 'additive_holt_winters', 'forecast_quarter' => '2026-11/2027-01']);
    Forecast::factory()->for($product)->create(['method' => 'additive_holt_winters', 'forecast_quarter' => '2026-12/2027-02']);
    $duplicate = $rolling->getAttributes();
    unset($duplicate['id']);
    expect(fn () => DB::table('forecasts')->insert($duplicate))->toThrow(QueryException::class);
    expect(fn () => $migration->down())->toThrow(RuntimeException::class, 'Cannot narrow forecast periods');
    expect($legacy->map(fn (Forecast $forecast): array => $forecast->refresh()->getAttributes())->all())->toBe($snapshots);
    $rolling->update(['predicted_demand' => '2.00']);
    $this->assertDatabaseCount('forecasts', 5);
});

test('rolling period constraints reject invalid insert and update values after the table rebuild', function (array $invalid) {
    forecastMethodMigration()->up();
    forecastPeriodMigration()->up();
    $forecast = Forecast::factory()->create(['method' => 'additive_holt_winters', 'forecast_quarter' => '2026-11/2027-01']);
    $snapshot = $forecast->refresh()->getAttributes();
    $attributes = array_replace($snapshot, $invalid);
    unset($attributes['id']);
    expect(fn () => DB::table('forecasts')->insert($attributes))->toThrow(QueryException::class);
    expect(fn () => DB::table('forecasts')->where('id', $forecast->id)->update($invalid))->toThrow(QueryException::class);
    expect($forecast->refresh()->getAttributes())->toBe($snapshot);
})->with([
    'two months' => [['forecast_quarter' => '2026-11/2026-12']],
    'four months' => [['forecast_quarter' => '2026-11/2027-02']],
    'invalid month' => [['forecast_quarter' => '2026-13/2027-03']],
    'month zero' => [['forecast_quarter' => '2026-00/2026-02']],
    'year zero' => [['forecast_quarter' => '0000-11/0001-01']],
    'wrong separator' => [['forecast_quarter' => '2026-11_2027-01']],
    'newline within the legacy column width' => [['forecast_quarter' => "2026-12/2027-0\n"]],
    'negative demand' => [['predicted_demand' => '-1.00']],
    'method case' => [['method' => 'ADDITIVE_HOLT_WINTERS']],
    'foreign key' => [['product_id' => 999999]],
]);

test('rolling period migration safely restores quarter constraints without rolling rows', function () {
    forecastMethodMigration()->up();
    $legacy = Forecast::factory()->create(['method' => 'additive_holt_winters']);
    $snapshot = $legacy->refresh()->getAttributes();
    $migration = forecastPeriodMigration();
    $migration->up();
    $migration->down();
    expect(fn () => $legacy->update(['forecast_quarter' => '2026-11/2027-01']))->toThrow(QueryException::class);
    expect($legacy->refresh()->getAttributes())->toBe($snapshot);
    $migration->up();
    $legacy->update(['forecast_quarter' => '2026-11/2027-01']);
    $this->assertDatabaseHas('forecasts', ['id' => $legacy->id, 'forecast_quarter' => '2026-11/2027-01']);
});

beforeEach(function () {
    $original = DB::getDefaultConnection();
    config(['forecast_constraints_original_connection' => $original]);
    $connection = config("database.connections.{$original}");
    $testDatabase = getenv('FORECAST_METHOD_TEST_DATABASE');
    if ($connection['driver'] === 'mysql' || $testDatabase !== false) {
        if (! is_string($testDatabase) || preg_match('/^battlefront_ext45_constraints_test(?:_[a-f0-9]{8})?$/D', $testDatabase) !== 1) {
            $this->markTestSkipped('MySQL migration tests require a dedicated battlefront_ext45_constraints_test database.');
        }
        $connection = config('database.connections.mysql');
        $connection['database'] = $testDatabase;
    } else {
        $connection['database'] = ':memory:';
    }
    $connection['url'] = null;
    config(['database.connections.forecast_constraints' => $connection]);
    DB::setDefaultConnection('forecast_constraints');
    Schema::dropAllTables();
    foreach (glob(database_path('migrations/*.php')) as $path) {
        if (str_ends_with($path, 'allow_additive_holt_winters_forecast_method.php')
            || str_ends_with($path, 'allow_rolling_three_month_forecast_periods.php')
            || str_ends_with($path, 'allow_custom_monthly_forecast_periods.php')) {
            continue;
        }
        $migration = require $path;
        $migration->up();
    }
});

afterEach(function () {
    DB::setDefaultConnection(config('forecast_constraints_original_connection'));
    DB::purge('forecast_constraints');
});

test('forward migration preserves legacy rows and allows all three canonical methods', function () {
    $product = Product::factory()->create();
    $legacy = Forecast::factory()->for($product)->count(2)->sequence(
        ['method' => 'moving_average'], ['method' => 'linear_trend'],
    )->create();
    $original = $legacy->map(fn (Forecast $forecast): array => $forecast->refresh()->getAttributes())->all();
    $attributes = Forecast::factory()->for($product)->make(['method' => 'additive_holt_winters'])->getAttributes();
    expect(fn () => DB::table('forecasts')->insert($attributes))->toThrow(QueryException::class);

    forecastMethodMigration()->up();
    $forecast = Forecast::factory()->for($product)->create(['method' => 'additive_holt_winters']);

    $this->assertModelExists($forecast);
    expect($legacy->map(fn (Forecast $forecast): array => $forecast->refresh()->getAttributes())->all())->toBe($original);
    $this->assertDatabaseCount('forecasts', 3);
});

test('forward migration enforces canonical methods on both insert and update', function (string $method) {
    forecastMethodMigration()->up();
    $product = Product::factory()->create();
    $forecast = Forecast::factory()->for($product)->create(['method' => 'additive_holt_winters']);
    $original = $forecast->refresh()->getAttributes();
    $attributes = Forecast::factory()->for($product)->make(['method' => $method])->getAttributes();

    expect(fn () => DB::table('forecasts')->insert($attributes))->toThrow(QueryException::class);
    expect(fn () => DB::table('forecasts')->where('id', $forecast->id)->update(['method' => $method]))->toThrow(QueryException::class);

    expect($forecast->refresh()->getAttributes())->toBe($original);
    $this->assertDatabaseCount('forecasts', 1);
})->with(['ADDITIVE_HOLT_WINTERS', 'additive_holt_winters ', 'additive_holt_winters'."\n", 'unsupported']);

test('forward migration preserves demand quarter uniqueness and foreign key protections', function (array $attributes) {
    forecastMethodMigration()->up();
    $product = Product::factory()->create();
    $forecast = Forecast::factory()->for($product)->create(['method' => 'additive_holt_winters']);
    $invalid = Forecast::factory()->for($product)->make(array_replace([
        'method' => 'additive_holt_winters', 'forecast_quarter' => '2027-Q1',
    ], $attributes))->getAttributes();

    expect(fn () => DB::table('forecasts')->insert($invalid))->toThrow(QueryException::class);

    $this->assertModelExists($forecast);
    $this->assertDatabaseCount('forecasts', 1);
})->with([
    'unique key' => [['forecast_quarter' => '2026-Q4']],
    'foreign key' => [['product_id' => 999999]],
    'negative demand' => [['predicted_demand' => '-1.00']],
    'quarter number' => [['forecast_quarter' => '2027-Q5']],
    'quarter case' => [['forecast_quarter' => '2027-q1']],
    'quarter year zero' => [['forecast_quarter' => '0000-Q1']],
    'quarter separator' => [['forecast_quarter' => '2027_Q1']],
]);

test('rollback refuses to narrow constraints while Holt Winters rows exist', function () {
    $migration = forecastMethodMigration();
    $migration->up();
    $forecast = Forecast::factory()->create(['method' => 'additive_holt_winters']);
    $original = $forecast->refresh()->getAttributes();

    expect(fn () => $migration->down())->toThrow(RuntimeException::class, 'Cannot roll back forecast methods');

    expect($forecast->refresh()->getAttributes())->toBe($original);
    $forecast->update(['predicted_demand' => '1.00']);
    $this->assertDatabaseHas('forecasts', ['id' => $forecast->id, 'method' => 'additive_holt_winters', 'predicted_demand' => '1.00']);
    Forecast::factory()->create(['method' => 'additive_holt_winters']);
    $this->assertDatabaseCount('forecasts', 2);
});

test('rollback without Holt Winters rows restores legacy constraints and can be reapplied', function () {
    $legacy = Forecast::factory()->create(['method' => 'linear_trend']);
    $original = $legacy->refresh()->getAttributes();
    $migration = forecastMethodMigration();
    $migration->up();

    $migration->down();

    $attributes = Forecast::factory()->for($legacy->product)->make(['method' => 'additive_holt_winters'])->getAttributes();
    expect(fn () => DB::table('forecasts')->insert($attributes))->toThrow(QueryException::class);
    expect(fn () => DB::table('forecasts')->where('id', $legacy->id)->update(['method' => 'additive_holt_winters']))->toThrow(QueryException::class);
    expect($legacy->refresh()->getAttributes())->toBe($original);
    $migration->up();
    DB::table('forecasts')->insert($attributes);
    $this->assertDatabaseCount('forecasts', 2);
});
