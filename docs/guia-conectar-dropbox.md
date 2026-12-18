# Conectar o Dropbox: guardar um workspace na conta Dropbox da organização

Este guia tem duas partes. A primeira é para quem **opera a instância** do Jotter e registra o app no Dropbox uma vez. A segunda é para quem **administra uma organização** e conecta a conta Dropbox dela.

> **Atenção: quem tem acesso à conta Dropbox vê o workspace inteiro.**
> O Jotter controla quem vê cada nota **dentro** do Jotter: papéis, pastas restritas e notas privadas. No Dropbox essas regras não existem. Toda pessoa ou aplicativo com acesso à pasta `Apps/<nome do app>` dessa conta lê **todas** as notas e anexos, inclusive os de pastas restritas. Não compartilhe essa pasta com quem não pode ver tudo.

## O que muda

- As notas continuam sendo arquivos Markdown, com as mesmas pastas e os mesmos `[[links]]`. Ficam em `Apps/<nome do app>/<workspace>-<id>/caminho/da/nota.md`, no Dropbox da conta conectada. Dá para abrir a pasta no Obsidian pelo app do Dropbox no computador.
- **O Jotter só enxerga a pasta do app** (escopo *App folder*). Ele nunca lê nem grava no resto do Dropbox da organização.
- **Salvar é imediato.** O Jotter grava no Dropbox na hora, sem fila.
- **Edições feitas direto no Dropbox não se perdem.** O Jotter só grava por cima de uma nota se ela não mudou desde que foi lida. Se mudou, quem está editando recebe o aviso de conflito do editor e clica em **Recarregar**.
- **Mudanças feitas no Dropbox aparecem no Jotter em segundos**, pelo webhook. Se o webhook falhar, a sincronização a cada 5 minutos pega o que faltou.
- **Proteção contra exclusão em massa:** se mais da metade das notas de um workspace (com pelo menos 10 notas) some de uma vez no Dropbox, o Jotter não apaga nada, marca o armazenamento como com falha e avisa os administradores. Veja *Exclusão em massa* abaixo.
- **Se o Dropbox sair do ar**, o Jotter responde "armazenamento externo indisponível" e o workspace fica marcado como degradado. Nada é corrompido.
- **Se a autorização for revogada** (no Dropbox ou por troca de senha), o armazenamento passa a **Reconectar** e o workspace fica somente leitura até alguém clicar em **Reconectar**.
- Um arquivo com mais de 150 MB não é aceito (limite de envio único do Dropbox).

## Parte 1: o operador registra o app (uma vez por instância)

1. Entre em <https://www.dropbox.com/developers/apps> com a conta que vai ser dona do app e clique em **Create app**.
2. Escolha **Scoped access** e **App folder**. Dê um nome (é o nome da pasta que o cliente vê em `Apps/`).
3. Na aba **Permissions**, marque estes escopos e clique em **Submit**:
   - `account_info.read`
   - `files.metadata.read`
   - `files.content.read`
   - `files.content.write`
4. Na aba **Settings**:
   - Em **OAuth 2 → Redirect URIs**, adicione `https://<seu-jotter>/api/oauth/dropbox/callback`.
   - Em **Webhooks**, adicione `https://<seu-jotter>/webhooks/dropbox`. O Dropbox confere a URL na hora; o Jotter precisa estar no ar e com o driver ligado.
   - Copie o **App key** e o **App secret**.
5. Guarde a chave e o segredo de um destes jeitos:
   - no `.env`: `JOTTER_DROPBOX_APP_KEY` e `JOTTER_DROPBOX_APP_SECRET` (o `.env` sempre vence); ou
   - em **Administração → Armazenamento → Apps dos provedores**, que mostra a URL de retorno e a do webhook prontas para copiar. O segredo fica cifrado no banco.
6. Ligue o driver: inclua `dropbox` em `JOTTER_VAULT_DRIVERS` (por exemplo `local,s3,dropbox`).
7. **Beta (opcional, recomendado no começo):** `JOTTER_DROPBOX_BETA_TENANTS=acme,outra-org` deixa só essas organizações (slug ou id) conectarem um Dropbox novo. Vazio libera para todas. Tirar uma organização da lista não desliga o Dropbox que ela já conectou.
8. Rode `php artisan jotter:doctor`. Ele avisa se falta o app ou o segredo do webhook.

### Status de produção do app no Dropbox

Um app novo nasce em **desenvolvimento**. Nesse status ele aceita até 500 contas, mas o Dropbox exige o pedido de **status de produção** assim que o app chega a **50 contas conectadas**. A partir daí há **2 semanas** para pedir e ser aprovado; se o prazo passar, nenhuma conta nova consegue conectar até a aprovação. O pedido pode ser feito antes, mas a análise só começa com 50 contas. Fonte: [guia do desenvolvedor do Dropbox](https://www.dropbox.com/developers/reference/developer-guide).

Checklist do pedido (aba **Settings → Production status → Apply for production**):

- [ ] Ícone do app enviado (aba **Branding**), nome e descrição finais.
- [ ] Nome e textos seguem as [regras de marca do Dropbox](https://www.dropbox.com/developers/reference/branding-guide) (não usar "Dropbox" como se o app fosse do Dropbox).
- [ ] Política de privacidade e termos de uso publicados, com o texto do Dropbox (veja `docs/legal/`).
- [ ] Descrição de uso da API pronta: "O Jotter guarda as notas Markdown de cada workspace numa pasta do app no Dropbox do cliente. Lê e grava só nessa pasta; usa webhook e `list_folder/continue` para trazer as edições feitas fora do Jotter."
- [ ] Só os 4 escopos acima estão marcados.
- [ ] Conferir o número de contas conectadas: `select count(*) from vault_stores where driver = 'dropbox';` (cada store é uma conta). Pedir quando passar de 40, para não chegar a 50 sem pedido.
- [ ] Depois de aprovado, anotar a data no `STATUS.md`.

## Parte 2: o administrador da organização conecta o Dropbox

1. Em **Administração → Armazenamento**, clique em **Conectar Dropbox**.
2. O Dropbox abre e pede para entrar e autorizar. Entre com a conta **da organização** (não a pessoal de alguém que pode sair). Autorize.
3. O Dropbox volta para a página **Armazenamento** com o novo armazenamento, já testado. O teste só lê a conta e a pasta do app.

Uma conta Dropbox vira **um** armazenamento, e vários workspaces da mesma organização podem morar nele, cada um na sua subpasta.

Em contas de equipe (Dropbox Business), a pasta do app fica no espaço do membro que autorizou. Conectar o espaço da equipe inteira não é suportado nesta versão.

### Mover o workspace

Use **Mover um workspace** na mesma página (ou `php artisan vault:move <workspace> --to=<id>`). Antes de começar, o Jotter confere:

- que o armazenamento está testado e conectado;
- que não há duas notas cujo caminho só muda em maiúsculas/minúsculas (o Dropbox não deixa existir as duas; o Jotter lista os casos para você renomear antes);
- que há espaço livre no Dropbox.

Durante a cópia o workspace fica somente leitura. Cada arquivo copiado é conferido pelo *content hash* do Dropbox, sem baixar de volta. No fim o Jotter troca o armazenamento de uma vez, e a pasta antiga fica guardada por 7 dias para desfazer com `vault:move <workspace> --rollback`. Para voltar à pasta do servidor, mova de novo e escolha **Pasta local (padrão)**; o Jotter traz antes as últimas mudanças do Dropbox.

### Reconectar

Quando o armazenamento mostra **Reconectar**, clique no botão e entre com **a mesma conta** Dropbox. Com outra conta, o Jotter recusa e não muda nada.

### Desconectar

**Desconectar** revoga a autorização no Dropbox e apaga o token e o índice do Jotter. **Os arquivos continuam no Dropbox da organização.** Se algum workspace ainda mora nesse armazenamento, ele fica somente leitura até você reconectar; por isso, mova os workspaces para outro lugar antes de desconectar.

### Exclusão em massa

Se o Jotter recusou uma exclusão em massa (o armazenamento aparece com falha e os administradores recebem um aviso), confira no Dropbox o que aconteceu:

- **Foi engano:** restaure os arquivos pelo próprio Dropbox (**Arquivos excluídos**) e clique em **Testar conexão**.
- **Foi de propósito:** o operador aplica a exclusão com `php artisan vault:pull --store=<id> --accept-deletions`. As notas vão para a lixeira do Jotter, de onde ainda podem ser restauradas por 30 dias.

## Apagar e cópias de segurança

- **Excluir a organização do Jotter** revoga a autorização e apaga o token e o índice. Os arquivos **ficam** no Dropbox da organização, que é a dona deles; o Jotter avisa isso na exclusão. Para apagar de vez, a organização apaga a pasta `Apps/<nome do app>` no Dropbox.
- **Cópias de segurança da instância** não incluem workspaces no Dropbox (o Dropbox guarda as versões dos arquivos por 30 dias ou mais, conforme o plano), a não ser com `jotter:backup --with-remote-vaults`.
- **Depois de restaurar uma cópia**, o Jotter reindexa esses workspaces a partir do Dropbox.

## Situação

| Item | Situação |
|---|---|
| API do Dropbox simulada | Contrato completo, sincronização, mudança de armazenamento e ciclo de vida testados a cada execução da suíte |
| Conta Dropbox real | **Ainda não validado** (verificações D-V1 a D-V8 do plano, `docs/20261217-jotter-oauth-cloud-drive-vaults-plan.md`) |
| Status de produção do app | **Não pedido** (só necessário com 50 contas) |
