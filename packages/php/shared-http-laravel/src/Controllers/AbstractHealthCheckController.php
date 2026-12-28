<?php

namespace Maya\Http\Controllers;

use Illuminate\Http\JsonResponse;
use Illuminate\Routing\Controller;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Log;
use Maya\Http\Health\HealthCheck;
use Throwable;

/**
 * Controlador base con tres endpoints estándar:
 *  - GET /health        (alias `index()`): estado completo de todos los checks
 *  - GET /health/live   (alias `live()`):  liveness — siempre 200, no toca dependencias
 *  - GET /health/ready  (alias `ready()`): readiness — agrega checks marcados como críticos
 *
 * Las apps deben extender este controlador y declarar:
 *
 *   protected function checks(): array {
 *       return [new \Maya\Http\Health\DatabaseHealthCheck(), new \Maya\Http\Health\RedisHealthCheck()];
 *   }
 *
 *   // Opcional: subset usado en /ready (por defecto = checks())
 *   protected function readinessChecks(): array { ... }
 *
 * Son endpoints sin autenticación: solo responden el estado de cada check. El
 * `message` de los que fallan (host, usuario, SQL…) va al log. Como cualquiera puede llamarlos,
 * cada check avisa una vez por minuto; las repeticiones se anotan en `info`.
 */
abstract class AbstractHealthCheckController extends Controller
{
    /**
     * Lista de checks completos (/health).
     *
     * @return array<int, HealthCheck>
     */
    abstract protected function checks(): array;

    /**
     * Lista de checks usados en /ready. Por defecto, los mismos que /health.
     *
     * @return array<int, HealthCheck>
     */
    protected function readinessChecks(): array
    {
        return $this->checks();
    }

    public function index(): JsonResponse
    {
        return $this->runChecks($this->checks());
    }

    public function live(): JsonResponse
    {
        return response()->json(['status' => 'ok']);
    }

    public function ready(): JsonResponse
    {
        return $this->runChecks($this->readinessChecks());
    }

    /**
     * @param  array<int, HealthCheck>  $checks
     */
    private function runChecks(array $checks): JsonResponse
    {
        $results = [];
        $allOk   = true;

        foreach ($checks as $check) {
            $result = $check->check();
            $status = $result['status'] ?? 'error';
            $results[$check->name()] = ['status' => $status];
            if ($status !== 'ok') {
                $allOk = false;
                Log::log($this->isFirstInAMinute($check->name()) ? 'warning' : 'info', 'Health check failed', [
                    'check'  => $check->name(),
                    'detail' => $result['message'] ?? null,
                ]);
            }
        }

        return response()->json(
            [
                'status' => $allOk ? 'ok' : 'degraded',
                'checks' => $results,
            ],
            $allOk ? 200 : 503,
        );
    }

    private function isFirstInAMinute(string $check): bool
    {
        $key = "health_failure:{$check}";

        try {
            return Cache::add($key, 1, 60);
        } catch (Throwable) {
            // Lo que falla puede ser la propia caché: el límite pasa a los ficheros de este pod.
            return rescue(fn (): bool => Cache::store('file')->add($key, 1, 60), true, false);
        }
    }
}
