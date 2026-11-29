<?php

declare(strict_types=1);

namespace Elavora\Api\Framework\Tests;

use Elavora\Api\Framework\Application;
use Elavora\Api\Framework\Contracts\LogWriter;
use Elavora\Api\Framework\Exceptions\HttpException;
use Elavora\Api\Framework\Http\Request;
use Elavora\Api\Framework\Http\Response;
use Elavora\Api\Framework\Logging\Logger;
use InvalidArgumentException;
use LogicException;
use PDOException;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use ReflectionProperty;
use RuntimeException;
use Throwable;

final class PdoExceptionHttpTest extends TestCase
{
    private const SQL = 'SQLSTATE[40P01]: Deadlock detected: SELECT pg_advisory_lock(1) FROM secret_table';

    private static function pdo(?string $sqlState, string $message = self::SQL, bool $viaCode = false): PDOException
    {
        $exception = new PDOException($message);
        if ($sqlState !== null) {
            if ($viaCode) {
                (new ReflectionProperty(\Exception::class, 'code'))->setValue($exception, $sqlState);
            } else {
                $exception->errorInfo = [$sqlState, 7, $message];
            }
        }

        return $exception;
    }

    private function app(Throwable $throw, bool $debug = false, ?RecordingPdoLogWriter $writer = null): Application
    {
        $application = Application::create(debug: $debug);
        if ($writer !== null) {
            $application->container()->instance(Logger::class, new Logger($writer));
        }
        $application->get('/db', static function () use ($throw): Response {
            throw $throw;
        });

        return $application;
    }

    private function call(Application $application, string $id = 'req-pdo'): Response
    {
        return $application->handle(new Request(method: 'GET', path: '/db', headers: ['X-Request-Id' => $id]));
    }

    /** @return array<string, mixed> */
    private static function json(Response $response): array
    {
        return json_decode($response->body(), true, 512, JSON_THROW_ON_ERROR);
    }

    /** @return array<string, mixed> */
    private function dbEntry(RecordingPdoLogWriter $writer): array
    {
        $found = array_values(array_filter(
            $writer->entries,
            static fn(array $e): bool => $e['message'] === 'Unhandled database exception',
        ));
        self::assertCount(1, $found, 'Esperada uma entrada "Unhandled database exception"');

        return $found[0];
    }

    public function testCommonSqlStateReturnsGeneric500WithoutLeaks(): void
    {
        $response = $this->call($this->app(self::pdo('23505', 'SQLSTATE[23505]: duplicate key INSERT INTO users')));

        self::assertSame(500, $response->status());
        self::assertSame(
            ['message' => 'Internal Server Error', 'errors' => [], 'request_id' => 'req-pdo'],
            self::json($response),
        );
        self::assertSame('req-pdo', $response->headers()['X-Request-Id']);
        self::assertArrayNotHasKey('Retry-After', $response->headers());
        self::assertStringNotContainsString('INSERT', $response->body());
        self::assertStringNotContainsString('23505', $response->body());
    }

    public function testExceptionWithoutSqlStateIsCommon500(): void
    {
        $response = $this->call($this->app(self::pdo(null, 'driver exploded SELECT 1')));

        self::assertSame(500, $response->status());
        self::assertStringNotContainsString('SELECT', $response->body());
        self::assertArrayNotHasKey('Retry-After', $response->headers());
    }

    /** @return iterable<string, array{string}> */
    public static function transientStates(): iterable
    {
        yield '40P01' => ['40P01'];
        yield '40001' => ['40001'];
    }

    #[DataProvider('transientStates')]
    public function testTransientSqlStateReturns503WithRetryAfter(string $state): void
    {
        $response = $this->call($this->app(self::pdo($state)));

        self::assertSame(503, $response->status());
        self::assertSame('1', (string) $response->headers()['Retry-After']);
        self::assertSame(
            ['message' => 'Service Unavailable', 'errors' => [], 'request_id' => 'req-pdo'],
            self::json($response),
        );
        self::assertSame('req-pdo', $response->headers()['X-Request-Id']);
        self::assertStringNotContainsString('pg_advisory_lock', $response->body());
        self::assertStringNotContainsString($state, $response->body());
    }

    public function testSqlStateIsReadFromGetCodeWhenErrorInfoMissing(): void
    {
        $response = $this->call($this->app(self::pdo('40P01', self::SQL, viaCode: true)));

        self::assertSame(503, $response->status());
    }

    public function testErrorInfoTakesPrecedenceOverCode(): void
    {
        $exception = self::pdo('23505');
        (new ReflectionProperty(\Exception::class, 'code'))->setValue($exception, '40P01');

        self::assertSame(500, $this->call($this->app($exception))->status());
    }

    /** @return iterable<string, array{string}> */
    public static function invalidStates(): iterable
    {
        yield 'minusculas' => ['40p01'];
        yield 'curto' => ['4001'];
        yield 'longo' => ['40P011'];
        yield 'simbolo' => ['40P0-'];
    }

    #[DataProvider('invalidStates')]
    public function testMalformedSqlStateIsTreatedAsCommon(string $state): void
    {
        $response = $this->call($this->app(self::pdo($state)));

        self::assertSame(500, $response->status());
        self::assertArrayNotHasKey('Retry-After', $response->headers());
    }

    public function testDebugKeepsMessageOnTheCommon500(): void
    {
        $response = $this->call($this->app(self::pdo('23505', 'falha comum xyz'), debug: true));

        self::assertSame(500, $response->status());
        self::assertSame('falha comum xyz', self::json($response)['message']);
    }

    public function testDebugNeverLeaksOnThe503(): void
    {
        $response = $this->call($this->app(self::pdo('40P01'), debug: true));

        self::assertSame(503, $response->status());
        self::assertSame('Service Unavailable', self::json($response)['message']);
        self::assertStringNotContainsString('pg_advisory_lock', $response->body());
        self::assertStringNotContainsString('40P01', $response->body());
    }

    public function testProductionAlwaysGenericMessage(): void
    {
        $response = $this->call($this->app(self::pdo('23505', 'falha comum xyz')));

        self::assertSame('Internal Server Error', self::json($response)['message']);
    }

    public function testHttpExceptionFromApplicationIsNotMapped(): void
    {
        $application = $this->app(HttpException::conflict('Duplicado'));
        $called = false;
        $application->mapException(HttpException::class, static function () use (&$called): ?Response {
            $called = true;

            return null;
        });

        $response = $this->call($application);

        self::assertSame(409, $response->status());
        self::assertFalse($called);
    }

    public function testLogsErrorWithDetailForCommon500(): void
    {
        $writer = new RecordingPdoLogWriter();
        $this->call($this->app(self::pdo('23505', 'dup SELECT x'), writer: $writer));

        $entry = $this->dbEntry($writer);
        self::assertSame('error', $entry['level']);
        self::assertSame('req-pdo', $entry['request_id']);
        self::assertSame(
            ['exception' => PDOException::class, 'sqlstate' => '23505', 'status' => 500, 'detail' => 'dup SELECT x'],
            $entry['context'],
        );
    }

    public function testLogsWarningForTransient503(): void
    {
        $writer = new RecordingPdoLogWriter();
        $this->call($this->app(self::pdo('40001'), writer: $writer));

        $entry = $this->dbEntry($writer);
        self::assertSame('warning', $entry['level']);
        self::assertSame(503, $entry['context']['status']);
        self::assertSame('40001', $entry['context']['sqlstate']);
        self::assertSame(self::SQL, $entry['context']['detail']);
    }

    public function testLogSqlStateIsNullWhenAbsent(): void
    {
        $writer = new RecordingPdoLogWriter();
        $this->call($this->app(self::pdo(null, 'x'), writer: $writer));

        $entry = $this->dbEntry($writer);
        self::assertArrayHasKey('sqlstate', $entry['context']);
        self::assertNull($entry['context']['sqlstate']);
    }

    public function testWorksWithoutLogger(): void
    {
        self::assertSame(503, $this->call($this->app(self::pdo('40P01')))->status());
    }

    public function testLoggerFailureDoesNotChangeResponse(): void
    {
        $application = $this->app(self::pdo('40P01'));
        $application->container()->instance(Logger::class, new Logger(new ThrowingPdoLogWriter()));

        $response = $this->call($application);

        self::assertSame(503, $response->status());
        self::assertSame('1', (string) $response->headers()['Retry-After']);
    }

    public function testTransientSqlStatesReplacesDefaultListAndRetryAfter(): void
    {
        $application = $this->app(self::pdo('40P01'));
        self::assertSame($application, $application->transientSqlStates(['40P01'], 3));

        $response = $this->call($application);
        self::assertSame(503, $response->status());
        self::assertSame('3', (string) $response->headers()['Retry-After']);

        $other = $this->app(self::pdo('40001'));
        $other->transientSqlStates(['40P01'], 3);
        self::assertSame(500, $this->call($other)->status());
    }

    public function testTransientSqlStatesCustomState(): void
    {
        $application = $this->app(self::pdo('55P03'));
        $application->transientSqlStates(['55P03']);

        $response = $this->call($application);
        self::assertSame(503, $response->status());
        self::assertSame('1', (string) $response->headers()['Retry-After']);
    }

    public function testEmptyListDisables503(): void
    {
        $application = $this->app(self::pdo('40P01'));
        $application->transientSqlStates([]);

        $response = $this->call($application);
        self::assertSame(500, $response->status());
        self::assertArrayNotHasKey('Retry-After', $response->headers());
    }

    /** @return iterable<string, array{list<string>, int}> */
    public static function invalidConfig(): iterable
    {
        yield 'minuscula' => [['40p01'], 1];
        yield 'curto' => [['4001'], 1];
        yield 'longo' => [['40P011'], 1];
        yield 'retry zero' => [['40P01'], 0];
        yield 'retry negativo' => [['40P01'], -1];
    }

    /** @param list<string> $states */
    #[DataProvider('invalidConfig')]
    public function testTransientSqlStatesRejectsInvalidArguments(array $states, int $retry): void
    {
        $this->expectException(InvalidArgumentException::class);

        Application::create()->transientSqlStates($states, $retry);
    }

    public function testMapExceptionReturningHttpExceptionReplacesDefault(): void
    {
        $application = $this->app(self::pdo('23505'));
        $application->mapException(PDOException::class, static function (Throwable $e): ?HttpException {
            return ($e->errorInfo[0] ?? null) === '23505' ? HttpException::conflict('Conflict') : null;
        });

        $response = $this->call($application);

        self::assertSame(409, $response->status());
        $body = self::json($response);
        self::assertSame('Conflict', $body['message']);
        self::assertArrayHasKey('errors', $body);
        self::assertSame('req-pdo', $body['request_id']);
        self::assertSame('req-pdo', $response->headers()['X-Request-Id']);
    }

    public function testMapExceptionNullFallsBackToDefault(): void
    {
        $application = $this->app(self::pdo('40P01'));
        $application->mapException(PDOException::class, static fn(): ?Response => null);

        self::assertSame(503, $this->call($application)->status());
    }

    public function testMapExceptionCanReturnResponseAndReceivesRequest(): void
    {
        $seen = null;
        $application = $this->app(self::pdo('40P01'));
        $application->mapException(PDOException::class, static function (Throwable $e, Request $request) use (&$seen): Response {
            $seen = $request;

            return Response::json(['custom' => true], 418);
        });

        $response = $this->call($application);

        self::assertSame(418, $response->status());
        self::assertInstanceOf(Request::class, $seen);
        self::assertArrayNotHasKey('Retry-After', $response->headers());
    }

    public function testMappingsAreConsultedFromLastToFirst(): void
    {
        $application = $this->app(self::pdo('23505'));
        $application->mapException(PDOException::class, static fn(): HttpException => HttpException::conflict('primeiro'));
        $application->mapException(PDOException::class, static fn(): HttpException => HttpException::conflict('segundo'));

        self::assertSame('segundo', self::json($this->call($application))['message']);
    }

    public function testLaterMappingReturningNullFallsToEarlier(): void
    {
        $application = $this->app(self::pdo('23505'));
        $application->mapException(PDOException::class, static fn(): HttpException => HttpException::conflict('primeiro'));
        $application->mapException(PDOException::class, static fn(): ?HttpException => null);

        self::assertSame('primeiro', self::json($this->call($application))['message']);
    }

    public function testMappingMatchesSubclassesAndInterfaces(): void
    {
        $application = $this->app(new RuntimeException('boom'));
        $application->mapException(Throwable::class, static fn(): HttpException => HttpException::conflict('qualquer'));

        self::assertSame(409, $this->call($application)->status());

        $other = $this->app(new LogicException('boom'));
        $other->mapException(RuntimeException::class, static fn(): HttpException => HttpException::conflict('x'));
        self::assertSame(500, $this->call($other)->status());
    }

    public function testMappingNotMatchingKeepsPdoDefault(): void
    {
        $application = $this->app(self::pdo('40P01'));
        $application->mapException(LogicException::class, static fn(): HttpException => HttpException::conflict('x'));

        self::assertSame(503, $this->call($application)->status());
    }

    public function testThrowingMapperIsIgnoredLoggedAndDefaultApplies(): void
    {
        $writer = new RecordingPdoLogWriter();
        $application = $this->app(self::pdo('40P01'), writer: $writer);
        $application->mapException(PDOException::class, static function (): never {
            throw new RuntimeException('mapper quebrou');
        });

        $response = $this->call($application);

        self::assertSame(503, $response->status());
        self::assertStringNotContainsString('mapper quebrou', $response->body());
        self::assertStringContainsString('mapper quebrou', json_encode($writer->entries, JSON_THROW_ON_ERROR));
    }

    public function testMappedPdoStillLogsWithReturnedStatus(): void
    {
        $writer = new RecordingPdoLogWriter();
        $application = $this->app(self::pdo('23505', 'dup'), writer: $writer);
        $application->mapException(PDOException::class, static fn(): HttpException => HttpException::conflict('Conflict'));

        $this->call($application);

        $entry = $this->dbEntry($writer);
        self::assertSame(409, $entry['context']['status']);
        self::assertSame('23505', $entry['context']['sqlstate']);
        self::assertSame('dup', $entry['context']['detail']);
    }
}

final class RecordingPdoLogWriter implements LogWriter
{
    /** @var list<array<string, mixed>> */
    public array $entries = [];

    public function write(array $entry): void
    {
        $this->entries[] = $entry;
    }
}

final class ThrowingPdoLogWriter implements LogWriter
{
    public function write(array $entry): void
    {
        throw new RuntimeException('log down');
    }
}
