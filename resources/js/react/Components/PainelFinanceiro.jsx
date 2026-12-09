// 08/12: painel do dinheiro (dono e Administração). Todo número vem do servidor (a mesma conta da tela Resultados).
// `operacao` (pendências e o dia, com atalhos) só vai para o dono; a Administração não abre essas telas.
const reais = (c) => `${c < 0 ? '−' : ''}R$ ${Math.floor(Math.abs(c) / 100).toLocaleString('pt-BR')},${String(Math.abs(c) % 100).padStart(2, '0')}`;
const SETORES = [['clinica', 'Clínica'], ['petshop', 'Petshop']];

function Grafico({ semanas }) {
    const maior = Math.max(1, ...semanas.flatMap(s => [s.clinica, s.petshop]));
    return <section className="pg-bloco" aria-labelledby="pg-semanas">
        <h3 id="pg-semanas">Receita líquida por semana</h3>
        <p className="pg-legenda">{SETORES.map(([k, r]) => <span key={k}><i className={`pg-cor pg-${k}`} />{r}</span>)}</p>
        {semanas.length === 0 ? <p className="cad-vazio">Nenhuma semana começada neste mês.</p> : <>
            <div className="pg-grafico" aria-hidden="true">{semanas.map(s => <div key={s.rotulo}>
                <div className="pg-barras">{SETORES.map(([k, r]) => <i key={k} className={`pg-${k}`} style={{ height: `${Math.max(0, s[k]) * 100 / maior}%` }} title={`${s.rotulo} · ${r}: ${reais(s[k])}`} />)}</div>
                <span>{s.rotulo}</span>
            </div>)}</div>
            <details><summary>Ver em tabela</summary><table className="pg-tabela">
                <thead><tr><th scope="col">Semana</th><th scope="col" className="num">Clínica</th><th scope="col" className="num">Petshop</th></tr></thead>
                <tbody>{semanas.map(s => <tr key={s.rotulo}><td>{s.rotulo}</td><td className="num">{reais(s.clinica)}</td><td className="num">{reais(s.petshop)}</td></tr>)}</tbody>
            </table></details>
        </>}
    </section>;
}

export default function PainelFinanceiro({ financeiro: f, operacao, caminho }) {
    const variacao = f.liquido_anterior > 0 ? Math.round((f.liquido - f.liquido_anterior) * 100 / f.liquido_anterior) : null;
    const pendencias = operacao && [
        ['a_receber', 'cobranças a receber', '/cobrancas?status=fechada'],
        ['sem_cobranca', 'atendimentos realizados sem cobrança', '/cobrancas'],
        ['estoque_baixo', 'produtos com estoque baixo', '/cadastros?cadastro=catalogo'],
        ['sem_assinatura', 'prontuários sem assinatura', '/agenda'],
        ['faltas_semana', 'faltas nesta semana', '/agenda'],
    ];

    return <div className="pg">
        <nav className="pg-mes" aria-label="Mês do painel">
            <a className="botao" href={`${caminho}mes=${f.mes_anterior}`} aria-label="Mês anterior">‹</a>
            <strong>{f.rotulo_mes}</strong>
            <a className="botao" href={`${caminho}mes=${f.mes_seguinte}`} aria-label="Mês seguinte">›</a>
            <a className="botao" href="/despesas">Lançar despesa</a>
        </nav>
        <dl className="pg-grade pg-4">
            <div className="pg-bloco"><dt>Receita líquida</dt><dd>{reais(f.liquido)}</dd>
                <p className={variacao === null ? '' : variacao >= 0 ? 'pg-bom' : 'pg-mau'}>{variacao === null ? 'Sem mês anterior para comparar' : `${variacao >= 0 ? '▲' : '▼'} ${Math.abs(variacao)}% sobre o mês anterior`}</p></div>
            <div className="pg-bloco"><dt>Despesas</dt><dd><a href="/despesas">{reais(f.despesas)}</a></dd><p>{f.liquido > 0 ? `${Math.round(f.despesas * 100 / f.liquido)}% da receita` : '—'}</p></div>
            <div className="pg-bloco"><dt>{f.lucro < 0 ? 'Prejuízo' : 'Lucro'}</dt><dd className={f.lucro < 0 ? 'pg-mau' : 'pg-bom'}>{reais(f.lucro)}</dd><p>{f.liquido > 0 ? `margem de ${Math.round(f.lucro * 100 / f.liquido)}%` : '—'}</p></div>
            <div className="pg-bloco"><dt>A receber</dt><dd>{reais(f.a_receber.total)}</dd>
                <p>{f.a_receber.cobrancas} cobranças e {f.a_receber.vendas} vendas{f.a_receber_dias !== null ? ` · a mais antiga há ${f.a_receber_dias} dias` : ''}</p></div>
        </dl>
        <div className="pg-grade pg-2">
            {SETORES.map(([k, rotulo]) => { const s = f.setores[k]; return <section key={k} className="pg-bloco" aria-label={rotulo}>
                <h3><i className={`pg-cor pg-${k}`} />{rotulo}</h3>
                <dl className="pg-linhas">
                    <div><dt>Receita líquida</dt><dd>{reais(s.liquido)}</dd></div>
                    <div><dt>Despesas do setor</dt><dd>{reais(s.despesas)}</dd></div>
                    <div><dt>{s.lucro < 0 ? 'Prejuízo' : 'Lucro'}</dt><dd className={s.lucro < 0 ? 'pg-mau' : 'pg-bom'}>{reais(s.lucro)}</dd></div>
                    <div><dt>Atendimentos realizados</dt><dd>{s.atendimentos}</dd></div>
                    <div><dt>Ticket médio</dt><dd>{reais(s.ticket_medio)}</dd></div>
                </dl>
            </section>; })}
        </div>
        <div className={`pg-grade ${pendencias ? 'pg-21' : ''}`}>
            <Grafico semanas={f.semanas} />
            {pendencias && <section className="pg-bloco" aria-labelledby="pg-atencao">
                <h3 id="pg-atencao">Precisa de atenção</h3>
                <ul className="pg-lista">{pendencias.map(([k, texto, href]) => <li key={k}><span><strong>{operacao.pendencias[k]}</strong> {texto}</span><a href={href}>Abrir ›</a></li>)}</ul>
            </section>}
        </div>
        <div className={`pg-grade ${operacao ? 'pg-2' : ''}`}>
            {operacao && <section className="pg-bloco" aria-labelledby="pg-hoje">
                <h3 id="pg-hoje">Hoje</h3>
                <dl className="pg-linhas">
                    <div><dt>Marcados</dt><dd><a href="/agenda">{operacao.hoje.marcados}</a></dd></div>
                    <div><dt>Realizados</dt><dd>{operacao.hoje.realizados}</dd></div>
                    <div><dt>Faltas</dt><dd>{operacao.hoje.faltas}</dd></div>
                    <div><dt>Recebido hoje</dt><dd>{reais(operacao.hoje.recebido)}</dd></div>
                </dl>
            </section>}
            <section className="pg-bloco" aria-labelledby="pg-top">
                <h3 id="pg-top">Itens que mais faturaram no mês</h3>
                {f.top_itens.length === 0 ? <p className="cad-vazio">Nada faturado neste mês.</p> : <table className="pg-tabela">
                    <thead><tr><th scope="col">Item</th><th scope="col" className="num">Qtd.</th><th scope="col" className="num">Total</th></tr></thead>
                    <tbody>{f.top_itens.map(i => <tr key={i.descricao}><td>{i.descricao}</td><td className="num">{i.quantidade}</td><td className="num">{reais(i.total)}</td></tr>)}</tbody>
                </table>}
            </section>
        </div>
    </div>;
}
