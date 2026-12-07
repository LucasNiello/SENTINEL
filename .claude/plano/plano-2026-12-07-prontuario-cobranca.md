# 07/12 — Prontuário, cobrança e vacina como produto (aprovado pelo Lucas)

## Regras aprovadas
1. Todos os produtos liberados (sem trava de receita). Setores continuam: clínica não vende item de petshop e vice-versa. Coluna `exige_receita` fica, sem uso.
2. Prontuário: veterinário autor adiciona/remove itens da clínica até assinar. Caixa "Cobrar" no serviço do agendamento e em cada item (padrão marcada, sem motivo). Sem preço no prontuário. Não cobrado também baixa estoque. Recepção/dono recoloca a linha em Editar sem baixar de novo. Auditoria só com ids e quantidade. Só tela, nunca chat.
3. Clínica: cobrança só com prontuário assinado. Mensagem exata: "O atendimento ainda não acabou. Espere a liberação." Assinar marca o atendimento como realizado. Petshop igual a hoje. Emergência: botão para vincular prontuário a encaixe (e o encaixe vira realizado).
4. Tudo desmarcado: não gera cobrança, "nada a cobrar neste atendimento".
5. V10 e antirrábica viram produtos de farmácia com estoque; serviços antigos arquivados; serviço arquivado não entra em agendamento NOVO (os já marcados seguem remarcáveis/canceláveis). Agendamentos de vacina existentes ficam como estão. Quem vem só vacinar marca Consulta.
6. Chat: pedido de vacina vira consulta; se o pet já tem consulta no dia, avisa (em `avisos` de `fichaDoAgendamento`).

## Cuidados
- Merge da PR #41 aberto: NÃO editar CLAUDE.md, AgenteController.php, Agente.jsx, .claude/decisoes/2026-12-07.md. Decisões em `.claude/decisoes/2026-12-07-prontuario-cobranca.md`. Nenhum git de escrita.
- `CobrancaService` ~242: tirar só a metade de receita da condição.
- Migration de dados da vacina: idempotente, aditiva, inócua no SQLite dos testes.
- Testes pelo `test-runner`; `reviewer` 2 passadas no fim (permissão, auditoria, CRMV).

## Andamento
- [ ] Linha de base dos testes
- [ ] 1 Receita liberada
- [ ] 2 Itens + "Cobrar" no prontuário
- [ ] 3 Bloqueio da cobrança, assinar = realizado, vincular emergência
- [ ] 4 Vacina vira produto
- [ ] 5 Chat
- [ ] Revisão e relatório
