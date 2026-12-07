# 07/12/2026 — Prontuário, cobrança e vacina como produto

## Decisões do Lucas
- Todos os produtos liberados: sem trava de receita (fiscalização fica para depois). Coluna `exige_receita` fica, sem uso. Separação clínica × petshop continua.
- Vacina é produto aplicado no atendimento, não serviço de agenda. Quem vem só vacinar marca consulta.
- Prontuário não mostra preço. O veterinário decide o que se cobra.
- Clínica só cobra com o atendimento finalizado: "O atendimento ainda não acabou. Espere a liberação." Assinar o prontuário marca o atendimento como realizado.
- Tudo dispensado: não gera cobrança.

## Decisões de implementação
- **Itens salvos junto com o "Salvar" do prontuário** (lista inteira). Alternativa descartada: rotas de adicionar/remover item (mais código e um segundo botão).
- **"Cobrar" são colunas sim/não** (`prontuarios.cobrar_servico`, `prontuario_itens.cobrar`). Linha dispensada entra na cobrança já fora da conta (`excluido_financeiramente`): baixa o estoque e deixa rastro.
- **Recolocar:** em "Editar", incluir de novo o item reativa a própria linha, sem baixar o estoque. Quantidade menor que a aplicada é recusada.
- **Cortesia total:** como não nasce cobrança, o estoque baixa na assinatura. Consequência: esses atendimentos aparecem como "realizado sem cobrança" nas consultas.
- **Bloqueio só em `cobrarAtendimento`** (caminho da tela e do chat). `abrir()` continua sem o bloqueio (seeders e testes).
- **Vínculo de emergência** só na tela do prontuário (veterinário/dono). A recepção não tem acesso a essa tela: o botão dela ficou de fora.
- **Serviço arquivado** é recusado só em agendar e trocar de serviço; o que já está marcado segue remarcável e cancelável.
- **Migration das vacinas:** cria o produto com o mesmo nome e preço, estoque 0, e arquiva o serviço.
- **Agendamentos de vacina antigos:** a linha do serviço arquivado continua sendo cobrada. Se o veterinário também registrar o produto, deve desmarcar "Cobrar o atendimento" para não cobrar a dose duas vezes.

## Fora do escopo
Receita, nota fiscal, controles do governo, lote e validade, juntar agendamentos.
