# Plano: Colaboradores, Meu perfil e agente (confirmado em 03/12/2026)

## Regras de execução
- Testes só no final de tudo. Revisão (reviewer) só depois dos testes e só se houver erro ou discrepância.
- Tudo novo em React. Blades ficam como estão (limpeza planejada depois).
- Git é do Lucas.

## Decisões
- Administrador continua sem chat. Dono e Administração controlam colaboradores pela tela, com as travas atuais (ninguém altera a própria conta nem a do dono; conta de Administrador só o dono).
- Ficha: escolher se é supervisor (sim/não) e, se for, qual setor. PIN só para supervisor (o dono já autoriza tudo). Mudar apaga o PIN (confirmar antes).
- Inativo não entra. Para voltar: reativar e gerar senha temporária.
- Chat (só o dono gerencia): senha de login digitada no card (nunca vai à IA); código gerado pelo servidor aparece uma vez no card, com "Já anotei"; fora de conversa, histórico e auditoria.
- Meu perfil: acesso clicando no bloco do avatar, canto inferior esquerdo.
- Futuro (fora de escopo): sistema do Administrador (ADM, RH, contabilidade, fiscal, contratação, demissão), módulo novo do HarasVet, sem reaproveitar o código contábil legado.

## Fase 1: tela Colaboradores
- [x] Lista: ID, nome, e-mail, setor, supervisor, Ativo/Inativo; busca e filtros (papel; ativos/arquivados/excluídos)
- [x] Ficha abaixo da linha, uma por vez; ações, senha, erros e códigos dentro dela; aviso se houver alteração não salva
- [x] Novo colaborador abre abaixo do botão
- [x] Ao reativar, oferecer "Gerar senha temporária"
- [x] Caixa "Já anotei": fundo neutro, borda na cor da marca, atenção só na frase do aviso
- [x] Rota /colaboradores (/supervisao redireciona); menu e links; rotas JSON /supervisao/* mantidas
- [x] Tela inicial do Administrador com aviso "Em desenvolvimento" e atalho

## Fase 2: Meu perfil (todos)
- [x] /perfil aberto pelo avatar; editar nome, telefone, foto (JPG/PNG até 2 MB, regravada com GD, disco privado)
- [x] Só leitura: e-mail, papel, CRMV, setor, status
- [x] Trocar a própria senha (atual + nova 2x, mínimo 8), encerra outras sessões; auditoria sem senha, telefone mascarado
- [x] Migration: users.telefone, users.avatar

## Fase 3: senha temporária
- [x] Coluna (padrão false), marcada ao cadastrar/gerar senha; bloqueia tudo (inclusive /agente) até trocar

## Fase 4: agente
- [ ] Tools do dono: listar/buscar, editar, ativar, desativar, supervisor, arquivar, desarquivar, excluir, restaurar, apagar de vez (EquipeService/SupervisaoService)
- [ ] Cadastro, senha temporária e PIN: card com senha de login e "Já anotei"
- [ ] Todos que usam o agente: ver/alterar o próprio nome e telefone

## Fechamento
- [ ] Suíte completa; revisão se houver falha; decisões; texto sugerido para o CLAUDE.md

## Estado em 03/12 (fim da sessão na escola)
- Fases 1, 2 e 3 implementadas; build ok; migrations rodadas na máquina da escola. Sem testes e sem revisão.
- Falta conferir no navegador (visual e cliques).
- Falta: fase 4 inteira e o fechamento. SupervisaoReactTest ainda espera o componente 'Supervisao' em /supervisao (vai falhar até ser atualizado).
- Em casa: commit/push aqui, git pull lá e rodar o instalar.bat (migrations, gd e build).
