import { useEffect, useRef } from 'react';
import Botao from './Botao';

// 08/12: painel ao lado da lista: título, dados do registro ([rótulo, valor]) e, como filhos, as ações com texto.
export default function PainelDetalhe({ titulo, subtitulo, selo, dados, aoFechar, acoesNoTopo = false, children }) {
    const painel = useRef(null);
    // Em tela estreita o painel fica abaixo da lista: leva a pessoa até ele.
    useEffect(() => { painel.current?.scrollIntoView({ block: 'nearest' }); }, [titulo]);

    return <aside ref={painel} className="painel-detalhe" aria-label={titulo} onKeyDown={(e) => { if (e.key === 'Escape') aoFechar(); }}>
        <header><h3>{titulo}</h3><Botao className="painel-detalhe__fechar" aria-label="Fechar o painel" onClick={aoFechar}>×</Botao></header>
        {subtitulo && <p>{subtitulo}</p>}
        {selo}
        {acoesNoTopo && children && <div className="painel-detalhe__acoes painel-detalhe__acoes--topo">{children}</div>}
        <dl>{dados.map(([rotulo, valor]) => <div key={rotulo}><dt>{rotulo}</dt><dd>{valor}</dd></div>)}</dl>
        {!acoesNoTopo && children && <div className="painel-detalhe__acoes">{children}</div>}
    </aside>;
}
