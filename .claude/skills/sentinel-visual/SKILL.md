---
name: sentinel-visual
description: Padrão visual do Sentinel (paleta, tipografia, logo, borda por risco, segurar para confirmar, estados, movimento e acessibilidade). Use sempre que criar ou alterar React, CSS, Tailwind ou JS de interface do Sentinel.
---

# Padrão visual do Sentinel

Referência do que o front usa hoje, não uma lista de proibições (Lucas, 09/12): para deixar a interface mais amigável, pode mudar e atualizar este arquivo.

## 1. As duas zonas

| Zona | Onde | Fundo |
|---|---|---|
| **Vitrine** | antes do login | escuro, com o farol 3D |
| **Bancada** | login, `/agente` e tudo depois do login | **escuro por padrão** (tema claro opcional) |

O front é React. O Blade, com fundo creme, foi descartado (Lucas, 09/12).

## 2. Tokens de cor

A fonte é `resources/js/react/tema.css`: `html[data-tema="escuro"]` (padrão) e `html[data-tema]` (claro). Use as variáveis; não repita os valores aqui.

| Token | Uso | Escuro |
|---|---|---|
| `--cor-fundo` | fundo da tela | `#0A0E13` |
| `--cor-superficie` / `-suave` | cartões, painéis | `#121821` / `#1A2230` |
| `--cor-texto` / `-suave` | texto; `-suave` é a borda de risco neutro | `#E6ECF2` / `#8A97A5` |
| `--cor-borda` / `--cor-borda-campo` | divisórias / contorno de campo | `#223040` / `#5E7084` |
| `--cor-marca` | destaque (azul do farol) | `#A8C8E6` |
| `--cor-sucesso`, `--cor-atencao`, `--cor-erro`, `--cor-info` | estados, com a `-faixa` de fundo | |

Os nomes antigos (`creme`, `tinta`, `tinta-2`, `aco`, `aviso`) ainda existem no CSS como apelidos desses tokens; abaixo, `aviso` é `--cor-atencao` e `tinta-2` é `--cor-texto-suave`.

Como se usa:
- Destaque principal: o azul do farol.
- Cor de estado **sempre** acompanhada de texto ou ícone (nunca só a cor).
- Texto de estado usa a cor cheia; fundo de mensagem usa a `-faixa`. Meta de contraste: WCAG AA.

## 3. Tipografia

- Títulos: `Sora` 300/400. Corpo: `IBM Plex Sans` 400/500. Números, códigos, CNPJ e horários: `IBM Plex Mono` com `font-variant-numeric: tabular-nums`.
- Fallback: `"Segoe UI", system-ui, sans-serif` (a tela funciona sem a fonte carregar).
- Meta de leitura: corpo com 16px, resto a partir de 15px; rótulos em mono com 12px.

## 4. Logo e ícones

- Símbolo: **farol com um único facho apontando para a direita** (arquivos em `public/marca/`).
- Fundo escuro: corpo na cor da marca, janela clara. Tema claro: corpo na cor do texto, facho azul.
- 16px: só a torre com a janela acesa, sem facho. A partir de 32px: facho curto.
- Loader: farol 2D com a luz girando na lanterna (vale na vitrine e no carregamento inicial).

## 5. Sinalização de risco (bancada)

Todo card de ação do agente tem borda de 2px com a cor do risco:

| Risco | Tools | Borda |
|---|---|---|
| Leitura | `consultar_*` | `tinta-2` |
| Escrita | `criar_*`, `atualizar_*`, `restaurar_*` e as ações da clínica (agendar, cobrar, vender...) | `aviso` |
| Exclusão | `excluir_*`, `excluir_definitivo_*` (lixeira) | `erro` |

Tool nova entra na linha do seu efeito, não do seu nome.

A borda é o sinal de risco.

## 6. Confirmação: segurar para confirmar

- **Segurar o botão por 2 s** nas ações destrutivas: excluir (lixeira e de vez), cancelar cobrança, estornar, conciliação em lote e cancelar agendamento. As demais escritas confirmam com **um clique**. É gesto visual: o servidor não tem janela de tempo.
- Funciona com mouse, toque e teclado (Espaço/Enter segurados). Soltar antes do fim cancela o preenchimento e mostra "Nada foi gravado".
- O botão de segurar usa a cor do risco da ação (`aviso` ou `erro`). O **Cancelar** é neutro (contorno `tinta-2`) e cancela com um clique.
- **Excluir é direto** (Lucas, 08/12): segurar já é a confirmação. Se há impedimento, o botão fica apagado (`Botao` com `bloqueado="motivo"`); ao clicar, treme, pisca e mostra o motivo. Feito em Clientes, pets e Despesas; falta nas outras telas.
- O card mostra em texto o que vai acontecer (ação + dados principais) antes de o usuário segurar.
- O servidor aceita a confirmação (token de uso único) sem prazo e sem espera mínima (29/11: a proposta fica guardada até confirmar, cancelar ou apagar, e volta como card ao recarregar). Se o estado mudou (preço, estoque...), o card **não some calado**: mostra a recusa e segue aberto. PIN errado: erro no próprio campo (borda `erro`, texto junto ao campo), sem fechar o card.

## 6b. Telas de cadastro e fichas (decisões do Lucas, 07/12) — React

- **Padrão das telas: `cad-*`** (criado pelo Matheus): `page-header cad-cabecalho` com o botão de ação no canto (`cad-novo` + `IconeCadastro`), filtros em `painel cad-filtros`, `cad-resumo` (título + contagem), tabela `cad-tabela` com selos `cad-selo` (`cad-sucesso`, `cad-atencao`), vazio `cad-vazio`, ações compactas (`AcoesCadastro`). Tela nova parte desse padrão.
- **Ficha em cartão** (Colaboradores, Clientes e pets): abre **dentro da linha**, cartão destacado (borda de 2 px na cor da marca, sombra, 16 px de respiro); cada bloco com fundo e título próprios; borda lateral de risco só nos blocos que geram credencial (`ficha-bloco--escrita`). Um **SALVAR** só (texto `SALVAR`), **sem caixa nem mensagem em volta**: apagado sem alteração e **pulsando** (`botao--pendente`, brilho de cometa em laço de 1,6 s; parado com `prefers-reduced-motion`) enquanto há algo a salvar; apagado também durante a confirmação de excluir/arquivar.
- **Linha de baixo da ficha:** SALVAR na ponta esquerda; na direita, Arquivar e Excluir (botões, sem caixa). Em Clientes e pets, Excluir é o próprio "Segure para excluir"; em Colaboradores ainda abre "Segure para excluir" ou "Cancelar" (a passar para o direto). Arquivar abre a confirmação porque pede o motivo.
- **Fichas afiliadas** (Clientes): a ficha do cliente carrega as dos pets; **um SALVAR para tudo**, que grava tutor e depois cada pet alterado, em sequência, e diz o que já gravou se um passo falhar. A proposta do agente só nasce **ao salvar** (`gravarCadastro`: formulário + confirmar na mesma ação): abrir uma ficha não deixa card pendurado no chat.
- **Código gerado (PIN, senha temporária)** aparece **dentro do quadro de onde saiu**, uma vez, com "Já anotei" (nunca no histórico nem na auditoria). **Selo de supervisor:** escudo azul à direita do nome (cor do farol), com "cargo · supervisor setor" na linha de baixo.
- **Loader:** só o farol, sem caixa nem fundo (`CaixaCarregando`).

## 7. Mensagens e estados

- Resposta com sucesso: faixa `sucesso-faixa`, texto `sucesso`.
- Campo `aviso` do JSON (ex.: o agente pediu mais de uma ação e só a primeira foi feita): faixa `aviso-faixa`, texto `aviso`, exibido junto de qualquer tipo de resposta.
- Erro: faixa `erro-faixa`, texto `erro`, com a mensagem em português e o que o usuário pode fazer.
- Carregamento na bancada: texto de estado ("Consultando…") mais uma barra fina (1px, `aco`), ou o farol (`CaixaCarregando`).
- Mensagem crítica **não some sozinha**. Some quando o usuário age.

## 8. Movimento

- Vitrine: página única em `/` (`resources/views/vitrine.blade.php` e `resources/js/vitrine.js`), com o "Entrar" levando para `/login`.
- O farol 3D (Three.js r128 via cdnjs) gira com a rolagem: descer gira para um lado, subir volta, parado fica parado.
- Bancada: animação à vontade quando ajuda a entender ou a responder ao usuário (ex.: o botão bloqueado que treme).
- Com `prefers-reduced-motion: reduce`, desligar giro, loader, tremor e rolagem suave.

## 9. Acessibilidade (metas)

- Estado nunca comunicado só por animação ou só por cor.
- Nada depende de hover.
- Área de toque mínima de 44×44px.
- Foco visível em tudo que é clicável: `outline: 2px solid` na cor de destaque da zona, com `outline-offset`.
- Mensagens do agente em região `aria-live`.
- Largura de 360px sem rolagem horizontal (tabelas largas rolam dentro do próprio contêiner).

## 10. A IA não gera HTML

A interface monta componentes que já existem a partir do JSON do agente (segurança, não estilo).

## 11. Autorrevisão antes de entregar

- [ ] Cores pelos tokens do `tema.css`, conferidas no escuro e no claro.
- [ ] Borda de risco certa em cada tipo de card.
- [ ] Segurar funciona com mouse, toque e teclado; Cancelar é neutro.
- [ ] Clique simples (ações não destrutivas): o 2º clique de um duplo clique não confirma.
- [ ] `aviso` aparece quando vem no JSON.
- [ ] `prefers-reduced-motion` respeitado.
- [ ] Testado em 360px e em 1280px.
- [ ] Foco visível navegando só com Tab.
