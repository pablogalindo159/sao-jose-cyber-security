# Integração com o infosjp-novo

Falta criar o lado do infosjp-novo: este guia diz o que ele precisa chamar e receber.

## Ligar

1. Cyber Security: **Configurações > Integração**, marque Ativar, informe o endereço que recebe os avisos e salve.
2. Copie o **token** e o **segredo**. Eles aparecem uma vez só.
3. No infosjp-novo, guarde no `.env`: `CYBER_URL`, `CYBER_TOKEN`, `CYBER_SEGREDO`.

O elo entre os sistemas é o **código do cliente** (o id dele no infosjp-novo).

## O que o infosjp-novo chama

Base: `https://SEU-PAINEL/api/v1/integracao`. Cabeçalhos: `Authorization: Bearer TOKEN` e `Accept: application/json`. Limite: 120 chamadas por minuto.

| Chamada | Para quê |
|---|---|
| `PUT /clientes/{codigo}` | Cria ou atualiza o cliente. Campos: `nome` (obrigatório), `documento`, `telefone`, `email` |
| `GET /clientes/{codigo}/uso?mes=2027-01` | Minutos e visitas usados, franquia e excedente, para cobrar |
| `GET /incidentes?desde=&codigo=&situacao=aberto` | Lista incidentes, 100 por página. `situacao`: `aberto` ou `resolvido` |
| `POST /incidentes` | Abre chamado. Campos: `cliente_codigo`, `titulo`, `descricao`, `severidade` (`baixa`, `media`, `alta`, `critica`), `os` |
| `PUT /incidentes/{id}/os` | Grava o número da OS no incidente. Campo: `os` |

- Repetir `POST /incidentes` com a mesma `os` não cria outro chamado.
- Cliente criado pela API nasce **sem autorização de monitoramento**. Ela é marcada no painel, com o contrato em mãos.
- Token errado devolve 401; cliente desconhecido, 404; campo inválido, 422.

## O que o infosjp-novo recebe

Um `POST` a cada incidente aberto ou resolvido, inclusive os de clientes sem código (`cliente_codigo` vem `null`: ignore):

```json
{"id": 12, "evento": "incidente.aberto", "dados": {"id": 40, "titulo": "MikroTik sem resposta", "severidade": "critica", "cliente_codigo": "10", "equipamento": "MikroTik Loja 2", "aberto_em": "2027-01-05T09:10:00-03:00", "resolvido_em": null, "solucao": null, "os": null, "minutos_remoto": 0, "minutos_visita": 0, "link": "https://..."}}
```

O outro evento é `incidente.resolvido`. O botão de teste também envia um aviso: trate qualquer evento desconhecido respondendo 200.

Se a resposta não for 2xx, o painel tenta de novo, até 10 vezes. O mesmo aviso pode chegar duas vezes: use o `id` de fora para não repetir.

### Exemplo em Laravel

```php
// routes/api.php
Route::post('cyber/avisos', function (Request $r) {
    $data = (string) $r->header('X-SJ-Data');
    $certa = hash_hmac('sha256', $data.'.'.$r->getContent(), config('services.cyber.segredo'));
    abort_unless(hash_equals($certa, (string) $r->header('X-SJ-Assinatura')) && abs(time() - (int) $data) < 300, 401);

    // Tabela cyber_avisos com a coluna aviso_id única.
    if (DB::table('cyber_avisos')->insertOrIgnore(['aviso_id' => $r->input('id'), 'created_at' => now()])) {
        if ($r->input('evento') === 'incidente.aberto' && $r->input('dados.cliente_codigo')) {
            // Crie a OS aqui e devolva o número com PUT /incidentes/{id}/os
        }
    }

    return response()->noContent();
});
```

```php
// Horas do mês, para a cobrança
$uso = Http::withToken(config('services.cyber.token'))->acceptJson()
    ->get(config('services.cyber.url')."/api/v1/integracao/clientes/{$cliente->id}/uso", ['mes' => '2027-01'])
    ->throw()->json();
// $uso['excedente_minutos'], $uso['excedente_visitas']
```

Mensalidade e boleto continuam no sistema de cobrança: o Cyber Security só informa o uso.
