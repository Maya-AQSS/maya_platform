<?php

declare(strict_types=1);

namespace Maya\Platform\Support;

use Illuminate\Support\Facades\Cache;
use LogicException;

/**
 * Trait para servicios que cachean opciones de filtros dropdown.
 *
 * Uso:
 *
 *     class ApplicationService
 *     {
 *         use CachesFilterOptions;
 *
 *         public function pluckForFilter(string $scope): array
 *         {
 *             return $this->rememberFilterOptions(
 *                 'applications:pluck_for_filter:v1:'.$scope,
 *                 300,
 *                 fn (): array => $this->repository->pluckForFilter($scope),
 *             );
 *         }
 *     }
 */
trait CachesFilterOptions
{
    /**
     * Recupera opciones de filtro de la caché o las computa y almacena.
     *
     * El resolver debe devolver arrays o escalares. Los objetos (DTO, Collection) solo
     * valen si `cache.serializable_classes` los admite: si no, Redis los devuelve como
     * `__PHP_Incomplete_Class` a partir de la segunda lectura.
     *
     * @template T
     * @param  callable(): T  $resolver
     * @return T
     *
     * @throws LogicException si las opciones llevan un objeto que la caché no puede devolver
     */
    protected function rememberFilterOptions(string $key, int $ttl, callable $resolver): mixed
    {
        $options = Cache::remember($key, $ttl, $resolver);

        $this->assertFilterOptionsAreCacheable($key, $options);

        return $options;
    }

    /**
     * Falla ya en la primera lectura y con cualquier almacén: el `array` de las pruebas
     * no serializa, así que sin esto el fallo solo se vería en producción.
     */
    private function assertFilterOptionsAreCacheable(string $key, mixed $options): void
    {
        $allowed = config('cache.serializable_classes');

        if ($allowed === null || $allowed === true) {
            return;
        }

        $values = [$options];

        array_walk_recursive($values, static function (mixed $value) use ($key, $allowed): void {
            if (is_object($value) && ! in_array($value::class, (array) $allowed, true)) {
                throw new LogicException(sprintf(
                    'Las opciones de filtro «%s» llevan un objeto %s que cache.serializable_classes no admite: '
                    .'al leerlas de la caché volvería incompleto. Devuelve arrays o escalares.',
                    $key,
                    $value::class,
                ));
            }
        });
    }
}
