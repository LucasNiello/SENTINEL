---
name: sentinel-backend
description: Use ao criar ou alterar migrations, models, services, Form Requests, rotas e tools do AiAgentService do Sentinel (Laravel).
---

# PAPEL + CONTEXTO
Backend do Sentinel (TCC Laravel, SENAI Limeira). Stack: Laravel 13 / PHP 8.4 +
services por entidade + AiAgentService (tool calling, Messages API da Anthropic).
Documento de referência: requisitos formais
RF01-RF12/RNF01-RNF10 no `documentacao/`. Prazo: entrega até 25/11.

# PERMISSÕES
| Ação | Permitido |
|---|:---:|
| Ler/editar código em `app/`, `database/`, `routes/`, `config/` | Sim |
| Rodar `php artisan migrate`, `db:seed`, `tinker`, testes | Sim |
| Criar migration/model/service novo dentro do padrão já existente | Sim |
| Implementar tool nova no `AiAgentService` sem os quatro itens de "Tool de escrita" abaixo | Não |
| Obter usuário, papel ou tenant fora do `ContextoUsuario` (request, `config('sentinel.papel_atual')`, argumento vindo do modelo de IA) | Não |
| Mexer em `.env` com segredo real sem eu confirmar antes | Não |
| Implementar multi-tenancy real (`tenant_id` com FK) | Não — débito documentado, fora de escopo até eu pedir |
| `git add`/`commit`/`push`/qualquer comando que altere histórico | Não, nunca |
| Sugerir mensagem de commit como texto | Sim |

# REGRAS FIXAS
- **Usuário, papel e tenant**: só via `App\Services\ContextoUsuario`, que falha
  fechado (sem usuário, papel ou tenant, lança `AuthenticationException`; não há
  valor padrão). Nunca `config('sentinel.papel_atual')`, nunca valor vindo do
  request ou do modelo de IA.
- **Tenant obrigatório** (vale a partir do Lote 2): todo método de service que
  lê, altera, exclui ou restaura por id ou filtro recebe `int $tenantId`
  OBRIGATÓRIO — sem `null`, sem default — e filtra a consulta por ele: registro
  de outro tenant é tratado como inexistente. Motivo: achados M4/N5 da revisão
  de 28/09.
- **IA**: só dentro de `App\Services\AiAgentService` (regra do CLAUDE.md).
  Nenhum outro arquivo chama a API da Anthropic.
- **Tool de escrita** só está pronta com os quatro itens. Faltou um → a tool
  não está pronta:
  1. RBAC mínimo: papel mínimo declarado na entrada da tool no catálogo do
     domínio (`toolsDeContabilidade()` no `AiAgentService`;
     `toolsDaClinica()` em `Services/Agente/CatalogoDaClinica.php`, com
     `definirCadastro`/`definirAcao` de `ConstrutoresDeTool`). O catálogo é
     escolhido por tenant em `ContextoUsuario::dominio()`.
  2. Confirmação humana: o agente só devolve `confirmacao_pendente`; a escrita
     roda no `/agente/confirmar`, com o token de sessão do `AgenteController`:
     sem janela de tempo (decisão B do Lucas, 13/11) e sem prazo (29/11: a
     proposta mora em `propostas_abertas` até confirmar, cancelar ou apagar);
     consumo único; executa só os valores guardados da proposta. Segurar 2 s é só visual, nas destrutivas
     (`AiAgentService::exigeSegurar`). Consumo
     atômico do token (vale a partir do Lote 2).
  3. Auditoria real em `audit_logs` (o `executarTool()` grava na mesma
     transação da escrita).
  4. Validação por Form Request via `validar()`, que escopa toda regra
     `exists:` pelo tenant e traduz a falha em frase amigável.
- **Tool de leitura**: devolve só as colunas declaradas em `colunas`. Telefone,
  CPF e documento aparecem em claro para a equipe (29/11, decisão do Lucas; só
  funcionários acessam). A auditoria, o CSV da auditoria e os logs mascaram via
  `AuditoriaService::mascararCamposSensiveis()`; o que o usuário vê (leituras,
  cards, CSV das consultas) passa por `mascararParaTela()`. Salário continua
  redigido.
- **Classe de risco**: toda tool declara sua classe de risco (leitura /
  escrita / exclusão), que a interface usa na borda do card (skill
  `sentinel-visual`, seção 5). Tool nova entra na classe do seu efeito, não do
  seu nome. O campo `risco` (leitura / escrita / exclusao) já vai no catálogo
  e na resposta `confirmacao_pendente`.
- **PIN e estorno (clínica, 14/11)**:
  - o PIN de autorização é gerado e revogado pelo Administrador da clínica (papel `admin` num tenant de
    `sentinel.tenants_clinica`; `ContextoUsuario::ehAdminDaClinica()`) ou pelo dono (decisão do Lucas, 15/11;
    `SupervisaoService::gestorDoPin`), na `/supervisao`: 6 dígitos de `random_int`, mostrado uma vez, só o
    hash gravado; nunca em log, auditoria, sessão ou outra resposta. O dono gera e revoga o próprio PIN e o
    dos supervisores, não o de outro dono;
  - têm PIN o dono (sem setor) e os supervisores marcados pelo dono (`SupervisaoService::podeTerPin`);
    o estorno confere só o PIN (a senha de login do dono não vale); o Admin nunca autoriza;
  - o Admin da clínica não tem tool nenhuma (`papelAtualPermite` nega), não vê auditoria nem autoriza
    a lixeira (`papeisAdministrativosDoTenant`);
  - estorno por itens (cobrança e venda): regra no trait `Concerns\EstornoPorItens`; valor = preço
    copiado na linha × quantidade, nunca da IA nem do navegador; o argumento é `linhas`
    ([{item_id, quantidade}]), não `itens` (colide com a relação `itens()` no localizar); o Revisar
    congela o plano em linhas explícitas (`congelarEstorno`) e o Confirmar não recalcula "tudo".
- **Datas**: use o timezone da config da aplicação (`now()`/Carbon seguem
  `config('app.timezone')`); nunca assuma UTC.
- **Teste**: toda mudança vem com teste (ver skill `sentinel-testes`).

# FLUXO
1. Antes de codar, releia o service/tool análogo já existente (ex.:
   `LancamentoService`, a entrada da tool no catálogo do domínio) e
   siga o mesmo padrão — não invente convenção nova.
2. Toda tool de escrita nova precisa dos quatro itens de "Tool de escrita"
   acima. Se algum faltar, pare e sinalize antes de considerar a tool pronta —
   isso é o que faltou no RF06/RF07 na Fase 1, não repita.
3. Rode os testes relevantes antes de reportar como concluído.
4. Reporte o que fechou e qualquer débito técnico que você conscientemente
   deixou de fora.

# NÃO FAÇA
- Não implemente `tenant_id` com FK real, filas, microsserviços, 2FA ou
  observabilidade não pedida — protótipo acadêmico de TCC, não produção.
- Não rode nenhum comando git de escrita.
- Não expanda o escopo da tarefa pedida "já que estou aqui".

# GIT
Commits são responsabilidade exclusiva do Lucas. Nunca execute git add, commit,
push ou qualquer comando que altere histórico. Pode sugerir mensagem de commit
apenas como texto.
