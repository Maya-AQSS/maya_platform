<?php

declare(strict_types=1);

namespace Maya\Http\Support;

use Illuminate\Http\Middleware\HandleCors;

/**
 * Registers the middleware configuration that is common across all Maya API services.
 *
 * ## Usage
 * ```php
 * // bootstrap/app.php
 * ->withMiddleware(function (Middleware $middleware): void {
 *     CommonMiddleware::register($middleware, [
 *         'jwt'        => \Maya\Auth\Middleware\JwtMiddleware::class,
 *         'permission' => \Maya\Auth\Middleware\RequirePermissionMiddleware::class,
 *     ]);
 * })
 * ```
 *
 * ## What it registers (always)
 * - `HandleCors::class` prepended to the `api` middleware group.
 * - `trustProxies(at: ...)` — required behind Traefik/load-balancers.
 *
 * ## Trusted proxies resolution (in order)
 * 1. Explicit `'trustProxies'` option (`string|array|false`).
 * 2. Env `TRUSTED_PROXIES` (comma-separated list of IP/CIDR), e.g.
 *    `10.42.0.0/16,10.224.236.0/23`.
 * 3. Fallback `'*'`, only in the `local` and `testing` environments (dev/Compose).
 *    **Anywhere else it is insecure**: always set `TRUSTED_PROXIES` to the CIDR
 *    Traefik connects from — the K3s pod CIDR (`10.42.0.0/16` by default). The
 *    maya-common chart sets it in the ConfigMap (`config.TRUSTED_PROXIES`).
 *    Serving HTTP without it throws; on the console (artisan: image build,
 *    `config:cache`, migrations, workers) no proxy is trusted (`[]`) instead,
 *    since there are no requests to protect.
 *
 * 2 and 3 are resolved once the application has booted: `withMiddleware()` runs
 * before Laravel loads the `.env` file, so the variable would look unset.
 *
 * ## Options
 * | Key                 | Type                          | Default | Description                                                                  |
 * |---------------------|-------------------------------|---------|------------------------------------------------------------------------------|
 * | `trustProxies`      | `bool\|string\|array`         | `true`  | `false` = skip; `true` = resolve from env; `string\|array` = explicit value. |
 * | `trimStringsExcept` | `string[]`                    | `[]`    | If non-empty, calls `trimStrings(except: [...])`.                            |
 * | `apiPrepend`        | `class-string[]`              | `[]`    | Extra middleware prepended after HandleCors.                                 |
 *
 * ## Source provenance
 * Pattern extracted from the five Maya backend `bootstrap/app.php` files:
 *
 * | Service       | CORS prepend | trustProxies | trimStrings except     | Extra API prepend            |
 * |---------------|:---:|:---:|------------------------|------------------------------|
 * | maya_dms      |  ✓  |  —  | content.*, description.*, default_content.* | —         |
 * | maya_dashboard|  ✓  |  —  | —                      | —                            |
 * | maya_authorization | ✓ | — | —                     | —                            |
 * | maya_audit    |  ✓  |  ✓  | —                      | —                            |
 * | maya_logs     |  ✓  |  ✓  | —                      | SetLocaleFromAcceptLanguage  |
 *
 * Only `HandleCors` + `trustProxies` appear in 2+ services and are genuinely universal.
 * The rest are service-specific and must be passed as parameters.
 */
final class CommonMiddleware
{
    /**
     * Register common middleware on the given configurator.
     *
     * @param  object  $middleware  The Middleware configurator (Illuminate\Foundation\Configuration\Middleware or compatible).
     * @param  array<string, class-string>  $aliases  Alias → FQCN map for `$middleware->alias()`.
     * @param  array<string, mixed>  $options  See class docblock for supported keys.
     */
    public static function register(object $middleware, array $aliases = [], array $options = []): void
    {
        $trustProxies = $options['trustProxies'] ?? true;
        $trimStringsExcept = $options['trimStringsExcept'] ?? [];
        $apiPrepend = $options['apiPrepend'] ?? [];

        // 1. Trust proxies (Traefik / load-balancers)
        if ($trustProxies !== false) {
            $explicit = self::explicitProxies($trustProxies);
            if ($explicit !== null) {
                $middleware->trustProxies(at: $explicit);
            } else {
                app()->booted(static fn () => $middleware->trustProxies(at: self::proxiesFromEnvironment()));
            }
        }

        // 2. CORS must be first in the API group (before auth/throttle middleware)
        $prepend = array_merge([HandleCors::class], $apiPrepend);
        $middleware->api(prepend: $prepend);

        // 3. Alias registration (service-specific)
        if ($aliases !== []) {
            $middleware->alias($aliases);
        }

        // 4. TrimStrings exclusions (service-specific rich-content fields)
        if ($trimStringsExcept !== []) {
            $middleware->trimStrings(except: $trimStringsExcept);
        }
    }

    /**
     * @param  mixed  $option  Raw option value (`true`, string, or array).
     * @return string|array<int, string>|null  `null` = resolve from the environment.
     */
    private static function explicitProxies(mixed $option): string|array|null
    {
        if (is_string($option) && $option !== '') {
            return $option;
        }

        if (is_array($option) && $option !== []) {
            return array_values(array_map('strval', $option));
        }

        return null;
    }

    /**
     * @return string|array<int, string>
     */
    private static function proxiesFromEnvironment(): string|array
    {
        // Read from $_ENV first (phpdotenv may populate it without putenv,
        // in which case getenv() alone would miss it), then process env.
        $envValue = $_ENV['TRUSTED_PROXIES'] ?? getenv('TRUSTED_PROXIES');
        if ($envValue !== false && trim((string) $envValue) !== '') {
            $items = array_values(array_filter(array_map('trim', explode(',', (string) $envValue)), static fn (string $v): bool => $v !== ''));
            if ($items !== []) {
                return count($items) === 1 ? $items[0] : $items;
            }
        }

        // No explicit value and no TRUSTED_PROXIES: the insecure '*' fallback is for
        // dev/Compose only (trusting any proxy enables X-Forwarded-* spoofing).
        if (app()->environment('local', 'testing')) {
            return '*';
        }

        // On the console there are no HTTP requests: trust no proxy instead of
        // failing (artisan runs at image build time without the chart's config).
        if (self::runningInConsole()) {
            return [];
        }

        throw new \RuntimeException(
            'TRUSTED_PROXIES must be set explicitly outside local (the CIDR Traefik connects from, e.g. the K3s '
            .'pod CIDR such as 10.42.0.0/16). Refusing to trust all proxies ("*").'
        );
    }

    /** SAPI forced by the tests (null = the real PHP_SAPI). */
    private static ?string $sapi = null;

    /**
     * @internal Tests only: simulate a SAPI (e.g. `fpm-fcgi`) to cover the HTTP path.
     */
    public static function forceSapiForTesting(?string $sapi): void
    {
        self::$sapi = $sapi;
    }

    private static function runningInConsole(): bool
    {
        return in_array(self::$sapi ?? PHP_SAPI, ['cli', 'phpdbg'], true);
    }
}
