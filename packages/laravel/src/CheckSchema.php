<?php

declare(strict_types=1);

namespace UseFlex\MediaStudio;

use Illuminate\Console\Command;
use Illuminate\Database\Migrations\Migrator;

final class CheckSchema extends Command
{
    protected $signature = 'media-studio:schema:check';

    protected $description = 'Fail if any required Media Studio migration has not been applied';

    public function handle(Migrator $migrator): int
    {
        $missing = self::missing($migrator);

        if ($missing === []) {
            $this->info('All required Media Studio migrations are applied.');

            return self::SUCCESS;
        }

        $this->error('Unapplied Media Studio migrations:');
        foreach ($missing as $name) {
            $this->line('  '.$name);
        }

        return self::FAILURE;
    }

    public static function missing(Migrator $migrator): array
    {
        $required = $migrator->getMigrationFiles(__DIR__.'/../database/migrations');
        $repository = $migrator->getRepository();
        $applied = $repository->repositoryExists() ? $repository->getRan() : [];
        $applied = array_fill_keys(array_map(self::migrationKey(...), $applied), true);

        return array_filter(array_keys($required), static fn (string $name): bool => ! isset($applied[self::migrationKey($name)]));
    }

    private static function migrationKey(string $name): string
    {
        // Laravel can replace the package timestamp when publishing a migration.
        return preg_replace('/^\d{4}_\d{2}_\d{2}_\d{6}_/', '', $name);
    }
}
