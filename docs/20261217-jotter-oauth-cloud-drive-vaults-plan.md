# Vault da organização no Dropbox, OneDrive ou Google Drive (conectores OAuth) — plano em fases

- **Data:** 2026-12-17
- **Status:** Aprovado em 2026-12-17. Decisão registrada em `docs/decisions.md`, "Cloud-drive vault stores over OAuth" (#523).
- **Pedido do dono do produto (2026-12-17):** criar conectores de integração com OAuth para que uma organização (tenant) conecte o Jotter a um serviço de armazenamento como Dropbox, Google Drive ou OneDrive, **começando pelo Dropbox**, e transformar o plano em épico e issues.
- **Base:** a decisão "Pluggable vault stores" de 2026-11-13 em `docs/decisions.md` e o código já entregue: `VaultStore`, `vault_stores`, `vault:move` (#430), o driver GitHub (#431) e o driver S3 (#432). Este plano **estende** aquela decisão com novos tipos de store. Ele não reabre D1–D10 nem G1–G5. Onde propõe algo novo, a proposta está marcada como **O1, O2…** e entra no registro da Fase 0.
- **Issues:** épico guarda-chuva #520; Dropbox + base OAuth #521 (fases 0–7: #523–#530); OneDrive #522 (#531–#533, em espera); Google Drive #534 (em espera).
- **Pesquisa anterior:** `docs/20261113-jotter-tenant-vault-channels-research.md` §4.4 já dizia que o Google Drive "não serve como espelho arquivo-a-arquivo". A pesquisa abaixo confirma isso para o Drive e mostra que Dropbox e OneDrive servem.

---

## 1. Resumo (para decidir em 2 minutos)

1. **Dá para fazer, e cabe na base que já existe.** Cada serviço vira um driver de `VaultStore`, como `github` e `s3`. A organização clica em **Conectar Dropbox**, autoriza no site do provedor e o Jotter guarda o *refresh token* cifrado em `vault_stores.credentials`.
2. **Uma base OAuth comum serve aos três.** Registro do app do operador por provedor, fluxo *authorization code* com PKCE e `state` de uso único, renovação de token com trava, status "reconectar", webhook por provedor e cursor de mudanças. É escrita uma vez, junto com o Dropbox, e o OneDrive e o Drive reaproveitam.
3. **Dropbox primeiro.** É o melhor encaixe:
   - escopo **App folder**: o Jotter só enxerga `/Apps/<nome do app>/`, nunca o resto do Dropbox do cliente;
   - **gravação condicional nativa**: o upload com `mode=update` + `rev` falha se o arquivo mudou. Por isso a gravação pode ser **síncrona, como no S3**, sem o journal do GitHub (O3);
   - **webhook** avisa em segundos que uma conta mudou, e `list_folder/continue` com cursor diz o quê.
4. **OneDrive em segundo.** Também tem pasta do app (`Files.ReadWrite.AppFolder`), *delta query* e webhooks. O custo extra é a assinatura do webhook, que **expira em menos de 30 dias** e precisa ser renovada pelo cron, e a latência do aviso: em média menos de 1 minuto, no pior caso 6 horas.
5. **Google Drive em terceiro, como vault ao vivo com escopo leve (O9, decidido pelo dono em 2026-12-17).** O escopo `drive.file` não exige a verificação restrita do Google, mas **não enxerga arquivos criados fora do Jotter**. Edições externas em notas que o Jotter criou voltam normalmente; uma nota nova criada direto no Drive só aparece quando alguém a escolhe no botão **Trazer arquivos do Drive** (Google Picker). O escopo total (`drive`) fica recusado por exigir avaliação de segurança anual.
6. **Custo para o cliente: zero** (usa o espaço do próprio plano). Para o operador: registrar um app em cada provedor e, no Dropbox, pedir o *status de produção* ao chegar a 50 contas conectadas. **Desenvolvimento: ≈ 12–17 dias** até o Dropbox em beta, contando a base OAuth; mais ≈ 8–11 dias para o OneDrive e ≈ 9–12 para o Google Drive.

---

## 2. O que já existe e é reaproveitado

| Peça (já no código) | Uso aqui |
|---|---|
| `VaultStore`, `StoreCapabilities`, `VaultStoreResolver`, `VaultStoreDrivers` | Novo driver `dropbox` (depois `onedrive`). `capabilities()`: `conditionalWrite=true`, `emptyDirs=true`, `writeBehind=false`. |
| `vault_stores` (`TenantVaultStore`, credenciais `encrypted:array`) | Um store por **conta conectada**. `settings = {account_id, account_name, root}`; `credentials = {refresh_token}`. |
| `Workspace.vault_prefix` + `VaultMover::prefixFor` | Cada workspace numa subpasta da pasta do app, como o prefixo do S3. Um Dropbox serve vários workspaces da mesma org. |
| `VaultSyncState`, `VaultRemoteFile`, `vault:pull` | Cursor do provedor e índice remoto (caminho → `rev`), já usados pelo GitHub. |
| `vault:move`, `vault:process-moves`, `vault:finalize-moves` | Mudança local ↔ Dropbox, com conferência de hash. |
| `tests/Support/VaultStoreContractTest.php` | A suíte que o driver novo precisa passar. Modelo de fake: `tests/Support/FakeGitHub.php`, `FakeS3.php`. |
| `GitHubConnectController` (state de uso único, retorno para Armazenamento) e `github_app_registrations` (app do operador cifrado, sem editar `.env`) | Molde da base OAuth (§4). |
| Conflitos D8 do GitHub (`Nome (conflito GitHub …).md`) | Mesmo modelo: `Nome (conflito Dropbox AAAA-MM-DD HHMM).md`. |

---

## 3. Comparação dos provedores (pesquisa de 2026-12-17)

| | **Dropbox** | **OneDrive / SharePoint (Microsoft Graph)** | **Google Drive** |
|---|---|---|---|
| Escopo mínimo | App folder (`/Apps/<app>`), escopos `files.content.read/write`, `files.metadata.read` | `Files.ReadWrite.AppFolder` + `offline_access` (pasta `/drive/special/approot`) | `drive.file` (não sensível): só arquivos criados pelo app ou abertos pelo Picker |
| Endereçamento | Por caminho (sem diferença de maiúsculas) | Por caminho ou ID | **Só por ID**; nomes duplicados permitidos na mesma pasta |
| Gravação condicional | Sim: `mode=update` com `rev`; `delete_v2` com `parent_rev` | `eTag` + `If-Match` (V-check O-V3) | Não confiável na v3 (precisa conferir antes de gravar) |
| Aviso de mudança externa | Webhook por app; o payload só lista as **contas** que mudaram | Assinatura por drive/pasta; expira em até 42.300 min (< 30 dias); aviso sem dados, buscar por *delta* | `changes.watch`; canal expira em no máximo 1 semana e não se renova, cria-se outro |
| Latência do aviso | Segundos (V-check D-V2) | Média < 1 min, máximo 6 h (documentação da Microsoft) | Variável; relatos de canais que param |
| Token | Acesso de curta duração + refresh (`token_access_type=offline`) | Acesso ≈ 1 h + refresh **rotativo** | Acesso 1 h + refresh |
| Exigência do provedor | **Status de produção**: com 50 contas conectadas, 2 semanas para pedir; teto de 500 em desenvolvimento | App *multi-tenant* no Entra; **publisher verification** para consentimento de usuários de outras empresas; alguns tenants exigem consentimento do admin | Verificação da marca; com escopo `drive`, verificação restrita + avaliação de segurança anual |
| Limites de chamadas | Por usuário, não publicados; `429` com `Retry-After`; `too_many_write_operations` em gravações paralelas no mesmo namespace | Throttling por app e por tenant, `429`/`503` com `Retry-After` | Cota por projeto e por usuário |
| Encaixe como vault ao vivo | **Bom** | **Bom**, com renovação de assinatura | **Parcial** com `drive.file` (arquivos novos externos só via Picker); caro com `drive` |

Nenhum dos três exige daemon: tudo roda por requisição HTTP ou `schedule:run`, como manda a §4 do spec. *Long-polling* do Dropbox (`list_folder/longpoll`) fica de fora por isso.

---

## 4. Base OAuth comum (vale para os três)

### 4.1 App do operador por provedor (O1)

- O **operador** registra um app em cada provedor uma vez (no hospedado, um app para todos os tenants; no self-hosted, o operador registra o próprio).
- As credenciais (`client_id`, `client_secret`) ficam em uma tabela `oauth_app_registrations` (`provider`, `client_id`, `client_secret` cifrado, `webhook_secret` cifrado quando o provedor usa um), gravada pela tela **Administração → Armazenamento → Apps de provedores**, como o `github_app_registrations`. O `.env` (`JOTTER_DROPBOX_APP_KEY`, `JOTTER_DROPBOX_APP_SECRET`…) continua valendo e tem prioridade.
- O Dropbox e a Microsoft **não têm** o *manifest flow* do GitHub. O guia de cada provedor lista os passos e a tela mostra a URL de retorno e a do webhook prontas para copiar.

### 4.2 Fluxo de conexão

1. Admin do tenant: **Armazenamento → Conectar Dropbox**.
2. O Jotter gera `state` (nonce de uso único, 10 min, ligado ao tenant e ao admin) e `code_verifier` PKCE S256, e redireciona para o provedor.
3. O provedor volta em `/api/oauth/{provider}/callback`. O Jotter confere o `state`, troca o código pelo token (com `client_secret` e `code_verifier`) e lê a conta (`users/get_current_account` no Dropbox).
4. **Sonda só-leitura:** lista a pasta do app. Não grava arquivo de teste. A primeira gravação real é a do `vault:move`.
5. Grava o store com `settings.account_id` e o refresh token cifrado. A tela volta para Armazenamento com "conexão ok".

O Jotter já tem um **servidor** OAuth (para clientes MCP, `docs/decisions.md` D4–D8 do épico brain). Aqui ele é **cliente**. As duas coisas não compartilham tabelas nem rotas.

### 4.3 Tokens

- Só o refresh token é guardado de forma durável. O token de acesso fica em cache cifrado até 5 min antes de expirar.
- **Renovação com trava** (`Cache::lock` por store). A Microsoft devolve um refresh token novo a cada renovação; sem trava, dois processos do cron poderiam usar o antigo e perder a conexão.
- `invalid_grant` ou token revogado → store `reauth_required`, workspace **só-leitura** com o que está no índice, aviso aos admins e botão **Reconectar** (mesmo fluxo da §4.2, mantendo o store).
- **Desconectar** chama a revogação do provedor (`auth/token/revoke` no Dropbox) e apaga o token.

### 4.4 Webhooks e cursor de mudanças (O2)

- Uma rota pública por provedor: `POST /webhooks/dropbox`, `POST /webhooks/microsoft`. Sem sessão nem CSRF; corpo até 1 MB; resposta rápida e trabalho **depois da resposta** (`afterResponse()`), como o webhook do GitHub (plano do GitHub §5.5).
- O payload só diz **quem** mudou. O conteúdo sempre vem da API, com o token do Jotter.
- Se o pull não termina no teto (20 s, 200 arquivos), o store fica `pull_pending` e o `vault:pull` do cron termina. Sem webhook (instância sem URL pública), o cron faz polling a cada 5 min.
- O cursor por workspace fica em `VaultSyncState`; o índice caminho → versão remota em `VaultRemoteFile`.

### 4.5 Segurança

- `state` de uso único e PKCE sempre, mesmo com `client_secret`.
- Os endpoints do provedor são fixos no código (não vêm de configuração do tenant), então o `EndpointGuard` contra SSRF não precisa de exceção.
- Tokens nunca vão para log, auditoria ou resposta da API. A auditoria registra "conectado", "reconectado", "desconectado", com o `account_id`.
- `jotter:doctor`: app registrado, URL de retorno com HTTPS, stores em `reauth_required`, webhook sem entregas há mais de 24 h com edições recentes.

---

## 5. Dropbox

### 5.1 Modelo

- **App folder** (O4). O Jotter vê só `/Apps/<app>/`. Cada workspace fica em `/Apps/<app>/<slug-do-workspace>/`, com a mesma estrutura de hoje (Markdown, `_resources/`, `.trash/`).
- **Um store por conta Dropbox** (O5), com vários workspaces por prefixo, como no S3. Duas orgs podem conectar a mesma conta, mas nunca o mesmo prefixo.
- **Contas de equipe (Dropbox Business):** a pasta do app fica no espaço do membro que autorizou. Conectar o espaço da equipe inteira (app *team-scoped*) fica fora da v1.

### 5.2 Gravar (síncrono, O3)

1. `write($path, $contents, $expectedVersion)` chama `files/upload` com `mode={".tag":"update","update":<rev>}` quando há versão esperada, `mode=add` sem `autorename` quando o arquivo não deve existir, e `overwrite` sem versão.
2. `rev` diferente → `path/conflict` → `StoreVersionConflict` → HTTP 409, como no S3.
3. A versão que o resto do Jotter usa (MCP `expected_sha256`, ETag do WebDAV) continua sendo o **SHA-256 do conteúdo**. O `rev` fica só dentro do driver.
4. `429` ou `too_many_write_operations` → até 3 tentativas com `Retry-After`/backoff dentro de 5 s. Depois disso, `StoreUnavailable` → 503, como no S3. O autosave do SPA já tenta de novo.
5. Anexos: `files/upload` até 150 MB numa chamada; o Jotter já limita bem abaixo disso (D5). `upload_session` fica só para o `vault:move` em lote (`finish_batch`), que evita disputa de trava no namespace.
6. **Plano B:** se o spike medir p95 de gravação acima de 1,5 s ou muitos `too_many_write_operations`, o driver passa a usar o journal write-behind do GitHub (`vault_journal` + `vault:flush`), que já existe. A troca não muda o contrato do `VaultStore`.

### 5.3 Ler e listar

- `read`: `files/download`. `stat`: `files/get_metadata` (`rev`, `size`, `content_hash`, `server_modified`).
- `list` precisa de ordem por caminho e cursor próprio (contrato do `VaultStore`). O `list_folder` do Dropbox não ordena. O driver serve `list` a partir do índice `VaultRemoteFile`, que o pull mantém, e só faz `list_folder` recursivo completo na primeira carga ou quando o cursor do Dropbox expira (`reset`).
- `content_hash` do Dropbox (SHA-256 de blocos de 4 MB) é calculável localmente. O `vault:move` usa isso para conferir cada arquivo sem baixá-lo de volta.

### 5.4 Mudanças feitas fora do Jotter

1. Webhook `POST /webhooks/dropbox`: confere `X-Dropbox-Signature` (HMAC-SHA256 do corpo com o app secret, comparação em tempo constante). O `GET` de verificação devolve o `challenge` com `Content-Type: text/plain` e `X-Content-Type-Options: nosniff`.
2. Para cada `account_id` do payload, acha os stores e roda o pull de cada workspace depois da resposta (o Dropbox espera no máximo 10 s e desliga o webhook depois de muitas falhas).
3. Pull: `files/list_folder/continue` com o cursor do workspace até `has_more=false`; para cada entrada, compara o `rev` com `VaultRemoteFile`, baixa o que mudou, reprojeta e grava revisão com ator `dropbox`.
4. **Meta:** mudança externa visível em **≤ 10 s** (p95) com webhook; ≤ 5 min sem ele.

### 5.5 Conflitos e casos de borda

| Situação | Comportamento |
|---|---|
| Jotter grava com `rev` antigo (alguém editou no Dropbox) | 409 para o editor, como hoje no S3 e no local. O SPA já mostra "Recarregar". Nada é gravado por cima. |
| Edição externa chega pelo pull enquanto a nota está aberta | A nota é atualizada; o próximo save do editor dá 409 e o fluxo de conflito do SPA cuida (PR #517). |
| O cliente do Dropbox cria `Nome (cópia em conflito de Fulano).md` | É só mais um arquivo: importado como nota, sem tratamento especial. |
| Dois caminhos que só diferem em maiúsculas | O Dropbox não deixa existir os dois. Ao mover do local para o Dropbox, o segundo vai como `nota (2).md` e o preflight do `vault:move` lista os casos antes. |
| Caminho em NFD (macOS) | Normalizado para NFC pelo `VaultPathNormalizer`. |
| Pasta do app (ou de um workspace) apagada ou movida pelo cliente | O pull vê os arquivos sumirem. **Guarda:** se o pull vê mais de 50% dos arquivos de um workspace sumirem de uma vez, ele **não** aplica, marca o store `failed` e avisa os admins. |
| Token revogado, app removido da conta | `reauth_required` (§4.3). |
| Arquivo acima do limite, atalhos `.paper`/`.web` | Ignorados e listados no doctor. Nunca apagados pelo Jotter. |

### 5.6 Ciclo de vida e LGPD

- O conteúdo está na conta Dropbox **do cliente**, que é o controlador dessa cópia, como no GitHub (plano geral §6.1).
- **Desconectar ou `tenant:delete`:** revoga o token e apaga o índice local. Os arquivos ficam no Dropbox do cliente; a tela de desconexão diz isso e oferece mover de volta para o local antes.
- **Backup:** `jotter:backup` pula workspaces no Dropbox, a não ser com `--with-remote-vaults`, como no GitHub. O Dropbox guarda versões por 30 dias ou mais, conforme o plano do cliente.
- **Política de privacidade:** o Dropbox não é suboperador do operador (a conta é do cliente). O texto em `docs/legal/` precisa dizer que o Jotter guarda o token e um índice das notas.

### 5.7 Pendências de verificação (spike, Fase 1)

| ID | O que medir | Por quê |
|---|---|---|
| D-V1 | `upload` com `mode=update` e `rev` antigo devolve `path/conflict` sem criar cópia; `delete_v2` com `parent_rev` antigo falha | Base da gravação síncrona (O3) |
| D-V2 | Tempo entre editar um arquivo no app do Dropbox e o webhook chegar | Meta ≤ 10 s |
| D-V3 | p95 de `upload` de uma nota de 10 KB a partir do servidor hospedado | Gatilho do plano B (§5.2) |
| D-V4 | `vault:move` de 1.000 arquivos com `finish_batch`: duração, `429`, `too_many_write_operations` | Dimensionar o lote |
| D-V5 | `content_hash` calculado em PHP igual ao do Dropbox, inclusive acima de 4 MB | Conferência do move |
| D-V6 | Conta de equipe (Business): App folder funciona para um membro; precisa ou não de `Dropbox-API-Path-Root` | Clientes empresariais |
| D-V7 | Cursor do `list_folder` depois de 7 dias sem uso ainda vale, ou volta `reset` | Polling de instâncias sem webhook |
| D-V8 | Requisitos atuais do status de produção (marca, política de privacidade, revisão) | Lançamento |

---

## 6. OneDrive / SharePoint (depois do Dropbox)

- **App no Microsoft Entra**, *multi-tenant* + contas pessoais, escopos `Files.ReadWrite.AppFolder offline_access User.Read`. Precisa de **publisher verification** para que usuários de outras empresas possam consentir; algumas empresas exigem consentimento do admin do Microsoft 365, e a tela de conexão avisa.
- Pasta: `/me/drive/special/approot`, criada pelo próprio OneDrive na primeira chamada. Workspaces em subpastas, como no Dropbox.
- **Gravação:** `PUT …:/content` (até 250 MB) com `If-Match: <eTag>`; `412` vira `StoreVersionConflict`. Confirmar no spike (O-V3), porque a página atual da API não lista o header.
- **Mudanças:** assinatura (`subscription`) no `approot` com `changeType=updated`; o aviso não traz dados, então o pull chama `delta` com o token salvo. A assinatura vale no máximo 42.300 min; um comando `vault:renew-subscriptions` diário renova as que vencem em menos de 3 dias. Meta realista: ≤ 1 min (p95) com webhook, porque a própria Microsoft fala em média < 1 min e máximo 6 h; o cron de 5 min continua como rede.
- **Refresh token rotativo:** a trava da §4.3 é obrigatória aqui.
- Pendências do spike: O-V1 approot em OneDrive for Business e SharePoint; O-V2 latência real do webhook; O-V3 `If-Match`; O-V4 throttling num move de 1.000 arquivos.

---

## 7. Google Drive (O9: vault ao vivo com escopo leve)

**Decisão do dono do produto (2026-12-17):** vault ao vivo com `drive.file`, aceitando o limite abaixo. As alternativas avaliadas foram (a) só destino de export/backup e (c) vault ao vivo com o escopo restrito `drive`, que exige verificação do Google e avaliação de segurança anual porque o Jotter guarda dados no servidor.

### 7.1 O limite e como contornar

Com `drive.file`, o Jotter só vê arquivos que ele mesmo criou ou que a pessoa escolheu no **Google Picker**.

| Situação | O que acontece |
|---|---|
| Nota criada ou editada no Jotter | Vai para o Drive normalmente. |
| Nota criada pelo Jotter e editada fora (navegador, Drive para desktop) | A edição volta pelo canal de mudanças. |
| Nota **nova** criada fora do Jotter (arrastada para a pasta, por exemplo) | **Não aparece sozinha.** O admin ou um editor usa **Trazer arquivos do Drive**, que abre o Picker naquela pasta; os arquivos escolhidos passam a ser vistos e importados. |
| Nota apagada ou movida fora | O canal de mudanças avisa (o arquivo já era conhecido). |

A tela de conexão e o guia dizem isso com clareza, para que ninguém espere que um arquivo novo apareça sozinho.

### 7.2 Modelo

- Pasta raiz criada pelo Jotter no Drive do admin (`Jotter/<workspace>/`), um store por conta, workspaces por prefixo (O5).
- **Mapa caminho ↔ ID** no índice `VaultRemoteFile` (o Drive endereça por ID e permite dois arquivos com o mesmo nome na mesma pasta). Nome duplicado vindo de fora é importado como `nome (2).md`.
- **Gravação:** a API v3 não oferece gravação condicional confiável. O driver confere a `version` do arquivo logo antes de gravar e devolve 409 se mudou; resta uma janela curta de corrida, coberta pela cópia de conflito D8 no pull seguinte. Por isso `capabilities()` diz `conditionalWrite=false`.
- **Mudanças:** `changes.watch` com canal de até 1 semana, recriado pelo cron diário antes de vencer (não há renovação); `changes.list` com `pageToken` salvo. Cron de 5 min como rede.
- Arquivos do Google Docs/Sheets na pasta são ignorados (não são Markdown) e listados no doctor.
- Pendências do spike: G-V1 Picker restrito à pasta do workspace; G-V2 latência do canal; G-V3 tamanho da janela de corrida na gravação; G-V4 cotas num move de 1.000 arquivos; G-V5 requisitos da verificação de marca para `drive.file`.

## 8. Fases e estimativa

| Fase | Entrega | Dias* |
|---|---|---|
| **0 — Decisão** (#523) | Registro datado em `docs/decisions.md` que estende "Pluggable vault stores" com O1–O9 | 0,5 |
| **1 — Spike Dropbox** (#524) *(paralelo à Fase 2)* | D-V1–D-V8 com uma conta e um app de teste; resultado em `docs/20261217-jotter-dropbox-vault-spike.md` | 0,5–1 |
| **2 — Base OAuth comum** (#525) | `oauth_app_registrations`, tela de apps de provedores, `OAuthProvider` (authorize, troca, renovação com trava, revogação), callback com `state` + PKCE, `reauth_required`, webhook genérico + `afterResponse`, doctor | 3–4 |
| **3 — Dropbox: conexão** (#526) | Provedor Dropbox, Conectar/Reconectar/Desconectar, sonda, `JOTTER_VAULT_DRIVERS` aceita `dropbox` | 1,5–2 |
| **4 — Dropbox: driver** (#527) | `DropboxVaultStore` síncrono com `rev`, `FakeDropbox`, suíte de contrato, anexos, `list` pelo índice | 3–4 |
| **5 — Dropbox: mudanças externas** (#528) | Webhook, pull por cursor, guarda de exclusão em massa, polling de reserva, casos da §5.5 | 2–3 |
| **6 — Dropbox: mudança e ciclo de vida** (#529) | `vault:move` local ↔ Dropbox com `content_hash`, preflight de maiúsculas, desconexão, `tenant:delete`, backup | 1,5–2 |
| **7 — Dropbox: lançamento** (#530) | `docs/guia-conectar-dropbox.md`, texto em `docs/legal/`, beta por `JOTTER_DROPBOX_BETA_TENANTS`, pedido de status de produção | 1–2 |
| **Total até o Dropbox em beta** | | **≈ 12–17** |
| OneDrive (#522: spike, conexão, driver, assinaturas, lançamento) | Reaproveita a Fase 2 | ≈ 8–11 |
| Google Drive como vault ao vivo com `drive.file` (#534) | Reaproveita a Fase 2; inclui o Picker | ≈ 9–12 |

\* Dias de desenvolvimento concentrado, com testes. Servem para comparar, não como prazo.

Regra mantida: **uma PR por fase**, cada uma mesclada antes da próxima, e `jt ci` verde em cada uma.

---

## 9. Propostas para o registro de decisão (Fase 0)

| ID | Proposta |
|---|---|
| O1 | Um app OAuth do operador por provedor, gravado cifrado em `oauth_app_registrations` pela tela de administração; `.env` tem prioridade. |
| O2 | Base OAuth e webhook genéricos, escritos junto com o Dropbox e reaproveitados pelo OneDrive. O Jotter como cliente OAuth não compartilha nada com o servidor OAuth do MCP. |
| O3 | Dropbox grava **síncrono** com `rev` (como o S3, D4), não write-behind. Plano B: o journal do GitHub, se o spike reprovar (§5.2). |
| O4 | Escopo **App folder** no Dropbox e `Files.ReadWrite.AppFolder` no OneDrive. Acesso total ao drive do cliente fica recusado na v1. |
| O5 | Um store por conta conectada, vários workspaces por prefixo (modelo do S3, não o 1 repositório = 1 workspace do GitHub). |
| O6 | Ordem: base OAuth + Dropbox → OneDrive → Google Drive. |
| O7 | Dropbox: mudança externa visível em ≤ 10 s (p95) com webhook. OneDrive: ≤ 1 min, por causa da latência que a Microsoft documenta. |
| O8 | Desconectar e `tenant:delete` revogam o token e deixam os arquivos na conta do cliente; a tela oferece mover para o local antes. |
| O9 | **Decidido (dono, 2026-12-17):** Google Drive como vault ao vivo com `drive.file`; arquivos novos criados fora do Jotter entram pelo Google Picker (§7). Escopo `drive` recusado. |

## 10. Riscos

- **Aprovação dos provedores.** O Dropbox congela novas conexões se o status de produção não sair em 2 semanas depois de 50 contas; a Microsoft bloqueia consentimento sem publisher verification. Os dois pedidos entram na Fase 7 / no lançamento do OneDrive, antes de abrir o beta.
- **Latência no hospedado.** Uma gravação síncrona depende do Dropbox responder rápido. O plano B (journal) já existe no código.
- **Exclusão em massa por engano** (pasta do app apagada pelo cliente). Coberta pela guarda de 50% da §5.5.
- **Limites não publicados** do Dropbox. Coberto por `Retry-After`, backoff e medição no spike (D-V4).

## Fontes

- Dropbox OAuth (tokens de curta duração, `token_access_type=offline`, PKCE, App folder): <https://docs.dropboxapi.com/dropbox-api/docs/oauth>
- Dropbox webhooks (verificação, `X-Dropbox-Signature`, 10 s, `list_folder/continue`): <https://docs.dropboxapi.com/dropbox-api/docs/webhooks>
- Dropbox status de produção (50 contas, 2 semanas, teto de 500), respostas de moderadores: <https://community.dropbox.com/en/discussion/846671/does-a-dropbox-app-have-a-limit-on-development-users>
- Dropbox limites por usuário e `Retry-After`: <https://www.dropboxforum.com/discussions/101000014/ratelimit/684084>
- Microsoft Graph, pasta do app: <https://learn.microsoft.com/en-us/onedrive/developer/rest-api/concepts/special-folders-appfolder?view=odsp-graph-online>
- Microsoft Graph, assinaturas (42.300 min para `driveItem`, latência média < 1 min e máxima 6 h): <https://learn.microsoft.com/en-us/graph/api/resources/subscription?view=graph-rest-1.0>
- Microsoft Graph, upload simples (até 250 MB): <https://learn.microsoft.com/en-us/graph/api/driveitem-put-content?view=graph-rest-1.0>
- Google Drive, escopos (`drive.file` não sensível, `drive` restrito, avaliação de segurança): <https://developers.google.com/workspace/drive/api/guides/api-specific-auth>
- Google Drive, avisos (`changes` até 1 semana, sem renovação): <https://developers.google.com/workspace/drive/api/guides/push>
