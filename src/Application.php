<?php

declare(strict_types=1);

namespace Elavora\Api\Framework;

use Elavora\Api\Framework\Contracts\Extension;
use Elavora\Api\Framework\Http\HttpKernel;
use Elavora\Api\Framework\Http\HttpMethod;
use Elavora\Api\Framework\Http\Request;
use Elavora\Api\Framework\Http\Response;
use Elavora\Api\Framework\Http\ResponseEmitter;
use Elavora\Api\Framework\Routing\ControllerResolver;
use Elavora\Api\Framework\Routing\ConventionRouteResolver;
use Elavora\Api\Framework\Routing\Router;

/**
 * Ponto principal de configuracao e execucao de uma aplicacao Elavora.
 *
 * Registra rotas, middlewares, extensoes e despacha requests para o kernel HTTP.
 */
final class Application
{
    private readonly Router $router;
    private readonly Container $container;
    private readonly HttpKernel $kernel;
    private readonly ResponseEmitter $emitter;

    private function __construct(bool $debug = false)
    {
        $this->router = new Router();
        $this->container = new Container();
        $this->kernel = new HttpKernel(
            router: $this->router,
            controllerResolver: new ControllerResolver($this->container),
            conventionRouteResolver: new ConventionRouteResolver(container: $this->container),
            debug: $debug,
            container: $this->container,
        );
        $this->emitter = new ResponseEmitter();
    }

    /**
     * Cria uma aplicacao Elavora.
     *
     * @param bool $debug Quando true, respostas 500 podem expor a mensagem da excecao.
     */
    public static function create(bool $debug = false): self
    {
        return new self(debug: $debug);
    }

    /**
     * Retorna o container de dependencias da aplicacao.
     */
    public function container(): Container
    {
        return $this->container;
    }

    /**
     * Registra uma extensao do framework.
     */
    public function extend(Extension $extension): self
    {
        $extension->register($this);

        return $this;
    }

    /**
     * Adiciona um middleware HTTP.
     *
     * O middleware recebe Request e next callable, e deve retornar Response.
     */
    public function middleware(callable $middleware): self
    {
        $this->kernel->middleware($middleware);

        return $this;
    }

    /**
     * Registra um hook aplicado a toda resposta de handle().
     *
     * @param callable(Response, Request): Response $hook
     * @see docs/HOOK-DE-RESPOSTA.md
     */
    public function onResponse(callable $hook): self
    {
        $this->kernel->onResponse($hook);

        return $this;
    }

    /**
     * Registra uma rota HTTP.
     *
     * @param string|HttpMethod $method Metodo HTTP aceito pela rota.
     * @param string $path Path da rota, com ou sem barra inicial.
     * @param mixed $handler Callable ou par [Controller::class, 'metodo'].
     */
    public function route(string|HttpMethod $method, string $path, mixed $handler): self
    {
        $this->router->add(method: $method, path: $path, handler: $handler);

        return $this;
    }

    /**
     * Registra uma rota GET.
     *
     * @param mixed $handler Callable ou par [Controller::class, 'metodo'].
     */
    public function get(string $path, mixed $handler): self
    {
        return $this->route(method: HttpMethod::Get, path: $path, handler: $handler);
    }

    /**
     * Registra uma rota POST.
     *
     * @param mixed $handler Callable ou par [Controller::class, 'metodo'].
     */
    public function post(string $path, mixed $handler): self
    {
        return $this->route(method: HttpMethod::Post, path: $path, handler: $handler);
    }

    /**
     * Registra uma rota PUT.
     *
     * @param mixed $handler Callable ou par [Controller::class, 'metodo'].
     */
    public function put(string $path, mixed $handler): self
    {
        return $this->route(method: HttpMethod::Put, path: $path, handler: $handler);
    }

    /**
     * Registra uma rota PATCH.
     *
     * @param mixed $handler Callable ou par [Controller::class, 'metodo'].
     */
    public function patch(string $path, mixed $handler): self
    {
        return $this->route(method: HttpMethod::Patch, path: $path, handler: $handler);
    }

    /**
     * Registra uma rota DELETE.
     *
     * @param mixed $handler Callable ou par [Controller::class, 'metodo'].
     */
    public function delete(string $path, mixed $handler): self
    {
        return $this->route(method: HttpMethod::Delete, path: $path, handler: $handler);
    }

    /**
     * Registra uma rota QUERY (consulta segura e idempotente, com corpo).
     *
     * @param mixed $handler Callable ou par [Controller::class, 'metodo'].
     * @see docs/ROTEAMENTO.md
     */
    public function query(string $path, mixed $handler): self
    {
        return $this->route(method: HttpMethod::Query, path: $path, handler: $handler);
    }

    /**
     * Define quais SQLSTATE contam como transitorios (503 + Retry-After).
     *
     * @param list<string> $sqlStates Cada item com 5 caracteres entre 0-9 e A-Z.
     * @param int $retryAfterSeconds Valor de Retry-After, inteiro maior ou igual a 1.
     * @throws \InvalidArgumentException SQLSTATE mal formado, ou $retryAfterSeconds menor que 1.
     * @see docs/EXCECOES-PDO.md
     */
    public function transientSqlStates(array $sqlStates, int $retryAfterSeconds = 1): self
    {
        $this->kernel->transientSqlStates($sqlStates, $retryAfterSeconds);

        return $this;
    }

    /**
     * Registra um mapeamento de excecao para resposta (HttpException, Response ou null).
     *
     * @param class-string<\Throwable> $exceptionClass Classe ou interface; vale para subclasses.
     * @param callable(\Throwable, Request): (Exceptions\HttpException|Response|null) $mapper
     * @see docs/EXCECOES-PDO.md
     */
    public function mapException(string $exceptionClass, callable $mapper): self
    {
        $this->kernel->mapException($exceptionClass, $mapper);

        return $this;
    }

    /**
     * Processa uma request e retorna uma resposta.
     */
    public function handle(Request $request): Response
    {
        return $this->kernel->handle($request);
    }

    /**
     * Envia a resposta HTTP para o cliente.
     */
    public function emit(Response $response): void
    {
        $this->emitter->emit($response);
    }
}
