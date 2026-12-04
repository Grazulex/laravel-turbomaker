<?php

declare(strict_types=1);

namespace Grazulex\LaravelTurbomaker\Console\Concerns;

use Grazulex\LaravelTurbomaker\Generators\ModuleGenerator;

/**
 * Prints the plan returned by ModuleGenerator::plan() for the --dry-run option
 */
trait DisplaysDryRun
{
    /**
     * @param  array<string, list<array{path: string, status: string}>>  $plan
     */
    private function displayDryRun(array $plan): void
    {
        $this->info('🔍 Dry run: no file has been written.');
        $this->line('📁 Files that would be written:');

        $counts = [
            ModuleGenerator::PLAN_CREATE => 0,
            ModuleGenerator::PLAN_OVERWRITE => 0,
            ModuleGenerator::PLAN_EXISTS => 0,
        ];

        foreach ($plan as $type => $files) {
            if ($files === []) {
                continue;
            }

            $this->line("  <fg=cyan>{$type}:</>");

            foreach ($files as $file) {
                $counts[$file['status']] = ($counts[$file['status']] ?? 0) + 1;
                $relativePath = str_replace(base_path().'/', '', $file['path']);

                $label = match ($file['status']) {
                    ModuleGenerator::PLAN_OVERWRITE => '<fg=yellow>overwrite</>',
                    ModuleGenerator::PLAN_EXISTS => '<fg=red>exists</>   ',
                    default => '<fg=green>create</>   ',
                };

                $this->line("    {$label} {$relativePath}");
            }
        }

        $this->newLine();
        $this->line(sprintf(
            'Summary: %d to create, %d to overwrite, %d already existing.',
            $counts[ModuleGenerator::PLAN_CREATE],
            $counts[ModuleGenerator::PLAN_OVERWRITE],
            $counts[ModuleGenerator::PLAN_EXISTS]
        ));

        if ($counts[ModuleGenerator::PLAN_EXISTS] > 0) {
            $this->warn('⚠️  Without --force, the generation would stop because some files already exist: nothing would be written.');
            $this->line('Use --force to overwrite them.');
        }
    }
}
