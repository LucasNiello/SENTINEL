# Roteiro de apresentação do SENTINEL

**Duração prevista** 10 a 12 minutos. **Versão** [PR #44](https://github.com/LucasNiello/SENTINEL/pull/44), commit `ce226d5`. Os números abaixo identificam os slides e o conteúdo a mostrar em cada um.

Antes da banca, execute `Iniciar.ps1` na pasta local da demonstração e abra [a aplicação](http://127.0.0.1:8167). Consulte `Credenciais.ps1` em uma janela fora da projeção. Confira os registros na agenda pela data que contém exemplos e deixe uma cobrança paga, um prontuário assinado e Resultados nas abas de apoio. Escolha um produto com estoque para a prévia. Use os dados já preparados.

| Slide e tempo | Quem | Fala e operação | Resultado esperado |
| --- | --- | --- | --- |
| **1. O problema** · 1 min | **Matheus Malaman** | “Uma clínica precisa ligar um atendimento ao prontuário, à cobrança e ao histórico do pet. O SENTINEL junta essas rotinas em uma área de trabalho.” Mostre a vitrine. | A banca entende o cenário da clínica e da loja. |
| **2. Entrada e consulta** · 2 min | **Matheus Malaman** | “Cada pessoa entra com a sua conta. Posso perguntar quais atendimentos estão marcados e conferir o resultado.” Entre como recepção. Se o provedor estiver disponível e autorizado, pergunte “Quais atendimentos estão marcados hoje?”. | Uma consulta retorna os registros autorizados ou o sistema orienta a refinar. |
| **3. Cadastro e agenda** · 2 min | **Lucas Terminiello** | “Vou abrir a ficha do tutor e localizar o pet. Na agenda, posso filtrar por pet, tutor ou ID e ver os horários disponíveis.” Abra Cadastros, uma ficha e a Agenda. Abra a disponibilidade de uma consulta sem reservar. | Ficha relacionada, resultado filtrado e horários possíveis. |
| **4. Atendimento** · 2 min | **Lucas Terminiello** | “O veterinário registra o atendimento. A assinatura usa o CRMV do perfil e preserva a autoria. Uma correção posterior entra como adendo.” Abra um prontuário novo sem salvar e um assinado. Mostre o histórico de vacina e o adendo existentes. | Campos editáveis no novo, registro assinado e adendos no histórico. |
| **5. Cobrança e recibo** · 1 min | **Jefferson Bruno C. Miguel** | “Ao assinar um atendimento elegível, o sistema gera uma cobrança a receber.” Mostre uma pendente e abra o recibo de uma cobrança paga. | Situações distintas e comprovante sem valor fiscal. |
| **6. Venda e estoque** · 1 min | **Jefferson Bruno C. Miguel** | “Antes de finalizar, o servidor calcula a prévia. Podemos conferir o item, o preço e o total.” Adicione um produto à prévia, mostre o saldo e deixe a tela sem concluir a operação. | O total aparece e o estoque permanece intacto. |
| **7. Resultados e controle** · 2 min | **Júlio Sena** | “Os resultados vêm dos pagamentos, estornos e despesas do período.” Mostre Resultados e Painel. Abra Auditoria e um registro associado a uma operação da demo. Mostre Colaboradores ou Lixeira se houver tempo. | Indicadores calculados e trilha de operações por perfil. |
| **8. Conclusão** · 30 s | **Júlio Sena** | “Da agenda ao recibo, cada etapa tem autorização própria. A demonstração roda em um banco separado, com dados sintéticos.” | Encerra com a ligação entre clínica, loja e controle. |

## Alternativa para a IA indisponível

No slide 2, abra Agenda e filtre pelo dia. Diga “A mesma consulta está disponível pela Agenda. O provedor externo fica reservado ao fluxo de linguagem natural.” Use o card simulado identificado na documentação 1.4 para ilustrar a revisão sem chamada externa. As telas e formulários da demonstração permitem concluir os demais slides.

## Contas para a apresentação

Todos os logins usam `@clinica.sentinel.br`. Use `recepcao1` para agenda, `vet1` para a sessão do dono, `vet2` para o papel veterinário, `vendas1` para vendas e `administracao` para a gestão de PINs. Abra as sessões em perfis de navegador separados. O manual registra os comandos e a separação das instâncias. [Manual de manutenção](MANUAL_DE_MANUTENCAO.md)
