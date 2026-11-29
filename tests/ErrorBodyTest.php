<?php

declare(strict_types=1);

namespace Elavora\Api\Framework\Tests;

use Elavora\Api\Framework\Application;
use Elavora\Api\Framework\Exceptions\HttpException;
use Elavora\Api\Framework\Http\Request;
use Elavora\Api\Framework\Http\Response;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

/**
 * docs/ERROS-HTTP.md: a chave errors esta sempre presente no corpo JSON de erro.
 */
final class ErrorBodyTest extends TestCase
{
    private const RID = 'req-error-body';

    /** @var array<string, mixed> */
    private array $server = [];
    /** @var array<string, mixed> */
    private array $get = [];
    /** @var array<string, mixed> */
    private array $post = [];

    protected function setUp(): void
    {
        $this->server = $_SERVER;
        $this->get = $_GET;
        $this->post = $_POST;
    }

    protected function tearDown(): void
    {
        $_SERVER = $this->server;
        $_GET = $this->get;
        $_POST = $this->post;
    }

    /**
     * @return array<string, mixed>
     */
    private static function decode(Response $response): array
    {
        $body = json_decode($response->body(), true, 512, JSON_THROW_ON_ERROR);
        self::assertIsArray($body);

        return $body;
    }

    private static function handle(Application $app, string $method, string $path): Response
    {
        return $app->handle(new Request(method: $method, path: $path, headers: ['X-Request-Id' => self::RID]));
    }

    public function testNotFoundHasEmptyErrors(): void
    {
        $response = self::handle(Application::create(), 'GET', '/missing');

        self::assertSame(404, $response->status());
        self::assertSame(['message' => 'Not Found', 'errors' => [], 'request_id' => self::RID], self::decode($response));
    }

    public function testErrorsIsEmptyJsonListInRawBody(): void
    {
        $response = self::handle(Application::create(), 'GET', '/missing');

        self::assertStringContainsString('"errors":[]', $response->body());
    }

    public function testKeyOrderIsMessageErrorsRequestId(): void
    {
        $response = self::handle(Application::create(), 'GET', '/missing');

        self::assertSame(['message', 'errors', 'request_id'], array_keys(self::decode($response)));
    }

    public function testMethodNotAllowedHasEmptyErrors(): void
    {
        $app = Application::create();
        $app->get('/health', fn(): Response => Response::json(['status' => 'ok']));

        $response = self::handle($app, 'POST', '/health');

        self::assertSame(405, $response->status());
        self::assertSame(
            ['message' => 'Method Not Allowed', 'errors' => [], 'request_id' => self::RID],
            self::decode($response),
        );
    }

    public function testUnhandledExceptionHasEmptyErrors(): void
    {
        $app = Application::create();
        $app->get('/boom', static function (): Response {
            throw new \RuntimeException('secret');
        });

        $response = self::handle($app, 'GET', '/boom');

        self::assertSame(500, $response->status());
        self::assertSame(
            ['message' => 'Internal Server Error', 'errors' => [], 'request_id' => self::RID],
            self::decode($response),
        );
    }

    public function testHttpExceptionWithoutErrorsHasEmptyErrors(): void
    {
        $app = Application::create();
        $app->get('/f', static function (): Response {
            throw HttpException::forbidden();
        });

        $response = self::handle($app, 'GET', '/f');

        self::assertSame(403, $response->status());
        self::assertSame(['message' => 'Forbidden', 'errors' => [], 'request_id' => self::RID], self::decode($response));
    }

    public function testBadRequestWithErrorsKeepsThemUnchanged(): void
    {
        $app = Application::create();
        $app->post('/u', static function (): Response {
            throw HttpException::badRequest('Invalid fields', ['email' => 'Invalid field type']);
        });

        $response = self::handle($app, 'POST', '/u');

        self::assertSame(400, $response->status());
        self::assertSame(
            ['message' => 'Invalid fields', 'errors' => ['email' => 'Invalid field type'], 'request_id' => self::RID],
            self::decode($response),
        );
    }

    public function testUnauthorizedWithErrorsNamedArgument(): void
    {
        $app = Application::create();
        $app->get('/a', static function (): Response {
            throw HttpException::unauthorized(errors: ['token' => 'Expired']);
        });

        $response = self::handle($app, 'GET', '/a');

        self::assertSame(401, $response->status());
        self::assertSame(
            ['message' => 'Unauthorized', 'errors' => ['token' => 'Expired'], 'request_id' => self::RID],
            self::decode($response),
        );
    }

    public function testNotFoundExceptionWithErrors(): void
    {
        $app = Application::create();
        $app->get('/n', static function (): Response {
            throw HttpException::notFound('Not Found', errors: ['workspace' => 'Unknown']);
        });

        $response = self::handle($app, 'GET', '/n');

        self::assertSame(404, $response->status());
        self::assertSame(
            ['message' => 'Not Found', 'errors' => ['workspace' => 'Unknown'], 'request_id' => self::RID],
            self::decode($response),
        );
    }

    public function testUnauthorizedKeepsHeadersAndErrorsTogether(): void
    {
        $app = Application::create();
        $app->get('/a', static function (): Response {
            throw HttpException::unauthorized('Login', ['WWW-Authenticate' => 'Bearer'], ['token' => 'Expired']);
        });

        $response = self::handle($app, 'GET', '/a');

        self::assertSame('Bearer', $response->headers()['WWW-Authenticate'] ?? null);
        self::assertSame(['token' => 'Expired'], self::decode($response)['errors'] ?? null);
    }

    public function testControllerBadRequestResponseGetsEmptyErrors(): void
    {
        $app = Application::create();
        $app->get('/b', static fn(): Response => Response::badRequest('Invalid payload'));

        $response = self::handle($app, 'GET', '/b');

        self::assertSame(400, $response->status());
        self::assertSame(
            ['message' => 'Invalid payload', 'errors' => [], 'request_id' => self::RID],
            self::decode($response),
        );
    }

    public function testControllerJsonErrorResponseGetsEmptyErrors(): void
    {
        $app = Application::create();
        $app->get('/j', static fn(): Response => Response::json(['message' => 'Nope'], 422));

        $response = self::handle($app, 'GET', '/j');

        self::assertSame(422, $response->status());
        self::assertSame(['message' => 'Nope', 'errors' => [], 'request_id' => self::RID], self::decode($response));
    }

    public function testExistingErrorsKeyIsNotChanged(): void
    {
        $app = Application::create();
        $app->get('/e', static fn(): Response => Response::json(['message' => 'X', 'errors' => ['a' => 'b']], 400));

        self::assertSame(['a' => 'b'], self::decode(self::handle($app, 'GET', '/e'))['errors'] ?? null);
    }

    #[DataProvider('existingErrorsValues')]
    public function testExistingErrorsKeyWithEmptyOrNullIsKept(mixed $value): void
    {
        $app = Application::create();
        $app->get('/e', static fn(): Response => Response::json(['message' => 'X', 'errors' => $value], 400));

        $body = self::decode(self::handle($app, 'GET', '/e'));

        self::assertArrayHasKey('errors', $body);
        self::assertSame($value, $body['errors']);
    }

    /**
     * @return iterable<string, array{mixed}>
     */
    public static function existingErrorsValues(): iterable
    {
        yield 'lista vazia' => [[]];
        yield 'null' => [null];
    }

    public function testTextErrorResponseIsUntouched(): void
    {
        $app = Application::create();
        $app->get('/t', static fn(): Response => Response::text('plain failure', 400));

        $response = self::handle($app, 'GET', '/t');

        self::assertSame(400, $response->status());
        self::assertSame('plain failure', $response->body());
    }

    public function testJsonErrorWithNonObjectBodyIsUntouched(): void
    {
        $app = Application::create();
        $app->get('/l', static fn(): Response => Response::json(['a', 'b'], 400));

        $response = self::handle($app, 'GET', '/l');

        self::assertSame(400, $response->status());
        self::assertArrayNotHasKey('errors', self::decode($response));
    }

    public function testSuccessResponseDoesNotGetErrors(): void
    {
        $app = Application::create();
        $app->get('/ok', static fn(): Response => Response::json(['status' => 'ok']));

        $response = self::handle($app, 'GET', '/ok');

        self::assertSame(['status' => 'ok'], self::decode($response));
    }

    public function testMalformedJsonBodyHasEmptyErrors(): void
    {
        $_SERVER = ['REQUEST_METHOD' => 'POST', 'REQUEST_URI' => '/users', 'HTTP_X_REQUEST_ID' => self::RID];
        $_GET = [];
        $_POST = [];
        $app = Application::create();
        $app->post('/users', static fn(): Response => Response::created());

        $response = $app->handle(Request::fromGlobals('{"name":'));

        self::assertSame(400, $response->status());
        $body = self::decode($response);
        self::assertSame(['message', 'errors', 'request_id'], array_keys($body));
        self::assertSame([], $body['errors']);
    }

    // ---------------------------------------------------------------
    // Fabricas
    // ---------------------------------------------------------------

    /**
     * @return iterable<string, array{callable(): HttpException, int, string}>
     */
    public static function factoriesWithErrors(): iterable
    {
        $errors = ['field' => 'Detail'];
        yield 'unauthorized' => [static fn() => HttpException::unauthorized('M', [], $errors), 401, 'M'];
        yield 'forbidden' => [static fn() => HttpException::forbidden('M', [], $errors), 403, 'M'];
        yield 'notFound' => [static fn() => HttpException::notFound('M', [], $errors), 404, 'M'];
        yield 'unauthorized nomeado' => [static fn() => HttpException::unauthorized(errors: $errors), 401, 'Unauthorized'];
        yield 'forbidden nomeado' => [static fn() => HttpException::forbidden(errors: $errors), 403, 'Forbidden'];
        yield 'notFound nomeado' => [static fn() => HttpException::notFound(errors: $errors), 404, 'Not Found'];
    }

    /**
     * @param callable(): HttpException $make
     */
    #[DataProvider('factoriesWithErrors')]
    public function testFactoryAcceptsErrorsAsLastParameter(callable $make, int $status, string $message): void
    {
        $e = $make();

        self::assertSame($status, $e->status());
        self::assertSame($message, $e->getMessage());
        self::assertSame(['field' => 'Detail'], $e->errors());
        self::assertSame([], $e->headers());
    }

    public function testFactoriesKeepHeadersInSecondPositionAndErrorsThird(): void
    {
        $e = HttpException::forbidden('M', ['X-Reason' => 'role'], ['f' => 'd']);

        self::assertSame(['X-Reason' => 'role'], $e->headers());
        self::assertSame(['f' => 'd'], $e->errors());
    }

    public function testFactoriesWithoutErrorsKeepEmptyErrors(): void
    {
        self::assertSame([], HttpException::unauthorized('M', ['WWW-Authenticate' => 'Bearer'])->errors());
        self::assertSame([], HttpException::forbidden()->errors());
        self::assertSame([], HttpException::notFound()->errors());
    }
}
