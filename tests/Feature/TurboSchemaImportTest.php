<?php

declare(strict_types=1);

use Grazulex\LaravelTurbomaker\Schema\SchemaParser;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\File;
use Illuminate\Support\Facades\Schema;
use Symfony\Component\Yaml\Yaml;

uses()->group('commands');

beforeEach(function () {
    config()->set('database.connections.import_testing', [
        'driver' => 'sqlite',
        'database' => ':memory:',
        'prefix' => '',
    ]);
    config()->set('database.default', 'import_testing');

    $schemaPath = resource_path('schemas');
    if (File::exists($schemaPath)) {
        File::deleteDirectory($schemaPath);
    }
    File::makeDirectory($schemaPath, 0755, true);

    Schema::create('users', function (Blueprint $table) {
        $table->id();
        $table->string('name');
    });

    Schema::create('categories', function (Blueprint $table) {
        $table->id();
        $table->string('name');
    });

    Schema::create('posts', function (Blueprint $table) {
        $table->id();
        $table->string('title');
        $table->string('slug')->unique();
        $table->text('body')->nullable();
        $table->string('status')->default('draft');
        $table->integer('views')->default(0);
        $table->boolean('is_published')->default(false);
        $table->timestamp('published_at')->nullable()->index();
        $table->foreignId('author_id')->constrained('users');
        $table->foreignId('category_id')->nullable()->constrained();
        $table->timestamps();
        $table->softDeletes();

        $table->index(['status', 'views']);
    });
});

afterEach(function () {
    $schemaPath = resource_path('schemas');
    if (File::exists($schemaPath)) {
        File::deleteDirectory($schemaPath);
    }
});

function importedSchema(string $file): array
{
    return Yaml::parse(File::get(resource_path('schemas/'.$file)));
}

it('imports a schema from an existing table', function () {
    $this->artisan('turbo:schema import --table=posts')
        ->expectsOutput("✅ Schema 'Post' imported from table 'posts'")
        ->expectsOutput('Fields: 7, Relations: 2')
        ->assertExitCode(0);

    expect(File::exists(resource_path('schemas/post.schema.yml')))->toBeTrue();

    $schema = importedSchema('post.schema.yml');

    expect($schema['fields'])->toHaveKeys(['title', 'slug', 'body', 'status', 'views', 'is_published', 'published_at'])
        ->and($schema['fields'])->not->toHaveKeys(['id', 'created_at', 'updated_at', 'deleted_at', 'author_id', 'category_id'])
        ->and($schema['fields']['title'])->toBe(['type' => 'string', 'nullable' => false])
        ->and($schema['fields']['slug']['unique'])->toBeTrue()
        ->and($schema['fields']['body'])->toBe(['type' => 'text', 'nullable' => true])
        ->and($schema['fields']['status']['default'])->toBe('draft')
        ->and($schema['fields']['views']['type'])->toBe('integer')
        ->and($schema['fields']['views']['default'])->toBe(0)
        ->and($schema['fields']['is_published']['type'])->toBe('boolean')
        ->and($schema['fields']['is_published']['default'])->toBeFalse()
        ->and($schema['fields']['published_at']['nullable'])->toBeTrue()
        ->and($schema['fields']['published_at']['index'])->toBeTrue();

    expect($schema['options'])->toBe([
        'table' => 'posts',
        'timestamps' => true,
        'soft_deletes' => true,
    ]);
});

it('turns foreign keys into belongsTo relationships', function () {
    $this->artisan('turbo:schema import --table=posts')->assertExitCode(0);

    $schema = importedSchema('post.schema.yml');

    expect($schema['relationships'])->toBe([
        'author' => [
            'type' => 'belongsTo',
            'model' => 'User',
            'foreign_key' => 'author_id',
        ],
        'category' => [
            'type' => 'belongsTo',
            'model' => 'Category',
            'foreign_key' => 'category_id',
        ],
    ]);
});

it('reports the parts of the table that are not imported', function () {
    $this->artisan('turbo:schema import --table=posts')
        ->expectsOutputToContain('posts_status_views_index')
        ->assertExitCode(0);
});

it('produces a schema that passes validation and can be parsed', function () {
    $this->artisan('turbo:schema import --table=posts')->assertExitCode(0);

    $this->artisan('turbo:schema validate post')
        ->expectsOutput("✅ Schema 'Post' is valid!")
        ->assertExitCode(0);

    $parsed = (new SchemaParser(false))->parse('post');

    expect($parsed)->not->toBeNull()
        ->and($parsed->fields)->toHaveCount(7)
        ->and($parsed->relationships)->toHaveCount(2);
});

it('uses the given schema name', function () {
    $this->artisan('turbo:schema import BlogArticle --table=posts')
        ->expectsOutput("✅ Schema 'BlogArticle' imported from table 'posts'")
        ->assertExitCode(0);

    expect(File::exists(resource_path('schemas/blog_article.schema.yml')))->toBeTrue();
});

it('keeps timestamp columns as fields when the table does not have both', function () {
    Schema::create('logs', function (Blueprint $table) {
        $table->id();
        $table->string('message', 100);
        $table->timestamp('created_at')->nullable();
    });

    $this->artisan('turbo:schema import --table=logs')->assertExitCode(0);

    $schema = importedSchema('log.schema.yml');

    expect($schema['options']['timestamps'])->toBeFalse()
        ->and($schema['options']['soft_deletes'])->toBeFalse()
        ->and($schema['fields'])->toHaveKeys(['message', 'created_at']);
});

it('reads the table from the given connection', function () {
    config()->set('database.connections.import_secondary', [
        'driver' => 'sqlite',
        'database' => ':memory:',
        'prefix' => '',
    ]);

    Schema::connection('import_secondary')->create('products', function (Blueprint $table) {
        $table->id();
        $table->string('sku');
    });

    $this->artisan('turbo:schema import --table=products')
        ->expectsOutputToContain("Table 'products' does not exist")
        ->assertExitCode(1);

    $this->artisan('turbo:schema import --table=products --connection=import_secondary')
        ->assertExitCode(0);

    expect(importedSchema('product.schema.yml')['fields'])->toHaveKey('sku');
});

it('requires the table option', function () {
    $this->artisan('turbo:schema import')
        ->expectsOutput('The --table option is required for import action')
        ->assertExitCode(1);
});

it('fails when the table does not exist', function () {
    $this->artisan('turbo:schema import --table=missing')
        ->expectsOutput("Failed to import table 'missing': Table 'missing' does not exist")
        ->assertExitCode(1);

    expect(File::exists(resource_path('schemas/missing.schema.yml')))->toBeFalse();
});

it('does not overwrite an existing schema without force', function () {
    File::put(resource_path('schemas/post.schema.yml'), "fields: {}\n");

    $this->artisan('turbo:schema import --table=posts')
        ->expectsOutput("Schema 'Post' already exists. Use --force to overwrite.")
        ->assertExitCode(1);

    expect(File::get(resource_path('schemas/post.schema.yml')))->toBe("fields: {}\n");

    $this->artisan('turbo:schema import --table=posts --force')
        ->assertExitCode(0);

    expect(importedSchema('post.schema.yml')['fields'])->toHaveKey('title');
});
