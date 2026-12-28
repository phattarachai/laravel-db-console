<?php

declare(strict_types=1);

use Illuminate\Support\Facades\DB;
use Illuminate\Testing\Fluent\AssertableJson;

use function Pest\Laravel\actingAs;

/*
 * An app with a database per tenant lists every tenant's connection. Only the
 * selected one may be opened, and one missing database is only its own problem.
 */

beforeEach(function (): void {
    $connection = config('database.connections.'.dcDriver());

    foreach (['tenant_a', 'tenant_b', 'tenant_c'] as $tenant) {
        config()->set("database.connections.{$tenant}", $connection);
    }

    config()->set('database.connections.tenant_missing', [...$connection, 'database' => 'dc_missing_database']);
    config()->set('db-console.connections', [
        'default' => [],
        'tenant_a' => ['label' => 'Tenant A'],
        'tenant_b' => [],
        'tenant_c' => [],
    ]);
});

afterEach(function (): void {
    foreach (['tenant_a', 'tenant_b', 'tenant_c', 'tenant_missing'] as $tenant) {
        DB::purge($tenant);
    }
});

/**
 * The tenant connections that hold an open PDO, i.e. a real server connection.
 *
 * @return list<string>
 */
function dcOpenTenants(): array
{
    return array_values(array_filter(
        array_keys(DB::getConnections()),
        fn (string $name): bool => str_starts_with($name, 'tenant_') && DB::connection($name)->getRawPdo() instanceof PDO,
    ));
}

it('opens no other connection when the default one is selected', function (): void {
    actingAs(dcUser())->get(route('db-console.index'))->assertOk();

    expect(dcOpenTenants())->toBe([]);
});

it('opens only the selected connection and lists the others by name', function (): void {
    actingAs(dcUser())
        ->get(route('db-console.index', ['conn' => 'tenant_b']))
        ->assertOk()
        ->assertInertia(fn ($page) => $page
            ->has('connections', 4)
            ->where('connection.key', 'tenant_b')
            ->has('connection.driver')
            ->has('connections.2.driver')
            ->where('connections.1.label', 'Tenant A')
            ->where('connections.1.mode', 'read')
            ->has('connections.1.database')
            ->missing('connections.1.driver')
            ->missing('connections.1.error')
            ->etc());

    expect(dcOpenTenants())->toBe(['tenant_b']);
});

it('opens the page when a database that is not selected is missing', function (): void {
    config()->set('db-console.connections.tenant_missing', []);

    actingAs(dcUser())
        ->get(route('db-console.index'))
        ->assertOk()
        ->assertInertia(fn ($page) => $page
            ->missing('fatal')
            ->where('schemas.0.name', dcSchema())
            ->where('connections.4.key', 'tenant_missing')
            ->etc());
});

it('shows a selected database that is missing as an error, not a broken page', function (): void {
    config()->set('db-console.connections.tenant_missing', ['label' => 'Gone']);

    actingAs(dcUser())
        ->get(route('db-console.index', ['conn' => 'tenant_missing']))
        ->assertOk()
        ->assertInertia(fn ($page) => $page
            ->where('fatal', 'Could not reach the database dc_missing_database.')
            ->where('schemas', [])
            ->where('connection.key', 'tenant_missing')
            ->where('connection.label', 'Gone')
            ->where('connections.4.error', 'Could not reach the database dc_missing_database.')
            ->missing('connections.1.error')
            ->etc());
});

it('answers every endpoint with a message when the database is missing', function (string $method, string $route, array $input): void {
    config()->set('db-console.connections.tenant_missing', ['mode' => 'write']);

    actingAs(dcUser())
        ->json($method, route($route), ['connection' => 'tenant_missing', ...$input])
        ->assertStatus(422)
        ->assertJson(fn (AssertableJson $json) => $json->where('message', 'Could not reach the database dc_missing_database.'));
})->with([
    'table' => ['GET', 'db-console.table', ['table' => 'dc_owners']],
    'rows' => ['POST', 'db-console.rows', ['table' => 'dc_owners']],
    'query' => ['POST', 'db-console.query', ['sql' => 'SELECT 1']],
    'explain' => ['POST', 'db-console.explain', ['sql' => 'SELECT 1']],
    'row' => ['POST', 'db-console.row', ['table' => 'dc_owners', 'action' => 'delete', 'pk' => ['id' => 1]]],
]);

it('keeps the driver message in the doctor, where the host is no secret', function (): void {
    config()->set('db-console.connections', ['tenant_missing' => []]);

    $this->artisan('db-console:doctor')
        ->expectsOutputToContain(dcIsMySql() ? 'Unknown database' : 'does not exist')
        ->assertFailed();
});
