import { router } from '@inertiajs/react';
import { useEffect, useRef, useState } from 'react';
import Workspace from '../Layouts/Workspace';
import Confirmacao from '../Components/Confirmacao';
import Aviso from '../Components/ui/Aviso';
import Botao from '../Components/ui/Botao';
import CaixaCarregando from '../Components/ui/CaixaCarregando';
import usarCartao from '../Components/usarCartao';
import AcoesCadastro from '../Components/AcoesCadastro';

// Cobranças e Vendas: a mesma tela com colunas e ações diferentes (o servidor manda as duas coisas).
const SELOS = { aberta: ['Aberta', ''], 'a receber': ['A receber', 'cad-atencao'], paga: ['Paga', 'cad-sucesso'], cancelada: ['Cancelada', 'aud-erro'] };
const PAGAMENTOS = { dinheiro: 'Dinheiro', pix: 'Pix', cartao: 'Cartão' };
const NUMERICAS = ['bruto', 'desconto', 'desconto_pct', 'total', 'estornado', 'liquido'];
const vazio = (v) => v === '' || v === null || v === undefined;

// `recibo`: link do comprovante (sem valor fiscal) das cobranças e vendas pagas; fica ao lado das ações, ou sozinho.
function AcoesFinanceiras({ opcoes, id, ocupado, abrir, recibo }) {
    const nome = 'registro ' + id;
    const verRecibo = recibo && <a className="botao" href={recibo} target="_blank" rel="noopener" aria-label={`Ver o recibo do ${nome}`}>Ver recibo</a>;
    if (!opcoes.length) return verRecibo || '—';
    const editar = opcoes.find(a => a.tool === 'editar_cobranca');
    const acoes = (!editar && opcoes.length === 1)
        ? <Botao aria-label={opcoes[0].rotulo + ' o ' + nome} disabled={ocupado} onClick={() => abrir(opcoes[0].tool, { id })}>{opcoes[0].rotulo}</Botao>
        : <AcoesCadastro nome={nome} tool={editar?.tool} rotulo={editar && `${editar.rotulo} o`}
            extras={opcoes.filter(a => a !== editar)} ocupado={ocupado} abrir={tool => abrir(tool, { id })} />;
    return <>{acoes}{verRecibo}</>;
}

export default function Financeiro({ titulo, rota, intro, erro, linhas, colunas, resumo, status, setor, opcoesStatus, acoes, podeNovaVenda = false }) {
    const { cartao, setCartao, abrindo, ocupado, setOcupado, erro: erroCartao, trava, abrir } = usarCartao();
    const [aviso, setAviso] = useState('');
    const [filtrando, setFiltrando] = useState(false);
    useEffect(() => {
        const aoVoltar = () => setFiltrando(false);
        window.addEventListener('pageshow', aoVoltar);
        return () => window.removeEventListener('pageshow', aoVoltar);
    }, []);
    // 29/11: depois de receber com o menor preço aplicado, o aviso diz o que mudou e a linha da cobrança fica destacada (a mesma
    // marcação do chat: linha-destaque). O id é o da linha em que o usuário abriu o card.
    const [destaque, setDestaque] = useState(null);
    const ultimoId = useRef(null);
    const aoMensagem = (texto) => { setAviso(texto); setDestaque(/Menor preço aplicado/.test(texto) ? ultimoId.current : null); router.reload(); };
    const abrirComId = (tool, params) => { ultimoId.current = params?.id ?? null; return abrir(tool, params); };
    const acoesDe = (s, l) => (l?.sem_acao ? [] : Object.values(acoes?.[s] ?? {}));
    const temRecibo = (l) => l.status === 'paga' && !l.sem_acao && ['/cobrancas', '/vendas'].includes(rota); // 29/11: comprovante sem valor fiscal
    const temAcao = linhas.some((l) => acoesDe(l.status, l).length > 0 || temRecibo(l));
    const prioridade = ['id', 'pet', rota === '/vendas' ? 'tutor' : 'servico', 'status', 'total', 'estornado', 'liquido'];
    const chaves = [...prioridade.filter(k => Object.hasOwn(colunas, k)), ...Object.keys(colunas).filter(k => !prioridade.includes(k))];

    return <Workspace titulo={titulo}>
        <header className="page-header cad-cabecalho">
            <p className="eyebrow">Financeiro</p>
            <h1>{titulo}</h1>
            <p className="intro">{intro}</p>
            {podeNovaVenda && <div className="painel__acoes"><a className="botao botao-principal" href="/vendas/nova">Nova venda</a></div>}
        </header>

        <form className="painel cad-filtros fin-filtros" method="GET" action={rota} aria-label="Filtros" onSubmit={() => setFiltrando(true)}>
            <div className="campo">
                <label htmlFor="status">Situação</label>
                <select id="status" name="status" defaultValue={status}>
                    <option value="">Todas</option>
                    {Object.entries(opcoesStatus).map(([v, r]) => <option key={v} value={v}>{r}</option>)}
                </select>
            </div>
            <div className="campo">
                <label htmlFor="setor">Setor</label>
                <select id="setor" name="setor" defaultValue={setor}>
                    <option value="">Todos</option>
                    <option value="clinica">Clínica</option>
                    <option value="petshop">Petshop</option>
                </select>
            </div>
            <Botao type="submit" variante="primario" disabled={filtrando}>Filtrar</Botao>
        </form>

        {filtrando && <CaixaCarregando texto="Consultando…" />}
        {!filtrando && erro && <Aviso tipo="erro" role="alert">{erro}</Aviso>}
        {erroCartao && <Aviso tipo="erro" role="alert">{erroCartao}</Aviso>}
        {aviso && <Aviso tipo="info" role="status">{aviso}</Aviso>}
        {abrindo && <CaixaCarregando texto="Abrindo o formulário…" />}
        {cartao && <Confirmacao key={cartao.proposta} proposta={cartao} adicionar={aoMensagem} trava={trava} ocupado={ocupado} definirOcupado={setOcupado}
            abrirFormulario={(tool, id) => abrirComId(tool, { id })} />}

        {!erro && !filtrando && <>
            <dl className="kpis kpis--3 fin-indicadores" aria-label="Soma do que está listado">
                <div className="kpi"><dt>Total listado</dt><dd>{resumo.total}</dd></div>
                <div className="kpi"><dt>Estornado</dt><dd>{resumo.estornado}</dd></div>
                <div className="kpi kpi--destaque"><dt>Líquido</dt><dd>{resumo.liquido}</dd><p>Só do que foi pago.</p></div>
            </dl>

            <section className="cad-resultados" aria-labelledby="fin-titulo">
                <header className="cad-resumo"><div><h2 id="fin-titulo">{titulo} encontradas</h2>
                    <span className="cad-conta">{resumo.registros} {resumo.registros === 1 ? 'registro retornado' : 'registros retornados'}</span></div></header>
                {resumo.registros >= 100 && <Aviso tipo="atencao">A lista mostra só os 100 registros mais novos. Use os filtros para ver os demais; a soma acima é só do que está listado.</Aviso>}

                {linhas.length === 0
                    ? <div className="cad-vazio" role="status">Nenhum registro com estes filtros.</div>
                    : <div className="tabela-rolagem tabela-empilha financeiro-mobile cad-tabela fin-tabela" tabIndex={0} role="region" aria-labelledby="fin-titulo">
                        <table role="table" aria-labelledby="fin-titulo">
                            <thead><tr>
                                {chaves.map((k) => <th key={k} scope="col" className={NUMERICAS.includes(k) ? 'num' : undefined}>{colunas[k]}</th>)}
                                {temAcao && <th scope="col" className="cad-col-acoes">Ações</th>}
                            </tr></thead>
                            <tbody>{linhas.map((l) => <tr key={l.id} className={destaque !== null && destaque === l.id ? 'linha-destaque' : undefined}>
                                {chaves.map((k) => <td key={k} data-rotulo={colunas[k]} className={NUMERICAS.includes(k) ? 'num' : undefined}>
                                    <div>{k === 'status'
                                        ? <span className={`cad-selo ${SELOS[l.status]?.[1] ?? ''}`}>{SELOS[l.status]?.[0] ?? (l.status || '—')}</span>
                                        : k === 'forma_pagamento' ? (PAGAMENTOS[l[k]] ?? (l[k] || '—'))
                                            : vazio(l[k]) ? '—' : l[k]}</div>
                                </td>)}
                                {temAcao && <td data-rotulo="Ação" className="cad-col-acoes"><AcoesFinanceiras opcoes={acoesDe(l.status, l)} id={l.id} ocupado={ocupado} abrir={abrirComId} recibo={temRecibo(l) ? `${rota}/${l.id}/recibo` : null} /></td>}
                            </tr>)}</tbody>
                        </table>
                    </div>}
            </section>
        </>}
    </Workspace>;
}
