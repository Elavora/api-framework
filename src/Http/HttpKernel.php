<?php

declare(strict_types=1);

namespace Elavora\Api\Framework\Http;

use Elavora\Api\Framework\Container;
use Elavora\Api\Framework\Exceptions\HttpException;
use Elavora\Api\Framework\Logging\Logger;
use Elavora\Api\Framework\Routing\ConventionRouteResolver;
use Elavora\Api\Framework\Routing\ControllerResolver;
use Elavora\Api\Framework\Routing\Router;
use InvalidArgumentException;
use JsonException;
use PDOException;
use Throwable;

/**
 * Executa o lifecycle HTTP da aplicacao.
 *
 * Aplica middlewares, resolve rotas, converte resultados de controllers em Response
 * e padroniza respostas de erro com X-Request-Id.
 */
final class HttpKernel
{
    /** Formatos de corpo aceitos em QUERY (Structured Field); hoje so JSON e lido. */
    public const ACCEPT_QUERY = ['Accept-Query' => '"application/json"'];

    /** @var list<callable> */
    private array $middleware = [];

    /** @var list<callable> */
    private array $responseHooks = [];

    /** @var list<array{class: class-string<Throwable>, mapper: callable}> */
    private array $exceptionMappings = [];

    /** @var list<string> */
    private array $transientSqlStates = ['40P01', '40001'];

    private int $retryAfterSeconds = 1;

    /**
     * @param Router $router Roteador HTTP da aplicacao.
     * @param ControllerResolver $controllerResolver Resolvedor de handlers e controllers.
     * @param ConventionRouteResolver $conventionRouteResolver Resolvedor fallback para URLs /controller/action.
     * @param bool $debug Quando true, respostas 500 podem expor a mensagem da excecao.
     */
    public function __construct(
        private readonly Router $router,
        private readonly ControllerResolver $controllerResolver,
        private readonly ConventionRouteResolver $conventionRouteResolver,
        private readonly bool $debug = false,
        private readonly ?Container $container = null,
    ) {}

    /**
     * Registra um middleware no pipeline HTTP.
     *
     * O callable recebe Request e next callable, e deve retornar Response.
     */
    public function middleware(callable $middleware): void
    {
        $this->middleware[] = $middleware;
    }

    /**
     * Registra um hook aplicado a toda resposta, depois do acabamento do kernel.
     *
     * @param callable(Response, Request): Response $hook
     */
    public function onResponse(callable $hook): void
    {
        $this->responseHooks[] = $hook;
    }

    /**
     * Registra um mapeamento de excecao para resposta (consultado do ultimo para o primeiro).
     *
     * @param class-string<Throwable> $exceptionClass
     */
    public function mapException(string $exceptionClass, callable $mapper): void
    {
        $this->exceptionMappings[] = ['class' => $exceptionClass, 'mapper' => $mapper];
    }

    /**
     * Define os SQLSTATE transitorios (503 + Retry-After).
     *
     * @param list<string> $sqlStates
     * @throws InvalidArgumentException
     */
    public function transientSqlStates(array $sqlStates, int $retryAfterSeconds = 1): void
    {
        foreach ($sqlStates as $state) {
            if (!is_string($state) || preg_match('/^[0-9A-Z]{5}$/', $state) !== 1) {
                throw new InvalidArgumentException('SQLSTATE must have 5 characters between 0-9 and A-Z.');
            }
        }
        if ($retryAfterSeconds < 1) {
            throw new InvalidArgumentException('Retry-After must be an integer greater than or equal to 1.');
        }

        $this->transientSqlStates = array_values($sqlStates);
        $this->retryAfterSeconds = $retryAfterSeconds;
    }

    /**
     * Processa uma request completa e sempre retorna uma Response.
     */
    public function handle(Request $request): Response
    {
        return RequestContext::run($request->requestId(), function () use ($request): Response {
            $dispatcher = fn(Request $incoming): Response => $this->dispatch($incoming);

            foreach (array_reverse($this->middleware) as $middleware) {
                $next = $dispatcher;
                $dispatcher = fn(Request $incoming): Response => $middleware($incoming, $next);
            }

            try {
                if ($request->bodyError() !== null) {
                    return $this->finalizeResponse(
                        $request,
                        Response::badRequest($request->bodyError()),
                    );
                }

                return $this->finalizeResponse($request, $dispatcher($request));
            } catch (Throwable $exception) {
                return $this->finalizeResponse($request, $this->exceptionResponse($exception, $request));
            }
        });
    }

    private function dispatch(Request $request): Response
    {
        $route = $this->router->match($request);
        if ($route === null) {
            $allowedMethods = $this->router->allowedMethods($request->path());
            if ($request->method() === 'OPTIONS' && $allowedMethods !== []) {
                $routeForOptions = $this->router->firstRouteForPath($request->path());

                return Response::json(
                    payload: [
                        'attributes' => $routeForOptions === null
                            ? []
                            : $this->controllerResolver->options($routeForOptions->handler()),
                    ],
                    headers: in_array(HttpMethod::Query->value, $allowedMethods, true) ? self::ACCEPT_QUERY : [],
                );
            }

            if ($allowedMethods !== []) {
                return Response::json(
                    payload: ['message' => 'Method Not Allowed'],
                    status: 405,
                    headers: ['Allow' => implode(', ', $allowedMethods)]
                        + (in_array(HttpMethod::Query->value, $allowedMethods, true) ? self::ACCEPT_QUERY : []),
                );
            }

            $conventionHandler = $this->conventionRouteResolver->resolve($request);
            if ($conventionHandler === null) {
                return Response::notFound();
            }

            if ($request->method() === 'OPTIONS') {
                $attributes = $this->controllerResolver->options($conventionHandler);
                $headers = isset($attributes['methods']) && is_array($attributes['methods'])
                    ? ['Allow' => implode(', ', $attributes['methods'])]
                    : [];
                if (in_array(HttpMethod::Query->value, (array) ($attributes['methods'] ?? []), true)) {
                    $headers += self::ACCEPT_QUERY;
                }

                return Response::json(
                    payload: ['attributes' => $attributes],
                    headers: $headers,
                );
            }

            if ($request->httpMethod() === HttpMethod::Query
                && !$this->controllerResolver->declaresMethod($conventionHandler)
            ) {
                return $this->queryNotDeclared();
            }

            return Response::fromResult(
                $this->controllerResolver->invoke($conventionHandler, $request),
            );
        }

        return Response::fromResult(
            $this->controllerResolver->invoke($route->handler(), $request),
        );
    }

    /**
     * QUERY so vale numa action de convencao que declara #[Method] com QUERY; sem o attribute, e 405.
     *
     * @throws JsonException
     */
    private function queryNotDeclared(): Response
    {
        $allowed = array_filter(
            HttpMethod::cases(),
            static fn(HttpMethod $method): bool => !in_array($method, [HttpMethod::Query, HttpMethod::Options], true),
        );

        return Response::json(
            payload: ['message' => 'Method QUERY is not allowed for this endpoint.'],
            status: 405,
            headers: ['Allow' => implode(', ', array_map(static fn(HttpMethod $m): string => $m->value, $allowed))],
        );
    }

    /**
     * @throws JsonException
     */
    private function exceptionResponse(Throwable $exception, Request $request): Response
    {
        if ($exception instanceof HttpException) {
            return $this->httpExceptionResponse($exception);
        }

        $mapped = $this->mappedResponse($exception, $request);
        $isPdo = $exception instanceof PDOException;
        $sqlState = $exception instanceof PDOException ? $this->sqlState($exception) : null;

        if ($mapped === null) {
            if ($isPdo && $sqlState !== null && in_array($sqlState, $this->transientSqlStates, true)) {
                $mapped = Response::json(
                    payload: ['message' => 'Service Unavailable'],
                    status: 503,
                    headers: ['Retry-After' => (string) $this->retryAfterSeconds],
                );
            } else {
                $mapped = Response::internalServerError(
                    message: $this->debug ? $exception->getMessage() : 'Internal Server Error',
                );
            }
        }

        if ($exception instanceof PDOException) {
            $this->log($mapped->status() === 503 ? 'warning' : 'error', 'Unhandled database exception', [
                'exception' => $exception::class,
                'sqlstate' => $sqlState,
                'status' => $mapped->status(),
                'detail' => $exception->getMessage(),
            ]);
        }

        return $mapped;
    }

    /**
     * @throws JsonException
     */
    private function httpExceptionResponse(HttpException $exception): Response
    {
        $payload = ['message' => $exception->getMessage()];
        if ($exception->errors() !== []) {
            $payload['errors'] = $exception->errors();
        }

        return Response::json(
            payload: $payload,
            status: $exception->status(),
            headers: $exception->headers(),
        );
    }

    /**
     * @throws JsonException
     */
    private function mappedResponse(Throwable $exception, Request $request): ?Response
    {
        foreach (array_reverse($this->exceptionMappings) as $mapping) {
            if (!$exception instanceof $mapping['class']) {
                continue;
            }

            try {
                $result = ($mapping['mapper'])($exception, $request);
            } catch (Throwable $mapperFailure) {
                $this->log('error', 'Exception mapper failed', [
                    'exception' => $mapperFailure::class,
                    'detail' => $mapperFailure->getMessage(),
                ]);

                continue;
            }

            if ($result instanceof HttpException) {
                return $this->httpExceptionResponse($result);
            }
            if ($result instanceof Response) {
                return $result;
            }
        }

        return null;
    }

    private function sqlState(PDOException $exception): ?string
    {
        foreach ([$exception->errorInfo[0] ?? null, $exception->getCode()] as $candidate) {
            if ($candidate !== null && $candidate !== '' && $candidate !== 0) {
                $state = (string) $candidate;

                return preg_match('/^[0-9A-Z]{5}$/', $state) === 1 ? $state : null;
            }
        }

        return null;
    }

    /**
     * @param array<string, mixed> $context
     */
    private function log(string $level, string $message, array $context): void
    {
        try {
            if ($this->container === null || !$this->container->has(Logger::class)) {
                return;
            }
            $logger = $this->container->get(Logger::class);
            if ($logger instanceof Logger) {
                $logger->write($level, $message, $context);
            }
        } catch (Throwable) {
            // Falha do logger nunca altera a resposta.
        }
    }

    /**
     * @throws JsonException
     */
    private function finalizeResponse(Request $request, Response $response): Response
    {
        $response = $this->withRequestIdPayload($request, $response)
            ->withHeader('X-Request-Id', $request->requestId());

        foreach ($this->responseHooks as $hook) {
            try {
                $result = $hook($response, $request);
                if (!$result instanceof Response) {
                    throw new \UnexpectedValueException('Response hook must return a Response.');
                }
                $response = $result;
            } catch (Throwable $exception) {
                $this->logHookFailure($exception);
            }
        }

        $response = $response->withHeader('X-Request-Id', $request->requestId());

        return $request->httpMethod() === HttpMethod::Head
            ? $response->withBody('')
            : $response;
    }

    private function logHookFailure(Throwable $exception): void
    {
        try {
            if ($this->container !== null && $this->container->has(Logger::class)) {
                $logger = $this->container->get(Logger::class);
                if ($logger instanceof Logger) {
                    $logger->error('Response hook failed', ['exception' => $exception::class]);
                }
            }
        } catch (Throwable) {
            // Falha de log nunca deve afetar a resposta.
        }
    }

    /**
     * @throws JsonException
     */
    private function withRequestIdPayload(Request $request, Response $response): Response
    {
        if ($response->status() < 400 || !$this->isJsonResponse($response)) {
            return $response;
        }

        $payload = json_decode($response->body(), true);
        if (!is_array($payload)) {
            return $response;
        }

        // Corpo JSON que nao e objeto mantem o comportamento antigo (sem `errors`).
        $isObject = str_starts_with(ltrim($response->body()), '{');
        $needsErrors = $isObject && !array_key_exists('errors', $payload);
        if (!$needsErrors && array_key_exists('request_id', $payload)) {
            return $response;
        }

        if ($needsErrors) {
            $ordered = [];
            foreach ($payload as $key => $value) {
                $ordered[$key] = $value;
                if ($key === 'message') {
                    $ordered['errors'] = [];
                }
            }
            $payload = array_key_exists('errors', $ordered) ? $ordered : ['errors' => []] + $ordered;
        }

        if (!array_key_exists('request_id', $payload)) {
            $payload['request_id'] = $request->requestId();
        }

        return Response::json(payload: $payload, status: $response->status(), headers: $response->headers());
    }

    private function isJsonResponse(Response $response): bool
    {
        foreach ($response->headers() as $name => $value) {
            if (strtolower((string) $name) !== 'content-type') {
                continue;
            }

            return str_contains(strtolower((string) $value), 'application/json');
        }

        return false;
    }
}
