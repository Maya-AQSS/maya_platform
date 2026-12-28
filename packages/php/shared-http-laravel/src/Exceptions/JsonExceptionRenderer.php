<?php

declare(strict_types=1);

namespace Maya\Http\Exceptions;

use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Auth\AuthenticationException;
use Illuminate\Database\Eloquent\ModelNotFoundException;
use Illuminate\Database\QueryException;
use Illuminate\Http\Exceptions\HttpResponseException;
use Illuminate\Http\Request;
use Illuminate\Routing\Exceptions\BackedEnumCaseNotFoundException;
use Illuminate\Validation\ValidationException;
use Symfony\Component\HttpKernel\Exception\AccessDeniedHttpException;
use Symfony\Component\HttpKernel\Exception\HttpExceptionInterface;
use Symfony\Component\HttpKernel\Exception\MethodNotAllowedHttpException;
use Symfony\Component\HttpKernel\Exception\NotFoundHttpException;
use Symfony\Component\HttpKernel\Exception\TooManyRequestsHttpException;
use Symfony\Component\HttpKernel\Exception\UnauthorizedHttpException;
use Symfony\Component\HttpFoundation\Response as SymfonyResponse;

/**
 * Registers a uniform JSON error renderer for `api/*` routes.
 *
 * ## Usage
 * ```php
 * // bootstrap/app.php
 * ->withExceptions(function (Exceptions $exceptions): void {
 *     JsonExceptionRenderer::register($exceptions);
 * })
 * ```
 *
 * ## Exception → HTTP status map (default)
 * | Exception class                           | Status |
 * |-------------------------------------------|--------|
 * | UnauthorizedHttpException                 | 401    |
 * | AuthenticationException                   | 401    |
 * | AccessDeniedHttpException                 | 403    |
 * | AuthorizationException                    | 403    |
 * | NotFoundHttpException + ModelNotFound*    | 404    |
 * | MethodNotAllowedHttpException             | 405    |
 * | ValidationException                       | $e->status (422 by default) |
 * | TooManyRequestsHttpException              | 429    |
 * | Any other HttpExceptionInterface          | $e->getStatusCode() |
 * | Anything else                             | 500    |
 *
 * `HttpResponseException` is left to Laravel: it already carries its own response.
 * Headers set on an HTTP exception (`Retry-After`, `Allow`…) are kept.
 *
 * *Laravel's handler converts `ModelNotFoundException` into `NotFoundHttpException`
 * before calling the render callbacks, so it reaches this renderer as a 404.
 *
 * ## Response body
 * Always `{"message": "..."}`. Adds `{"errors": {...}}` for `ValidationException`.
 *
 * ## Production safety
 * In non-debug mode, raw 500 exception messages and the ones Laravel writes for a missing
 * model or enum case (they name the class) are replaced with a generic message
 * to avoid leaking implementation details.
 *
 * ## Custom overrides
 * The `$overrides` array maps exception class names to HTTP status codes:
 * ```php
 * JsonExceptionRenderer::register($exceptions, [
 *     \App\Exceptions\ServiceUnavailableException::class => 503,
 * ]);
 * ```
 *
 * ## Source provenance
 * Consolidated from:
 * - `maya_authorization/backend/bootstrap/app.php` lines 32-58 (main map + ValidationException errors)
 * - `maya_logs/backend/bootstrap/app.php` lines 33-69 (AuthorizationException with GateResponse code)
 *
 * The logs approach (extract `GateResponse::code()`) was intentionally NOT merged here
 * because it is specific to the authorization service's API contract (`{"error":{"code":"...",
 * "message":"..."}}`), which differs from the standard `{"message":"..."}` envelope used
 * by all other services. Apps that need the enriched AuthorizationException body should
 * add their own `renderable()` after calling this method, or pass an override.
 */
final class JsonExceptionRenderer
{
    /**
     * Register the JSON renderer on the given exception configurator.
     *
     * @param  object                 $exceptions  The exception configurator (provides `render(callable)` or `renderable(callable)`).
     * @param  array<class-string, int> $overrides  Optional map of exception class → HTTP status to override defaults.
     */
    public static function register(object $exceptions, array $overrides = []): void
    {
        $renderMethod = method_exists($exceptions, 'renderable') ? 'renderable' : 'render';

        // Antes de registrarla y de responder: los logs tienen otros lectores que la tabla.
        if (method_exists($exceptions, 'map')) {
            $exceptions->map(QueryException::class, self::withoutRowValues(...));
        }

        $exceptions->{$renderMethod}(function (\Throwable $e, Request $request) use ($overrides) {
            if (!$request->expectsJson() && !$request->is('api/*')) {
                return null;
            }

            // Lanzada desde un middleware llega hasta aquí, y un 500 taparía su respuesta.
            if ($e instanceof HttpResponseException) {
                return null;
            }

            $status = self::resolveStatus($e, $overrides);
            $body   = self::buildBody($e, $status);

            return response()->json($body, $status, $e instanceof HttpExceptionInterface ? $e->getHeaders() : []);
        });
    }

    /**
     * PostgreSQL cita la fila en las líneas que siguen a la primera (DETAIL, CONTEXT). Se quitan de
     * la propia excepción, para no perder su traza. Los valores de la consulta los oculta la opción
     * `mask_bindings_in_exception_messages` de la conexión.
     */
    private static function withoutRowValues(QueryException $e): QueryException
    {
        $driverMessage = $e->getPrevious()?->getMessage() ?? '';
        $summary = explode("\n", $driverMessage)[0];

        if ($summary !== $driverMessage) {
            $setMessage = \Closure::bind(static function (\Exception $target, string $message): void {
                $target->message = $message;
            }, null, QueryException::class);

            $setMessage($e, str_replace($driverMessage, $summary, $e->getMessage()));
            $setMessage($e->getPrevious(), $summary);
        }

        return $e;
    }

    /**
     * Resolve the HTTP status code for the given throwable.
     *
     * @param  array<class-string, int> $overrides
     */
    private static function resolveStatus(\Throwable $e, array $overrides): int
    {
        // Check explicit overrides first
        foreach ($overrides as $class => $code) {
            if ($e instanceof $class) {
                return $code;
            }
        }

        return match (true) {
            $e instanceof UnauthorizedHttpException  => 401,
            $e instanceof AuthenticationException    => 401,
            $e instanceof AccessDeniedHttpException  => 403,
            $e instanceof AuthorizationException     => $e->status() ?? 403,
            $e instanceof NotFoundHttpException      => 404,
            $e instanceof MethodNotAllowedHttpException => 405,
            $e instanceof ValidationException        => $e->status,
            $e instanceof TooManyRequestsHttpException => 429,
            $e instanceof HttpExceptionInterface     => $e->getStatusCode(),
            default                                  => 500,
        };
    }

    /**
     * Build the JSON body for the response.
     *
     * @return array<string, mixed>
     */
    private static function buildBody(\Throwable $e, int $status): array
    {
        if ($e instanceof ValidationException) {
            return [
                'message' => $e->getMessage(),
                'errors'  => $e->errors(),
            ];
        }

        // In production, do not forward raw server-error messages (5xx).
        // 4xx messages are intentional (abort(403, '...'), policies) and pass through.
        if ($status >= 500 && !config('app.debug', false)) {
            return ['message' => SymfonyResponse::$statusTexts[$status] ?? 'Server Error'];
        }

        if (self::namesInternalClass($e) && !config('app.debug', false)) {
            return ['message' => SymfonyResponse::$statusTexts[$status] ?? 'Not Found'];
        }

        return ['message' => $e->getMessage()];
    }

    /**
     * Mensajes que redacta Laravel («No query results for model [App\Models\X]»).
     * Un `ModelNotFoundException` con mensaje propio no lleva modelo y pasa tal cual.
     */
    private static function namesInternalClass(\Throwable $e): bool
    {
        $cause = $e->getPrevious();

        return $cause !== null
            && $e->getMessage() === $cause->getMessage()
            && ($cause instanceof BackedEnumCaseNotFoundException
                || ($cause instanceof ModelNotFoundException && (string) $cause->getModel() !== ''));
    }
}
