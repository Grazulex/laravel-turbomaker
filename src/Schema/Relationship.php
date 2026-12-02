<?php

declare(strict_types=1);

namespace Grazulex\LaravelTurbomaker\Schema;

use Grazulex\LaravelTurbomaker\Support\PhpCode;
use InvalidArgumentException;

final class Relationship
{
    public function __construct(
        public readonly string $name,
        public readonly string $type,
        public readonly string $model,
        public readonly ?string $foreignKey = null,
        public readonly ?string $localKey = null,
        public readonly ?string $pivotTable = null,
        public readonly array $pivotFields = [],
        public readonly bool $withTimestamps = false,
        public readonly array $attributes = [],
    ) {}

    /**
     * Create a Relationship instance from array configuration
     */
    public static function fromArray(string $name, array $config): self
    {
        return new self(
            name: $name,
            type: $config['type'],
            model: $config['model'] ?? '', // Allow empty model for morphTo
            foreignKey: $config['foreign_key'] ?? null,
            localKey: $config['local_key'] ?? null,
            pivotTable: $config['pivot_table'] ?? null,
            pivotFields: $config['pivot_fields'] ?? [],
            withTimestamps: $config['with_timestamps'] ?? false,
            attributes: $config['attributes'] ?? [],
        );
    }

    /**
     * Get the model relationship method definition
     */
    public function getModelDefinition(): string
    {
        return match ($this->type) {
            'belongsTo' => $this->getBelongsToDefinition(),
            'hasOne' => $this->getHasOneDefinition(),
            'hasMany' => $this->getHasManyDefinition(),
            'belongsToMany' => $this->getBelongsToManyDefinition(),
            'morphTo' => $this->getMorphToDefinition(),
            'morphOne' => $this->getMorphOneDefinition(),
            'morphMany' => $this->getMorphManyDefinition(),
            default => throw new InvalidArgumentException("Unsupported relationship type: {$this->type}"),
        };
    }

    /**
     * Get the foreign key field that should be added to migration
     */
    public function getForeignKeyField(): ?Field
    {
        if ($this->type === 'belongsTo') {
            $foreignKey = $this->foreignKey ?? mb_strtolower($this->name).'_id';

            return new Field(
                name: $foreignKey,
                type: 'foreignId',
                nullable: false,
                attributes: ['constrained' => true]
            );
        }

        return null;
    }

    /**
     * Get factory relationship definition
     */
    public function getFactoryDefinition(): string
    {
        return match ($this->type) {
            'belongsTo' => $this->model !== '' ? $this->model.'::factory()' : '// Factory for empty model',
            'hasOne', 'hasMany' => "// {$this->name} will be created separately",
            'belongsToMany' => "// {$this->name} will be attached separately",
            default => "// {$this->name} relationship",
        };
    }

    /**
     * Check if this relationship requires a migration constraint
     */
    public function requiresMigrationConstraint(): bool
    {
        return $this->type === 'belongsTo';
    }

    /**
     * Get the validation rules for this relationship's foreign key
     */
    public function getValidationRules(): array
    {
        if ($this->type !== 'belongsTo' || $this->model === '') {
            return [];
        }

        $rules = ['required', 'integer'];
        $tableName = \Illuminate\Support\Str::snake(\Illuminate\Support\Str::pluralStudly(class_basename($this->model)));
        $rules[] = "exists:{$tableName},id";

        return $rules;
    }

    /**
     * Generate foreign key constraint for migration
     */
    public function generateForeignKeyConstraint(): ?string
    {
        if ($this->type !== 'belongsTo' || $this->model === '') {
            return null;
        }

        $foreignKey = $this->foreignKey ?? mb_strtolower($this->name).'_id';
        $referencedTable = \Illuminate\Support\Str::snake(\Illuminate\Support\Str::pluralStudly(class_basename($this->model)));

        return '            $table->foreignId('.PhpCode::string($foreignKey).')->constrained('.PhpCode::string($referencedTable).');';
    }

    /**
     * Generate complete relationship method for model
     */
    public function generateMethod(): string
    {
        $definition = $this->getModelDefinition();

        $method = PhpCode::identifier($this->name, 'relationship name');

        return "    public function {$method}()\n    {\n        {$definition}\n    }";
    }

    /**
     * Get belongsTo relationship definition
     */
    private function getBelongsToDefinition(): string
    {
        $modelClass = $this->formatModelClass($this->model);
        $params = [$modelClass.'::class'];

        if (! in_array($this->foreignKey, [null, '', '0'], true)) {
            $params[] = PhpCode::string($this->foreignKey);
        }

        if (! in_array($this->localKey, [null, '', '0'], true)) {
            $params[] = PhpCode::string($this->localKey);
        }

        return 'return $this->belongsTo('.implode(', ', $params).');';
    }

    /**
     * Get hasOne relationship definition
     */
    private function getHasOneDefinition(): string
    {
        $modelClass = $this->formatModelClass($this->model);
        $params = [$modelClass.'::class'];

        if (! in_array($this->foreignKey, [null, '', '0'], true)) {
            $params[] = PhpCode::string($this->foreignKey);
        }

        if (! in_array($this->localKey, [null, '', '0'], true)) {
            $params[] = PhpCode::string($this->localKey);
        }

        return 'return $this->hasOne('.implode(', ', $params).');';
    }

    /**
     * Get hasMany relationship definition
     */
    private function getHasManyDefinition(): string
    {
        $modelClass = $this->formatModelClass($this->model);
        $params = [$modelClass.'::class'];

        if (! in_array($this->foreignKey, [null, '', '0'], true)) {
            $params[] = PhpCode::string($this->foreignKey);
        }

        if (! in_array($this->localKey, [null, '', '0'], true)) {
            $params[] = PhpCode::string($this->localKey);
        }

        return 'return $this->hasMany('.implode(', ', $params).');';
    }

    /**
     * Get belongsToMany relationship definition
     */
    private function getBelongsToManyDefinition(): string
    {
        $modelClass = $this->formatModelClass($this->model);
        $params = [$modelClass.'::class'];

        if (! in_array($this->pivotTable, [null, '', '0'], true)) {
            $params[] = PhpCode::string($this->pivotTable);
        }

        if (! in_array($this->foreignKey, [null, '', '0'], true)) {
            $params[] = PhpCode::string($this->foreignKey);
        }

        if (! in_array($this->localKey, [null, '', '0'], true)) {
            $params[] = PhpCode::string($this->localKey);
        }

        $definition = 'return $this->belongsToMany('.implode(', ', $params).')';

        // Add pivot fields
        if ($this->pivotFields !== []) {
            $pivotFields = implode(', ', array_map(fn ($field): string => PhpCode::string((string) $field), $this->pivotFields));
            $definition .= "\n            ->withPivot([{$pivotFields}])";
        }

        // Add timestamps
        if ($this->withTimestamps) {
            $definition .= "\n            ->withTimestamps()";
        }

        return $definition.';';
    }

    /**
     * Get morphTo relationship definition
     */
    private function getMorphToDefinition(): string
    {
        $params = [];

        if (! in_array($this->foreignKey, [null, '', '0'], true)) {
            $params[] = PhpCode::string($this->foreignKey);
        }

        return 'return $this->morphTo('.implode(', ', $params).');';
    }

    /**
     * Get morphOne relationship definition
     */
    private function getMorphOneDefinition(): string
    {
        if ($this->model === '') {
            return 'return $this->morphOne();';
        }

        $modelClass = $this->formatModelClass($this->model);
        $params = [$modelClass.'::class'];

        if (! in_array($this->foreignKey, [null, '', '0'], true)) {
            $params[] = PhpCode::string($this->foreignKey);
        }

        return 'return $this->morphOne('.implode(', ', $params).');';
    }

    /**
     * Get morphMany relationship definition
     */
    private function getMorphManyDefinition(): string
    {
        if ($this->model === '') {
            return 'return $this->morphMany();';
        }

        $modelClass = $this->formatModelClass($this->model);
        $params = [$modelClass.'::class'];

        if (! in_array($this->foreignKey, [null, '', '0'], true)) {
            $params[] = PhpCode::string($this->foreignKey);
        }

        return 'return $this->morphMany('.implode(', ', $params).');';
    }

    /**
     * Format model class name for PHP code generation
     */
    private function formatModelClass(string $modelClass): string
    {
        // Only class names can be written in front of ::class
        PhpCode::className(str_replace('\\\\', '\\', $modelClass), 'related model');

        // If it already starts with a backslash, return as is
        if (str_starts_with($modelClass, '\\')) {
            return $modelClass;
        }

        // If it contains double backslashes (from YAML), normalize them first
        $modelClass = str_replace('\\\\', '\\', $modelClass);

        // If it's just a class name without namespace, assume App\Models
        if (! str_contains($modelClass, '\\')) {
            return '\\App\\Models\\'.$modelClass;
        }

        // If it contains namespace but no leading backslash, add one
        return '\\'.$modelClass;
    }
}
