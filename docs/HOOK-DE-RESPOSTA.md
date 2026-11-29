# Hook global de resposta

[README](../README.md)

O hook de resposta aplica um ajuste comum (em geral, cabeçalhos de segurança) a **toda** resposta devolvida por
`$app->handle()`, inclusive as de erro.

## Por que um hook e não um middleware

Um middleware só envolve o que passa pelo pipeline. As respostas geradas por `HttpException`, por exceção não tratada,
por corpo JSON inválido (400) e por rota inexistente (404) são montadas pelo `HttpKernel` fora desse caminho. O
middleware não as marca. O hook roda no acabamento final do kernel, depois de qualquer resposta existir, então vale
para todas e pode ser testado com `$app->handle()`, sem emitir nada.

## API

```php
namespace Elavora\Api\Framework;

final class Application
{
    /**
     * Registra um hook aplicado a toda resposta de handle().
     *
     * @param callable(Http\Response, Http\Request): Http\Response $hook
     */
    public function onResponse(callable $hook): self;
}
```

Uso:

```php
$app->onResponse(
    static fn (Response $response, Request $request): Response =>
        $response->withHeader('X-Content-Type-Options', 'nosniff')
);
```

## Regras

- O hook recebe a `Response` final e a `Request`, e devolve uma `Response` (as respostas são imutáveis; use
  `withHeader` e `withBody`).
- Roda para **toda** resposta de `handle()`: sucesso, `HttpException` (400, 401, 403, 404, 409, 422...), 404 de rota ou
  de convenção, 405, `OPTIONS`, 400 por corpo JSON inválido, 500 por exceção não tratada, `PDOException` mapeada e respostas de
  controllers.
- Roda **depois** de o kernel acrescentar o header `X-Request-Id` (em toda resposta) e o campo `request_id` no corpo (só
  nas respostas de erro, status 400 ou maior; em sucesso o corpo não muda), e depois dos middlewares.
  Logo ele enxerga a resposta como ela sairá.
- Em `HEAD`, o hook recebe a resposta ainda com corpo e o kernel esvazia o corpo depois dele; os headers do hook são
  mantidos.
- `X-Request-Id` não pode ser removido nem alterado pelo hook: o kernel o reaplica ao final com o id da requisição.
  O restante dos headers, inclusive os já definidos pelo controller, o hook pode sobrescrever.
- Vários hooks rodam na ordem em que foram registrados, cada um recebendo a saída do anterior.
- Se um hook lançar exceção ou devolver algo que não é `Response`, o kernel ignora esse hook, usa a resposta anterior e
  grava no log (`Logger` do container, se houver) a mensagem `Response hook failed` no nível `error`, com
  `context.exception` (classe). A resposta continua sendo devolvida; `handle()` nunca lança por causa de um hook.
- Não há hook para a request que o framework nem chega a montar (`Request::fromGlobals()` fora de `handle()`).
- Os headers do hook são testáveis assim:

```php
$response = $app->handle(new Request(method: 'GET', path: '/nao-existe'));
// $response->status() === 404
// $response->headers()['X-Content-Type-Options'] === 'nosniff'
```

## Exemplos

| Situação | Status | Header do hook `X-Content-Type-Options: nosniff` |
|---|---|---|
| `GET /health` (200) | 200 | presente |
| `GET /nao-existe` | 404 | presente |
| Controller lança `HttpException::forbidden()` | 403 | presente |
| Corpo JSON inválido | 400 | presente |
| Controller lança exceção qualquer | 500 | presente |
| `GET` em rota só `POST` | 405 | presente (e `Allow` continua) |
| Hook lança exceção | o da resposta original | ausente; o erro vai para o log |

## Impacto de versão

Método novo na `Application`, sem mudança em nada existente: **minor**.

---

[README](../README.md)
