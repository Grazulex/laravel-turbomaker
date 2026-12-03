<?php

declare(strict_types=1);

use Grazulex\LaravelTurbomaker\Schema\Field;
use Grazulex\LaravelTurbomaker\Schema\Schema;
use Grazulex\LaravelTurbomaker\Support\BladeFormBuilder;
use Illuminate\Support\Facades\Blade;
use Illuminate\Support\Facades\File;
use Illuminate\Support\ViewErrorBag;

function renderBladeForm(string $markup, array $data = []): string
{
    return Blade::render($markup, array_merge(['errors' => new ViewErrorBag()], $data));
}

function bladeFormMarker(): string
{
    return sys_get_temp_dir().'/turbomaker-blade-form-marker';
}

beforeEach(function (): void {
    File::delete(bladeFormMarker());
});

afterEach(function (): void {
    File::delete(bladeFormMarker());
});

it('maps field types to form controls', function (string $type, string $expected): void {
    $field = Field::fromArray('probe', ['type' => $type, 'values' => ['a', 'b']]);

    expect((new BladeFormBuilder())->controlType($field))->toBe($expected);
})->with([
    ['string', 'text'],
    ['uuid', 'text'],
    ['some_custom_type', 'text'],
    ['email', 'email'],
    ['url', 'url'],
    ['password', 'password'],
    ['text', 'textarea'],
    ['longText', 'textarea'],
    ['json', 'textarea'],
    ['integer', 'integer'],
    ['bigInteger', 'integer'],
    ['foreignId', 'integer'],
    ['decimal', 'decimal'],
    ['float', 'decimal'],
    ['boolean', 'checkbox'],
    ['date', 'date'],
    ['dateTime', 'datetime'],
    ['datetime', 'datetime'],
    ['timestamp', 'datetime'],
    ['time', 'time'],
    ['enum', 'select'],
    ['set', 'multiselect'],
]);

it('uses a text input for enum fields without values', function (): void {
    $field = Field::fromArray('status', ['type' => 'enum']);

    expect((new BladeFormBuilder())->controlType($field))->toBe('text');
});

it('reads enum values from the field, its attributes or its in: rule', function (array $config): void {
    $field = Field::fromArray('status', ['type' => 'enum'] + $config);

    expect((new BladeFormBuilder())->optionValues($field))->toBe(['draft', 'published']);
})->with([
    'values' => [['values' => ['draft', 'published']]],
    'attributes.values' => [['attributes' => ['values' => ['draft', 'published', 'draft']]]],
    'in rule' => [['validation' => ['required', 'in:draft,published']]],
]);

it('keeps the values of enum fields in the field attributes', function (): void {
    expect(Field::fromArray('status', ['type' => 'enum', 'values' => ['a', 'b']])->attributes)->toBe(['values' => ['a', 'b']])
        ->and(Field::fromArray('status', ['type' => 'enum', 'values' => ['a'], 'attributes' => ['values' => ['z']]])->attributes)->toBe(['values' => ['z']])
        ->and(Field::fromArray('title', ['type' => 'string'])->attributes)->toBe([]);
});

it('builds the default name field without schema', function (): void {
    $markup = (new BladeFormBuilder())->build(null);

    expect($markup)->toContain('<label for="name">Name</label>')
        ->toContain('<input type="text" class="form-control @error(\'name\') is-invalid @enderror" id="name" name="name" value="{{ old(\'name\', $model->name ?? \'\') }}" maxlength="255" required>')
        ->toContain("@error('name')");
});

it('leaves out fields a user cannot fill', function (): void {
    $schema = Schema::fromArray('Probe', [
        'fields' => [
            'id' => ['type' => 'bigInteger'],
            'title' => ['type' => 'string'],
            'location' => ['type' => 'point'],
            'payload' => ['type' => 'binary'],
            'bad"><script>' => ['type' => 'string'],
            'created_at' => ['type' => 'timestamp'],
        ],
    ]);

    $names = array_map(fn (Field $field): string => $field->name, (new BladeFormBuilder())->fields($schema));

    expect($names)->toBe(['title']);
});

it('adds the foreign keys of belongsTo relationships once', function (): void {
    $schema = Schema::fromArray('Probe', [
        'fields' => ['title' => ['type' => 'string']],
        'relationships' => ['category' => ['type' => 'belongsTo', 'model' => 'Category']],
    ]);

    $builder = new BladeFormBuilder();
    $names = array_map(fn (Field $field): string => $field->name, $builder->fields($schema, ['Category', 'User']));

    expect($names)->toBe(['title', 'category_id', 'user_id'])
        ->and($builder->build($schema, ['User']))
        ->toContain('<label for="user_id">User</label>')
        ->toContain('<input type="number" step="1" class="form-control @error(\'user_id\') is-invalid @enderror" id="user_id" name="user_id" value="{{ old(\'user_id\', $model->user_id ?? \'\') }}" min="1" required>');
});

it('marks only non nullable fields without default as required', function (): void {
    $schema = Schema::fromArray('Probe', [
        'fields' => [
            'title' => ['type' => 'string'],
            'subtitle' => ['type' => 'string', 'nullable' => true],
            'stock' => ['type' => 'integer', 'default' => 5],
            'is_active' => ['type' => 'boolean'],
        ],
    ]);

    $markup = (new BladeFormBuilder())->build($schema);

    expect($markup)->toContain('name="title" value="{{ old(\'title\', $model->title ?? \'\') }}" required>')
        ->toContain('name="subtitle" value="{{ old(\'subtitle\', $model->subtitle ?? \'\') }}">')
        ->toContain('name="stock" value="{{ old(\'stock\', $model->stock ?? 5) }}">')
        ->toContain('<input type="hidden" name="is_active" value="0">')
        ->toContain('name="is_active" value="1" @checked(old(\'is_active\', $model->is_active ?? false))>');
});

it('renders an empty form for the create view', function (): void {
    $schema = Schema::fromArray('Probe', [
        'fields' => [
            'title' => ['type' => 'string', 'length' => 120],
            'price' => ['type' => 'decimal', 'precision' => 8, 'scale' => 2],
            'status' => ['type' => 'enum', 'values' => ['draft', 'published'], 'default' => 'draft'],
            'is_active' => ['type' => 'boolean', 'default' => true],
            'published_at' => ['type' => 'datetime', 'nullable' => true],
        ],
    ]);

    $html = renderBladeForm((new BladeFormBuilder())->build($schema));

    expect($html)->toContain('id="title" name="title" value="" maxlength="120" required>')
        ->toContain('<input type="number" step="0.01"')
        ->toContain('<option value="draft" selected>draft</option>')
        ->toContain('<option value="published" >published</option>')
        ->toContain('name="is_active" value="1" checked>')
        ->toContain('<input type="datetime-local"')
        ->toContain('name="published_at" value="">')
        ->not->toContain('is-invalid');
});

it('renders the values of the record for the edit view', function (): void {
    $schema = Schema::fromArray('Probe', [
        'fields' => [
            'title' => ['type' => 'string'],
            'body' => ['type' => 'text', 'nullable' => true],
            'meta' => ['type' => 'json', 'nullable' => true],
            'status' => ['type' => 'enum', 'values' => ['draft', 'published']],
            'tags' => ['type' => 'set', 'values' => ['php', 'laravel', 'vue']],
            'is_active' => ['type' => 'boolean', 'default' => true],
            'published_on' => ['type' => 'date'],
            'published_at' => ['type' => 'timestamp'],
        ],
    ]);

    $html = renderBladeForm((new BladeFormBuilder())->build($schema), ['model' => (object) [
        'title' => 'Hello <b>',
        'body' => 'Some text',
        'meta' => ['a' => 1],
        'status' => 'published',
        'tags' => 'php,vue',
        'is_active' => false,
        'published_on' => '2026-03-04 10:11:12',
        'published_at' => '2026-03-04 10:11:12',
    ]]);

    expect($html)->toContain('name="title" value="Hello &lt;b&gt;" required>')
        ->toContain('rows="5">Some text</textarea>')
        ->toContain('&quot;a&quot;: 1')
        ->toContain('<option value="draft" >draft</option>')
        ->toContain('<option value="published" selected>published</option>')
        ->toContain('name="tags[]" multiple>')
        ->toContain('<option value="php" selected>php</option>')
        ->toContain('<option value="laravel" >laravel</option>')
        ->toContain('<option value="vue" selected>vue</option>')
        ->toContain('name="published_on" value="2026-03-04"')
        ->toContain('name="published_at" value="2026-03-04T10:11"')
        ->not->toContain('checked');
});

it('keeps schema values out of the Blade and PHP code of the form', function (): void {
    $touch = "\\touch('".bladeFormMarker()."')";

    $schema = Schema::fromArray('Probe', [
        'fields' => [
            'status' => ['type' => 'enum', 'values' => [
                'draft',
                "{{ {$touch} }}",
                "{!! {$touch} !!}",
                "'.{$touch}.'",
                "']; {$touch}; //",
                "@php {$touch}; @endphp",
                "?> <?php {$touch}; ?>",
                "{{-- ' --}}",
                "<x-dynamic-component :component=\"{$touch}\" />",
                '<script>alert(1)</script>',
            ]],
            'note' => ['type' => 'string', 'default' => "') }}{{ {$touch} }}{{ ('"],
            "x') }}{{ {$touch} }}" => ['type' => 'string'],
            'bad"><script>alert(2)</script>' => ['type' => 'string'],
        ],
    ]);

    $markup = (new BladeFormBuilder())->build($schema);
    $html = renderBladeForm($markup);

    expect(File::exists(bladeFormMarker()))->toBeFalse()
        ->and($markup)->not->toContain('script>')
        ->not->toContain('<x-')
        ->not->toContain('@php')
        ->not->toContain('{{--')
        ->and($html)->not->toContain('<script>')
        ->toContain(e('<script>alert(1)</script>'))
        ->toContain(e("{{ {$touch} }}"))
        ->toContain('name="note" value="">')
        ->and(mb_substr_count($html, '<option'))->toBe(11);
});

it('writes plain enum values as a readable array', function (): void {
    $schema = Schema::fromArray('Probe', [
        'fields' => ['order_status' => ['type' => 'enum', 'values' => ['in progress', 'done']]],
    ]);

    expect((new BladeFormBuilder())->build($schema))
        ->toContain("\$orderStatusOptions = ['in progress', 'done'];")
        ->toContain('@foreach ($orderStatusOptions as $option)')
        ->toContain('<label for="order_status">Order Status</label>');
});
