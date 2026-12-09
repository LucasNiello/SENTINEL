import Botao from './Botao';

// 08/12: paginação das listas: "21–40 de 317" e os números. Mostra a primeira, a última e as vizinhas da atual.
function numeros(pagina, paginas) {
    const visiveis = [...new Set([1, pagina - 1, pagina, pagina + 1, paginas])].filter(n => n >= 1 && n <= paginas).sort((a, b) => a - b);
    return visiveis.flatMap((n, i) => (i > 0 && n - visiveis[i - 1] > 1 ? [`salto-${n}`, n] : [n]));
}

export default function Paginacao({ pagina, paginas, total, de, ate, aoIr, ocupado = false }) {
    if (!total) return null;
    return <nav className="lista-paginas" aria-label="Páginas">
        <span>{de}–{ate} de {total}</span>
        {paginas > 1 && <div>
            <Botao aria-label="Página anterior" disabled={ocupado || pagina === 1} onClick={() => aoIr(pagina - 1)}>‹</Botao>
            {numeros(pagina, paginas).map(n => typeof n === 'string'
                ? <span key={n} aria-hidden="true">…</span>
                : <Botao key={n} variante={n === pagina ? 'primario' : undefined} aria-label={`Página ${n}`} aria-current={n === pagina ? 'page' : undefined}
                    disabled={ocupado} onClick={() => n !== pagina && aoIr(n)}>{n}</Botao>)}
            <Botao aria-label="Próxima página" disabled={ocupado || pagina === paginas} onClick={() => aoIr(pagina + 1)}>›</Botao>
        </div>}
    </nav>;
}
