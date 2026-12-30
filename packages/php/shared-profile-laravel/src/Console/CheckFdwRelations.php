<?php

declare(strict_types=1);

namespace Maya\Profile\Console;

use Illuminate\Console\Attributes\Description;
use Illuminate\Console\Attributes\Signature;
use Illuminate\Console\Command;
use Illuminate\Database\Migrations\Migrator;
use Illuminate\Support\Facades\Schema;
use Maya\Profile\Migrations;

/**
 * Hasta la 0.23, una migración FDW que fallaba podía quedar como aplicada sin haber creado nada:
 * la tabla `migrations` no demuestra que las vistas existan. Cómo repararlo, en el README.
 */
#[Signature('maya:fdw-check')]
#[Description('Comprueba que existen las vistas FDW que las migraciones dan por creadas')]
final class CheckFdwRelations extends Command
{
    public function handle(Migrator $migrator): int
    {
        $applied = $migrator->repositoryExists() ? $migrator->getRepository()->getRan() : [];
        $missing = [];

        foreach ($this->relations() as $path => $relations) {
            $migrations = array_map(static fn (string $file): string => basename($file, '.php'), glob($path.'/*.php') ?: []);

            if (array_intersect($migrations, $applied) === []) {
                continue;
            }

            foreach ($relations as $relation) {
                if (! Schema::hasTable($relation) && ! Schema::hasView($relation)) {
                    $missing[] = $relation;
                    $this->error(sprintf('Falta «%s», aunque las migraciones de %s constan como aplicadas.', $relation, basename($path)));
                }
            }
        }

        if ($missing !== []) {
            return self::FAILURE;
        }

        $this->info('Las vistas FDW de las migraciones aplicadas existen.');

        return self::SUCCESS;
    }

    /** @return array<string, list<string>> directorio de migraciones => relaciones que deja */
    private function relations(): array
    {
        return [
            Migrations::users() => ['users'],
            Migrations::teams() => ['teams', 'team_members'],
            Migrations::academicAssignments() => ['user_study_types', 'user_studies', 'user_course_modules'],
            Migrations::academicCatalogs() => ['study_types', 'studies', 'course_modules'],
            Migrations::userPermissions() => ['user_resolved_permissions'],
            Migrations::languages() => ['languages'],
        ];
    }
}
