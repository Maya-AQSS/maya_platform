<?php

declare(strict_types=1);

namespace Maya\Profile\Repositories\Readers;

use Illuminate\Database\QueryException;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use Maya\Profile\Dtos\LanguageDto;
use Maya\Profile\Enums\Locale;
use Maya\Profile\Repositories\Contracts\LanguageReaderInterface;

/**
 * Lee los idiomas activos de la vista FDW `languages` (proyectada de Odoo
 * `res.lang`). Si la vista no existe o el FDW falla, lo registra y devuelve el
 * conjunto de locales con catálogo i18n de UI ({@see Locale}).
 *
 * Cache: TTL 5 min, key `languages:active:v2`. Guarda arrays y no DTO: con
 * `cache.serializable_classes = false` (Laravel 13) los objetos vuelven de Redis
 * como `__PHP_Incomplete_Class`. La v1 guardaba DTO; de ahí el cambio de clave.
 */
final class LanguageReader implements LanguageReaderInterface
{
    private const CACHE_KEY = 'languages:active:v2';

    private const CACHE_TTL = 300;

    /** Etiquetas nativas para el fallback por enum. */
    private const FALLBACK_LABELS = [
        'es' => 'Español',
        'va' => 'Valencià',
        'en' => 'English',
    ];

    public function active(): array
    {
        $languages = $this->readFromCache();

        if ($languages !== null) {
            return $languages;
        }

        try {
            $languages = $this->readFromView();
        } catch (QueryException $e) {
            Log::warning('Languages view unavailable, using the default ones', [
                'error' => $e->getPrevious()?->getMessage() ?? $e->getMessage(),
            ]);

            return $this->fallback();
        }

        Cache::put(self::CACHE_KEY, array_map(static fn (LanguageDto $l): array => $l->toArray(), $languages), self::CACHE_TTL);

        return $languages;
    }

    /**
     * @return list<LanguageDto>|null null si no hay entrada o no tiene la forma esperada
     */
    private function readFromCache(): ?array
    {
        $rows = Cache::get(self::CACHE_KEY);

        if (! is_array($rows)) {
            return null;
        }

        $languages = [];

        foreach ($rows as $row) {
            if (! is_string($row['code'] ?? null) || ! is_string($row['name'] ?? null) || ! is_bool($row['is_default'] ?? null)) {
                return null;
            }

            $languages[] = new LanguageDto($row['code'], $row['name'], $row['is_default']);
        }

        return $languages;
    }

    /**
     * @return list<LanguageDto>
     */
    private function readFromView(): array
    {
        $rows = DB::table('languages')
            ->select('code', 'name', 'is_default')
            ->orderByDesc('is_default')
            ->orderBy('code')
            ->get();

        if ($rows->isEmpty()) {
            return $this->fallback();
        }

        return $rows
            ->map(fn ($r): LanguageDto => new LanguageDto(
                code: (string) $r->code,
                name: (string) $r->name,
                isDefault: (bool) $r->is_default,
            ))
            ->values()
            ->all();
    }

    /**
     * @return list<LanguageDto>
     */
    private function fallback(): array
    {
        $default = Locale::default();

        return array_map(
            fn (Locale $l): LanguageDto => new LanguageDto(
                code: $l->value,
                name: self::FALLBACK_LABELS[$l->value] ?? $l->value,
                isDefault: $l === $default,
            ),
            Locale::cases(),
        );
    }
}
