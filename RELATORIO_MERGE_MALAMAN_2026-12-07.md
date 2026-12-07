# Relatório: como o `malaman-react` foi integrado à Manveru (07/12/2026)

Para: Matheus. De: Lucas (com o Claude Code).
Branch: `Manveru`. O merge de `origin/malaman-react` foi resolvido e testado; esta nota diz o que entrou, o que mudou na unificação e o que ainda precisa de você.

## 1. Resumo
- Nada do que você fez foi descartado. As travas de recebimento e de estorno, a conversão de despesas em centavos e o teste de concorrência em MySQL continuam valendo.
- Onde as duas branches tinham feito a mesma proteção de formas diferentes (a versão do recebimento), os dois jeitos foram **unificados em um só**, com a leitura sob trava que você criou.
- O padrão visual `cad-*` (cabeçalho, filtros, resumo, tabela, selos, ações) passa a ser **o padrão do Sentinel**: a tela Colaboradores foi levada até ele.
- Testes dos arquivos tocados: verdes (a última rodada filtrada: 61/61 nos arquivos de recebimento e estorno; antes, 373/388 com as correções desta lista pendentes). Restam falhas **antigas e sem relação com este merge** (ver seção 5).

## 2. O que veio de você e foi adotado
| Seu trabalho | Situação |
|---|---|
| Recebimento versionado sob trava (`versaoParaRecebimento`) | Adotado como base; estendido com o menor preço e o setor (ver seção 3) |
| `PlanoEstorno` e estorno validado sob trava | Adotado inteiro |
| Despesas em centavos sem float (`ResultadosClinica`) | Adotado inteiro |
| `tests/Concurrency/mysql.php` | Mantido (não rodou nesta máquina: precisa de MySQL isolado) |
| Testes `RecebimentoVersionado`, `EstornoVersionado`, `ResultadosDespesas` | Mantidos; viram critério de aceite |
| Componentes `AcoesCadastro`, `ResultadoCadastros` e as classes `cad-*` | Adotados; Colaboradores migrado |
| `Confirmacao.jsx` (preserva plano do lote) | Mantido |

## 3. O que mudou na unificação (revise estes pontos)
1. **Uma versão só do recebimento.** `versaoParaRecebimento` e `versaoFinanceira` compartilham `lerVersao`: leitura sob trava (transação, `lockForUpdate`) do **estado projetado com o menor preço**. `versaoParaRecebimento` lança `ModelNotFoundException` (seu contrato); `versaoFinanceira` devolve `''` quando a cobrança não existe no tenant (o nosso).
2. **`registrarPagamento` com uma conferência só**, sob trava, contra o estado projetado. Não há mais duas conferências empilhadas (elas se contradiriam quando o menor preço se aplica).
3. **Sem versão, o recebimento é recusado, também em chamada direta do service** (falha fechada, como no seu teste). Os nossos testes que chamavam o service sem versão passaram a usar `receberCobrancaAtual`.
4. **Mensagem única:** "A cobrança foi alterada. Abra uma nova proposta de recebimento e revise os valores antes de confirmar."
5. **Snapshot do card de receber:** `preparar` guarda a versão e o `resumo_recebimento` da **mesma leitura**, mas o resumo usa o nosso menor preço (o card mostra o que será pago).
6. **Defeito de integração achado e corrigido:** quando o estado mudava e o card reabria (`AI_STATE_CHANGED`), o plano de estorno guardado continuava velho; a nova tentativa batia na sua trava ("o plano mudou ou não foi revisado") e o usuário ficava preso. Agora o card refeito **guarda o plano de hoje** (`estadoMudou` chama `prepararPlanoEstorno`).
7. **Ordem das recusas nas rotas HTTP:** a conferência de estado do Confirmar (`AI_STATE_CHANGED`, de 29/11) vem **antes** da sua trava no service, que continua como segunda barreira (tem teste próprio). As recusas desse caminho aparecem na auditoria como `revisao_com_erro`.

## 4. Testes alterados por causa do merge
- Seus testes de recebimento e estorno montavam um **desconto geral sem quem autoriza**; desde 29/11 o desconto geral exige PIN. Os preparos passam o autorizador (`editarItens(..., null, auth()->id())`).
- `EstornoPorItensNoCardTest` lia o rascunho na **sessão**; desde 29/11 o rascunho mora na tabela `propostas_abertas`. Passou a ler pelo `ConfirmacoesPendentes::rascunho`.
- `RecebimentoVersionadoTest`: o teste de ordem das queries aceita a leitura travada do catálogo (menor preço) entre os itens e o UPDATE.
- Expectativas HTTP de mensagem trocadas por `AI_STATE_CHANGED` onde a recusa agora vem da conferência de estado.
- `ReceberVersaoTest` (nosso): a chamada direta sem versão agora é recusada.
- `IsolamentoDeTenantTest` e `ConfirmarEmUmPassoTest`: ficou a versão da Manveru (superconjunto); o `ConfirmarEmUmPasso` ajustado ao fluxo em que o Confirmar substituiu Revisar + Confirmar.

## 5. O que NÃO rodou, e o que ficou de fora
- **Concorrência em MySQL (`tests/Concurrency/mysql.php`):** precisa de um MySQL isolado. Peço que você rode. Sugiro estendê-lo com dois cenários: recebimento com menor preço e recebimento em outro setor.
- **Testes de navegador (`tests/browser/*.mjs`):** não há Playwright nesta máquina. Quatro foram adaptados ao botão **Salvar** (`DescontoCobranca`, `EditarCobranca`, `EntradaEstoque`, `CobrancaUmPasso`). **Quatro simulam o fluxo antigo de dois passos** (Revisar e Confirmar com token) e foram marcados DEFASADO: `ChatConfirmacao`, `ChatEstornos`, `ChatLotes`, `ChatReautenticacao`. Precisam ser reescritos para o Salvar em um passo; você conhece esses roteiros melhor.
- **Falhas antigas, sem relação com este merge (já existiam antes):** `ReciboTest` (5, sobre o documento do cliente na nota), `IsolamentoDeTenantTest::test_nenhum_metodo_publico_ficou_sem_caso` (4 métodos de `CatalogoService` sem caso de tenant), `ToolsDeCadastroDaClinicaTest` (2), `TelasDaClinicaTest` (1) e o campo `documento` em `ToolsDeAtendimentoDaClinicaTest`.

## 6. Telas
- **Resolvidos a favor do seu layout:** `Agenda.jsx` e `Clientes.jsx` (botão novo e texto curto).
- **`Financeiro.jsx` combinado:** sua tabela e ações (`AcoesFinanceiras`) + o nosso aviso de menor preço, o destaque da linha, "Ver recibo" e o botão Nova venda.
- **`Supervisao.jsx` removido:** a `main` já o havia substituído por `Colaboradores.jsx` (ficha em cartão, um SALVAR só, selo de supervisor). A ideia da sua padronização (selo de conta, empilhar no celular, cabeçalho) foi **portada** para `Colaboradores.jsx`.
- **`tema.css`:** os dois blocos ficaram, sem sobreposição de seletores.
- **`instalar.bat`:** ficou a versão da Manveru (o passo de testes que você ajustou já tinha sido removido do instalador).

## 7. O que vem a seguir (Fase 4)
Fichas em cartão para **pet e cliente** na tela Clientes, no mesmo padrão de Colaboradores (cartão dentro da linha, SALVAR único, Excluir com "Segure para excluir ou Cancelar", cliente com os pets afiliados). Uma observação técnica para você: `/agente/formulario` **persiste uma proposta aberta**, então a ficha só a cria **ao salvar** (formulário e confirmação na mesma ação), para não deixar propostas penduradas ao abrir várias linhas.
