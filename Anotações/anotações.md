# Anotações

Só contas de demonstração, para o servidor local. Versionado no Git por decisão do Lucas (08/12). Os PINs valem no banco da máquina onde foram gerados.

## Contas (todas com a mesma senha, a DEMO_SENHA do .env)

Senha: `Sentinel@2026`

| E-mail | Perfil |
|---|---|
| vet1@clinica.sentinel.br | Dono (veterinário) |
| vet2@clinica.sentinel.br | Veterinário |
| vet3@clinica.sentinel.br | Veterinário |
| recepcao1@clinica.sentinel.br | Recepção · supervisor da clínica |
| recepcao2@clinica.sentinel.br | Recepção |
| recepcao3@clinica.sentinel.br | Recepção |
| estetica1@clinica.sentinel.br | Banho e tosa · supervisor do petshop |
| estetica2@clinica.sentinel.br | Banho e tosa |
| vendas1@clinica.sentinel.br | Loja · supervisor do petshop |
| vendas2@clinica.sentinel.br | Loja |
| administracao@clinica.sentinel.br | Administração |

## PINs de supervisão (teste)

| Conta | Setor | PIN |
|---|---|---|
| recepcao1 | clínica | 116621 |
| vendas1 | petshop | 427906 |
| estetica1 | petshop | 059062 |
O primeiro estava anotado como "estetica1", mas é o PIN da recepcao1 (conferido no banco).



## Revisão de UI e UX (09/12/2026) — opinião direta, sem consultar regras nem .md

**Como foi feita.** Naveguei de verdade (Edge, 1280 px) com as contas vet1 (dono), vet2, recepcao1, estetica1, administracao e vendas1, na ordem: Cobranças (painel, Editar, desconto, PIN, cancelar), Despesas (criar e excluir segurando 2 s), Nova venda, Atendimento do veterinário até o modal de assinatura, e uma varredura de 21 rotas por conta atrás de erro de JavaScript, HTTP, texto cru, texto em inglês, rolagem horizontal e texto cortado. Nada foi alterado no código.

**Cobertura, sem rodeio.** Não li linha por linha os ~13 mil linhas de front. As telas que eu abri e usei estão abaixo; as que só passaram pela varredura automática (Lixeira, Colaboradores, Supervisão, Auditoria, Resultados, Painel, Perfil, Pet, Tutor, Clientes, Emergência) têm só o veredito "sem erro de JavaScript, sem texto cru, sem rolagem horizontal". Não exercitei os cards do chat (dependem de chamada real à IA, que custa), a recusa de PIN errado (o print pegou o modal no meio do envio) nem o recibo visualmente (o recibo 1289 é do petshop; a recepção recebeu 404, certo). A varredura de vendas1 caiu no login (limite de tentativas), então ela só foi vista na Nova venda. As views Blade antigas não foram revisadas.

**Veredito geral.** O sistema está consistente e sem quebra: zero erro de JavaScript, zero texto cru nas telas varridas, zero rolagem horizontal, segurar para confirmar funciona de verdade, modal de assinatura e de PIN são claros. Os problemas reais estão concentrados em Cobranças (que é onde você sentiu) e em padrões que não se repetem entre telas.

### Prioridade alta (o usuário percebe e atrapalha)

1. **Card "Editar cobrança" mostra campos internos.** No topo do card aparecem `desconto_tipo`, `desconto_valor`, `desconto_motivo`, `versao`, `linhas`, `novos` e `id` com "Não informado", "2026-12-07 10:45:00" e "1274". Causa: o card imprime os argumentos crus quando não há campos de formulário (Confirmacao.jsx, por volta da linha 323). Além disso Total, Valor bruto, Desconto geral e Total líquido aparecem duas vezes (no resumo e na prévia).
2. **O editor de itens é o pior layout do sistema.** É uma grade de 2 colunas onde o bloco do item divide a linha com o botão "Adicionar item", que estica para uma caixa de ~370 px de altura. O "Excluir financeiramente" vira um quadrado grande centralizado com o texto embaixo. Há dois parágrafos longos de regra no meio. O card de venda (AjustesDaVenda) já resolveu isso com caixa única, uma linha por item e "Venda toda" no fim; a cobrança não recebeu o mesmo tratamento, e ela deveria ficar padronizada igual à venda (mesmo componente, mesma ordem, mesmo padrão de desconto). É por isso que editar item e dar desconto parece difícil: funciona, mas não dá para entender de relance.
3. **A mensagem de cancelamento fica presa no topo.** O aviso (e o de recusa) é desenhado no corpo da página, acima dos filtros, e nunca some: não há temporizador nem limpeza ao trocar de linha. Medido: com a página rolada, o aviso ficava 381 px acima da tela enquanto o botão estava em 547 px. Quem segura "Cancelar" no painel lateral, lá embaixo, não vê nada e depois o aviso antigo continua lá. O Toast que já existe no sistema (fixo no topo da janela, some sozinho, tem fechar) resolve.
4. **Com o painel aberto o "Total" fica cortado.** Na tabela de Cobranças, "R$ 150,00" aparece como "R$ 150,0" e "R$ 188,(", e o cabeçalho "Total líquido" quebra em duas linhas, com um bloco estranho atrás do ícone "$". Justo o número que o usuário veio ver. Dá para tirar Serviço/Tutor da tabela quando o painel abre, já que o painel mostra.
5. **As ações do painel ficam abaixo da dobra.** Em tela de 900 px, "Editar / Receber / Segure para cancelar" só aparecem rolando o painel. Ação principal deve ficar no topo do painel ou fixa.
6. **Desconto sem % e R$ ligados (requisito não atendido).** O requisito é ter os dois campos, % e R$, e o colaborador ver um refletindo o outro: dar R$ 3,00 e ver o percentual equivalente, ou dar 7 % e ver o valor em reais, com o cálculo automático nos dois sentidos. Hoje, na venda e na cobrança (desconto geral e por item), existe um campo só com um seletor "%" ou "R$": o outro valor nunca aparece, e a prévia mostra só o resultado ("Desconto geral R$ 20,00 · Total R$ 130,00"), sem dizer que 20 reais são 13,33 % de R$ 150,00. Além disso, a cobrança deveria ser padronizada igual à venda: na venda o padrão é "%" e o valor vem junto com o símbolo; na cobrança o padrão é "R$" e o tipo é um seletor separado antes do valor, então quem usa as duas telas erra o símbolo. Os dois editores devem usar o mesmo componente, com os dois campos ligados; o servidor continua calculando o valor oficial e decidindo o PIN, a tela só mostra a equivalência.

### Prioridade média (atrito e inconsistência)

7. **Dois diálogos nativos do navegador** (`window.confirm`) em Clientes.jsx:138 e Colaboradores.jsx:380, num sistema que tem modal próprio. Quebram o visual e o tema escuro.
8. **Botão "Adicionar" esticado também no Prontuário** (linha de "Adicionar item" na ficha de atendimento), pela mesma regra de grade. E o fieldset "Itens usados e cobrança" tem borda quadrada clara, diferente dos cartões arredondados do resto da página.
9. **Despesas.** O toast "Para excluir, segure o botão até o fim." fica duplicado no DOM e continua depois do excluir dar certo. "Lançar despesa" demorou mais de 2,5 s para mostrar a linha, sem nenhum sinal de progresso. Depois de segurar os 2 s, a linha só sumiu ~2 s mais tarde, sem indicação de que estava processando.
10. **Nova venda.** Digitar um nome e dar Enter não adiciona (só código; nome exige o botão "Buscar produto"). Nenhuma forma de pagamento vem marcada nem há dica de que falta escolher; "Finalizar venda" fica apagado sem dizer o porquê. Os campos têm fundo cinza, diferente dos campos escuros do restante do sistema.
11. **Redirecionamento mudo.** Administração que abre /cobrancas, /vendas, /resultados, /painel ou /pets/5 cai em /colaboradores sem nenhuma mensagem. Quem clica num link antigo não entende por quê.
12. **Prévia financeira.** "Atualizando prévia…" aparece até 4 s na primeira abertura do editor de cobrança, sem esqueleto nem número anterior; o botão Salvar está ativo nesse tempo.

### Prioridade baixa (acabamento)

13. Jargão: "Excluir financeiramente", "exige PIN", "Nada foi gravado" misturado com "Salvar". Sugestão: "Tirar da cobrança", "Pede PIN de supervisor", e uma frase só para o estado após soltar cedo (a atual já é boa).
14. Valores quebram o "R$" em linhas diferentes em alguns painéis e o mês aparece como "Dezembro De 2026" (já estava no backlog do RELATORIO).
15. Páginas 403: as rotas proibidas respondem 403 corretamente (vet2 em /painel, recepção em /despesas, etc.), mas não olhei como a página 403 se apresenta.

### O que está bom (manter)

- Segurar para confirmar: soltar cedo mostra "Para excluir, segure o botão até o fim."; segurar 2,4 s exclui e avisa "Despesa movida para a lixeira. O dono pode restaurar por 90 dias." Claro e sem passo extra.
- Modal de assinatura: mostra pet, tutor, tipo, atendimento, aviso de que é definitivo, quem assina (nome e CRMV), senha, segurar; soltar cedo devolve "Você soltou antes do fim. Nada foi gravado."
- Fluxo de desconto: sem motivo o servidor devolve "Informe o motivo do desconto."; com motivo a prévia calcula (R$ 150 − R$ 20 = R$ 130) e o Salvar abre o modal de PIN com a mensagem "Autorização do supervisor do setor ou do dono". A regra está certa; o problema é só a apresentação.
- Nova venda: atalhos (Enter, 3*código, F3, F2) visíveis no cabeçalho, estado vazio claro, total estimado grande.

### Como deixar mais "friendly" (proposta, em ordem de retorno)

1. **Um editor de cobrança igual ao da venda**: caixa única, uma linha por item (quantidade, preço, desconto com % ou R$ no mesmo campo), "Cobrança toda" por último, "Tirar da cobrança" como caixa de seleção pequena ao lado do item, e o total sempre visível no rodapé do card.
2. **Dizer o que vai acontecer antes do clique**: etiqueta "Pede PIN" aparece assim que o valor exige (preço mudado, desconto geral, desconto de item acima de 10%), em vez de ser descoberta ao salvar. No modal de PIN, repetir o resumo ("Desconto de R$ 20,00 na cobrança 1274 · Estrela").
3. **Um único lugar para feedback**: toda confirmação e recusa em toast fixo que some sozinho, e a linha afetada fica destacada na tabela (já existe `linha-destaque` para o recebimento; estender para cancelar e editar).
4. **Painel de detalhe com ação no topo**, valores em uma linha só (nowrap) e a tabela sem colunas redundantes quando o painel está aberto.
5. **Desconto com % e R$ ligados**, um componente só para venda e cobrança: digitar 7 % mostra "= R$ 10,50"; digitar R$ 3,00 mostra "= 2,00 %". Atalhos 5 % / 10 % ao lado e o valor final embaixo ("R$ 150,00 → R$ 130,00"). O cálculo na tela é só visual; o servidor decide.
6. **Trocar os dois `window.confirm`** pelo modal do sistema.
7. **Linguagem do balcão**: frases curtas e iguais nas telas (Salvar, Cancelar, Tirar, Segure para…); evitar termos internos.
8. **Nova venda**: busca por nome na própria caixa com lista, pagamento marcado por padrão (Dinheiro) ou mensagem do que falta, e o mesmo estilo de campo do restante.
