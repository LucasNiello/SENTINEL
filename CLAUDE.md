# SENTINEL — regras fixas do projeto

Baseline funcional: `ce226d5` (PR #44). Consulte o [manual de manutenção](documentacao/MANUAL_DE_MANUTENCAO.md) para instalação e a Documentação 1.4 para os fluxos consolidados.

## Escopo do produto: um único tenant, o HarasVet (decisão do Lucas, 01/12/2026)

- O Sentinel tem **um único tenant ativo**: **HarasVet — hospital veterinário e petshop** (nome fictício; é o tenant 3, `SENTINEL_TENANTS_CLINICA`). Dois setores (clínica e petshop), um dono.
- **A contabilidade NÃO está mais no escopo.** Não é plano B, não é segundo tenant, não é "domínio antigo ainda suportado". O que sobrou no repositório é **código legado a remover**: models `Cliente`, `Fornecedor`, `Funcionario`, `NotaFiscal`; seus services e Form Requests; as 38 tools e o prompt contábeis em `AiAgentService`; a tela de cadastros contábeis; os papéis `leitura` e `operador`; e os testes que usam essas peças. `Lancamento` e `CategoriaLancamento` **ficam**: são as despesas da tela Resultados da clínica. A aba "Funcionários" do Painel do dono é a equipe do HarasVet (`users`), não o legado.
- **Não mexer nesse código legado antes da apresentação (começa em 02/12/2026), nem para remover**, sem pedido explícito do Lucas. A limpeza fica para depois, em fases (testes primeiro, depois a remoção, com migration nova que solta as colunas `cliente_id`/`fornecedor_id`/`funcionario_id` de `lancamentos` antes de apagar as 4 tabelas; o tenant fora da lista da clínica deve passar a ficar **sem catálogo**, não cair no catálogo da clínica).
- **Sem mistura de contextos** (exigência do Lucas): texto, vitrine, documentação, exemplos, testes novos, respostas e decisões falam só do HarasVet. Termo contábil que aparecer em código ou teste é legado, nunca "o outro domínio". Se um pedido misturar contextos, sinalizar em vez de seguir.
- **Lixeira e arquivo (decisão do Lucas, 01/12/2026)**: arquivar esconde o cadastro das listas, sem prazo, e pode desarquivar; excluir manda para a lixeira, que apaga de vez após 90 dias (sem estado "arquivado" no meio). **Feito (01/12):** o comando diário `sentinel:apagar-lixeira-expirada` (RF11: apagar o que venceu na lixeira; o nome antigo `sentinel:arquivar-expirados` é apelido, então o atalho do instalador segue valendo) apaga tutor, pet e item do catálogo vencidos e pula o que ainda tem vínculo (FK `restrictOnDelete`, nunca em cascata, prontuário protegido); restaurar da lixeira e "excluir de vez" (RF12) valem para qualquer item na lixeira, com senha de administrador; A migration `2026_12_01_100000` reaplica a janela de retenção apenas a registros do tenant clínico com `deleted_at` e `arquivado_em` preenchidos. Linhas sem essa combinação conservam as datas. Datas substituídas por uma execução anterior dependem de fonte confiável para recuperação. A coluna `arquivado_em` continua no banco, sem uso. **Pendente:** arquivar/desarquivar existe só para o pet (`arquivar_pet`/`reativar_pet`, coluna `inativado_em`); falta o mesmo para o tutor (o item do catálogo foi feito em 01/12: `arquivar_item_catalogo`/`reativar_item_catalogo`, coluna `inativado_em`), e a tela da lixeira só tem o botão "Restaurar" (excluir de vez à mão só pelo chat).

- **Stack**: PHP/Laravel no servidor; interface em React (Inertia) com Tailwind, **tema escuro como padrão**. O front em Blade (fundo creme) foi descartado (Lucas, 09/12): nada novo é feito nele. Mantenha os contratos compartilhados entre telas. Nunca introduzir outra linguagem de programação neste projeto.
- **Provedor de IA**: API da Anthropic (Messages API, `POST https://api.anthropic.com/v1/messages`, com `tools`/`tool_choice`), modelo `claude-haiku-5-5` (escolhido na bateria de 13/11; `claude-sonnet-5-5` como alternativa), em chamada HTTP REST única, stateless, sem SDK e sem pacote novo, pelo `Http` do Laravel. É o único provedor (decisão do Lucas, 13/11): o Azure foi removido, e `SENTINEL_IA_PROVEDOR` com qualquer valor diferente de `anthropic` falha fechado. Nunca usar Agent Service, Assistants API ou Managed Agents (threads, runs, polling). O provedor fica isolado em `app/Services/AiAgentService.php`, nunca chamado de outro lugar. A resposta da Anthropic é traduzida para o mesmo formato interno, e o motor (RBAC, tenant, Revisar → Confirmar, auditoria) não muda. Configuração: `ANTHROPIC_API_KEY` (só no .env), `ANTHROPIC_MODEL`, opcionais `ANTHROPIC_EFFORT` (padrão `low`), `ANTHROPIC_MAX_TOKENS` (8000) e `ANTHROPIC_VERSION` (`2026-10-21`). O `claude-sonnet-5-5` recusa `tool_choice` forçado: a tool solicitada vai com `tool_choice: auto`, só ela oferecida e uma instrução no system, e o servidor continua conferindo a divergência (AI_INTENT_MISMATCH).
- **Git**: Claude Code não executa `git add`, `git commit`, `git push`, `merge`, `checkout`, `reset` ou qualquer comando que altere o histórico ou a árvore **sem a aprovação do Lucas**. Desde 09/12 (decisão do Lucas) as regras `ask` saíram de `.claude/settings.json` e os comandos git de escrita (menos `reset`, `rebase` e `clean`) estão em `allow`, sem clique de aprovação: quando o Lucas pede o commit ou o push, o Claude executa sem pedir de novo. Sem pedido dele, só sugere a mensagem de commit como texto. `migrate:fresh`, `reset`, `rollback` e `db:wipe` não têm mais `deny` (09/12): o Claude só os roda quando o Lucas pede; se achar necessário, sugere sem executar. Sem `Co-Authored-By` nas mensagens.
- **Arquitetura**: já está fechada e documentada no Notion (workspace "SENTINEL", página "Arquitetura") e em `documentacao/Documentacao-Sentinel1.4.docx` (Documentação 1.4, de 29/11/2026, vigente — a 1.2 e a 1.3 e os arquivos em `documentacao/versoes-antigas/` estão desatualizados; a 1.4 ainda diz que PIN errado encerra a proposta e que CPF é mascarado em todo lugar, o que o CLAUDE.md corrige: ver "Fluxo de escrita do agente"). Não decidir ou alterar decisão de arquitetura autonomamente — se um conflito aparecer entre uma instrução e o que está documentado, sinalizar e perguntar, nunca escolher sozinho.
- **Escopo**: protótipo acadêmico de TCC, não produto em produção. Não adicionar pacotes, dependências ou infraestrutura (filas, cache distribuído, 2FA, observabilidade, etc.) além do estritamente pedido em cada tarefa. Calibragem do Lucas (30/11): não há dado sensível no protótipo; o único segredo que não pode vazar é a chave da Anthropic (que tem limite de gasto). Segurança proporcional, sem travar o trabalho. **Isso é controle de escopo, não desculpa para segurança relapsa** — dado sensível (CPF, salário, financeiro) é tratado com cuidado mesmo em protótipo, como já feito no mascaramento de PII em audit_logs (Fase 2; ver "Dados de contato e documento" abaixo para o que a equipe vê em claro). Ver seção "Agenda: quando deixar de ser protótipo acadêmico" para o que fica pendente por enquanto, não por já ter sido descartado.
- **Branches**: a `main` é a clínica (fast-forward em 15/11, commit `44f4a1f`). A contabilidade (fora de escopo, ver "Escopo do produto") ficou na tag `contabilidade-plano-b` (aponta para `03b8505`); não é mais "plano B na main" e a clínica não está mais pendente de merge.
- Não instalar `laravel/boost` nem qualquer pacote sugerido automaticamente por templates padrão do Laravel sem autorização explícita a cada vez.

## Pendências conhecidas (não resolver sem pedido explícito)

- `tenant_id` está sem foreign key em **todas as 6 tabelas de domínio** (hoje só `lancamentos` e `categorias_lancamento` servem à clínica, como despesas; `clientes`, `fornecedores`, `funcionarios` e `notas_fiscais` são legado da contabilidade e serão apagadas): `lancamentos`, `categorias_lancamento`, `clientes`, `fornecedores`, `funcionarios`, `notas_fiscais` (ver comentário em cada migration `create_*_table`), e também em `users` (migration `add_papel_e_tenant_id_to_users_table`, RF10). Motivo: a tabela de tenants/empresas ainda não existe. **Criar a FK em todas quando a entidade de tenants/empresas for implementada.**
- **RF10 (autenticação e restauração da lixeira com senha de administrador)**: autenticação implementada na Fase 3 (23/09), só com o que o Laravel traz: login/logout por sessão (`AutenticacaoController`, `Auth::attempt`, `session()->regenerate()`/`invalidate()`), throttle de 5 tentativas/min por e-mail + IP, rotas do agente atrás do middleware `auth`. Papel e tenant vêm do usuário logado (`users.papel`/`users.tenant_id`) via `App\Services\ContextoUsuario`, que falha fechado (lança `AuthenticationException` sem usuário, papel ou tenant; não há fallback em `config/sentinel.php`). A auditoria grava o `user_id` real. A reautenticação existe como mecanismo (`App\Services\ReautenticacaoAdmin::confirmar($email, $senha)`: admin do mesmo tenant + `Hash::check`), e o `bool` dela é o que deve alimentar `restaurarDaLixeira(..., $reautenticadoComoAdmin)`. **Pendente para a Fase 4: expor a restauração da lixeira (tela ou tool do agente) chamando `ReautenticacaoAdmin` antes de restaurar** — hoje nenhum código de produção chama `restaurarDaLixeira`. Sem cadastro público, recuperação de senha, verificação de e-mail, 2FA ou "lembrar de mim" (usuários locais vêm do seeder ou de `sentinel:preparar-acesso`; novas senhas aleatórias são exibidas somente na criação, sem gravação em logs).
- **RF11 — agendamento do arquivamento**: `sentinel:arquivar-expirados` está agendado (`daily`) em `routes/console.php`, mas nada dispara `php artisan schedule:run` nesta máquina. É infra do SO (ex.: Agendador de Tarefas do Windows chamando `schedule:run` a cada minuto), fora do alcance do código. Desde 30/11 o `instalar.bat` cria, sem administrador e sem pergunta, um atalho em Inicializar do usuário que roda `sentinel:arquivar-expirados` a cada entrada no Windows (o `schtasks /SC ONLOGON` foi recusado por falta de administrador); sem esse atalho ou a tarefa, o arquivamento só acontece se o comando for rodado à mão.
- **Banco: MySQL local (Laragon) no TCC. pgsql e Supabase estão fora de escopo.** Decisão de 10/11/2026: o banco fica em MySQL local (Laragon) no TCC, porque não foi possível conectar a servidores de banco externos (Supabase/pgsql) a partir do ambiente de desenvolvimento (teste de 23/09, na rede do SENAI: o handshake TCP completa, mas os pacotes do protocolo Postgres são descartados — porta 5432 do Session pooler). Nuvem só se o projeto virar produto. Enquanto for TCC, pgsql e Supabase não são pendência: nada é compilado, testado nem adaptado para eles. Só como referência, para o caso de o projeto virar produto (o destino pensado em 10/09 era Supabase Postgres, sa-east-1, por LGPD e portabilidade), a migração pediria: (1) `DB_CONNECTION=pgsql` + `DB_URL` no `.env` (template comentado em `.env.example`), usando a string do **Session pooler** — a Direct connection do Supabase só tem endereço IPv6 e não funciona em rede sem IPv6; (2) extensões `pdo_pgsql`/`pgsql` ativas no `php.ini` (o `instalar.bat` habilita `zip`, `openssl`, `mbstring`, `curl`, `pdo_mysql`, `mysqli` e `fileinfo`, mas não as de Postgres); (3) trocar `like` por `ilike` nos `buscarPorFiltro($nome)` de Cliente, Fornecedor e Funcionario (no Postgres `LIKE` diferencia maiúsculas); (4) adaptar o `instalar.bat`, que hoje grava `DB_CONNECTION=mysql` no `.env` e deixa o `php artisan migrate --force` criar o banco (a senha, `DB_PASSWORD`, é preenchida manualmente — o script não grava senha) — uma versão já adaptada para Supabase (sem Laragon) está no commit `32a7cac`; (5) `migrate:fresh --seed` no Supabase. Onde a verificação parou: as 13 primeiras migrations foram compiladas com o grammar `pgsql` em modo `pretend`, sem erros (as 11 primeiras antes de 23/09, 42 statements; a 12ª, `add_papel_e_permitido_to_audit_logs`, e a 13ª, `add_papel_e_tenant_id_to_users`, em 23/09). As que vieram depois não foram compiladas e não serão no TCC: a 14ª (`add_proposto_autorizacao_tempo_e_origem_to_audit_logs`), a 15ª (`add_valores_anteriores_to_audit_logs`), a 16ª (`add_lote_id_to_audit_logs`, UUID indexado) e as 15 da clínica veterinária (`2026_11_09_100000` a `100014`).
- **[LEGADO da contabilidade, sai na limpeza] `NotaFiscalRequest` sem escopo de tenant no próprio arquivo** — as regras
  `exists:clientes,id`/`exists:fornecedores,id`/`exists:lancamentos,id` não
  filtram por tenant. Hoje sem risco: `AiAgentService::validar()` reescreve
  toda regra `exists:` via `escoparPorTenant()` antes de validar, então o
  filtro é aplicado em runtime. O risco só existe se, no futuro, um
  controller HTTP passar a injetar `NotaFiscalRequest` diretamente (fora do
  fluxo do agente) — nesse caso, aplicar o mesmo filtro direto nas regras do
  arquivo.

## Fluxo de escrita do agente

- Toda tool de escrita vira um **rascunho** (proposta). Ela **não expira por
  tempo** e erro de PIN não a encerra (29/11). Mora na tabela
  `propostas_abertas` (`PropostaAberta`; conteúdo criptografado), presa ao tenant
  e ao usuário. **Decisão do Lucas (07/12): a proposta pertence à conversa; quando
  a conversa termina, tudo nela termina.** O F5 mantém tudo. "Nova conversa"
  cancela as propostas do chat; sair e entrar no sistema cancelam todas; sempre
  com `cancelado` na auditoria. Conversa vencida (2 h sem fala) também cancela as
  propostas dela, na primeira requisição ao agente, antes de qualquer ação. Card aberto por uma tela (Financeiro, Clientes, Agenda, Nova
  venda) não aparece no chat e é cancelado ao sair da tela. O card aberto por um
  botão dentro do chat (`chat: true` no `/agente/formulario`) é da conversa. A
  tela guarda até 200 falas; a IA recebe as 60 mais recentes (até 30 mil
  caracteres). A Documentação 1.4 descreve esse ciclo na seção de propostas persistentes.
  Antes de gravar, o Confirmar confere se o estado de que a proposta depende
  (preço, estoque, versão da cobrança, o que resta estornar) ainda é o mesmo; se
  mudou, recusa (`AI_STATE_CHANGED`) e a proposta segue aberta.
- **Cards novos (1 passo):** `AiAgentService::confirmaEmUmPasso` seleciona Salvar. A confirmação confere campos, versão e autorizações em `/agente/confirmar`.
- **Compatibilidade (2 passos):** `Confirmacao.jsx` ainda aceita cards com Revisar e Confirmar. O servidor confere o token da revisão. `POST /agente/revisar?previa=1` calcula a prévia sem gravação.
- `POST /agente/revisar` valida sem gravar e emite o token de confirmação; com
  erro, o formulário volta apontando o campo. A resposta traz `segurar`
  (`AiAgentService::exigeSegurar`, calculado com os valores revisados).
- Decisão do Lucas (13/11, opção B): o servidor não tem janela de tempo. O
  segurar 2 s (`DURACAO_HOLD_MS` no front) é só gesto visual, nas ações
  destrutivas: excluir para a lixeira e excluir de vez, cancelar cobrança,
  estornar, conciliação em lote e cancelar agendamento. As demais escritas
  confirmam com um clique.
- `POST /agente/confirmar` aceita o token uma única vez, sem prazo e sem espera
  mínima, e executa com os valores guardados da proposta — nunca com o que vem do
  navegador. PIN errado, de outro setor, em falta ou bloqueado não encerra a
  proposta: responde 403/429 com `proposta_aberta`, a tentativa conta no bloqueio
  por tenant e é auditada.
- **Dados de contato e documento (decisão do Lucas, 29/11)**: telefone, CPF e
  documento (CPF/CNPJ) aparecem **em claro** para a equipe (telas, leituras,
  cards, ficha, CSV das consultas), porque só funcionários acessam. Continuam
  mascarados: o que é gravado em `audit_logs` (e o CSV da auditoria), os logs e
  o salário (só dono e Administração cadastram funcionário). Prontuário: só
  veterinário e dono. A IA nunca recebe esses valores (`AuditoriaService::
  mascararParaTela` para o que o usuário vê). CPF/CNPJ no TCC só conferem o
  formato (seeders são fakes); a conferência dos dígitos é de produção:
  `SENTINEL_VALIDAR_DOCUMENTO=true`.
- **Estorno e PIN (clínica; decisões do Lucas A–F, 14/11)**:
  - O PIN de autorização é gerado e revogado pelo Administrador da clínica
    (papel `admin` num tenant de `sentinel.tenants_clinica`, conta do
    `ClinicaSeeder`) ou pelo dono (decisão do Lucas, 15/11), na `/supervisao`:
    6 dígitos aleatórios, mostrados uma vez, só o hash gravado; vale até
    alguém gerar outro; "Revogar" zera. O dono gera e revoga o próprio PIN e o
    dos supervisores (não o de outro dono) e marca o supervisor do setor. O
    dono sem PIN não autoriza, e a senha de login dele não serve como PIN. O
    Admin da clínica não tem tool do agente, não vê auditoria e não autoriza a
    lixeira nem estorno. **Na `/supervisao`, desde 01/12 (decisão do Lucas),
    dono e Administrador têm o mesmo poder** (ver "Equipe, catálogo e estoque").
  - O estorno (cobrança paga e venda paga) é por itens: `estornar_cobranca` e
    `estornar_venda`, modo `tudo` | `tudo_menos_prontuario` | `itens` (argumento
    `linhas`). Valor = preço copiado na linha × quantidade; a IA nunca informa
    valor. Parcial continua paga; o que esgota cancela. Item do prontuário
    estorna só o valor (o estoque nunca volta). Tabelas `estornos` e
    `estorno_itens`. Autoriza o PIN do supervisor do setor ou do dono (a
    senha de login do dono não vale mais). O Revisar congela o plano mostrado
    no card. Cancelar cobrança/venda não paga continua sem PIN.
- **Assinou, gerou (decisão do Lucas, 08/12)**: assinar o prontuário (ou
  vincular ao encaixe um já assinado) gera na hora a cobrança "a receber"; se
  falhar, a assinatura vale, a tela diz o motivo e Cobranças lista os
  "realizados sem cobrança" com o botão Gerar cobrança. Cortesia total não gera.
  O veterinário **cobra e recebe cobranças da clínica** (e abre o recibo delas);
  não edita, não cancela e não estorna. Substitui, nesse ponto, a regra de 15/11
  ("o veterinário vê, mas não cobra nem recebe").
- **Painel, despesas, estoque mínimo e emergência (decisões do Lucas, 08/12;
  detalhe em `.claude/decisoes/2026-12-08.md`)**: o Administrador **vê o
  financeiro** (painel próprio com a equipe) e, com o dono, lança e exclui
  despesas por setor em `/despesas` (`lancamentos.setor`; fora do agente,
  auditado; editar e excluir segurando o botão, sem outra confirmação). A
  excluída vai para a Lixeira geral (90 dias), onde só o dono restaura ou
  apaga de vez, sem senha. Cada item tem `estoque_minimo` (padrão 10, editável). O
  veterinário abre **atendimento de emergência** sem agendamento (`/emergencia`:
  tutor e pet novos ou existentes) e decide se cobra. Dados de demonstração:
  01/09/2026 a 30/01/2027.
- **Equipe, catálogo e estoque (decisões do Lucas, 01/12; detalhe em
  `.claude/decisoes/2026-12-01.md`)**:
  - **/supervisao**: dono e Administrador marcam setor de supervisor, geram e
    revogam PIN, ligam e desligam conta, **cadastram funcionário** (senha
    provisória mostrada uma vez, pede a senha de login de quem age), editam,
    redefinem senha, arquivam (conta desligada e escondida, sem prazo),
    excluem (lixeira de 90 dias, na própria tela: filtro Excluídos), restauram
    e apagam de vez (só sem vínculo; o comando diário também apaga o vencido).
    **Desde 07/12 (decisão do Lucas: dono e Administração têm PC de uso
    exclusivo):** editar o cadastro, excluir, restaurar e apagar de vez NÃO
    pedem senha (excluir e apagar de vez só exigem segurar 2 s); continuam
    pedindo a senha de login: cadastrar funcionário novo, gerar PIN e gerar
    senha temporária.
    Travas: ninguém mexe na própria conta nem na do dono; a conta de um
    Administrador, e a criação de um, é só do dono. `EquipeService`,
    `SupervisaoController`; `users.arquivado_em` e `SoftDeletes` em `User`
    (as relações `belongsTo(User)` usam `withTrashed()`).
  - **Dois estoques, um por setor** (o `setor` do item; sem tabela nova). O setor
    vem do papel (`CatalogoDaClinica::setoresDoCatalogo`): recepção e
    veterinário = clínica; atendente e vendedor = petshop; dono = os dois;
    Administrador = nenhum. Item de outro setor é "inexistente"
    (`Agente/CatalogoDoSetor`). Funcionário do setor (sem PIN) cadastra,
    altera (inclusive preço) e dá entrada de estoque. **Com PIN do supervisor
    do setor do item ou do dono, digitado no card na conta do funcionário (como
    o estorno): excluir item, arquivar/reativar (`catalogo_itens.inativado_em`)
    e recontagem (`ajustar_estoque`: saldo contado, motivo obrigatório, saldo
    antes na auditoria).** Mudar preço no cadastro não pede PIN; desconto e preço
    editado na venda continuam com PIN. `tipo`/`setor`/`controla_estoque`/
    `exige_receita` não mudam depois de cadastrado (decisão antiga mantida).
  - **Tela "Nova venda"** em `/vendas` (só React): a equipe monta o carrinho e o
    `/agente/formulario` abre o card de `registrar_venda` já com os itens
    (`catalogo_item_id` e `quantidade`, nunca preço); o servidor decide preço,
    setor, estoque e PIN no Revisar/Confirmar.
- **Fichas em cartão e padrão visual (decisões do Lucas, 07/12; detalhe em
  `.claude/decisoes/2026-12-07.md` e na skill `sentinel-visual` §6b)**: o padrão
  `cad-*` do Matheus é o padrão das telas de cadastro. Colaboradores (um SALVAR
  só; Arquivar/Excluir na mesma linha) e Clientes/pets (fichas afiliadas: um SALVAR grava tutor e depois
  cada pet alterado; a proposta do agente só nasce ao salvar, por
  `gravarCadastro`) seguem o mesmo cartão. O merge de `malaman-react` (Matheus)
  trouxe o recebimento versionado e o plano de estorno sob trava; sem versão o
  recebimento é recusado, mesmo em chamada direta do service.
- **Excluir e cancelar são diretos (decisão do Lucas, 08/12)**: segurar 2 s já é
  a confirmação, sem abrir outro passo (clientes, pets, despesas, colaboradores,
  cancelar cobrança, cancelar agendamento e cancelar em lote no chat). Com
  impedimento, o botão fica apagado e mostra o motivo, que vem do servidor. O
  card continua onde há o que preencher: estorno e item do catálogo (PIN),
  arquivar pet (motivo), Lixeira (senha, menos despesas), cancelar cirurgia ou
  internação (CRMV) e pedidos escritos no chat.
- **[LEGADO da contabilidade, fora de escopo, sai na limpeza] RF03 — `conciliar_lancamentos_em_lote`** (marcar vários lançamentos pendentes como conciliados de uma vez, tudo ou nada; papel mínimo operador): período
  obrigatório e categoria opcional; status fixo pendente → conciliado.
  - O servidor resolve o filtro uma vez, no tenant; 0 itens responde em texto,
    mais de 25 recusa pedindo para restringir o filtro (nunca trunca).
  - Os ids ficam congelados no rascunho; Revisar e Confirmar usam só esses ids.
  - O Revisar confere item a item e devolve o plano apontando o item que mudou.
  - O Confirmar trava os registros (`lockForUpdate`), reconfere tenant e status
    de cada um e grava tudo ou nada, numa transação.
  - Auditoria: uma linha por item, todas com o mesmo `lote_id` (UUID); lote
    recusado ou com erro grava uma linha só, com os ids e os motivos.
  - O SQLite dos testes ignora `FOR UPDATE`: a trava é provada pelo teste que
    exige `doLote(..., travar: true)`, não por disputa real.

## Agenda: quando deixar de ser protótipo acadêmico

Este projeto tem plano de sair do escopo de TCC no futuro. A lista completa e
detalhada de pendências conscientemente adiadas (injeção SQL, bots/DDoS,
criptografia, autenticação real, segredos no frontend, LGPD, superfície
geral) fica no Notion, **dentro do projeto SENTINEL**, na página "🔐 Checklist
final — antes de sair de protótipo acadêmico" — é a fonte única, não duplicar
aqui.

Não implementar nada disso agora sem pedido explícito (continua valendo a
regra de não inflar escopo). A lista existe pra esses pontos não serem
esquecidos, não pra serem antecipados. Revisar item por item, na página do
Notion, quando todas as fases/etapas do projeto estiverem concluídas.

## Comportamento do agente (vale para qualquer tarefa, com ou sem subagente)

- Autonomia: com o plano aprovado, siga até o fim do bloco sem parar.
- Suposição não confirmada ou decisão de implementação, escopo, UX ou
  comportamento do agente: decida pela opção mais simples e coerente com a
  Documentação 1.4, registre em `.claude/decisoes/AAAA-MM-DD.md` (o que
  decidiu, a alternativa descartada, por quê) e siga.
- Pare só em: (1) ação irreversível (perda de dado que os seeders não
  recriam, apagar arquivo fora da tarefa); (2) conflito com decisão de
  arquitetura documentada.
- Testes, sempre pelo subagente `test-runner`, que devolve só o resumo
  (total, falhas, arquivos):
  - durante o trabalho, só os testes dos arquivos tocados;
  - se o bloco mexeu em senha, PIN, permissão, tenant ou estorno, rode também
    os arquivos de teste dessas áreas (não a suíte inteira);
  - suíte completa: uma vez a cada renovação do limite de uso, quando o Lucas
    avisar, e antes de enviar para a main ou entregar;
  - mudança só de texto, doc, relatório ou CSV: nenhum teste;
  - em cada relatório, registrar quando foi a última suíte completa e o
    resultado.
- Revisão pelo `reviewer`: só CSS ou texto não chama. JS com comportamento novo: 1 passada. Mexeu em senha, PIN, CRMV, estorno, permissão, tenant, exportação ou auditoria: 2 passadas, a segunda só sobre as correções da primeira. Sempre com escopo: arquivos tocados + itens aplicáveis do checklist; o reviewer lê só isso e o que eles chamam. Passada completa só no fechamento de fase ou quando o Lucas pedir.
- Mudança cirúrgica: tocar só o necessário para a tarefa pedida — nunca
  refatorar código que já funciona "já que estou aqui".
- Se a solução ficou grande ou complexa, questionar antes de entregar: dava
  para ser mais simples?
