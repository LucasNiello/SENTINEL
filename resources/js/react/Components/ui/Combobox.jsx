import { useEffect, useId, useLayoutEffect, useMemo, useRef, useState } from 'react';

// Combobox único: abre a lista, o digitado dentro dela filtra (ignora acento e maiúscula) e só aceita valor da lista.
// Digitando, o item marcado é o primeiro achado (o Enter não pega a opção vazia).
// O próprio <input> é o campo do formulário: required e setCustomValidity funcionam no reportValidity() do card.
const limpar = (s) => String(s ?? '').normalize('NFD').replace(/[̀-ͯ]/g, '').toLowerCase();

export default function Combobox({ id, name, value, opcoes, aoMudar, required = false, disabled = false, invalido = false,
    descrito, textoVazio = '— escolha —', placeholder = 'Digite para filtrar' }) {
    const lista = useId();
    const raiz = useRef(null);
    const campo = useRef(null);
    const painel = useRef(null);
    const [aberto, setAberto] = useState(false);
    const [busca, setBusca] = useState('');
    const [indice, setIndice] = useState(0);
    const escolhido = opcoes.find((o) => String(o.valor) === String(value));
    const itens = useMemo(() => {
        const termo = limpar(busca).trim();
        const filtradas = termo ? opcoes.filter((o) => limpar(o.rotulo).includes(termo)) : opcoes;
        return required ? filtradas : [{ valor: '', rotulo: textoVazio, vazio: true }, ...filtradas];
    }, [opcoes, busca, required, textoVazio]);
    const texto = aberto ? busca : (escolhido?.rotulo ?? '');
    // Sem valor da lista, o campo obrigatório não passa (mesmo com texto digitado).
    useEffect(() => {
        campo.current?.setCustomValidity(required && !escolhido ? 'Escolha um item da lista.' : '');
    }, [required, escolhido]);
    useEffect(() => { if (indice >= itens.length) setIndice(0); }, [itens.length, indice]);
    useEffect(() => {
        if (!aberto) return undefined;
        const fora = (e) => { if (!raiz.current?.contains(e.target)) fechar(); };
        document.addEventListener('pointerdown', fora);
        return () => document.removeEventListener('pointerdown', fora);
    }, [aberto]);

    function abrir() {
        if (disabled || campo.current?.matches(':disabled') || aberto) return;
        setBusca('');
        const posicao = itens.findIndex((o) => String(o.valor) === String(value));
        setIndice(Math.max(0, posicao));
        setAberto(true);
    }
    function fechar() { setAberto(false); setBusca(''); }
    function escolher(opcao) {
        if (!opcao || campo.current?.matches(':disabled')) return;
        aoMudar(String(opcao.valor));
        fechar();
    }
    function tecla(e) {
        if (e.key === 'ArrowDown') { e.preventDefault(); if (!aberto) abrir(); else setIndice((i) => Math.min(i + 1, itens.length - 1)); }
        else if (e.key === 'ArrowUp') { e.preventDefault(); if (!aberto) abrir(); else setIndice((i) => Math.max(i - 1, 0)); }
        else if (e.key === 'Home' && aberto) { e.preventDefault(); setIndice(0); }
        else if (e.key === 'End' && aberto) { e.preventDefault(); setIndice(Math.max(0, itens.length - 1)); }
        else if (e.key === 'Enter') { if (aberto) { e.preventDefault(); escolher(itens[indice]); } }
        else if (e.key === 'Escape' && aberto) { e.preventDefault(); e.stopPropagation(); fechar(); }
        else if (e.key === 'Tab') fechar();
    }
    useLayoutEffect(() => {
        if (!aberto) return;
        function posicionar() {
            const caixa = raiz.current.getBoundingClientRect();
            const escala = caixa.height / raiz.current.offsetHeight || 1;
            const abaixo = (window.innerHeight - caixa.bottom - 8) / escala;
            const acima = (caixa.top - 8) / escala;
            const subir = abaixo < Math.min(260, painel.current.scrollHeight) && acima > abaixo;
            painel.current.dataset.acima = String(subir);
            painel.current.style.maxHeight = Math.max(44, Math.min(260, subir ? acima : abaixo)) + 'px';
        }
        posicionar();
        window.addEventListener('resize', posicionar);
        window.addEventListener('scroll', posicionar, true);
        return () => { window.removeEventListener('resize', posicionar); window.removeEventListener('scroll', posicionar, true); };
    }, [aberto, itens.length]);
    useEffect(() => {
        if (aberto) document.getElementById(`${lista}-${indice}`)?.scrollIntoView({ block: 'nearest' });
    }, [aberto, indice, lista]);

    return <div className="combo" ref={raiz}>
        <input ref={campo} id={id} name={name} type="text" role="combobox" autoComplete="off" className="combo-campo"
            aria-expanded={aberto} aria-controls={lista} aria-autocomplete="list" aria-haspopup="listbox"
            aria-activedescendant={aberto && itens.length ? `${lista}-${indice}` : undefined}
            aria-invalid={invalido ? true : undefined} aria-describedby={descrito}
            required={required} disabled={disabled} value={texto} placeholder={escolhido ? undefined : placeholder}
            onFocus={abrir} onClick={abrir}
            onChange={(e) => { if (!aberto) setAberto(true); setBusca(e.target.value); setIndice(!required && e.target.value.trim() ? 1 : 0); }}
            onKeyDown={tecla} />
        <span className="combo-seta" aria-hidden="true" />
        {aberto && <ul ref={painel} id={lista} role="listbox" className="combo-lista" aria-label="Opções">
            {itens.length === 0 && <li className="combo-vazio" role="presentation">Nada encontrado para “{busca}”.</li>}
            {itens.map((o, i) => <li key={`${o.valor}-${i}`} id={`${lista}-${i}`} role="option" aria-selected={String(o.valor) === String(value)}
                className={`combo-opcao${i === indice ? ' combo-opcao--ativa' : ''}${o.vazio ? ' combo-opcao--vazia' : ''}`}
                onPointerDown={(e) => e.preventDefault()} onClick={() => escolher(o)} onPointerMove={() => setIndice(i)}>{o.rotulo}</li>)}
        </ul>}
    </div>;
}
