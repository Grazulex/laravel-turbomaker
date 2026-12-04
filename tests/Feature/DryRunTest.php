<?php

declare(strict_types=1);

use Grazulex\LaravelTurbomaker\Generators\ModuleGenerator;
use Illuminate\Support\Facades\File;

function dryRunPaths(string $name): array
{
    return [
        app_path("Models/{$name}.php"),
        app_path("Http/Controllers/{$name}Controller.php"),
        app_path("Http/Controllers/Api/{$name}Controller.php"),
        app_path("Http/Requests/Store{$name}Request.php"),
        app_path("Http/Requests/Update{$name}Request.php"),
        app_path("Http/Resources/{$name}Resource.php"),
        database_path("factories/{$name}Factory.php"),
        base_path("tests/Feature/{$name}Test.php"),
        base_path("tests/Unit/{$name}UnitTest.php"),
    ];
}

function cleanupDryRun(): void
{
    foreach (dryRunPaths('DryRunner') as $path) {
        File::delete(array_merge([$path], File::glob($path.'.*.bak')));
    }

    File::delete(File::glob(database_path('migrations/*_create_dry_runners_table.php')));
}

beforeEach(function (): void {
    config(['turbomaker.schemas.backup_on_generate' => false]);
    cleanupDryRun();
});

afterEach(function (): void {
    cleanupDryRun();
});

it('lists the files turbo:make would create without writing anything', function (): void {
    $this->artisan('turbo:make', ['name' => 'DryRunner', '--api' => true, '--dry-run' => true])
        ->expectsOutputToContain('Dry run: no file has been written.')
        ->expectsOutputToContain('app/Models/DryRunner.php')
        ->expectsOutputToContain('app/Http/Controllers/Api/DryRunnerController.php')
        ->expectsOutputToContain('Summary: ')
        ->doesntExpectOutputToContain('generated successfully')
        ->assertExitCode(0);

    foreach (dryRunPaths('DryRunner') as $path) {
        expect(File::exists($path))->toBeFalse();
    }

    expect(File::glob(database_path('migrations/*_create_dry_runners_table.php')))->toBeEmpty();
});

it('reports existing files and leaves them untouched with turbo:make --dry-run', function (): void {
    $modelPath = app_path('Models/DryRunner.php');
    File::ensureDirectoryExists(dirname($modelPath));
    File::put($modelPath, '<?php // edited by hand');

    $this->artisan('turbo:make', ['name' => 'DryRunner', '--api' => true, '--dry-run' => true])
        ->expectsOutputToContain('already existing')
        ->expectsOutputToContain('Use --force to overwrite them.')
        ->assertExitCode(0);

    expect(File::get($modelPath))->toBe('<?php // edited by hand')
        ->and(File::exists(app_path('Http/Resources/DryRunnerResource.php')))->toBeFalse();
});

it('reports files that would be overwritten with --force --dry-run', function (): void {
    config(['turbomaker.schemas.backup_on_generate' => true]);

    $modelPath = app_path('Models/DryRunner.php');
    File::ensureDirectoryExists(dirname($modelPath));
    File::put($modelPath, '<?php // edited by hand');

    $this->artisan('turbo:make', ['name' => 'DryRunner', '--api' => true, '--force' => true, '--dry-run' => true])
        ->expectsOutputToContain('1 to overwrite')
        ->doesntExpectOutputToContain('Use --force to overwrite them.')
        ->assertExitCode(0);

    expect(File::get($modelPath))->toBe('<?php // edited by hand')
        ->and(File::glob($modelPath.'.*.bak'))->toBeEmpty();
});

it('lists the files turbo:api would create without writing anything', function (): void {
    $this->artisan('turbo:api', ['name' => 'DryRunner', '--dry-run' => true])
        ->expectsOutputToContain('Dry run: no file has been written.')
        ->expectsOutputToContain('app/Http/Controllers/Api/DryRunnerController.php')
        ->doesntExpectOutputToContain('generated successfully')
        ->assertExitCode(0);

    foreach (dryRunPaths('DryRunner') as $path) {
        expect(File::exists($path))->toBeFalse();
    }
});

it('fails on an invalid module name with --dry-run', function (): void {
    $this->artisan('turbo:make', ['name' => '../Evil', '--dry-run' => true])
        ->assertExitCode(1);
});

it('gives each planned file a status', function (): void {
    $generator = new ModuleGenerator();

    $resourcePath = app_path('Http/Resources/DryRunnerResource.php');
    File::ensureDirectoryExists(dirname($resourcePath));
    File::put($resourcePath, '<?php // edited by hand');

    $statuses = function (array $plan): array {
        $result = [];
        foreach ($plan as $files) {
            foreach ($files as $file) {
                $result[$file['path']] = $file['status'];
            }
        }

        return $result;
    };

    $plan = $statuses($generator->plan('DryRunner', ['api_only' => true]));

    expect($plan[$resourcePath])->toBe(ModuleGenerator::PLAN_EXISTS)
        ->and($plan[app_path('Models/DryRunner.php')])->toBe(ModuleGenerator::PLAN_CREATE)
        ->and($plan)->not->toHaveKey(app_path('Http/Controllers/DryRunnerController.php'));

    $forced = $statuses($generator->plan('DryRunner', ['api_only' => true, 'force' => true]));

    expect($forced[$resourcePath])->toBe(ModuleGenerator::PLAN_OVERWRITE)
        ->and(File::get($resourcePath))->toBe('<?php // edited by hand')
        ->and(File::exists(app_path('Models/DryRunner.php')))->toBeFalse();
});
