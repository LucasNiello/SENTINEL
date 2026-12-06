import Workspace from '../Layouts/Workspace';
import { useEffect, useState } from 'react';
import Botao from '../Components/ui/Botao';
import CaixaCarregando from '../Components/ui/CaixaCarregando';

// Mesmo formato do servidor (ResultadosClinica::reais): "R$ 1.234,56", com sinal de menos tipográfico.
const reais = (c) => `${c < 0 ? '−' : ''}R$ ${Math.floor(Math.abs(c) / 100).toLocaleString('pt-BR')},${String(Math.abs(c) % 100).padStart(2, '0')}`;

export default function Resultados({ r, periodo, periodos, dia, rotuloPeriodo, nomes, anterior, proximo, hoje }) {
    const link = (troca) => `/resultados?${new URLSearchParams({ periodo, dia, ...troca })}`;
    const [consultando, setConsultando] = useState(false);
    useEffect(() => {
        const voltar = () => setConsultando(false);
        window.addEventListener('pageshow', voltar);
        return () => window.removeEventListener('pageshow', voltar);
    }, []);
    // Barra de proporção por setor (largura = parte do faturamento); o número está sempre ao lado.
    const parte = (valor) => (r.faturamento > 0 ? Math.round((valor * 100) / r.faturamento) : 0);

    return <Workspace titulo="Resultados">
        <header className="page-header cad-cabecalho">
            <p className="eyebrow">Gestão financeira</p>
            <h1>Resultados da clínica e do petshop</h1>
            <p className="intro">Faturamento do que foi pago no período, menos estornos e despesas. Valores simulados: não há caixa, banco nem imposto.</p>
        </header>

        <div className="resultado-controles">
            <form method="GET" action="/resultados" onSubmit={() => setConsultando(true)}>
                <div className="campo"><label htmlFor="periodo">Período</label>
                    <select id="periodo" name="periodo" defaultValue={periodo}>{Object.entries(periodos).map(([chave, rotulo]) => <option key={chave} value={chave}>{rotulo}</option>)}</select>
                </div>
                <input type="hidden" name="dia" value={dia} />
                <Botao type="submit">Aplicar</Botao>
            </form>
            <nav aria-label="Navegação por período" onClick={e => {
                if (e.target.closest('a') && !e.ctrlKey && !e.shiftKey && !e.altKey && !e.metaKey) setConsultando(true);
            }}>
                <a className="botao" href={link({ dia: anterior })} aria-label={nomes[0]} title={nomes[0]}>←</a>
                <a className="botao" href={link({ dia: hoje })}>Hoje</a>
                <a className="botao" href={link({ dia: proximo })} aria-label={nomes[1]} title={nomes[1]}>→</a>
            </nav>
        </div>

        {consultando ? <CaixaCarregando texto="Consultando resultados…" /> : <>
        <header className="cad-resumo"><div><h2>Resumo do período</h2><span className="cad-conta">{rotuloPeriodo}</span></div>
            <a href="#titulo-setores">Ver por setor</a></header>

        <dl className="kpis resultado-indicadores" aria-label="Resumo do período">
            <div className="kpi"><dt>Faturamento</dt><dd>{reais(r.faturamento)}</dd><p>{r.pagamentos} {r.pagamentos === 1 ? 'pagamento' : 'pagamentos'}</p></div>
            <div className="kpi"><dt>Estornado</dt><dd>{reais(r.estornado)}</dd><p>Líquido: {reais(r.liquido)}</p></div>
            <div className="kpi"><dt>Despesas</dt><dd>{reais(r.despesas)}</dd><p>Despesas do cadastro inicial</p></div>
            <div className={`kpi kpi--destaque${r.lucro < 0 ? ' kpi--negativo' : ''}`}>
                <dt>{r.lucro < 0 ? 'Prejuízo' : 'Lucro'}</dt><dd>{reais(r.lucro)}</dd><p>Faturamento − estornos − despesas</p>
            </div>
            <div className="kpi"><dt>Ticket médio</dt><dd>{reais(r.ticket_medio)}</dd><p>Faturamento ÷ pagamentos</p></div>
            <div className="kpi"><dt>A receber hoje</dt><dd>{reais(r.a_receber.total)}</dd><p>{r.a_receber.cobrancas} {r.a_receber.cobrancas === 1 ? 'cobrança' : 'cobranças'} e {r.a_receber.vendas} {r.a_receber.vendas === 1 ? 'venda' : 'vendas'} em aberto</p></div>
        </dl>

        <div className="resultado-tabelas">
            <section className="bloco" aria-labelledby="titulo-setores">
                <h2 id="titulo-setores" tabIndex={-1}>Por setor</h2>
                <div className="tabela-rolagem tabela-empilha cad-tabela resultados-mobile" tabIndex={0} role="region" aria-label="Resultados por setor">
                    <table>
                        <thead><tr><th scope="col">Setor</th><th scope="col" className="num">Faturamento</th><th scope="col">Participação</th><th scope="col" className="num">Estornado</th>
                            <th scope="col" className="num">Líquido</th><th scope="col" className="num">Ticket médio</th></tr></thead>
                        <tbody>{Object.values(r.setores).map((s) => <tr key={s.rotulo}>
                            <td data-rotulo="Setor">{s.rotulo}</td>
                            <td data-rotulo="Faturamento" className="num">{reais(s.faturamento)}</td>
                            <td data-rotulo="Participação"><span className="resultado-parte"><span className="proporcao" aria-hidden="true"><span className="proporcao__barra" style={{ width: `${parte(s.faturamento)}%` }} /></span> <span className="mono">{parte(s.faturamento)}%</span></span></td>
                            <td data-rotulo="Estornado" className="num">{reais(s.estornado)}</td>
                            <td data-rotulo="Líquido" className="num">{reais(s.liquido)}</td>
                            <td data-rotulo="Ticket médio" className="num">{reais(s.ticket_medio)}</td>
                        </tr>)}</tbody>
                    </table>
                </div>
            </section>

            <section className="bloco" aria-labelledby="titulo-top">
                <h2 id="titulo-top">Itens que mais faturaram</h2>
                {Object.keys(r.top_itens).length === 0 ? <p className="cad-vazio">Nenhum item com faturamento no período.</p>
                    : <div className="tabela-rolagem tabela-empilha cad-tabela resultados-mobile" tabIndex={0} role="region" aria-label="Itens que mais faturaram">
                        <table>
                            <thead><tr><th scope="col">Item</th><th scope="col" className="num">Quantidade</th><th scope="col" className="num">Total</th></tr></thead>
                            <tbody>{Object.values(r.top_itens).map((i) => <tr key={i.descricao}>
                                <td data-rotulo="Item">{i.descricao}</td><td data-rotulo="Quantidade" className="num">{i.quantidade}</td><td data-rotulo="Total" className="num">{reais(i.total)}</td>
                            </tr>)}</tbody>
                        </table>
                    </div>}
            </section>
        </div></>}
    </Workspace>;
}
