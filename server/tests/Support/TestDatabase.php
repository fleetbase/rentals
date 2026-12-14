<?php

namespace Fleetbase\Rentals\Tests\Support;

use Illuminate\Container\Container;
use Illuminate\Database\Capsule\Manager as Capsule;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Events\Dispatcher;
use Illuminate\Support\Facades\Facade;
use Illuminate\Translation\ArrayLoader;
use Illuminate\Translation\Translator;
use Illuminate\Validation\DatabasePresenceVerifier;
use Illuminate\Validation\Factory as ValidationFactory;

/**
 * A SQLite database built from the package's real migrations, plus stand-ins for the core
 * and Fleet-Ops tables Rentals reads (settings, vehicles). Each boot starts empty.
 */
class TestDatabase
{
    public const COMPANY = 'company-rentals-test';

    /** Whether this run has built the MySQL schema yet. */
    protected static bool $mysqlBuilt = false;

    public static function boot(?array $connection = null): Capsule
    {
        $container = Container::getInstance();
        $capsule   = new Capsule($container);
        $connection ??= ['driver' => 'sqlite', 'database' => tempnam(sys_get_temp_dir(), 'rentals-test-'), 'prefix' => '', 'foreign_key_constraints' => true];

        foreach (['testing', 'mysql'] as $name) {
            $capsule->addConnection($connection, $name);
        }

        // Core models (File, User) use the "mysql" connection and Rentals the default one. In the
        // API both are one connection; here they share one handle, so a core row written inside a
        // Rentals transaction joins it instead of waiting on its lock.
        $shared = fn () => $capsule->getConnection('testing')->getPdo();
        $capsule->getConnection('mysql')->setPdo($shared)->setReadPdo($shared);

        $dispatcher = new Dispatcher($container);
        $capsule->setEventDispatcher($dispatcher);
        Model::setEventDispatcher($dispatcher);
        Model::clearBootedModels();
        $capsule->setAsGlobal();
        $capsule->bootEloquent();
        $capsule->getDatabaseManager()->setDefaultConnection('testing');

        $container->instance('db', $capsule->getDatabaseManager());
        $container->bind('db.schema', fn () => $capsule->getConnection('testing')->getSchemaBuilder());
        $container->instance('events', $dispatcher);
        $container->instance(\Illuminate\Routing\Redirector::class, (new \ReflectionClass(\Illuminate\Routing\Redirector::class))->newInstanceWithoutConstructor());

        $validator = new ValidationFactory(new Translator(new ArrayLoader(), 'en'), $container);
        $validator->setPresenceVerifier(new DatabasePresenceVerifier($capsule->getDatabaseManager()));
        $container->instance('validator', $validator);

        Facade::setFacadeApplication($container);
        Facade::clearResolvedInstances();
        $container->instance('request', \Illuminate\Http\Request::create('/'));
        $container->bind(\Fleetbase\Support\ActionMapper::class, SchemaActionMapper::class);
        // Identity numbers are encrypted by the model.
        $container->instance('encrypter', new \Illuminate\Encryption\Encrypter(str_repeat('k', 32), 'AES-256-CBC'));

        session(['company' => static::COMPANY, 'user' => 'user-rentals-test']);

        if ($container->bound('config')) {
            $container->make('config')->set([
                'auth.defaults.guard'                       => 'sanctum',
                'auth.guards.sanctum'                       => ['driver' => 'sanctum'],
                'permission.table_names.permissions'        => 'permissions',
                'permission.table_names.roles'              => 'roles',
                'permission.column_names.model_morph_key'   => 'model_uuid',
                'permission.cache.key'                      => 'spatie.permission.cache',
                // Core files log their own changes; the rentals tests read only what Rentals logs.
                'activitylog.enabled'                       => false,
                'activitylog.table_name'                    => 'activity',
            ]);
            $container->instance(\Illuminate\Contracts\Config\Repository::class, $container->make('config'));
        }

        static::expand();

        // MySQL schema changes are slow: build the schema once per run, then empty it.
        if ($connection['driver'] !== 'sqlite' && static::$mysqlBuilt) {
            static::truncateAllTables($capsule);

            return $capsule;
        }

        if ($connection['driver'] !== 'sqlite') {
            static::dropAllTables($capsule);
            static::$mysqlBuilt = true;
        }
        static::createHostTables($capsule);
        static::migrate();

        return $capsule;
    }

    /**
     * The MySQL database named by the RENTALS_TEST_MYSQL_* variables, or null when they are not set.
     * Point them at a throwaway server: every boot drops all of its tables.
     *
     * @return array<string, mixed>|null
     */
    public static function mysqlConnection(): ?array
    {
        $host = getenv('RENTALS_TEST_MYSQL_HOST');
        if (!$host) {
            return null;
        }

        return [
            'driver'    => 'mysql',
            'host'      => $host,
            'port'      => getenv('RENTALS_TEST_MYSQL_PORT') ?: '3306',
            'database'  => getenv('RENTALS_TEST_MYSQL_DATABASE') ?: 'rentals_test',
            'username'  => getenv('RENTALS_TEST_MYSQL_USERNAME') ?: 'root',
            'password'  => getenv('RENTALS_TEST_MYSQL_PASSWORD') ?: '',
            'charset'   => 'utf8mb4',
            'collation' => 'utf8mb4_unicode_ci',
            'prefix'    => '',
            'strict'    => true,
        ];
    }

    /** Start a MySQL test database from nothing. */
    protected static function dropAllTables(Capsule $capsule): void
    {
        $schema = $capsule->getConnection('testing')->getSchemaBuilder();
        $schema->disableForeignKeyConstraints();
        foreach ($capsule->getConnection('testing')->select('SHOW TABLES') as $row) {
            $schema->drop(array_values((array) $row)[0]);
        }
        $schema->enableForeignKeyConstraints();
    }

    protected static function truncateAllTables(Capsule $capsule): void
    {
        $connection = $capsule->getConnection('testing');
        $connection->getSchemaBuilder()->disableForeignKeyConstraints();
        foreach ($connection->select('SHOW TABLES') as $row) {
            $connection->table(array_values((array) $row)[0])->truncate();
        }
        $connection->getSchemaBuilder()->enableForeignKeyConstraints();
    }

    /** Attach core's request, builder and helper expansions, as the core provider does. */
    public static function expand(): void
    {
        static $done = false;
        if ($done) {
            return;
        }

        foreach (['Arr', 'Str', 'Carbon', 'Request', 'Builder'] as $name) {
            $class  = 'Fleetbase\\Expansions\\' . $name;
            $target = $class::target();
            if (!class_exists($target)) {
                continue;
            }

            try {
                $target::expand(new $class());
            } catch (\Throwable) {
                $target::mixin(new $class());
            }
        }

        $done = true;
    }

    /** Run every migration of the package, in order. */
    public static function migrate(): void
    {
        foreach (static::migrations() as $file) {
            (require $file)->up();
        }
    }

    /** Roll every migration back, newest first. */
    public static function rollback(): void
    {
        foreach (array_reverse(static::migrations()) as $file) {
            (require $file)->down();
        }
    }

    /** @return array<int, string> */
    public static function migrations(): array
    {
        $files = glob(__DIR__ . '/../../migrations/*.php') ?: [];
        sort($files);

        return $files;
    }

    /**
     * A console (internal) request to a Rentals route, made the current request.
     *
     * @param array<string, mixed>  $input
     * @param array<string, string> $parameters route parameters, e.g. ['id' => ...]
     * @param string|null           $action     the controller action, e.g. RatePlanController::class . '@updateRecord'
     */
    public static function request(string $method, string $uri, array $input = [], array $parameters = [], ?string $action = null): \Illuminate\Http\Request
    {
        $request = \Illuminate\Http\Request::create('/' . ltrim($uri, '/'), $method, $input);
        $route   = new \Illuminate\Routing\Route($method, ltrim($uri, '/'), $action ? ['uses' => $action, 'controller' => $action] : []);
        $route->setContainer(Container::getInstance());
        $route->parameters = $parameters;
        if ($action) {
            $route->controller = Container::getInstance()->make(explode('@', $action)[0]);
        }
        $request->setRouteResolver(fn () => $route);
        Container::getInstance()->instance('request', $request);

        return $request;
    }

    /** A Fleet-Ops contact row: a customer unless the attributes say otherwise. */
    public static function contact(array $attributes = []): string
    {
        $uuid = $attributes['uuid'] ?? 'contact-' . bin2hex(random_bytes(4));
        Capsule::table('contacts')->insert(array_merge([
            'uuid'         => $uuid,
            'public_id'    => 'contact_' . substr($uuid, -6),
            'company_uuid' => static::COMPANY,
            'name'         => 'Ada Lovelace',
            'email'        => 'ada@example.test',
            'phone'        => '+6590000000',
            'type'         => 'customer',
        ], $attributes));

        return $uuid;
    }

    /** A Fleet-Ops vendor row. */
    public static function vendor(array $attributes = []): string
    {
        $uuid = $attributes['uuid'] ?? 'vendor-' . bin2hex(random_bytes(4));
        Capsule::table('vendors')->insert(array_merge([
            'uuid'         => $uuid,
            'public_id'    => 'vendor_' . substr($uuid, -6),
            'company_uuid' => static::COMPANY,
            'name'         => 'Analytical Engines Ltd',
            'email'        => 'fleet@engines.test',
        ], $attributes));

        return $uuid;
    }

    /** The test company, by name and time zone. */
    public static function company(array $attributes = []): string
    {
        Capsule::table('companies')->insert(array_merge([
            'uuid'     => static::COMPANY,
            'name'     => 'Lovelace Car Hire',
            'timezone' => 'Asia/Singapore',
        ], $attributes));

        return static::COMPANY;
    }

    /** A user row, for names shown as the person who did something. */
    public static function user(array $attributes = []): string
    {
        $uuid = $attributes['uuid'] ?? 'user-rentals-test';
        Capsule::table('users')->insert(array_merge(['uuid' => $uuid, 'company_uuid' => static::COMPANY, 'name' => 'Grace Hopper'], $attributes));

        return $uuid;
    }

    /** A Fleet-Ops vehicle row. */
    public static function vehicle(array $attributes = []): string
    {
        $uuid = $attributes['uuid'] ?? 'vehicle-' . bin2hex(random_bytes(4));

        Capsule::table('vehicles')->insert(array_merge([
            'uuid'         => $uuid,
            'public_id'    => 'vehicle_' . substr($uuid, -6),
            'company_uuid' => static::COMPANY,
            'name'         => 'Toyota Corolla',
            'plate_number' => 'ABC 123',
            'make'         => 'Toyota',
            'model'        => 'Corolla',
            'year'         => '2024',
            'status'       => 'available',
        ], $attributes));

        return $uuid;
    }

    protected static function createHostTables(Capsule $capsule): void
    {
        $schema = $capsule->getConnection('testing')->getSchemaBuilder();

        // Read for the company name and time zone on agreements and emails.
        $schema->create('companies', function (Blueprint $table) {
            $table->increments('id');
            $table->string('uuid')->unique();
            $table->string('public_id')->nullable();
            $table->string('name')->nullable();
            $table->string('timezone')->nullable();
            $table->string('currency')->nullable();
            $table->json('options')->nullable();
            $table->json('meta')->nullable();
            $table->softDeletes();
            $table->timestamps();
        });

        $schema->create('settings', function (Blueprint $table) {
            $table->increments('id');
            $table->string('key')->unique();
            $table->text('value')->nullable();
            $table->timestamps();
        });

        // The core user lookup reads this when it records who changed a row.
        $schema->create('users', function (Blueprint $table) {
            $table->increments('id');
            $table->string('uuid')->unique();
            $table->string('public_id')->nullable();
            $table->string('company_uuid')->nullable();
            $table->string('name')->nullable();
            $table->softDeletes();
            $table->timestamps();
        });

        // Read by the core permission lookup; empty, so no resource is guarded in tests.
        $schema->create('permissions', function (Blueprint $table) {
            $table->string('id')->primary();
            $table->string('name');
            $table->string('guard_name')->nullable();
            $table->timestamps();
        });
        $schema->create('directives', function (Blueprint $table) {
            $table->increments('id');
            $table->string('uuid')->nullable();
            $table->string('permission_uuid')->nullable();
            $table->string('subject_type')->nullable();
            $table->string('subject_uuid')->nullable();
            $table->text('rules')->nullable();
            $table->softDeletes();
            $table->timestamps();
        });

        foreach (['contacts', 'vendors'] as $name) {
            $schema->create($name, function (Blueprint $table) {
                $table->increments('id');
                $table->string('uuid')->unique();
                $table->string('public_id')->nullable();
                $table->string('internal_id')->nullable();
                $table->string('company_uuid')->nullable();
                $table->string('place_uuid')->nullable();
                $table->string('name')->nullable();
                $table->string('email')->nullable();
                $table->string('phone')->nullable();
                $table->string('type')->nullable();
                $table->string('slug')->nullable();
                $table->json('meta')->nullable();
                $table->softDeletes();
                $table->timestamps();
            });
        }

        $schema->create('places', function (Blueprint $table) {
            $table->increments('id');
            $table->string('uuid')->unique();
            $table->string('company_uuid')->nullable();
            $table->string('name')->nullable();
            $table->softDeletes();
            $table->timestamps();
        });

        $schema->create('files', function (Blueprint $table) {
            $table->increments('id');
            $table->string('uuid')->unique();
            $table->string('public_id')->nullable();
            $table->string('company_uuid')->nullable();
            $table->string('uploader_uuid')->nullable();
            $table->string('subject_uuid')->nullable();
            $table->string('subject_type')->nullable();
            $table->string('disk')->nullable();
            $table->string('path')->nullable();
            $table->string('bucket')->nullable();
            $table->string('folder')->nullable();
            $table->string('etag')->nullable();
            $table->string('original_filename')->nullable();
            $table->string('type')->nullable();
            $table->string('content_type')->nullable();
            $table->unsignedBigInteger('file_size')->nullable();
            $table->string('slug')->nullable();
            $table->string('caption')->nullable();
            $table->json('meta')->nullable();
            $table->softDeletes();
            $table->timestamps();
        });

        $schema->create('activity', function (Blueprint $table) {
            $table->increments('id');
            $table->string('uuid')->nullable();
            $table->string('log_name')->nullable();
            $table->text('description');
            $table->string('company_id')->nullable();
            $table->string('subject_id')->nullable();
            $table->string('subject_type')->nullable();
            $table->string('event')->nullable();
            $table->string('causer_id')->nullable();
            $table->string('causer_type')->nullable();
            $table->json('properties')->nullable();
            $table->string('batch_uuid')->nullable();
            $table->timestamps();
        });

        $schema->create('vehicles', function (Blueprint $table) {
            $table->increments('id');
            $table->string('uuid')->unique();
            $table->string('public_id')->nullable();
            $table->string('company_uuid')->nullable();
            $table->string('name')->nullable();
            $table->string('display_name')->nullable();
            $table->string('plate_number')->nullable();
            $table->string('make')->nullable();
            $table->string('model')->nullable();
            $table->string('year')->nullable();
            $table->string('status')->nullable();
            $table->unsignedBigInteger('odometer')->nullable();
            $table->string('photo_uuid')->nullable();
            $table->json('meta')->nullable();
            $table->softDeletes();
            $table->timestamps();
        });
    }
}
