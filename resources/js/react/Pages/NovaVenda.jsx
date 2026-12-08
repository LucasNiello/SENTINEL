import { useEffect, useId, useRef, useState } from 'react';
import Workspace from '../Layouts/Workspace';
import Aviso from '../Components/ui/Aviso';
import Botao from '../Components/ui/Botao';
import Reautenticacao from '../Components/Reautenticacao';
import ModalPin from '../Components/ModalPin';
import { cancelarProposta, csrf, pedir } from '../Components/usarCartao';

// Tela cheia de venda (01/12), no jeito de um caixa.
//   Produto: digitar o código (ou parte do nome) e Enter ("3*0042" lança 3), ou "Buscar produto" (F3) quando não há etiqueta.
//   Fechamento aqui mesmo: cliente e pet (opcionais: venda de balcão), forma de pagamento, desconto e PIN (janela no meio da tela).
// O servidor continua decidindo tudo (preço, setor, estoque, desconto, PIN): "Finalizar" chama formulário → revisar → confirmar numa ação só.
const reais = (c) => `R$ ${(Math.trunc(c / 100)).toLocaleString('pt-BR')},${String(Math.abs(c % 100)).padStart(2, '0')}`;
const ROTULO = { clinica: 'Clínica', petshop: 'Petshop' };
const PAGAMENTOS = [['dinheiro', 'Dinheiro'], ['pix', 'Pix'], ['cartao', 'Cartão'], ['', 'Pagar depois']];
const NUMERO = '[0-9]+([,.][0-9]{1,2})?';
const nomeCategoria = (c) => ({ racao: 'Ração', higiene: 'Higiene', internacao: 'Internação', farmacia: 'Farmácia' }[c] ?? c.charAt(0).toUpperCase() + c.slice(1));
const MAX_ITENS = 20;
// "43438531879" -> "434.385.318-79" (CPF) ou "12.345.678/0001-95" (CNPJ), enquanto digita.
const mascaraDoc = (v) => {
    const d = v.replace(/\D/g, '').slice(0, 14);
    return d.length <= 11
        ? d.replace(/^(\d{3})(\d)/, '$1.$2').replace(/^(\d{3})\.(\d{3})(\d)/, '$1.$2.$3').replace(/\.(\d{3})(\d)/, '.$1-$2')
        : d.replace(/^(\d{2})(\d)/, '$1.$2').replace(/^(\d{2})\.(\d{3})(\d)/, '$1.$2.$3').replace(/\.(\d{3})(\d)/, '.$1/$2').replace(/(\d{4})(\d)/, '$1-$2');
};
const rotuloDoc = (v) => (String(v).replace(/\D/g, '').length > 11 ? 'CNPJ' : 'CPF');
const num = (t) => { const n = Number(String(t).replace(',', '.')); return Number.isFinite(n) ? n : 0; };

async function consultar(filtros) {
    const dados = await pedir('/agente/consultar', { method: 'POST', headers: { 'Content-Type': 'application/json', 'X-CSRF-TOKEN': csrf() },
        body: JSON.stringify({ tool: 'consultar_catalogo', filtros }) });
    if (dados?.tipo !== 'resultado_leitura' || !Array.isArray(dados.resultado)) throw new Error(dados?.mensagem || 'Não consegui consultar o catálogo.');
    return dados.resultado;
}

// POST que devolve também as respostas de recusa (o fluxo precisa do corpo delas), sem lançar erro por status.
async function enviar(url, corpo) {
    const r = await fetch(url, { method: 'POST', credentials: 'same-origin', headers: { 'Content-Type': 'application/json', Accept: 'application/json', 'X-CSRF-TOKEN': csrf() }, body: JSON.stringify(corpo) });
    if (r.status === 401 || r.status === 419) { window.location.assign('/login'); throw new Error('Sessão expirada.'); }
    return { ok: r.ok, status: r.status, dados: await r.json().catch(() => null) };
}

const linhaNova = (item, quantidade) => ({ id: item.id, codigo: item.codigo, nome: item.nome_comercial, setor: item.setor, preco: item.preco_centavos, aceita: item.permite_desconto !== false,
    quantidade, novoPreco: '', precoMotivo: '', descTipo: 'percentual', descValor: '', descMotivo: '' });

export default function NovaVenda({ categorias = [] }) {
    const [texto, setTexto] = useState('');
    const [sugestoes, setSugestoes] = useState([]);
    const [marcada, setMarcada] = useState(0);
    const [carrinho, setCarrinho] = useState([]);
    const [erro, setErro] = useState('');
    const [aviso, setAviso] = useState('');
    const [concluida, setConcluida] = useState(null);
    const [buscando, setBuscando] = useState(false);
    const [cliente, setCliente] = useState(null); // { id, nome, documento, email, telefone, pets: [...] }
    const [petId, setPetId] = useState(null);
    const [pagamento, setPagamento] = useState(null);
    const [recebido, setRecebido] = useState('');
    const [geral, setGeral] = useState({ tipo: 'percentual', valor: '', motivo: '' });
    const [documento, setDocumento] = useState('');
    const [erros, setErros] = useState({}); // campo -> frase da recusa (o campo fica em destaque)
    const [finalizando, setFinalizando] = useState(false);
    const [problemas, setProblemas] = useState([]);
    const [pedindoPin, setPedindoPin] = useState(false);
    const [erroPin, setErroPin] = useState('');
    const [erroPinSeq, setErroPinSeq] = useState(0);
    const [esperaAte, setEsperaAte] = useState(0);
    const [agora, setAgora] = useState(() => Date.now());
    const campo = useRef(null);
    const ultimo = useRef(0);
    const proposta = useRef(null); // { id, chave }
    const token = useRef(null);
    const enviando = useRef(false);
    // 07/12: sair da tela (ou recarregar) cancela a venda proposta e não concluída; com o fechamento em andamento, não.
    useEffect(() => {
        const cancelar = () => { if (proposta.current && !enviando.current) { cancelarProposta(proposta.current.id); proposta.current = null; } };
        window.addEventListener('pagehide', cancelar);
        return () => { window.removeEventListener('pagehide', cancelar); cancelar(); };
    }, []);
    const autorizacao = useRef(null);
    const restantePin = Math.max(0, Math.ceil((esperaAte - agora) / 1000));
    useEffect(() => {
        if (esperaAte <= Date.now()) return undefined;
        const relogio = setInterval(() => setAgora(Date.now()), 1000);
        return () => clearInterval(relogio);
    }, [esperaAte]);

    const separar = (bruto) => {
        const m = bruto.trim().match(/^(\d{1,5})\s*[*xX]\s*(.+)$/);
        return m ? { quantidade: Math.max(1, parseInt(m[1], 10)), termo: m[2].trim() } : { quantidade: 1, termo: bruto.trim() };
    };
    const setorDoCarrinho = carrinho[0]?.setor ?? null;

    useEffect(() => {
        const { termo } = separar(texto);
        if (termo.length < 2 && !/^\d+$/.test(termo)) { setSugestoes([]); return undefined; }
        const numero = ++ultimo.current;
        const t = setTimeout(async () => {
            try {
                const lista = await consultar({ nome: termo });
                if (numero !== ultimo.current) return;
                setSugestoes(lista.slice(0, 8)); setMarcada(0); setErro('');
            } catch (e) { if (numero === ultimo.current) { setSugestoes([]); setErro(e.message); } }
        }, 200);
        return () => clearTimeout(t);
    }, [texto]);

    function lancar(item, quantidade = 1) {
        if (setorDoCarrinho !== null && item.setor !== setorDoCarrinho) { setAviso(`${item.nome_comercial} é de outro setor: a venda é de um setor só.`); return false; }
        if (!carrinho.some((l) => l.id === item.id) && carrinho.length >= MAX_ITENS) { setAviso(`A venda aceita até ${MAX_ITENS} itens diferentes.`); return false; }
        setCarrinho((atual) => {
            const existente = atual.find((l) => l.id === item.id);
            if (existente) return atual.map((l) => (l.id === item.id ? { ...l, quantidade: Math.min(100000, l.quantidade + quantidade) } : l));
            return [...atual, linhaNova(item, quantidade)];
        });
        setAviso(''); setErro(''); setConcluida(null); setProblemas([]);
        return true;
    }
    const lancarDoCampo = (item, quantidade) => { if (lancar(item, quantidade)) { setTexto(''); setSugestoes([]); } campo.current?.focus(); };

    async function confirmarEntrada() {
        const { quantidade, termo } = separar(texto);
        if (termo === '') return;
        setAviso('');
        try {
            const exato = sugestoes.find((s) => s.codigo === termo);
            if (exato) { lancarDoCampo(exato, quantidade); return; }
            const lista = await consultar({ nome: termo });
            const achado = lista.find((s) => s.codigo === termo) ?? (lista.length === 1 ? lista[0] : null);
            if (achado) lancarDoCampo(achado, quantidade);
            else if (sugestoes[marcada] && lista.length > 0) lancarDoCampo(sugestoes[marcada], quantidade);
            else setAviso(lista.length === 0 ? `Código ou produto "${termo}" não encontrado. Use "Buscar produto" (F3) para procurar pelo nome.` : 'Mais de um produto: escolha na lista.');
        } catch (e) { setErro(e.message); }
    }

    function teclas(e) {
        if (e.key === 'Enter') { e.preventDefault(); confirmarEntrada(); }
        else if (e.key === 'ArrowDown' && sugestoes.length) { e.preventDefault(); setMarcada((m) => (m + 1) % sugestoes.length); }
        else if (e.key === 'ArrowUp' && sugestoes.length) { e.preventDefault(); setMarcada((m) => (m - 1 + sugestoes.length) % sugestoes.length); }
        else if (e.key === 'Escape') { setTexto(''); setSugestoes([]); }
    }

    const mudar = (id, dados) => setCarrinho((a) => a.map((l) => (l.id === id ? { ...l, ...dados } : l)));
    const mudarQuantidade = (id, valor) => mudar(id, { quantidade: Math.max(1, Math.min(100000, parseInt(valor, 10) || 1)) });
    const somar = (id, d) => mudarQuantidade(id, (carrinho.find((l) => l.id === id)?.quantidade ?? 1) + d);
    const remover = (id) => { setCarrinho((a) => a.filter((l) => l.id !== id)); campo.current?.focus(); };
    const [cotacao, setCotacao] = useState(null);
    const [atualizacao, setAtualizacao] = useState(0);
    const pedidoCotacao = JSON.stringify({
        itens: carrinho.map(l => ({ catalogo_item_id: l.id, quantidade: l.quantidade })),
        ajustes: valoresDaVenda().ajustes, geral, recebido: pagamento === 'dinheiro' ? recebido : '',
    });
    const cotada = cotacao?.pedido === pedidoCotacao && cotacao.atualizacao === atualizacao ? cotacao : null;
    const total = carrinho.length ? cotada?.dados?.total_centavos : 0;
    useEffect(() => {
        if (!carrinho.length) return;
        const controle = new AbortController();
        const timer = setTimeout(async () => {
            try {
                const dados = await pedir('/vendas/previa', { method: 'POST', signal: controle.signal,
                    headers: { Accept: 'application/json', 'Content-Type': 'application/json', 'X-CSRF-TOKEN': csrf() }, body: pedidoCotacao });
                if (!Number.isSafeInteger(dados?.total_centavos)) throw new Error('Prévia da venda indisponível.');
                if (!controle.signal.aborted) setCotacao({ pedido: pedidoCotacao, atualizacao, dados });
            } catch (e) {
                if (!controle.signal.aborted) setCotacao({ pedido: pedidoCotacao, atualizacao, erro: e.message });
            }
        }, 350);
        return () => { clearTimeout(timer); controle.abort(); };
    }, [pedidoCotacao, atualizacao, carrinho.length]);
    const unidades = carrinho.reduce((s, l) => s + l.quantidade, 0);
    const saldo = cotada?.dados?.saldo_centavos;

    function descartarProposta() {
        if (proposta.current) cancelarProposta(proposta.current.id);
        proposta.current = null;
    }

    function zerar() {
        setCarrinho([]); setTexto(''); setSugestoes([]); setAviso(''); setCliente(null); setPetId(null); setPagamento(null); setRecebido('');
        setGeral({ tipo: 'percentual', valor: '', motivo: '' }); setDocumento(''); setErros({}); setProblemas([]); setPedindoPin(false); descartarProposta(); token.current = null;
    }

    // ---- fechamento: formulário → revisar → (PIN) → confirmar ----
    function valoresDaVenda() {
        return {
            forma_pagamento: pagamento ?? '', documento: cliente?.documento ? '' : documento, tutor_id: cliente ? String(cliente.id) : '', pet_id: petId ? String(petId) : '',
            ajustes: carrinho.map((l) => ({ catalogo_item_id: l.id, preco: l.novoPreco, preco_motivo: l.precoMotivo, desc_tipo: l.descTipo, desc_valor: l.descValor, desc_motivo: l.descMotivo })),
            desconto_tipo: geral.tipo, desconto_valor: geral.valor, desconto_motivo: geral.motivo,
        };
    }
    const frases = (dados) => {
        const deCampos = (dados?.formulario?.campos ?? []).filter((c) => c.erro).map((c) => `${c.rotulo}: ${c.erro}`);
        const previa = dados?.formulario?.edicao_venda?.erro_previa;
        return [...new Set([dados?.formulario?.erro, previa, ...deCampos, dados?.mensagem].filter(Boolean))];
    };

    // Liga cada frase de recusa do servidor ao campo dela: o campo fica destacado, ganha a frase e o foco vai para o primeiro.
    function destacar(frasesDaRecusa) {
        const m = {};
        for (const p of frasesDaRecusa) {
            const linha = carrinho.find((l) => p.includes(l.nome));
            if (/motivo do desconto geral/i.test(p)) m.geral_motivo = p;
            else if (/desconto geral|Nenhuma linha da venda aceita/i.test(p)) m.geral_valor = p;
            else if (linha && /motivo da mudança de preço/i.test(p)) m[`preco_motivo:${linha.id}`] = p;
            else if (linha && /motivo do desconto/i.test(p)) m[`desc_motivo:${linha.id}`] = p;
            else if (linha && /preço/i.test(p)) m[`preco:${linha.id}`] = p;
            else if (linha && /desconto/i.test(p)) m[`desc:${linha.id}`] = p;
            else if (/CPF ou CNPJ/i.test(p)) m.documento = p;
            else if (/forma de pagamento/i.test(p)) m.pagamento = p;
            else if (/pet informado|pet .*arquivado/i.test(p)) m.cliente = p;
            else if (/desconto/i.test(p)) m.geral_valor = p;
        }
        setErros(m);
        setTimeout(() => { const el = document.querySelector('[data-erro="1"]'); el?.scrollIntoView({ block: 'center', behavior: 'smooth' }); el?.focus?.({ preventScroll: true }); }, 50);
    }
    const falhar = (lista) => { setProblemas(lista); destacar(lista); };
    const limparErro = (chave) => setErros((e) => (e[chave] ? Object.fromEntries(Object.entries(e).filter(([k]) => k !== chave)) : e));

    async function finalizar() {
        if (enviando.current || pedindoPin || carrinho.length === 0 || total == null) return;
        if (pagamento === null) { falhar(['Escolha a forma de pagamento (ou "Pagar depois" para deixar em aberto). A forma de pagamento é obrigatória.']); return; }
        enviando.current = true;
        setFinalizando(true); setProblemas([]); setErros({}); setConcluida(null);
        try {
            const itens = carrinho.map((l) => ({ catalogo_item_id: l.id, quantidade: l.quantidade }));
            const chave = JSON.stringify(itens);
            if (proposta.current && proposta.current.chave !== chave) { enviar('/agente/cancelar', { proposta: proposta.current.id }).catch(() => {}); proposta.current = null; }
            if (!proposta.current) {
                const f = await enviar('/agente/formulario', { tool: 'registrar_venda', itens });
                if (f.dados?.tipo !== 'confirmacao_pendente' || typeof f.dados.proposta !== 'string') { falhar(frases(f.dados).length ? frases(f.dados) : ['Não foi possível abrir a venda. Tente novamente.']); return; }
                proposta.current = { id: f.dados.proposta, chave };
            }
            const r = await enviar('/agente/revisar', { proposta: proposta.current.id, valores: valoresDaVenda() });
            if (r.dados?.tipo !== 'revisada' || typeof r.dados.token !== 'string') { falhar(frases(r.dados).length ? frases(r.dados) : ['A revisão não passou. Nada foi gravado.']); return; }
            const revisada = r.dados.formulario?.edicao_venda?.financeiro;
            const linhas = r.dados.formulario?.edicao_venda?.linhas ?? [];
            const mesmaLinha = l => cotada.dados.linhas.some(q => q.catalogo_item_id === l.catalogo_item_id
                && q.preco_unitario_centavos === l.preco_unitario_centavos && q.subtotal_centavos === l.subtotal_centavos);
            if (!revisada || revisada.total_centavos !== total || linhas.length !== carrinho.length || !linhas.every(mesmaLinha)) {
                setAtualizacao(n => n + 1);
                falhar(['Confira os valores atualizados e finalize novamente.']);
                return;
            }
            token.current = r.dados.token;
            if (r.dados.formulario?.reautenticar) { setErroPin(''); setPedindoPin(true); return; }
            await confirmar(null);
        } catch (e) { setProblemas([e.message || 'Não foi possível concluir. A venda pode ter sido processada; confira em Vendas antes de tentar de novo.']); } finally { enviando.current = false; setFinalizando(false); }
    }

    async function confirmar(credenciais) {
        const c = await enviar('/agente/confirmar', { token: token.current, ...(credenciais ?? {}) });
        if (c.dados?.tipo === 'resultado_escrita') {
            const venda = c.dados.resultado;
            const mensagem = c.dados.mensagem ?? 'Venda registrada.';
            const trocoC = pagamento === 'dinheiro' && saldo > 0 && Number(venda?.total_centavos) === total ? saldo : 0;
            zerar();
            setConcluida({ mensagem, id: venda?.id ?? null, paga: venda?.status === 'paga', troco: trocoC });
            window.scrollTo({ top: 0 }); setTimeout(() => campo.current?.focus(), 0);
            return;
        }
        if (c.dados?.codigo === 'AI_STATE_CHANGED') {
            setAtualizacao(n => n + 1);
            token.current = null;
        }
        if (c.dados?.proposta_aberta) {
            if (typeof c.dados.token === 'string' && c.dados.token) token.current = c.dados.token;
            if (c.dados.erros?.senha_admin) {
                setPedindoPin(true); autorizacao.current?.limpar(); setErroPin(c.dados.erros.senha_admin); setErroPinSeq((n) => n + 1);
                if (c.dados.segundos) { setAgora(Date.now()); setEsperaAte(Date.now() + c.dados.segundos * 1000); }
                return;
            }
        }
        // Estado mudou (preço, estoque) ou proposta encerrada: a próxima tentativa abre outra.
        if (!c.dados?.proposta_aberta) descartarProposta();
        setPedindoPin(false);
        falhar(frases(c.dados).length ? frases(c.dados) : ['Não foi possível confirmar. Nada foi gravado.']);
    }

    async function autorizarComPin() {
        if (enviando.current || restantePin > 0 || !autorizacao.current?.validar()) return;
        enviando.current = true;
        setFinalizando(true);
        try { await confirmar(autorizacao.current.consumir()); } catch (e) { setPedindoPin(false); setProblemas([e.message || 'Não foi possível confirmar.']); } finally { enviando.current = false; setFinalizando(false); }
    }

    // Atalhos: F2 finaliza, F3 abre a busca de produto.
    useEffect(() => {
        const aoTeclar = (e) => {
            if (e.key === 'F2') { e.preventDefault(); finalizar(); }
            if (e.key === 'F3' && !enviando.current && !pedindoPin) { e.preventDefault(); setBuscando(true); }
        };
        window.addEventListener('keydown', aoTeclar);
        return () => window.removeEventListener('keydown', aoTeclar);
    });
    useEffect(() => { campo.current?.focus(); }, []);

    return <Workspace titulo="Nova venda" cheia>
        <div className="pdv-barra">
            <a className="botao" href="/vendas">← Vendas</a>
            <h1>Nova venda</h1>
            <span className="pdv-barra__dica">Enter adiciona · 3*código lança 3 · F3 busca · F2 finaliza</span>
        </div>

        {concluida && <Aviso tipo="sucesso" role="status">{concluida.mensagem}{' '}
            {concluida.troco > 0 && <strong>Troco: {reais(concluida.troco)}. </strong>}
            {concluida.id && concluida.paga && <a href={`/vendas/${concluida.id}/recibo`} target="_blank" rel="noopener">Ver recibo</a>}
            {' '}<span>Pronto para a próxima venda.</span></Aviso>}

        <div className="pdv" inert={finalizando || pedindoPin}>
            <div className="pdv__entrada">
                <label htmlFor="pdv-codigo">Código ou nome do produto</label>
                <div className="pdv__linha">
                    <input id="pdv-codigo" ref={campo} type="text" className="pdv__campo" value={texto} maxLength={100} autoComplete="off" disabled={finalizando}
                        placeholder="Digite o código e Enter" role="combobox" aria-expanded={sugestoes.length > 0} aria-controls="pdv-sugestoes"
                        onChange={(e) => { setTexto(e.target.value); setAviso(''); }} onKeyDown={teclas} />
                    <Botao variante="secundario" className="pdv__buscar" disabled={finalizando} onClick={() => setBuscando(true)}>Buscar produto (F3)</Botao>
                </div>
                {sugestoes.length > 0 && <ul id="pdv-sugestoes" className="pdv__sugestoes" role="listbox">
                    {sugestoes.map((s, i) => {
                        const outro = setorDoCarrinho !== null && s.setor !== setorDoCarrinho;
                        return <li key={s.id} role="option" aria-selected={i === marcada} aria-disabled={outro} className={`${i === marcada ? 'is-marcada' : ''} ${outro ? 'is-bloqueada' : ''}`}
                            onMouseDown={(e) => { e.preventDefault(); lancarDoCampo(s, separar(texto).quantidade); }}>
                            <span className="pdv__cod">{s.codigo}</span><span className="pdv__nome">{s.nome_comercial}</span>
                            <span className="pdv__meta">{ROTULO[s.setor]}{s.controla_estoque ? ` · estoque ${s.estoque}` : ''}</span><span className="pdv__preco">{reais(s.preco_centavos)}</span>
                        </li>;
                    })}
                </ul>}
                {erro && <Aviso tipo="erro" role="alert">{erro}</Aviso>}
                {aviso && <Aviso tipo="atencao" role="status">{aviso}</Aviso>}
            </div>

            <div className="pdv__cupom">
                {carrinho.length === 0
                    ? <p className="vazio">Venda vazia. Digite um código ou use "Buscar produto".</p>
                    : <div className="tabela-rolagem pdv__itens" tabIndex={0} role="region" aria-label="Itens da venda"><table>
                        <thead><tr><th scope="col">Cód.</th><th scope="col">Item</th><th scope="col" className="num">Unit.</th><th scope="col">Qtd.</th><th scope="col">Desconto</th><th scope="col" className="num">Subtotal</th><th scope="col"><span className="sr-only">Ação</span></th></tr></thead>
                        <tbody>{carrinho.map((l) => <LinhaDoCarrinho key={l.id} l={l} precos={cotada?.dados?.linhas.find(item => item.catalogo_item_id === l.id)} mudar={mudar} somar={somar} mudarQuantidade={mudarQuantidade} remover={remover} bloqueado={finalizando} erros={erros} limparErro={limparErro} />)}</tbody>
                    </table></div>}
            </div>

            <aside className="pdv__total" aria-label="Fechamento da venda">
                <ClienteDaVenda cliente={cliente} petId={petId} aoCliente={(c, p) => { setCliente(c); setPetId(p); setProblemas([]); setErros({}); }} aoPet={setPetId} bloqueado={finalizando}
                    documento={documento} aoDocumento={(v) => { setDocumento(v); limparErro('documento'); }} erroDoc={erros.documento} />
                {erros.cliente && <Aviso tipo="erro" role="alert">{erros.cliente}</Aviso>}

                <div className={`pdv-pag${erros.pagamento ? ' pdv-pag--erro' : ''}`} role="group" aria-label="Forma de pagamento">
                    <span className="pdv__rotulo">Pagamento</span>
                    <div className="pdv-pag__chips">{PAGAMENTOS.map(([v, r], i) => <button key={r} type="button" aria-pressed={pagamento === v} disabled={finalizando} data-erro={erros.pagamento && i === 0 ? '1' : undefined} onClick={() => { setPagamento(v); setProblemas([]); limparErro('pagamento'); }}>{r}</button>)}</div>
                    {erros.pagamento && <small className="pdv-erro" role="alert">Escolha como o cliente vai pagar.</small>}
                </div>

                <div className="valor-tipo">
                    <label htmlFor="pdv-geral">Desconto geral</label>
                    <span className="valor-tipo__grupo">
                        <input id="pdv-geral" inputMode="decimal" maxLength={12} pattern={NUMERO} value={geral.valor} disabled={finalizando || carrinho.length === 0} className={erros.geral_valor ? 'campo-invalido' : undefined} aria-invalid={erros.geral_valor ? true : undefined} data-erro={erros.geral_valor ? '1' : undefined} onChange={(e) => { setGeral({ ...geral, valor: e.target.value }); limparErro('geral_valor'); }} />
                        <select aria-label="Tipo do desconto geral" value={geral.tipo} disabled={finalizando} onChange={(e) => setGeral({ ...geral, tipo: e.target.value })}><option value="percentual">%</option><option value="reais">R$</option></select>
                    </span>
                    {erros.geral_valor ? <small className="pdv-erro" role="alert">{erros.geral_valor}</small> : <small>Pede o PIN · vale nos itens sem ajuste</small>}
                    {/[1-9]/.test(geral.valor) && <><input aria-label="Motivo do desconto geral" placeholder="Motivo do desconto" required maxLength={200} value={geral.motivo} className={erros.geral_motivo ? 'campo-invalido' : undefined} aria-invalid={erros.geral_motivo ? true : undefined} data-erro={erros.geral_motivo ? '1' : undefined} onChange={(e) => { setGeral({ ...geral, motivo: e.target.value }); limparErro('geral_motivo'); }} />{erros.geral_motivo && <small className="pdv-erro" role="alert">Informe o motivo do desconto geral.</small>}</>}
                </div>

                <div className="pdv__soma">
                    <span className="pdv__rotulo">Total da venda</span>
                    <strong className="pdv__valor">{total == null ? '—' : reais(total)}</strong>
                    <span className="pdv__rotulo">{carrinho.length} {carrinho.length === 1 ? 'item' : 'itens'} · {unidades} {unidades === 1 ? 'unidade' : 'unidades'}</span>
                </div>

                {pagamento === 'dinheiro' && <div className="valor-tipo">
                    <label htmlFor="pdv-recebido">Valor recebido (R$)</label>
                    <input id="pdv-recebido" inputMode="decimal" maxLength={12} pattern={NUMERO} value={recebido} onChange={(e) => setRecebido(e.target.value)} />
                    {saldo != null && <small>{saldo >= 0 ? <strong>Troco: {reais(saldo)}</strong> : `Faltam ${reais(-saldo)}`}</small>}
                </div>}

                {cotada?.erro && <Aviso tipo="erro" role="alert">{cotada.erro} <Botao onClick={() => setAtualizacao(n => n + 1)}>Consultar novamente</Botao></Aviso>}
                {problemas.length > 0 && <Aviso tipo="erro" role="alert">{problemas.map((p, i) => <span key={i} style={{ display: 'block' }}>{p}</span>)}</Aviso>}
                <small>O servidor recalcula o preço e confere estoque e desconto ao finalizar.</small>
                <Botao variante="primario" disabled={carrinho.length === 0 || total == null || finalizando || pedindoPin} onClick={finalizar}>{finalizando ? 'Finalizando…' : 'Finalizar venda (F2)'}</Botao>
                {carrinho.length > 0 && <Botao variante="secundario" disabled={finalizando} onClick={() => { zerar(); campo.current?.focus(); }}>Limpar venda</Botao>}
            </aside>
        </div>

        {pedindoPin && <ModalPin ocupado={finalizando} restante={restantePin} aoAutorizar={autorizarComPin}
            aoVoltar={() => { autorizacao.current?.limpar(); setErroPin(''); setPedindoPin(false); }}>
            <Reautenticacao ref={autorizacao} tipo="estorno" bloqueado={finalizando}
                erro={restantePin > 0 ? `${erroPin.replace(/ Aguarde.*$/, '')} Aguarde ${restantePin} s para tentar de novo.`.trim() : erroPin}
                erroSeq={erroPinSeq} aoDigitar={() => { if (restantePin === 0) setErroPin(''); }} />
        </ModalPin>}

        {buscando && <BuscaProduto categorias={categorias} setorDoCarrinho={setorDoCarrinho} carrinho={carrinho} aoEscolher={(i) => lancar(i, 1)}
            aoFechar={() => { setBuscando(false); setTimeout(() => campo.current?.focus(), 0); }} />}
    </Workspace>;
}

// Uma linha do cupom, com o desconto (valor + símbolo) e, se preciso, o preço e os motivos na linha de baixo.
function LinhaDoCarrinho({ l, precos, mudar, somar, mudarQuantidade, remover, bloqueado, erros, limparErro }) {
    const erroDe = (k) => erros[`${k}:${l.id}`];
    const marca = (k) => ({ className: erroDe(k) ? 'campo-invalido' : undefined, 'aria-invalid': erroDe(k) ? true : undefined, 'data-erro': erroDe(k) ? '1' : undefined });
    const [precoAberto, setPrecoAberto] = useState(false);
    const mudouPreco = l.novoPreco !== '' && Math.round(num(l.novoPreco) * 100) !== l.preco;
    const comDesconto = !mudouPreco && l.aceita && /[1-9]/.test(l.descValor);
    return <>
        <tr>
            <td>{l.codigo}</td><td>{l.nome}</td><td className="num">{precos ? reais(precos.preco_unitario_centavos) : '—'}</td>
            <td className="pdv__qtdcol">
                <button type="button" className="pdv__passo" aria-label={`Diminuir ${l.nome}`} disabled={bloqueado} onClick={() => somar(l.id, -1)}>−</button>
                <input type="number" className="pdv__qtd" min={1} max={100000} value={l.quantidade} disabled={bloqueado} aria-label={`Quantidade de ${l.nome}`} onChange={(e) => mudarQuantidade(l.id, e.target.value)} />
                <button type="button" className="pdv__passo" aria-label={`Aumentar ${l.nome}`} disabled={bloqueado} onClick={() => somar(l.id, 1)}>+</button>
            </td>
            <td>{l.aceita && !mudouPreco
                ? <span className="valor-tipo__grupo valor-tipo__grupo--curto">
                    <input inputMode="decimal" maxLength={12} pattern={NUMERO} aria-label={`Desconto de ${l.nome}`} value={l.descValor} disabled={bloqueado} {...marca('desc')} onChange={(ev) => { mudar(l.id, { descValor: ev.target.value }); limparErro(`desc:${l.id}`); }} />
                    <select aria-label={`Tipo do desconto de ${l.nome}`} value={l.descTipo} disabled={bloqueado} onChange={(e) => mudar(l.id, { descTipo: e.target.value })}><option value="percentual">%</option><option value="reais">R$</option></select>
                </span>
                : <small>{mudouPreco ? 'Preço mudado' : 'Sem desconto'}</small>}
                <button type="button" className="pdv__link" disabled={bloqueado} onClick={() => setPrecoAberto((v) => !v)}>{precoAberto ? 'fechar preço' : 'alterar preço'}</button></td>
            <td className="num">{precos ? reais(precos.subtotal_centavos) : '—'}</td>
            <td><Botao variante="fantasma" aria-label={`Tirar ${l.nome} da venda`} disabled={bloqueado} onClick={() => remover(l.id)}>Tirar</Botao></td>
        </tr>
        {(precoAberto || mudouPreco || comDesconto || erroDe('preco') || erroDe('desc_motivo') || erroDe('preco_motivo')) && <tr className="pdv__ajuste">
            <td colSpan={7}>
                {(precoAberto || mudouPreco) && <label>Preço unitário (R$){' '}
                    <input inputMode="decimal" maxLength={12} pattern={NUMERO} placeholder={(l.preco / 100).toFixed(2).replace('.', ',')} value={l.novoPreco} disabled={bloqueado} {...marca('preco')}
                        onChange={(ev) => { mudar(l.id, { novoPreco: ev.target.value, ...(ev.target.value !== '' ? { descValor: '', descMotivo: '' } : {}) }); limparErro(`preco:${l.id}`); }} /> <small>Vazio = preço do catálogo · mudar o preço pede o PIN</small></label>}
                {mudouPreco && <label>Motivo da mudança de preço <input required maxLength={200} value={l.precoMotivo} disabled={bloqueado} {...marca('preco_motivo')} onChange={(ev) => { mudar(l.id, { precoMotivo: ev.target.value }); limparErro(`preco_motivo:${l.id}`); }} />{erroDe('preco_motivo') && <small className="pdv-erro" role="alert">Informe o motivo da mudança de preço.</small>}</label>}
                {comDesconto && <label>Motivo do desconto <input required maxLength={200} value={l.descMotivo} disabled={bloqueado} {...marca('desc_motivo')} onChange={(ev) => { mudar(l.id, { descMotivo: ev.target.value }); limparErro(`desc_motivo:${l.id}`); }} />{erroDe('desc_motivo') ? <small className="pdv-erro" role="alert">Informe o motivo do desconto.</small> : <small>Acima de 10% pede o PIN</small>}</label>}
            </td>
        </tr>}
    </>;
}

// Cliente e pet (opcionais): busca por nome, CPF/CNPJ, telefone ou nome do pet; ao escolher, os dados do cadastro ficam à vista.
// Os pets listados são só os do cliente escolhido (por id), então nomes iguais de donos diferentes nunca se misturam.
function ClienteDaVenda({ cliente, petId, aoCliente, aoPet, bloqueado, documento, aoDocumento, erroDoc }) {
    const id = useId();
    const [busca, setBusca] = useState('');
    const [lista, setLista] = useState([]);
    const [msg, setMsg] = useState('');
    const ultimo = useRef(0);
    useEffect(() => {
        const termo = busca.trim();
        if (termo.length < 2) { setLista([]); setMsg(''); return undefined; }
        const n = ++ultimo.current;
        const t = setTimeout(async () => {
            try {
                const d = await pedir(`/clientes/dados?busca=${encodeURIComponent(termo)}`);
                if (n !== ultimo.current) return;
                setLista(d?.clientes ?? []); setMsg((d?.clientes ?? []).length === 0 ? 'Nenhum cliente encontrado: a venda segue sem cadastro.' : '');
            } catch (e) { if (n === ultimo.current) { setLista([]); setMsg(e.message); } }
        }, 250);
        return () => clearTimeout(t);
    }, [busca]);

    async function escolher(resumo) {
        try {
            const d = await pedir(`/clientes/dados?cliente=${resumo.id}`);
            const c = d?.cliente;
            if (!c) throw new Error('Cliente não encontrado.');
            const ativos = (c.pets ?? []).filter((p) => !p.arquivado);
            const achado = (resumo.pets ?? []).filter((p) => p.achado && !p.arquivado);
            aoCliente({ ...c, pets: ativos }, achado.length === 1 ? achado[0].id : ativos.length === 1 ? ativos[0].id : null);
            setBusca(''); setLista([]);
        } catch (e) { setMsg(e.message); }
    }

    if (cliente) {
        return <div className="pdv-cliente" role="group" aria-label="Cliente da venda">
            <div className="pdv-cliente__topo"><strong>{cliente.nome}</strong><button type="button" className="pdv__link" disabled={bloqueado} onClick={() => aoCliente(null, null)}>Trocar / tirar</button></div>
            {cliente.documento
                ? <p className="pdv-cliente__doc"><span>{rotuloDoc(cliente.documento)}:</span> <strong>{cliente.documento}</strong> <small>(já vai na nota)</small></p>
                : <CampoDocumento id={`${id}-doc`} rotulo="CPF/CNPJ do cliente" valor={documento} aoMudar={aoDocumento} erro={erroDoc} bloqueado={bloqueado}
                    dica="Este cadastro não tem documento. O que você digitar vai na nota e fica salvo no cadastro para as próximas vendas." />}
            <dl>
                {cliente.telefone && <><dt>Telefone</dt><dd>{cliente.telefone}</dd></>}
                {cliente.email && <><dt>E-mail</dt><dd>{cliente.email}</dd></>}
            </dl>
            <fieldset className="pdv-cliente__pets" disabled={bloqueado}>
                <legend>Pet</legend>
                <label><input type="radio" name={`${id}-pet`} checked={petId === null} onChange={() => aoPet(null)} /> Só o cliente</label>
                {cliente.pets.map((p) => <label key={p.id}><input type="radio" name={`${id}-pet`} checked={petId === p.id} onChange={() => aoPet(p.id)} /> {p.nome}{p.especie ? ` · ${p.especie}` : ''}{p.raca ? ` · ${p.raca}` : ''}</label>)}
                {cliente.pets.length === 0 && <small>Este cliente não tem pet ativo.</small>}
            </fieldset>
        </div>;
    }
    return <div className="pdv-cliente">
        <label htmlFor={`${id}-busca`}>Cliente ou pet <small>(opcional · venda de balcão sem cadastro)</small></label>
        <input id={`${id}-busca`} type="search" value={busca} maxLength={60} autoComplete="off" placeholder="Nome, CPF/CNPJ, telefone ou pet" disabled={bloqueado} onChange={(e) => setBusca(e.target.value)} />
        {lista.length > 0 && <ul className="pdv-cliente__lista">{lista.map((c) => <li key={c.id}><button type="button" onClick={() => escolher(c)}>
            <strong>{c.nome}</strong>{c.documento ? <small> · {c.documento}</small> : null}{c.telefone ? <small> · {c.telefone}</small> : null}
            <small className="pdv-cliente__pets-linha">{(c.pets ?? []).filter((p) => !p.arquivado).map((p) => p.nome).join(', ') || 'sem pets'}</small>
        </button></li>)}</ul>}
        {msg && <small>{msg}</small>}
        <CampoDocumento id={`${id}-doc`} rotulo="CPF/CNPJ na nota (opcional)" valor={documento} aoMudar={aoDocumento} erro={erroDoc} bloqueado={bloqueado}
            dica="Só vai na nota: cliente sem cadastro não tem o documento salvo." />
    </div>;
}

// CPF/CNPJ com máscara enquanto digita; o servidor confere os dígitos e a recusa aparece aqui, no próprio campo.
function CampoDocumento({ id, rotulo, valor, aoMudar, erro, bloqueado, dica }) {
    return <div className="valor-tipo">
        <label htmlFor={id}>{rotulo}</label>
        <input id={id} inputMode="numeric" maxLength={18} autoComplete="off" value={valor} disabled={bloqueado} placeholder="000.000.000-00"
            className={erro ? 'campo-invalido' : undefined} aria-invalid={erro ? true : undefined} data-erro={erro ? '1' : undefined} onChange={(e) => aoMudar(mascaraDoc(e.target.value))} />
        {erro ? <small className="pdv-erro" role="alert">O CPF ou CNPJ não confere: confira os dígitos.</small> : <small>{dica}</small>}
    </div>;
}

// Busca no catálogo (sem etiqueta ou código de barras): nome em qualquer ordem, sem acento nem maiúscula, e filtro por categoria.
function BuscaProduto({ categorias, setorDoCarrinho, carrinho, aoEscolher, aoFechar }) {
    const [termo, setTermo] = useState('');
    const [categoria, setCategoria] = useState('');
    const [itens, setItens] = useState(null);
    const [erro, setErro] = useState('');
    const [recemAdicionado, setRecemAdicionado] = useState(null);
    const dialogo = useRef(null);
    const ultimo = useRef(0);

    useEffect(() => { dialogo.current?.showModal(); }, []);
    useEffect(() => {
        const numero = ++ultimo.current;
        const t = setTimeout(async () => {
            try {
                const lista = await consultar({ ...(termo.trim() ? { nome: termo.trim() } : {}), ...(categoria ? { categoria } : {}) });
                if (numero === ultimo.current) { setItens(lista); setErro(''); }
            } catch (e) { if (numero === ultimo.current) { setItens([]); setErro(e.message); } }
        }, 200);
        return () => clearTimeout(t);
    }, [termo, categoria]);

    const noCarrinho = (id) => carrinho.find((l) => l.id === id)?.quantidade ?? 0;
    const escolher = (i) => { if (aoEscolher(i)) { setRecemAdicionado(i.id); setTimeout(() => setRecemAdicionado(null), 1200); } };

    return <dialog ref={dialogo} className="pdv-busca" aria-labelledby="pdv-busca-titulo" onClose={aoFechar} onCancel={aoFechar}>
        <header className="pdv-busca__topo">
            <h2 id="pdv-busca-titulo">Buscar produto</h2>
            <button type="button" className="pdv-busca__fechar" onClick={() => dialogo.current?.close()}>Fechar (Esc)</button>
        </header>
        <input type="search" className="pdv__campo" autoFocus value={termo} maxLength={100} autoComplete="off" placeholder="Nome do produto (ex.: antiinflamatorio, racao premium)"
            aria-label="Nome do produto" onChange={(e) => setTermo(e.target.value)} />
        <div className="pdv-busca__chips" role="group" aria-label="Categoria">
            <button type="button" aria-pressed={categoria === ''} onClick={() => setCategoria('')}>Todas</button>
            {categorias.map((c) => <button key={c} type="button" aria-pressed={categoria === c} onClick={() => setCategoria(c)}>{nomeCategoria(c)}</button>)}
        </div>
        {erro && <Aviso tipo="erro" role="alert">{erro}</Aviso>}
        <div className="pdv-busca__lista" role="region" aria-label="Produtos encontrados" tabIndex={0}>
            {itens === null ? <p className="vazio">Consultando…</p>
                : itens.length === 0 ? <p className="vazio">Nenhum produto encontrado.</p>
                    : <table><thead><tr><th scope="col">Cód.</th><th scope="col">Produto</th><th scope="col">Setor</th><th scope="col" className="num">Estoque</th><th scope="col" className="num">Preço</th><th scope="col"><span className="sr-only">Ação</span></th></tr></thead>
                        <tbody>{itens.slice(0, 60).map((i) => {
                            const outro = setorDoCarrinho !== null && i.setor !== setorDoCarrinho;
                            const qtd = noCarrinho(i.id);
                            return <tr key={i.id} className={i.controla_estoque && i.estoque <= 0 ? 'pdv-busca__zerado' : undefined}>
                                <td>{i.codigo}</td><td>{i.nome_comercial}</td><td>{ROTULO[i.setor]}</td>
                                <td className="num">{i.controla_estoque ? i.estoque : '—'}</td><td className="num">{reais(i.preco_centavos)}</td>
                                <td><Botao variante="primario" disabled={outro} title={outro ? 'A venda é de um setor só.' : undefined} aria-label={`Adicionar ${i.nome_comercial} à venda`} onClick={() => escolher(i)}>
                                    {recemAdicionado === i.id ? '✓ Adicionado' : qtd > 0 ? `Adicionar (${qtd} na venda)` : 'Adicionar'}</Botao></td>
                            </tr>;
                        })}</tbody></table>}
            {itens && itens.length > 60 && <p className="campo-info">Mostrando 60 de {itens.length}. Digite mais do nome ou escolha uma categoria.</p>}
        </div>
    </dialog>;
}
