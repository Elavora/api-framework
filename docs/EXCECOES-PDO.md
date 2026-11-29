# PDOException como resposta HTTP

[README](../README.md)

Uma `PDOException` que escapa de um controller nunca devolve ao cliente o texto do driver (SQL, nome de função,
SQLSTATE). O `HttpKernel` converte a exceção numa resposta HTTP genérica e grava o detalhe no log.

Os corpos abaixo usam o formato de erro de [Corpo de erro e fábricas](ERROS-HTTP.md) (`message`, `errors`,
`request_id`). `request_id` é omitido nas tabelas.

## Comportamento padrão

| Exceção | Status | Corpo | Headers extras | Log |
|---|---|---|---|---|
| `PDOException` com SQLSTATE comum | 500 | `{"message": "Internal Server Error", "errors": []}` | nenhum | nível `error` |
| `PDOException` com SQLSTATE transitório (`40P01`, `40001`) | 503 | `{"message": "Service Unavailable", "errors": []}` | `Retry-After: 1` | nível `warning` |

Regras:

- O corpo **nunca** contém a mensagem da exceção, o SQL, o SQLSTATE nem o nome do driver. Isto vale também com
  `Application::create(debug: true)` para o 503. No 500, o `debug: true` mantém o comportamento que já existe para
  qualquer exceção: a mensagem da exceção aparece em `message`. Em produção (`debug: false`), a mensagem é sempre a genérica.
- O SQLSTATE é lido de `$exception->errorInfo[0]` e, se não houver, de `$exception->getCode()`, desde que tenha 5
  caracteres entre `0-9` e `A-Z`. Se não houver SQLSTATE válido, a exceção é tratada como comum (500).
- `40P01` é deadlock detectado (PostgreSQL) e `40001` é falha de serialização. Ambos indicam que repetir o pedido
  pode funcionar, por isso 503 com `Retry-After`.
- `Retry-After` é um inteiro de segundos, padrão `1`.
- Uma `HttpException` lançada pela aplicação nunca passa por esse mapeamento: ela segue como hoje.
- O header `X-Request-Id` e o campo `request_id` continuam presentes, como em qualquer erro.

Contraexemplo (comportamento incorreto): um controller capturar `PDOException` só para devolver 400 com
`$e->getMessage()` no corpo expõe o SQL do deadlock. Com o mapeamento, basta deixar a exceção subir.

## O que vai para o log

Se houver um `Logger` registrado no container (`Elavora\Api\Framework\Logging\Logger`), o kernel grava uma entrada por
`PDOException` mapeada:

- mensagem `Unhandled database exception`;
- nível `error` para 500 e `warning` para 503;
- `request_id` da requisição (o `Logger` já inclui);
- `context`:

| Campo | Conteúdo |
|---|---|
| `exception` | nome da classe da exceção |
| `sqlstate` | o SQLSTATE lido pela regra acima, ou `null` |
| `status` | status HTTP devolvido (`500` ou `503`) |
| `detail` | `getMessage()` da exceção (pode conter SQL) |

Sem `Logger` no container, nada é gravado e a resposta é a mesma. Uma falha do logger nunca altera a resposta.
Como `detail` pode conter SQL, o destino do log deve ser tratado como interno.

## Configuração pela aplicação

```php
namespace Elavora\Api\Framework;

final class Application
{
    /**
     * Define quais SQLSTATE contam como transitórios (503 + Retry-After).
     * Substitui a lista padrão ['40P01', '40001'].
     *
     * @param list<string> $sqlStates Cada item com 5 caracteres entre 0-9 e A-Z.
     * @param int $retryAfterSeconds Valor de Retry-After, inteiro maior ou igual a 1.
     * @throws \InvalidArgumentException SQLSTATE mal formado, ou $retryAfterSeconds menor que 1.
     */
    public function transientSqlStates(array $sqlStates, int $retryAfterSeconds = 1): self;

    /**
     * Registra um mapeamento de exceção para resposta.
     *
     * O $mapper recebe a exceção e a Request e devolve uma HttpException (o kernel a converte em resposta, sem lançá-la), uma Response ou null.
     * null significa "não trato esta": segue o próximo mapeamento e, por fim, o padrão.
     *
     * @param class-string<\Throwable> $exceptionClass Classe ou interface; vale para subclasses.
     * @param callable(\Throwable, Http\Request): (Exceptions\HttpException|Http\Response|null) $mapper
     */
    public function mapException(string $exceptionClass, callable $mapper): self;
}
```

- `transientSqlStates([])` desliga o 503: toda `PDOException` vira 500.
- `transientSqlStates(['40P01'], 3)` faz só o deadlock virar 503, com `Retry-After: 3`.
- Os mapeamentos de `mapException` são consultados do **último registrado para o primeiro**. O primeiro cuja classe
  casa (`instanceof`) e cujo `$mapper` devolve algo diferente de `null` decide a resposta.
- Se nenhum decide, vale o padrão deste documento para `PDOException`; qualquer outra exceção segue o 500 genérico que já
  existe. `HttpException` nunca é enviada aos mapeamentos.
- Um mapeamento para `PDOException` que devolve resposta substitui o padrão por completo (inclusive o 503). O kernel
  ainda grava no log a entrada acima, com o `status` devolvido.
- Se o `$mapper` lançar exceção, ela é ignorada, é gravada no log e vale o padrão.
- A resposta mapeada passa pelo mesmo acabamento de qualquer erro: `errors` presente, `request_id`, `X-Request-Id` e
  os cabeçalhos globais de resposta, se houver.

Exemplo: devolver 409 para violação de unicidade (SQLSTATE `23505`) e deixar o resto no padrão.

```php
$app->mapException(PDOException::class, static function (Throwable $e): ?HttpException {
    return ($e->errorInfo[0] ?? null) === '23505'
        ? HttpException::conflict('Conflict')
        : null;
});
```

## Impacto de versão

Comportamento novo e opcional, com padrão que só altera o caso transitório (de 500 para 503). Sem mudança de assinatura
existente: **minor**.

---

[README](../README.md)
