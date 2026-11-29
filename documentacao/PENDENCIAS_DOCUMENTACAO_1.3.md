# Pendências para a Documentação 1.3

Mudanças já feitas no código que a Documentação 1.2 (`Documentacao-Sentinel1.2.docx`) ainda descreve do jeito antigo. O `.docx` não foi editado; este arquivo lista o que precisa entrar na 1.3.

## 1. Confirmação das escritas do agente: sem janela de tempo no servidor (decisão do Lucas, 13/11/2026, opção B)

- **Antes (1.2):** toda escrita pedia segurar o botão por 2 s, e o servidor só aceitava a confirmação entre 2 e 12 s depois do Revisar.
- **Agora:**
  - o servidor não tem espera mínima nem validade de 12 s; o token de confirmação vale até o fim dos 5 min da proposta;
  - segurar 2 s virou só gesto visual, nas ações destrutivas: excluir (para a lixeira e de vez), cancelar cobrança, estornar, conciliação em lote e cancelar agendamento;
  - as demais escritas confirmam com um clique.
- **Motivo:** no domínio da clínica, um erro fora do prontuário pode ser corrigido sem consequência.
- **Continua igual:**
  - rascunho na sessão (5 min) e Revisar validando sem gravar;
  - token de uso único e execução só com os valores revisados da sessão;
  - RBAC, tenant do servidor, PIN/senha do estorno e da lixeira, auditoria e o lote com `lockForUpdate`;
  - o prontuário não muda, e o agente continua sem escrever conteúdo clínico.
- **Onde atualizar na 1.3:** RNF02 (confirmação humana), a descrição do fluxo Revisar → segurar → Confirmar e a seção de interface (sinalização de risco e segurar).
- **Também desatualizado:** o prompt do agente ainda cita "(hold-to-confirm)". Não mexi no prompt porque não houve chamada real para medir o efeito. (As skills do repositório e o checklist do `reviewer` já foram atualizados em 13/11.)

## 2. PIN de autorização gerado pelo Administrador (decisões A, B e F do Lucas, 14/11/2026)

- **Antes:** o supervisor definia o próprio PIN ("Meu PIN", com a senha de login); o dono zerava o PIN e autorizava estorno com a senha de login.
- **Agora:**
  - papel `admin` no tenant da clínica (conta "Administrador da clínica" no `ClinicaSeeder`), que só gera e revoga PINs na tela Supervisão; não vende, não cobra, não autoriza estorno, não vê a auditoria nem autoriza a lixeira;
  - "Gerar novo PIN" pede a senha de login do Admin e mostra uma vez um código aleatório de 6 dígitos; só o hash é guardado; o código novo invalida o anterior; vale até o Admin gerar outro;
  - o dono marca o supervisor do setor; o dono tem PIN sem precisar de setor e autoriza com o PIN (a senha não vale mais);
  - saíram o "Meu PIN" do supervisor e o "Zerar PIN" do dono.
- **Onde atualizar na 1.3:** RF10 (autorização sensível), matriz de papéis (novo uso do `admin` na clínica), telas (Supervisão) e o caso de uso do estorno.

## 3. Estorno por itens da cobrança e da venda (decisões C, D e E, 14/11/2026)

- **Antes:** estorno só da cobrança paga, inteiro (paga → cancelada), com a senha do dono ou o PIN do supervisor.
- **Agora:**
  - estorno por itens, da cobrança paga e da venda paga, com vários parciais até esgotar; parcial continua paga, com estornado e líquido à vista; o que esgota cancela;
  - modos: tudo, tudo menos o que veio do prontuário (só cobrança), ou itens escolhidos (quantidade por linha);
  - valor = preço copiado no lançamento × quantidade; a IA nunca informa valor;
  - item do prontuário pode ser estornado de propósito: só o valor, o estoque nunca volta;
  - tabelas novas `estornos` e `estorno_itens` (migration aditiva `2026_11_14_100000`); as colunas `estorno_*` da cobrança continuam (estado final);
  - tools novas: `estornar_venda` e `consultar_vendas`; `consultar_cobrancas` mostra estornado e líquido;
  - a autorização por PIN vale só para estorno de cobrança/venda paga; cancelar o que não foi pago continua igual.
- **Onde atualizar na 1.3:** RF de cobrança/venda, modelo de dados (2 tabelas), catálogo de tools e o card de confirmação (editor de itens).

## 4. Instalável no celular (PWA) e 360 px (14/11/2026)

- `public/manifest.webmanifest` (Sentinel, standalone, início em `/agente`), ícones do farol 192/512 e `public/sw.js`, que só guarda o shell estático (nunca páginas, `/agente`, JSON, login ou dados; sem modo offline).
- Ajustes de 360 px (toque ≥ 44 px, corpo ≥ 15 px, tabelas da Supervisão e do estorno empilhadas) no build do Vite (`resources/css/workspace.css` e `login.css`); os arquivos estáticos de `public/css/` saíram em 14/11 (front, F1).
- **Onde atualizar na 1.3:** RNF de usabilidade/acessibilidade e a seção de interface.

## A11. Cobrança, preço, desconto e PIN (decisões do Lucas, 29/11/2026)

- **PIN só com o PIN (sem e-mail), para tudo:** estorno, mudança de preço e desconto geral (e desconto individual acima de 10%). O sistema descobre de quem é o PIN testando-o contra o dono e os supervisores ativos do tenant (sem parar no primeiro acerto); PIN repetido entre duas pessoas é recusado e `gerarPin` nunca sorteia um igual ao de outro portador. Quem tem PIN autoriza a si mesmo; a auditoria grava solicitante e autorizador. O setor de quem autoriza é conferido no service (dono ou supervisor DO setor; o Administrador nunca).
- **Bloqueio crescente por tenant:** a tentativa conta antes de conferir (com `Cache::lock`); a cada 5 erros o tenant trava por 30 s, 2 min, 10 min e 30 min; um acerto devolve só a própria tentativa (não zera, para um PIN válido de outro setor não apagar erros alheios); 1 h sem nenhuma tentativa zera; resposta 429 com o tempo restante. (Isso muda a decisão de 14/11: estorno com e-mail + PIN e "quem pede não autoriza".)
- **Menor preço ao receber:** na hora de pagar, sob a trava da cobrança, cada linha sem ajuste vale o MENOR entre o preço copiado e o do catálogo; o card de receber mostra o valor já rebaixado e a versão que ele leva é a do estado projetado (card = pago, ao centavo). Desconto geral acompanha a proporção da base elegível. Linha com preço editado ou desconto individual não é rebaixada. Auditoria: total, desconto e de→para por linha.
- **Receber cobrança editada em outra aba:** o card leva a versão financeira (hash do estado); o pagamento a confere sob a trava e recusa com 422 se mudou.
- **Editar item (preço):** o preço unitário da linha muda para mais ou para menos, sempre com PIN e motivo (só na auditoria); a linha fica travada. A proteção ao consumidor é responsabilidade do estabelecimento; o sistema só permite.
- **Descontos (um ajuste por linha):** individual por linha — até 10% da linha sem PIN, acima com PIN; geral (cobrança inteira) — sempre com PIN, sem teto além da base; o geral só incide nas linhas sem ajuste e de item que aceita desconto (`catalogo_itens.permite_desconto`, congelado na linha). O desconto é guardado como digitado (% ou R$) e aparece como bruto, %, R$ e líquido na lista de Cobranças (coluna "% desc."), no card de editar, no card de receber e no recibo. O estorno rateia só nas linhas elegíveis; linha com ajuste usa o próprio líquido.
- **Quem edita (setor):** recepção edita a clínica; atendente (e vendedor, na venda) o petshop; o dono os dois; imposto no service; fora do setor = "não encontrada".
- **Recibo (comprovante SEM valor fiscal):** `/cobrancas/{id}/recibo`, cobrança paga; cabeçalho = empresa do setor (nome fantasia, razão social, CNPJ, endereço, telefone; tabela `empresas_do_tenant`, o dono edita nas abas Clínica e Petshop do Painel); por linha bruto, desconto (R$ e %) e líquido; total, forma de pagamento, data e hora, estorno e líquido final; sem o motivo de preço; documento do cliente só se ele pedir (do cadastro ou digitado, CPF/CNPJ validados pelos dígitos, gravado em `documento_recibo`, só mascarado na auditoria).
- **Migrations novas (rodar `php artisan migrate`):** `2026_11_29_100000` a `100004`.
- **Onde atualizar na 1.3:** RF de cobrança/estorno (PIN só, bloqueio), modelo de dados (colunas de ajuste/desconto, `permite_desconto`, `empresas_do_tenant`, `documento_recibo`), telas (card de editar, lista de Cobranças, recibo, Painel), auditoria.

## A12. Limitações a declarar (29/11/2026)

PIN de 6 dígitos (1 milhão de códigos): mitigado por bloqueio crescente e auditoria; controle interno por confiança, com auto-autorização permitida. Preço editável nos dois sentidos (responsabilidade do estabelecimento). Recibo sem valor fiscal; nota fiscal, preços por etiqueta física e demais integrações ficam para produção. Depois de receber com o menor preço aplicado, a página mostra o aviso e destaca a linha da cobrança na tabela. A venda também tem preço editado, desconto individual e geral, com a mesma regra de PIN, e recibo.

## A13. Venda, pessoa jurídica e setor em receber/cancelar (29/11/2026, fechamento)

- **Venda:** o card de registrar venda ganhou "Preço e descontos" por item e desconto geral; preço diferente do catálogo, desconto de linha acima de 10% e qualquer desconto geral exigem o PIN (dono ou supervisor do setor da venda); a IA nunca define preço nem desconto (provado com a Anthropic real: ela recusa o pedido). Estorno rateado pelo líquido de cada linha; recibo e resultados usam o mesmo rateio.
- **Receber e cancelar cobrança** agora também respeitam o setor do papel (recepção: clínica; atendente: petshop; dono: os dois); fora do setor a cobrança "não é encontrada" e a lista não mostra ação.
- **PIN pedido depois do clique:** se a regra do valor exige PIN e ele não veio, o servidor devolve 403 sem consumir a proposta; o card continua aberto com o campo do PIN.
- **Clientes pessoa jurídica:** `tutores.tipo_pessoa` (física/jurídica); informado o tipo, o documento é conferido pelos dígitos (CPF ou CNPJ) e salvo formatado; só se confere o que mudou; sem tipo, deduz pelo documento válido; documento mascarado nunca é gravado.
- **Migrations novas:** `2026_11_29_100005` (tutores.tipo_pessoa) e `100006` (ajustes da venda).
- **Onde atualizar na 1.3:** RF de venda e cobrança, modelo de dados (colunas de ajuste/desconto em `venda_itens` e `vendas`, `tutores.tipo_pessoa`), telas (card de venda, lista de Vendas, recibo), matriz de papéis por setor.

## A14. Proposta persistente, sem prazo, PIN errado não encerra (29/11/2026, decisão do Lucas)

**Substitui** a regra de "5 minutos" e a de "PIN errado encerra a proposta" da 1.3 (o prazo já tinha sido retirado do código em 25/11; a documentação não).

- **Onde fica:** a proposta (rascunho do card) deixou de viver só na sessão e passou para a tabela `propostas_abertas` (migration `2026_11_29_100007`): uuid da proposta, `tenant_id` (sem FK, como as demais), `user_id`, `tool`, `origem` (agente ou formulário), `conteudo` (o rascunho inteiro, **criptografado**: leva valores, CPF/CNPJ e documento do recibo), `referencia` (hash do estado de que ela depende). Só o rascunho foi para o banco; o token de segurar do contrato antigo continua na sessão.
- **Ciclo de vida:** a proposta fica até ser **confirmada, cancelada ou apagada** (apagar = cancelar, mesmo desfecho `cancelado` na auditoria). **Não encerram mais** a proposta: o tempo, novo pedido no chat, "Nova conversa", sair do sistema e o antigo teto de 20 cards de tela. Ao recarregar ou voltar à tela, as propostas abertas reaparecem como card (Confirmar e Cancelar), com "criado há X".
- **Dono da proposta:** só quem a criou (usuário + tenant) a vê, confirma ou cancela; outro usuário recebe a mesma resposta de uma proposta que nunca existiu. Compartilhar a proposta entre pessoas do setor **não** foi implementado (fica como evolução).
- **Conferência de estado no Confirmar (substitui o prazo):** preço do catálogo e estoque (venda), versão financeira (editar e receber cobrança) e o que ainda resta estornar (estorno de cobrança e de venda) são conferidos contra a "fotografia" guardada na proposta, antes do PIN e do desfecho. Mudou: 422 `AI_STATE_CHANGED`, nada gravado, a proposta segue aberta com o card refeito (no estorno, pelo contrato do token, pede novo Revisar). Permissão, tenant e setor continuam reconferidos no Confirmar.
- **PIN:** PIN errado, inexistente, de outra pessoa/setor ou em falta **não encerra** a proposta; a tentativa continua contada no bloqueio crescente por tenant (30 s, 2 min, 10 min, 30 min), cada negada é auditada (`negado`) e o bloqueio (429) informa o tempo restante. PIN válido de **outro setor** tem a mesma resposta e a mesma contagem do PIN errado (não revela que o PIN existe). Vale para estorno, preço editado e desconto. Senha de administrador e CRMV continuam encerrando a proposta.
- **Tela:** erro de PIN destacado como o erro do login (borda vermelha, texto junto ao campo, `aria-invalid`, foco no campo, campo limpo após a tentativa; mensagem igual em todos os casos); no bloqueio, "Aguarde N s" e o Confirmar trava até zerar.
- **Contrato (para o dicionário/API):** respostas do `/agente/confirmar` com `proposta_aberta: true`, `campo: "senha_admin"`, `erros.senha_admin`, `segundos` (429) e, no contrato do token, um `token` novo; código novo `AI_STATE_CHANGED`.
- **Limitações a declarar:** sem limpeza automática de propostas antigas ou órfãs (usuário desativado, ferramenta que o papel deixou de ver); versão Blade de contingência sem a lista de propostas abertas; token legado cuja linha já saiu do banco não passa pela conferência de estado (a marca de desfecho único em cache barra a reexecução).
- **Onde atualizar na 1.3:** seção 6.4 (ciclo de vida da proposta); as tabelas "antes/agora" (prazo 5 min → sem prazo; PIN errado encerra → mantém; sessão → banco; logout/novo pedido descartavam → não descartam); dicionário de dados (tabela `propostas_abertas`); lista de migrations (+ `2026_11_29_100007`); os itens de limitações que citam "5 min" ou "PIN errado encerra a proposta" (inclusive A12).
