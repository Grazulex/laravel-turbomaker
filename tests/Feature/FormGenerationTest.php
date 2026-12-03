<?php

declare(strict_types=1);

use Grazulex\LaravelTurbomaker\Generators\ModuleGenerator;
use Illuminate\Support\Facades\Blade;
use Illuminate\Support\Facades\File;
use Illuminate\Support\ViewErrorBag;

function formProbeView(string $view): string
{
    return resource_path("views/form_probe/{$view}.blade.php");
}

function formProbeSchema(): void
{
    File::ensureDirectoryExists(resource_path('schemas'));
    File::put(resource_path('schemas/form_probe.schema.yml'), <<<'YAML'
fields:
  title:
    type: string
    length: 120
  body:
    type: text
    nullable: true
  price:
    type: decimal
    precision: 8
    scale: 2
  stock:
    type: integer
    default: 0
  is_active:
    type: boolean
    default: true
  published_on:
    type: date
    nullable: true

options:
  table: form_probes
YAML);
}

function formProbeCleanup(): void
{
    File::delete([
        app_path('Models/FormProbe.php'),
        app_path('Http/Controllers/FormProbeController.php'),
        app_path('Http/Controllers/Api/FormProbeController.php'),
        app_path('Http/Requests/StoreFormProbeRequest.php'),
        app_path('Http/Requests/UpdateFormProbeRequest.php'),
        app_path('Http/Resources/FormProbeResource.php'),
        database_path('factories/FormProbeFactory.php'),
        base_path('tests/Feature/FormProbeTest.php'),
        base_path('tests/Unit/FormProbeUnitTest.php'),
        resource_path('schemas/form_probe.schema.yml'),
        resource_path('stubs/turbomaker/view.form.stub'),
    ]);
    File::delete(File::glob(database_path('migrations/*_create_form_probes_table.php')));
    File::deleteDirectory(resource_path('views/form_probe'));

    foreach ([resource_path('stubs/turbomaker'), resource_path('stubs')] as $directory) {
        if (File::isDirectory($directory) && File::isEmptyDirectory($directory)) {
            File::deleteDirectory($directory);
        }
    }
}

beforeEach(function (): void {
    config(['turbomaker.defaults.generate_forms' => false]);
    formProbeCleanup();
});

afterEach(function (): void {
    formProbeCleanup();
});

it('does not generate a form partial unless asked', function (): void {
    $this->artisan('turbo:make', ['name' => 'FormProbe'])->assertExitCode(0);

    expect(File::exists(formProbeView('_form')))->toBeFalse()
        ->and(File::get(formProbeView('create')))->toContain('name="name"')->not->toContain('@include')
        ->and(File::get(formProbeView('edit')))->toContain('name="name"')->not->toContain('@include');
});

it('generates a form partial from the schema fields with --form', function (): void {
    formProbeSchema();

    $this->artisan('turbo:make', ['name' => 'FormProbe', '--schema' => 'form_probe', '--form' => true])
        ->expectsOutputToContain('resources/views/form_probe/_form.blade.php')
        ->assertExitCode(0);

    $form = File::get(formProbeView('_form'));

    expect($form)
        ->toContain('<label for="title">Title</label>')
        ->toContain('<input type="text" class="form-control @error(\'title\') is-invalid @enderror" id="title" name="title" value="{{ old(\'title\', $model->title ?? \'\') }}" maxlength="120" required>')
        ->toContain('<textarea class="form-control @error(\'body\') is-invalid @enderror" id="body" name="body" rows="5">{{ old(\'body\', $model->body ?? \'\') }}</textarea>')
        ->toContain('<input type="number" step="0.01" class="form-control @error(\'price\') is-invalid @enderror" id="price" name="price"')
        ->toContain('name="stock" value="{{ old(\'stock\', $model->stock ?? 0) }}">')
        ->toContain('@checked(old(\'is_active\', $model->is_active ?? true))')
        ->toContain('<input type="date"')
        ->not->toContain('form_fields')
        ->not->toContain('name="name"');

    expect(File::get(formProbeView('create')))
        ->toContain("@include('form_probe._form')")
        ->toContain("route('form-probes.store')")
        ->not->toContain('<input');

    expect(File::get(formProbeView('edit')))
        ->toContain("@include('form_probe._form', ['model' => \$model])")
        ->toContain("route('form-probes.update', \$model)")
        ->toContain("@method('PUT')")
        ->not->toContain('<input');

    expect(File::exists(formProbeView('index')))->toBeTrue()
        ->and(File::exists(formProbeView('show')))->toBeTrue();
});

it('generates a form partial that renders for the create and edit views', function (): void {
    formProbeSchema();

    $this->artisan('turbo:make', ['name' => 'FormProbe', '--schema' => 'form_probe', '--form' => true])
        ->assertExitCode(0);

    $form = File::get(formProbeView('_form'));

    $create = Blade::render($form, ['errors' => new ViewErrorBag()]);
    $edit = Blade::render($form, ['errors' => new ViewErrorBag(), 'model' => (object) [
        'title' => 'Hello <b>',
        'body' => null,
        'price' => '9.50',
        'stock' => 7,
        'is_active' => false,
        'published_on' => '2026-03-04 00:00:00',
    ]]);

    expect($create)
        ->toContain('id="title" name="title" value="" maxlength="120" required>')
        ->toContain('id="stock" name="stock" value="0">')
        ->toContain('name="is_active" value="1" checked>')
        ->toContain('name="published_on" value="">');

    expect($edit)
        ->toContain('id="title" name="title" value="Hello &lt;b&gt;" maxlength="120" required>')
        ->toContain('id="price" name="price" value="9.50" required>')
        ->toContain('id="stock" name="stock" value="7">')
        ->toContain('name="published_on" value="2026-03-04">')
        ->not->toContain('checked');
});

it('adds the foreign keys given with --belongs-to to the form', function (): void {
    $this->artisan('turbo:make', ['name' => 'FormProbe', '--form' => true, '--belongs-to' => ['User']])
        ->assertExitCode(0);

    expect(File::get(formProbeView('_form')))
        ->toContain('<label for="name">Name</label>')
        ->toContain('<label for="user_id">User</label>')
        ->toContain('id="user_id" name="user_id"');
});

it('generates only the form partial with --api --form', function (): void {
    $this->artisan('turbo:make', ['name' => 'FormProbe', '--api' => true, '--form' => true])
        ->assertExitCode(0);

    expect(File::exists(formProbeView('_form')))->toBeTrue()
        ->and(File::exists(formProbeView('create')))->toBeFalse()
        ->and(File::exists(formProbeView('index')))->toBeFalse();
});

it('generates the form partial when turbomaker.defaults.generate_forms is enabled', function (): void {
    config(['turbomaker.defaults.generate_forms' => true]);

    $this->artisan('turbo:make', ['name' => 'FormProbe'])->assertExitCode(0);

    expect(File::exists(formProbeView('_form')))->toBeTrue()
        ->and(File::get(formProbeView('create')))->toContain("@include('form_probe._form')");
});

it('refuses to overwrite an existing form partial without --force', function (): void {
    File::ensureDirectoryExists(dirname(formProbeView('_form')));
    File::put(formProbeView('_form'), 'edited by hand');

    $this->artisan('turbo:make', ['name' => 'FormProbe', '--api' => true, '--form' => true])
        ->expectsOutputToContain('some files already exist')
        ->expectsOutputToContain('resources/views/form_probe/_form.blade.php')
        ->assertExitCode(1);

    expect(File::get(formProbeView('_form')))->toBe('edited by hand')
        ->and(File::exists(app_path('Models/FormProbe.php')))->toBeFalse();

    $this->artisan('turbo:make', ['name' => 'FormProbe', '--api' => true, '--form' => true, '--force' => true])
        ->assertExitCode(0);

    expect(File::get(formProbeView('_form')))->toContain('name="name"');
});

it('uses a published form stub', function (): void {
    File::ensureDirectoryExists(resource_path('stubs/turbomaker'));
    File::put(
        resource_path('stubs/turbomaker/view.form.stub'),
        "<fieldset data-form=\"{{ snake_name }}\">\n{{ form_fields }}\n</fieldset>\n"
    );

    $this->artisan('turbo:make', ['name' => 'FormProbe', '--api' => true, '--form' => true])
        ->assertExitCode(0);

    expect(File::get(formProbeView('_form')))
        ->toStartWith('<fieldset data-form="form_probe">')
        ->toContain('name="name"')
        ->not->toContain('shared by the create and edit views');
});

it('reports the form partial path when no file is written', function (): void {
    $generated = (new ModuleGenerator())->generate('FormProbe', ['api_only' => true, 'generate_forms' => true]);

    expect($generated['forms'])->toBe([formProbeView('_form')])
        ->and(File::exists(formProbeView('_form')))->toBeFalse()
        ->and((new ModuleGenerator())->generate('FormProbe', ['api_only' => true]))->not->toHaveKey('forms');
});
