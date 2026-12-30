<?php

declare(strict_types=1);

use Illuminate\Foundation\Application;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Queue;
use Maya\Messaging\Contracts\MessagePublisher;
use Maya\Messaging\Exceptions\BrokerUnavailableException;
use Maya\Messaging\Jobs\RetryAmqpPublishJob;
use Maya\Messaging\Publishers\RabbitMQPublisher;
use Maya\Messaging\Support\AmqpConnectionFactory;
use Monolog\Handler\TestHandler;
use PhpAmqpLib\Exception\AMQPIOException;
use PhpAmqpLib\Exception\AMQPProtocolChannelException;
use PhpAmqpLib\Exception\AMQPTimeoutException;
use PhpAmqpLib\Wire\IO\AbstractIO;
use Tests\Support\FakeBroker;

function conexion(int $puerto, array $config = []): AmqpConnectionFactory
{
    return new AmqpConnectionFactory($config + [
        'host' => '127.0.0.1',
        'port' => $puerto,
        'user' => 'guest',
        'password' => 'guest',
        'connection_timeout' => 0.3,
    ]);
}

function segundos(Closure $accion): float
{
    $inicio = microtime(true);
    $accion();

    return microtime(true) - $inicio;
}

/** Un puerto que acepta la conexión y nunca contesta, como un RabbitMQ colgado. */
function brokerMudo(): array
{
    $servidor = stream_socket_server('tcp://127.0.0.1:0');

    return [$servidor, (int) explode(':', stream_socket_get_name($servidor, false))[1]];
}

it('publica con las propiedades del contrato y reutiliza la conexión', function (): void {
    $broker = new FakeBroker;
    $publicador = new RabbitMQPublisher(conexion($broker->port), 'app', publisherConfirm: true);

    $publicador->publish('maya.audit', 'app.doc.create', ['título' => 'Acta/2026']);
    $publicador->publish('maya.logs', 'app.high', ['b' => 2], ['message_id' => 'id-propio']);

    $primero = $broker->next();
    expect($primero['exchange'])->toBe('maya.audit')
        ->and($primero['routing_key'])->toBe('app.doc.create')
        ->and($primero['body'])->toBe('{"título":"Acta/2026"}')
        ->and($primero['message_id'])->toMatch('/^[0-9a-f-]{36}$/')
        ->and($broker->next())->toBe(['exchange' => 'maya.logs', 'routing_key' => 'app.high', 'message_id' => 'id-propio', 'user_id' => 'guest', 'body' => '{"b":2}']);
});

it('rechaza un exchange o una clave vacíos', function (string $exchange, string $clave): void {
    (new RabbitMQPublisher(conexion(1), 'app'))->publish($exchange, $clave, []);
})->with([['', 'clave'], ['maya.audit', '']])->throws(InvalidArgumentException::class);

it('con el broker colgado espera una vez y después falla al momento, también en otro proceso', function (): void {
    [$servidor, $puerto] = brokerMudo();
    $publicar = fn () => (new RabbitMQPublisher(conexion($puerto), 'app', publisherConfirm: true))->publish('maya.audit', 'a.b.c', []);

    $primera = segundos(fn () => expect($publicar)->toThrow(AMQPTimeoutException::class));
    $segunda = segundos(fn () => expect($publicar)->toThrow(BrokerUnavailableException::class));

    expect($primera)->toBeGreaterThan(0.25)->and($segunda)->toBeLessThan(0.2);
});

it('vuelve a intentarlo cuando pasa la pausa', function (): void {
    $broker = new FakeBroker;
    $puerto = $broker->port;
    $broker->stop();
    $publicar = fn () => (new RabbitMQPublisher(conexion($puerto, ['cooldown' => 5]), 'app'))->publish('maya.audit', 'a.b.c', []);

    expect($publicar)->toThrow(AMQPIOException::class)
        ->and($publicar)->toThrow(BrokerUnavailableException::class);

    $this->travel(6)->seconds();

    expect($publicar)->toThrow(AMQPIOException::class);
});

it('sin pausa o sin caché lo intenta siempre', function (array $config, bool $cacheRota): void {
    [$servidor, $puerto] = brokerMudo();
    if ($cacheRota) {
        Cache::shouldReceive('has', 'put')->andThrow(new RuntimeException('Redis caído'));
    }
    $publicar = fn () => (new RabbitMQPublisher(conexion($puerto, $config), 'app'))->publish('maya.audit', 'a.b.c', []);

    expect($publicar)->toThrow(AMQPTimeoutException::class)
        ->and($publicar)->toThrow(AMQPTimeoutException::class);
})->with(['cooldown 0' => [['cooldown' => 0], false], 'caché caída' => [[], true]]);

it('reconecta y repite el mensaje si la conexión abierta había muerto', function (): void {
    $broker = new FakeBroker('ack', 'drop', 'ack');
    $publicador = new RabbitMQPublisher(conexion($broker->port), 'app', publisherConfirm: true);

    $publicador->publish('maya.logs', 'app.low', ['n' => 1]);
    $publicador->publish('maya.logs', 'app.low', ['n' => 2]);

    $broker->next();
    $perdido = $broker->next();
    expect($perdido['body'])->toBe('{"n":2}')->and($broker->next())->toBe($perdido);
});

it('reconecta si ha pasado demasiado tiempo sin tráfico', function (): void {
    $broker = new FakeBroker;
    $factory = conexion($broker->port);
    $publicador = new RabbitMQPublisher($factory, 'app', publisherConfirm: true);
    $publicador->publish('maya.logs', 'app.low', ['n' => 1]);

    $io = $factory->getPublisherChannel()->getConnection()->getIO();
    foreach (['last_read', 'last_write'] as $marca) {
        (new ReflectionProperty(AbstractIO::class, $marca))->setValue($io, microtime(true) - 130);
    }
    $publicador->publish('maya.logs', 'app.low', ['n' => 2]);

    $broker->next();
    expect($broker->next()['body'])->toBe('{"n":2}');
});

it('abre otro canal si el broker cerró el anterior', function (): void {
    $broker = new FakeBroker('404', 'ack');
    $publicador = new RabbitMQPublisher(conexion($broker->port), 'app', publisherConfirm: true);

    expect(fn () => $publicador->publish('no.existe', 'a.b', []))->toThrow(AMQPProtocolChannelException::class);
    $publicador->publish('maya.logs', 'app.low', []);

    $broker->next();
    expect($broker->next()['exchange'])->toBe('maya.logs');
});

// ─── Confirmaciones ──────────────────────────────────────────────────────

/** Como en una petición web, donde no se espera la confirmación antes de responder. */
function comoPeticionWeb(): void
{
    (new ReflectionProperty(Application::class, 'isRunningInConsole'))->setValue(app(), false);
}

it('en consola, un mensaje rechazado por el broker es un fallo', function (): void {
    $broker = new FakeBroker('nack', 'ack');
    $publicador = new RabbitMQPublisher(conexion($broker->port), 'app', publisherConfirm: true);

    expect(fn () => $publicador->publish('maya.audit', 'a.b.c', []))->toThrow(RuntimeException::class, 'nack');
    $publicador->publish('maya.audit', 'a.b.c', []);
});

it('con `mandatory`, un mensaje que no llega a ninguna cola es un fallo hasta que la haya', function (): void {
    $broker = new FakeBroker('return', 'ack');
    $publicador = new RabbitMQPublisher(conexion($broker->port), 'app', publisherConfirm: true, mandatory: true);

    expect(fn () => $publicador->publish('maya.audit', 'a.b.c', ['n' => 1], ['message_id' => 'm1']))->toThrow(RuntimeException::class, 'ninguna cola');
    $publicador->publish('maya.audit', 'a.b.c', ['n' => 1], ['message_id' => 'm1']);
});

it('en una petición web reintenta lo que el broker no confirma, después de responder', function (string $respuesta): void {
    Queue::fake();
    comoPeticionWeb();
    $broker = new FakeBroker('ack', $respuesta);
    $publicador = new RabbitMQPublisher(conexion($broker->port), 'app', publisherConfirm: true);

    $publicador->publish('maya.audit', 'a.b.confirmado', ['n' => 1]);
    $publicador->publish('maya.audit', 'a.b.perdido', ['n' => 2]);
    Queue::assertNothingPushed();

    app()->terminate();

    Queue::assertPushed(RetryAmqpPublishJob::class, 1);
    $broker->next();
    $perdido = $broker->next();
    $reintento = null;
    $otro = Mockery::mock(MessagePublisher::class);
    $otro->shouldReceive('publish')->andReturnUsing(function (...$args) use (&$reintento): void {
        $reintento = $args;
    });
    Queue::pushed(RetryAmqpPublishJob::class)->first()->handle($otro);

    expect($reintento)->toBe(['maya.audit', 'a.b.perdido', ['n' => 2], ['message_id' => $perdido['message_id']]]);
})->with(['rechazado' => 'nack', 'canal cerrado' => '404', 'conexión cortada' => 'drop', 'sin cola' => 'return']);

it('en una petición web no olvida lo pendiente si la conexión se corta entre medias', function (): void {
    Queue::fake();
    comoPeticionWeb();
    $broker = new FakeBroker('drop', 'ack', 'ack');
    $factory = conexion($broker->port);
    $publicador = new RabbitMQPublisher($factory, 'app', publisherConfirm: true);

    $publicador->publish('maya.audit', 'a.b.perdido', []);
    $factory->discardPublisherChannel();
    gc_collect_cycles();
    $publicador->publish('maya.audit', 'a.b.segundo', []);
    $publicador->publish('maya.audit', 'a.b.tercero', []);
    app()->terminate();

    Queue::assertPushed(RetryAmqpPublishJob::class, 1);
});

it('en una petición web, un log sin confirmar va al log local con su gravedad y no a la cola', function (string $gravedad, string $nivel): void {
    Queue::fake();
    comoPeticionWeb();
    config(['logging.default' => 'memoria', 'logging.channels.memoria' => ['driver' => 'monolog', 'handler' => TestHandler::class]]);
    $broker = new FakeBroker('nack');

    (new RabbitMQPublisher(conexion($broker->port), 'app', publisherConfirm: true))->publish('maya.logs', "app.{$gravedad}", ['severity' => $gravedad, 'message' => 'fallo']);
    app()->terminate();

    $registros = Log::channel('memoria')->getLogger()->getHandlers()[0]->getRecords();
    expect($registros)->toHaveCount(1)
        ->and($registros[0]->level->getName())->toBe($nivel)
        ->and($registros[0]->context['log'])->toBe(['severity' => $gravedad, 'message' => 'fallo']);
    Queue::assertNothingPushed();
})->with([['critical', 'CRITICAL'], ['high', 'ERROR'], ['medium', 'WARNING']]);

it('publica por una conexión distinta de la del consumidor', function (): void {
    $broker = new FakeBroker;
    $factory = conexion($broker->port);
    $publicadora = $factory->getPublisherChannel()->getConnection();

    expect($factory->connection())->not->toBe($publicadora)->and($publicadora->isConnected())->toBeTrue();
});
