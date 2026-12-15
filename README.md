# glpi-suite-crm

Plugin de integração **GLPI ↔ SuiteCRM**:

- **GLPI → SuiteCRM**: cada chamado (ticket) do GLPI vira um *Case* no SuiteCRM, sincronizado de forma **assíncrona** via fila com retry. Vão junto o histórico público do atendimento e os **anexos** (como *Notes* com arquivo no Case).
- **SuiteCRM → GLPI**: quando uma oportunidade é marcada como *Closed Won* no SuiteCRM, um webhook assinado cria um chamado de implantação no GLPI (opcional).

```
   GLPI                                  SuiteCRM
 ┌─────────────┐   fila + cron (retry)   ┌─────────────┐
 │  Ticket     │ ──────────────────────▶ │  Case       │
 │  Anexos     │                         │  Notes      │
 │  Followups  │                         │  Contact    │
 │             │ ◀────────────────────── │  Opportunity│
 │  Chamado de │   webhook HMAC-SHA256   │  (Closed Won)│
 │  implantação│                         │             │
 └─────────────┘                         └─────────────┘
```

## Configurando o acesso ao SuiteCRM — o que você precisa

São **3 informações**. Nada mais.

| # | Informação | Onde obter |
|---|---|---|
| 1 | **URL do SuiteCRM** | A URL base da instalação, ex.: `https://crm.exemplo.org` (sem barra no final) |
| 2 | **OAuth2 Client ID** | SuiteCRM → **Admin → OAuth2 Clients and Tokens** → criar cliente com grant *client credentials* |
| 3 | **OAuth2 Client Secret** | Gerado junto com o client (mostrado uma única vez — guarde) |

No SuiteCRM, antes de criar o client, confira:

- **API V8 habilitada** — *Admin → System Settings* (no SuiteCRM 7.12+ já vem habilitada).
- O usuário vinculado ao client precisa de permissão de **leitura/escrita em Cases** e **leitura em Contacts** (é ele que "assina" os Cases criados).

No GLPI: **Configurar → Plugins → SuiteCRM Integration** → preencher os 3 campos → botão **Testar conexão** (mostra como qual usuário a API autenticou) → **Salvar** → marcar **Enable synchronization**.

> O campo **"Reverse webhook secret"** é opcional e só é usado na direção SuiteCRM → GLPI (oportunidade ganha vira chamado). Se não for usar esse fluxo, deixe em branco.

### Problemas comuns

| Sintoma | Causa provável |
|---|---|
| `Could not connect to SuiteCRM: ...` | URL errada, SuiteCRM fora do ar, TLS inválido ou firewall |
| `SuiteCRM respondeu HTTP 401` | Client ID/Secret errados, ou o client foi revogado |
| `SuiteCRM respondeu HTTP 403` | Usuário do client sem permissão em Cases/Contacts |
| `SuiteCRM did not return an access_token` | O client não foi criado com grant type *client credentials* |
| Anexo marcado como `skipped` | Arquivo sem extensão, extensão bloqueada no SuiteCRM (`upload_badext`) ou acima do limite de tamanho |
| Conexão funciona, mas nada sincroniza | Falta marcar **Enable synchronization** (ou a *automatic action* do plugin está pausada em **Configurar → Ações automáticas**) |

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

3. No GLPI: **Configurar → Plugins → SuiteCRM Integration → Instalar → Ativar**. A instalação cria as tabelas:

   | Tabela | Função |
   |---|---|
   | `glpi_plugin_suitecrm_configs` | Configuração única (linha `id = 1`) |
   | `glpi_plugin_suitecrm_links` | Vínculo ticket ↔ Case (`tickets_id` único) |
   | `glpi_plugin_suitecrm_queues` | Fila de sincronização de chamados, com retry |
   | `glpi_plugin_suitecrm_attachments` | Fila de sincronização de anexos, com retry |
   | `glpi_plugin_suitecrm_inbounds` | Oportunidades já convertidas (idempotência) |

4. Configure o acesso conforme a seção acima.

## Configurando o SuiteCRM (direção SuiteCRM → GLPI)

Só é necessário se quiser o fluxo de **oportunidade ganha → chamado de implantação**.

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
    private const SECRET      = 'MESMO-…UGIN'; // troque!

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

## Como funciona a sincronização GLPI → SuiteCRM

1. Hooks `item_add`/`item_update` de `Ticket` e `ITILFollowup` enfileiram eventos (`ticket.changed`, `followup.changed`) em `glpi_plugin_suitecrm_queues`. Eventos do mesmo ticket são coalescidos (uma linha `pending` por ticket).
2. Anexos vinculados ao chamado (diretamente ou via followup) entram em `glpi_plugin_suitecrm_attachments`, um item por documento.
3. A task **`GlpiPlugin\Suitecrm\SyncQueue::process`** (registrada no agendador de tarefas do GLPI, a cada 60 s) consome as filas:
   - monta o payload do Case (título, status, prioridade, descrição + histórico público);
   - cria o Case (`POST /Api/V8/module`) ou atualiza (`PATCH`) se o ticket já tem vínculo;
   - vincula o Case ao Contato do SuiteCRM pelo e-mail do solicitante (opcional);
   - em seguida, envia cada anexo como **Note com arquivo** no Case (`filecontents` em base64, `parent_type = Cases`);
   - registra/atualiza os vínculos em `glpi_plugin_suitecrm_links` e `..._attachments`.
4. Falhas têm retry com backoff exponencial (`2^tentativas` minutos, máx. 6 h) até 8 tentativas (chamados) ou 5 (anexos); depois o item vira `failed` com o erro em `last_error`. Anexos grandes demais ou sem extensão válida viram `skipped` (sem retry). Reative manualmente com:

   ```sql
   UPDATE glpi_plugin_suitecrm_queues SET status='pending', attempts=0, next_attempt_at=NOW() WHERE id=...;
   UPDATE glpi_plugin_suitecrm_attachments SET status='pending', attempts=0, next_attempt_at=NOW() WHERE id=...;
   ```

Se preferir cron externo ao invés do agendador interno do GLPI:

```cron
* * * * * www-data cd /var/www/glpi && /usr/bin/php bin/console glpi:cron:run --no-interaction >/dev/null 2>&1
```

(As *automatic actions* do GLPI rodam por esse comando; a task do plugin entra no lote. Defina o modo de execução como `CLI` em **Configurar → Ações automáticas**.)

## Anexos

- Vão para o Case como **Notes** com o arquivo anexado (aparecem no histórico do Case).
- Limite de tamanho configurável (padrão **10 MB**); acima disso o anexo é ignorado (`skipped`) e registrado em `last_error`.
- Extensões bloqueadas pelo próprio SuiteCRM (`upload_badext`, ex.: `.php`) não são aceitas — o SuiteCRM responde com erro.
- Docs do GLPI sem arquivo físico (ex.: apenas URL) não são sincronizados.
- O envio usa base64, então o consumo de memória é ~1,33× o tamanho do arquivo.

## Mapeamento de campos

| GLPI | SuiteCRM (Case) | Regra |
|---|---|---|
| `name` | `name` | `[GLPI #<id>] <título>` |
| `content` + followups públicos | `description` | texto puro, máx. 60 000 caracteres |
| `status` 1 / 2,3 / 4 / 5,6 | `Open_New` / `Open_Assigned` / `Open_Pending` / `Closed_Closed` | |
| `priority` 1-2 / 3-4 / 5-6 | `P3` / `P2` / `P1` | |
| solicitante | Case ↔ Contacts | vínculo por e-mail (opcional) |
| documentos anexados | Notes (com arquivo) | filhos do Case (`parent_type`/`parent_id`) |

## Traduções (i18n)

As strings de interface usam o domínio gettext **`suitecrm`** e o padrão do GLPI: `locales/<idioma>.mo` (o `.mo` precisa estar compilado).

- `locales/pt_BR.po` / `pt_BR.mo` — português (enviado com o plugin)
- `locales/suitecrm.pot` — modelo para novos idiomas

Para adicionar um idioma: copie o `.pot`, traduza e compile:

```bash
msgfmt -o locales/es_ES.mo locales/es_ES.po
```

(O arquivo deve se chamar exatamente como no GLPI: `es_ES.mo`, `en_GB.mo`, etc.)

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

Os testes cobrem: mapeamento de status/prioridade (`StatusMapper`), assinatura do webhook (`WebhookSignature`, incluindo janela de replay e corrupção de payload) e payload de anexos (`AttachmentSyncTest`).

## Estrutura

```
setup.php                 # inicialização, hooks, versão, pré-requisitos
hook.php                  # install/uninstall (schema + CronTask) e hooks de ticket/documento
front/config.form.php     # tela de configuração + teste de conexão
front/webhook.php         # endpoint assinado SuiteCRM → GLPI
src/Config.php            # formulário de configuração (com textos de ajuda)
src/ConfigRepository.php  # persistência com segredos criptografados
src/SuiteCrmClient.php    # cliente HTTP da API V8 (OAuth2, Cases, Notes)
src/SyncQueue.php         # fila de chamados + cron de processamento
src/AttachmentSync.php    # fila de anexos → Notes no Case
src/TicketPayloadBuilder.php  # montagem do payload do Case
src/StatusMapper.php      # mapas de status e prioridade
src/WebhookSignature.php  # HMAC do webhook (testável)
locales/                  # traduções (domínio: suitecrm)
tests/                    # testes unitários (PHPUnit 10/11)
```

## Roadmap — melhorias planejadas

A serem implementadas em algum momento, na ordem sugerida:

**Validação**

- [ ] Smoke test em GLPI + SuiteCRM reais (instalar, configurar, criar chamado e anexo, conferir Case/Note criados)

**Operação**

- [ ] Aba "Status da sincronização" na configuração: itens pendentes/falhos/skipped, com botão **reprocessar** (hoje só se consulta o banco direto)
- [ ] Purga automática dos itens `done` antigos (ex.: 30 dias) nas duas filas, no mesmo cron
- [ ] `plugin_suitecrm_check_config` avisando na tela de plugins quando URL/client não estiverem preenchidos

**Funcionalidades**

- [ ] Solicitante do chamado criado pelo webhook: criar/vincular o contato do SuiteCRM no GLPI e setar como *requester* (hoje os dados vão só no texto)
- [ ] Vincular todos os solicitantes como Contatos do Case (hoje apenas o primeiro)
- [ ] Documentos do GLPI sem arquivo físico (só URL) virarem Note de texto com o link

**Projeto**

- [ ] CI no GitHub Actions (lint + phpunit em PHP 8.1–8.3)
- [ ] Tag `v0.2.0` + CHANGELOG
- [ ] Novos idiomas via `locales/<lang>.po` (o `.pot` já está pronto)

Fora de escopo (decisão do projeto):

- Sincronização reversa de status (Case → ticket)
- Anexos no sentido SuiteCRM → GLPI

## Limitações conhecidas

- Sincronização GLPI → SuiteCRM é unidirecional (o Case criado não alimenta os campos do ticket de volta).
- Apenas o solicitante principal é vinculado como Contato do Case.
- Documentos do GLPI sem arquivo físico não são sincronizados.

## Licença

GPL-3.0-or-later © LibreCode Coop
