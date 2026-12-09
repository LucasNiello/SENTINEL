const destinos = [
    [/^\/cadastros$/, 'Cadastros', ['cadastro']],
    [/^\/clientes$/, 'Clientes', ['cliente', 'pet']],
    [/^\/agenda$/, 'Agenda', ['visao', 'dia', 'setor', 'escopo', 'profissional', 'busca']],
    [/^\/painel$/, 'Painel do dono', ['aba']],
    [/^\/tutores\/\d{1,18}$/, 'Ficha do tutor', []],
    [/^\/pets\/\d{1,18}$/, 'Ficha do pet', []],
];

export default function VoltarFicha({ padrao = '/cadastros', rotulo = 'Cadastros' }) {
    let href = padrao;
    const origem = document.referrer && new URL(document.referrer);
    const destino = origem.origin === location.origin && origem.pathname !== location.pathname
        && destinos.find(([rota]) => rota.test(origem.pathname));
    if (destino) {
        const query = new URLSearchParams();
        for (const chave of destino[2]) {
            if (origem.searchParams.has(chave)) query.set(chave, origem.searchParams.get(chave));
        }
        href = origem.pathname + (query.size ? '?' + query : '');
        rotulo = destino[1];
    }
    function voltar(e) {
        if (!destino || e.ctrlKey || e.metaKey || e.shiftKey || e.altKey) return;
        const nav = window.navigation;
        const anterior = nav?.entries().find(item => item.index === nav.currentEntry.index - 1);
        if (anterior?.url === new URL(href, location.origin).href) {
            e.preventDefault();
            history.back();
        }
    }
    return <a className="botao" href={href} onClick={voltar}><span aria-hidden="true">←</span> {rotulo}</a>;
}
