# Plano (27/11) — Cobrança completa: editar itens, descontos e pagamento à brasileira

Pedido do Lucas (27/11): (1) tirar o "Revisar" do card de receber; (2) poder editar a cobrança (cancelar produto ou serviço cobrado a mais); (3) campo de desconto; (4) uma cobrança "de acordo com a sociedade em que vivo", completa e editável item a item.

## O que existe hoje (verificado)
- Fluxo da cobrança: `aberta` → `fechada` ("a receber") → `paga`; ou `cancelada`; estorno por itens depois de paga.
- `CobrancaService::adicionarItem` e `removerItem` existem, mas só para cobrança ABERTA, e nenhuma tela ou tool os usa.
- `cobrancas` guarda só `total_centavos`; `cobranca_itens` guarda preço, quantidade e subtotal. **Não há desconto.**
- Revisar: só as ações da agenda confirmam em um passo (`passo_unico`, 26/11). Receber, cobrar, cancelar e estornar ainda passam pelo Revisar.
- Regra do projeto que continua: a IA nunca informa valor. O desconto é digitado pelo humano no card, e o servidor valida e calcula.

## Fases (cada uma entrega algo)
**F0 — Receber sem Revisar (~30 min).** Receber, cobrar atendimento e registrar venda passam a confirmar em UM passo (`passo_unico`). Cancelar cobrança e estornar mantêm o segurar 2 s.

**FE — Entrada de estoque (acrescentada por pedido do Lucas, 27/11; ~1 a 1,5 h).** Hoje o estoque só desce: criar o produto define o saldo inicial, `atualizar` não mexe nele (de propósito) e `CatalogoService::entradaDeEstoque` existe, mas nenhuma tela ou tool a usa.
- Ação "Dar entrada de estoque" para produto (em Cadastros → Catálogo, linha do produto, e pelo chat: "dê entrada de 20 ração premium"): quantidade inteira maior que zero, motivo opcional ("compra", nota). Card de confirmação em UM passo (não destrutiva).
- O servidor soma ao saldo (com trava de linha) e grava na auditoria o saldo anterior e o novo. A auditoria é o histórico de movimentações.
- Papéis: os mesmos que já cadastram o item do catálogo do setor (a confirmar).
- Fora (depois da banca): custo de compra, fornecedor e nota na entrada, estoque mínimo com alerta, e **ajuste de inventário** (perda, quebra, contagem: reduzir saldo com motivo obrigatório e autorização).

**F1 — Editar a cobrança (~1,5 a 2 h).** Card "Editar cobrança #N" para cobrança aberta OU a receber (nunca paga; depois de paga, a correção é o estorno por itens, que já existe):
- trocar a quantidade de cada linha;
- remover uma linha, com motivo obrigatório curto (o produto devolve o estoque se tinha baixado; o item do prontuário continua no prontuário, só deixa de ser cobrado);
- acrescentar item do catálogo;
- o total é sempre recalculado pelo servidor; a auditoria guarda o antes e o depois.

**F2 — Descontos (~2 a 3 h).** Colunas novas (migration): `desconto_centavos` por linha e geral, `desconto_motivo`, `desconto_autorizado_por`.
- Desconto por linha ou geral, em R$ ou em %, com motivo obrigatório. Nunca maior que o valor da linha ou da cobrança.
- Limite por papel sem PIN (valor a decidir). Acima dele, pede o PIN do supervisor do setor ou do dono (o mecanismo do estorno já existe).
- O recibo e a auditoria mostram valor cheio, desconto, motivo e líquido.

**F3 — Pagamento à brasileira (~1 a 1,5 h).**
- Formas: dinheiro (com valor recebido e troco), Pix, cartão de débito, cartão de crédito (com parcelas) e pagamento dividido em duas formas.
- Recibo para imprimir (comprovante, não fiscal): itens, descontos, total, forma, data. CPF do cliente só se ele pedir (LGPD).

**F4 — Fecho.** `reviewer` em 2 passadas (dinheiro, permissão, auditoria, tenant) e a suíte completa.

## Fora do escopo (documentar como pendência para sair do protótipo)
Nota fiscal (NFS-e/NFC-e: exige certificado digital e integração com a prefeitura/SEFAZ), juros e multa por atraso, conciliação bancária, TEF/maquininha.

## Estimativa e prazo
F0 a F3 somam 5 a 7 h com testes e revisão. **Código congela hoje (27/11); banca 30/11; uso limitado até o reset de sábado.** Mínimo defensável para a banca: **F0 + F1 + desconto geral simples** (R$ ou %, motivo obrigatório, limite fixo, sem PIN). O resto depois.

## Decisões do Lucas (preciso delas antes de F2/F3)
1. **Limite de desconto sem PIN** (sugestão: 10%) e quem autoriza acima (sugestão: supervisor do setor ou dono, com o PIN).
2. **Desconto por linha** já na primeira versão, ou só o desconto geral?
3. **Quem pode editar cobrança** (sugestão: quem hoje registra a cobrança do setor; veterinário só a da clínica).
4. **Editar cobrança "a receber":** permitir? (sugestão: sim, até ser paga.)
5. **Pagamento:** débito, crédito parcelado, troco e dividido entram agora, ou só depois da banca?
6. **Nota fiscal fora do escopo:** confirmar.

---

# ROTEIRO DE EXECUÇÃO — sábado à noite (28/11), pronto para seguir

**Decidido pelo Lucas (27/11):** desconto GERAL basta (por item só depois que houver recebimento de estoque); editar a cobrança até ser paga e, depois de paga, só estorno; entrada de estoque entra no escopo. **Padrões que assumo (o Lucas confirma ao dizer "vai"):** desconto até 10% sem PIN (acima, recusa pedindo o supervisor); quem edita a cobrança é quem a registra no setor; editar "a receber" permitido; fora: pagamento dividido, parcelas, troco, nota fiscal, custo e fornecedor na entrada.
**Regras de trabalho:** só testes dos arquivos tocados em cada passo; a suíte completa e o `reviewer` (2 passadas: dinheiro, permissão, auditoria, tenant) só no fim do passo 5; nenhum `git` de escrita (o Lucas comita); registrar cada decisão em `.claude/decisoes/2026-11-28-*.md`.

## Antes de começar (5 min)
1. `git status` limpo e o último commit conhecido; `npm run build` ao tocar em `.jsx`; `SENTINEL_FRONT=react` no `.env`.
2. Ler este roteiro e o padrão de uma tool de escrita já pronta: `atualizar_item_catalogo` e `receber_cobranca` em `app/Services/Agente/CatalogoDaClinica.php` (`definirAcao`: FormRequest, `executar`, `conferir`, `localizar`, `resumir`, `campos`).

## Passo 1 — F0: receber sem Revisar (~30 min)
- **Onde:** `AiAgentService::confirmaEmUmPasso()` (a lista de tools, ~linha 1665) e `avaliaNoRevisar` se aplicável. Acrescentar `receber_cobranca` e `cobrar_atendimento` (e `registrar_venda` se o fluxo permitir). **Não** incluir `cancelar_cobranca`, `estornar_*` (continuam com Revisar e segurar 2 s).
- **Atenção:** o caminho de um passo (`AgenteController::confirmarEmUmPasso`) revisa e grava na mesma requisição; conferir se a prévia da cobrança (`previaDaCobranca`) e a "forma de pagamento" obrigatória voltam como 422 com o formulário, como na agenda. O front já trata `passo_unico` (`Confirmacao.jsx`, ~linha 43).
- **Testes:** os testes de cobrança do card (`Cobranca*Test`, procure com `Glob tests/**/Cobranca*`) e o de card em um passo (`CardUmPassoTest` ou similar). **Pronto quando:** o card de receber mostra só "Confirmar" (sem "Revisar").

## Passo 2 — FE: entrada de estoque (~1 a 1,5 h)
- **Tool nova** `dar_entrada_estoque` (escrita) em `CatalogoDaClinica.php`, no padrão de `atualizar_item_catalogo`: campos `id` (do item, só produto com controle de estoque), `quantidade` (inteiro 1 a 100000), `motivo` (texto opcional, máx. 200). FormRequest novo `EntradaEstoqueRequest`. `executar` chama `CatalogoService::entradaDeEstoque($id, $quantidade, $tenantId)` (já existe, ~linha 119; conferir que trava a linha e soma), e anota na auditoria `valores_anteriores` (saldo antes) e o saldo novo (nunca texto livre do motivo além do limite). Entrar em `confirmaEmUmPasso`.
- **Papéis:** os mesmos de `atualizar_item_catalogo` (conferir a constante de papéis do catálogo).
- **Tela:** em Cadastros → Catálogo, `acoesExtras(linha)` da `Consulta.jsx` ganha "Entrada de estoque" só para `tipo = produto`; o card abre via `usarCartao().abrir('dar_entrada_estoque', {id})`.
- **Testes novos** (`EntradaEstoqueTest`): soma o saldo; recusa serviço, quantidade zero/negativa/enorme e item de outro tenant; papel sem permissão negado e auditado; a auditoria tem saldo anterior e novo; vendas depois baixam do novo saldo; saldo negativo vira positivo pela entrada.
- **Também:** `CatalogoDaClinica::consultar_catalogo` já mostra o estoque; conferir que o agente acha o produto pelo nome ("ração premium").

## Passo 3 — F1: editar a cobrança (~1,5 a 2 h)
- **Service** (`CobrancaService`): hoje `adicionarItem`/`removerItem` só valem para `aberta`. Criar `editarItens(int $cobrancaId, array $linhas, int $tenantId)` que, numa transação com trava de linha, aceita cobrança `aberta` OU `fechada` (nunca `paga` nem `cancelada`) e aplica: nova quantidade por linha, remoção (com `motivo` obrigatório, máx. 200; devolve estoque se `baixou_estoque`; linha vinda do prontuário só deixa de ser cobrada, o prontuário não muda) e itens novos do catálogo. Recalcula `total_centavos` no servidor. Cobrança sem itens depois de editar: recusa ("remova a cobrança cancelando-a").
- **Tool nova** `editar_cobranca` (escrita, um passo) no padrão do `estornar_cobranca` (que já edita linhas: ver `EstornoEditor` no React e `linhasParaEstornar` no service): reaproveitar o editor de linhas. A IA nunca informa valor; só o humano, no card.
- **Auditoria:** `valores_anteriores` com as linhas antes; uma linha de auditoria por edição.
- **Tela:** botão "Editar" ao lado de "Receber" em Cobranças (Financeiro.jsx) para `aberta` e `fechada`.
- **Testes novos** (`EditarCobrancaTest`): troca quantidade e o total recalcula; remove com motivo e devolve estoque; item do prontuário não altera o prontuário; paga e cancelada recusadas; motivo obrigatório; tenant e papel; auditoria com o antes.

## Passo 4 — Desconto geral (~1 a 1,5 h)
- **Migration** `add_desconto_to_cobrancas_table`: `desconto_centavos` (unsigned big, default 0), `desconto_motivo` (string 200 null), `desconto_autorizado_por` (null, sem FK de tenant como as outras). Mesma migration para `vendas` se a venda também tiver desconto (decidir no dia; sugestão: só cobrança na banca).
- **Regra no service:** `total = soma(subtotais) − desconto`; desconto em R$ ou % (o servidor converte para centavos); nunca maior que a soma; `motivo` obrigatório quando > 0; acima de 10% do subtotal: recusa com frase ("peça ao supervisor", PIN fica para depois). Desconto e itens editam juntos no card "Editar cobrança" (campo "Desconto" com R$/%, e "Motivo").
- **Tela:** `Consulta`/`Financeiro` mostram "valor cheio, desconto, total".
- **Testes novos** (`DescontoCobrancaTest`): R$ e %, limite de 10%, motivo obrigatório, não passa do valor, total e estorno coerentes (o estorno por itens usa o preço da linha; conferir como o desconto geral entra: **decisão a anotar no dia: o estorno devolve o valor proporcional já com desconto**), `Resultados` soma o líquido (conferir `ResultadosService`).
- **Cuidado:** o B.I. (Resultados) e o "Líquido" da lista usam `total_centavos`; confirmar que ficam coerentes com o desconto.

## Passo 5 — Fechamento (~1 h)
1. `reviewer` em 2 passadas, com escopo: `CobrancaService`, `CatalogoService::entradaDeEstoque`, as tools novas, os FormRequests e as migrations (dinheiro, permissão, auditoria, tenant).
2. **Suíte completa** (`test-runner`), uma vez.
3. Docs: acrescentar ao adendo `plano-atualizacao-documentacao-ADENDO-2026-11-27.md` as linhas A11 (editar cobrança e desconto geral) e A12 (entrada de estoque). Atualizar `roteiro-demo.md` com uma cena "cobrar → desconto → editar → receber" e outra "dar entrada de estoque".
4. Mensagem de commit sugerida (uma só).

## Ordem de corte, se o tempo apertar
Passos 1 e 2 sozinhos já deixam a demo coerente (receber em um clique e estoque com entrada). Passo 3 é o que o usuário mais sente. Passo 4 pode ficar para depois da banca. Não deixar nenhum passo pela metade: cada um termina com testes verdes ou não entra.

## Riscos conhecidos
- Mudar a cobrança pode afetar a lista de Cobranças, o "Líquido" e os Resultados: testar `FinanceiroReactTest`/`ResultadosTest` (nomes a confirmar com `Glob`).
- A cobrança `fechada` pode já ter importado itens do prontuário: ao remover, não apagar do prontuário.
- Concorrência: usar `lockForUpdate` na cobrança e nos itens, como o resto do `CobrancaService`.

---

# Conferência de 29/11 (acrescentada; nada acima foi alterado)

**Base:** `3fcda85` (main = migracao-react = Manveru). **Método:** suíte completa pelo `test-runner` (SQLite `:memory:` forçado, sem tocar no MySQL da demo, chave da Anthropic falsa) e 1ª passada do `reviewer` sobre o diff da cobrança. Nenhum código do app foi alterado. Decisão registrada em `.claude/decisoes/2026-11-29.md`.

## Resultado da suíte completa
**1543 testes, 1542 passaram, 1 falhou** (22.214 asserções, ~3 min). Sem falhas em `*ReactTest` nem `FrontAlternanciaTest` (sem vazamento de `SENTINEL_FRONT`).

- **Falha:** `IsolamentoDeTenantTest::test_nenhum_metodo_publico_ficou_sem_caso` (linha 108). A trava exige um caso de isolamento de tenant para cada método público dos services da clínica. Quatro métodos novos ficaram sem caso:
  - `CobrancaService::editor`, `editarItens`, `previaEdicao` (Matheus, `e4570a1`, 28/11);
  - `AgendaService::planoParaRemarcarEmLote` (Lucas, `af3efd7`, 26/11, remarcar em lote).
- **Não bloqueia a banca** (é uma trava de processo, não um bug), mas a suíte fica vermelha até corrigir.
- **Correção:** acrescentar os 4 nomes em `casos()` e o cenário de cada um (registro de outro tenant tratado como inexistente), no padrão dos vizinhos (`CobrancaService::removerItem`, `AgendaService::remarcar`).

## Reviewer, 1ª passada (cobrança completa)
Checagens **OK** (com arquivo:linha no relatório do reviewer): desconto reconferido contra o subtotal novo depois de editar; rateio exato em centavos e itens excluídos fora do subtotal, do estorno e do B.I.; estorno parcial repetido nunca passa do pago; tenant em toda leitura e escrita; entrada de estoque com trava e teto, saldo antes e depois na auditoria; remover linha não devolve estoque em dobro; o front só envia `desconto_valor` e o servidor ignora totais do navegador; a IA não consegue enviar desconto nem linhas; migrations com `down()` correto.

### BLOQUEANTE para a banca
**A. Receber uma cobrança editada em outra aba cobra um valor que ninguém viu.**
- Antes da F1 a cobrança "a receber" (`fechada`) não mudava. Agora `editarItens` aceita `fechada` (`CobrancaService.php:129`), e `receber_cobranca` confirma em um passo.
- `registrarPagamento` (`CobrancaService.php:410-425`) só confere o status e a forma de pagamento; o `conferir` (`CatalogoDaClinica.php:~769`) só confere que a cobrança existe como `fechada`. Nada compara o total que o card mostrou. (Verificado por leitura em 29/11.)
- **Cenário:** a aba A abre "Receber" mostrando R$ 150,00; a aba B edita e soma R$ 300,00; a aba A confirma; fica paga por R$ 450,00.
- **Correção sugerida:** o card de receber leva uma versão (hash de `estadoFinanceiro`, como a edição já faz) ou `total_centavos` + `desconto_centavos`, e `registrarPagamento` confere sob a trava de linha. Se não bater, 422 pedindo para reabrir o card.
- **Teste que falta:** `receber_cobranca` com a cobrança editada entre abrir o card e confirmar (deve dar 422).

### NÃO BLOQUEANTES
- **B. Setor (decisão do Lucas).** O plano (linha 56) diz "quem edita a cobrança é quem a registra no setor". Hoje a atendente edita, dá desconto e exclui financeiramente item clínico de cobrança da clínica, e a recepção faz o mesmo no petshop (`CobrancaService::localizar`, ~330-341, não filtra setor; só o estorno filtra). Segue o comportamento que cobrar, receber e cancelar já tinham, mas diverge do plano. **Decidir:** aceitar e documentar, ou filtrar por setor.
- **C. Preço do catálogo não entra na versão.** Item novo em `novos` usa o preço do momento do Confirmar. Se o dono trocar o preço entre o card e o clique, a linha entra com o preço novo, sem 422.
- **D. LGPD.** A máscara da auditoria é por nome de campo e não pega texto livre: um CPF digitado em `linhas[].motivo`, `desconto_motivo` ou no motivo da entrada de estoque fica em claro em `audit_logs.parametros`. É o mesmo padrão do motivo do estorno. Sem exportação em CSV desses campos.
- **E. UX do desconto.** `edicaoInicial` (`ItensCobranca.jsx:8-9`) reenvia sempre o desconto em R$: um desconto que nasceu em % vira valor fixo e não acompanha o subtotal. Se o subtotal cai, recusa sem a frase "reduza o desconto" em contexto. A edição não mostra aviso de saldo negativo (a cobrança mostra).

### Testes que faltam (reviewer)
1. `receber_cobranca` após edição concorrente (ver A).
2. Atendente editando cobrança da clínica e recepção a do petshop (resultado esperado depende da decisão B).
3. Preço do catálogo trocado entre o card e o Confirmar, com item em `novos`.
4. `editarItens` **sem** `desconto_valor` reduzindo o subtotal abaixo do teto de 10% (hoje o teste sempre reenvia o desconto).
5. CPF dentro de `linhas[].motivo` e do motivo da entrada, conferido em `audit_logs`.

## O que ainda falta fazer (lista única, em ordem)
1. **[Matheus] Corrigir o bloqueante A** (versão no card de receber + conferência em `registrarPagamento`) e o teste 1.
2. **[Matheus ou Lucas] Corrigir a trava do `IsolamentoDeTenantTest`** (4 casos novos).
3. **[Lucas] Decidir B** (setor) e, se for filtrar, implementar com teste 2.
4. **[Matheus] Segunda passada do reviewer**, só sobre as correções de 1 a 3 (CLAUDE.md: estorno, permissão, tenant e auditoria pedem 2 passadas). **Ainda PENDENTE.**
5. **Suíte completa de novo** depois das correções (hoje 1542/1543).
6. **Validação com a Anthropic real** (nunca feita; tudo foi simulado). Roteiro curto, para poupar crédito: "dê entrada de 20 ração", "edite a cobrança do Rex", "dê 5% de desconto", "receba a cobrança em pix".
7. **Documentação:** acrescentar **A11** (editar cobrança e desconto geral) e **A12** (entrada de estoque) ao `plano-atualizacao-documentacao-ADENDO-2026-11-27.md`; acrescentar ao `roteiro-demo.md` as cenas "cobrar → desconto → editar → receber" e "dar entrada de estoque". Registrar também o limite conhecido: acima de 10% o desconto é recusado e o PIN do supervisor ficou para depois.
8. **Decisões do Matheus não registradas:** não existe `.claude/decisoes/2026-11-28-*.md`; registrar a decisão "estorno proporcional ao desconto" e as demais.
9. **Testes de navegador `.mjs` nunca rodaram** (sem Playwright; não instalar). Rodar à mão o roteiro de cada tela: Cobranças, Editar, Receber, Entrada de estoque.
10. **Ambiente em cada máquina (a sua e a do lab):** `composer install`, `npm install`, `php artisan migrate` (6 migrations novas), `npm run build`. Não rodar `db:seed` em banco populado.
11. **Opcionais, depois da banca:** C, D e E; custo e fornecedor na entrada; PIN acima de 10%; desconto por item e por venda; pagamento dividido, parcelas e troco.

## Ordem de corte para a banca
Para 30/11, o mínimo é **1, 2, 5 e 9** (corrigir o A, deixar a suíte verde e passar pelas telas à mão). O resto pode ir depois, desde que B, C, D e E fiquem declarados como limitações conhecidas.

**Mensagem de commit sugerida (uma só):**
`docs(cobranca): conferência de 29/11 — suíte 1542/1543, 1ª passada do reviewer, bloqueante A e lista do que falta; decisão da 2ª passada`

## Decisões do Lucas sobre a conferência (29/11)
- **B (setor) — DECIDIDO:** a **recepção** edita (e dá desconto, e exclui item) só cobrança da **clínica**; **atendente** e **vendedor** editam só cobrança do **petshop**. O dono edita as duas. O limite precisa ser imposto no **service** (`editarItens`, `previaEdicao`, `editor` e o `localizar` das cobranças), não só na lista de papéis da tool, e com teste: recepção na cobrança do petshop e atendente/vendedor na da clínica devem ser recusados como "não encontrada" (mesma resposta de id inexistente) e auditados.
  - **Modelo mental (Lucas):** um prédio, um sistema, **um dono**, duas empresas separadas (térreo = petshop completo; 2º andar = clínica veterinária completa). O que as separa de verdade é CNPJ e licenciamento. Isso não muda o planejamento, mas orienta o limite de cada setor: o que é da clínica, a equipe da clínica cuida; o que é do petshop, a equipe do petshop cuida.
- **D (texto livre na auditoria) — ACEITO sem mascarar:** o motivo só é lido por funcionários (a auditoria é do dono), não é público. Vale a separação por setor da decisão B, nada além. Fica registrado como limitação conhecida; **não implementar** máscara de texto livre agora.
- **C e E:** explicados ao Lucas em 29/11; decisão pendente dele (recomendação: manter como limitação conhecida, só melhorar a mensagem do E).
- **Item 3 da lista "O que ainda falta fazer" passa a ser implementar B, com o teste 2.** O item D da lista de opcionais sai.

## Decisão E (Lucas, 29/11) — desconto em % é guardado como %
- **Regra:** o que o funcionário digitou é o que fica guardado. Digitou **10%**, guarda 10% (e o card mostra **10% = R$ X**, recalculado a cada edição sobre o subtotal atual: R$ 300 → R$ 30,00; R$ 150 → R$ 15,00; R$ 100 → R$ 10,00). Digitou **R$ 15,00**, guarda R$ 15,00 fixo.
- **Implementação sugerida (Matheus):**
  - migration `add_desconto_tipo_to_cobrancas`: `desconto_tipo` (`reais` | `percentual`, default `reais`, para as cobranças existentes) e `desconto_percentual_bp` (inteiro em centésimos de %: 10% = 1000; null quando for em reais);
  - `recalcular` calcula `desconto_centavos` a partir do percentual guardado, sobre o subtotal atual, **arredondando para baixo** (como hoje), e continua gravando `desconto_centavos` — estorno, rateio e Resultados seguem lendo esse valor, sem mudança;
  - o limite de 10% sem PIN passa a ser conferido sobre o valor calculado (em modo %, nunca estoura ao editar itens);
  - `ItensCobranca.jsx`: `edicaoInicial` reabre o card com o **tipo e o valor originais** (10 em %, não R$ 15) e a prévia mostra "10% = R$ X"; a lista de Cobranças e o recibo mostram "Desconto 10% (R$ X)";
  - depois de **paga**, o desconto fica congelado em centavos (não recalcula).
- **Testes:** % guardado e reaberto como %; subtotal sobe e desce e o valor em R$ acompanha; limite de 10% em modo %; desconto em R$ continua fixo; cobrança antiga (sem tipo) abre como R$; paga não recalcula.
- **Prioridade:** depois de A, do teste de tenant e do B. Não bloqueia a banca. Cuidado: é migration nova, então `php artisan migrate` de novo em cada máquina.
- **C (preço do catálogo no meio da venda) — limitação conhecida, aceita.** Só vale para item novo acrescentado na edição; as linhas já cobradas têm o preço copiado.

### Decisão E, complemento (Lucas, 29/11) — desconto sem nada escondido
**Regra:** em todo lugar onde a cobrança aparece, o desconto mostra os **quatro números juntos**: **valor bruto**, **desconto em %**, **desconto em R$** e **valor líquido**. Nada fica escondido no sistema nem no recibo do pagamento.
- Digitou em %: mostra "10% = R$ 15,00". Digitou em R$: mostra também o equivalente em % (duas casas, calculado sobre o bruto), ex.: "R$ 15,00 = 10,00%".
- **Onde:** card de editar cobrança (prévia), card de **receber** (hoje só o total), lista de Cobranças (hoje tem Valor cheio / Desconto / Total líquido, **sem o %**), ficha do atendimento/pet, card de estorno (mostra o plano com bruto, desconto e líquido), auditoria (valores antes e depois) e o **recibo**.
- **Preço ajustado pela etiqueta** (se a Fase 2 de preço entrar): a linha mostra o preço original do sistema e o preço aplicado, com o motivo. Também fica visível.
- **Recibo:** ainda **não existe** no código (o "recibo para imprimir" da F3 nunca foi feito, e a simulação de nota fiscal saiu do escopo). **Pendente de confirmação do Lucas** se o recibo (comprovante sem valor fiscal) entra para a banca.

---

# PLANO CONSOLIDADO DE 29/11 (versão vigente) — cobrança, preço, desconto, PIN, recibo

**Esta seção substitui o que for diferente nas seções "Decisões do Lucas…", "Decisão E" e na lista "O que ainda falta fazer" acima.** Quem executa: o Claude aqui, junto com o Lucas (não é tarefa do Matheus). Prazo: **hoje**, em até 3 janelas de uso. Cada janela termina com os testes dos arquivos tocados verdes, a entrada em `.claude/decisoes/2026-11-29.md` e os itens abaixo marcados `[x]`. **Retomar depois de um reset:** ler esta seção, `git status` e `.claude/decisoes/2026-11-29.md`, e seguir o primeiro item sem `[x]`. Nenhum `git` de escrita (o Lucas comita).

## Decisões do Lucas (vigentes)
1. **Modelo:** um prédio, um dono, **duas empresas** (clínica no 2º andar, petshop no térreo), **um banco só e um tenant só**. O que separa é o CNPJ e, no futuro, a nota fiscal; o resto é nível de acesso. **Sentinel é o sistema do Lucas; clínica e petshop são do tenant** — o recibo e os e-mails nunca levam a marca Sentinel como se fosse a empresa.
2. **Setor (B):** recepção edita cobrança da **clínica**; atendente e vendedor editam a do **petshop**; o dono edita as duas. Imposto no **service**, com teste (fora do setor = "não encontrada", auditado).
3. **Menor preço (C):** vale o menor preço entre a linha e o catálogo na hora de cobrar; o rebaixamento é **automático** ao receber, com aviso em toast e a linha destacada (classe `linha-destaque`, a mesma do chat). Item novo entra pelo **menor** entre o preço que o card mostrou e o do catálogo no Confirmar. **Cobrar só depois de atualizar o preço:** tudo numa transação sob trava (rebaixa, recalcula, confere com o que o card mostrou, paga). O recibo lê só o que foi gravado no pagamento.
4. **PIN só com o PIN (sem e-mail), para tudo:** preço, desconto geral **e estorno**. O sistema reconhece de quem é testando o PIN contra os candidatos do setor (supervisor do setor da cobrança + dono). **PIN único por tenant** (o `gerarPin` sorteia outro se coincidir). Quem tem PIN **pode autorizar a si mesmo** ("sistema de confiança"; a auditoria grava solicitante e autorizador, mesmo que sejam a mesma pessoa). O dono também digita o PIN dele. O PIN nunca vai para log, auditoria nem sessão.
   - **Segurança (como o PIN do celular):** contagem **antes** de conferir; ao errar o PIN seguidamente o sistema **bloqueia por um tempo crescente** (5 erros → 30 s; mais 5 → 2 min; mais 5 → 10 min; depois 30 min), por **tenant**; zera com um acerto ou 1 h sem erro; resposta 429 em português com o tempo restante. E-mail do funcionário foi descartado como segredo (é previsível: nome@dominio).
   - Muda a decisão documentada de 14/11 (estorno com e-mail + PIN e "quem pede não autoriza"). Testes do estorno que afirmam o contrário **são atualizados** (área de permissão: 2 passadas do reviewer). O texto do `CLAUDE.md` (fluxo do estorno/PIN) e a Documentação 1.3 precisam acompanhar (só o Lucas edita o CLAUDE.md).
5. **Editar item** (botão por linha): muda o **preço unitário** da linha, **para mais ou para menos**, sempre com **PIN** e **motivo** (só na auditoria). Sem aviso nem bloqueio de sentido: a proteção ao consumidor é responsabilidade profissional do estabelecimento; o sistema só permite. A linha editada fica **travada** (o rebaixamento automático não a mexe). Preço novo > 0.
6. **Descontos (um ajuste por linha):**
   - **Individual (por linha):** **até 10% da linha sem PIN; acima de 10% exige PIN** (decisão do Lucas, 29/11; sem teto além do valor da linha, motivo obrigatório). O preço editado (Editar item) segue sempre com PIN.
   - **Geral (cobrança ou venda inteira):** **com PIN**; sem teto além do valor das linhas elegíveis; motivo obrigatório. Só incide nas linhas **sem ajuste** e com `permite_desconto`.
   - **`permite_desconto`** no catálogo (padrão sim; quem edita o catálogo marca). Item "não" não aceita desconto individual nem geral (preço ainda editável com PIN).
   - **Uma linha tem um ajuste só:** nenhum, desconto individual **ou** preço editado. Linha com ajuste não recebe o geral.
   - O desconto é **guardado como foi digitado** (% ou R$) e mostra sempre **bruto, %, R$ e líquido** (em R$ digitado, mostra também o % equivalente) em todas as telas, na auditoria e no recibo.
   - **Arredondamento: para baixo**, como hoje; só mostra duas casas (R$ 0,00).
7. **Venda do petshop** ganha o mesmo: Editar item, desconto individual, geral com PIN, `permite_desconto`.
8. **Recibo** (comprovante **sem valor fiscal**; nota fiscal fica para produção): para cobrança e venda **pagas**; por linha mostra **valor bruto e valor líquido**; desconto em % e R$; total líquido; forma de pagamento; data e hora; número; quem atendeu; se houve estorno, o valor estornado e o líquido final. **Sem o motivo da alteração de preço** (fica na auditoria). Cabeçalho = **empresa do tenant do setor** (nome, CNPJ, endereço, telefone). **Documento do cliente só se ele pedir:** o do cadastro ou **outro digitado** (CPF ou CNPJ, validado pelos dígitos); fica gravado na cobrança/venda, mascarado em listas e auditoria, completo só no recibo. Acesso pela regra de setor (B).
9. **Identidade das empresas:** uma tabela por tenant e setor (clínica e petshop) no mesmo banco; o dono edita nas abas Clínica e Petshop do Painel; a demo usa dados fictícios.
10. **Clientes pessoa jurídica** (fazendas, haras): `tipo_pessoa` (física ou jurídica) e validação de CPF/CNPJ no cadastro de tutor e no card de cadastro unificado. Depois do recibo.
11. **Confirmados pelo Lucas (29/11):** individual até 10% sem PIN e acima de 10% com PIN; geral só com PIN. **Assumidos (não contestados):** geral sem teto; `permite_desconto` padrão sim; um ajuste por linha.

## Migrations previstas (7; `php artisan migrate` em cada máquina)
1. `cobrancas`: `desconto_tipo`, `desconto_percentual_bp` (centésimos de %; `desconto_autorizado_por` já existe e passa a ser preenchido pelo PIN do geral).
2. `cobranca_itens`: `preco_original_centavos`, `preco_motivo`, `preco_autorizado_por` (FK users), `ajuste` (`nenhum|desconto|preco`), `desconto_tipo`, `desconto_percentual_bp`, `desconto_centavos`, `desconto_motivo`, `desconto_autorizado_por` (FK users; preenchido quando o individual passa de 10%).
3. `catalogo_itens`: `permite_desconto` (bool, padrão true).
4. `vendas` e `venda_itens`: os mesmos campos de 1 e 2.
5. `cobrancas` e `vendas`: `documento_recibo` (string 32, nulo).
6. `empresas_do_tenant`: `tenant_id`, `setor` (`clinica|petshop`), `nome_fantasia`, `razao_social`, `cnpj`, `endereco`, `telefone`; único (`tenant_id`, `setor`).
7. `tutores`: `tipo_pessoa` (padrão `fisica`).

## Mapa de arquivos (pontos de partida; conferir os números de linha)
- `app/Services/CobrancaService.php`: `editarItens` (~125), `localizar` (~330), `registrarPagamento` (~410), `lancar` (~552), `recalcular`/`validarDesconto` (~598-655).
- `app/Services/VendaService.php` (~78); `app/Services/Concerns/EstornoPorItens.php`.
- `app/Services/Agente/CatalogoDaClinica.php`: `dar_entrada_estoque` (~279), `editar_cobranca` (~725), `receber_cobranca` (~762), estorno (~817, ~927, `autorizadoPor`).
- `app/Services/ReautenticacaoAdmin.php` (`autorizarEstorno` ~80, `autorizadorDeEstorno` ~224), `app/Services/SupervisaoService.php` (`gerarPin` ~70).
- `app/Services/AiAgentService.php` (`confirmaEmUmPasso` ~1674; trechos ~998 e ~1297); `app/Http/Controllers/AgenteController.php` (limitadores ~890).
- Front: `Components/Reautenticacao.jsx` (tipo `estorno` → só PIN), `ItensCobranca.jsx`, `Confirmacao.jsx`, `Pages/Financeiro.jsx`, `Pages/Consulta.jsx`, `Pages/Painel.jsx`, `Pages/Clientes.jsx`, `Pages/Tutor.jsx`; `app/Http/Controllers/ClinicaTelasController.php` (~166-185, colunas da lista de Cobranças).
- Seeders: `ClinicaSeeder` (empresas fictícias); `.env.example` (`MAIL_FROM_NAME`, que mistura Sentinel com o tenant).

## Janela 1 — correções, menor preço e PIN
- [x] **1.1 A:** card de receber leva a versão (hash do estado financeiro com preços e descontos); `registrarPagamento` confere sob a trava; 422 pede para reabrir. Teste: editar entre abrir o card e confirmar.
- [x] **1.2** (94/94 verdes) 4 casos novos em `IsolamentoDeTenantTest` (`CobrancaService::editor`, `editarItens`, `previaEdicao`; `AgendaService::planoParaRemarcarEmLote`).
- [x] **1.3** (SetorDaEdicaoTest 2/2, EditarCobranca 9/9; vendedor só na venda, 2.5) **B no service:** setor em `editarItens`, `previaEdicao`, `editor`, `localizar`; testes (recepção no petshop, atendente e vendedor na clínica, dono nos dois).
- [x] **1.4** (backend feito e verde: MenorPrecoTest 4/4; PENDENTE no front: toast + `linha-destaque` lendo `resultado.menor_preco`; PENDENTE na Janela 2: `linhaTravada()` em CobrancaService, hoje sempre false; item novo entra pelo catálogo do Confirmar e o menor preço vale ao receber) **Menor preço:** na ordem do ponto 3 acima; toast e `linha-destaque`; item novo pelo menor; auditoria do preço antes e depois. Testes: catálogo cai antes do card (card já mostra), entre o card e o Confirmar (422, nada pago), linha editada por PIN não é rebaixada; recibo = pago, ao centavo.
- [x] **1.5** (283 testes verdes nos arquivos de PIN/estorno/lixeira) **PIN só com o PIN:** reconhecimento por candidatos do setor; PIN único por tenant no `gerarPin`; auto-autorização permitida; bloqueio crescente por tenant; estorno passa a usar só o PIN (`Reautenticacao.jsx` e testes do estorno atualizados). Testes: PIN certo, errado, de outro setor, duplicado (recusa), bloqueio e liberação, dono com PIN, auditoria com autorizador.
- [x] **1.6** (2 passadas do reviewer feitas, correções aplicadas, 134+312 testes verdes) **1.6** Testes dos arquivos tocados verdes (`test-runner`); registrar decisões; 1ª passada do `reviewer` sobre PIN, estorno e setor.

## Janela 2 — preço editado e descontos
- [x] **2.1** (migrations 1-3 criadas, `permite_desconto` no cadastro e na edição do catálogo, testes verdes; Lucas roda `php artisan migrate`) **Migrations 1, 2, 3** e `permite_desconto` no catálogo (cadastro, edição, coluna visível).
- [x] **2.2** (PrecoEditadoTest 7/7; PIN condicional; front ItensCobranca) **Editar item** (botão por linha em `ItensCobranca.jsx`): preço unitário, motivo, PIN; sobe ou desce; linha travada; `ajuste = preco`.
- [x] **2.3** (DescontoPorLinhaTest 6/6; lista, card de receber e editar mostram bruto/%/R$/líquido; ficha e card de estorno seguem o líquido rateado) **Desconto individual** por linha (até 10% sem PIN; acima de 10% com PIN; `ajuste = desconto`) e **geral com PIN** (só linhas elegíveis e sem ajuste); guardado como digitado; mostra bruto, %, R$ e líquido em: card de editar, card de receber, lista de Cobranças (acrescentar a coluna de %), ficha, card de estorno, auditoria.
- [x] **2.4** (rateio só nas elegíveis; linha com ajuste usa o próprio líquido; coberto por DescontoPorLinhaTest, PrecoEditadoTest e os de estorno) **Estorno e Resultados** coerentes com o novo cálculo (rateio só nas linhas com geral; linha com ajuste usa o próprio valor).
- [x] **2.5** (VendaAjustesTest 13/13; migration 100006) **Venda:** migration 4; Editar item, descontos e `permite_desconto` no card de registrar venda.
- [x] **2.6** (2 passadas do reviewer feitas, correções aplicadas, suíte 1592/1592)  Testes (exclusividade, `permite_desconto`, 10% individual, geral com e sem PIN, venda); 2ª passada do `reviewer` sobre as correções da 1.

## Janela 3 — recibo, empresas, clientes PJ e fechamento
- [x] **3.1** (migrations 5 e 6 (2026_11_29_100003/100004), `EmpresasDoTenant`, edição pelo dono nas abas Clínica e Petshop do Painel, seed fictício no ClinicaSeeder, `MAIL_FROM_NAME` neutro e nome da empresa nos e-mails; testes verdes) **Migrations 5 e 6**; tabela de empresas e a edição pelo dono no Painel; seed fictício; corrigir `MAIL_FROM_NAME`.
- [x] **3.2** (ReciboTest 8/8; cobrança feita e testada; recibo da VENDA existe no código mas só entra com teste na 2.5) **Recibo** de cobrança e de venda (`/cobrancas/{id}/recibo`, `/vendas/{id}/recibo`), CSS de impressão, "Ver recibo" no toast de sucesso e na lista; documento do cliente (cadastro ou digitado, com validação).
- [x] **3.3** (TutorPessoaJuridicaTest 5/5; migration 100005) **Clientes PJ** (migration 7, validação de CPF/CNPJ, card de cadastro unificado, telas). Se faltar tempo, vira "o que falta" na documentação.
- [ ] **3.4 Fechamento:** suíte completa (`test-runner`); revisão final do `reviewer` sobre o diff de hoje; validação com a Anthropic real (entrada de estoque, editar cobrança, desconto, receber, editar item); passada à mão pelas telas (os `.mjs` nunca rodaram); adendo da documentação A11 e A12 (cobrança, estoque, PIN só, recibo); `roteiro-demo.md` com as cenas novas; `.claude/decisoes/2026-11-29.md` completo; lista dos pontos para o Lucas atualizar no `CLAUDE.md`; **uma** mensagem de commit sugerida.

## Corte, se o tempo apertar
Mínimo defensável: **1.1 a 1.6, 2.2, 2.3 e 3.2 (com 3.1)**. Depois: 2.5 (venda) e 3.3 (PJ). Nenhum item pela metade: cada um termina com teste verde ou fica de fora e entra no "o que falta".

## Limitações a declarar na documentação
PIN só com o PIN (espaço de 1 milhão de códigos; mitigado por bloqueio crescente e auditoria; controle interno por confiança); auto-autorização permitida; preço editável nos dois sentidos (responsabilidade do estabelecimento); recibo sem valor fiscal; nota fiscal, preços por etiqueta física e demais integrações ficam para produção.
