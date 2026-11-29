# Corpo de erro e fábricas de HttpException

[README](../README.md)

Este documento é o contrato do corpo das respostas de erro e das fábricas de `HttpException`.

## O corpo de erro

Toda resposta JSON com status `400` ou maior, gerada pelo `HttpKernel` (via `$app->handle()`), tem o corpo:

```json
{"message": "<texto>", "errors": {}, "request_id": "<id da request>"}
```

Regras:

- `message` é sempre uma string.
- `errors` está **sempre presente**. Sem detalhes, vale o array vazio: em JSON é `[]` (a lista vazia do PHP). Com
  detalhes, é o objeto que a `HttpException` ou a resposta trouxe, sem alteração.
- `request_id` é o `X-Request-Id` da requisição (regra que já existia).
- A ordem das chaves é `message`, `errors`, `request_id` (detalhes abaixo).
- Vale para todo erro do kernel: `HttpException`, 404 de rota ou de convenção, 405, 400 por corpo JSON inválido,
  500 por exceção não tratada e respostas de erro devolvidas por um controller com `Response::badRequest`,
  `Response::notFound` etc.
- Não vale para respostas que não são JSON (por exemplo `Response::text` com status 4xx). Elas continuam como estão.
- JSON de erro cujo corpo não é um objeto (por exemplo uma lista `["a", "b"]`) mantém o comportamento antigo: não
  recebe `errors`; só recebe `request_id`, como antes.
- Se o corpo JSON de erro já tem a chave `errors` (inclusive `[]` ou `null`), o kernel não a altera. Uma exceção:
  quando o kernel precisa acrescentar `request_id`, o corpo é decodificado e codificado de novo, e um `errors` que era
  objeto vazio (`{}`) sai como `[]`.
- Ordem das chaves: o kernel coloca `errors` logo depois de `message`; se não há `message`, `errors` vem primeiro.
  `request_id` vai sempre por último. As demais chaves do corpo mantêm a ordem original.

Antes, a chave `errors` era omitida quando vazia. O comportamento antigo é o contraexemplo: `{"message": "Not Found",
"request_id": "abc"}` **não** é mais um corpo de erro válido do framework.

### Exemplos

| Situação | Status | Corpo (com `request_id` omitido) |
|---|---|---|
| Rota inexistente | 404 | `{"message": "Not Found", "errors": []}` |
| Método não permitido | 405 | `{"message": "Method Not Allowed", "errors": []}` |
| Corpo JSON inválido | 400 | `{"message": "<mensagem do erro de corpo>", "errors": []}` |
| Exceção não tratada | 500 | `{"message": "Internal Server Error", "errors": []}` |
| `HttpException::badRequest('Invalid fields', ['email' => 'Invalid field type'])` | 400 | `{"message": "Invalid fields", "errors": {"email": "Invalid field type"}}` |
| `HttpException::unauthorized('Unauthorized', errors: ['token' => 'Expired'])` | 401 | `{"message": "Unauthorized", "errors": {"token": "Expired"}}` |
| `HttpException::forbidden()` | 403 | `{"message": "Forbidden", "errors": []}` |
| `HttpException::notFound('Not Found', errors: ['workspace' => 'Unknown'])` | 404 | `{"message": "Not Found", "errors": {"workspace": "Unknown"}}` |

Os testes que comparam o corpo devem comparar o JSON decodificado: `[]` e o objeto vazio não são distinguidos pelo
PHP em `json_decode(..., true)`.

## Fábricas de `HttpException`

`unauthorized`, `forbidden` e `notFound` passam a aceitar `errors` opcional, como `badRequest`, `conflict` e
`unprocessable` já aceitavam.

```php
public static function unauthorized(string $message = 'Unauthorized', array $headers = [], array $errors = []): self;
public static function forbidden(string $message = 'Forbidden', array $headers = [], array $errors = []): self;
public static function notFound(string $message = 'Not Found', array $headers = [], array $errors = []): self;
```

- `array<string, mixed> $errors`: erros seguros para o cliente; padrão `[]`.
- `errors` entra **depois** de `headers`, e não antes como em `badRequest`. Assim, quem já chama
  `unauthorized('msg', ['WWW-Authenticate' => 'Bearer'])` continua funcionando sem mudança (compatibilidade). A
  ordem diferente é intencional; para novos usos, prefira argumentos nomeados:
  `HttpException::unauthorized(errors: [...])`.
- `HttpException::errors()` devolve o array recebido (`[]` quando não informado). Nada mais muda na classe.

## Impacto de versão

- Corpo de erro: a chave `errors` é **acrescentada** em respostas que antes não a tinham. Clientes que leem o corpo por
  chave não quebram. Só quebra quem compara o corpo inteiro com igualdade estrita (sem `errors`). Tratado como
  mudança compatível: **minor**.
- Fábricas: parâmetro novo no fim da lista, com padrão. Chamadas existentes continuam válidas: **minor**.
- Aplicações que testam o corpo exato de um 404/405/500 precisam acrescentar `"errors": []`.

---

[README](../README.md)
