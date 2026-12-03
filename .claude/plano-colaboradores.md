# Colaboradores, Meu perfil e agente: o que falta (anotações de 03/12/2026)

## Regras de execução
- Testes só no final de tudo. Revisão só depois dos testes e só se houver erro ou discrepância.
- Tudo novo em React. Blades ficam como estão (limpeza depois).
- Git é do Lucas. Mensagem de commit sem Co-Authored-By.
- Replanejamento visual: mostrar o desenho e esperar o ok antes de mexer.

## Feito (sem testes nem revisão)
- Fase 1: tela Colaboradores (lista, filtros, ficha na linha, supervisor sim/não + setor, PIN, senha temporária, arquivar, excluir, "Já anotei"), rota /colaboradores, tela inicial da Administração "Em desenvolvimento".
- Fase 2: Meu perfil pelo avatar (nome, telefone, foto, senha).
- Fase 3: troca obrigatória da senha temporária.
- Migrations rodadas na escola; `gd` no instalar.bat.

## 1. Redesenhar a ficha (próximo passo)
Problema: a ficha se mistura com a tabela, cansa a vista; no tema escuro não se vê onde começa e onde acaba. A linha sob o mouse fica igual à linha aberta.
Proposta a aprovar:
- Ficha aberta vira um cartão destacado: a linha da pessoa é o cabeçalho, com borda de 2px na cor da marca em volta de tudo, sombra e espaço (16px) antes e depois, separando das outras linhas.
- Fundo da ficha diferente do fundo da tabela, com cada seção (Dados, Supervisão, Acesso) em um bloco próprio e título visível.
- Contraste conferido nos dois temas, claro e escuro.
- Linha sob o mouse com realce discreto, diferente da linha aberta.
- Enquanto uma ficha está aberta, as outras linhas ficam menos destacadas.
- Ajustar alinhamentos: botões "Salvar dados" e "Gerar senha temporária" soltos à direita; campos esticados demais.
- Alternativa a comparar: ficha em painel lateral ou janela no meio da tela (separação total, mas deixa de abrir "dentro da lista").

## 2. Conferir no navegador
- Salvar dados, supervisão, PIN, senha temporária, cadastro novo, arquivados e excluídos.
- Troca de senha no perfil; foto no avatar; celular.
- Tela inicial da Administração (a senha de demonstração foi recusada para `administracao`; ver Desktop\anotacoes.md na escola ou redefinir pela tela como dono).

## 3. Fase 4: agente
- Tools do dono: listar/buscar, editar, ativar, desativar, supervisor, arquivar, desarquivar, excluir, restaurar, apagar de vez (reusar EquipeService e SupervisaoService).
- Cadastro, senha temporária e PIN: card com a senha de login (nunca vai à IA); código aparece uma vez no card, com "Já anotei"; fora de conversa, histórico e auditoria.
- Todos que usam o agente: ver e alterar o próprio nome e telefone. Foto e senha só no perfil.
- Administrador continua sem agente.

## 4. Fechamento
- Atualizar testes: SupervisaoReactTest (componente e URL antigos), menu/redirecionamento em React, testes que criam colaborador ou redefinem senha e depois usam a conta.
- Suíte completa; revisão só se houver falha.
- Texto para o CLAUDE.md: Colaboradores, Meu perfil, troca obrigatória (RF10), tela da Administração.

## Futuro (fora de escopo)
Sistema da Administração (ADM, RH, contabilidade, fiscal, contratação, demissão), com agente próprio; módulo novo do HarasVet, sem reaproveitar o código contábil legado.

## Em casa
git pull (SENTINEL e memoria-claude) e rodar o instalar.bat (migrations, gd, build).
