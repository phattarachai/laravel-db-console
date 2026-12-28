<?php

declare(strict_types=1);

namespace Phattarachai\DbConsole\Http\Controllers;

use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Routing\Controller;
use Inertia\Inertia;
use Inertia\Response;
use PDOException;
use Phattarachai\DbConsole\Exceptions\SqlGuardException;
use Phattarachai\DbConsole\Exceptions\UnsupportedDriverException;
use Phattarachai\DbConsole\Support\ConfirmToken;
use Phattarachai\DbConsole\Support\Connection;
use Phattarachai\DbConsole\Support\FavoriteStore;
use Phattarachai\DbConsole\Support\QueryStore;
use Phattarachai\DbConsole\Support\RowReader;
use Phattarachai\DbConsole\Support\RowWriter;
use Phattarachai\DbConsole\Support\SchemaInspector;
use Phattarachai\DbConsole\Support\SqlRunner;

/**
 * The whole console. Serves live Postgres / MySQL / MariaDB introspection, runs guarded SQL, edits
 * single rows, and owns the saved/history/share endpoints.
 *
 * Endpoint URLs are handed to the page as props rather than resolved in JS, so
 * the module carries no Laravel coupling and the host needs no generated route
 * helpers.
 */
final class DbConsoleController extends Controller
{
    public function __construct(
        private readonly QueryStore $store,
        private readonly FavoriteStore $favorites,
        private readonly ConfirmToken $confirm,
    ) {}

    public function index(Request $request): Response
    {
        return Inertia::render('DbConsole', $this->payload($request->query('conn')));
    }

    public function shared(Request $request, string $token): Response
    {
        $share = $this->store->resolveShare($token);

        return Inertia::render('DbConsole', [
            ...$this->payload($share['connection'] ?? $request->query('conn')),
            'shared' => $share === null
                ? ['expired' => true, 'sql' => null]
                : ['expired' => false, 'sql' => $share['sql']],
        ]);
    }

    /**
     * One table in full — columns, indexes, foreign keys and the row sample the
     * grid renders. Split out of the page payload so opening the console costs a
     * handful of queries instead of six per table in the schema.
     */
    public function table(Request $request): JsonResponse
    {
        $validated = $request->validate([
            'schema' => ['nullable', 'string'],
            'table' => ['required', 'string'],
        ]);

        try {
            $connection = $this->connection($request);
            $schema = (string) ($validated['schema'] ?? $connection->schemas[0] ?? 'public');

            return response()->json(new SchemaInspector($connection)->details($schema, $validated['table']));
        } catch (SqlGuardException|UnsupportedDriverException $exception) {
            return response()->json(['message' => $exception->getMessage()], 422);
        }
    }

    /**
     * A filtered, sorted, paginated slice of one table — the grid's data feed
     * once the viewer moves past the first sample or narrows it. Filters arrive
     * as structured conditions and are compiled server-side; see {@see RowReader}.
     */
    public function rows(Request $request): JsonResponse
    {
        $validated = $request->validate([
            'schema' => ['nullable', 'string'],
            'table' => ['required', 'string'],
            'filters' => ['nullable', 'array'],
            'filters.*.column' => ['required', 'string'],
            'filters.*.operator' => ['required', 'string'],
            'search' => ['nullable', 'string'],
            'sort' => ['nullable', 'array'],
            'sort.column' => ['required_with:sort', 'string'],
            'sort.dir' => ['nullable', 'in:asc,desc'],
            'page' => ['nullable', 'integer', 'min:1'],
            'perPage' => ['nullable', 'integer', 'min:1'],
        ]);

        try {
            $connection = $this->connection($request);
            $schema = (string) ($validated['schema'] ?? $connection->schemas[0] ?? 'public');
            $reader = new RowReader($connection, new SchemaInspector($connection));

            return response()->json($reader->page(
                $schema,
                $validated['table'],
                (array) $request->input('filters', []),
                $request->input('search'),
                $request->input('sort'),
                (int) ($validated['page'] ?? 1),
                (int) ($validated['perPage'] ?? $connection->sampleRows),
            ));
        } catch (SqlGuardException|UnsupportedDriverException $exception) {
            return response()->json(['message' => $exception->getMessage()], 422);
        }
    }

    /**
     * Star or unstar a table for the current owner.
     */
    public function favorite(Request $request): JsonResponse
    {
        $validated = $request->validate([
            'schema' => ['nullable', 'string'],
            'table' => ['required', 'string'],
        ]);

        try {
            $connection = $this->connection($request);
            $schema = (string) ($validated['schema'] ?? $connection->schemas[0] ?? 'public');

            $this->favorites->toggle($connection->key, $schema, $validated['table']);

            return response()->json(['favorites' => $this->favorites->all($connection->key)]);
        } catch (UnsupportedDriverException $exception) {
            return response()->json(['message' => $exception->getMessage()], 422);
        }
    }

    /**
     * Run one statement. A write on a `confirm_writes` connection answers 409
     * with a single-use token first; the same POST replayed with the token runs.
     */
    public function query(Request $request): JsonResponse
    {
        $sql = (string) $request->input('sql', '');

        try {
            $connection = $this->connection($request);
            $runner = new SqlRunner($connection);

            if ($this->needsConfirmation($connection, $sql)) {
                return $this->confirmationRequired($connection, $sql);
            }

            $result = $runner->run($sql);

            $rows = isset($result['rows'])
                ? count($result['rows'])
                : ($result['rowsAffected'] ?? null);

            $this->store->record($connection->key, $sql, $rows, (int) $result['elapsedMs'], 'ok');

            return response()->json($result);
        } catch (SqlGuardException $exception) {
            $this->store->record((string) $request->input('connection', 'default'), $sql, rows: null, elapsedMs: 0, status: 'rejected');

            return response()->json(['message' => $exception->getMessage()], 422);
        } catch (UnsupportedDriverException $exception) {
            return response()->json(['message' => $exception->getMessage()], 422);
        }
    }

    public function explain(Request $request): JsonResponse
    {
        abort_unless((bool) config('db-console.explain', default: true), 404);

        try {
            return response()->json(new SqlRunner($this->connection($request))->explain((string) $request->input('sql', '')));
        } catch (SqlGuardException|UnsupportedDriverException $exception) {
            return response()->json(['message' => $exception->getMessage()], 422);
        }
    }

    /**
     * Create, update, or delete exactly one row, behind the same confirmation
     * handshake as a written statement. A delete always confirms, whatever
     * `confirm_writes` says: it is irreversible and a single click away.
     */
    public function row(Request $request): JsonResponse
    {
        $validated = $request->validate([
            'schema' => ['nullable', 'string'],
            'table' => ['required', 'string'],
            'action' => ['required', 'in:create,update,delete'],
            'pk' => ['array'],
            'values' => ['array'],
        ]);

        try {
            $connection = $this->connection($request);
            $writer = new RowWriter($connection, new SchemaInspector($connection));

            $schema = (string) ($validated['schema'] ?? $connection->schemas[0] ?? 'public');
            $pk = (array) ($validated['pk'] ?? []);
            $values = (array) ($validated['values'] ?? []);

            $preview = $writer->preview($schema, $validated['table'], $validated['action'], $pk, $values);

            $needsConfirmation = $connection->confirmWrites || $validated['action'] === 'delete';

            if ($needsConfirmation && ! $this->confirm->consume($request->input('confirm_token'), $connection->key, $preview)) {
                return response()->json([
                    'confirm' => [
                        'token' => $this->confirm->issue($connection->key, $preview),
                        'statement' => $preview,
                    ],
                ], 409);
            }

            $result = $writer->apply($schema, $validated['table'], $validated['action'], $pk, $values);

            $this->store->record($connection->key, $result['sql'], $result['affected'], 0, 'ok');

            return response()->json($result);
        } catch (SqlGuardException|UnsupportedDriverException $exception) {
            return response()->json(['message' => $exception->getMessage()], 422);
        }
    }

    public function share(Request $request): JsonResponse
    {
        try {
            $connection = $this->connection($request);
            $token = $this->store->share($connection->key, (string) $request->input('sql', ''));

            return response()->json(['url' => route('db-console.shared', $token)]);
        } catch (SqlGuardException|UnsupportedDriverException $exception) {
            return response()->json(['message' => $exception->getMessage()], 422);
        }
    }

    public function storeSaved(Request $request): JsonResponse
    {
        $validated = $request->validate([
            'sql' => ['required', 'string'],
            'name' => ['required', 'string', 'max:255'],
        ]);

        return response()->json($this->store->save(
            (string) $request->input('connection', 'default'),
            $validated['sql'],
            $validated['name'],
        ));
    }

    public function destroySaved(int $saved): JsonResponse
    {
        return response()->json(['deleted' => $this->store->forget($saved)]);
    }

    /**
     * The Inertia payload. Introspection failures for one connection render in
     * place of the tree instead of breaking the page.
     *
     * @return array<string, mixed>
     */
    private function payload(?string $key): array
    {
        $active = $this->resolveActive($key);
        $connections = $this->connectionPayloads($active['payload']);

        $base = [
            'connections' => $connections,
            'connection' => $active['payload'] ?? $connections[0] ?? null,
            'endpoints' => [
                'query' => route('db-console.query'),
                'explain' => route('db-console.explain'),
                'row' => route('db-console.row'),
                'share' => route('db-console.share'),
                'saved' => route('db-console.saved.store'),
                'index' => route('db-console.index'),
                'table' => route('db-console.table'),
                'rows' => route('db-console.rows'),
                'favorite' => route('db-console.favorite'),
            ],
            'brand' => config('db-console.brand'),
            'strings' => trans('db-console::ui'),
            'features' => [
                'explain' => (bool) config('db-console.explain', default: true),
                'share' => (bool) config('db-console.share.enabled', default: true),
                'rowEdit' => $active['connection']?->isWritable() ?? false,
            ],
            'sql' => [
                'defaultQuery' => '',
                'saved' => $this->store->saved(),
                'history' => $this->store->history(),
            ],
        ];

        if ($active['connection'] === null) {
            return [...$base, 'schemas' => [], 'favorites' => [], 'fatal' => $active['error']];
        }

        try {
            $schemas = new SchemaInspector($active['connection'])->tree();
        } catch (PDOException $exception) {
            return [
                ...$base,
                'schemas' => [],
                'favorites' => [],
                'fatal' => $active['connection']->unreachable($exception)->getMessage(),
            ];
        }

        return [
            ...$base,
            'schemas' => $schemas,
            'favorites' => $this->favorites->all($active['connection']->key),
        ];
    }

    /**
     * Every configured connection for the menu. Only the active one has been
     * opened, so only it carries `driver` and `dialect`; the rest are listed from
     * config and are never connected to.
     *
     * @param  array<string, mixed>|null  $active
     * @return list<array<string, mixed>>
     */
    private function connectionPayloads(?array $active): array
    {
        $payloads = [];

        foreach (array_keys((array) config('db-console.connections', ['default' => []])) as $key) {
            if ($active !== null && $active['key'] === (string) $key) {
                $payloads[] = $active;

                continue;
            }

            try {
                $payloads[] = Connection::resolve((string) $key)->identity();
            } catch (UnsupportedDriverException $exception) {
                $payloads[] = [
                    'key' => (string) $key,
                    'label' => (string) (config("db-console.connections.{$key}.label") ?? $key),
                    'error' => $exception->getMessage(),
                ];
            }
        }

        return $payloads;
    }

    /**
     * The one connection the page opens. When its database cannot be reached the
     * payload still names it, so the toolbar shows which one failed and the
     * viewer can switch away.
     *
     * @return array{connection: Connection|null, payload: array<string, mixed>|null, error: string|null}
     */
    private function resolveActive(?string $key): array
    {
        try {
            $connection = Connection::resolve($key !== null && $key !== '' ? $key : null);
        } catch (UnsupportedDriverException $exception) {
            return ['connection' => null, 'payload' => null, 'error' => $exception->getMessage()];
        }

        try {
            return ['connection' => $connection, 'payload' => $connection->payload(), 'error' => null];
        } catch (UnsupportedDriverException $exception) {
            return ['connection' => null, 'payload' => null, 'error' => $exception->getMessage()];
        } catch (SqlGuardException $exception) {
            return [
                'connection' => null,
                'payload' => [...$connection->identity(), 'error' => $exception->getMessage()],
                'error' => $exception->getMessage(),
            ];
        }
    }

    private function connection(Request $request): Connection
    {
        $key = $request->input('connection');

        return Connection::resolve(is_string($key) && $key !== '' ? $key : null);
    }

    private function needsConfirmation(Connection $connection, string $sql): bool
    {
        if (! $connection->confirmWrites || ! $connection->isWritable()) {
            return false;
        }

        return new SqlRunner($connection)->kind($sql) === 'write'
            && ! $this->confirm->consume(request()->input('confirm_token'), $connection->key, $sql);
    }

    private function confirmationRequired(Connection $connection, string $sql): JsonResponse
    {
        return response()->json([
            'confirm' => [
                'token' => $this->confirm->issue($connection->key, $sql),
                'statement' => $sql,
            ],
        ], 409);
    }
}
