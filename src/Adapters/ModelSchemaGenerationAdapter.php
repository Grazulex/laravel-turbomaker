<?php

declare(strict_types=1);

namespace Grazulex\LaravelTurbomaker\Adapters;

use Exception;
use Grazulex\LaravelModelschema\Schema\ModelSchema;
use Grazulex\LaravelModelschema\Services\Generation\GenerationService;
use Grazulex\LaravelTurbomaker\Exceptions\FilesAlreadyExistException;
use Grazulex\LaravelTurbomaker\Schema\Schema;
use Grazulex\LaravelTurbomaker\Support\BladeFormBuilder;
use Grazulex\LaravelTurbomaker\Support\PhpCode;
use Illuminate\Support\Str;
use InvalidArgumentException;

/**
 * Adapter to bridge TurboMaker and ModelSchema Enterprise
 * Converts TurboMaker Schema to ModelSchema and uses GenerationService::generateAll()
 */
final class ModelSchemaGenerationAdapter
{
    private GenerationService $generationService;

    private ?Schema $currentSchema = null;

    public function __construct(?GenerationService $generationService = null)
    {
        $this->generationService = $generationService ?? new GenerationService();
    }

    /**
     * Generate all files using ModelSchema Enterprise GenerationService
     *
     * @param  string  $name  The model name
     * @param  array  $options  Generation options including 'write_files' for test compatibility
     * @param  Schema|null  $turboSchema  Optional TurboMaker schema
     * @return array Array of generated file paths or simulated paths
     */
    public function generateAll(string $name, array $options = [], ?Schema $turboSchema = null): array
    {
        $this->assertValidNames($name, $options);

        // Store the schema for use in generation methods
        $this->currentSchema = $turboSchema;

        // Convert TurboMaker Schema to ModelSchema
        $modelSchema = $this->convertToModelSchema($name, $turboSchema);

        // Map TurboMaker options to ModelSchema options
        $modelSchemaOptions = $this->mapOptions($options);

        try {
            // Run the real ModelSchema GenerationService
            $results = $this->runGenerationService($name, $modelSchema, $modelSchemaOptions);

            // Convert results back to TurboMaker format
            $convertedResults = $this->convertResults($results, $options);

            return $convertedResults;

        } catch (FilesAlreadyExistException $e) {
            throw $e;
        } catch (Exception $e) {
            throw new Exception("ModelSchema generation failed: {$e->getMessage()}", 0, $e);
        }
    }

    /**
     * Get the GenerationService instance for direct access to ModelSchema features
     */
    public function getGenerationService(): GenerationService
    {
        return $this->generationService;
    }

    /**
     * Get available generators from ModelSchema
     */
    public function getAvailableGenerators(): array
    {
        return $this->generationService->getAvailableGenerators();
    }

    /**
     * Get available generator names
     */
    public function getAvailableGeneratorNames(): array
    {
        return $this->generationService->getAvailableGeneratorNames();
    }

    /**
     * Generate specific component using ModelSchema
     */
    public function generate(string $name, string $type, array $options = [], ?Schema $turboSchema = null): array
    {
        $this->assertValidNames($name, $options);

        $modelSchema = $this->convertToModelSchema($name, $turboSchema);
        $modelSchemaOptions = $this->mapOptions($options);

        $result = $this->generationService->generate($modelSchema, $type, $modelSchemaOptions);

        return $this->convertResults([$type => $result], $options);
    }

    /**
     * Generate multiple components using ModelSchema fragments
     */
    public function generateMultiple(string $name, array $generators, array $options = [], ?Schema $turboSchema = null): array
    {
        $this->assertValidNames($name, $options);

        $modelSchema = $this->convertToModelSchema($name, $turboSchema);
        $modelSchemaOptions = $this->mapOptions($options);

        // Use ModelSchema Fragment Architecture
        $result = $this->generationService->generateMultiple($modelSchema, $generators, $modelSchemaOptions);

        return [
            'json_fragments' => $result['json'],
            'yaml_fragments' => $result['yaml'],
            'metadata' => [
                'generator' => 'ModelSchema Enterprise',
                'fragments_count' => count($generators),
                'generated_at' => now()->toISOString(),
            ],
        ];
    }

    /**
     * Generate all files with actual file writing for test compatibility
     * This enables the hybrid approach: Fragment Architecture + File Generation
     *
     * Existing files are only overwritten when $options['force'] is true.
     */
    public function generateAllWithFiles(string $name, array $options = [], ?Schema $turboSchema = null): array
    {
        // Force file writing
        $options['write_files'] = true;

        return $this->generateAll($name, $options, $turboSchema);
    }

    /**
     * Generate all files in pure Fragment Architecture mode (no file writing)
     * This is the recommended approach for production use
     */
    public function generateAllFragments(string $name, array $options = [], ?Schema $turboSchema = null): array
    {
        // Ensure no file writing
        $options['write_files'] = false;

        return $this->generateAll($name, $options, $turboSchema);
    }

    /**
     * The module name and the related models become class names and file names:
     * they must be plain PHP identifiers (no path separators, quotes or spaces)
     *
     * @throws InvalidArgumentException
     */
    private function assertValidNames(string $name, array $options): void
    {
        PhpCode::identifier($name, 'module name');

        foreach (['belongs_to', 'has_many', 'has_one'] as $key) {
            foreach ((array) ($options[$key] ?? []) as $relation) {
                PhpCode::identifier((string) $relation, 'related model name');
            }
        }
    }

    /**
     * Run ModelSchema GenerationService and normalize its results for TurboMaker
     */
    private function runGenerationService(string $name, ModelSchema $modelSchema, array $options): array
    {
        $results = [];

        foreach ($this->generationService->generateAllWithStatus($modelSchema, $options) as $type => $result) {
            if (! $result['success']) {
                throw new Exception("{$type} generation returned no fragments");
            }

            $results[$type] = $result;
        }

        // Views are not handled by ModelSchema, TurboMaker builds them itself
        if ($options['views'] ?? false) {
            $results['views'] = [
                'metadata' => [
                    'generator' => 'TurboMaker',
                    'type' => 'views',
                ],
            ];
        }

        // Neither is the form partial, built from the schema fields
        if ($options['forms'] ?? false) {
            $results['forms'] = [
                'metadata' => [
                    'generator' => 'TurboMaker',
                    'type' => 'forms',
                ],
            ];
        }

        // File names follow the requested model name, as the command always did
        foreach ($results as $type => $result) {
            $results[$type]['metadata'] = array_merge($result['metadata'] ?? [], [
                'model_name' => $name,
                'table_name' => Str::snake(Str::plural($name)),
            ]);
        }

        return $results;
    }

    /**
     * Convert TurboMaker Schema to ModelSchema
     */
    private function convertToModelSchema(string $name, ?Schema $turboSchema): ModelSchema
    {
        if (! $turboSchema instanceof Schema) {
            // Create minimal ModelSchema for fallback using fromArray
            return ModelSchema::fromArray($name, [
                'table' => Str::snake(Str::plural($name)),
                'fields' => [
                    'name' => [
                        'type' => 'string',
                        'nullable' => false,
                        'validation' => ['required', 'string', 'max:255'],
                    ],
                ],
                'relationships' => [],
                'options' => [
                    'timestamps' => true,
                    'soft_deletes' => false,
                ],
            ]);
        }

        // Convert TurboMaker fields to ModelSchema format
        $fields = [];
        foreach ($turboSchema->fields as $fieldName => $field) {
            $fields[$fieldName] = [
                'type' => $field->type,
                'nullable' => $field->nullable,
                'default' => $field->default,
                'length' => $field->length,
                'validation' => $field->validationRules,
                'unique' => $field->unique,
                'index' => $field->index,
            ];
        }

        // Convert TurboMaker relationships to ModelSchema format
        $relationships = [];
        foreach ($turboSchema->relationships as $relationName => $relationship) {
            $relationships[$relationName] = [
                'type' => $relationship->type,
                'model' => $relationship->model,
                'foreign_key' => $relationship->foreignKey,
                'local_key' => $relationship->localKey,
            ];
        }

        return ModelSchema::fromArray($turboSchema->name, [
            'table' => $turboSchema->getTableName(),
            'fields' => $fields,
            'relationships' => $relationships,
            'options' => array_merge([
                'timestamps' => $turboSchema->hasTimestamps(),
                'soft_deletes' => $turboSchema->hasSoftDeletes(),
            ], $turboSchema->options),
            'metadata' => $turboSchema->metadata,
        ]);
    }

    /**
     * Map TurboMaker options to ModelSchema options
     */
    private function mapOptions(array $turboOptions): array
    {
        return [
            'model' => true, // Always generate model
            'migration' => true, // Always generate migration
            'requests' => $turboOptions['generate_requests'] ?? $turboOptions['requests'] ?? true,
            'resources' => $turboOptions['generate_api_resources'] ?? $turboOptions['resources'] ?? true,
            'factory' => $turboOptions['generate_factory'] ?? $turboOptions['factory'] ?? true,
            'seeder' => $turboOptions['generate_seeder'] ?? $turboOptions['seeder'] ?? false,
            'controllers' => true, // Always generate controllers (API/Web)
            'tests' => $turboOptions['generate_tests'] ?? $turboOptions['tests'] ?? true,
            'policies' => $turboOptions['generate_policies'] ?? $turboOptions['policies'] ?? false,
            'observers' => $turboOptions['generate_observers'] ?? $turboOptions['observers'] ?? false,
            'services' => $turboOptions['generate_services'] ?? $turboOptions['services'] ?? false,
            'actions' => $turboOptions['generate_actions'] ?? $turboOptions['actions'] ?? false,
            'rules' => $turboOptions['generate_rules'] ?? $turboOptions['rules'] ?? false,
            'views' => $turboOptions['generate_views'] ?? $turboOptions['views'] ?? false,
            'forms' => $turboOptions['generate_forms'] ?? $turboOptions['forms'] ?? false,
            'force' => $turboOptions['force'] ?? false,
            'enhanced' => true, // Use ModelSchema enterprise features
            'api_only' => $turboOptions['api_only'] ?? false,
            'web_only' => ! ($turboOptions['api_only'] ?? false),
            'write_files' => $turboOptions['write_files'] ?? false,
            // Preserve relationship options for TurboMaker-specific processing
            'belongs_to' => $turboOptions['belongs_to'] ?? [],
            'has_many' => $turboOptions['has_many'] ?? [],
            'has_one' => $turboOptions['has_one'] ?? [],
        ];
    }

    /**
     * Convert ModelSchema results back to TurboMaker format
     */
    private function convertResults(array $modelSchemaResults, array $originalOptions): array
    {
        $turboResults = [];

        // Refuse to overwrite anything before a single file is written
        if (($originalOptions['write_files'] ?? false) && ! ($originalOptions['force'] ?? false)) {
            $this->assertNoExistingFiles($modelSchemaResults, $originalOptions);
        }

        // ModelSchema returns fragment data, we can either simulate OR write real files
        foreach ($modelSchemaResults as $type => $result) {
            if (isset($result['metadata']) && $result['metadata']['generator']) {

                // Check if we should write real files (for test compatibility)
                if ($originalOptions['write_files'] ?? false) {
                    $turboResults[$type] = $this->writeFilesFromFragmentsWithOptions($result, $type, $originalOptions);
                } else {
                    // Simulate file paths for TurboMaker compatibility (Fragment Architecture pure)
                    $turboResults[$type] = $this->simulateFilePaths($result, $type, $originalOptions);
                }
            }
        }

        return $turboResults;
    }

    /**
     * Write actual files from ModelSchema fragment data with options support
     */
    private function writeFilesFromFragmentsWithOptions(array $result, string $type, array $options): array
    {
        $modelName = $result['metadata']['model_name'] ?? 'Model';
        $tableName = $result['metadata']['table_name'] ?? 'table';

        // ModelSchema returns 'json' and 'yaml' fragments, we'll use json for PHP content
        $content = $result['json'] ?? $result['yaml'] ?? '';

        $filePaths = [];

        switch ($type) {
            case 'model':
                $path = $this->configuredPath('models', "{$modelName}.php");
                $this->ensureDirectoryExists(dirname($path));

                // Generate PHP content from fragment data
                $phpContent = $this->generateModelPhpFromFragment($result, $modelName, $options);
                $this->writeFile($options, $path, $phpContent);
                $filePaths[] = $path;
                break;

            case 'migration':
                $timestamp = $this->extractTimestamp($result['metadata']) ?? date('Y_m_d_His');
                $path = $this->configuredPath('migrations', "{$timestamp}_create_{$tableName}_table.php");
                $this->ensureDirectoryExists(dirname($path));

                // Generate PHP content from fragment data
                $phpContent = $this->generateMigrationPhpFromFragment($tableName, $options);
                $this->writeFile($options, $path, $phpContent);
                $filePaths[] = $path;
                break;

            case 'requests':
                // Generate Store and Update requests
                $storePath = $this->configuredPath('requests', "Store{$modelName}Request.php");
                $updatePath = $this->configuredPath('requests', "Update{$modelName}Request.php");

                $this->ensureDirectoryExists(dirname($storePath));

                $storeContent = $this->generateStoreRequestPhpFromFragment($modelName);
                $updateContent = $this->generateUpdateRequestPhpFromFragment($modelName);

                $this->writeFile($options, $storePath, $storeContent);
                $this->writeFile($options, $updatePath, $updateContent);

                $filePaths[] = $storePath;
                $filePaths[] = $updatePath;
                break;

            case 'resources':
                $path = $this->configuredPath('resources', "{$modelName}Resource.php");
                $this->ensureDirectoryExists(dirname($path));

                $phpContent = $this->generateResourcePhpFromFragment($modelName);
                $this->writeFile($options, $path, $phpContent);
                $filePaths[] = $path;
                break;

            case 'factory':
                $path = $this->configuredPath('factories', "{$modelName}Factory.php");
                $this->ensureDirectoryExists(dirname($path));

                $phpContent = $this->generateFactoryPhpFromFragment($modelName);
                $this->writeFile($options, $path, $phpContent);
                $filePaths[] = $path;
                break;

            case 'seeder':
                // ModelSchema Enterprise generates seeder content, but we can override if needed
                $path = $this->configuredPath('seeders', "{$modelName}Seeder.php");
                $this->ensureDirectoryExists(dirname($path));

                $phpContent = $this->generateSeederPhpFromFragment($modelName);
                $this->writeFile($options, $path, $phpContent);
                $filePaths[] = $path;
                break;

            case 'controllers':
                // Generate controllers based on api_only option
                $apiPath = $this->configuredPath('api_controllers', "{$modelName}Controller.php");

                $this->ensureDirectoryExists(dirname($apiPath));
                $apiContent = $this->generateApiControllerPhpFromFragment($modelName);
                $this->writeFile($options, $apiPath, $apiContent);
                $filePaths[] = $apiPath;

                // Only generate web controller if not api_only
                if (! ($options['api_only'] ?? false)) {
                    $webPath = $this->configuredPath('controllers', "{$modelName}Controller.php");
                    $this->ensureDirectoryExists(dirname($webPath));
                    $webContent = $this->generateWebControllerPhpFromFragment($modelName);
                    $this->writeFile($options, $webPath, $webContent);
                    $filePaths[] = $webPath;
                }
                break;

            case 'tests':
                // Generate Feature and Unit tests
                $featurePath = $this->configuredPath('feature_tests', "{$modelName}Test.php");
                $unitPath = $this->configuredPath('unit_tests', "{$modelName}UnitTest.php");

                $this->ensureDirectoryExists(dirname($featurePath));
                $this->ensureDirectoryExists(dirname($unitPath));

                $featureContent = $this->generateFeatureTestPhpFromFragment($modelName, $result);
                $unitContent = $this->generateUnitTestPhpFromFragment($result, $modelName);

                $this->writeFile($options, $featurePath, $featureContent);
                $this->writeFile($options, $unitPath, $unitContent);

                $filePaths[] = $featurePath;
                $filePaths[] = $unitPath;
                break;

            case 'policies':
                $path = $this->configuredPath('policies', "{$modelName}Policy.php");
                $this->ensureDirectoryExists(dirname($path));

                $phpContent = $this->generatePolicyPhpFromFragment($modelName);
                $this->writeFile($options, $path, $phpContent);
                $filePaths[] = $path;
                break;

            case 'observers':
                $path = $this->configuredPath('observers', "{$modelName}Observer.php");
                $this->ensureDirectoryExists(dirname($path));

                $phpContent = $this->generateObserverPhpFromFragment($modelName);
                $this->writeFile($options, $path, $phpContent);
                $filePaths[] = $path;
                break;

            case 'services':
                $path = $this->configuredPath('services', "{$modelName}Service.php");
                $this->ensureDirectoryExists(dirname($path));

                $phpContent = $this->generateServicePhpFromFragment($modelName, $options);
                $this->writeFile($options, $path, $phpContent);
                $filePaths[] = $path;
                break;

            case 'actions':
                // Generate CRUD actions
                $createPath = $this->configuredPath('actions', "Create{$modelName}Action.php");
                $updatePath = $this->configuredPath('actions', "Update{$modelName}Action.php");
                $deletePath = $this->configuredPath('actions', "Delete{$modelName}Action.php");
                $getPath = $this->configuredPath('actions', "Get{$modelName}Action.php");

                $this->ensureDirectoryExists(dirname($createPath));

                $createContent = $this->generateCreateActionPhpFromFragment($modelName, $options);
                $updateContent = $this->generateUpdateActionPhpFromFragment($modelName);
                $deleteContent = $this->generateDeleteActionPhpFromFragment($modelName);
                $getContent = $this->generateGetActionPhpFromFragment($modelName);

                $this->writeFile($options, $createPath, $createContent);
                $this->writeFile($options, $updatePath, $updateContent);
                $this->writeFile($options, $deletePath, $deleteContent);
                $this->writeFile($options, $getPath, $getContent);

                $filePaths[] = $createPath;
                $filePaths[] = $updatePath;
                $filePaths[] = $deletePath;
                $filePaths[] = $getPath;
                break;

            case 'rules':
                // Generate validation rules
                $existsPath = $this->configuredPath('rules', "Exists{$modelName}Rule.php");
                $uniquePath = $this->configuredPath('rules', "Unique{$modelName}Rule.php");

                $this->ensureDirectoryExists(dirname($existsPath));

                $existsContent = $this->generateExistsRulePhpFromFragment($modelName);
                $uniqueContent = $this->generateUniqueRulePhpFromFragment($modelName);

                $this->writeFile($options, $existsPath, $existsContent);
                $this->writeFile($options, $uniquePath, $uniqueContent);

                $filePaths[] = $existsPath;
                $filePaths[] = $uniquePath;
                break;

            case 'views':
                // Generate CRUD views (index, create, edit, show)
                $viewFolder = Str::snake($modelName);
                $viewBasePath = $this->configuredPath('views', $viewFolder);
                $this->ensureDirectoryExists($viewBasePath);

                $viewExtension = $this->getViewExtension();
                $viewTypes = ['index', 'create', 'edit', 'show'];
                foreach ($viewTypes as $viewType) {
                    $viewPath = "{$viewBasePath}/{$viewType}{$viewExtension}";
                    // With the form partial, the create and edit views include it
                    $viewContent = $this->formsRequested($options) && in_array($viewType, ['create', 'edit'], true)
                        ? $this->generateFormViewFromStub($modelName, "view.{$viewType}.form")
                        : $this->generateViewFromStub($modelName, $viewType);
                    $this->writeFile($options, $viewPath, $viewContent);
                    $filePaths[] = $viewPath;
                }
                break;

            case 'forms':
                // Generate the form partial shared by the create and edit views
                $formPath = $this->configuredPath('views', Str::snake($modelName).'/_form'.$this->getViewExtension());
                $this->ensureDirectoryExists(dirname($formPath));

                $formContent = str_replace(
                    ['{{ form_fields }}', '{{form_fields}}'],
                    (new BladeFormBuilder())->build($this->currentSchema, array_values((array) ($options['belongs_to'] ?? []))),
                    $this->generateFormViewFromStub($modelName, 'view.form')
                );
                $this->writeFile($options, $formPath, $formContent);
                $filePaths[] = $formPath;
                break;

            default:
                // For unknown types, generate basic PHP file
                if (! empty($content)) {
                    $path = base_path("generated/{$type}/{$modelName}.php");
                    $this->ensureDirectoryExists(dirname($path));

                    $phpContent = $this->generateGenericPhpFromFragment($result, $modelName, $type);
                    $this->writeFile($options, $path, $phpContent);
                    $filePaths[] = $path;
                }
                break;
        }

        return $filePaths;
    }

    /**
     * Resolve the location of a generated file from the turbomaker.paths config
     *
     * Relative directories are resolved from the project root (base_path()),
     * absolute ones are used as they are. When a key is missing or empty,
     * the historical Laravel default location is used.
     */
    private function configuredPath(string $key, string $file): string
    {
        $directory = config("turbomaker.paths.{$key}");

        if (! is_string($directory) || mb_trim($directory) === '') {
            $directory = $this->defaultPath($key);
        } elseif (! $this->isAbsolutePath($directory)) {
            $directory = base_path(mb_trim($directory, '/\\'));
        }

        return mb_rtrim($directory, '/\\').'/'.$file;
    }

    /**
     * Default directory for a turbomaker.paths key
     */
    private function defaultPath(string $key): string
    {
        return match ($key) {
            'models' => app_path('Models'),
            'controllers' => app_path('Http/Controllers'),
            'api_controllers' => app_path('Http/Controllers/Api'),
            'requests' => app_path('Http/Requests'),
            'resources' => app_path('Http/Resources'),
            'policies' => app_path('Policies'),
            'actions' => app_path('Actions'),
            'services' => app_path('Services'),
            'rules' => app_path('Rules'),
            'observers' => app_path('Observers'),
            'migrations' => database_path('migrations'),
            'factories' => database_path('factories'),
            'seeders' => database_path('seeders'),
            'views' => resource_path('views'),
            'feature_tests' => base_path('tests/Feature'),
            'unit_tests' => base_path('tests/Unit'),
            default => base_path($key),
        };
    }

    /**
     * Whether a path is absolute (Unix or Windows style)
     */
    private function isAbsolutePath(string $path): bool
    {
        return str_starts_with($path, '/')
            || str_starts_with($path, '\\')
            || preg_match('/^[A-Za-z]:[\\\\\/]/', $path) === 1;
    }

    /**
     * Ensure directory exists, create if necessary
     */
    private function ensureDirectoryExists(string $directory): void
    {
        if (! is_dir($directory)) {
            mkdir($directory, 0755, true);
        }
    }

    /**
     * Throw when any file the generation would write already exists
     *
     * Migrations are skipped: their file name is timestamped, so they never overwrite a file.
     *
     * @throws FilesAlreadyExistException
     */
    private function assertNoExistingFiles(array $modelSchemaResults, array $options): void
    {
        $existing = [];

        foreach ($modelSchemaResults as $type => $result) {
            if (! isset($result['metadata']) || ! $result['metadata']['generator'] || $type === 'migration') {
                continue;
            }

            foreach ($this->targetPathsForWrite($result, $type, $options) as $path) {
                if (file_exists($path)) {
                    $existing[] = $path;
                }
            }
        }

        if ($existing !== []) {
            throw new FilesAlreadyExistException($existing);
        }
    }

    /**
     * Paths written by writeFilesFromFragmentsWithOptions() for a given type
     */
    private function targetPathsForWrite(array $result, string $type, array $options): array
    {
        $paths = $this->simulateFilePaths($result, $type, $options);

        if ($paths === [] && ! empty($result['json'] ?? $result['yaml'] ?? '')) {
            $modelName = $result['metadata']['model_name'] ?? 'Model';
            $paths = [base_path("generated/{$type}/{$modelName}.php")];
        }

        return $paths;
    }

    /**
     * Write a generated file, refusing to overwrite it without the force option
     *
     * When an existing file is overwritten and turbomaker.schemas.backup_on_generate
     * is enabled, the previous content is first copied to "<file>.<timestamp>.bak".
     *
     * @throws FilesAlreadyExistException
     */
    private function writeFile(array $options, string $path, string $content): void
    {
        if (file_exists($path)) {
            if (! ($options['force'] ?? false)) {
                throw new FilesAlreadyExistException([$path]);
            }

            if ((bool) config('turbomaker.schemas.backup_on_generate', false)) {
                $this->backupFile($path);
            }
        }

        file_put_contents($path, $content);
    }

    /**
     * Copy an existing file next to itself before it is overwritten
     */
    private function backupFile(string $path): void
    {
        $backupPath = $path.'.'.date('Ymd_His').'.bak';
        $suffix = 1;

        while (file_exists($backupPath)) {
            $backupPath = $path.'.'.date('Ymd_His').'_'.$suffix.'.bak';
            $suffix++;
        }

        if (! copy($path, $backupPath)) {
            throw new Exception("Unable to back up {$path} before overwriting it");
        }
    }

    /**
     * Extract timestamp from metadata for migration naming
     */
    private function extractTimestamp(array $metadata): ?string
    {
        // Try to extract from migration name
        if (isset($metadata['migration_name'])) {
            preg_match('/^(\d{4}_\d{2}_\d{2}_\d{6})_/', $metadata['migration_name'], $matches);

            return $matches[1] ?? null;
        }

        // Try to extract from generated_at
        if (isset($metadata['generated_at'])) {
            try {
                return \Carbon\Carbon::parse($metadata['generated_at'])->format('Y_m_d_His');
            } catch (Exception $e) {
                // Fallback to current timestamp
                return null;
            }
        }

        return null;
    }

    /**
     * Simulate file paths from ModelSchema fragment data for TurboMaker compatibility
     */
    private function simulateFilePaths(array $result, string $type, array $options = []): array
    {
        $modelName = $result['metadata']['model_name'] ?? 'Model';
        $tableName = $result['metadata']['table_name'] ?? 'table';

        switch ($type) {
            case 'model':
                return [$this->configuredPath('models', "{$modelName}.php")];

            case 'migration':
                $timestamp = date('Y_m_d_His');

                return [$this->configuredPath('migrations', "{$timestamp}_create_{$tableName}_table.php")];

            case 'requests':
                return [
                    $this->configuredPath('requests', "Store{$modelName}Request.php"),
                    $this->configuredPath('requests', "Update{$modelName}Request.php"),
                ];

            case 'resources':
                return [$this->configuredPath('resources', "{$modelName}Resource.php")];

            case 'factory':
                return [$this->configuredPath('factories', "{$modelName}Factory.php")];

            case 'seeder':
                return [$this->configuredPath('seeders', "{$modelName}Seeder.php")];

            case 'controllers':
                $paths = [$this->configuredPath('api_controllers', "{$modelName}Controller.php")];
                // Only include web controller if not api_only
                if (! ($options['api_only'] ?? false)) {
                    $paths[] = $this->configuredPath('controllers', "{$modelName}Controller.php");
                }

                return $paths;

            case 'tests':
                return [
                    $this->configuredPath('feature_tests', "{$modelName}Test.php"),
                    $this->configuredPath('unit_tests', "{$modelName}UnitTest.php"),
                ];

            case 'policies':
                return [$this->configuredPath('policies', "{$modelName}Policy.php")];

            case 'observers':
                return [$this->configuredPath('observers', "{$modelName}Observer.php")];

            case 'services':
                return [$this->configuredPath('services', "{$modelName}Service.php")];

            case 'actions':
                return [
                    $this->configuredPath('actions', "Create{$modelName}Action.php"),
                    $this->configuredPath('actions', "Update{$modelName}Action.php"),
                    $this->configuredPath('actions', "Delete{$modelName}Action.php"),
                    $this->configuredPath('actions', "Get{$modelName}Action.php"),
                ];

            case 'rules':
                return [
                    $this->configuredPath('rules', "Exists{$modelName}Rule.php"),
                    $this->configuredPath('rules', "Unique{$modelName}Rule.php"),
                ];

            case 'views':
                $viewFolder = Str::snake($modelName);
                $viewExtension = $this->getViewExtension();

                return [
                    $this->configuredPath('views', "{$viewFolder}/index{$viewExtension}"),
                    $this->configuredPath('views', "{$viewFolder}/create{$viewExtension}"),
                    $this->configuredPath('views', "{$viewFolder}/edit{$viewExtension}"),
                    $this->configuredPath('views', "{$viewFolder}/show{$viewExtension}"),
                ];

            case 'forms':
                return [$this->configuredPath('views', Str::snake($modelName).'/_form'.$this->getViewExtension())];

            default:
                return [];
        }
    }

    /**
     * Generate PHP Model content from ModelSchema fragment
     */
    private function generateModelPhpFromFragment(array $result, string $modelName, array $options = []): string
    {
        // Check if custom stub exists and use it if available
        $customStub = $this->getCustomStub('model');
        if (! in_array($customStub, [null, '', '0'], true)) {
            return $this->processCustomStub($customStub, $modelName, $result, $options);
        }

        // Fallback to original ModelSchema generation
        $tableName = $result['metadata']['table_name'] ?? 'table';

        // Generate fillable array from current schema
        $fillableFields = [];
        if ($this->currentSchema instanceof Schema && $this->currentSchema->fields !== []) {
            foreach ($this->currentSchema->fields as $field) {
                // Exclude timestamps and id fields from fillable
                if (! in_array($field->name, ['id', 'created_at', 'updated_at', 'deleted_at'])) {
                    $fillableFields[] = PhpCode::string($field->name);
                }
            }
        }

        // If no schema fields, use default 'name'
        if ($fillableFields === []) {
            $fillableFields = ["'name'"];
        }

        $fillableString = "[\n        ".implode(",\n        ", $fillableFields).",\n    ]";

        // Generate casts array from current schema
        $casts = [];
        if ($this->currentSchema instanceof Schema && $this->currentSchema->fields !== []) {
            foreach ($this->currentSchema->fields as $field) {
                $key = PhpCode::string($field->name);
                if ($field->type === 'boolean') {
                    $casts[] = "{$key} => 'boolean'";
                } elseif ($field->type === 'json') {
                    $casts[] = "{$key} => 'array'";
                } elseif ($field->type === 'decimal') {
                    $casts[] = "{$key} => 'decimal:2'";
                } elseif (in_array($field->type, ['date', 'datetime', 'timestamp'])) {
                    $casts[] = "{$key} => 'datetime'";
                }
            }
        }

        $castsString = $casts === [] ?
            "[\n        // Add your casts here\n    ]" :
            "[\n        ".implode(",\n        ", $casts).",\n    ]";

        // Generate relationships
        $relationships = $this->generateRelationships($options);

        return "<?php

declare(strict_types=1);

namespace App\Models;

use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Database\Eloquent\Relations\HasOne;

/**
 * {$modelName} Model
 * Generated by ModelSchema Enterprise Fragment Architecture
 */
final class {$modelName} extends Model
{
    use HasFactory;

    /**
     * The table associated with the model.
     */
    protected \$table = '{$tableName}';

    /**
     * The attributes that are mass assignable.
     */
    protected \$fillable = {$fillableString};

    /**
     * The attributes that should be cast.
     */
    protected \$casts = {$castsString};
{$relationships}
}
";
    }

    /**
     * Generate relationship methods for the model
     */
    private function generateRelationships(array $options): string
    {
        $relationships = '';

        // BelongsTo relationships
        if (! empty($options['belongs_to'])) {
            foreach ($options['belongs_to'] as $relation) {
                $relationName = mb_strtolower($relation); // user, category, etc.
                $relationships .= "\n
    /**
     * Get the {$relationName} that owns this model.
     */
    public function {$relationName}(): BelongsTo
    {
        return \$this->belongsTo({$relation}::class);
    }";
            }
        }

        // HasMany relationships
        if (! empty($options['has_many'])) {
            foreach ($options['has_many'] as $relation) {
                $relationName = Str::plural(mb_strtolower($relation)); // comments, posts, etc.
                $relationships .= "\n
    /**
     * Get the {$relationName} for this model.
     */
    public function {$relationName}(): HasMany
    {
        return \$this->hasMany({$relation}::class);
    }";
            }
        }

        // HasOne relationships
        if (! empty($options['has_one'])) {
            foreach ($options['has_one'] as $relation) {
                $relationName = mb_strtolower($relation); // profile, address, etc.
                $relationships .= "\n
    /**
     * Get the {$relationName} associated with this model.
     */
    public function {$relationName}(): HasOne
    {
        return \$this->hasOne({$relation}::class);
    }";
            }
        }

        return $relationships;
    }

    /**
     * Generate PHP Migration content from ModelSchema fragment
     */
    private function generateMigrationPhpFromFragment(string $tableName, array $options = []): string
    {
        Str::studly($tableName);

        // Generate field definitions from the current schema
        $fieldDefinitions = '';
        if ($this->currentSchema instanceof Schema && $this->currentSchema->fields !== []) {
            foreach ($this->currentSchema->fields as $field) {
                $fieldDefinitions .= "\n            \$table->{$field->getMigrationDefinition()}(".PhpCode::string($field->name);

                // Handle special cases for field types with multiple parameters
                if ($field->type === 'decimal' && isset($field->attributes['precision']) && isset($field->attributes['scale'])) {
                    $precision = (int) $field->attributes['precision'];
                    $scale = (int) $field->attributes['scale'];
                    $fieldDefinitions .= ", {$precision}, {$scale}";
                } elseif ($field->length) {
                    // Add length if specified for other field types
                    $fieldDefinitions .= ", {$field->length}";
                }

                $fieldDefinitions .= ')';

                // Add modifiers
                $modifiers = $field->getMigrationModifiers();
                foreach ($modifiers as $modifier) {
                    $fieldDefinitions .= "->{$modifier}";
                }

                $fieldDefinitions .= ';';
            }
        }

        // Generate relationship fields (foreign keys)
        if ($this->currentSchema instanceof Schema && $this->currentSchema->relationships !== []) {
            foreach ($this->currentSchema->relationships as $relationship) {
                if ($relationship->type === 'belongsTo') {
                    // Generate foreignId for belongsTo relationships
                    $foreignKey = $relationship->foreignKey ?? $relationship->name.'_id';
                    $fieldDefinitions .= "\n            \$table->foreignId(".PhpCode::string($foreignKey).');';
                }
            }
        }

        // Add foreign keys from TurboMaker belongs_to relationships
        if (! empty($options['belongs_to'])) {
            foreach ($options['belongs_to'] as $relation) {
                $foreignKey = mb_strtolower($relation).'_id';
                $fieldDefinitions .= "\n            \$table->foreignId(".PhpCode::string($foreignKey).');';
            }
        }

        return "<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Migration for {$tableName} table
 * Generated by ModelSchema Enterprise Fragment Architecture
 */
return new class extends Migration
{
    /**
     * Run the migrations.
     */
    public function up(): void
    {
        Schema::create('{$tableName}', function (Blueprint \$table) {
            \$table->id();{$fieldDefinitions}
            \$table->timestamps();
        });
    }

    /**
     * Reverse the migrations.
     */
    public function down(): void
    {
        Schema::dropIfExists('{$tableName}');
    }
};
";
    }

    /**
     * Generate PHP Store Request content from ModelSchema fragment
     */
    private function generateStoreRequestPhpFromFragment(string $modelName): string
    {
        return "<?php

declare(strict_types=1);

namespace App\Http\Requests;

use Illuminate\Foundation\Http\FormRequest;

/**
 * Store{$modelName}Request
 * Generated by ModelSchema Enterprise Fragment Architecture
 */
class Store{$modelName}Request extends FormRequest
{
    /**
     * Determine if the user is authorized to make this request.
     */
    public function authorize(): bool
    {
        return true;
    }

    /**
     * Get the validation rules that apply to the request.
     */
    public function rules(): array
    {
        return [
            'name' => ['required', 'string', 'max:255'],
        ];
    }
}
";
    }

    /**
     * Generate PHP Update Request content from ModelSchema fragment
     */
    private function generateUpdateRequestPhpFromFragment(string $modelName): string
    {
        return "<?php

declare(strict_types=1);

namespace App\Http\Requests;

use Illuminate\Foundation\Http\FormRequest;

/**
 * Update{$modelName}Request
 * Generated by ModelSchema Enterprise Fragment Architecture
 */
class Update{$modelName}Request extends FormRequest
{
    /**
     * Determine if the user is authorized to make this request.
     */
    public function authorize(): bool
    {
        return true;
    }

    /**
     * Get the validation rules that apply to the request.
     */
    public function rules(): array
    {
        return [
            'name' => ['sometimes', 'string', 'max:255'],
        ];
    }
}
";
    }

    /**
     * Generate PHP Resource content from ModelSchema fragment
     */
    private function generateResourcePhpFromFragment(string $modelName): string
    {
        return "<?php

declare(strict_types=1);

namespace App\Http\Resources;

use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\JsonResource;

/**
 * {$modelName}Resource
 * Generated by ModelSchema Enterprise Fragment Architecture
 */
class {$modelName}Resource extends JsonResource
{
    /**
     * Transform the resource into an array.
     */
    public function toArray(Request \$request): array
    {
        return [
            'id' => \$this->id,
            'name' => \$this->name,
            'created_at' => \$this->created_at,
            'updated_at' => \$this->updated_at,
        ];
    }
}
";
    }

    /**
     * Generate PHP Factory content from ModelSchema fragment
     */
    private function generateFactoryPhpFromFragment(string $modelName): string
    {
        // Generate factory definition array from current schema
        $factoryDefinitions = [];
        if ($this->currentSchema instanceof Schema && $this->currentSchema->fields !== []) {
            foreach ($this->currentSchema->fields as $field) {
                // Skip ID and timestamps as they're auto-generated
                if (in_array($field->name, ['id', 'created_at', 'updated_at', 'deleted_at'])) {
                    continue;
                }

                // Generate appropriate faker data based on field type
                $fakerMethod = $this->getFakerMethodForField($field);
                $factoryDefinitions[] = '            '.PhpCode::string($field->name)." => {$fakerMethod}";
            }
        }

        // If no schema fields, use default 'name'
        if ($factoryDefinitions === []) {
            $factoryDefinitions = ["            'name' => \$this->faker->name()"];
        }

        $definitionString = implode(",\n", $factoryDefinitions);

        return "<?php

declare(strict_types=1);

namespace Database\Factories;

use App\Models\\{$modelName};
use Illuminate\Database\Eloquent\Factories\Factory;

/**
 * {$modelName}Factory
 * Generated by ModelSchema Enterprise Fragment Architecture
 */
class {$modelName}Factory extends Factory
{
    /**
     * The name of the factory's corresponding model.
     */
    protected \$model = {$modelName}::class;

    /**
     * Define the model's default state.
     */
    public function definition(): array
    {
        return [
{$definitionString},
        ];
    }
}
";
    }

    /**
     * Generate PHP Seeder content from ModelSchema fragment
     */
    private function generateSeederPhpFromFragment(string $modelName): string
    {
        return "<?php

declare(strict_types=1);

namespace Database\Seeders;

use App\Models\\{$modelName};
use Illuminate\Database\Seeder;

/**
 * {$modelName}Seeder
 * Generated by ModelSchema Enterprise Fragment Architecture
 */
class {$modelName}Seeder extends Seeder
{
    /**
     * Run the database seeds.
     */
    public function run(): void
    {
        {$modelName}::factory(10)->create();
    }
}
";
    }

    /**
     * Generate PHP API Controller content from ModelSchema fragment
     */
    private function generateApiControllerPhpFromFragment(string $modelName): string
    {
        $resource = "{$modelName}Resource";
        $storeRequest = "Store{$modelName}Request";
        $updateRequest = "Update{$modelName}Request";

        return "<?php

declare(strict_types=1);

namespace App\Http\Controllers\Api;

use App\Http\Controllers\Controller;
use App\Http\Requests\\{$storeRequest};
use App\Http\Requests\\{$updateRequest};
use App\Http\Resources\\{$resource};
use App\Models\\{$modelName};
use Illuminate\Http\Resources\Json\AnonymousResourceCollection;

/**
 * API {$modelName}Controller
 * Generated by ModelSchema Enterprise Fragment Architecture
 */
class {$modelName}Controller extends Controller
{
    /**
     * Display a listing of the resource.
     */
    public function index(): AnonymousResourceCollection
    {
        \$models = {$modelName}::paginate();

        return {$resource}::collection(\$models);
    }

    /**
     * Store a newly created resource in storage.
     */
    public function store({$storeRequest} \$request): {$resource}
    {
        \$model = {$modelName}::create(\$request->validated());

        return new {$resource}(\$model);
    }

    /**
     * Display the specified resource.
     */
    public function show({$modelName} \$model): {$resource}
    {
        return new {$resource}(\$model);
    }

    /**
     * Update the specified resource in storage.
     */
    public function update({$updateRequest} \$request, {$modelName} \$model): {$resource}
    {
        \$model->update(\$request->validated());

        return new {$resource}(\$model);
    }

    /**
     * Remove the specified resource from storage.
     */
    public function destroy({$modelName} \$model): \\Illuminate\\Http\\Response
    {
        \$model->delete();

        return response()->noContent();
    }
}
";
    }

    /**
     * Generate PHP Web Controller content from ModelSchema fragment
     */
    private function generateWebControllerPhpFromFragment(string $modelName): string
    {
        $storeRequest = "Store{$modelName}Request";
        $updateRequest = "Update{$modelName}Request";
        $viewFolder = Str::snake($modelName);
        $routePrefix = Str::kebab(Str::plural($modelName));

        return "<?php

declare(strict_types=1);

namespace App\Http\Controllers;

use App\Http\Requests\\{$storeRequest};
use App\Http\Requests\\{$updateRequest};
use App\Models\\{$modelName};
use Illuminate\Http\RedirectResponse;
use Illuminate\View\View;

/**
 * Web {$modelName}Controller
 * Generated by ModelSchema Enterprise Fragment Architecture
 */
class {$modelName}Controller extends Controller
{
    /**
     * Display a listing of the resource.
     */
    public function index(): View
    {
        \$models = {$modelName}::paginate();

        return view('{$viewFolder}.index', compact('models'));
    }

    /**
     * Show the form for creating a new resource.
     */
    public function create(): View
    {
        return view('{$viewFolder}.create');
    }

    /**
     * Store a newly created resource in storage.
     */
    public function store({$storeRequest} \$request): RedirectResponse
    {
        \$model = {$modelName}::create(\$request->validated());

        return redirect()->route('{$routePrefix}.show', \$model);
    }

    /**
     * Display the specified resource.
     */
    public function show({$modelName} \$model): View
    {
        return view('{$viewFolder}.show', compact('model'));
    }

    /**
     * Show the form for editing the specified resource.
     */
    public function edit({$modelName} \$model): View
    {
        return view('{$viewFolder}.edit', compact('model'));
    }

    /**
     * Update the specified resource in storage.
     */
    public function update({$updateRequest} \$request, {$modelName} \$model): RedirectResponse
    {
        \$model->update(\$request->validated());

        return redirect()->route('{$routePrefix}.show', \$model);
    }

    /**
     * Remove the specified resource from storage.
     */
    public function destroy({$modelName} \$model): RedirectResponse
    {
        \$model->delete();

        return redirect()->route('{$routePrefix}.index');
    }
}
";
    }

    /**
     * Generate PHP Feature Test content from ModelSchema fragment
     */
    private function generateFeatureTestPhpFromFragment(string $modelName, array $result = []): string
    {
        // Check if custom test stub exists and use it if available
        $customStub = $this->getCustomStub('test.feature');
        if (! in_array($customStub, [null, '', '0'], true)) {
            return $this->processTestStub($customStub, $modelName, $result);
        }

        // Use TurboMaker stub as fallback
        $stubPath = __DIR__.'/../../stubs/test.feature.stub';
        if (file_exists($stubPath)) {
            $stubContent = file_get_contents($stubPath);

            return $this->processTestStub($stubContent, $modelName, $result);
        }

        // Legacy hardcoded fallback
        return "<?php

use App\Models\\{$modelName};

/**
 * {$modelName} Feature Tests
 * Generated by ModelSchema Enterprise Fragment Architecture
 */
test('can create {$modelName}', function () {
    \$data = {$modelName}::factory()->make()->toArray();

    \$response = \$this->postJson('/api/{$modelName}', \$data);

    \$response->assertStatus(201);
    \$this->assertDatabaseHas('{$modelName}', \$data);
});

test('can get {$modelName}', function () {
    \$model = {$modelName}::factory()->create();

    \$response = \$this->getJson('/api/{$modelName}/' . \$model->id);

    \$response->assertStatus(200);
    \$response->assertJson([
        'data' => [
            'id' => \$model->id,
        ],
    ]);
});

test('can update {$modelName}', function () {
    \$model = {$modelName}::factory()->create();
    \$data = {$modelName}::factory()->make()->toArray();

    \$response = \$this->putJson('/api/{$modelName}/' . \$model->id, \$data);

    \$response->assertStatus(200);
    \$this->assertDatabaseHas('{$modelName}', \$data);
});

test('can delete {$modelName}', function () {
    \$model = {$modelName}::factory()->create();

    \$response = \$this->deleteJson('/api/{$modelName}/' . \$model->id);

    \$response->assertStatus(204);
    \$this->assertDatabaseMissing('{$modelName}', ['id' => \$model->id]);
});
";
    }

    /**
     * Generate PHP Unit Test content from ModelSchema fragment
     */
    private function generateUnitTestPhpFromFragment(array $result, string $modelName): string
    {
        // Check if custom test stub exists and use it if available
        $customStub = $this->getCustomStub('test.unit');
        if (! in_array($customStub, [null, '', '0'], true)) {
            return $this->processTestStub($customStub, $modelName, $result);
        }

        // Use TurboMaker stub as fallback
        $stubPath = __DIR__.'/../../stubs/test.unit.stub';
        if (file_exists($stubPath)) {
            $stubContent = file_get_contents($stubPath);

            return $this->processTestStub($stubContent, $modelName, $result);
        }

        // Legacy hardcoded fallback
        $tableName = $result['metadata']['table_name'] ?? Str::snake(Str::plural($modelName));

        return "<?php

use App\Models\\{$modelName};

/**
 * {$modelName} Unit Tests
 * Generated by ModelSchema Enterprise Fragment Architecture
 */
test('{$modelName} has fillable attributes', function () {
    \$model = new {$modelName}();

    expect(\$model->getFillable())->toBeArray();
});

test('{$modelName} can be created with factory', function () {
    \$model = {$modelName}::factory()->create();

    expect(\$model)->toBeInstanceOf({$modelName}::class);
});

test('{$modelName} has correct table name', function () {
    \$model = new {$modelName}();

    expect(\$model->getTable())->toBe('{$tableName}');
});
";
    }

    /**
     * Generate PHP Policy content from ModelSchema fragment
     */
    private function generatePolicyPhpFromFragment(string $modelName): string
    {
        return "<?php

declare(strict_types=1);

namespace App\Policies;

use App\Models\User;
use App\Models\\{$modelName};

/**
 * {$modelName}Policy
 * Generated by ModelSchema Enterprise Fragment Architecture
 *
 * Every ability is denied until you write its rule.
 */
class {$modelName}Policy
{
    /**
     * Determine whether the user can view any models.
     */
    public function viewAny(User \$user): bool
    {
        // TODO: allow the users who may perform this action
        return false;
    }

    /**
     * Determine whether the user can view the model.
     */
    public function view(User \$user, {$modelName} \$model): bool
    {
        // TODO: allow the users who may perform this action
        return false;
    }

    /**
     * Determine whether the user can create models.
     */
    public function create(User \$user): bool
    {
        // TODO: allow the users who may perform this action
        return false;
    }

    /**
     * Determine whether the user can update the model.
     */
    public function update(User \$user, {$modelName} \$model): bool
    {
        // TODO: allow the users who may perform this action
        return false;
    }

    /**
     * Determine whether the user can delete the model.
     */
    public function delete(User \$user, {$modelName} \$model): bool
    {
        // TODO: allow the users who may perform this action
        return false;
    }
}
";
    }

    /**
     * Generate PHP Observer content from ModelSchema fragment
     */
    private function generateObserverPhpFromFragment(string $modelName): string
    {
        $parameterName = '$'.lcfirst($modelName);

        return "<?php

declare(strict_types=1);

namespace App\Observers;

use App\Models\\{$modelName};

/**
 * {$modelName}Observer
 * Generated by ModelSchema Enterprise Fragment Architecture
 */
final class {$modelName}Observer
{
    /**
     * Handle the {$modelName} \"creating\" event.
     */
    public function creating({$modelName} {$parameterName}): void
    {
        //
    }

    /**
     * Handle the {$modelName} \"created\" event.
     */
    public function created({$modelName} {$parameterName}): void
    {
        //
    }

    /**
     * Handle the {$modelName} \"updating\" event.
     */
    public function updating({$modelName} {$parameterName}): void
    {
        //
    }

    /**
     * Handle the {$modelName} \"updated\" event.
     */
    public function updated({$modelName} {$parameterName}): void
    {
        //
    }

    /**
     * Handle the {$modelName} \"deleting\" event.
     */
    public function deleting({$modelName} {$parameterName}): void
    {
        //
    }

    /**
     * Handle the {$modelName} \"deleted\" event.
     */
    public function deleted({$modelName} {$parameterName}): void
    {
        //
    }

    /**
     * Handle the {$modelName} \"restored\" event.
     */
    public function restored({$modelName} {$parameterName}): void
    {
        //
    }

    /**
     * Handle the {$modelName} \"force deleted\" event.
     */
    public function forceDeleted({$modelName} {$parameterName}): void
    {
        //
    }
}
";
    }

    /**
     * Generate PHP Service content from ModelSchema fragment
     */
    private function generateServicePhpFromFragment(string $modelName, array $options = []): string
    {
        $parameterName = lcfirst($modelName);

        // Build relationships fields for validation
        $relationshipFields = '';
        if (! empty($options['belongs_to'])) {
            foreach ($options['belongs_to'] as $relation) {
                $relationshipFields .= "        // {$relation} relationship field\n";
                $relationshipFields .= "        \$data['".mb_strtolower($relation)."_id'] = \$request->validated()['".mb_strtolower($relation)."_id'];\n";
            }
        }

        return "<?php

declare(strict_types=1);

namespace App\Services;

use App\Models\\{$modelName};
use App\Http\Requests\Store{$modelName}Request;
use App\Http\Requests\Update{$modelName}Request;
use Illuminate\Database\Eloquent\Collection;

/**
 * {$modelName}Service
 * Generated by ModelSchema Enterprise Fragment Architecture
 */
final class {$modelName}Service
{
    /**
     * Get all {$modelName} records.
     */
    public function getAll(): Collection
    {
        return {$modelName}::all();
    }

    /**
     * Find a {$modelName} by ID.
     */
    public function findById(int \$id): ?{$modelName}
    {
        return {$modelName}::find(\$id);
    }

    /**
     * Create a new {$modelName}.
     */
    public function create(Store{$modelName}Request \$request): {$modelName}
    {
        \$data = \$request->validated();
        
{$relationshipFields}
        return {$modelName}::create(\$data);
    }

    /**
     * Update a {$modelName}.
     */
    public function update({$modelName} \${$parameterName}, Update{$modelName}Request \$request): {$modelName}
    {
        \$data = \$request->validated();
        
{$relationshipFields}
        \${$parameterName}->update(\$data);

        return \${$parameterName}->fresh();
    }

    /**
     * Delete a {$modelName}.
     */
    public function delete({$modelName} \${$parameterName}): bool
    {
        return \${$parameterName}->delete();
    }
}
";
    }

    /**
     * Generate PHP Create Action content from ModelSchema fragment
     */
    private function generateCreateActionPhpFromFragment(string $modelName, array $options = []): string
    {
        // Build relationships fields for validation
        $relationshipFields = '';
        if (! empty($options['belongs_to'])) {
            foreach ($options['belongs_to'] as $relation) {
                $relationshipFields .= "        // {$relation} relationship field\n";
                $relationshipFields .= "        \$data['".mb_strtolower($relation)."_id'] = \$request->validated()['".mb_strtolower($relation)."_id'];\n";
            }
        }

        return "<?php

declare(strict_types=1);

namespace App\Actions;

use App\Models\\{$modelName};
use App\Http\Requests\Store{$modelName}Request;

/**
 * Create{$modelName}Action
 * Generated by ModelSchema Enterprise Fragment Architecture
 */
final class Create{$modelName}Action
{
    /**
     * Execute the action to create a new {$modelName}.
     */
    public function execute(Store{$modelName}Request \$request): {$modelName}
    {
        \$data = \$request->validated();
        
{$relationshipFields}
        return {$modelName}::create(\$data);
    }
}
";
    }

    /**
     * Generate PHP Update Action content from ModelSchema fragment
     */
    private function generateUpdateActionPhpFromFragment(string $modelName): string
    {
        return "<?php

declare(strict_types=1);

namespace App\Actions;

use App\Models\\{$modelName};

/**
 * Update{$modelName}Action
 * Generated by ModelSchema Enterprise Fragment Architecture
 */
class Update{$modelName}Action
{
    /**
     * Execute the action to update a {$modelName}.
     */
    public function execute({$modelName} \$model, array \$data): {$modelName}
    {
        \$model->update(\$data);

        return \$model->fresh();
    }
}
";
    }

    /**
     * Generate PHP Delete Action content from ModelSchema fragment
     */
    private function generateDeleteActionPhpFromFragment(string $modelName): string
    {
        return "<?php

declare(strict_types=1);

namespace App\Actions;

use App\Models\\{$modelName};

/**
 * Delete{$modelName}Action
 * Generated by ModelSchema Enterprise Fragment Architecture
 */
class Delete{$modelName}Action
{
    /**
     * Execute the action to delete a {$modelName}.
     */
    public function execute({$modelName} \$model): bool
    {
        return \$model->delete();
    }
}
";
    }

    /**
     * Generate PHP Get Action content from ModelSchema fragment
     */
    private function generateGetActionPhpFromFragment(string $modelName): string
    {
        return "<?php

declare(strict_types=1);

namespace App\Actions;

use App\Models\\{$modelName};
use Illuminate\Database\Eloquent\Collection;

/**
 * Get{$modelName}Action
 * Generated by ModelSchema Enterprise Fragment Architecture
 */
class Get{$modelName}Action
{
    /**
     * Execute the action to get {$modelName} records.
     */
    public function execute(): Collection
    {
        return {$modelName}::all();
    }

    /**
     * Execute the action to find a {$modelName} by ID.
     */
    public function findById(int \$id): ?{$modelName}
    {
        return {$modelName}::find(\$id);
    }
}
";
    }

    /**
     * Generate PHP Exists Rule content from ModelSchema fragment
     */
    private function generateExistsRulePhpFromFragment(string $modelName): string
    {
        Str::snake(Str::plural($modelName));

        return "<?php

declare(strict_types=1);

namespace App\Rules;

use App\Models\\{$modelName};
use Closure;
use Illuminate\Contracts\Validation\ValidationRule;
use Illuminate\Support\Facades\DB;

/**
 * Exists{$modelName}Rule
 * Generated by ModelSchema Enterprise Fragment Architecture
 */
final class Exists{$modelName}Rule implements ValidationRule
{
    /**
     * Run the validation rule.
     */
    public function validate(string \$attribute, mixed \$value, Closure \$fail): void
    {
        if (! {$modelName}::where('id', \$value)->exists()) {
            \$fail('The selected {\$attribute} is invalid.');
        }
    }
}
";
    }

    /**
     * Generate PHP Unique Rule content from ModelSchema fragment
     */
    private function generateUniqueRulePhpFromFragment(string $modelName): string
    {
        $tableName = Str::snake(Str::plural($modelName));

        return "<?php

declare(strict_types=1);

namespace App\Rules;

use Closure;
use Illuminate\Contracts\Validation\ValidationRule;
use Illuminate\Support\Facades\DB;

/**
 * Unique{$modelName}Rule
 * Generated by ModelSchema Enterprise Fragment Architecture
 */
class Unique{$modelName}Rule implements ValidationRule
{
    private ?int \$ignoreId;

    public function __construct(?int \$ignoreId = null)
    {
        \$this->ignoreId = \$ignoreId;
    }

    /**
     * Run the validation rule.
     */
    public function validate(string \$attribute, mixed \$value, Closure \$fail): void
    {
        \$query = DB::table('{$tableName}')->where('name', \$value);

        if (\$this->ignoreId) {
            \$query->where('id', '!=', \$this->ignoreId);
        }

        if (\$query->exists()) {
            \$fail('The {\$attribute} has already been taken.');
        }
    }
}
";
    }

    /**
     * Get appropriate Faker method for a field type
     */
    private function getFakerMethodForField(\Grazulex\LaravelTurbomaker\Schema\Field $field): string
    {
        switch ($field->type) {
            case 'string':
                if (str_contains(mb_strtolower($field->name), 'name')) {
                    return '$this->faker->name()';
                }
                if (str_contains(mb_strtolower($field->name), 'title')) {
                    return '$this->faker->sentence(3)';
                }
                if (str_contains(mb_strtolower($field->name), 'slug')) {
                    return '$this->faker->slug()';
                }

                return '$this->faker->word()';

            case 'text':
            case 'longText':
            case 'mediumText':
                if (str_contains(mb_strtolower($field->name), 'content')) {
                    return '$this->faker->paragraphs(3, true)';
                }

                return '$this->faker->text()';

            case 'email':
                return '$this->faker->unique()->safeEmail()';

            case 'integer':
            case 'bigInteger':
            case 'unsignedBigInteger':
                return '$this->faker->numberBetween(1, 1000)';

            case 'decimal':
            case 'float':
            case 'double':
                return '$this->faker->randomFloat(2, 0, 999.99)';

            case 'boolean':
                return '$this->faker->boolean()';

            case 'date':
                return '$this->faker->date()';

            case 'dateTime':
            case 'timestamp':
                return '$this->faker->dateTime()';

            case 'time':
                return '$this->faker->time()';

            case 'json':
                return '$this->faker->randomElements([\'tag1\', \'tag2\', \'tag3\'], 2)';

            case 'uuid':
                return '$this->faker->uuid()';

            case 'enum':
                // For enum fields, we should use one of the predefined values
                if (isset($field->attributes['values']) && is_array($field->attributes['values'])) {
                    $values = array_map(fn ($v): string => PhpCode::string((string) $v), $field->attributes['values']);

                    return '$this->faker->randomElement(['.implode(', ', $values).'])';
                }

                return '$this->faker->word()';

            default:
                // Default to string for unknown types
                return '$this->faker->word()';
        }
    }

    /**
     * Generate generic PHP content from ModelSchema fragment
     */
    private function generateGenericPhpFromFragment(array $result, string $modelName, string $type): string
    {
        return "<?php

declare(strict_types=1);

/**
 * Generic {$modelName} {$type}
 * Generated by ModelSchema Enterprise Fragment Architecture
 */

// Fragment data: ".json_encode($result, JSON_PRETTY_PRINT).'
';
    }

    /**
     * Get custom stub content if it exists
     */
    private function getCustomStub(string $type): ?string
    {
        $stubPath = resource_path("stubs/turbomaker/{$type}.stub");

        if (file_exists($stubPath)) {
            return file_get_contents($stubPath);
        }

        return null;
    }

    /**
     * Process custom stub with model data
     */
    private function processCustomStub(string $stubContent, string $modelName, array $result, array $options): string
    {
        $tableName = $result['metadata']['table_name'] ?? 'table';
        $relationships = $this->generateRelationships($options);

        // Basic replacements for compatibility with TurboMaker stubs
        $replacements = [
            '{{ class }}' => $modelName,
            '{{class}}' => $modelName,
            '{{ table }}' => $tableName,
            '{{table}}' => $tableName,
            '{{ relationships }}' => $relationships,
            '{{relationships}}' => $relationships,
        ];

        return str_replace(array_keys($replacements), array_values($replacements), $stubContent);
    }

    /**
     * Process test stub with comprehensive model data
     */
    private function processTestStub(string $stubContent, string $modelName, array $result): string
    {
        $tableName = $result['metadata']['table_name'] ?? Str::snake(Str::plural($modelName));
        $snakeName = Str::snake($modelName);
        $kebabName = Str::kebab($modelName);
        $pluralKebab = Str::kebab(Str::plural($modelName));
        $pluralSnake = Str::snake(Str::plural($modelName));
        $studlyName = Str::studly($modelName);
        $modelVariable = Str::camel($modelName);

        // Generate fillable array for test assertions
        $fillableFields = [];
        if (isset($result['schema']['fields']) && ! empty($result['schema']['fields'])) {
            $fillableFields = array_keys($result['schema']['fields']);
        }

        // Create proper fillable array content (without brackets for template insertion)
        if ($fillableFields !== []) {
            $fillableContent = implode(', ', array_map(fn ($field): string => PhpCode::string((string) $field), $fillableFields));
            $fillableArray = "[{$fillableContent}]";
        } else {
            // Fallback to default fillable fields when no schema is available
            $fillableContent = "'name'";
            $fillableArray = "['name']";
        }

        // Comprehensive replacements for TurboMaker test stubs
        $replacements = [
            '{{ class }}' => $modelName,
            '{{class}}' => $modelName,
            '{{ table_name }}' => $tableName,
            '{{table_name}}' => $tableName,
            '{{ snake_name }}' => $snakeName,
            '{{snake_name}}' => $snakeName,
            '{{ kebab_name }}' => $kebabName,
            '{{kebab_name}}' => $kebabName,
            '{{ plural_kebab }}' => $pluralKebab,
            '{{plural_kebab}}' => $pluralKebab,
            '{{ plural_snake }}' => $pluralSnake,
            '{{plural_snake}}' => $pluralSnake,
            '{{ studly_name }}' => $studlyName,
            '{{studly_name}}' => $studlyName,
            '{{ model_variable }}' => $modelVariable,
            '{{model_variable}}' => $modelVariable,
            '{{ fillable }}' => $fillableContent,
            '{{fillable}}' => $fillableContent,
            '{{ fillable_array }}' => $fillableArray,
            '{{fillable_array}}' => $fillableArray,
            '{{ test_feature_class }}' => $modelName.'Test',
            '{{test_feature_class}}' => $modelName.'Test',
            '{{ test_unit_class }}' => $modelName.'UnitTest',
            '{{test_unit_class}}' => $modelName.'UnitTest',
            '{{ test_api_class }}' => $modelName.'ApiTest',
            '{{test_api_class}}' => $modelName.'ApiTest',
        ];

        return str_replace(array_keys($replacements), array_values($replacements), $stubContent);
    }

    /**
     * Get the configured view file extension
     *
     * @return string The view file extension (e.g., '.blade.php', '.vue', '.svelte')
     */
    private function getViewExtension(): string
    {
        $extension = config('turbomaker.views.extension', '.blade.php');

        // Ensure the extension starts with a dot
        if ($extension !== '' && ! str_starts_with($extension, '.')) {
            return '.'.$extension;
        }

        return $extension;
    }

    /**
     * Generate view content from stub file
     */
    private function generateViewFromStub(string $modelName, string $viewType): string
    {
        // Try to load the stub from the package
        $stubPath = __DIR__.'/../../stubs/view.'.$viewType.'.stub';

        if (! file_exists($stubPath)) {
            // Fallback to a basic view if stub doesn't exist
            return $this->generateBasicView($modelName, $viewType);
        }

        $stubContent = file_get_contents($stubPath);

        return $this->processViewStub($stubContent, $modelName);
    }

    /**
     * Whether the form partial is part of the generation
     */
    private function formsRequested(array $options): bool
    {
        return (bool) ($options['generate_forms'] ?? $options['forms'] ?? false);
    }

    /**
     * Generate a form view (view.form, view.create.form, view.edit.form) from its stub
     *
     * A stub published in resources/stubs/turbomaker takes precedence over the package one.
     */
    private function generateFormViewFromStub(string $modelName, string $stub): string
    {
        $stubContent = $this->getCustomStub($stub);

        if ($stubContent === null || $stubContent === '') {
            $stubContent = (string) file_get_contents(__DIR__.'/../../stubs/'.$stub.'.stub');
        }

        return $this->processViewStub($stubContent, $modelName);
    }

    /**
     * Process view stub with model data replacements
     */
    private function processViewStub(string $stubContent, string $modelName): string
    {
        $snakeName = Str::snake($modelName);
        $kebabName = Str::kebab($modelName);
        $studlyName = Str::studly($modelName);
        $pluralKebab = Str::kebab(Str::plural($modelName));
        $pluralStudly = Str::studly(Str::plural($modelName));
        $pluralSnake = Str::snake(Str::plural($modelName));

        // Replacements for view stubs
        $replacements = [
            '{{ studly_name }}' => $studlyName,
            '{{studly_name}}' => $studlyName,
            '{{ snake_name }}' => $snakeName,
            '{{snake_name}}' => $snakeName,
            '{{ kebab_name }}' => $kebabName,
            '{{kebab_name}}' => $kebabName,
            '{{ plural_kebab }}' => $pluralKebab,
            '{{plural_kebab}}' => $pluralKebab,
            '{{ plural_studly }}' => $pluralStudly,
            '{{plural_studly}}' => $pluralStudly,
            '{{ plural_snake }}' => $pluralSnake,
            '{{plural_snake}}' => $pluralSnake,
        ];

        return str_replace(array_keys($replacements), array_values($replacements), $stubContent);
    }

    /**
     * Generate a basic view as fallback when stub is not available
     */
    private function generateBasicView(string $modelName, string $viewType): string
    {
        $snakeName = Str::snake($modelName);
        $studlyName = Str::studly($modelName);
        $pluralKebab = Str::kebab(Str::plural($modelName));

        switch ($viewType) {
            case 'index':
                return "@extends('layouts.app')

@section('content')
<div class=\"container\">
    <h1>{$studlyName} List</h1>
    <a href=\"{{ route('{$pluralKebab}.create') }}\" class=\"btn btn-primary\">Create New</a>
    <table class=\"table mt-3\">
        <thead>
            <tr>
                <th>ID</th>
                <th>Name</th>
                <th>Actions</th>
            </tr>
        </thead>
        <tbody>
            @foreach(\${$snakeName}s as \${$snakeName})
            <tr>
                <td>{{ \${$snakeName}->id }}</td>
                <td>{{ \${$snakeName}->name }}</td>
                <td>
                    <a href=\"{{ route('{$pluralKebab}.show', \${$snakeName}) }}\">View</a>
                    <a href=\"{{ route('{$pluralKebab}.edit', \${$snakeName}) }}\">Edit</a>
                </td>
            </tr>
            @endforeach
        </tbody>
    </table>
    {{ \${$snakeName}s->links() }}
</div>
@endsection
";

            case 'create':
                return "@extends('layouts.app')

@section('content')
<div class=\"container\">
    <h1>Create {$studlyName}</h1>
    <form method=\"POST\" action=\"{{ route('{$pluralKebab}.store') }}\">
        @csrf
        <div class=\"form-group\">
            <label for=\"name\">Name</label>
            <input type=\"text\" class=\"form-control\" id=\"name\" name=\"name\" value=\"{{ old('name') }}\" required>
        </div>
        <button type=\"submit\" class=\"btn btn-primary mt-3\">Create</button>
        <a href=\"{{ route('{$pluralKebab}.index') }}\" class=\"btn btn-secondary mt-3\">Cancel</a>
    </form>
</div>
@endsection
";

            case 'edit':
                return "@extends('layouts.app')

@section('content')
<div class=\"container\">
    <h1>Edit {$studlyName}</h1>
    <form method=\"POST\" action=\"{{ route('{$pluralKebab}.update', \${$snakeName}) }}\">
        @csrf
        @method('PUT')
        <div class=\"form-group\">
            <label for=\"name\">Name</label>
            <input type=\"text\" class=\"form-control\" id=\"name\" name=\"name\" value=\"{{ old('name', \${$snakeName}->name) }}\" required>
        </div>
        <button type=\"submit\" class=\"btn btn-primary mt-3\">Update</button>
        <a href=\"{{ route('{$pluralKebab}.index') }}\" class=\"btn btn-secondary mt-3\">Cancel</a>
    </form>
</div>
@endsection
";

            case 'show':
                return "@extends('layouts.app')

@section('content')
<div class=\"container\">
    <h1>{$studlyName} Details</h1>
    <p><strong>ID:</strong> {{ \${$snakeName}->id }}</p>
    <p><strong>Name:</strong> {{ \${$snakeName}->name }}</p>
    <p><strong>Created:</strong> {{ \${$snakeName}->created_at }}</p>
    <p><strong>Updated:</strong> {{ \${$snakeName}->updated_at }}</p>
    <a href=\"{{ route('{$pluralKebab}.edit', \${$snakeName}) }}\" class=\"btn btn-warning\">Edit</a>
    <a href=\"{{ route('{$pluralKebab}.index') }}\" class=\"btn btn-secondary\">Back</a>
</div>
@endsection
";

            default:
                return "@extends('layouts.app')

@section('content')
<div class=\"container\">
    <h1>{$studlyName}</h1>
</div>
@endsection
";
        }
    }
}
