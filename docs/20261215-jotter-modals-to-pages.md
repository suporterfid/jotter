# Jotter: auditoria de modais e plano de refatoração para páginas cheias

- **Data:** 2026-12-15
- **App auditado:** https://brain.alexconnect.io (versão `0.0.0-c768622`)
- **Código auditado:** `suporterfid/jotter`, `main` em `f851d60`. A árvore é idêntica à do commit em produção (`git diff` vazio).
- **Stack do front:** Vue 3.5, TypeScript, Vite, vue-i18n. O `vue-router` 4 está no `package.json`, mas não é usado.

> **Verificado contra o código em 2026-12-15** (seção 11). As referências de linha batem com `main` em `f851d60`. A seção 11 lista as correções e os riscos a mais encontrados, e a seção 12 traz as decisões que o dono precisa tomar antes do PR 1. Os componentes ficam em `frontend/src/components/`, os testes unitários em `frontend/src/` e os e2e em `frontend/e2e/`.

## 1. Prompt para o Claude Code

Este arquivo já está no repositório. Cole:

```text
Leia AGENTS.md, CLAUDE.md e docs/20261215-jotter-modals-to-pages.md (inclusive as seções 11 e 12).
Execute somente o PR 0 descrito na seção 6. Antes de editar, confirme que as linhas
citadas ainda batem com o código e me diga o que mudou.
Siga as regras do repositório: rode tudo via scripts/jt.sh, código e comentários em
inglês, textos de interface em pt-BR e en. Atualize os testes afetados, CHANGELOG.md,
STATUS.md e BACKLOG.md.
Pare ao terminar o PR 0 e mostre os critérios de aceite, um a um, com o resultado.
```

Repita trocando o número do PR. Um PR por sessão.

## 2. Resumo

O Jotter tem **10 modais**. A recomendação é converter **7 em páginas** e manter **3 como diálogos**, corrigidos. O login já ocupa a tela inteira, apesar do nome `LoginModal`.

| # | Modal | Componente | Decisão | Destino | PR |
|---|---|---|---|---|---|
| 1 | Administração (6 abas) | `AdminPanel.vue` | Página | `/admin/:section` | 3 |
| 2 | Histórico de versões | `HistoryPanel.vue` | Página | `/workspaces/:workspaceId/notes/:noteId/history` | 4 |
| 3 | Seu perfil, 2FA e dados (LGPD) | `ProfileModal.vue` | Página | `/settings/profile` e `/settings/security` | 2 |
| 4 | Alterar senha | `ChangePasswordModal.vue` | Página | `/settings/security` | 2 |
| 5 | Apps conectados | `ConnectedAppsModal.vue` | Página | `/settings/connected-apps` | 2 |
| 6 | Preferências de notificações | `NotificationPreferences.vue` | Página | `/settings/notifications` | 2 |
| 7 | Importar workspace | `Sidebar.vue:421` | Página | `/workspaces/:workspaceId/import` | 4 |
| 8 | Criar nova nota | `Sidebar.vue:387` | Diálogo | `BaseDialog` | 5 |
| 9 | Imagem de capa | `CoverImageModal.vue` | Diálogo | `BaseDialog` | 5 |
| 10 | Paleta de comandos (Ctrl/Cmd+K) | `CommandPalette.vue` | Diálogo | ajustes de acessibilidade | 5 |

**Por que manter três:** são ações curtas, de um ou dois campos, feitas sem sair da nota. Uma página acrescentaria navegação sem ganho. Se a regra for "zero modais", 8 e 9 podem virar formulários na própria tela. A paleta deve continuar como está.

## 3. Problemas que precisam sair primeiro

Encontrados durante a auditoria. Os itens A e B são defeitos atuais e afetam diretamente a migração.

### A. Quatro botões do rodapé estão inacessíveis ao mouse no desktop

**Apps conectados, Editar perfil, Alterar senha e Sair** transbordam a barra lateral de 280 px e ficam cobertos por `main.main-content`.

- **Posição:** a barra termina em x=280. Os botões ocupam de x=277 a x=457.
- **Onde ocorre:** em todas as larguras de desktop testadas (769, 1024, 1280, 1440 e 1920 px) em pt-BR, e a 1280 px também em en. Confirmado em produção.
- **No celular (375 px):** Alterar senha e Sair ficam fora da tela.
- **Efeito colateral:** nome e e-mail do usuário ficam com largura 0.
- **Origem:** `.sidebar-footer` e `.sidebar-footer-actions` em `Sidebar.vue`, sem quebra de linha.
- **Consequência:** três dos modais desta lista hoje só abrem por teclado no desktop. O perfil também abre pelo aviso de 2FA, quando ele aparece.

### B. Edições do último segundo se perdem ao sair do editor

O autosave espera 1 s (`AUTOSAVE_DEBOUNCE_MS`). Ao desmontar o editor ou trocar de nota, o timer é cancelado sem salvar.

- **Testado:** digitar e abrir Anexos em menos de 1 s gera nenhum `PUT`. Trocar de nota também. Ficando no editor, o `PUT` sai normalmente.
- **Origem:** `NoteEditor.vue:1738` (`onUnmounted`) e `NoteEditor.vue:1226` (`watch` de `props.note`).
- **Relação com a migração:** abrir uma página troca a tela do editor, então o problema ficaria mais frequente.

### C. Preferências de notificações está sem estilo

`NotificationPreferences.vue` usa `.modal-overlay` e `.modal-card`, mas essas classes só existem como `scoped` em outros componentes.

- **Resultado:** o painel entra no fluxo da página, sem fundo, e empurra o editor para a direita. Confirmado em produção.
- **No celular:** abre atrás da barra lateral.
- **Impacto extra:** é o destino do link dos e-mails de notificação (`/?notification-preferences=1`).

O PR 2 resolve ao converter em página.

### D. Clicar fora do modal descarta dados

| Situação testada | Resultado |
|---|---|
| Códigos de recuperação do 2FA visíveis, clique fora | Modal fecha e os códigos não voltam. Só gerando outros |
| Formulário de armazenamento preenchido, clique fora | Rascunho apagado |
| Salvar o nome no perfil | O modal inteiro fecha em 1,5 s, mesmo com o 2FA em andamento |

## 4. Auditoria por modal

Medidas no build local do mesmo código, com dados fictícios. "Altura do conteúdo" varia com a quantidade de dados.

### Dimensões

| Modal | Largura a 1280 px | Conteúdo a 1280×800 | Conteúdo a 375×667 | Rolagem interna no celular |
|---|---|---|---|---|
| Admin: Workspaces | 600 | 558 | 750 | Sim |
| Admin: Membros | 600 | 426 | 510 | Não |
| Admin: Usuários | 600 | 501 | 585 | Não |
| Admin: Tokens MCP | 600 | 940 | 1220 | Sim |
| Admin: Apps conectados | 600 | 550 | 650 | Sim |
| Admin: Armazenamento | 600 | **1691** | **2298** (3,4 telas) | Sim |
| Histórico | 760 | 558 (3 áreas roláveis) | 558 (3 áreas roláveis) | Sim |
| Perfil | 360 | 594 | 610 | Sim |
| Alterar senha | 360 | 269 | 269 | Não |
| Apps conectados | 520 | 471 | 577 | Não |
| Notificações | 520 | 527 | 547 | Não |
| Nova nota | 360 | 289 | 289 | Não |
| Importar | 360 | 347 | 385 | Não |
| Capa | 360 | 241 | 241 | Não |
| Paleta | 640 | 468 | 468 | Sim |

Com um token MCP recém-emitido na tela, a aba Tokens MCP passa de 940 para 1571 px de conteúdo a 1280 px.

### Acessibilidade

| Modal | `role="dialog"` | Esc fecha | Foco entra ao abrir | Campos sem rótulo |
|---|---|---|---|---|
| Administração | Não | Não | Não | 4 em Workspaces, 3 em Membros, Usuários e Tokens MCP, 2 em Armazenamento |
| Histórico | Sim | Não | Não | 0 |
| Perfil | Sim | Não | Não | 0 |
| Alterar senha | Não | Não | Não | 3 de 3 (só placeholder) |
| Apps conectados | Sim | Não | Não | Sem campos |
| Notificações | Sim, sem nome | Não | Não | 7 de 7 |
| Nova nota | Não | Não | Não | 1 de 2 |
| Importar | Não | Não | Não | Campo de arquivo sem rótulo |
| Capa | Não | Não | Não | Campo de arquivo sem rótulo |
| Paleta | Não | **Sim** | **Sim** | 1 |

Nenhum dos 10 prende o foco no modal nem o devolve ao botão de origem. Quase todos os botões têm menos de 44 px de altura ou largura.

### Observações específicas

**Administração**
- A faixa de abas rola na horizontal e esconde a aba ativa. Em produção, com Armazenamento aberto, a aba não aparecia na faixa.
- Redefinir senha usa `window.prompt()` (`AdminPanel.vue:712`), que mostra a nova senha em texto aberto.
- O botão de fechar (`×`) não tem `aria-label`.

**Histórico**
- A pré-visualização é quase ilegível até no desktop: sobra uma coluna de **44 px** para o texto a 1280 px e de 26 px a 375 px. A lista (240 px fixos) e a comparação ficam com o resto.
- O botão Restaurar é cortado pela lista.
- "Comparar de" abre vazio e o botão Comparar fica desativado até escolher uma revisão. `compareFromValue` é calculado antes de as revisões carregarem (`HistoryPanel.vue`, `const compareFromValue`).
- As revisões são `<li @click>`, sem acesso por teclado.

**Nova nota e Importar**
- Ficam dentro de `<aside class="sidebar">`. Até 768 px a barra usa `transform`, que prende o `position: fixed` dentro dela. O modal e o fundo escuro cobrem só os ~320 px da barra.

**Alterar senha**
- `.modal-card` tem `width: 360px` sem limite. A 375 px restam cerca de 7 px de cada lado. Abaixo de 360 px o cartão passa da tela.

**CSS duplicado**
- `.modal-overlay` está definida em 6 componentes, além de `.admin-modal-overlay`. Os `z-index` são literais (100, 1000, 9999) e o token `--layer-modal` não é usado.

## 5. Arquitetura proposta

### Rotas

```ts
// frontend/src/router/index.ts
const routes = [
  { path: '/', name: 'workspace', component: EmptyRoute },
  {
    path: '/settings', component: () => import('../pages/settings/SettingsPage.vue'), meta: { page: true },
    children: [
      { path: '', redirect: { name: 'settings-notifications' } },
      { path: 'profile', name: 'settings-profile', meta: { localAuth: true }, component: … },
      { path: 'security', name: 'settings-security', meta: { localAuth: true }, component: … },
      { path: 'connected-apps', name: 'settings-connected-apps', component: … },
      { path: 'notifications', name: 'settings-notifications', component: … },
    ],
  },
  {
    path: '/admin', component: () => import('../pages/admin/AdminPage.vue'), meta: { page: true, admin: true },
    children: [ /* workspaces (padrão), members, users, mcp-tokens, connected-apps, storage */ ],
  },
  { path: '/workspaces/:workspaceId(\\d+)/notes/:noteId(\\d+)/history', name: 'note-history', meta: { page: true }, component: … },
  { path: '/workspaces/:workspaceId(\\d+)/import', name: 'workspace-import', meta: { page: true }, component: … },
  { path: '/:pathMatch(.*)*', redirect: '/' },
]
```

`EmptyRoute` é um componente que não renderiza nada. Perfil e Segurança só existem com `authProvider === 'local'`, como hoje. O servidor continua sendo quem autoriza de fato a Administração.

### Servidor

`routes/web.php` só entrega a SPA em `/`. Recarregar `/admin/storage` daria 404. Acrescente uma lista fechada de prefixos, sem curinga global, para não encobrir `/share`, `/oauth` nem erros reais:

```php
Route::get('/{page}', SpaShellController::class)
    ->where('page', '(admin|settings|workspaces)(/.*)?');
```

O `.htaccess` e o service worker já funcionam com isso e não precisam mudar.

**Alternativa:** `createWebHashHistory()` (`/#/admin/storage`) dispensa a mudança no PHP, mas gera URLs piores. Recomendo a primeira opção.

### Links existentes que devem continuar funcionando

| URL atual | Usada por | Novo comportamento |
|---|---|---|
| `/?workspace=<id>&note=<id>` | `BrainTools.php` (MCP) | Sem mudança |
| `/?notification-preferences=1[&unsubscribe=<tipo>]` | E-mails | Redireciona para `/settings/notifications`, mantendo `unsubscribe` |
| `/?storage=github&tenant=…&installation=…` | `GitHubConnectController.php` | Redireciona para `/admin/storage`, mantendo a query |
| `/?storage=github-app&result=…[&detail=…]` | `GitHubConnectController.php` | Idem |
| `/?login=1&return_to=…` | OAuth | Sem mudança |

Faça os redirecionamentos em um `beforeEach` no front, para não alterar links já enviados.

### Editor preservado ao abrir uma página

Em `App.vue`, as telas são uma cadeia `v-if / v-else-if`. Abrir outra desmonta o editor.

1. Envolva a cadeia atual em um contêiner com `v-show="!route.meta.page"` e coloque `<RouterView>` ao lado, dentro de `main.main-content`.
2. As 7 gavetas do editor são teleportadas para `#app-right-drawer-primary` e `-secondary`, fora do `main`. **O `v-show` não as esconde.** Oculte esses contêineres enquanto houver página aberta.
3. Ignore o atalho Ctrl/Cmd+Alt+S (dividir tela) em rotas de página.

### Layout compartilhado

Crie `components/PageLayout.vue` com título, botão Voltar, navegação de seções e área de conteúdo.

| Largura | Navegação de seções | Conteúdo |
|---|---|---|
| ≥ 1024 px | Coluna de 220 px à esquerda | Até 960 px. Formulários até 640 px |
| 769 a 1023 px | Links no topo, com quebra de linha | Uma coluna |
| ≤ 768 px | `<select>` nativo com a seção atual | Uma coluna, botões em largura total |

Regras do layout:
- `body` tem `overflow: hidden`. A página precisa de rolagem própria: `flex: 1; min-height: 0; overflow-y: auto`. Uma única rolagem por página.
- Até 768 px há um botão de menu fixo de 44 px no canto superior esquerdo. Reserve espaço no cabeçalho.
- Alvos de toque de no mínimo 44 px e campos com fonte de no mínimo 16 px no celular, para o iOS não dar zoom.
- Todo campo com `<label>` visível.
- Só tokens de `styles/tokens.css`, com os nomes canônicos e não os aliases antigos.
- Ao navegar: focar o `h1`, atualizar `document.title` e fechar a barra lateral no celular.

### Proteção contra perda de dados

Use `onBeforeRouteLeave` e `beforeunload` quando houver:
- formulário alterado e não salvo;
- códigos de recuperação do 2FA na tela;
- token MCP recém-emitido na tela. Hoje ele sobrevive a fechar o modal porque `AdminPanel` fica montado. Como página, ele se perderia ao sair.

## 6. Plano por PR

Siga a ordem. Cada PR entrega algo utilizável e pode ir para produção sozinho.

### PR 0: corrigir o que já está quebrado

- [ ] Rodapé da `Sidebar`: trocar os quatro ícones por um menu do usuário (nome, e-mail, Perfil, Alterar senha, Apps conectados, Notificações, Sair). Tema e idioma continuam visíveis.
- [ ] `NoteEditor`: salvar alterações pendentes ao desmontar e ao trocar de nota, incluindo o título (`titleSaveTimer`).

Cuidados no salvamento:
- Use `onBeforeUnmount`. Em `onUnmounted` o `emit` do Vue não dispara mais.
- No `watch` de `props.note`, `props.note.id` **já é o da nota nova**. Salve com o id anterior, guardado em `currentNoteId`, antes de sobrescrever `editableContent`.
- **Não** salve quando a intenção é descartar: recarregar após conflito (`resolveNoteConflictReload`), restaurar revisão ou excluir a nota. No caso do conflito, o hash base já foi apagado e o salvamento sobrescreveria a versão do servidor.

**Aceite:**
- Todos os itens do menu são clicáveis com o mouse a 1280, 1024, 768 e 375 px, em pt-BR e en.
- Digitar e, em menos de 1 s, abrir Anexos ou trocar de nota gera um `PUT` com o id correto.
- Recarregar após conflito não gera `PUT`.

### PR 1: roteador e layout

- [ ] `router/index.ts`, registro em `main.ts`, `PageLayout.vue`.
- [ ] Rotas no `web.php` e teste PHPUnit: `/admin/storage`, `/settings/profile` e `/workspaces/1/import` respondem 200, e `/rota-inexistente` responde 404.
- [ ] `v-show` no editor, gavetas ocultas, foco e título.
- [ ] Redirecionamentos dos links antigos.
- [ ] Trocar `window.history.replaceState(null, …)` por `router.replace` em `VaultStoresPanel.vue:282` e `GitHubAppPanel.vue:79`. Passar `null` apaga o estado que o vue-router guarda. Revisar também `clearNoteDeepLink` em `App.vue:738`.
- [ ] Fazer as ações da barra lateral e da paleta voltarem para `/` antes de agir: selecionar nota, buscar, nota diária, notificações, grafo e as 8 funções `handleToggle*` de tela.
- [ ] Helper de teste com roteador, para `App.spec.ts`.

**Aceite:** com uma página aberta, clicar em uma nota da barra lateral mostra a nota. Voltar e avançar do navegador funcionam. O texto digitado no editor continua lá ao voltar.

### PR 2: Configurações (4 modais)

- [ ] `/settings/profile`: nome e "Seus dados" (`MyDataPanel`).
- [ ] `/settings/security`: alterar senha e 2FA (`TwoFactorPanel`).
- [ ] `/settings/connected-apps` e `/settings/notifications`.
- [ ] Remover o fechamento automático de 1,5 s. Mostrar a confirmação na página.
- [ ] `autocomplete="current-password"` e `new-password` nos campos de senha.
- [ ] `TwoFactorBanner` aponta para `/settings/security`.
- [ ] Trocar o `watch(isOpen)` de `NotificationPreferences` por carga em `onMounted`, mantendo a confirmação do `unsubscribe`.

**Aceite:** o link do e-mail abre a página certa, inclusive após login. Sair com códigos de recuperação na tela pede confirmação. Nenhuma rolagem horizontal a 320 px.

### PR 3: Administração

- [ ] Dividir `AdminPanel.vue` (891 linhas) em uma página por seção. Cada uma carrega só os próprios dados, em vez do `watch(isOpen)` que busca tudo.
- [ ] Manter `VaultStoresPanel`, `GitHubAppPanel` e `McpClientSnippets` como componentes.
- [ ] Atualizar a lista de workspaces do seletor após criar, editar ou arquivar. Hoje isso acontece em `handleCloseAdminPanel` (`App.vue:826`), que deixará de existir.
- [ ] Usuários, membros e tokens: tabela a partir de 769 px, cartões abaixo disso.
- [ ] Armazenamento: lista, "Adicionar" e "Mover workspace" como blocos separados, com os formulários recolhidos por padrão.
- [ ] Trocar o `window.prompt()` de senha por um formulário na linha do usuário, com campo `type="password"`.
- [ ] Manter o indicador de pendências em Usuários e ocultar Armazenamento quando `storageConfig.enabled` for falso.

**Aceite:** recarregar `/admin/storage` mantém a seção. O retorno do GitHub abre Armazenamento com a instalação selecionada. Usuário sem permissão que acessa `/admin` volta para `/`. O polling de mudança de vault para ao sair da página.

### PR 4: Histórico e Importar

Histórico:
- [ ] Mover a lógica de `NoteEditor.vue:1632-1695` para a página.
- [ ] A partir de 1024 px: lista à esquerda e, à direita, uma área única com alternância entre **Conteúdo** e **Comparar**. Nunca três colunas.
- [ ] Abaixo de 1024 px: a lista abre o detalhe, com botão para voltar à lista.
- [ ] Revisões como `<button>` e "Comparar de" preenchido assim que a lista carregar.
- [ ] Salvar edições pendentes **antes** de abrir o histórico, para "Conteúdo atual" ser o real.
- [ ] Após restaurar, voltar à nota e forçar a recarga do editor (`editorReloadNonce` em `App.vue`). O editor continua montado e ignora recargas com o mesmo id.

Importar:
- [ ] Página com arquivo, origem e opção de sobrescrever, com aviso claro sobre o que será substituído.
- [ ] Estados de envio, erro e resultado na própria página. Hoje o modal fecha ao enviar.

**Aceite:** a pré-visualização tem pelo menos 480 px úteis a 1280 px e a largura toda a 375 px. Todo o fluxo funciona por teclado.

### PR 5: diálogos restantes e limpeza

- [ ] `BaseDialog.vue` sobre `<dialog>` nativo com `showModal()`: Esc, foco preso, foco devolvido, nome acessível. Fica acima da barra lateral sem depender de `transform` ou `z-index`.
- [ ] Migrar Nova nota e Imagem de capa. Mostrar erro quando o envio da capa falhar. Hoje só vai para o console.
- [ ] Paleta: `role="dialog"`, rótulo no campo e correção dos 24 px de transbordo horizontal a 375 px.
- [ ] `ConfirmDialog` no lugar das 17 chamadas `confirm()` da seção 8.
- [ ] Remover os componentes `*Modal.vue` convertidos, as classes `.modal-*` duplicadas e as chaves de i18n órfãs. Renomear `LoginModal` para `LoginScreen` é opcional.

**Aceite:** nenhuma ocorrência de `.modal-overlay`, `window.confirm`, `window.prompt`, nem de `confirm(` e `prompt(` nativos nos `.vue`. Atenção: `TwoFactorPanel.vue` tem uma função própria chamada `confirm()`, que é legítima.

## 7. Testes afetados

| Arquivo | O que muda |
|---|---|
| `src/AdminPanel.spec.ts:44` | Testa fechar clicando fora |
| `src/ChangePasswordModal.spec.ts:24` | Idem |
| `src/HistoryPanel.spec.ts:76` | Idem |
| `src/CoverImageModal.spec.ts:64` | Idem (vira Esc no `BaseDialog`) |
| `src/ProfileModal.spec.ts`, `ConnectedAppsModal.spec.ts`, `NotificationPreferences.spec.ts` | Montagem como página |
| `src/Sidebar.spec.ts`, `App.spec.ts`, `NoteEditor.spec.ts` | Eventos viram navegação |
| `src/a11y.spec.ts` | Incluir as páginas novas. Hoje só `HistoryPanel`, `LoginModal`, `CommandPalette` e `Sidebar` são cobertos entre os itens desta auditoria |
| `e2e/admin-panel.spec.ts`, `e2e/admin-workspace-edit-and-property-autocomplete.spec.ts` | Navegação para `/admin` |
| `e2e/oauth-consent.spec.ts` | Abre a Administração |
| `e2e/password-management.spec.ts` | Alterar senha e redefinição por `prompt`. Verifique se passa hoje: o clique em `change-password-btn` foi bloqueado na minha simulação com uma nota aberta (problema A) |

Mantenha os `data-testid` existentes sempre que o elemento continuar existindo. Isso reduz bastante a reescrita.

Adicione um teste e2e que percorra todas as páginas a 375, 768 e 1280 px e verifique:
1. `document.documentElement.scrollWidth <= innerWidth`;
2. nenhum botão visível coberto por outro elemento (`elementFromPoint`). Esse teste teria pego o problema A.

## 8. Diálogos nativos do navegador

17 `confirm()` e 1 `prompt()`:

| Arquivo | Linhas | Ação |
|---|---|---|
| `AdminPanel.vue` | 491, 508, 573, 589, 659 | Revogar app, revogar token, rejeitar cadastro, excluir usuário, arquivar workspace |
| `AdminPanel.vue` | 712 | **`prompt()`** de nova senha |
| `VaultStoresPanel.vue` | 441, 477, 495 | Remover armazenamento, mover workspace, desfazer mudança |
| `App.vue` | 1258, 1542, 1648 | Excluir quadro, anexo e nota |
| `GitHubAppPanel.vue` | 127 | Esquecer o GitHub App |
| `ConnectedAppsModal.vue` | 74 | Revogar app |
| `NotificationPreferences.vue` | 95 | Cancelar e-mails |
| `NoteEditor.vue` | 1683 | Restaurar versão |
| `NoteSharePanel.vue` | 80 | Revogar link público |
| `TrashPanel.vue` | 77 | Excluir definitivamente |

## 9. Fora do escopo

**Não converter:**
- As 7 gavetas do editor: comentários, checklist, atividade, revisão, acesso, esboço e grafo local. Elas existem para uso junto com a nota, conforme a issue #262 registrada no `STATUS.md`.
- Menus e popovers: notificações, Mais ações, menu `/`, prévia de wikilink.

**Próximo passo possível, em outra issue:** dez telas já ocupam a área principal, mas não têm URL: grafo, anexos, auditoria, métricas, lixeira, links quebrados, tabela, quadro, calendário e busca. Com o roteador pronto, podem ganhar rotas e eliminar os blocos repetidos de `is*Active = false` em `App.vue`.

## 10. Como a auditoria foi feita

- **Produção:** conferidos visualmente Administração (Armazenamento), Notificações, Nova nota, Histórico e os botões inacessíveis do rodapé. Nada foi salvo, criado ou excluído.
- **Build local do mesmo código, com API simulada e dados fictícios:** os 10 modais a 1280×800, 768×1024 e 375×667, no Chrome. Dali vêm as medidas e os testes de perda de dados.
- **Não testado:** Safari, Firefox, aparelhos físicos, leitores de tela e login via SSO. A suíte do repositório não foi executada.
- **Registro sugerido:** uma entrada datada em `docs/decisions.md` para a adoção do roteador, porque muda como a SPA é servida.

## 11. Verificação contra o código (2026-12-15)

Conferido em `main` em `f851d60`, que é o mesmo commit auditado. Nenhum código foi alterado nesta verificação e a suíte não foi executada.

### Confirmado sem ressalvas

- `vue-router` 4.6 está no `package.json` e não é importado em nenhum lugar de `frontend/src`.
- **A.** O rodapé (`Sidebar.vue:454-515`) põe o crachá do usuário e mais 7 controles (tema, idioma, notificações, apps conectados, perfil, senha, sair) numa linha `display: flex` sem `flex-wrap`, dentro de uma barra de 280 px (`Sidebar.vue:884`). A medição em pixels não foi refeita.
- **B.** `AUTOSAVE_DEBOUNCE_MS = 1000` (`NoteEditor.vue:971`). O `watch` de `props.note` (`:1226`) e o `onUnmounted` (`:1738`) só limpam `autosaveTimer` e `titleSaveTimer`, sem salvar. `handleSave` (`:1718`) faz `emit('update-note', props.note.id, …)`.
- **C.** `NotificationPreferences.vue` usa `.modal-overlay` e `.modal-card`, e o `<style scoped>` dele não define nenhuma das duas.
- **D.** O perfil fecha sozinho após 1,5 s (`ProfileModal.vue:74`). `ChangePasswordModal.vue:66` faz o mesmo (`AUTO_CLOSE_DELAY_MS = 1500`), o que o relatório não cita. O PR 2 deve remover os dois.
- Seção 8: as 17 chamadas `confirm()` e o `prompt()` de `AdminPanel.vue:712` estão nas linhas citadas.
- `.modal-overlay` está definida em 6 componentes (`ProfileModal`, `ChangePasswordModal`, `ConnectedAppsModal`, `CoverImageModal`, `Sidebar`, `HistoryPanel`), além de `.admin-modal-overlay` (`AdminPanel.vue:762`). `--layer-modal: 50` existe em `styles/tokens.css:73` e não é usado.
- `routes/web.php:38` só entrega a SPA em `/`. `SpaShellController` também retoma o retorno do OAuth, então a rota nova deve usar o mesmo controller.
- O service worker (`public/service-worker.js:33`) trata toda navegação como network-first, então rotas novas funcionam sem mudança nele.
- Os alvos `#app-right-drawer-primary` e `-secondary` ficam em `resources/views/app.blade.php:66-67` (e `frontend/index.html`), fora do `#app`. As 7 gavetas em `NoteEditor.vue` usam `<Teleport :to="drawerTarget">`.
- Links antigos: `NotificationEmail.php:45`, `GitHubConnectController.php:123` e `:320`, `OAuthAuthorizeController.php:84`.
- `compareFromValue` é um `ref` inicializado uma vez (`HistoryPanel.vue:123`), por isso abre vazio.
- Os testes da seção 7 existem nas linhas citadas.

### Correções ao relatório

1. **`clearNoteDeepLink` já está certo.** `App.vue:738` passa `window.history.state`, não `null`. Só `VaultStoresPanel.vue:282` e `GitHubAppPanel.vue:79` apagam o estado. No PR 1, basta trocar esses dois por `router.replace` e deixar `clearNoteDeepLink` usar `router.replace` por coerência.
2. **`resolveNoteConflictReload` fica em `App.vue:1620`, não no editor.** Ele apaga o hash base e incrementa `editorReloadNonce`, que está na `:key` dos três `EditorPane` (`App.vue:246`, `:263`, `:281`). Isso **desmonta e remonta o editor**. Ou seja, o salvamento em `onBeforeUnmount` do PR 0 dispararia exatamente no caso do conflito, e sem hash base, sobrescrevendo a versão do servidor. Ver o risco R1 abaixo.

### Riscos a mais para o PR 0

- **R1. Conflito.** O `App` precisa avisar o editor antes do `editorReloadNonce++` que as alterações pendentes devem ser descartadas. Sugestão: o `App` passa uma prop `discardPendingOnUnmount` (ou mantém um conjunto de ids descartados) e o `onBeforeUnmount` do editor consulta isso. Teste obrigatório: com conflito aberto e uma edição pendente, "Recarregar" não gera `PUT`.
- **R2. Restaurar revisão no PR 4.** O relatório propõe forçar a recarga com `editorReloadNonce`. Pelo mesmo motivo de R1, isso remontaria o editor e salvaria por cima da revisão restaurada. Use a mesma prop de descarte, ou mantenha o caminho atual de `currentNoteId = null` + `select-note` (`NoteEditor.vue:1691`).
- **R3. Dividir a tela.** Ligar ou desligar a tela dividida troca o ramo `v-if`/`v-else` de `App.vue:234-281` e remonta o editor principal. Nesse caso o salvamento ao desmontar **é** o desejado. Vale um teste.
- **R4. Título.** `titleSaveTimer` também é cancelado no `watch` (`:1240`) e no `onUnmounted` (`:1741`). O salvamento do título no desmonte usa o id anterior, como o conteúdo.

## 12. Decisões do dono (M1 a M3)

`docs/decisions.md` exige um registro datado antes de planejar uma mudança transversal. Adotar o roteador muda como a SPA é servida, então entra lá. O PR 0 não depende disso e pode começar já.

| # | Decisão | Recomendado | Alternativa |
|---|---|---|---|
| M1 | Formato das URLs | `createWebHistory()` com lista fechada de prefixos em `web.php` (`admin`, `settings`, `workspaces`) | `createWebHashHistory()` (`/#/admin`), sem mudar o PHP |
| M2 | O que vira página | 7 páginas, 3 diálogos (Nova nota, Capa, Paleta) | Zero modais: Nova nota e Capa viram formulários na tela |
| M3 | Acompanhamento | Um épico no GitHub com uma issue por PR (0 a 5) | Só o `BACKLOG.md` |

**Decidido em 2026-12-15:** o dono aprovou as três recomendações. Registro em `docs/decisions.md` ("Routed pages for settings, administration, history and import"). Épico #478, com as issues #479 (PR 0), #480 (PR 1), #481 (PR 2), #482 (PR 3), #483 (PR 4) e #484 (PR 5).
