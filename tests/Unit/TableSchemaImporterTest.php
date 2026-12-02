<?php

declare(strict_types=1);

use Grazulex\LaravelTurbomaker\Schema\TableSchemaImporter;

it('maps database column types to schema field types', function (string $typeName, string $fullType, string $expected) {
    expect((new TableSchemaImporter())->mapType($typeName, $fullType))->toBe($expected);
})->with([
    'mysql varchar' => ['varchar', 'varchar(255)', 'string'],
    'pgsql varchar' => ['varchar', 'character varying(100)', 'string'],
    'mysql boolean' => ['tinyint', 'tinyint(1)', 'boolean'],
    'mysql tinyint' => ['tinyint', 'tinyint(4)', 'tinyInteger'],
    'pgsql boolean' => ['bool', 'boolean', 'boolean'],
    'sqlsrv bit' => ['bit', 'bit', 'boolean'],
    'mysql unsigned bigint' => ['bigint', 'bigint unsigned', 'unsignedBigInteger'],
    'pgsql bigint' => ['int8', 'bigint', 'bigInteger'],
    'pgsql integer' => ['int4', 'integer', 'integer'],
    'pgsql smallint' => ['int2', 'smallint', 'smallInteger'],
    'decimal' => ['decimal', 'decimal(8,2)', 'decimal'],
    'pgsql double' => ['float8', 'double precision', 'double'],
    'mysql datetime' => ['datetime', 'datetime', 'datetime'],
    'pgsql timestamptz' => ['timestamptz', 'timestamp(0) with time zone', 'timestamp'],
    'pgsql jsonb' => ['jsonb', 'jsonb', 'json'],
    'pgsql uuid' => ['uuid', 'uuid', 'uuid'],
    'mysql longtext' => ['longtext', 'longtext', 'longText'],
    'pgsql bytea' => ['bytea', 'bytea', 'binary'],
    'mysql enum' => ['enum', "enum('draft','published')", 'string'],
    'unknown type' => ['tsvector', 'tsvector', 'string'],
]);

it('normalizes column defaults reported by the database', function (mixed $default, string $type, mixed $expected) {
    expect((new TableSchemaImporter())->normalizeDefault($default, $type))->toBe($expected);
})->with([
    'no default' => [null, 'string', null],
    'sqlite quoted string' => ["'draft'", 'string', 'draft'],
    'mysql unquoted string' => ['draft', 'string', 'draft'],
    'pgsql cast string' => ["'draft'::character varying", 'string', 'draft'],
    'sqlsrv string' => ["(N'draft')", 'string', 'draft'],
    'escaped quote' => ["'it''s'", 'string', "it's"],
    'sqlsrv integer' => ['((0))', 'integer', 0],
    'quoted integer' => ["'42'", 'integer', 42],
    'negative integer' => ['(-1)', 'integer', -1],
    'decimal' => ["'1.50'", 'decimal', 1.5],
    'quoted boolean false' => ["'0'", 'boolean', false],
    'pgsql boolean true' => ['true', 'boolean', true],
    'current timestamp' => ['CURRENT_TIMESTAMP', 'timestamp', null],
    'pgsql sequence' => ["nextval('posts_id_seq'::regclass)", 'integer', null],
    'function call' => ['now()', 'datetime', null],
    'null keyword' => ['NULL', 'string', null],
]);

it('fails on an unknown table', function () {
    config()->set('database.connections.importer_unit', [
        'driver' => 'sqlite',
        'database' => ':memory:',
        'prefix' => '',
    ]);

    (new TableSchemaImporter())->import('does_not_exist', 'importer_unit');
})->throws(InvalidArgumentException::class, "Table 'does_not_exist' does not exist");
