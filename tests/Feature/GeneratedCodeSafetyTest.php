<?php

declare(strict_types=1);

use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\File;
use Illuminate\Support\Facades\Schema;
use Illuminate\Support\Str;

function generatedCodeCleanup(string $model, string $table): void
{
    File::delete([
        app_path("Models/{$model}.php"),
        app_path("Http/Controllers/{$model}Controller.php"),
        app_path("Http/Controllers/Api/{$model}Controller.php"),
        app_path("Http/Requests/Store{$model}Request.php"),
        app_path("Http/Requests/Update{$model}Request.php"),
        app_path("Http/Resources/{$model}Resource.php"),
        app_path("Policies/{$model}Policy.php"),
        database_path("factories/{$model}Factory.php"),
        base_path("tests/Feature/{$model}Test.php"),
        base_path("tests/Unit/{$model}UnitTest.php"),
    ]);
    File::delete(File::glob(database_path("migrations/*_create_{$table}_table.php")));
    File::deleteDirectory(resource_path('views/'.Str::snake($model)));
}

function generatedCodeMarker(): string
{
    return sys_get_temp_dir().'/turbomaker-generated-code-marker';
}

beforeEach(function (): void {
    config()->set('database.connections.generated_code', ['driver' => 'sqlite', 'database' => ':memory:', 'prefix' => '']);
    config()->set('database.default', 'generated_code');
    File::ensureDirectoryExists(resource_path('schemas'));
    File::delete(generatedCodeMarker());
});

afterEach(function (): void {
    generatedCodeCleanup('SafeInvoice', 'safe_invoices');
    generatedCodeCleanup('SafeNote', 'safe_notes');
    generatedCodeCleanup('SafeGuard', 'safe_guards');
    File::delete(File::glob(resource_path('schemas/safe_*.schema.yml')));
    File::deleteDirectory(base_path('escape-probe'));
    File::delete(generatedCodeMarker());
});

it('writes column defaults read from the database as string literals', function (): void {
    $payload = "draft'.\\file_put_contents(\\sys_get_temp_dir().'/turbomaker-generated-code-marker','x').'";
    Schema::create('safe_invoices', function ($table) use ($payload): void {
        $table->id();
        $table->string('status')->default($payload);
        $table->timestamps();
    });

    $this->artisan('turbo:schema import --table=safe_invoices')->assertExitCode(0);
    $this->artisan('turbo:make', ['name' => 'SafeInvoice', '--schema' => 'safe_invoice', '--api' => true])->assertExitCode(0);

    $migration = File::glob(database_path('migrations/*_create_safe_invoices_table.php'))[0];
    Schema::drop('safe_invoices');
    (require $migration)->up();

    $status = collect(Schema::getColumns('safe_invoices'))->firstWhere('name', 'status');

    expect(File::exists(generatedCodeMarker()))->toBeFalse()
        ->and($status['default'])->toBe("'".str_replace("'", "''", $payload)."'");
});

it('writes column names read from the database as string literals', function (): void {
    // No dot in the name: the schema builder splits column names on dots
    $column = "body',\\define('TURBOMAKER_GENERATED_COLUMN',1),'";
    DB::statement('create table "safe_notes" ("id" integer primary key autoincrement not null, "'.$column.'" varchar not null, "created_at" datetime, "updated_at" datetime)');

    $this->artisan('turbo:schema import --table=safe_notes')->assertExitCode(0);
    $this->artisan('turbo:make', ['name' => 'SafeNote', '--schema' => 'safe_note', '--api' => true])->assertExitCode(0);

    $migration = File::glob(database_path('migrations/*_create_safe_notes_table.php'))[0];
    Schema::drop('safe_notes');
    (require $migration)->up();

    require_once app_path('Models/SafeNote.php');
    $factory = File::get(database_path('factories/SafeNoteFactory.php'));

    expect(defined('TURBOMAKER_GENERATED_COLUMN'))->toBeFalse()
        ->and(Schema::hasColumn('safe_notes', $column))->toBeTrue()
        ->and((new App\Models\SafeNote())->getFillable())->toBe([$column])
        ->and(array_filter(token_get_all($factory), fn ($token): bool => is_array($token) && $token[1] === 'define'))->toBe([]);
});

it('refuses module names that are not PHP identifiers', function (string $name): void {
    $this->artisan('turbo:make', ['name' => $name, '--api' => true])
        ->expectsOutputToContain('Invalid module name')
        ->assertExitCode(1);

    expect(File::exists(base_path('escape-probe/Evil.php')))->toBeFalse()
        ->and(File::exists(app_path('Models/escape-probe')))->toBeFalse();
})->with([
    'traversal' => ['../../escape-probe/Evil'],
    'sub directory' => ['escape-probe/Evil'],
    'code' => ["Evil{} system('id'); class X"],
]);

it('refuses related model names that are not PHP identifiers', function (): void {
    $this->artisan('turbo:make', ['name' => 'SafeGuard', '--api' => true, '--belongs-to' => ["User::class); system('id'); //"]])
        ->expectsOutputToContain('Invalid related model name')
        ->assertExitCode(1);

    expect(File::exists(app_path('Models/SafeGuard.php')))->toBeFalse();
});

it('generates deny-by-default policies and route instructions behind auth', function (): void {
    $this->artisan('turbo:make', ['name' => 'SafeGuard', '--policies' => true])
        ->expectsOutputToContain("Route::resource('safe-guards', \\App\\Http\\Controllers\\SafeGuardController::class)->middleware('auth');")
        ->assertExitCode(0);

    $policy = File::get(app_path('Policies/SafeGuardPolicy.php'));

    expect(mb_substr_count($policy, 'return false;'))->toBe(5)
        ->and($policy)->not->toContain('return true;');
});

it('prints API route instructions behind auth:sanctum', function (): void {
    $this->artisan('turbo:api', ['name' => 'SafeGuard'])
        ->expectsOutputToContain("Route::apiResource('safe-guards', \\App\\Http\\Controllers\\Api\\SafeGuardController::class)->middleware('auth:sanctum');")
        ->assertExitCode(0);
});
