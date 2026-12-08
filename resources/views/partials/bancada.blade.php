{{-- Bancada compartilhada (B3): estilos, popup e o JS das tabelas e do card de confirmação (Revisar → Confirmar; segurar só nas destrutivas).
     Usada pelas telas Agente, Cadastros e Lixeira. Cada tela tem o próprio #historico e marca com data-foco
     o elemento que recebe o foco quando um popup de erro é fechado. --}}


<div id="status-anuncio" class="sr-only" aria-live="assertive"></div>

{{-- Toast (23/11): resultado da operação no canto inferior direito, sem fundo escurecido e sem bloquear a tela. Duas regiões
     vivas permanentes (o leitor de tela anuncia o que entra nelas): status (educado) para sucesso/cancelamento/aviso e
     alert só para erro. Um único componente, mostrarPopup(estado, texto). --}}
<div id="toasts">
    <div id="toast-status" role="status" aria-live="polite"></div>
    <div id="toast-alerta" role="alert"></div>
</div>

<script>
        const csrfToken = document.querySelector('meta[name="csrf-token"]').content;
        const historico = document.getElementById('historico');
        const statusAnuncio = document.getElementById('status-anuncio');
        const regiaoToastStatus = document.getElementById('toast-status');
        const regiaoToastAlerta = document.getElementById('toast-alerta');

        // Decisão B (13/11): segurar 2 s é só gesto visual, nas ações destrutivas (o /agente/revisar manda "segurar").
        // As demais escritas confirmam com um clique. O servidor não tem mais janela de 2 a 12 s.
        const DURACAO_HOLD_MS = 2000;
        // Clique no Confirmar logo depois de ele aparecer (no lugar do Revisar) é ignorado: evita duplo clique virar gravação.
        const ESPERA_CLIQUE_MS = 400;
        // Prazo da proposta (rascunho e token dela), contado desde a proposta (PRAZO_RASCUNHO_S no servidor).
        const PRAZO_RASCUNHO_MS = 300000;
        const RISCOS = ['leitura', 'escrita', 'exclusao'];

        // Limpa antes de gravar: o mesmo texto repetido (ex.: dois Editar seguidos) não muda o DOM
        // e o leitor de tela não o relê.
        function anunciar(texto) {
            statusAnuncio.textContent = '';
            setTimeout(() => { statusAnuncio.textContent = texto; }, 50);
        }

        // Depois de fechar um popup de erro, o foco volta ao campo principal da tela (marcado com data-foco).
        function focarPagina() {
            const alvo = document.querySelector('[data-foco]');
            if (alvo) alvo.focus();
        }

        // A3/B3 (RF02): baixa a tabela em CSV. O corpo leva só o id da consulta; o servidor a refaz
        // com o RBAC, o tenant e a máscara de agora.
        async function exportarTabela(consulta, botao) {
            botao.disabled = true;
            try {
                const resp = await fetch('/agente/exportar', {
                    method: 'POST',
                    headers: { 'Content-Type': 'application/json', 'Accept': 'application/json', 'X-CSRF-TOKEN': csrfToken },
                    body: JSON.stringify({ consulta }),
                });
                if (resp.status === 401 || resp.status === 419) {
                    window.location.href = '/login';
                    return;
                }
                if (!resp.ok) {
                    const dados = await resp.json().catch(() => ({}));
                    adicionarMensagem(dados.mensagem || 'Não consegui exportar essa tabela agora. Tenta de novo?', 'msg--erro');
                    return;
                }
                const nome = (resp.headers.get('Content-Disposition') || '').match(/filename="([^"]+)"/);
                const url = URL.createObjectURL(await resp.blob());
                const link = document.createElement('a');
                link.href = url;
                link.download = nome ? nome[1] : 'consulta.csv';
                document.body.appendChild(link);
                link.click();
                link.remove();
                URL.revokeObjectURL(url);
                anunciar('planilha baixada');
            } catch (e) {
                adicionarMensagem('Não consegui falar com o servidor agora. Tenta de novo daqui a pouco?', 'msg--erro');
            } finally {
                botao.disabled = false;
            }
        }

        function adicionarMensagem(texto, classe) {
            // 25/11: erro e negação fora do chat viram TOAST (topo, centralizado), nunca um bloco na lista da tela. No chat do agente
            // a mensagem continua na conversa (é o histórico dele).
            if (classe === 'msg--erro' && !document.querySelector('.agent-workspace')) {
                popupErro(texto);
                return;
            }
            const div = document.createElement('div');
            div.className = 'msg ' + classe;
            const speaker = document.createElement('span');
            speaker.className = 'msg__speaker';
            speaker.textContent = classe === 'msg--usuario' ? 'Você' : classe === 'msg--erro' ? 'Atenção' : 'Sentinel';
            const content = document.createElement('span');
            content.textContent = texto;
            div.append(speaker, content);
            historico.appendChild(div);
        }

        // Campo "aviso" do JSON (ex.: só o primeiro de vários pedidos foi atendido). Texto + cor, nunca só a cor.
        function adicionarAviso(texto) {
            adicionarMensagem(texto, 'msg--agente');
        }


        // As colunas vêm do servidor (catálogo de tools); textContent evita XSS com dados gravados no banco.
        // "editar" (RF02): nome da tool de atualizar; cada linha ganha um botão que abre o formulário sem IA.
        // Linha com "acao" própria (Bloco 4, lixeira): {tool, rotulo} só daquela linha, já filtrada pelo papel no servidor.
        // "exportar": id da consulta guardada no servidor (A3); com ele, a tabela ganha o botão Exportar.
        // 25/11 ("selecao"): lista com CHECKBOX para o usuário marcar quais registros cancelar (cancelar agendamentos em lote).
        // Nada é gravado ao marcar: o botão (segurar 2 s) envia só os marcados, e o servidor só aceita ids que estavam na lista.
        // Segurar para confirmar com mouse, toque e caneta (Pointer Events). A captura do ponteiro faz o soltar valer em qualquer
        // lugar da tela, então o gesto nunca fica "preso"; o toque longo não abre o menu do navegador. Teclado: cada botão trata o seu.
        function ligarGestoDeSegurar(botao, iniciar, soltar) {
            botao.addEventListener('pointerdown', (e) => {
                if (e.pointerType === 'mouse' && e.button !== 0) return;
                try { botao.setPointerCapture(e.pointerId); } catch (erro) { /* sem captura, o pointerleave cobre */ }
                iniciar();
            });
            ['pointerup', 'pointercancel', 'lostpointercapture', 'pointerleave', 'blur'].forEach((ev) => botao.addEventListener(ev, soltar));
            botao.addEventListener('contextmenu', (e) => e.preventDefault());
        }

        function montarSelecaoDeLinhas({ linhas, colunas, tbody, trCabecalho, selecao }) {
            const posStatus = colunas.indexOf('status');
            const posObs = colunas.indexOf('observacao');
            const caixas = [];
            const caixaGeral = document.createElement('input');
            caixaGeral.type = 'checkbox';
            caixaGeral.setAttribute('aria-label', 'Selecionar todos os agendamentos que podem ser cancelados');
            const thGeral = document.createElement('th');
            thGeral.scope = 'col';
            thGeral.className = 'selecao-celula';
            const rotuloGeral = document.createElement('label');
            rotuloGeral.appendChild(caixaGeral);
            thGeral.appendChild(rotuloGeral);
            trCabecalho.insertBefore(thGeral, trCabecalho.firstChild);

            Array.from(tbody.rows).forEach((tr, i) => {
                const l = linhas[i];
                const td = document.createElement('td');
                td.className = 'selecao-celula';
                const rotulo = document.createElement('label');
                const caixa = document.createElement('input');
                caixa.type = 'checkbox';
                caixa.className = 'selecao-caixa';
                caixa.value = String(l.id);
                caixa.disabled = l.bloqueado === true;
                // Leitor de tela: o que está sendo marcado (pet e horário), não só o número.
                caixa.setAttribute('aria-label', (caixa.disabled ? 'Não pode ser cancelado: ' : 'Selecionar para cancelar: ') + [l.pet, l.horario, 'agendamento ' + l.id].filter(Boolean).join(', '));
                rotulo.appendChild(caixa);
                td.appendChild(rotulo);
                tr.insertBefore(td, tr.firstChild);
                if (caixa.disabled) tr.classList.add('linha-bloqueada');
                caixas.push({ caixa, tr, l });
            });

            const barra = document.createElement('div');
            barra.className = 'selecao-barra';
            const aviso = document.createElement('p');
            aviso.className = 'selecao-aviso';
            aviso.setAttribute('role', 'status');
            const botao = document.createElement('button');
            botao.type = 'button';
            botao.className = 'btn-confirmar';
            const fill = document.createElement('span');
            fill.className = 'btn-confirmar__fill';
            const rotuloBotao = document.createElement('span');
            rotuloBotao.className = 'btn-confirmar__label';
            botao.append(fill, rotuloBotao);

            const marcados = () => caixas.filter((c) => c.caixa.checked && !c.caixa.disabled);
            let concluido = false;
            let segurando = false;
            function atualizar() {
                const n = marcados().length;
                const livres = caixas.filter((c) => !c.caixa.disabled);
                caixaGeral.checked = livres.length > 0 && livres.every((c) => c.caixa.checked);
                caixaGeral.disabled = concluido || livres.length === 0;
                botao.disabled = concluido || n === 0;
                if (!segurando) rotuloBotao.textContent = n === 0 ? 'Marque para cancelar' : 'Segure para cancelar ' + n + (n === 1 ? ' marcado' : ' marcados');
                aviso.textContent = concluido ? '' : (n === 0 ? 'Marque os agendamentos que você quer cancelar. Eu só cancelo o que estiver marcado, e só depois que você segurar o botão.'
                    : 'Confere a lista: vou cancelar só os ' + n + ' que você marcou. Segure o botão por 2 segundos para confirmar; se soltar antes, não faço nada.');
            }
            caixas.forEach((c) => c.caixa.addEventListener('change', atualizar));
            caixaGeral.addEventListener('change', () => { caixas.forEach((c) => { if (!c.caixa.disabled) c.caixa.checked = caixaGeral.checked; }); atualizar(); });

            async function enviar() {
                const escolhidos = marcados();
                if (!escolhidos.length) return;
                botao.disabled = true;
                rotuloBotao.textContent = 'Cancelando…';
                caixas.forEach((c) => { c.caixa.disabled = true; });
                caixaGeral.disabled = true;
                const reabrir = () => caixas.forEach((c) => { c.caixa.disabled = c.l.bloqueado === true; });
                try {
                    const resp = await fetch(selecao.url, {
                        method: 'POST',
                        headers: { 'Content-Type': 'application/json', 'Accept': 'application/json', 'X-CSRF-TOKEN': csrfToken },
                        body: JSON.stringify({ ids: escolhidos.map((c) => Number(c.caixa.value)) }),
                    });
                    if (resp.status === 401 || resp.status === 419) { window.location.href = '/login'; return; }
                    const dados = await resp.json().catch(() => ({}));
                    if (resp.ok && dados.tipo === 'resultado_escrita') {
                        concluido = true;
                        escolhidos.forEach((c) => {
                            c.tr.classList.add('linha-cancelada');
                            if (posStatus >= 0) c.tr.cells[posStatus + 1].textContent = 'cancelado';
                            if (posObs >= 0) c.tr.cells[posObs + 1].textContent = '';
                        });
                        caixas.forEach((c) => { c.caixa.disabled = true; });
                        atualizar();
                        mostrarPopup('sucesso', '✔ ' + (dados.mensagem || 'Cancelado'));
                        anunciar(dados.mensagem || 'cancelado');
                        document.dispatchEvent(new CustomEvent('sentinel:gravado', { detail: { tool: dados.tool || null, mensagem: dados.mensagem || '' } }));
                        return;
                    }
                    // Recusa (tudo ou nada): nada foi cancelado. Os itens que barraram ficam apontados na própria linha, desmarcados.
                    reabrir();
                    const erros = dados.erros && typeof dados.erros === 'object' ? dados.erros : {};
                    caixas.forEach((c) => {
                        const motivo = erros[String(c.l.id)];
                        if (!motivo) return;
                        c.caixa.checked = false;
                        c.tr.classList.add('linha--aviso');
                        if (posObs >= 0) c.tr.cells[posObs + 1].textContent = motivo;
                    });
                    atualizar();
                    popupErro(dados.mensagem || 'Não consegui cancelar agora, e não alterei nada. Tenta de novo?');
                } catch (e) {
                    reabrir();
                    atualizar();
                    popupErro('Não consegui falar com o servidor agora, e não alterei nada. Tenta de novo daqui a pouco?');
                }
            }

            // Segurar 2 s (decisão B): mouse, toque e teclado. Soltar antes do fim não envia nada.
            let inicioHold = 0;
            let rafId = null;
            function passo() {
                if (!segurando) return;
                const pct = Math.min(100, ((performance.now() - inicioHold) / DURACAO_HOLD_MS) * 100);
                fill.style.width = pct + '%';
                rotuloBotao.textContent = 'Segurando… ' + Math.floor(pct) + '%';
                if (pct >= 100) { segurando = false; botao.classList.remove('segurando'); fill.style.width = '0%'; enviar(); return; }
                rafId = requestAnimationFrame(passo);
            }
            function iniciar() {
                if (botao.disabled || segurando) return;
                segurando = true;
                inicioHold = performance.now();
                botao.classList.add('segurando');
                anunciar('segurando para cancelar');
                passo();
            }
            function soltar() {
                if (!segurando) return;
                segurando = false;
                if (rafId) cancelAnimationFrame(rafId);
                fill.style.width = '0%';
                botao.classList.remove('segurando');
                atualizar();
                aviso.textContent = 'Você soltou antes da hora, então não cancelei nada. Se quiser, é só segurar de novo até o botão encher.';
                anunciar('você soltou antes do fim, nada foi cancelado');
            }
            ligarGestoDeSegurar(botao, iniciar, soltar);
            botao.addEventListener('keydown', (e) => { if ((e.key === 'Enter' || e.key === ' ') && !e.repeat) { e.preventDefault(); iniciar(); } });
            botao.addEventListener('keyup', (e) => { if (e.key === 'Enter' || e.key === ' ') soltar(); });

            barra.append(aviso, botao);
            atualizar();

            return barra;
        }

        function adicionarTabela(linhas, colunasServidor, editar, exportar, selecao) {
            if (!linhas.length) {
                adicionarMensagem('Nenhum registro encontrado.', 'msg--agente');
                return;
            }
            const colunas = colunasServidor && colunasServidor.length ? colunasServidor : ['id', 'descricao', 'valor', 'status', 'data'];
            // P-B5 (caixa de entrada): a linha com "pedido" ganha "Pedir ao agente", só na tela que tem o chat.
            const temPedido = typeof window.pedirAoAgente === 'function' && linhas.some((l) => typeof l.pedido === 'string');
            // Front de 14/11 (F2): a tela pode dar um link por linha (Cadastros › Pets: a ficha do pet). Só navegação (GET).
            const linkDaLinha = typeof window.linkDaLinha === 'function' ? window.linkDaLinha : null;
            const temLink = !!linkDaLinha && linhas.some((l) => linkDaLinha(l));
            // 25/11: lista de "qual deles?" (botão "Escolher"): vira uma caixa de marcar à ESQUERDA da linha, antes do número. Marcar abre a ficha daquela linha.
            const escolherPorCaixa = !selecao && linhas.length > 0 && linhas.every((l) => l.acao && l.acao.tool && l.acao.rotulo === 'Escolher');
            const temAcao = !escolherPorCaixa && (editar || temPedido || temLink || linhas.some((l) => l.acao && l.acao.tool));
            const table = document.createElement('table');
            const thead = document.createElement('thead');
            const trCabecalho = document.createElement('tr');
            // Coluna de dinheiro em centavos (nome termina em _centavos): a tabela mostra "preco" em R$ 0,00, nunca "8000".
            const ehCentavos = (c) => c.endsWith('_centavos');
            const emReais = (v) => (v === null || v === undefined || v === '' || isNaN(Number(v))) ? (v ?? '')
                : 'R$ ' + (Number(v) / 100).toLocaleString('pt-BR', { minimumFractionDigits: 2, maximumFractionDigits: 2 });
            // O que a tabela mostra, em duas funções que a tabela e o botão Copiar compartilham (a cópia é o que está na tela).
            // Cabeçalho legível, regra única para qualquer coluna: "_" vira espaço e só a 1ª letra fica maiúscula
            // ("controla_estoque" → "Controla estoque"). Exceção pontual: preco_centavos é "Preço". As chaves no servidor
            // e no CSV não mudam.
            const tituloDaColuna = (c) => {
                if (c === 'preco_centavos') return 'Preço';
                const t = (ehCentavos(c) ? c.replace(/_centavos$/, '') : c).replace(/_/g, ' ');
                return t.charAt(0).toUpperCase() + t.slice(1);
            };
            // Booleano (controla_estoque, exige_receita…) aparece como Sim/Não, nunca "true"/"false".
            const textoDaCelula = (l, c) => ehCentavos(c) ? emReais(l[c]) : (typeof l[c] === 'boolean' ? (l[c] ? 'Sim' : 'Não') : (l[c] ?? ''));
            colunas.forEach(c => {
                const th = document.createElement('th');
                th.textContent = tituloDaColuna(c);
                th.scope = 'col';
                trCabecalho.appendChild(th);
            });
            if (temAcao) {
                const th = document.createElement('th');
                th.textContent = 'Ação';
                trCabecalho.appendChild(th);
            }
            const tbody = document.createElement('tbody');
            linhas.forEach(l => {
                const tr = document.createElement('tr');
                // Linha que pede atenção (ex.: estoque negativo): fundo de aviso; o texto vem na coluna "alerta".
                if (l.destaque === 'aviso') tr.className = 'linha--aviso';
                colunas.forEach(c => {
                    const td = document.createElement('td');
                    td.textContent = textoDaCelula(l, c);

                    tr.appendChild(td);
                });
                if (temAcao) {
                    const td = document.createElement('td');
                    const botao = document.createElement('button');
                    botao.type = 'button';
                    botao.className = 'btn-editar-linha';
                    if (l.acao && l.acao.tool) {
                        const acao = l.acao;
                        botao.textContent = acao.rotulo;
                        if (acao.tool.startsWith('excluir_definitivo_')) botao.classList.add('btn-danger');
                        botao.setAttribute('aria-label', acao.rotulo + ' o registro ' + l.id);
                        botao.addEventListener('click', () => abrirFormulario(acao.tool, l.id, botao));
                        td.appendChild(botao);
                    } else if (editar) {
                        botao.textContent = 'Editar';
                        botao.setAttribute('aria-label', 'Editar o registro ' + l.id);
                        botao.addEventListener('click', () => abrirFormulario(editar, l.id, botao));
                        td.appendChild(botao);
                    }
                    const destino = temLink ? linkDaLinha(l) : null;
                    if (destino) {
                        const link = document.createElement('a');
                        link.className = 'btn-ver link-linha';
                        link.href = destino.href;
                        link.textContent = destino.rotulo;
                        link.setAttribute('aria-label', destino.rotulo + ' do registro ' + l.id);
                        td.appendChild(link);
                    }
                    // O texto vira um pedido normal: o agente propõe e a escrita continua passando por Revisar e segurar.
                    if (temPedido && typeof l.pedido === 'string') {
                        const pedir = document.createElement('button');
                        pedir.type = 'button';
                        pedir.className = 'btn-editar-linha';
                        pedir.textContent = 'Pedir ao agente';
                        pedir.setAttribute('aria-label', 'Pedir ao agente o que a mensagem ' + l.id + ' pede');
                        pedir.addEventListener('click', () => window.pedirAoAgente(l.pedido));
                        td.appendChild(pedir);
                    }
                    tr.appendChild(td);
                }
                if (escolherPorCaixa) {
                    const td = document.createElement('td');
                    td.className = 'selecao-celula';
                    const rotulo = document.createElement('label');
                    const caixa = document.createElement('input');
                    caixa.type = 'checkbox';
                    caixa.className = 'selecao-caixa selecao-caixa--unica';
                    caixa.setAttribute('aria-label', 'Escolher este: ' + [l.pet, l.horario, 'registro ' + l.id].filter(Boolean).join(', '));
                    caixa.addEventListener('change', () => {
                        tr.classList.toggle('linha-escolhida', caixa.checked);
                        if (caixa.checked) abrirFormulario(l.acao.tool, l.id, caixa);
                    });
                    rotulo.appendChild(caixa);
                    td.appendChild(rotulo);
                    tr.insertBefore(td, tr.firstChild);
                }
                tbody.appendChild(tr);
            });
            if (escolherPorCaixa) {
                const th = document.createElement('th');
                th.scope = 'col';
                th.className = 'selecao-celula';
                th.setAttribute('aria-label', 'Marque o que você quer');
                trCabecalho.insertBefore(th, trCabecalho.firstChild);
            }
            // Lista com checkbox (cancelar em lote): a 1ª coluna vira a de marcar; a barra com o botão (segurar) vai depois da tabela.
            const barraSelecao = selecao && selecao.url ? montarSelecaoDeLinhas({ linhas, colunas, tbody, trCabecalho, selecao }) : null;
            thead.appendChild(trCabecalho);
            table.appendChild(thead);
            table.appendChild(tbody);
            // Tabela larga rola dentro do próprio contêiner, nunca a página (375 px; skill seção 9).
            const rolagem = document.createElement('div');
            rolagem.className = 'tabela-rolagem';
            rolagem.tabIndex = 0;
            rolagem.setAttribute('role', 'region');
            rolagem.setAttribute('aria-label', 'Resultado da consulta');
            rolagem.appendChild(table);
            const resumo = document.createElement('div');
            resumo.className = 'tabela-resumo';
            resumo.textContent = linhas.length + ' registro(s) encontrado(s)';
            historico.appendChild(resumo);
            historico.appendChild(rolagem);
            if (barraSelecao) historico.appendChild(barraSelecao);
            // Copiar (23/11): a tabela como está na tela, em TSV (cola no Excel/Sheets mantendo as colunas), com o cabeçalho
            // legível, Sim/Não e R$. Só o que já está mascarado na tela; sem rota, sem auditoria (cópia local). Em toda tabela
            // do chat e dos Cadastros, exportável ou não.
            const textoTsv = () => {
                const limpo = (v) => String(v).replace(/[\t\r\n]+/g, ' ');
                return [colunas.map((c) => limpo(tituloDaColuna(c))).join('\t'),
                    ...linhas.map((l) => colunas.map((c) => limpo(textoDaCelula(l, c))).join('\t'))].join('\n');
            };
            // O clipboard moderno só existe em contexto seguro (HTTPS, localhost, 127.0.0.1). Pelo IP da rede local (a demo
            // no celular), cai no plano B: campo de texto temporário + execCommand('copy').
            const copiarComPlanoB = (texto) => {
                const campo = document.createElement('textarea');
                campo.value = texto;
                campo.setAttribute('readonly', '');
                campo.style.position = 'fixed';
                campo.style.opacity = '0';
                document.body.appendChild(campo);
                campo.select();
                let ok = false;
                try { ok = document.execCommand('copy'); } catch (e) { ok = false; }
                document.body.removeChild(campo);
                return ok;
            };
            const copiarTabela = async () => {
                const texto = textoTsv();
                try {
                    if (navigator.clipboard && window.isSecureContext) {
                        await navigator.clipboard.writeText(texto);
                    } else if (!copiarComPlanoB(texto)) {
                        throw new Error('sem clipboard');
                    }
                    mostrarPopup('sucesso', 'Tabela copiada');
                } catch (e) {
                    // O clipboard moderno pode recusar (permissão); tenta o plano B antes de desistir.
                    if (copiarComPlanoB(texto)) mostrarPopup('sucesso', 'Tabela copiada');
                    else mostrarPopup('erro', 'Não consegui copiar. Use o Exportar CSV.');
                }
            };
            const acoesTabela = document.createElement('div');
            acoesTabela.className = 'tabela-acoes';
            const botaoCopiar = document.createElement('button');
            botaoCopiar.type = 'button';
            botaoCopiar.className = 'btn-exportar';
            botaoCopiar.textContent = 'Copiar';
            botaoCopiar.setAttribute('aria-label', 'Copiar a tabela');
            botaoCopiar.addEventListener('click', copiarTabela);
            acoesTabela.appendChild(botaoCopiar);
            if (exportar) {
                const botaoExportar = document.createElement('button');
                botaoExportar.type = 'button';
                botaoExportar.className = 'btn-exportar';
                botaoExportar.textContent = 'Exportar CSV';
                botaoExportar.addEventListener('click', () => exportarTabela(exportar, botaoExportar));
                acoesTabela.appendChild(botaoExportar);
            }
            historico.appendChild(acoesTabela);
        }

        // Toast (23/11): sucesso e cancelamento somem em 4 s, erro em 8 s; o "×" fecha qualquer um. Passar o mouse ou o
        // foco por cima pausa a contagem (quem lê devagar não perde o aviso). Sem animação (skill sentinel-visual §1:
        // bancada sem movimento), o que também respeita prefers-reduced-motion.
        const DURACAO_TOAST_MS = { sucesso: 4000, neutro: 4000, aviso: 4000, erro: 8000 };
        let timerPopup = null;

        function fecharPopup() {
            clearTimeout(timerPopup);
            regiaoToastStatus.replaceChildren();
            regiaoToastAlerta.replaceChildren();
        }

        // textContent: a mensagem pode vir do servidor, nunca vira HTML. Um toast por vez: o novo substitui o anterior.
        // Só o erro vai para a região role="alert"; os demais, para role="status".
        function mostrarPopup(estado, texto) {
            fecharPopup();
            const duracao = DURACAO_TOAST_MS[estado] ?? DURACAO_TOAST_MS.sucesso;
            const toast = document.createElement('div');
            toast.className = 'toast toast--' + estado;
            const corpo = document.createElement('span');
            corpo.className = 'toast__texto';
            corpo.textContent = texto;
            const fechar = document.createElement('button');
            fechar.type = 'button';
            fechar.className = 'toast__fechar';
            fechar.textContent = '×';
            fechar.setAttribute('aria-label', 'Fechar aviso');
            fechar.addEventListener('click', fecharPopup);
            toast.appendChild(corpo);
            toast.appendChild(fechar);
            const iniciar = () => {
                clearTimeout(timerPopup);
                timerPopup = setTimeout(fecharPopup, duracao);
            };
            toast.addEventListener('mouseenter', () => clearTimeout(timerPopup));
            toast.addEventListener('focusin', () => clearTimeout(timerPopup));
            toast.addEventListener('mouseleave', iniciar);
            toast.addEventListener('focusout', iniciar);
            // Esc fecha o toast quando o foco está nele (o toast não toma o foco nem bloqueia o resto da tela).
            toast.addEventListener('keydown', (e) => {
                if (e.key === 'Escape') {
                    fecharPopup();
                    focarPagina();
                }
            });
            (estado === 'erro' ? regiaoToastAlerta : regiaoToastStatus).appendChild(toast);
            iniciar();
        }

        // Cancelar e fim de prazo: o servidor tira a proposta da sessão e audita o desfecho. Se foi
        // cancelado ou expirado, quem decide é ele, pelo horário da proposta. Sem rede, a proposta
        // vence na sessão e a varredura do servidor a audita como expirada na requisição seguinte.
        // corpo: { token } na etapa de segurar, { proposta } ainda no formulário.
        function encerrarSemGravar(corpo) {
            fetch('/agente/cancelar', {
                method: 'POST',
                headers: {
                    'Content-Type': 'application/json',
                    'Accept': 'application/json',
                    'X-CSRF-TOKEN': csrfToken,
                },
                body: JSON.stringify(corpo),
                keepalive: true,
            }).catch(() => {});
        }

        // RF02 / Bloco 3: abre o formulário de atualizar sem chamar a IA. O card segue o fluxo de sempre
        // (Revisar → segurar); o servidor aplica RBAC e tenant e acha o registro pelo id.
        async function abrirFormulario(tool, id, botao) {
            if (botao) botao.disabled = true;
            try {
                const resp = await fetch('/agente/formulario', {
                    method: 'POST',
                    headers: { 'Content-Type': 'application/json', 'Accept': 'application/json', 'X-CSRF-TOKEN': csrfToken },
                    body: JSON.stringify({ tool, id }),
                });
                if (resp.status === 401 || resp.status === 419) {
                    window.location.href = '/login';
                    return;
                }
                const dados = await resp.json().catch(() => ({}));
                if (resp.ok && dados.tipo === 'confirmacao_pendente') {
                    renderizarConfirmacaoPendente(dados);
                } else {
                    adicionarMensagem(dados.mensagem || 'Não consegui abrir esse formulário.', 'msg--erro');
                }
            } catch (e) {
                adicionarMensagem('Não consegui falar com o servidor agora. Tenta de novo daqui a pouco?', 'msg--erro');
            } finally {
                if (botao) botao.disabled = false;
            }
        }

        function popupConfirmado() {
            mostrarPopup('sucesso', '✔ Feito!');
            anunciar('confirmado');
        }
        function popupCancelado() {
            mostrarPopup('neutro', '✕ Tudo bem, cancelei. Não alterei nada.');
            anunciar('cancelado, nada foi gravado');
        }
        function popupErro(mensagem) {
            mostrarPopup('erro', '✕ ' + (mensagem || 'Erro ao confirmar — tente novamente'));
            anunciar(mensagem || 'erro ao confirmar');
        }

        let contadorCards = 0;

        function paragrafo(classe, id, texto) {
            const p = document.createElement('p');
            p.className = classe;
            p.id = id;
            p.textContent = texto;
            return p;
        }

        // RF04: um campo do formulário, descrito pelo servidor a partir das regras da tool.
        // Tudo por createElement/textContent: o servidor nunca manda HTML.
        function montarCampo(campo, prefixo) {
            const id = prefixo + '-' + campo.nome;
            const bloco = document.createElement('div');
            bloco.className = 'campo';
            bloco.dataset.campo = campo.nome;

            const rotulo = document.createElement('label');
            rotulo.htmlFor = id;
            rotulo.textContent = campo.rotulo;
            const marca = document.createElement('span');
            marca.className = 'campo-obrigatorio';
            marca.textContent = ' (obrigatório)';
            marca.hidden = !campo.obrigatorio;
            rotulo.appendChild(marca);
            bloco.appendChild(rotulo);

            let entrada;
            if (campo.tipo === 'opcoes' || campo.tipo === 'referencia') {
                entrada = document.createElement('select');
                const nenhuma = document.createElement('option');
                nenhuma.value = '';
                nenhuma.textContent = '— escolha —';
                entrada.appendChild(nenhuma);
                (campo.opcoes || []).forEach((opcao) => {
                    const item = document.createElement('option');
                    item.value = String(opcao.valor);
                    item.textContent = opcao.rotulo;
                    entrada.appendChild(item);
                });
            } else {
                entrada = document.createElement('input');
                entrada.type = { email: 'email', data: 'date' }[campo.tipo] || 'text';
                if (campo.tipo === 'numero') {
                    // Texto com teclado numérico, não type=number: lá "4.567,89" vira vazio calado e, num
                    // campo sensível, vazio = manter. Como texto, chega ao servidor e volta com a frase do erro.
                    entrada.inputMode = campo.inteiro ? 'numeric' : 'decimal';
                } else if (campo.max !== undefined) {
                    entrada.maxLength = campo.max;
                }
            }
            entrada.id = id;
            entrada.name = campo.nome;
            // Campo sensível (CPF, salário, documento): o servidor só manda a máscara. O campo fica vazio, e vazio = manter.
            if (!campo.sensivel && campo.valor !== null && campo.valor !== undefined) entrada.value = String(campo.valor);
            bloco.appendChild(entrada);

            const descricoes = [];
            if (campo.sensivel) {
                // Com erro, manter repetiria o mesmo erro: aí só resta digitar de novo.
                const texto = campo.erro ? 'Digite o valor de novo.'
                    : !campo.informado ? 'Não informado.'
                    : campo.valor ? 'Informado: ' + campo.valor + '. Deixe em branco para manter.'
                    : 'Informado (oculto por segurança). Deixe em branco para manter.';
                bloco.appendChild(paragrafo('campo-info', id + '-info', texto));
                descricoes.push(id + '-info');
            }
            if (campo.moeda) {
                // Dinheiro sempre em reais: o servidor converte para centavos (o card nunca mostra "8000").
                entrada.placeholder = '0,00';
                bloco.appendChild(paragrafo('campo-info', id + '-dica', 'Em reais, com vírgula nos centavos (ex.: 45,90).'));
                descricoes.push(id + '-dica');
            } else if (campo.tipo === 'numero' && !campo.inteiro) {
                bloco.appendChild(paragrafo('campo-info', id + '-dica', 'Só números, com ponto nos centavos (ex.: 4567.89).'));
                descricoes.push(id + '-dica');
            }
            if (campo.faltando && !campo.erro) {
                bloco.classList.add('campo--faltando');
                bloco.appendChild(paragrafo('campo-falta', id + '-falta', 'Falta preencher.'));
                descricoes.push(id + '-falta');
                // O "Falta preencher" vale só enquanto o campo está vazio: ao escolher ou digitar, some (e volta se esvaziar).
                const aviso = bloco.querySelector('.campo-falta');
                const atualizarFalta = () => {
                    const vazio = entrada.value.trim() === '';
                    aviso.hidden = !vazio;
                    bloco.classList.toggle('campo--faltando', vazio);
                    const outras = (entrada.getAttribute('aria-describedby') || '').split(' ').filter((d) => d && d !== aviso.id);
                    if (vazio) outras.push(aviso.id);
                    if (outras.length) entrada.setAttribute('aria-describedby', outras.join(' '));
                    else entrada.removeAttribute('aria-describedby');
                };
                entrada.addEventListener('input', atualizarFalta);
                entrada.addEventListener('change', atualizarFalta);
            }
            if (campo.erro) {
                bloco.classList.add('campo--erro');
                entrada.setAttribute('aria-invalid', 'true');
                bloco.appendChild(paragrafo('campo-erro', id + '-erro', campo.erro));
                descricoes.push(id + '-erro');
            }
            if (descricoes.length) entrada.setAttribute('aria-describedby', descricoes.join(' '));

            return bloco;
        }

        // Campos que dependem de outro (ex.: cliente só em nota de saída): some quando é proibido, marca quando é obrigatório.
        function aplicarCondicoes(form, campos) {
            campos.filter((campo) => campo.condicoes).forEach((campo) => {
                let proibido = false;
                let obrigatorio = campo.obrigatorio;
                campo.condicoes.forEach((condicao) => {
                    const controle = form.elements.namedItem(condicao.campo);
                    if (!controle || controle.value !== condicao.valor) return;
                    if (condicao.efeito === 'proibido') proibido = true;
                    if (condicao.efeito === 'obrigatorio') obrigatorio = true;
                });
                const entrada = form.elements.namedItem(campo.nome);
                entrada.disabled = proibido;
                entrada.closest('.campo').hidden = proibido;
                entrada.closest('.campo').querySelector('.campo-obrigatorio').hidden = !obrigatorio;
            });
        }

        function coletarValores(form, campos) {
            const valores = {};
            campos.forEach((campo) => {
                const entrada = form.elements.namedItem(campo.nome);
                if (!entrada) return;
                // Escondido pela situação: vai vazio, para não valer o que a IA tinha posto ali.
                if (entrada.disabled) {
                    valores[campo.nome] = '';
                    return;
                }
                if (campo.sensivel && entrada.value === '') return; // vazio = manter o valor informado
                valores[campo.nome] = entrada.value;
            });
            // T2: o editor do estorno por itens manda só item e quantidade (o valor é sempre do servidor). Vazio ou 0 = não estorna a linha.
            const editor = form.querySelector('.estorno-itens');
            if (editor) {
                valores.linhas = Array.from(editor.querySelectorAll('input[data-item-id]'))
                    .filter((entrada) => entrada.value.trim() !== '' && entrada.value.trim() !== '0')
                    .map((entrada) => ({ item_id: Number(entrada.dataset.itemId), quantidade: entrada.value.trim() }));
            }
            return valores;
        }

        // T2: o editor do estorno por itens (formulario.itens_estorno, montado pelo servidor). Cada linha: o que foi lançado,
        // o que já foi estornado, o que resta e a quantidade a estornar agora. Tudo por textContent; o valor em reais
        // aparece no resumo, calculado no servidor (nunca aqui).
        function montarEditorEstorno(linhas, prefixo, form) {
            const bloco = document.createElement('div');
            bloco.className = 'campo estorno-itens';
            const titulo = document.createElement('p');
            titulo.className = 'estorno-itens__titulo';
            titulo.id = prefixo + '-estorno-titulo';
            titulo.textContent = 'Quanto estornar de cada item (0 = não estorna)';
            const rolagem = document.createElement('div');
            rolagem.className = 'tabela-rolagem';
            const tabela = document.createElement('table');
            tabela.setAttribute('aria-labelledby', titulo.id);
            const cabecalho = document.createElement('tr');
            ['Item', 'Preço', 'Lançado', 'Já estornado', 'Estornar agora'].forEach((texto) => {
                const th = document.createElement('th');
                th.scope = 'col';
                th.textContent = texto;
                cabecalho.appendChild(th);
            });
            const thead = document.createElement('thead');
            thead.appendChild(cabecalho);
            const tbody = document.createElement('tbody');
            linhas.forEach((linha) => {
                const tr = document.createElement('tr');
                const item = document.createElement('td');
                item.textContent = linha.descricao;
                const origem = document.createElement('span');
                origem.className = 'estorno-itens__origem';
                origem.textContent = linha.origem === 'Prontuário' ? 'Prontuário: só o valor volta, o estoque não' : 'Avulso';
                item.appendChild(origem);
                tr.appendChild(item);
                [linha.preco, String(linha.lancada), String(linha.estornada)].forEach((texto) => {
                    const td = document.createElement('td');
                    td.className = 'num';
                    td.textContent = texto;
                    tr.appendChild(td);
                });
                const celula = document.createElement('td');
                const entrada = document.createElement('input');
                entrada.type = 'text';
                entrada.inputMode = 'numeric';
                entrada.id = prefixo + '-estorno-' + linha.item_id;
                entrada.dataset.itemId = String(linha.item_id);
                entrada.dataset.restante = String(linha.restante);
                entrada.dataset.prontuario = linha.origem === 'Prontuário' ? '1' : '0';
                entrada.value = String(linha.quantidade || 0);
                entrada.disabled = linha.restante < 1;
                entrada.setAttribute('aria-label', 'Estornar quantos de ' + linha.descricao + ' (restam ' + linha.restante + ')');
                const resta = document.createElement('span');
                resta.className = 'estorno-itens__resta';
                resta.textContent = 'restam ' + linha.restante;
                celula.append(entrada, resta);
                tr.appendChild(celula);
                tbody.appendChild(tr);
            });
            tabela.append(thead, tbody);
            rolagem.appendChild(tabela);
            bloco.append(titulo, rolagem);

            // Digitar uma quantidade é escolher "só os itens"; trocar o modo para "tudo" preenche o que resta (só visual:
            // quem decide o que entra é o servidor, no Revisar, com o modo e as linhas).
            const modo = form.elements.namedItem('modo');
            bloco.addEventListener('input', () => {
                if (modo && modo.value !== 'itens') modo.value = 'itens';
            });
            if (modo) {
                modo.addEventListener('change', () => {
                    if (modo.value === 'itens') return;
                    bloco.querySelectorAll('input[data-item-id]').forEach((entrada) => {
                        const resta = Number(entrada.dataset.restante) || 0;
                        entrada.value = String(modo.value === 'tudo_menos_prontuario' && entrada.dataset.prontuario === '1' ? 0 : resta);
                    });
                });
            }
            return bloco;
        }

        // RF04 + Bloco 2b: o card de confirmação É o formulário, em duas etapas.
        // 1) Rascunho: o humano edita e clica Revisar; o servidor valida sem gravar. Prazo de 5 min desde a proposta.
        // 2) Revisada: campos travados e sai o token de confirmação (vale até o fim dos 5 min da proposta). Confirmar é
        //    um clique; nas ações destrutivas ("segurar" na resposta do Revisar), é segurar 2 s.
        //    "Editar" volta à etapa 1 e o token morre; o prazo de 5 min não reinicia.
        function renderizarConfirmacaoPendente(dados) {
            let formulario = dados.formulario || { titulo: 'Confirmar a ação', campos: [] };
            const proposta = dados.proposta;
            const risco = dados.risco;
            const prefixo = 'card-' + (++contadorCards);
            let token = null;

            const card = document.createElement('section');
            // Risco desconhecido cai no mais severo (exclusao), nunca no mais brando.
            card.className = 'card-confirmacao card--risco-' + (RISCOS.includes(risco) ? risco : 'exclusao');
            card.setAttribute('aria-label', 'Confirmação necessária: ' + formulario.titulo);
            card.innerHTML = `
                <div class="card-overline"><span>AÇÃO PROPOSTA</span><span class="card-risco"></span></div>
                <strong class="card-titulo">Confirmação necessária: <span class="card-acao"></span></strong>
                <div class="msg msg--erro card-resumo-erro" role="alert" hidden>Confira os campos destacados. Nada foi gravado.</div>
                <div class="msg msg--aviso card-avisos" role="status" hidden></div>
                <dl class="card-registro" hidden></dl>
                <div class="tabela-rolagem card-lote" hidden></div>
                <form class="card-form" novalidate>
                    <fieldset class="card-campos"></fieldset>
                    <fieldset class="card-autorizacao" hidden>
                        <legend class="autorizacao-titulo">Autorização de um administrador</legend>
                        <p class="campo-info autorizacao-info">Um administrador digita o e-mail e a senha dele aqui. A senha só vai junto com a confirmação e não fica guardada.</p>
                        <div class="campo">
                            <label class="rotulo-admin-email">E-mail do administrador</label>
                            <input type="email" class="admin-email" autocomplete="off" maxlength="255">
                        </div>
                        <div class="campo">
                            <label class="rotulo-admin-senha">Senha do administrador</label>
                            <input type="password" class="admin-senha" autocomplete="new-password" maxlength="255">
                        </div>
                        <p class="campo-erro admin-erro" role="alert" hidden></p>
                    </fieldset>
                </form>
                <p class="card-etapa" role="status"></p>
                <div class="acoes">
                    <button type="button" class="btn-revisar" hidden>Revisar</button>
                    <button type="button" class="btn-confirmar" hidden>
                        <span class="btn-confirmar__fill"></span>
                        <span class="btn-confirmar__label">Salvar</span>
                    </button>
                    <button type="button" class="btn-editar" hidden>Editar</button>
                    <button type="button" class="btn-cancelar">Cancelar</button>
                </div>
            `;
            card.querySelector('.card-acao').textContent = formulario.titulo;

            card.querySelector('.card-risco').textContent = ({ leitura: 'Leitura', escrita: 'Escrita', exclusao: 'Exclusão' })[risco] || 'Exclusão';
            const form = card.querySelector('.card-form');
            const campos = card.querySelector('.card-campos');
            const registro = card.querySelector('.card-registro');
            const lote = card.querySelector('.card-lote');
            // Bloco 4: e-mail e senha do admin ficam FORA dos campos do formulário — não vão no Revisar,
            // só no corpo do /agente/confirmar (e a senha é apagada daqui assim que sai).
            const autorizacao = card.querySelector('.card-autorizacao');
            const adminEmail = card.querySelector('.admin-email');
            let soPin = false; // 29/11: o estorno é autorizado só com o PIN (sem e-mail)
            const adminSenha = card.querySelector('.admin-senha');
            const adminErro = card.querySelector('.admin-erro');
            adminEmail.id = prefixo + '-admin-email';
            adminSenha.id = prefixo + '-admin-senha';
            adminErro.id = prefixo + '-admin-erro';
            card.querySelector('.rotulo-admin-email').htmlFor = adminEmail.id;
            card.querySelector('.rotulo-admin-senha').htmlFor = adminSenha.id;
            // Item H (estorno), T1: quem autoriza é o supervisor do setor ou o dono, cada um com o PIN gerado pelo dono ou pelo Administrador.
            // A chave vem do servidor (formulario.tipo_autorizacao); sem ela, o texto é o da lixeira (administrador).
            // 15/11 (cirurgia e internação): 'crmv' = o próprio usuário digita o CRMV do perfil e a senha. Recalculado a cada
            // montagem do card: o Revisar pode devolver a ficha pedindo CRMV (o serviço mudou para cirurgia no card).
            let textosAutorizacao;
            function aplicarAutorizacao() {
                const crmv = formulario.tipo_autorizacao === 'crmv';
                textosAutorizacao = crmv ? {
                titulo: 'Confirme com o seu CRMV e a sua senha',
                info: 'Cirurgia: só quem tem CRMV no perfil grava, com o CRMV e a senha de login. A senha só vai junto com a confirmação e não fica guardada.',
                email: 'Seu CRMV (como está no perfil)',
                segredo: 'Sua senha',
                etapa: dados.passo_unico !== false ? 'Digite o seu CRMV e a sua senha, escolha o horário e clique em Salvar.' : 'Digite o seu CRMV e a sua senha, escolha o horário (clicar já revisa) e depois clique em Confirmar.',
                apagado: dados.passo_unico !== false ? 'A senha foi apagada. Digite o CRMV e a senha de novo antes de Salvar.' : 'A senha foi apagada. Digite o CRMV e a senha de novo antes de Revisar.',
                falta: 'Informe o seu CRMV e a sua senha.',
            } : formulario.tipo_autorizacao === 'estorno' ? {
                titulo: 'Autorização do supervisor do setor ou do dono',
                info: 'Supervisor do setor ou dono: só o PIN de autorização. O PIN só vai junto com a confirmação e não fica guardado.',
                email: 'E-mail de quem autoriza',
                segredo: 'PIN de quem autoriza',
                etapa: 'Confira os dados, chame o supervisor do setor ou o dono para digitar o PIN aqui e clique em Revisar.',
                apagado: 'O PIN de quem autoriza foi apagado. Digite o PIN de novo antes de Revisar.',
                falta: 'Informe o PIN do supervisor do setor ou do dono.',
            } : {
                titulo: 'Autorização de um administrador',
                info: 'Um administrador digita o e-mail e a senha dele aqui. A senha só vai junto com a confirmação e não fica guardada.',
                email: 'E-mail do administrador',
                segredo: 'Senha do administrador',
                etapa: 'Confira os dados, chame um administrador para digitar o e-mail e a senha dele aqui e clique em Revisar.',
                apagado: 'A senha do administrador foi apagada. Digite o e-mail e a senha de novo antes de Revisar.',
                falta: 'Informe o e-mail e a senha de um administrador.',
            };
                autorizacao.hidden = !formulario.reautenticar;
                soPin = formulario.tipo_autorizacao === 'estorno';
                adminEmail.closest('.campo').hidden = soPin;
                adminEmail.type = crmv ? 'text' : 'email';
                adminEmail.maxLength = crmv ? 40 : 255;
                card.querySelector('.autorizacao-titulo').textContent = textosAutorizacao.titulo;
                card.querySelector('.autorizacao-info').textContent = textosAutorizacao.info;
                card.querySelector('.rotulo-admin-email').textContent = textosAutorizacao.email;
                card.querySelector('.rotulo-admin-senha').textContent = textosAutorizacao.segredo;
            }
            aplicarAutorizacao();
            const resumoErro = card.querySelector('.card-resumo-erro');
            const avisos = card.querySelector('.card-avisos');
            const etapa = card.querySelector('.card-etapa');
            const btnRevisar = card.querySelector('.btn-revisar');
            const btnConfirmar = card.querySelector('.btn-confirmar');
            const btnEditar = card.querySelector('.btn-editar');
            const btnCancelar = card.querySelector('.btn-cancelar');
            const fill = card.querySelector('.btn-confirmar__fill');
            const label = card.querySelector('.btn-confirmar__label');

            form.addEventListener('submit', (e) => e.preventDefault());
            form.addEventListener('change', () => aplicarCondicoes(form, formulario.campos));

            // Campos montados a partir do servidor; com erro de revisão, voltam com a frase de cada campo.
            function preencherFormulario(novo) {
                formulario = novo;
                aplicarAutorizacao();
                campos.replaceChildren(...formulario.campos.map((campo) => montarCampo(campo, prefixo)));
                if (formulario.itens_estorno) campos.appendChild(montarEditorEstorno(formulario.itens_estorno, prefixo, form));
                aplicarCondicoes(form, formulario.campos);
                // 15/11: ficha de agendamento (agendar, remarcar, trocar o serviço): o calendário no lugar do profissional e do início.
                if (formulario.ficha && typeof window.montarFichaAgendamento === 'function') {
                    window.montarFichaAgendamento({ card, form, campos, formulario, prefixo, revisar: () => revisar(), abrirOutra: abrirOutraFicha });
                }
                // Lixeira (Bloco 4): o registro que vai sair ou voltar, só para conferir.
                const linhasRegistro = [];
                (formulario.resumo || []).forEach((item) => {
                    const dt = document.createElement('dt');
                    dt.textContent = item.rotulo;
                    const dd = document.createElement('dd');
                    const texto = item.valor === null || item.valor === undefined || item.valor === '' ? '—' : String(item.valor);
                    // 15/11: link só para caminho interno (ficha do pet, do tutor); o texto continua por textContent.
                    if (typeof item.href === 'string' && /^\/[a-z]+\/\d+$/.test(item.href)) {
                        const link = document.createElement('a');
                        link.href = item.href;
                        link.textContent = texto;
                        dd.appendChild(link);
                    } else {
                        dd.textContent = texto;
                    }
                    linhasRegistro.push(dt, dd);
                });
                registro.replaceChildren(...linhasRegistro);
                registro.hidden = !linhasRegistro.length;
                // Aviso que não bloqueia (ex.: "Estoque de Dipirona ficará em -2"): texto na cor de aviso, antes do segurar.
                const frasesAviso = (formulario.avisos || []).map((frase) => {
                    const p = document.createElement('p');
                    p.textContent = frase;
                    return p;
                });
                avisos.replaceChildren(...frasesAviso);
                avisos.hidden = !frasesAviso.length;
                montarLote(formulario.itens || []);
                // Recusa que não é de um campo (ex.: "existem lançamentos vinculados"): vai no topo, com a frase do servidor.
                resumoErro.textContent = formulario.erro ? formulario.erro + ' Nada foi gravado.' : 'Falta ajustar alguns campos (deixei em destaque). Ainda não alterei nada.';
                resumoErro.hidden = !formulario.erro && !formulario.campos.some((campo) => campo.erro);
                const primeiroComErro = form.querySelector('[aria-invalid="true"]');
                if (primeiroComErro) primeiroComErro.focus();
            }
            // RF03: a lista do lote vem pronta do servidor (do banco, pelos ids da sessão); aqui só vira tabela, via textContent.
            function montarLote(itens) {
                lote.hidden = !itens.length;
                if (!itens.length) {
                    lote.replaceChildren();
                    return;
                }
                const table = document.createElement('table');
                const cabecalho = document.createElement('tr');
                ['Nº', 'Descrição', 'Data', 'Valor', 'Status'].forEach((titulo) => {
                    const th = document.createElement('th');
                    th.scope = 'col';
                    th.textContent = titulo;
                    cabecalho.appendChild(th);
                });
                const thead = document.createElement('thead');
                thead.appendChild(cabecalho);
                const tbody = document.createElement('tbody');
                itens.forEach((item) => {
                    const tr = document.createElement('tr');
                    if (item.erro) tr.className = 'item-erro';
                    [['#' + item.id, true], [item.descricao, false], [item.data, true], [item.valor, true]].forEach(([texto, num]) => {
                        const td = document.createElement('td');
                        if (num) td.className = 'num';
                        td.textContent = texto ?? '—';
                        tr.appendChild(td);
                    });
                    const status = document.createElement('td');
                    status.textContent = item.antes + ' → ' + item.depois;
                    if (item.erro) {
                        const motivo = document.createElement('span');
                        motivo.className = 'item-erro-texto';
                        motivo.textContent = '✕ ' + item.erro;
                        status.appendChild(motivo);
                    }
                    tr.appendChild(status);
                    tbody.appendChild(tr);
                });
                table.append(thead, tbody);
                lote.replaceChildren(table);
            }

            // O prazo do card começa no Revisar: as credenciais são digitadas antes dele.
            // Função (não const): o formulario é trocado em preencherFormulario() e o Editar a chama depois.
            // 25/11: card da agenda em UM passo (dados.passo_unico): não há Revisar na tela; o Confirmar manda {proposta, valores}
            // para /agente/confirmar, que revisa e grava na mesma requisição. Conflito volta como 422 com o formulário.
            let planoRef = dados.plano_ref;
            const passoUnico = dados.passo_unico !== false; // 06/12: todo card é de um passo (Salvar)
            // O segurar (2 s) só vale nas destrutivas (decisão B): cancelar agendamento. Depende do valor atual do campo.
            function segurarAgora() {
                const q = dados.segurar_quando;
                if (q && q.campo) {
                    const el = form.elements.namedItem(q.campo);
                    if (el) return String(el.value) === String(q.valor);
                }
                return dados.segurar === true;
            }
            function textoPrimeiraEtapa() {
                if (passoUnico) {
                    if (segurarAgora()) return 'Confira os dados. Segure Salvar por 2 segundos para gravar. Se soltar antes, nada é gravado.';
                    if (formulario.reautenticar) return textosAutorizacao.etapa;
                    return formulario.ficha ? 'Escolha o horário no calendário e clique em Salvar.' : 'Confira os dados e clique em Salvar.';
                }
                if (formulario.ficha && !formulario.reautenticar) return 'Escolha o horário no calendário (clicar já revisa) ou, mantendo o horário, clique em Revisar.';
                return formulario.reautenticar
                    ? textosAutorizacao.etapa
                    : 'Confira os dados e clique em Revisar.';
            }

            // Atalho da ficha (Trocar serviço, Mudar status): esta proposta sai sem gravar e a outra ficha abre, sem IA.
            function abrirOutraFicha(tool, id) {
                encerrarSemGravar(token ? { token } : { proposta });
                encerrarCard();
                abrirFormulario(tool, id);
            }

            preencherFormulario(formulario);
            etapa.textContent = textoPrimeiraEtapa();
            historico.appendChild(card);
            // O alvo precisa estar no DOM para receber foco. Assim quem abre
            // Novo/Editar por teclado entra no formulário, sem voltar à tabela.
            // 25/11: só campo VISÍVEL (na ficha de agenda os campos de profissional e início ficam escondidos atrás do calendário).
            const primeiroCampo = Array.from(form.querySelectorAll('input:not([type="hidden"]), select')).find((c) => !c.closest('[hidden]'));
            // No /agente (conversa com rolagem própria) quem leva o card à vista é a rolagem do histórico; nas outras telas
            // não há essa rolagem, então o foco continua rolando a página até o card.
            (primeiroCampo || btnConfirmar).focus({ preventScroll: !!document.querySelector('.agent-workspace') });

            const pequeno = document.createElement('span');
            pequeno.className = 'pequeno';
            pequeno.textContent = 'confirmando';
            const grande = document.createElement('span');
            grande.className = 'grande';

            // Soltou antes do fim: nada vai ao servidor e o card continua valendo (dá para segurar de novo).
            const avisoSoltou = document.createElement('div');
            avisoSoltou.className = 'msg msg--aviso card-expirado-texto';
            avisoSoltou.setAttribute('role', 'status');
            avisoSoltou.textContent = 'Você soltou antes da hora, então não fiz nada. Se quiser, é só segurar de novo.';
            avisoSoltou.hidden = true;
            card.appendChild(avisoSoltou);

            let segurando = false;
            let inicioHold = 0;
            let rafId = null;
            // Vem do /agente/revisar: true só nas ações destrutivas. Antes da resposta, o padrão seguro é segurar.
            let precisaSegurar = true;
            let entrouNaEtapa2Em = 0;
            // O botão diz o que fazer: onde é preciso segurar, "Segure para confirmar" (preenche enquanto segura); senão, "Confirmar".
            function rotuloParado() {
                if (!segurando) label.textContent = precisaSegurar ? 'Segure para salvar' : 'Salvar';
            }

            // 25/11: card da agenda em um passo: sem Revisar nem Editar na tela; o Confirmar já vale desde a abertura. O segurar
            // (só ao cancelar agendamento) é reavaliado quando o campo muda.
            function aplicarPassoUnico() {
                if (!passoUnico) return;
                precisaSegurar = segurarAgora();
                rotuloParado();
                entrouNaEtapa2Em = 0;
                btnRevisar.hidden = true;
                btnEditar.hidden = true;
                btnConfirmar.hidden = false;
                btnConfirmar.disabled = false;
                etapa.textContent = textoPrimeiraEtapa();
            }
            btnRevisar.hidden = passoUnico;
            aplicarPassoUnico();
            form.addEventListener('change', () => { if (passoUnico) { precisaSegurar = segurarAgora(); rotuloParado(); etapa.textContent = textoPrimeiraEtapa(); } });

            // Prazo da proposta: conta desde a proposta e não reinicia no "Editar" (vale também depois do Revisar).
            // 25/11: prazo_s null = card aberto por uma TELA: sem prazo e sem contador (o Confirmar revalida tudo no servidor).
            // Número = proposta do chat (5 min). Sem o campo (resposta antiga): os 5 min de sempre.
            const prazoMs = dados.prazo_s === null ? null : (Number.isFinite(dados.prazo_s) ? dados.prazo_s * 1000 : PRAZO_RASCUNHO_MS);
            const prazoFim = prazoMs === null ? null : Date.now() + prazoMs;
            let rascunhoTimer = prazoMs === null ? null : setTimeout(expirarRascunho, prazoMs);
            // Depois de uma recusa que mantém o card aberto, o prazo segue valendo pelo tempo que faltava (não reinicia).
            function rearmarPrazo() {
                if (prazoFim === null) return;
                clearTimeout(rascunhoTimer);
                rascunhoTimer = setTimeout(expirarRascunho, Math.max(0, prazoFim - Date.now()));
            }

            function encerrarCard() {
                clearTimeout(rascunhoTimer);
                if (rafId) cancelAnimationFrame(rafId);
                adminSenha.value = '';
                card.remove();
            }

            function desativarTudo(texto) {
                clearTimeout(rascunhoTimer);
                avisoSoltou.hidden = true;
                segurando = false;
                if (rafId) cancelAnimationFrame(rafId);
                fill.style.width = '0%';
                label.textContent = 'Salvar';
                btnConfirmar.classList.remove('segurando');
                campos.disabled = true;
                autorizacao.disabled = true;
                autorizacao.hidden = true;
                adminSenha.value = '';
                // 25/11: o Cancelar nunca trava: com o card vencido ele vira "Fechar" e tira o card da tela (nada a gravar).
                [btnRevisar, btnConfirmar, btnEditar].forEach((botao) => { botao.disabled = true; });
                btnCancelar.disabled = false;
                btnCancelar.textContent = 'Fechar';
                card.classList.add('card--expirado');
                etapa.textContent = '';
                const aviso = document.createElement('div');
                aviso.className = 'msg msg--aviso card-expirado-texto';
                aviso.textContent = texto;
                card.appendChild(aviso);
            }

            // Proposta venceu (5 min, antes ou depois do Revisar): o card não some calado — fica visível, marcado, com os
            // botões desativados. O aviso ao servidor sai logo depois, quando ele já conta como expirado.
            function expirarRascunho() {
                const corpo = token ? { token } : { proposta };
                desativarTudo(token ? 'Esse pedido ficou parado por muito tempo e expirou, então não alterei nada. É só me pedir de novo.' : (passoUnico ? 'O prazo desta ação terminou. Nada foi gravado. Peça de novo.' : 'O prazo para revisar terminou. Nada foi gravado. Peça de novo.'));
                setTimeout(() => encerrarSemGravar(corpo), 500);
                anunciar(token ? 'confirmação expirada, nada foi gravado' : 'prazo para revisar terminou, nada foi gravado');
            }

            // Etapa 2: campos travados e Confirmar liberado (clique, ou segurar 2 s nas ações destrutivas).
            function entrarNoSegurar(novoToken, segurar) {
                token = novoToken;
                precisaSegurar = segurar !== false;
                rotuloParado();
                entrouNaEtapa2Em = performance.now();
                campos.disabled = true;
                // 15/11: a ficha pode passar a pedir CRMV + senha só no Revisar (cirurgia escolhida no card): aí os campos ficam abertos.
                autorizacao.disabled = !(formulario.tipo_autorizacao === 'crmv' && adminSenha.value === '');
                resumoErro.hidden = true;
                btnRevisar.hidden = true;
                btnConfirmar.hidden = false;
                btnConfirmar.disabled = false;
                // Sem campo nem senha para corrigir, "Editar" não teria o que editar.
                btnEditar.hidden = !formulario.campos.length && !formulario.reautenticar;
                etapa.textContent = precisaSegurar
                    ? 'Dados conferidos. Segure Confirmar por 2 segundos. Se soltar antes, nada é gravado.'
                    : 'Dados conferidos. Clique em Confirmar para gravar.';
                btnConfirmar.focus();
                anunciar(precisaSegurar ? 'dados conferidos, segure confirmar' : 'dados conferidos, clique em confirmar');
            }

            // "Editar": o token morre no servidor (sem auditoria) e o card volta à etapa 1. O Revisar só volta
            // depois da resposta, para um Revisar rápido não disputar a sessão com o Editar.
            async function voltarAoFormulario(tokenConsumido = false) {
                segurando = false;
                if (rafId) cancelAnimationFrame(rafId);
                const tokenAntigo = token;
                token = null;
                precisaSegurar = true;
                avisoSoltou.hidden = true;
                fill.style.width = '0%';
                rotuloParado();
                btnConfirmar.classList.remove('segurando');
                btnConfirmar.hidden = true;
                btnEditar.hidden = true;
                btnRevisar.hidden = false;
                btnRevisar.disabled = true;
                campos.disabled = false;
                autorizacao.disabled = false;
                adminEmail.value = '';
                adminSenha.value = '';
                aplicarCondicoes(form, formulario.campos);
                etapa.textContent = textoPrimeiraEtapa();
                // A senha foi apagada: quem usa leitor de tela precisa saber que ela é pedida de novo.
                if (formulario.reautenticar) anunciar(textosAutorizacao.apagado);
                const primeiro = form.querySelector('input, select');
                if (primeiro) primeiro.focus();
                if (tokenConsumido === true) {
                    btnRevisar.disabled = false;
                    return;
                }
                const resp = await fetch('/agente/editar', {
                    method: 'POST',
                    headers: { 'Content-Type': 'application/json', 'Accept': 'application/json', 'X-CSRF-TOKEN': csrfToken },
                    body: JSON.stringify({ token: tokenAntigo }),
                }).catch(() => null);
                if (!card.isConnected || card.classList.contains('card--expirado')) return;
                // A proposta acabou no servidor (ex.: cancelada em outra aba ou vencida): o card não volta a valer.
                if (resp && !resp.ok) {
                    const dados = await resp.json().catch(() => ({}));
                    encerrarCard();
                    popupErro(dados.mensagem);
                    return;
                }
                btnRevisar.disabled = false;
            }

            async function revisar() {
                // A senha só é conferida na confirmação; aqui o card só não deixa seguir com ela em branco.
                adminErro.hidden = true;
                adminSenha.removeAttribute('aria-invalid');
                if (formulario.reautenticar && ((! soPin && adminEmail.value.trim() === '') || adminSenha.value === '')) {
                    adminErro.textContent = textosAutorizacao.falta;
                    adminErro.hidden = false;
                    const vazio = (! soPin && adminEmail.value.trim() === '') ? adminEmail : adminSenha;
                    vazio.setAttribute('aria-invalid', 'true');
                    vazio.setAttribute('aria-describedby', adminErro.id);
                    vazio.focus();
                    return;
                }
                btnRevisar.disabled = true;
                try {
                    const resp = await fetch('/agente/revisar', {
                        method: 'POST',
                        headers: { 'Content-Type': 'application/json', 'Accept': 'application/json', 'X-CSRF-TOKEN': csrfToken },
                        body: JSON.stringify({ proposta, valores: coletarValores(form, formulario.campos) }),
                    });
                    if (resp.status === 401 || resp.status === 419) {
                        window.location.href = '/login';
                        return;
                    }
                    const dados = await resp.json().catch(() => ({}));
                    // Cancelado ou vencido enquanto a revisão ia e voltava: não mexe mais neste card.
                    if (!card.isConnected || card.classList.contains('card--expirado')) return;
                    if (resp.ok && dados.token) {
                        // T2: no estorno, o servidor manda o card refeito com o modo e as quantidades revisados (o valor que
                        // vai ser estornado), antes do segurar.
                        if (dados.formulario) preencherFormulario(dados.formulario);
                        entrarNoSegurar(dados.token, dados.segurar);
                        return;
                    }
                    if (dados.formulario) {
                        // Erro de validação: o formulário volta com a frase de cada campo; a proposta segue em rascunho.
                        preencherFormulario(dados.formulario);
                        // RF03: item do lote que mudou não volta a valer; revisar de novo só falharia. Fica o Cancelar.
                        if ((dados.formulario.itens || []).some((item) => item.erro)) {
                            btnRevisar.hidden = true;
                            etapa.textContent = 'Peça de novo para montar outro plano, ou clique em Cancelar.';
                            anunciar('o lote mudou, nada foi gravado');
                            return;
                        }
                        btnRevisar.disabled = false;
                        anunciar('confira os campos destacados, nada foi gravado');
                        return;
                    }
                    // Falha passageira (limite de pedidos, erro do servidor): a proposta segue; dá para revisar de novo.
                    if (resp.status === 429 || resp.status >= 500) {
                        btnRevisar.disabled = false;
                        popupErro(dados.mensagem);
                        return;
                    }
                    // Proposta negada, vencida ou indisponível: o servidor já deu (ou dará) o desfecho; o card sai.
                    encerrarCard();
                    popupErro(dados.mensagem);
                } catch (e) {
                    if (card.isConnected && !card.classList.contains('card--expirado')) btnRevisar.disabled = false;
                    popupErro('Não foi possível revisar agora. Tente de novo.');
                }
            }

            function iniciarHold() {
                // Ação não destrutiva: o Confirmar é um clique (tratado no evento click), sem segurar.
                if (!precisaSegurar || segurando || btnConfirmar.disabled || btnConfirmar.hidden) return;
                avisoSoltou.hidden = true;
                segurando = true;
                inicioHold = performance.now();
                btnConfirmar.classList.add('segurando');
                anunciar('confirmando');
                passoHold();
            }

            function passoHold() {
                if (!segurando) return;
                const decorrido = performance.now() - inicioHold;
                const pct = Math.min(100, (decorrido / DURACAO_HOLD_MS) * 100);
                fill.style.width = pct + '%';
                grande.textContent = Math.floor(pct) + '%';
                if (grande.parentNode !== label) label.replaceChildren(pequeno, grande);

                if (pct >= 100) {
                    segurando = false;
                    confirmarAcao();
                    return;
                }
                rafId = requestAnimationFrame(passoHold);
            }

            function soltarHold() {
                if (!segurando) return;
                segurando = false;
                if (rafId) cancelAnimationFrame(rafId);
                fill.style.width = '0%';
                rotuloParado();
                btnConfirmar.classList.remove('segurando');
                avisoSoltou.hidden = false;
                anunciar('você soltou antes do fim, nada foi gravado');
            }

            async function confirmarAcao() {
                // 15/11: CRMV + senha que passaram a ser pedidos no Revisar precisam estar preenchidos antes de sair.
                if (formulario.reautenticar && ((! soPin && adminEmail.value.trim() === '') || adminSenha.value === '')) {
                    adminErro.textContent = textosAutorizacao.falta;
                    adminErro.hidden = false;
                    ((! soPin && adminEmail.value.trim() === '') ? adminEmail : adminSenha).focus();
                    return;
                }
                // A confirmação saiu: o prazo de 5 min não pode mais marcar o card como expirado enquanto ela vai e volta.
                clearTimeout(rascunhoTimer);
                // Confirmação a caminho: Cancelar ou Editar agora disputariam o mesmo token com ela.
                btnConfirmar.disabled = true;
                btnEditar.disabled = true;
                btnCancelar.disabled = true;
                try {
                    // Só o token: os valores confirmados são os revisados, guardados no servidor. Restaurar e
                    // excluir de vez levam também o e-mail e a senha do admin, e a senha sai do card na hora.
                    // 25/11, card da agenda em UM passo: sem token. Vai {proposta, valores}; o servidor revisa e grava na mesma
                    // requisição (vaga, horário, versão e CRMV conferidos na hora, dentro da transação).
                    const credenciais = formulario.reautenticar ? { email_admin: soPin ? '' : adminEmail.value, senha_admin: adminSenha.value } : {};
                    const corpo = passoUnico
                        ? JSON.stringify({ proposta, valores: coletarValores(form, formulario.campos), revisao_financeira: formulario.revisao_financeira, plano_ref: planoRef, ...credenciais })
                        : formulario.reautenticar
                            ? JSON.stringify({ token, ...credenciais })
                            : JSON.stringify({ token });
                    adminSenha.value = '';
                    const resp = await fetch('/agente/confirmar', {
                        method: 'POST',
                        headers: { 'Content-Type': 'application/json', 'Accept': 'application/json', 'X-CSRF-TOKEN': csrfToken },
                        body: corpo,
                    });
                    if (resp.status === 401 || resp.status === 419) {
                        window.location.href = '/login';
                        return;
                    }
                    const dados = await resp.json().catch(() => ({}));
                    if (dados.proposta_aberta && dados.campo === 'senha_admin' && card.isConnected) {
                        if (dados.token) token = dados.token;
                        autorizacao.disabled = false;
                        btnConfirmar.disabled = false;
                        btnCancelar.disabled = false;
                        adminErro.textContent = dados.mensagem;
                        adminErro.hidden = false;
                        adminSenha.focus();
                        return;
                    }
                    if (!passoUnico && dados.codigo === 'AI_STATE_CHANGED' && dados.formulario && card.isConnected) {
                        preencherFormulario(dados.formulario);
                        await voltarAoFormulario(true);
                        btnCancelar.disabled = false;
                        anunciar(dados.mensagem);
                        return;
                    }
                    // 25/11: conflito (vaga, horário, versão, campo inválido) ANTES de gravar: nada foi gravado, o card continua
                    // aberto e editável, com o motivo no campo e o calendário recarregado. Quem digitou nada perde.
                    if (passoUnico && resp.status === 422 && dados.formulario && card.isConnected) {
                        planoRef = dados.plano_ref;
                        preencherFormulario(dados.formulario);
                        btnConfirmar.disabled = false;
                        btnCancelar.disabled = false;
                        rearmarPrazo();
                        aplicarPassoUnico();
                        anunciar('não foi possível gravar, nada foi gravado: ' + (dados.formulario.erro || 'confira os campos destacados'));
                        // A senha/CRMV saiu do campo ao enviar: quem usa leitor de tela precisa saber que ela é pedida de novo.
                        if (formulario.reautenticar) anunciar(textosAutorizacao.apagado);
                        popupErro(dados.formulario.erro || dados.mensagem || 'Falta ajustar alguns campos (deixei em destaque). Ainda não alterei nada.');
                        return;
                    }
                    encerrarCard();
                    if (!resp.ok || dados.tipo === 'erro') {
                        popupErro(dados.mensagem);
                    } else {
                        // Frase do servidor: o que gravou e o que ficou vazio.
                        if (dados.mensagem) adicionarMensagem(dados.mensagem, 'msg--agente');
                        popupConfirmado();
                        // Avisa a tela (ex.: a Lixeira recarrega a lista depois de restaurar ou excluir de vez).
                        document.dispatchEvent(new CustomEvent('sentinel:gravado', { detail: { tool: dados.tool || null, mensagem: dados.mensagem || '' } }));
                    }
                } catch (e) {
                    encerrarCard();
                    popupErro();
                }
            }

            btnRevisar.addEventListener('click', revisar);
            btnEditar.addEventListener('click', voltarAoFormulario);

            ligarGestoDeSegurar(btnConfirmar, iniciarHold, soltarHold);
            // Clique simples (mouse, toque, Enter ou Espaço) confirma as ações não destrutivas. O Confirmar aparece no
            // lugar do Revisar: o 2º clique de um duplo clique (detail > 1) ou um clique logo depois de entrar na etapa 2
            // não confirma, para ninguém gravar sem ver "Dados conferidos".
            btnConfirmar.addEventListener('click', (e) => {
                if (precisaSegurar || btnConfirmar.disabled || btnConfirmar.hidden) return;
                if (e.detail > 1 || performance.now() - entrouNaEtapa2Em < ESPERA_CLIQUE_MS) return;
                confirmarAcao();
            });
            btnConfirmar.addEventListener('keydown', (e) => {
                // Sem segurar, Enter/Espaço seguem o comportamento normal do botão (disparam o click), mas a repetição
                // automática de uma tecla segurada desde o Revisar não confirma.
                if (!precisaSegurar) {
                    if (e.repeat) e.preventDefault();
                    return;
                }
                if ((e.key === 'Enter' || e.key === ' ') && !e.repeat) {
                    e.preventDefault();
                    iniciarHold();
                }
            });
            btnConfirmar.addEventListener('keyup', (e) => {
                if (e.key === 'Enter' || e.key === ' ') soltarHold();
            });

            btnCancelar.addEventListener('click', () => {
                // Card vencido ("Fechar"): o servidor já deu o desfecho "expirado"; só sai da tela.
                if (card.classList.contains('card--expirado')) {
                    encerrarCard();
                    return;
                }
                encerrarSemGravar(token ? { token } : { proposta });
                encerrarCard();
                popupCancelado();
            });
        }
</script>

@include('partials.ficha-agendamento')
