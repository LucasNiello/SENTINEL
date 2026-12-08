# Como retomar (sessão de 08/12/2026, parada às 16:15)

Leia primeiro o `RELATORIO.md` desta pasta. Esta folha guarda o que a sessão sabia e que não está no relatório.

## Estado do repositório

- **Branch:** `Manveru`, com push feito.
- **Commits do dia:**
  - `a7791bc`: Minha agenda e filtro por profissional.
  - `c293219`: assinatura do prontuário em janela, com o CRMV vindo do perfil.
  - `4c41b59`: Agenda com coluna ID, busca por pet, tutor ou ID e filtro automático.
  - `8ee18f9`: esta revisão.
- **Testes:** a última suíte completa foi em 07/12, com 1685 de 1695.
- **Testes do bloco da Agenda:** 221 rodados, 219 passaram. As 2 falhas já eram conhecidas:
  - `TelasDeLeituraDaClinicaTest::test_veterinario_ve_as_cobrancas_mas_nao_recebe_cancela_nem_estorna` está desatualizado: desde 08/12 o veterinário cobra e recebe.
  - `IsolamentoDeTenantTest::test_nenhum_metodo_publico_ficou_sem_caso`: faltam casos para os 4 métodos de catálogo e para `CobrancaService::semCobranca`.
- **Outras falhas conhecidas:** em `ProntuarioCobrancaTest` aparece "já tem uma cobrança", provavelmente por causa da cobrança gerada na assinatura. Em `ToolsDeAtendimentoDaClinicaTest`, o campo `documento` falha desde 07/12.

## Próximos passos da revisão de UI e UX

1. **Subir o sistema.**
   - Rode `php artisan serve`. O front é React (`SENTINEL_FRONT=react`).
   - Antes, rode `npm run build`: a pasta `public/build` não vai para o git.
2. **Capturar as telas.**
   - Rode `node captura.mjs <pasta-temporária> vet1 vet2 recepcao1 estetica1 vendas1`.
   - O script grava os prints em `prints/` e lê a `DEMO_SENHA` do `.env`, sem imprimir a senha.
   - Variáveis opcionais: `SEMANON=1` pula as telas sem login, `SEMEXTRAS=1` pula ficha, prontuário e outras telas extras, e `SOEXTRAS=1` captura só essas telas extras.
   - Se os ids mudarem no outro banco, ajuste no script os ids do pet 5, do tutor 1 e do prontuário 1.
3. **Ler os prints que faltam.**
   - Agente das outras contas, telas em 360 dos outros perfis, Perfil, Tutor e Painel em 360.
4. **Entrar na conta `administracao`.**
   - Ela não entrou com a `DEMO_SENHA`. Quem digita a senha atual é o Lucas.
5. **Telas que só abrem com clique: fotografar e cancelar, sem salvar.**
   - Ficha em cartão de Colaboradores e de Clientes.
   - Cards do chat: agendar, receber, cobrar.
   - Janelas de PIN e de assinatura.
   - Recibo.
6. **Percorrer uma tarefa completa por perfil, contando os cliques.**
   - Veterinário: Minha agenda, prontuário, assinar, cobrança.
   - Recepção: cadastro, agendar, receber.
   - Vendedor: venda e recibo.
   - Dono: Painel, Resultados, Colaboradores.
   - Administração: PIN.
7. **Fechar o relatório e escolher os blocos de correção.**
   - Ordem sugerida: B1 e B2, os textos de C3, o filtro padronizado (P1) e os ícones com texto (C1).

**Cuidados:**
- Só leitura.
- Cada tela aberta grava uma linha na auditoria local.
- A rota `telas-clinica` aceita no máximo 60 acessos por minuto.
- Entrar e sair das contas cancela as propostas abertas nelas.

## Pendências fora da revisão (aguardam decisão do Lucas, nada começado)

- **Desconto em cobrança.** O problema relatado foi "não consigo editar desconto". O que se apurou:
  - A cobrança #37 já estava paga, e cobrança paga não se edita.
  - Na linha "a receber", o ícone é só Receber; o Editar fica no painel lateral, aberto ao clicar na linha.
  - O papel `veterinario` não edita.
  - Desconto acima de 10% pede PIN.
- **Opções para o desconto:** (A) pôr o ícone Editar ao lado de Receber na linha, que é a recomendada, e/ou (B) deixar o veterinário editar e dar desconto.
- **Mensagem "CRMV ou senha inválidos"** (`ProntuarioController`, perto da linha 417). Pode virar "Senha incorreta", já que o CRMV vem do perfil. Antes de mudar, procure essa frase nos testes.
- **Agenda, ajuste pequeno.** Ao voltar para "Minha agenda", o setor e o profissional escolhidos antes ficam guardados e reaparecem na busca seguinte.
- **Opcional:** filtro automático em Cobranças e Vendas, que é o P1 do relatório.
- **Opcional:** coluna com o ID do agendamento na tabela de Cobranças.
- **Já sinalizado, sem pedido:**
  - O card de edição de Colaboradores pode sofrer com o preenchimento automático do navegador.
  - O card de CRMV do chat (cirurgia e internação) tem o mesmo leiaute antigo.
  - Colaboradores mostra campo de senha na edição, mas o CLAUDE.md diz que editar não pede senha.
  - O dono sem CRMV pode receber agendamentos, mas não tem a aba "Minha agenda".
