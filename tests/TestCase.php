<?php

namespace Goldnead\PreferenceCenter\Tests;

use Goldnead\BrandContext\Models\Brand;
use Goldnead\Leadhub\ServiceProvider as LeadhubServiceProvider;
use Goldnead\Marketing\ServiceProvider;
use Goldnead\PreferenceCenter\Tests\Fixtures\FixtureUser;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Routing\Middleware\SubstituteBindings;
use Illuminate\Support\Facades\Auth;

use function Orchestra\Testbench\load_migration_paths;

use Orchestra\Testbench\TestCase as OrchestraTestCase;
use Statamic\Providers\StatamicServiceProvider;
use Statamic\Statamic;

abstract class TestCase extends OrchestraTestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();

        $this->leereDateiNutzer();
        $this->giveTestbenchAComposerLock();

        // Das CP-Layout zieht Statamics eigenes Vite-Bundle, das in die
        // Testbench-Anwendung nie veröffentlicht wird.
        $this->withoutVite();

        // Statamic runs bootAddon() inside Statamic::booted callbacks that
        // orchestra/testbench never fires.
        $this->app->getProvider(LeadhubServiceProvider::class)?->bootAddon();
        $this->app->getProvider(ServiceProvider::class)?->bootAddon();
        $this->app->getProvider(\Goldnead\Notifications\ServiceProvider::class)?->bootAddon();
    }

    /**
     * Die Tabellen der Schwester-Addons.
     *
     * Dieser Haken, nicht setUp(), mit Absicht. Testbench führt RefreshDatabase
     * innerhalb von parent::setUp() aus; ein loadMigrationsFrom() danach sieht
     * die Datenbank schon migriert, migriert die Pfade für diesen einen Test
     * selbst und rollt sie im tearDown zurück. Der Rollback setzt das
     * „migriert“-Flag von RefreshDatabase zurück, und der NÄCHSTE Test macht
     * wieder ein komplettes migrate:fresh. Unter SQLite im Speicher fällt das
     * nicht auf, unter MySQL sind es Sekunden je Test. Hier registrierte Pfade
     * kommen nur zum einen migrate:fresh je Prozess dazu.
     *
     * load_migration_paths() statt loadMigrationsFrom(): ab dem zweiten Test
     * ist das Flag beim Aufruf schon gesetzt, und loadMigrationsFrom() würde
     * wieder migrieren und zurückrollen. Die Anwendung ist je Test neu, die
     * Pfade müssen also jedes Mal eingetragen, aber nie hier ausgeführt werden.
     */
    protected function defineDatabaseMigrations(): void
    {
        load_migration_paths($this->app, [
            __DIR__.'/../vendor/goldnead/statamic-leadhub/database/migrations',
            __DIR__.'/../vendor/goldnead/statamic-marketing/database/migrations',
            __DIR__.'/../vendor/goldnead/statamic-notifications/database/migrations',
        ]);
    }

    protected function getPackageProviders($app): array
    {
        return [
            // Das Control Panel ist Inertia. Testbench entdeckt keine Pakete
            // von selbst, und ohne diesen Provider fehlt das Makro
            // `Request::inertia()` — jeder CP-Aufruf stirbt dann an einer
            // Methode, die es in Wahrheit gibt. Gebraucht seit
            // tests/Feature/SettingsTest.php, das über das echte
            // CP-Formular speichert statt am Formular vorbei.
            \Inertia\ServiceProvider::class,
            StatamicServiceProvider::class,
            \Goldnead\BrandContext\ServiceProvider::class,
            \Goldnead\IdentityContracts\ServiceProvider::class,
            \Goldnead\Suppression\ServiceProvider::class,
            LeadhubServiceProvider::class,
            ServiceProvider::class,
            \Goldnead\Notifications\ServiceProvider::class,
            \Goldnead\PreferenceCenter\ServiceProvider::class,
        ];
    }

    /**
     * Die Blade-Ansichten des CP nennen die Fassade `Statamic` unqualifiziert.
     * Testbench registriert keine Aliase von selbst, und ohne diesen stirbt
     * jede CP-Ansicht an „Class Statamic not found" — in einer Ansicht des
     * Cores, weit weg von dem, was der Test eigentlich prüft.
     *
     * @return array<string, class-string>
     */
    protected function getPackageAliases($app): array
    {
        return ['Statamic' => Statamic::class];
    }

    /**
     * Statamic-Nutzer sind hier Dateien — und Dateien ueberleben den Testlauf.
     *
     * `statamic.users.repository` steht in dieser Suite auf `file`, und der
     * Treiber schreibt echte YAML-Dateien nach
     * vendor/orchestra/testbench-core/laravel/users. Die Datenbank wird
     * zwischen den Tests zurueckgesetzt, diese Dateien nicht: ein Nutzer, den
     * ein Test anlegt, existiert im naechsten Lauf immer noch.
     *
     * Das war lange folgenlos, weil kein Test Nutzer anlegte. Mit
     * TokenFindsTheAccountTest aendert sich das — und ein liegengebliebener
     * `jane@example.com` liess prompt drei fremde Tests umfallen, weil der
     * Token-Eingang nun ein Konto fand, wo die Fixture keins vorsah.
     *
     * Ein Test, der von der Reihenfolge frueherer Laeufe abhaengt, prueft
     * nicht mehr das, was in seinem Namen steht.
     */
    protected function leereDateiNutzer(): void
    {
        $verzeichnis = __DIR__.'/../vendor/orchestra/testbench-core/laravel/users';

        if (! is_dir($verzeichnis)) {
            return;
        }

        foreach (glob($verzeichnis.'/*.yaml') ?: [] as $datei) {
            @unlink($datei);
        }
    }

    protected function defineEnvironment($app): void
    {
        $app['config']->set('app.key', 'base64:'.base64_encode(random_bytes(32)));
        $app['config']->set('database.default', 'testing');
        $app['config']->set('database.connections.testing', $this->testingConnection());

        $app['config']->set('statamic.users.repository', 'file');
        $app['config']->set('mail.default', 'array');
        $app['config']->set('mail.from', ['address' => 'noreply@example.com', 'name' => 'Test']);

        $app['config']->set('leadhub.storage.driver', 'eloquent');
        $app['config']->set('marketing.storage.driver', 'eloquent');

        // Instant, so nothing in this suite waits on the enumeration floor.
        // The floor itself is measured in tests/Feature/MagicLinkTest.php, which
        // sets it back up for exactly that purpose.
        $app['config']->set('preference-center.magic_link.min_response_ms', 0);
    }

    /**
     * In-memory SQLite by default; `DB_DRIVER=mysql` points the identical suite
     * at a real server. SQLite has no InnoDB key limit and no utf8mb4 byte
     * arithmetic, which is exactly how a fully green suite in
     * statamic-notifications let an unbuildable index reach production.
     */
    protected function testingConnection(): array
    {
        if (env('DB_DRIVER', 'sqlite') !== 'mysql') {
            return ['driver' => 'sqlite', 'database' => ':memory:', 'prefix' => ''];
        }

        return [
            'driver' => 'mysql',
            'host' => env('DB_HOST', '127.0.0.1'),
            'port' => env('DB_PORT', '3306'),
            'database' => env('DB_DATABASE', 'preference_center_test'),
            'username' => env('DB_USERNAME', 'root'),
            'password' => env('DB_PASSWORD', ''),
            'charset' => 'utf8mb4',
            'collation' => 'utf8mb4_unicode_ci',
            'prefix' => '',
            'strict' => true,
        ];
    }

    /**
     * The addon's own routes, plus the stand-ins a sibling addon would mount.
     *
     * `SubstituteBindings` is not decoration: a `Route::bind()` another addon
     * registers applies to every route with that parameter name in every
     * installed package. Without the middleware here, a colliding parameter
     * name passes the whole suite and then 404s on a Hub that has both.
     */
    protected function defineRoutes($router): void
    {
        $router->middleware([
            'web',
            SubstituteBindings::class,
        ])->group(function ($router) {
            foreach (static::NAMES_A_SIBLING_MIGHT_USE as $name) {
                $router->get('sibling-probe/'.$name.'/{'.$name.'}', fn ($value) => (string) $value);
            }

            // The host's login form, stood in for. `actingAs()` cannot play this
            // part: it installs a user without ever firing `Login`, and the
            // event is the entire subject of `SessionFixationTest`. What matters
            // here is that a real `SessionGuard::login()` runs — including its
            // own session migration, which is why that test follows the cookie
            // the response hands back rather than the one it sent.
            $router->get('pc-test/sign-in', function () {
                Auth::login(
                    new FixtureUser([
                        'id' => 8100,
                        'email' => 'the-account@example.com',
                        'name' => 'The Account',
                    ])
                );

                return 'signed in';
            });
        });
    }

    /** @var list<string> */
    public const NAMES_A_SIBLING_MIGHT_USE = [
        'token', 'link', 'automation', 'rule', 'template', 'webhook', 'endpoint', 'handle', 'id', 'slug', 'record',
    ];

    /**
     * Statamics CP-Layout löst seine eigene Version aus
     * `base_path('composer.lock')` auf und wirft ohne eine. Die
     * Testbench-Anwendung hat keine, also leihen wir ihr unsere — sonst lässt
     * sich in diesem Paket überhaupt keine CP-Ansicht in einem Test bauen.
     */
    protected function giveTestbenchAComposerLock(): void
    {
        $target = base_path('composer.lock');

        if (file_exists($target)) {
            return;
        }

        $source = __DIR__.'/../composer.lock';

        if (file_exists($source)) {
            @copy($source, $target);
        }
    }

    protected function enableMultiBrand(): void
    {
        config()->set('brand-context.multi_brand', true);
    }

    protected function makeBrand(string $handle, ?string $name = null): Brand
    {
        return Brand::query()->firstOrCreate(
            ['handle' => $handle],
            ['name' => $name ?? ucfirst($handle)],
        );
    }

    protected function inBrand(string $handle, \Closure $callback): mixed
    {
        $previous = app('brand-context')->hasCurrent() ? app('brand-context')->current() : null;

        app('brand-context')->setCurrent($handle);

        try {
            return $callback();
        } finally {
            $previous ? app('brand-context')->setCurrent($previous) : app('brand-context')->forget();
        }
    }
}
