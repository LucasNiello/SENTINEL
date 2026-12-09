# Revisão de UI e UX do front do Sentinel (React)

**08/12/2026, das 16:00 às 16:50. Primeira parte.** Feita só por leitura, no sistema local (`php artisan serve`) e com os dados do seed. Nada foi salvo nem confirmado, e nenhuma mensagem foi enviada à IA.

- **Prints:** pasta `prints/`, 86 arquivos. Cada nome segue o formato `conta__tela__largura.png`. A largura é 1280 (computador) ou 360 (celular), e cada print mostra a página inteira, até 3200 px de altura.
- **Contas visitadas:** vet1 (dono), vet2 (veterinário), recepcao1, estetica1 (atendente) e vendas1 (vendedor). Também vi o login, a vitrine e a página 404, sem conta.
- **Conta que não entrou:** `administracao` não passou do login com a `DEMO_SENHA`. A senha deve ter sido trocada. Parei, como combinado, e não mexi em senha. Por isso a visão da Administração **não foi revisada**.
- **Lidos com atenção até agora:** 15 prints, a maioria do dono em 1280, mais Agenda e Cobranças em 360 e a Agenda da atendente. Os outros estão capturados e ficam para a continuação, em casa.

## Medições automáticas (todas as telas, nas duas larguras)

- **Rolagem horizontal em 360 px:** nenhuma tela tem. A §9 está cumprida.
- **Erros de JavaScript:** nenhum, em nenhuma tela.
- **Campos sem rótulo:** nenhum. Todo campo tem `label` ou `aria-label`.
- **Texto abaixo de 14 px:** aparece em todas as telas, mas são os rótulos em mono (12 px, caixa alta), que a skill permite. **Exceções que ferem a §3:** os selos de situação (`Paga`, `Aberta`, `A receber`, `Sucesso`, ~11 px), as dicas da Nova venda (12,5 px) e a vitrine (8 a 10 px nas legendas do chat simulado).
- **Áreas de toque abaixo de 44 px** (§9):
  - botões de pagamento da Nova venda (40 px);
  - "Tema escuro" (40 px);
  - "Abrir" no prontuário da ficha do pet (36 px);
  - link do tutor na ficha (20 px);
  - campo de quantidade da Nova venda (31 px);
  - "Escolher foto" do Perfil: o input tem 1 px. Confirmar se o rótulo visível cobre a área.

## Nota por perfil (o sistema é *friendly*?)

| Perfil | Nota | Resumo |
|---|---|---|
| Veterinário | **Boa** | Abre em "Minha agenda". A ficha do pet é clara, com o prontuário à vista e o alerta de atendimento em destaque. |
| Recepção | **Boa, com atrito** | Agenda e Cadastros fortes, mas Cadastros, Cobranças e Vendas ainda pedem "Buscar" ou "Filtrar", enquanto a Agenda já filtra sozinha. |
| Atendente | **Boa** | "Minha agenda" vazia sem atalho para a agenda do setor (ver C4). |
| Vendedor | **Boa** | A Nova venda é rápida e tem atalhos de teclado, mas o visual dela destoa do resto (ver P2). |
| Dono | **Média** | Tem tudo, mas o **Painel do Dono não está no menu** (ver B1), e os números do Painel não levam a lugar nenhum. |
| Administração | **Não avaliado** | A conta não entrou. |

**Conclusão.** O sistema é amigável na tarefa central: agenda, ficha, prontuário e venda. O que mais tira a sensação de "produto acabado" é a **falta de padrão entre telas irmãs**: botão de filtrar em umas e não em outras, ação principal com estilos diferentes, ações só com ícone e textos que ainda falam de "revisão". Quase tudo é ajuste pequeno e localizado.

## Achados por gravidade

Os níveis são:
- **B**: impede ou esconde a tarefa;
- **C**: confunde;
- **P**: fora do padrão;
- **A**: acabamento.

### B — impede ou esconde

1. **Painel do Dono fora do menu.** O menu do dono vai de Agente a Colaboradores e não tem "Painel" (`HandleInertiaRequests::menu`). A tela existe em `/painel`, mas só se chega a ela digitando o endereço.
   - Print: `vet1__agente__1280.png`.
   - Sugestão: um item "Painel" no topo do menu do dono.
2. **Agenda no computador sem a coluna "Situação".** Em 360 px o card mostra a situação (Confirmado, Agendado). A coluna existe no código (`CAMPOS` de `Agenda.jsx`), mas em 1280 px ela não aparece: fica para a direita, dentro da rolagem horizontal da tabela (`tabela-rolagem`), atrás da coluna Ações. A recepção não vê de relance quem já confirmou sem rolar a tabela de lado.
   - Prints: `vet1__agenda__1280.png` e `vet1__agenda__360.png`.
   - Sugestão: estreitar colunas (Setor pode sair quando o filtro já é de um setor) ou pôr a situação logo depois do horário.

### C — confunde

1. **Ações só com ícone nas listas.**
   - Cobranças: recibo, lápis e cifrão mudam conforme a situação.
   - Cadastros: olho, lápis e "…".
   - Não há texto visível. Quem chega novo não sabe que o lápis da cobrança é "Editar/receber" (é a dúvida de hoje sobre o desconto).
   - Sugestão: texto curto ao lado do ícone ("Receber", "Editar", "Recibo"), ao menos no computador.
2. **Dois nomes para estados parecidos em Cobranças.** "Aberta" (cinza) e "A receber" (laranja) aparecem lado a lado, sem legenda.
   - Print: `vet1__cobrancas__1280.png`.
3. **Textos ainda falam do fluxo antigo de revisão.** O fluxo atual é um SALVAR só.
   - Cadastros: "Toda alteração passa por revisão e confirmação".
   - Cobranças: "abrem o card de revisão".
   - Vendas: "O estorno abre o card de revisão".
   - Lixeira: "exige revisão e reautenticação".
4. **"Minha agenda" vazia sem saída.** A mensagem "Você não tem agendamento neste dia" não oferece "Ver toda a agenda" nem "Próximo dia com atendimento".
   - Print: `estetica1__agenda__1280.png`.
5. **O botão "Tema escuro" aparece com o tema escuro já ativo.** Não fica claro se mostra o estado atual ou a troca.
   - Sugestão: "Usar tema claro", ou um ícone com `aria-pressed`.
6. **Colaboradores: possível incoerência de dado.** estetica1 aparece como "Atendente · supervisor clínica", com setor Petshop.
   - Print: `vet1__colaboradores__1280.png`.
   - Conferir se é dado do seed ou regra.
7. **Vendas: listas sem ação nas abertas.**
   - A coluna "Pet" está toda com "—" e ocupa espaço.
   - As vendas "Aberta" têm "—" em Ações: não dá para receber nem abrir a partir da lista.
   - Print: `vet1__vendas__1280.png`.
8. **Painel do Dono: números sem caminho.** "Agenda de hoje 4", "Funcionários 11" e "Financeiro R$ 2.894,10" não levam a lugar nenhum. O card Estoque diz "Abre o Catálogo", mas não parece clicável.
   - Print: `vet1__painel__1280.png`.

9. **Vendedor vê "Novo tutor" e "Tutores".** Para a loja, o cliente nem sempre tem pet; "Cliente" seria a palavra do vendedor.
   - Print: `vendas1__cadastros__360.png`.
10. **Prontuário com título que não bate com o atendimento.** O título do bloco é "Vacinação", e o subtítulo diz "(Consulta clínica)". Não fica claro se "Vacinação" é o tipo do registro ou um erro.
   - Print: `vet2__prontuario__1280.png`.

### P — fora do padrão

1. **Três jeitos de filtrar.**
   - Agenda: aplica sozinha.
   - Cobranças e Vendas: botão "Filtrar" sozinho numa linha nova, gastando uma faixa da tela.
   - Cadastros, Lixeira e Auditoria: "Buscar".
   - Resultados: "Aplicar".
   - Sugestão: o mesmo filtro automático da Agenda em todas, ou ao menos o mesmo nome e lugar.
2. **Nova venda com visual próprio.** A tela não tem o menu lateral, o que pode ser de propósito (modo caixa).
   - Os campos têm fundo cinza cheio, diferente de todos os outros, e o placeholder tem contraste baixo.
   - Rótulos em caixa alta ("PAGAMENTO", "TOTAL ESTIMADO") fora do padrão mono.
   - Muito espaço vazio à esquerda com o carrinho vazio.
   - Print: `vet1__nova-venda__1280.png`.
3. **Ação principal com estilos diferentes.** "Agendar atendimento", "Novo tutor" e "Novo colaborador" usam o botão cheio azul. "Nova venda" usa o botão de contorno.
4. **Cabeçalho de tabela diferente.** Colaboradores usa CAIXA ALTA espaçada ("ID NOME E-MAIL"). As outras tabelas usam mono em minúscula ("Nome", "Telefone").
5. **Rótulos crus na Auditoria, sem acento:** "Recepcao", "Veterinario", "Consultar cobrancas", "Prontuario #1", "Cobranca".
   - Print: `vet1__auditoria__1280.png`.
6. **Paginação diferente.** Auditoria usa "Anterior · Página 1 de 12 · Próxima". Cobranças usa números (1, 2).
7. **Tema da bancada.** A skill (§1) diz que a bancada é creme e clara; as telas abrem no escuro. Se o escuro passou a ser o padrão por decisão, falta registrar isso na skill.

### A — acabamento

1. Na barra lateral, o CRMV aparece com o prefixo repetido: "CRMV CRMV-SP 21458".
2. Na Agenda (1280), "Alterar situação" quebra em duas linhas em todas as linhas da tabela.
3. Nos Cadastros, o endereço é cortado sem reticências ("Rua XV de Noven").
4. Nos Cadastros, a coluna "Documento" está toda com "—": pode ficar escondida quando vazia.
5. Na Agenda (1280), quando há Setor e Profissional, o campo Data fica sozinho numa linha inteira.
6. Na ficha do pet, a faixa "Alertas de atendimento" encosta no título "Tutor", sem respiro.
7. Em Cobranças (360), cada cobrança vira um card de ~300 px: 37 cobranças dão uma rolagem enorme. Um card mais compacto (pet, valor, situação e ação) resolveria.
8. Em Cobranças (360), o botão "Filtrar" fica ao lado do campo "Até", como se fosse dele.
9. No Prontuário (1280), o bloco do registro é mais estreito que os blocos "Assinatura" e "Adendos" logo abaixo: a borda direita não alinha.
10. Na Agenda (360), a etiqueta "CLÍNICA E BANHO E TOSA" repete "E".

## O que ficou bom (manter)

- O login: limpo, com rótulos, "Mostrar" senha, foco claro e uma ação só.

- A busca da Agenda por pet, tutor ou ID, as abas "Minha agenda" e "Toda a agenda", e o resumo dos filtros ativos.
- A ficha do pet: alerta em destaque, prontuário expansível e contadores nas seções.
- Resultados: cards claros, participação por setor com barra e ranking dos itens.
- Celular: nenhuma tela rola na horizontal, as tabelas viram cards e o menu vira gaveta.
- Os cartões de totais (filtro, estornado e líquido) são coerentes entre Cobranças e Vendas.

## Para continuar em casa

1. **Ler os prints que faltam:**
   - Agente das outras contas;
   - telas em 360 de vet2, recepcao1, estetica1 e vendas1;
   - Perfil, Tutor, Prontuário e login.
2. **Entrar na Administração.** Preciso da senha atual dela, que você mesmo digita (eu não leio nem gravo).
3. **Telas que só abrem com clique, a fotografar e depois cancelar:**
   - ficha em cartão de Colaboradores e de Clientes;
   - cards do chat (agendar, receber, cobrar);
   - janelas de PIN e de assinatura;
   - recibo.
4. **Tarefas de ponta a ponta por perfil,** contando cliques: recepção agenda e recebe; vendedor vende e emite recibo.
5. **Depois, escolher os blocos de correção.**
   - Sugestão de ordem: B1 e B2; os textos de C3; o filtro padronizado (P1); os ícones com texto (C1).

## Como reproduzir

O script usado está em `captura.mjs`, nesta pasta. Rode `node captura.mjs <pasta-temporária> vet1 vet2 ...` com o `php artisan serve` ligado. Ele:
1. entra em cada conta pelo formulário de login, com a senha lida do `.env` (nunca impressa nem gravada);
2. abre cada item do menu e as telas extras em 1280 e 360;
3. grava um print e um conjunto de medições de cada uma.

Cada tela aberta gerou uma linha na auditoria local (ação de leitura).

---

# Segunda parte (09/12/2026)

Prints refeitos com as 6 contas, **incluindo a Administração**, já com o painel, as despesas e a emergência. Sem erro de JavaScript e sem rolagem horizontal em 360 px. Lidos desta vez: Agenda, Cobranças, Vendas, Cadastros, Colaboradores, Painel, Despesas, Lixeira, Resultados, Perfil, Agente e Nova venda (parte das contas e larguras).

## Situação dos achados da primeira parte

| Achado | Situação |
|---|---|
| B1 Painel fora do menu | Resolvido |
| B2 Situação escondida na Agenda | Resolvido (veio para depois do horário). A coluna "Setor" continua atrás da rolagem em 1280 |
| C3 Textos falando em "revisão" | Resolvido nas introduções das telas |
| C5 Botão "Tema escuro" no escuro | Resolvido |
| C6 estetica1 "supervisor clínica" | Era dado do banco antigo: hoje é supervisor do petshop |
| Administração não avaliada | Avaliada (abaixo) |
| C8 Painel sem caminho nos números | Resolvido pelo painel novo |
| C1, C2, C4, C7, C9, C10 | Abertos |
| P1 a P6 | Abertos |
| P7 Tema da bancada | Resolvido: o front é React e abre no escuro; o creme era do Blade |
| A1 a A10 | Abertos (A2, "Alterar situação" em duas linhas, resolvido) |

## Achados novos

1. **C — Despesas: "Editar" e "Segure para excluir" em pilha** deixam cada linha alta; 20 linhas viram uma página muito longa.
2. **P — Mês com inicial maiúscula no meio:** "Dezembro De 2026" (Painel e Administração).
3. **A — Valores quebrados em duas linhas** ("R$" em cima do número) em Despesas e em "Itens que mais faturaram" do Painel.
4. **A — Cadastros em 1280:** a coluna Endereço mostra só 4 letras ("Camp").
5. **A — Nova venda:** campos cinza com contraste baixo no escuro (confirma o P2).
6. **A — Agenda:** o botão de cancelar em todas as linhas deixa muito vermelho na tela. Se incomodar, a alternativa é um vermelho só de contorno.

## Nota da Administração

**Boa.** Três itens no menu, painel direto ao ponto e despesas e equipe à mão.

## Ordem sugerida para a próxima rodada

1. Valores sem quebra, "Dezembro de 2026" e o CRMV repetido (A1): rápidos.
2. Um filtro só em todas as telas, como o da Agenda (P1).
3. Ícones com texto em Cobranças e Cadastros (C1).
4. Nova venda no padrão visual das outras telas (P2).

## Ainda não coberto

- Cards do chat, janelas de PIN e de assinatura, recibo.
- Tarefas de ponta a ponta contando cliques.
- Segurar até o fim com o mouse nas ações novas (o servidor está coberto por testes; o gesto não foi feito no navegador). O botão bloqueado foi clicado e mostra o motivo.
