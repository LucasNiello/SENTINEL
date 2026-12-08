# Retomada: merge malaman-react na Manveru (07/12/2026, noite)

Se o crédito acabar, o limite do Lucas reseta às **03:50 de 08/12**. Retomar daqui.

## Estado do repositório
- Branch: `Manveru`. **Merge de `origin/malaman-react` em andamento, SEM commit** (`git status` mostra "All conflicts fixed but you are still merging" ou arquivos não adicionados).
- Voltar ao estado anterior, se algo der errado: `git merge --abort` (Manveru volta a `01c960c`).
- `git add`, `git commit`, `git push` e `git merge` pedem aprovação do Lucas (regra `ask` em `.claude/settings.json`). Não contornar.
- Sem `Co-Authored-By` nas mensagens de commit. `anotações.md` está no `.gitignore` (tem PINs de teste): nunca adicionar.

## Decisões já tomadas pelo Lucas (não rediscutir)
1. Reaproveitar os campos que o servidor manda para as fichas de cliente e pet (já é React; Blade só some na limpeza futura).
2. **Fichas afiliadas, um SALVAR só**: a ficha do cliente carrega as fichas dos pets; o SALVAR grava o que mudou, tutor primeiro e depois cada pet alterado, em sequência, dizendo o que já gravou se um passo falhar (mesmo modelo de `FichaEdicao` em `Colaboradores.jsx`). Cada gravação segue pelo agente (`/agente/formulario` + `/agente/confirmar` em um passo): permissão, tenant, PIN e auditoria não mudam.
3. `resumo_recebimento`: usar o snapshot do Matheus (versão e resumo da MESMA leitura sob trava), calculado com o nosso menor preço. Já aplicado.
4. Sem revisão do Matheus antes do commit. Executar, rodar os testes do que foi tocado, **commit e sync (push) na Manveru**, e gerar um **relatório para o Lucas apresentar a resolução ao Matheus**.
5. Preservar tudo o que foi feito hoje (SALVAR único com pulso de cometa, Excluir com "Segure para excluir ou Cancelar", escudo azul de supervisor, loader só com farol, cards sem Revisar, Nova conversa cancela propostas, sem senha ao editar/excluir colaborador, telefone na ficha, git em `ask`).

## Fases e situação
| Fase | Situação |
|---|---|
| 1. Dinheiro/concorrência | **Feita no código.** `CobrancaService`: `versaoParaRecebimento` e `versaoFinanceira` compartilham `lerVersao` (leitura sob trava + estado projetado com menor preço); `registrarPagamento` com UMA conferência; mensagem unificada "A cobrança foi alterada. Abra uma nova proposta de recebimento e revise os valores antes de confirmar." (teste `ReceberVersaoTest` ajustado). `CatalogoDaClinica`: executar com `setoresDeEdicao()`; `preparar` com snapshot (versão + `resumo_recebimento`) e `comVersao: true`. **Falta:** estender `tests/Concurrency/mysql.php` com recebimento + menor preço e recebimento em outro setor (não dá para rodar aqui: precisa de MySQL isolado). |
| 2. Testes | Conflitos de teste resolvidos (`IsolamentoDeTenantTest` e `ConfirmarEmUmPassoTest`: lado da Manveru). 4 testes de navegador de um passo adaptados para o botão Salvar (`DescontoCobranca`, `EditarCobranca`, `EntradaEstoque`, `CobrancaUmPasso`); 4 de chat em dois passos marcados DEFASADO (`ChatConfirmacao`, `ChatEstornos`, `ChatLotes`, `ChatReautenticacao`: precisam ser reescritos com Playwright, que não existe nesta máquina). **Rodada de testes PHP dos arquivos tocados foi disparada pelo test-runner: conferir o resultado.** |
| 3. Padrão `cad-*` + Colaboradores | **Feita.** `Colaboradores.jsx` com `cad-cabecalho`, botão `cad-novo` com ícone, filtros `cad-filtros`, `cad-resumo`, `cad-vazio` e `cad-selo` de status. A ficha em cartão, o SALVAR, o Excluir e o escudo ficam como estão. **Falta:** olhar nos dois temas e no celular (Lucas). |
| 4. Fichas de pet e cliente | **NÃO iniciada.** Começar pelo pet (linha do pet em `Clientes.jsx`, componente `LinhaDoPet`), depois o cliente com os pets afiliados. Reaproveitar `Confirmacao.jsx`/`CamposProposta` e o padrão de `FichaEdicao`. Excluir com confirmação "Segure para excluir ou Cancelar"; Arquivar/Reativar na linha de baixo; um SALVAR por ficha de cliente (afiliada). |
| 5. Fechamento | Falta: testes dos arquivos tocados (verde), conferir que nada de hoje se perdeu, relatório para o Matheus, CLAUDE.md e decisões, commit e push. |

## Conflitos de merge resolvidos nesta sessão (para o relatório)
- `instalar.bat`: lado da Manveru (o ajuste do Matheus era de um passo que já foi removido).
- `Agenda.jsx`, `Clientes.jsx`: lado do Matheus (botão novo, texto curto).
- `Consulta.jsx`: lado da Manveru (props de arquivar/reativar item e recontagem).
- `tema.css`: os dois blocos juntos.
- `Supervisao.jsx`: removido (a `main` o substituiu por `Colaboradores.jsx`); a ideia de padronização dele foi portada para `Colaboradores.jsx` (Fase 3).
- `Financeiro.jsx`: combinado (tabela e ações do Matheus + aviso de menor preço, destaque da linha, "Ver recibo" e Nova venda).
- `CobrancaService.php`, `CatalogoDaClinica.php`: unificação da versão do recebimento (Fase 1).
- `IsolamentoDeTenantTest.php`, `ConfirmarEmUmPassoTest.php`: lado da Manveru.

## Testes
- Antes deste merge, a suíte completa tinha 17 falhas; 8 foram corrigidas hoje. Restavam 9 antigas, sem relação (ReciboTest ×5, catálogo ×3, IsolamentoDeTenant::nenhum_metodo_publico_ficou_sem_caso) + o campo `documento` em `ToolsDeAtendimentoDaClinicaTest`.
- Rodar sempre pelo subagente `test-runner`, só os arquivos tocados (e as áreas PIN/permissão/tenant/estorno). Última suíte completa: antes das correções de hoje.

## Relatório para o Matheus (a entregar no fim)
Arquivo sugerido: `RELATORIO_MERGE_MALAMAN_2026-12-07.md` na raiz (no estilo dos relatórios dele): o que veio dele e foi adotado, o que mudou na unificação, o que não rodou (concorrência MySQL e testes de navegador), e o padrão `cad-*` como padrão do Sentinel.

## Atualização (rodada de testes dos arquivos tocados: 388 testes, 373 passaram)
Falhas NOVAS encontradas e o que foi feito:
- **Matheus × nossa regra de 29/11** (desconto geral exige quem autoriza): `EstornoVersionadoTest` e `RecebimentoVersionadoTest` montavam o desconto geral sem autorizador. Corrigido nos testes: `editarItens(..., self::T, null, auth()->id())`.
- **Contrato do recebimento sem versão:** o teste do Matheus exige recusa; o nosso service aceitava `null` (sem conferência). **Decisão tomada: falha fechada** (sem versão o recebimento é recusado, também em chamada direta). `CobrancaService::registrarPagamento` ajustado; `MenorPrecoTest`, `PrecoEditadoTest` e `DescontoPorLinhaTest` passaram a usar o helper `receberCobrancaAtual`.
- **Pendentes de análise (rodada de detalhe em andamento):** `ConfirmarEmUmPassoTest::test_sem_plano_ref_o_confirmar_tambem_recusa_plano_mudado` (2º Confirmar após `AI_STATE_CHANGED` dá 422; suspeita: `PlanoEstorno::conferir` do Matheus não vê um plano "revisado" no fluxo de um passo), `EstornoPorItensNoCardTest::test_linhas_do_navegador_vao_so_com_item_e_quantidade` (espera `plano_estorno.linhas.1.preco_unitario_centavos` na sessão; o plano do Matheus mudou de forma) e `ReciboTest::test_estorno_aparece_no_recibo_com_o_liquido_final` (erro do `PlanoEstorno`). Os três tocam o ponto central do merge: plano de estorno (Matheus, `PlanoEstorno.php`) × Salvar em um passo (nosso, `confirmarEmUmPasso`).
- **Antigas, sem relação:** `IsolamentoDeTenantTest::nenhum_metodo_publico_ficou_sem_caso`, `ReciboTest::recibo_da_venda_petshop...`.

## Atualização 2 (testes verdes nas áreas tocadas)
- Rodadas filtradas: 61/61 nos arquivos de recebimento/estorno (Recebimento, Estorno*, ReceberVersao, ConfirmarEmUmPasso, ReciboTest::estorno); antes, 373/388 com as correções pendentes aplicadas depois. Restam só falhas ANTIGAS (ReciboTest documento ×5, IsolamentoDeTenant::nenhum_metodo_publico, ToolsDeCadastro ×2, TelasDaClinica, documento em ToolsDeAtendimento).
- Defeito real achado e corrigido: `AgenteController::estadoMudou` agora chama `prepararPlanoEstorno` (o card refeito guarda o plano de hoje).
- `RELATORIO_MERGE_MALAMAN_2026-12-07.md` escrito (para o Lucas apresentar ao Matheus). Falta só acrescentar a Fase 4 quando existir.
- **Fase 4: descoberta de projeto.** `/agente/formulario` PERSISTE uma proposta aberta (aparece como card no chat). Por isso as fichas de pet/cliente NÃO podem abrir uma proposta por linha. Decisão: campos escritos à mão no React a partir de `/clientes/dados` (o detalhe do cliente já devolve todos os campos do pet: nome, especie, raca, sexo, data_nascimento, peso_gramas, microchip, alertas, observacoes; tutor: nome, documento, email, telefone, endereco), e o SALVAR faz `/agente/formulario` + `/agente/confirmar {proposta, valores}` na mesma ação (como `NovaVenda`). 422 devolve `formulario.campos[].erro` por campo. Se a confirmação falhar e a proposta ficar aberta, cancelar via `/agente/cancelar` ao fechar a ficha. O servidor continua sendo a autoridade (permissão, tenant, validação, auditoria).
- **Falta commitar:** o merge inteiro está sem commit. `git add -A` (o `anotações.md` está ignorado) e `git commit` (mensagem sugerida abaixo), depois `git push origin Manveru`. Ambos pedem aprovação do Lucas.

Mensagem de commit sugerida (uma só, sem Co-Authored-By):
`merge: integra o malaman-react (recebimento versionado, plano de estorno, despesas em centavos, padrão cad-*) à Manveru`

## Atualização 3 (Fase 4 feita; merge commitado e publicado)
- Merge commitado e publicado na Manveru: `7f253ec`.
- **Fase 4 feita (sem commit ainda):** `Components/cadastroApi.js` (`gravarCadastro`), `Components/FichaCadastro.jsx` (campos de tutor e pet), `Pages/Clientes.jsx` (fichas afiliadas, um SALVAR, Arquivar/Reativar/Excluir), CSS em `tema.css`, `tipo_pessoa` no payload de `ClientesController::detalhe`. Testes de Clientes/equipe/supervisão/agente: 109/109.
- Skill `sentinel-visual` §6b, CLAUDE.md e `.claude/decisoes/2026-12-07.md` atualizados; relatório para o Matheus completo (seções 7 e 8).
- **Falta apenas:** conferir o resultado da suíte completa (rodada em andamento), pôr o número na mensagem do commit, `git add -A`, `git commit` e `git push origin Manveru` (pedem aprovação do Lucas). O Lucas confere as telas à tarde (Clientes, Colaboradores, Financeiro, nos dois temas e no celular).
