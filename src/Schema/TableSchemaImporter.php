<?php

declare(strict_types=1);

namespace Grazulex\LaravelTurbomaker\Schema;

use Illuminate\Database\Schema\Builder;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use InvalidArgumentException;

/**
 * Builds the YAML schema data of an existing database table
 * from its columns, indexes and foreign keys.
 */
final class TableSchemaImporter
{
    /**
     * Columns handled by options.timestamps / options.soft_deletes
     */
    private const TIMESTAMP_COLUMNS = ['created_at', 'updated_at'];

    private const SOFT_DELETE_COLUMN = 'deleted_at';

    /**
     * Unquoted default values that are SQL expressions, not literals
     */
    private const DEFAULT_EXPRESSIONS = ['current_timestamp', 'current_date', 'current_time', 'localtimestamp', 'localtime', 'null'];

    /**
     * Notes about table parts that cannot be represented in the schema
     *
     * @var list<string>
     */
    private array $warnings = [];

    /**
     * Build the schema data (fields, relationships, options, metadata) of a table
     *
     * @return array<string, mixed>
     *
     * @throws InvalidArgumentException When the table does not exist
     */
    public function import(string $table, ?string $connection = null): array
    {
        $this->warnings = [];

        $builder = DB::connection($connection)->getSchemaBuilder();

        if (! $builder->hasTable($table)) {
            throw new InvalidArgumentException("Table '{$table}' does not exist");
        }

        $columns = $builder->getColumns($table);
        $indexes = $builder->getIndexes($table);
        $foreignKeys = $this->singleColumnForeignKeys($builder, $table);

        $columnNames = array_map(static fn (array $column): string => (string) $column['name'], $columns);
        $timestamps = array_diff(self::TIMESTAMP_COLUMNS, $columnNames) === [];
        $softDeletes = in_array(self::SOFT_DELETE_COLUMN, $columnNames, true);

        [$uniqueColumns, $indexedColumns] = $this->singleColumnIndexes($indexes);

        $fields = [];
        $relationships = [];

        foreach ($columns as $column) {
            $name = (string) $column['name'];

            if ($name === 'id') {
                if (! $column['auto_increment']) {
                    $this->warnings[] = "Column 'id' is not auto-incrementing: the generated migration will use \$table->id()";
                }

                continue;
            }

            if (($timestamps && in_array($name, self::TIMESTAMP_COLUMNS, true)) || ($softDeletes && $name === self::SOFT_DELETE_COLUMN)) {
                continue;
            }

            if (! empty($column['generation'])) {
                $this->warnings[] = "Column '{$name}' is a generated column and was skipped";

                continue;
            }

            if (isset($foreignKeys[$name])) {
                $relationName = $this->relationshipName($name, $foreignKeys[$name]['table'], $relationships);
                $relationship = [
                    'type' => 'belongsTo',
                    'model' => Str::studly(Str::singular($foreignKeys[$name]['table'])),
                    'foreign_key' => $name,
                ];

                if ($foreignKeys[$name]['column'] !== 'id') {
                    $relationship['local_key'] = $foreignKeys[$name]['column'];
                }

                $relationships[$relationName] = $relationship;

                continue;
            }

            $fields[$name] = $this->buildField($column, in_array($name, $uniqueColumns, true), in_array($name, $indexedColumns, true));
        }

        return [
            'fields' => $fields,
            'relationships' => $relationships,
            'options' => [
                'table' => $table,
                'timestamps' => $timestamps,
                'soft_deletes' => $softDeletes,
            ],
            'metadata' => [
                'version' => '2.0',
                'description' => "Imported from the {$table} table",
                'created_at' => now()->toDateString(),
                'source_table' => $table,
            ],
        ];
    }

    /**
     * Notes collected by the last import about what could not be represented
     *
     * @return list<string>
     */
    public function warnings(): array
    {
        return $this->warnings;
    }

    /**
     * Map a database column type to a schema field type
     */
    public function mapType(string $typeName, string $fullType = ''): string
    {
        $typeName = mb_strtolower(mb_trim($typeName));
        $fullType = mb_strtolower(mb_trim($fullType));
        $unsigned = str_contains($fullType, 'unsigned');

        if ($typeName === 'tinyint' && preg_match('/^tinyint\(1\)/', $fullType) === 1) {
            return 'boolean';
        }

        return match ($typeName) {
            'varchar', 'char', 'nvarchar', 'nchar', 'bpchar', 'character', 'character varying', 'string', 'citext', 'enum', 'set', 'inet', 'cidr', 'macaddr', 'year' => 'string',
            'text', 'tinytext', 'ntext', 'clob' => 'text',
            'mediumtext' => 'mediumText',
            'longtext' => 'longText',
            'int', 'integer', 'int4', 'serial' => 'integer',
            'bigint', 'int8', 'bigserial' => $unsigned ? 'unsignedBigInteger' : 'bigInteger',
            'smallint', 'int2', 'smallserial' => 'smallInteger',
            'mediumint' => 'mediumInteger',
            'tinyint' => 'tinyInteger',
            'bool', 'boolean', 'bit' => 'boolean',
            'decimal', 'numeric', 'money', 'smallmoney' => 'decimal',
            'float', 'real', 'float4' => 'float',
            'double', 'double precision', 'float8' => 'double',
            'date' => 'date',
            'datetime', 'datetime2', 'datetimeoffset', 'smalldatetime' => 'datetime',
            'timestamp', 'timestamptz' => 'timestamp',
            'time', 'timetz' => 'time',
            'json', 'jsonb' => 'json',
            'uuid', 'uniqueidentifier' => 'uuid',
            'binary', 'varbinary', 'blob', 'tinyblob', 'mediumblob', 'longblob', 'bytea', 'image' => 'binary',
            default => 'string',
        };
    }

    /**
     * Turn a raw column default (as reported by the database) into a YAML value
     *
     * Returns null when there is no default or when it is an SQL expression.
     */
    public function normalizeDefault(mixed $default, string $type): mixed
    {
        if ($default === null) {
            return null;
        }

        if (is_bool($default) || is_int($default) || is_float($default)) {
            return $this->castDefault((string) (is_bool($default) ? (int) $default : $default), $type);
        }

        $value = mb_trim((string) $default);

        // PostgreSQL casts: 'draft'::character varying
        if (preg_match('/^(.*)::[a-z_ "\[\]]+$/is', $value, $matches) === 1) {
            $value = mb_trim($matches[1]);
        }

        // SQL Server wraps defaults in parentheses: ('draft'), ((0))
        while (preg_match('/^\((.*)\)$/s', $value, $matches) === 1) {
            $value = mb_trim($matches[1]);
        }

        if (preg_match("/^N?'(.*)'$/s", $value, $matches) === 1) {
            return $this->castDefault(str_replace("''", "'", $matches[1]), $type);
        }

        if ($value === '' || str_contains($value, '(') || in_array(mb_strtolower($value), self::DEFAULT_EXPRESSIONS, true)) {
            return null;
        }

        return $this->castDefault($value, $type);
    }

    /**
     * Foreign keys on a single column, indexed by column name
     *
     * @return array<string, array{table: string, column: string}>
     */
    private function singleColumnForeignKeys(Builder $builder, string $table): array
    {
        $foreignKeys = [];

        foreach ($builder->getForeignKeys($table) as $foreignKey) {
            $columns = $foreignKey['columns'];
            $foreignColumns = $foreignKey['foreign_columns'];

            if (count($columns) !== 1) {
                $this->warnings[] = 'Composite foreign key ('.implode(', ', $columns).') -> '.$foreignKey['foreign_table'].' was skipped';

                continue;
            }

            $foreignKeys[(string) $columns[0]] = [
                'table' => (string) $foreignKey['foreign_table'],
                'column' => (string) ($foreignColumns[0] ?? 'id'),
            ];
        }

        return $foreignKeys;
    }

    /**
     * Columns covered by a single-column unique index and by a single-column plain index
     *
     * @param  array<int, array<string, mixed>>  $indexes
     * @return array{0: list<string>, 1: list<string>}
     */
    private function singleColumnIndexes(array $indexes): array
    {
        $unique = [];
        $indexed = [];

        foreach ($indexes as $index) {
            if ($index['primary'] ?? false) {
                $columns = array_values($index['columns']);
                if ($columns !== ['id']) {
                    $this->warnings[] = 'Primary key ('.implode(', ', $columns).') was not imported: the generated migration will use $table->id()';
                }

                continue;
            }

            $columns = array_values($index['columns']);

            if (count($columns) !== 1) {
                $kind = ($index['unique'] ?? false) ? 'unique index' : 'index';
                $this->warnings[] = "Composite {$kind} '{$index['name']}' (".implode(', ', $columns).') was not imported';

                continue;
            }

            if ($index['unique'] ?? false) {
                $unique[] = (string) $columns[0];
            } else {
                $indexed[] = (string) $columns[0];
            }
        }

        return [$unique, $indexed];
    }

    /**
     * @param  array<string, mixed>  $column
     * @return array<string, mixed>
     */
    private function buildField(array $column, bool $unique, bool $indexed): array
    {
        $typeName = (string) ($column['type_name'] ?? '');
        $fullType = (string) ($column['type'] ?? $typeName);
        $type = $this->mapType($typeName, $fullType);

        $field = [
            'type' => $type,
            'nullable' => (bool) ($column['nullable'] ?? false),
        ];

        if ($type === 'string' && preg_match('/\((\d+)\)/', $fullType, $matches) === 1 && (int) $matches[1] !== 255) {
            $field['length'] = (int) $matches[1];
        }

        if ($type === 'decimal' && preg_match('/\((\d+)\s*,\s*(\d+)\)/', $fullType, $matches) === 1) {
            $field['precision'] = (int) $matches[1];
            $field['scale'] = (int) $matches[2];
        }

        if ($unique) {
            $field['unique'] = true;
        } elseif ($indexed) {
            $field['index'] = true;
        }

        $default = $this->normalizeDefault($column['default'] ?? null, $type);
        if ($default !== null) {
            $field['default'] = $default;
        }

        $values = $this->enumValues($typeName, $fullType);
        if ($values !== []) {
            $field['validation'] = ['in:'.implode(',', $values)];
        }

        $comment = $column['comment'] ?? null;
        if (is_string($comment) && $comment !== '') {
            $field['comment'] = $comment;
        }

        return $field;
    }

    /**
     * Allowed values of a MySQL enum column
     *
     * @return list<string>
     */
    private function enumValues(string $typeName, string $fullType): array
    {
        if (mb_strtolower($typeName) !== 'enum' || preg_match_all("/'((?:[^']|'')*)'/", $fullType, $matches) === false) {
            return [];
        }

        return array_map(static fn (string $value): string => str_replace("''", "'", $value), $matches[1]);
    }

    private function castDefault(string $value, string $type): mixed
    {
        return match ($type) {
            'boolean' => in_array(mb_strtolower($value), ['1', 'true', 't', 'y', 'yes', "b'1'"], true),
            'integer', 'bigInteger', 'unsignedBigInteger', 'smallInteger', 'mediumInteger', 'tinyInteger' => is_numeric($value) ? (int) $value : $value,
            'float', 'double', 'decimal' => is_numeric($value) ? (float) $value : $value,
            default => $value,
        };
    }

    /**
     * Name of the belongsTo relationship for a foreign key column (author_id -> author)
     *
     * @param  array<string, mixed>  $existing
     */
    private function relationshipName(string $column, string $foreignTable, array $existing): string
    {
        $base = str_ends_with($column, '_id') && mb_strlen($column) > 3
            ? Str::camel(mb_substr($column, 0, -3))
            : Str::camel(Str::singular($foreignTable));

        $name = $base;
        $suffix = 2;
        while (isset($existing[$name])) {
            $name = $base.$suffix++;
        }

        return $name;
    }
}
