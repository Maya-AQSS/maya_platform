<?php

declare(strict_types=1);

namespace Maya\Profile\Repositories\Readers;

use Illuminate\Database\Query\Builder;
use Illuminate\Database\QueryException;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use Maya\Profile\Repositories\Contracts\AcademicDataReaderInterface;

/**
 * Reader compartido del ámbito académico/equipos del usuario.
 *
 * Consume las FDW locales que cada app proyecta vía `Migrations::academicAssignments()`
 * y `Migrations::teams()`:
 *
 *  - `user_study_types` → `study_type_ids`
 *  - `user_studies`     → `study_ids`
 *  - `user_course_modules` → `module_ids`
 *  - `team_members` → `team_ids`
 *
 * `read()` devuelve la forma minimal cross-app (solo IDs). Las apps que
 * necesiten los objetos completos de team (id+name+role+description+
 * is_department) llaman a `loadTeamsWithDetails()` por separado — esto se
 * limita a `maya_dms`. El resto de apps NO incluyen `teams[]` en `/me`.
 *
 * Lo usan tanto `FdwAcademicResolver` (apps periféricas: audit/logs/dashboard)
 * como resolvers app-específicos que NO leen permisos de FDW sino de su propio
 * service local (caso `maya_authorization`, `maya_dms`).
 *
 * Degradación: cada bloque tiene su propio try/catch. Si una vista FDW no está
 * disponible (test sin tabla, conexión rota, etc.), se registra y el campo se
 * devuelve como array vacío, nunca null. Solo se captura `QueryException`: los
 * demás errores son fallos de programación o de la caché y no se ocultan.
 *
 * Cache: TTL 5 min, key `me_academic:{userId}`; 30 s si ha fallado algún bloque,
 * para no dar por «sin asignaciones» lo que era una avería. Independiente del
 * cache de permisos para permitir invalidaciones disjuntas.
 */
final class AcademicDataReader implements AcademicDataReaderInterface
{
    private const CACHE_TTL = 300;
    private const CACHE_TTL_ERROR = 30;

    /**
     * @return array{
     *   study_type_ids: list<string>,
     *   study_ids: list<string>,
     *   module_ids: list<string>,
     *   department_ids: list<string>,
     *   team_ids: list<string>,
     * }
     */
    public function read(string $userId): array
    {
        if ($userId === '') {
            return $this->empty();
        }

        $cached = Cache::get($this->cacheKey($userId));
        if (is_array($cached)) {
            return $cached;
        }

        $studyTypes = $this->pluckIds('user_study_types', 'study_type_id', $userId);
        $studies    = $this->pluckIds('user_studies', 'study_id', $userId);
        $modules    = $this->pluckIds('user_course_modules', 'module_id', $userId);
        $teams      = $this->loadTeamIdsSplit($userId);

        $payload = [
            'study_type_ids' => $studyTypes['rows'],
            'study_ids'      => $studies['rows'],
            'module_ids'     => $modules['rows'],
            'department_ids' => $teams['department_ids'],
            'team_ids'       => $teams['team_ids'],
        ];

        Cache::put($this->cacheKey($userId), $payload, $this->ttl($studyTypes, $studies, $modules, $teams));

        return $payload;
    }

    /**
     * Devuelve los objetos completos de team (id+name+description+role+
     * is_department) del usuario. Pensado para apps que materializan equipos
     * en su /me (maya_dms). No forma parte de `read()` para mantener la
     * forma cross-app minimal.
     *
     * @return list<array{id:string,name:string,description:?string,role:string,is_department:bool}>
     */
    public function loadTeamsWithDetails(string $userId): array
    {
        if ($userId === '') {
            return [];
        }

        return $this->loadTeams($userId);
    }

    public function invalidate(string $userId): void
    {
        Cache::forget($this->cacheKey($userId));
        Cache::forget($this->detailedCacheKey($userId));
    }

    /**
     * Variante enriquecida del contexto académico: devuelve objetos completos
     * (id, code, name) en lugar de solo ids. Pensada para vistas de admin
     * (maya_authorization.UserManagementPage) y perfil (maya_dashboard.ProfilePage).
     *
     * Cada bloque tiene su propio try/catch — si una FDW catálogo no está
     * disponible, ese bloque devuelve `[]` y `_status[block] = 'unavailable'`.
     * Esto permite distinguir "usuario sin asignaciones" (`[]` + status `ok`)
     * de "FDW caída" (`[]` + status `unavailable`).
     *
     * Cache asimétrico: TTL completo si todo es `ok`, TTL corto si algún
     * bloque está `unavailable` (para que se reintente pronto al recuperar
     * la FDW).
     *
     * @return array{
     *   study_types: list<array{id:string, code:string, name:string}>,
     *   studies:     list<array{id:string, code:string, name:string, study_type_id:string}>,
     *   modules:     list<array{id:string, code:string, name:string, study_id:string}>,
     *   teams:       list<array{id:string, code:string, name:string, is_department:bool}>,
     *   _status:     array{study_types:string, studies:string, modules:string, teams:string},
     * }
     */
    public function readDetailed(string $userId): array
    {
        if ($userId === '') {
            return $this->emptyDetailed();
        }

        $cacheKey = $this->detailedCacheKey($userId);
        $cached = Cache::get($cacheKey);
        if (is_array($cached)) {
            return $cached;
        }

        $studies      = $this->loadStudies($userId);
        $modules      = $this->loadCourseModules($userId);
        $teams        = $this->loadTeamsDetailed($userId);
        $studyTypes   = $this->loadStudyTypes($userId);

        $payload = [
            'study_types' => $studyTypes['rows'],
            'studies'     => $studies['rows'],
            'modules'     => $modules['rows'],
            'teams'       => $teams['rows'],
            '_status'     => [
                'study_types' => $studyTypes['status'],
                'studies'     => $studies['status'],
                'modules'     => $modules['status'],
                'teams'       => $teams['status'],
            ],
        ];

        Cache::put($cacheKey, $payload, $this->ttl($studies, $modules, $teams, $studyTypes));

        return $payload;
    }

    /**
     * @return array{rows: list<array{id:string, code:string, name:string, study_type_id:string}>, status: string}
     */
    private function loadStudies(string $userId): array
    {
        try {
            $rows = $this->joinByText(DB::table('user_studies as us'), 'studies as s', 's.id', 'us.study_id')
                ->where('us.user_id', '=', $userId)
                ->select('s.id', 's.code', 's.name', 's.study_type_id')
                ->get()
                ->map(static fn ($row): array => [
                    'id'            => (string) $row->id,
                    'code'          => (string) ($row->code ?? ''),
                    'name'          => (string) ($row->name ?? ''),
                    'study_type_id' => (string) ($row->study_type_id ?? ''),
                ])
                ->values()
                ->all();

            return ['rows' => $rows, 'status' => 'ok'];
        } catch (QueryException $e) {
            return $this->unavailable('studies', $e);
        }
    }

    /**
     * @return array{rows: list<array{id:string, code:string, name:string, study_id:string}>, status: string}
     */
    private function loadCourseModules(string $userId): array
    {
        try {
            $rows = $this->joinByText(DB::table('user_course_modules as ucm'), 'course_modules as cm', 'cm.id', 'ucm.module_id')
                ->where('ucm.user_id', '=', $userId)
                ->select('cm.id', 'cm.code', 'cm.name', 'cm.study_id')
                ->get()
                ->map(static fn ($row): array => [
                    'id'       => (string) $row->id,
                    'code'     => (string) ($row->code ?? ''),
                    'name'     => (string) ($row->name ?? ''),
                    'study_id' => (string) ($row->study_id ?? ''),
                ])
                ->values()
                ->all();

            return ['rows' => $rows, 'status' => 'ok'];
        } catch (QueryException $e) {
            return $this->unavailable('course_modules', $e);
        }
    }

    /**
     * @return array{rows: list<array{id:string, code:string, name:string, is_department:bool}>, status: string}
     */
    private function loadTeamsDetailed(string $userId): array
    {
        try {
            $rows = $this->joinByText(DB::table('team_members as tm'), 'teams as t', 't.id', 'tm.team_id')
                ->where('tm.user_id', '=', $userId)
                ->whereNull('t.deleted_at')
                ->select('t.id', 't.code', 't.name', 't.is_department')
                ->get()
                ->map(static fn ($row): array => [
                    'id'            => (string) $row->id,
                    'code'          => (string) ($row->code ?? ''),
                    'name'          => (string) ($row->name ?? ''),
                    'is_department' => (bool) ($row->is_department ?? false),
                ])
                ->values()
                ->all();

            return ['rows' => $rows, 'status' => 'ok'];
        } catch (QueryException $e) {
            return $this->unavailable('teams', $e);
        }
    }

    /**
     * Catálogo de tipos de estudio asignados al usuario, resuelto vía JOIN con
     * la vista FDW `study_types` (proyectada desde `res_company`). El
     * `study_type_id` en `user_study_types` es `res_company.id`, mismo
     * identificador usado en `studies.study_type_id` (vía `maya_core_study.company_id`).
     *
     * @return array{rows: list<array{id:string, code:string, name:string}>, status: string}
     */
    private function loadStudyTypes(string $userId): array
    {
        try {
            $rows = $this->joinByText(DB::table('user_study_types as ust'), 'study_types as st', 'st.id', 'ust.study_type_id')
                ->where('ust.user_id', '=', $userId)
                ->distinct()
                ->select('st.id', 'st.code', 'st.name')
                ->get()
                ->map(static fn ($row): array => [
                    'id'   => (string) $row->id,
                    'code' => (string) ($row->code ?? ''),
                    'name' => (string) ($row->name ?? ''),
                ])
                ->values()
                ->all();

            return ['rows' => $rows, 'status' => 'ok'];
        } catch (QueryException $e) {
            return $this->unavailable('study_types', $e);
        }
    }

    /**
     * @return array{study_types: list<array{id:string, code:string, name:string}>, studies: list<array{id:string, code:string, name:string, study_type_id:string}>, modules: list<array{id:string, code:string, name:string}>, teams: list<array{id:string, code:string, name:string, is_department:bool}>, _status: array{study_types:string, studies:string, modules:string, teams:string}}
     */
    private function emptyDetailed(): array
    {
        return [
            'study_types' => [],
            'studies'     => [],
            'modules'     => [],
            'teams'       => [],
            '_status'     => [
                'study_types' => 'ok',
                'studies'     => 'ok',
                'modules'     => 'ok',
                'teams'       => 'ok',
            ],
        ];
    }

    /**
     * @param  array{status: string}  ...$blocks
     */
    private function ttl(array ...$blocks): int
    {
        return in_array('unavailable', array_column($blocks, 'status'), true) ? self::CACHE_TTL_ERROR : self::CACHE_TTL;
    }

    /**
     * @return array{rows: list<never>, status: string}
     */
    private function unavailable(string $block, QueryException $e): array
    {
        Log::warning('Academic data unavailable', [
            'block' => $block,
            'error' => $e->getPrevious()?->getMessage() ?? $e->getMessage(),
        ]);

        return ['rows' => [], 'status' => 'unavailable'];
    }

    /**
     * Join por identificador entre vistas FDW que pueden tiparlo distinto (entero o texto).
     */
    private function joinByText(Builder $query, string $table, string $first, string $second): Builder
    {
        return $query->getConnection()->getDriverName() === 'pgsql'
            ? $query->join($table, DB::raw("{$first}::text"), '=', DB::raw("{$second}::text"))
            : $query->join($table, $first, '=', $second);
    }

    private function detailedCacheKey(string $userId): string
    {
        return "me_academic_detailed:{$userId}";
    }

    /**
     * @return array{rows: list<string>, status: string}
     */
    private function pluckIds(string $table, string $column, string $userId): array
    {
        try {
            $rows = DB::table($table)
                ->where('user_id', '=', $userId)
                ->pluck($column)
                ->map(static fn (mixed $v): string => (string) $v)
                ->values()
                ->all();

            return ['rows' => $rows, 'status' => 'ok'];
        } catch (QueryException $e) {
            return $this->unavailable($table, $e);
        }
    }

    /**
     * @return list<array{id:string,name:string,description:?string,role:string,is_department:bool}>
     */
    private function loadTeams(string $userId): array
    {
        try {
            return $this->joinByText(DB::table('team_members'), 'teams', 'teams.id', 'team_members.team_id')
                ->where('team_members.user_id', '=', $userId)
                ->whereNull('teams.deleted_at')
                ->select([
                    'teams.id',
                    'teams.name',
                    'teams.description',
                    'team_members.role',
                    'teams.is_department',
                ])
                ->get()
                ->map(static fn ($row) => [
                    'id'            => (string) $row->id,
                    'name'          => (string) $row->name,
                    'description'   => $row->description !== null ? (string) $row->description : null,
                    'role'          => (string) $row->role,
                    'is_department' => (bool) ($row->is_department ?? false),
                ])
                ->values()
                ->all();
        } catch (QueryException $e) {
            return $this->unavailable('teams', $e)['rows'];
        }
    }

    /**
     * Divide las membresías de equipo del usuario en departamentos (is_department=true)
     * y equipos de trabajo (is_department=false) mediante JOIN con la tabla `teams`.
     *
     * @return array{department_ids: list<string>, team_ids: list<string>, status: string}
     */
    private function loadTeamIdsSplit(string $userId): array
    {
        try {
            $rows = $this->joinByText(DB::table('team_members as tm'), 'teams as t', 't.id', 'tm.team_id')
                ->where('tm.user_id', '=', $userId)
                ->whereNull('t.deleted_at')
                ->select('t.id', 't.is_department')
                ->get();

            $departmentIds = $rows
                ->filter(static fn ($r): bool => (bool) ($r->is_department ?? false))
                ->map(static fn ($r): string => (string) $r->id)
                ->values()
                ->all();

            $teamIds = $rows
                ->filter(static fn ($r): bool => ! (bool) ($r->is_department ?? false))
                ->map(static fn ($r): string => (string) $r->id)
                ->values()
                ->all();

            return ['department_ids' => $departmentIds, 'team_ids' => $teamIds, 'status' => 'ok'];
        } catch (QueryException $e) {
            return ['department_ids' => [], 'team_ids' => [], 'status' => $this->unavailable('teams', $e)['status']];
        }
    }

    /**
     * @return array{
     *   study_type_ids: list<string>,
     *   study_ids: list<string>,
     *   module_ids: list<string>,
     *   department_ids: list<string>,
     *   team_ids: list<string>,
     * }
     */
    private function empty(): array
    {
        return [
            'study_type_ids' => [],
            'study_ids'      => [],
            'module_ids'     => [],
            'department_ids' => [],
            'team_ids'       => [],
        ];
    }

    private function cacheKey(string $userId): string
    {
        return "me_academic:{$userId}";
    }
}
