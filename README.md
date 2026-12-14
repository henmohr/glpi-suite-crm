# glpi-suite-crm

Plugin de integração **GLPI ↔ SuiteCRM**:

- **GLPI → SuiteCRM**: cada chamado (ticket) do GLPI vira um *Case* no SuiteCRM, sincronizado de forma **assíncrona** via fila com retry. O histórico público do atendimento vai junto na descrição do Case.
- **SuiteCRM → GLPI**: quando uma oportunidade é marcada como *Closed Won* no SuiteCRM, um webhook assinado cria um chamado de implantação no GLPI.

```
   GLPI                                  SuiteCRM
 ┌─────────────┐   fila + cron (retry)   ┌─────────────┐
 │  Ticket     │ ──────────────────────▶ │  Case       │
 │  Followups  │                         │  Contact    │
 │             │ ◀────────────────────── │  Opportunity│
 │  Chamado de │   webhook HMAC-SHA256   │  (Closed Won)│
 │  implantação│                         │             │
 └─────────────┘                         └─────────────┘
```

## Requisitos

| Componente | Versão |
|---|---|
| GLPI | 10.0.10 – 12.x |
| PHP | 8.1+ (extensões `curl`, `json`, `mbstring`) |
| SuiteCRM | 7.12+ ou 8.x com **API V8** habilitada |

## Instalação

1. Coloque o código em `plugins/suitecrm` — **o nome do diretório precisa ser `suitecrm`** (é a chave do plugin, usada nas funções `plugin_suitecrm_*`):

   ```bash
   cd /caminho/do/glpi/plugins
   git clone https://github.com/henmohr/glpi-suite-crm.git suitecrm
   ```

2. (Opcional) Gere o autoloader do Composer — o plugin funciona sem ele, pois os arquivos de `src/` são carregados por `setup.php`:

   ```bash
   cd suitecrm && composer dump-autoload
   ```

3. No GLPI: **Configurar → Plugins → SuiteCRM Integration → Instalar → Ativar**.
   A instalação cria as tabelas:

   | Tabela | Função |
   |---|---|
   | `glpi_plugin_suitecrm_configs` | Configuração única (linha `id = 1`) |
   | `glpi_plugin_suitecrm_links` | Vínculo ticket ↔ Case (`tickets_id` único) |
   | `glpi_plugin_suitecrm_queues` | Fila de sincronização com retry exponencial |
   | `glpi_plugin_suitecrm_inbounds` | Oportunidades já convertidas (idempotência) |

4. Configure a integração em **Configurar → Plugins → SuiteCRM Integration**:
   - **URL do SuiteCRM** — ex.: `https://crm.exemplo.org`
   - **OAuth2 Client ID / Secret** — credenciais criadas no SuiteCRM (abaixo)
   - **Segredo do webhook inverso** — segredo compartilhado com quem envia os webhooks
   - **Entidade padrão** — entidade do GLPI onde os chamados recebidos são criados
   - **Verificar TLS** — mantenha ativo em produção
   - Botão **Testar conexão** valida as credenciais via `GET /Api/V8/current-user`

   Segredos são gravados criptografados com `GLPIKey` (prefixo `enc:`).

## Configurando o SuiteCRM

### 1. Cliente OAuth2

**Admin → OAuth2 Clients and Tokens** (API V8 precisa estar habilitada em *Admin → System Settings*):

- Crie um *Client Credentials* (grant type: `client_credentials`) para a integração servidor-servidor.
- Dê permissão ao usuário associado para ler/escrever `Cases` e ler `Contacts`.

### 2. Webhook de oportunidade ganha

O plugin espera `POST` JSON em:

```
https://SEU_GLPI/plugins/suitecrm/front/webhook.php
```

com os headers de assinatura:

```
X-GLPI-SuiteCRM-Timestamp: <epoch em segundos>
X-GLPI-SuiteCRM-Signature: sha256=<hmac-sha256 de "timestamp.corpo">
```

Body:

```json
{
  "event": "opportunity.won",
  "opportunity": { "id": "uuid-do-suitecrm", "name": "Implantação ACME" },
  "account": { "name": "ACME Ltda" },
  "contact": { "name": "João Silva", "email": "joao@acme.org" }
}
```

Envio a partir do SuiteCRM (logic hook), em `custom/modules/Opportunities/logic_hooks.php`:

```php
<?php
$hook_array['after_save'][] = [1, 'Notifica GLPI', 'GlpiWebhookNotifier.php'];
```

e a classe em `custom/modules/Opportunities/GlpiWebhookNotifier.php`:

```php
<?php

class GlpiWebhookNotifier
{
    private const GLPI_WEBHOOK = 'https://SEU_GLPI/plugins/suitecrm/front/webhook.php';
    private const SECRET      = 'MESMO-SEGREDO-DO-PLUGIN'; // troque!

    public function send(SugarBean $bean, $event, $arguments): void
    {
        if ($bean->sales_stage !== 'Closed Won') {
            return;
        }

        $payload = json_encode([
            'event'      => 'opportunity.won',
            'opportunity'=> ['id' => $bean->id, 'name' => $bean->name],
            'account'    => ['name' => $bean->account_name ?? ''],
            'contact'    => ['name' => $bean->contact_name ?? '', 'email' => $bean->contact_email ?? ''],
        ], JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);

        $timestamp = (string) time();
        $signature = 'sha256=' . hash_hmac('sha256', $timestamp . '.' . $payload, self::SECRET);

        $ch = curl_init(self::GLPI_WEBHOOK);
        curl_setopt_array($ch, [
            CURLOPT_POST           => true,
            CURLOPT_POSTFIELDS     => $payload,
            CURLOPT_HTTPHEADER     => [
                'Content-Type: application/json',
                'X-GLPI-SuiteCRM-Timestamp: ' . $timestamp,
                'X-GLPI-SuiteCRM-Signature: ' . $signature,
            ],
            CURLOPT_RETURNTRANSFER => true,
            CURLOPT_TIMEOUT        => 10,
        ]);
        curl_exec($ch);
        curl_close($ch);
    }
}
```

Eventos aceitos: apenas `opportunity.won` (outros retornam `422`). A criação é idempotente: a mesma oportunidade nunca gera dois chamados (resposta `200` com `"duplicate": true`).

## Como funciona a sincronação GLPI → SuiteCRM

1. Hooks `item_add`/`item_update` de `Ticket` e `ITILFollowup` enfileiram eventos (`ticket.changed`, `followup.changed`) em `glpi_plugin_suitecrm_queues`. Eventos do mesmo ticket são coalescidos (uma linha `pending` por ticket).
2. A task **`GlpiPlugin\Suitecrm\SyncQueue::process`** (registrada no agendador de tarefas do GLPI, a cada 60 s) consome até 25 itens por execução:
   - monta o payload (título, status, prioridade, descrição + histórico público);
   - cria o Case (`POST /Api/V8/module`) ou atualiza (`PATCH`) se o ticket já tem vínculo;
   - vincula o Case ao Contato do SuiteCRM pelo e-mail do solicitante (opcional);
   - registra/atualiza o vínculo em `glpi_plugin_suitecrm_links`.
3. Falhas têm retry com backoff exponencial (`2^tentativas` minutos, máx. 6 h) até 8 tentativas; depois o item vira `failed` com o erro registrado em `last_error`. Reative manualmente com:

   ```sql
   UPDATE glpi_plugin_suitecrm_queues SET status='pending', attempts=0, next_attempt_at=NOW() WHERE id=...;
   ```

Se preferir cron externo ao invés do agendador interno do GLPI:

```cron
* * * * * www-data cd /var/www/glpi && /usr/bin/php bin/console glpi:cron:run --no-interaction >/dev/null 2>&1
```

(As *automatic actions* do GLPI rodam por esse comando; a task do plugin entra no lote. Defina o modo de execução como `CLI` em **Configurar → Ações automáticas**.)

## Mapeamento de campos

| GLPI | SuiteCRM (Case) | Regra |
|---|---|---|
| `name` | `name` | `[GLPI #<id>] <título>` |
| `content` + followups públicos | `description` | texto puro, máx. 60 000 caracteres |
| `status` 1 / 2,3 / 4 / 5,6 | `Open_New` / `Open_Assigned` / `Open_Pending` / `Closed_Closed` | |
| `priority` 1-2 / 3-4 / 5-6 | `P3` / `P2` / `P1` | |
| solicitante | Case ↔ Contacts | vínculo por e-mail (opcional) |

## Segurança

- Webhook protegido por **HMAC-SHA256** sobre `timestamp.corpo`, comparado com `hash_equals` (sem timing leak). Replays são bloqueados por janela de ±300 s.
- O endpoint do webhook é registrado como *stateless* (`SessionManager::registerPluginStatelessPath`) para não exigir sessão/CSRF de máquina.
- `client_secret` e `webhook_secret` ficam criptografados em banco via `GLPIKey`.
- A verificação TLS do SuiteCRM é configurável (desligue apenas em homologação).

## Desenvolvimento

```bash
composer install          # apenas para testes
composer test             # phpunit (tests/)
composer lint             # php -l em todos os arquivos
```

Os testes cobrem o mapeamento de status/prioridade (`StatusMapper`) e a assinatura do webhook (`WebhookSignature`), incluindo janela de replay e corrupção de payload.

## Estrutura

```
setup.php                 # inicialização, hooks, versão, pré-requisitos
hook.php                  # install/uninstall (schema + CronTask) e hooks de ticket
front/config.form.php     # tela de configuração + teste de conexão
front/webhook.php         # endpoint assinado SuiteCRM → GLPI
src/Config.php            # formulário de configuração
src/ConfigRepository.php  # persistência com segredos criptografados
src/SuiteCrmClient.php    # cliente HTTP da API V8 (OAuth2)
src/SyncQueue.php         # fila assíncrona + cron de processamento
src/TicketPayloadBuilder.php  # montagem do payload do Case
src/StatusMapper.php      # mapas de status e prioridade
src/WebhookSignature.php  # HMAC do webhook (testável)
tests/                    # testes unitários (PHPUnit 10/11)
```

## Limitações conhecidas

- Sincronização GLPI → SuiteCRM é unidirecional (o Case criado não alimenta os campos do ticket de volta).
- Apenas o solicitante principal é vinculado como Contato do Case.
- Anexos não são sincronizados.

## Licença

GPL-3.0-or-later © LibreCode Coop
