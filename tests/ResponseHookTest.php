<?php

declare(strict_types=1);

namespace Elavora\Api\Framework\Tests;

use Elavora\Api\Framework\Application;
use Elavora\Api\Framework\Contracts\LogWriter;
use Elavora\Api\Framework\Exceptions\HttpException;
use Elavora\Api\Framework\Http\Request;
use Elavora\Api\Framework\Http\Response;
use Elavora\Api\Framework\Logging\Logger;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use RuntimeException;

/**
 * @see docs/HOOK-DE-RESPOSTA.md
 */
final class ResponseHookTest extends TestCase
{
    private function nosniff(Application $app): Application
    {
        return $app->onResponse(
            static fn(Response $response, Request $request): Response => $response->withHeader('X-Content-Type-Options', 'nosniff'),
        );
    }

    public function testOnResponseReturnsApplicationForChaining(): void
    {
        $app = Application::create();

        self::assertSame($app, $app->onResponse(static fn(Response $r, Request $q): Response => $r));
    }

    public function testAppliesToSuccessResponse(): void
    {
        $app = $this->nosniff(Application::create());
        $app->get('/health', static fn(): Response => Response::json(['status' => 'healthy']));

        $response = $app->handle(new Request(method: 'GET', path: '/health'));

        self::assertSame(200, $response->status());
        self::assertSame('nosniff', $response->headers()['X-Content-Type-Options']);
    }

    public function testAppliesToRouteNotFound(): void
    {
        $app = $this->nosniff(Application::create());

        $response = $app->handle(new Request(method: 'GET', path: '/nao-existe'));

        self::assertSame(404, $response->status());
        self::assertSame('nosniff', $response->headers()['X-Content-Type-Options']);
    }

    /**
     * @return array<string, array{0: callable(): HttpException, 1: int}>
     */
    public static function httpExceptions(): array
    {
        return [
            '400' => [static fn() => HttpException::badRequest('x'), 400],
            '403' => [static fn() => HttpException::forbidden(), 403],
        ];
    }

    #[DataProvider('httpExceptions')]
    public function testAppliesToHttpException(callable $factory, int $status): void
    {
        $app = $this->nosniff(Application::create());
        $app->get('/erro', static function () use ($factory): Response {
            throw $factory();
        });

        $response = $app->handle(new Request(method: 'GET', path: '/erro'));

        self::assertSame($status, $response->status());
        self::assertSame('nosniff', $response->headers()['X-Content-Type-Options']);
    }

    public function testAppliesToUnhandledException(): void
    {
        $app = $this->nosniff(Application::create());
        $app->get('/boom', static function (): Response {
            throw new RuntimeException('segredo');
        });

        $response = $app->handle(new Request(method: 'GET', path: '/boom'));

        self::assertSame(500, $response->status());
        self::assertSame('nosniff', $response->headers()['X-Content-Type-Options']);
    }

    public function testAppliesToMethodNotAllowedKeepingAllow(): void
    {
        $app = $this->nosniff(Application::create());
        $app->post('/users', static fn(): Response => Response::text('ok'));

        $response = $app->handle(new Request(method: 'GET', path: '/users'));

        self::assertSame(405, $response->status());
        self::assertSame('nosniff', $response->headers()['X-Content-Type-Options']);
        self::assertArrayHasKey('Allow', $response->headers());
    }

    public function testAppliesToOptions(): void
    {
        $app = $this->nosniff(Application::create());
        $app->get('/users', static fn(): Response => Response::text('ok'));

        $response = $app->handle(new Request(method: 'OPTIONS', path: '/users'));

        self::assertSame('nosniff', $response->headers()['X-Content-Type-Options']);
    }

    public function testRunsAfterMiddlewareAndSeesRequestIdHeader(): void
    {
        $seen = [];
        $app = Application::create();
        $app->middleware(
            static fn(Request $request, callable $next): Response => $next($request)->withHeader('X-Middleware', 'm'),
        );
        $app->onResponse(static function (Response $response, Request $request) use (&$seen): Response {
            $seen = ['headers' => $response->headers(), 'body' => $response->body()];

            return $response;
        });
        $app->get('/x', static fn(): Response => Response::json(['a' => 1]));

        $response = $app->handle(new Request(method: 'GET', path: '/x', headers: ['X-Request-Id' => 'req-hook']));

        self::assertSame('m', $seen['headers']['X-Middleware']);
        self::assertSame('req-hook', $seen['headers']['X-Request-Id']);
        self::assertSame('req-hook', $response->headers()['X-Request-Id']);
    }

    public function testSeesRequestIdInBodyOfErrorResponse(): void
    {
        $seenBody = null;
        $app = Application::create();
        $app->onResponse(static function (Response $response, Request $request) use (&$seenBody): Response {
            $seenBody = $response->body();

            return $response;
        });

        $app->handle(new Request(method: 'GET', path: '/nao-existe', headers: ['X-Request-Id' => 'req-erro']));

        self::assertIsString($seenBody);
        self::assertJsonStringEqualsJsonString('{"message":"Not Found","errors":[],"request_id":"req-erro"}', $seenBody);
    }

    public function testReceivesTheRequest(): void
    {
        $path = null;
        $app = Application::create();
        $app->onResponse(static function (Response $response, Request $request) use (&$path): Response {
            $path = $request->query("marca");

            return $response;
        });

        $app->handle(new Request(method: "GET", path: "/qualquer", query: ["marca" => "abc"]));

        self::assertSame("abc", $path);
    }

    public function testHooksRunInRegistrationOrderEachReceivingPreviousOutput(): void
    {
        $app = Application::create();
        $app->onResponse(static fn(Response $r, Request $q): Response => $r->withHeader('X-Order', 'a'));
        $app->onResponse(static fn(Response $r, Request $q): Response => $r->withHeader('X-Order', $r->headers()['X-Order'] . 'b'));
        $app->onResponse(static fn(Response $r, Request $q): Response => $r->withHeader('X-Order', $r->headers()['X-Order'] . 'c'));
        $app->get('/x', static fn(): Response => Response::text('ok'));

        $response = $app->handle(new Request(method: 'GET', path: '/x'));

        self::assertSame('abc', $response->headers()['X-Order']);
    }

    public function testHookCanOverrideControllerHeader(): void
    {
        $app = Application::create();
        $app->onResponse(static fn(Response $r, Request $q): Response => $r->withHeader('X-Resource', 'hook'));
        $app->get('/x', static fn(): Response => Response::text('ok')->withHeader('X-Resource', 'controller'));

        $response = $app->handle(new Request(method: 'GET', path: '/x'));

        self::assertSame('hook', $response->headers()['X-Resource']);
    }

    public function testHeadKeepsHookHeadersAndEmptiesBodyAfterHook(): void
    {
        $bodySeen = null;
        $app = Application::create();
        $app->onResponse(static function (Response $r, Request $q) use (&$bodySeen): Response {
            $bodySeen = $r->body();

            return $r->withHeader('X-Content-Type-Options', 'nosniff');
        });
        $app->get('/x', static fn(): Response => Response::text('conteudo'));

        $response = $app->handle(new Request(method: 'HEAD', path: '/x'));

        self::assertSame('conteudo', $bodySeen);
        self::assertSame('', $response->body());
        self::assertSame('nosniff', $response->headers()['X-Content-Type-Options']);
    }

    public function testHookCannotAlterRequestId(): void
    {
        $app = Application::create();
        $app->onResponse(static fn(Response $r, Request $q): Response => $r->withHeader('X-Request-Id', 'forjado'));
        $app->get('/x', static fn(): Response => Response::text('ok'));

        $response = $app->handle(new Request(method: 'GET', path: '/x', headers: ['X-Request-Id' => 'req-real']));

        self::assertSame('req-real', $response->headers()['X-Request-Id']);
    }

    public function testHookCannotRemoveRequestId(): void
    {
        $app = Application::create();
        $app->onResponse(static fn(Response $r, Request $q): Response => new Response(body: 'novo', status: 200));
        $app->get('/x', static fn(): Response => Response::text('ok'));

        $response = $app->handle(new Request(method: 'GET', path: '/x', headers: ['X-Request-Id' => 'req-real']));

        self::assertSame('req-real', $response->headers()['X-Request-Id']);
    }

    public function testThrowingHookIsIgnoredAndLogged(): void
    {
        $writer = new ResponseHookLogWriter();
        $app = Application::create();
        $app->container()->instance(Logger::class, new Logger($writer));
        $app->onResponse(static function (Response $r, Request $q): Response {
            throw new RuntimeException('falha do hook');
        });
        $app->onResponse(static fn(Response $r, Request $q): Response => $r->withHeader('X-After', 'yes'));
        $app->get('/x', static fn(): Response => Response::text('ok')->withHeader('X-Orig', '1'));

        $response = $app->handle(new Request(method: 'GET', path: '/x'));

        self::assertSame(200, $response->status());
        self::assertSame('1', $response->headers()['X-Orig']);
        self::assertSame('yes', $response->headers()['X-After']);
        $entry = $this->hookFailure($writer);
        self::assertSame('error', $entry['level']);
        self::assertSame(RuntimeException::class, $entry['context']['exception']);
    }

    public function testInvalidReturnIsIgnoredAndLogged(): void
    {
        $writer = new ResponseHookLogWriter();
        $app = Application::create();
        $app->container()->instance(Logger::class, new Logger($writer));
        $app->onResponse(static fn(Response $r, Request $q) => 'nao e response');
        $app->get('/x', static fn(): Response => Response::text('ok')->withHeader('X-Orig', '1'));

        $response = $app->handle(new Request(method: 'GET', path: '/x'));

        self::assertSame(200, $response->status());
        self::assertSame('ok', $response->body());
        self::assertSame('1', $response->headers()['X-Orig']);
        $this->hookFailure($writer);
    }

    public function testFailingHookOnErrorResponseKeepsOriginalError(): void
    {
        $app = Application::create();
        $app->onResponse(static function (Response $r, Request $q): Response {
            throw new RuntimeException('falha');
        });

        $response = $app->handle(new Request(method: 'GET', path: '/nao-existe'));

        self::assertSame(404, $response->status());
        self::assertArrayNotHasKey('X-Content-Type-Options', $response->headers());
    }

    public function testFailingHookWithoutLoggerDoesNotThrow(): void
    {
        $app = Application::create();
        $app->onResponse(static function (Response $r, Request $q): Response {
            throw new RuntimeException('falha');
        });
        $app->get('/x', static fn(): Response => Response::text('ok'));

        $response = $app->handle(new Request(method: 'GET', path: '/x'));

        self::assertSame(200, $response->status());
    }

    /**
     * @return array<string, mixed>
     */
    private function hookFailure(ResponseHookLogWriter $writer): array
    {
        foreach ($writer->entries as $entry) {
            if (($entry['message'] ?? null) === 'Response hook failed') {
                return $entry;
            }
        }
        self::fail('Mensagem "Response hook failed" não foi registrada no log.');
    }
}

final class ResponseHookLogWriter implements LogWriter
{
    /** @var list<array<string, mixed>> */
    public array $entries = [];

    public function write(array $entry): void
    {
        $this->entries[] = $entry;
    }
}
