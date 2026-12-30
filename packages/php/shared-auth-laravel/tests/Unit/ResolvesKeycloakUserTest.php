<?php

declare(strict_types=1);

use Illuminate\Database\Eloquent\Model;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Maya\Auth\Concerns\ResolvesKeycloakUser;
use Symfony\Component\HttpKernel\Exception\HttpException;

class KeycloakStaffMember extends Model
{
    protected $table = 'staff';

    public $incrementing = false;

    protected $keyType = 'string';
}

function resolveStaff(?array $jwtUser): Model
{
    $request = Request::create('/x');
    $request->attributes->set('jwt_user', $jwtUser);

    $controller = new class
    {
        use ResolvesKeycloakUser;

        public function user(Request $request): Model
        {
            return $this->resolveKeycloakUser($request);
        }
    };

    return $controller->user($request);
}

beforeEach(function () {
    config([
        'database.default' => 'sqlite',
        'database.connections.sqlite' => ['driver' => 'sqlite', 'database' => ':memory:', 'prefix' => ''],
        'auth.keycloak_user_model' => KeycloakStaffMember::class,
    ]);
    Schema::create('staff', fn ($table) => $table->string('id'));
    DB::table('staff')->insert(['id' => 'u1']);
});

it('busca el usuario en el modelo de auth.keycloak_user_model, como dice el docblock', function () {
    expect(resolveStaff(['id' => 'u1']))->toBeInstanceOf(KeycloakStaffMember::class)
        ->getKey()->toBe('u1');
});

it('rechaza la petición sin sujeto (401) o con un usuario que no está en la vista (403)', function (?array $jwtUser, int $status) {
    try {
        resolveStaff($jwtUser);
    } catch (HttpException $e) {
        expect($e->getStatusCode())->toBe($status);

        return;
    }

    $this->fail('Se ha resuelto un usuario');
})->with([
    'sin jwt_user' => [null, 401],
    'desconocido' => [['id' => 'otro'], 403],
]);
