import { useEffect, useId, useRef, useState } from 'react';
import { createPortal } from 'react-dom';
import Botao from './ui/Botao';

const caminhos = {
    receber_cobranca: 'M20 7 10 17l-5-5',
    receber: 'M12 2v20M17 6.5C16 5 14.5 4.5 12 4.5c-3 0-5 1.5-5 3.75 0 5 10 2.5 10 7.5 0 2.25-2 3.75-5 3.75-2.5 0-4.5-.75-5.5-2.5',
    recibo: 'M6 3h12v18l-3-2-3 2-3-2-3 2V3Zm3 5h6m-6 4h6',
    cancelar_cobranca: 'M6 6l12 12M18 6 6 18',
    novo: 'M12 5v14M5 12h14',
    restaurar: 'M4 5v6h6M4 11a8 8 0 1 1 1.8 7.2',
    ficha: 'M2 12s3.5-7 10-7 10 7 10 7-3.5 7-10 7S2 12 2 12Zm13 0a3 3 0 1 1-6 0 3 3 0 0 1 6 0Z',
    editar: 'm4 16-1 5 5-1L20 8l-4-4L4 16Zm9-9 4 4',
    mais: 'M5 12h.01M12 12h.01M19 12h.01',
    exportar: 'M12 3v12m-5-5 5 5 5-5M4 16v5h16v-5',
    arquivar_pet: 'M3 4h18v5H3zM5 9v11h14V9M9 13h6',
    reativar_pet: 'M4 10a8 8 0 1 1 1 8M4 4v6h6',
    dar_entrada_estoque: 'm3 8 9-5 9 5v10l-9 4-9-4V8Zm0 0 9 5 9-5M12 13v9',
    excluir: 'M3 6h18M9 6V3h6v3M6 6l1 15h10l1-15M10 10v7m4-7v7',
};

export function IconeCadastro({ tipo }) {
    return <svg width="18" height="18" viewBox="0 0 24 24" fill="none" stroke="currentColor" strokeWidth={tipo === 'mais' ? 3.5 : 1.7}
        strokeLinecap="round" strokeLinejoin="round" aria-hidden="true"><path d={caminhos[tipo]} /></svg>;
}

// O popover nativo sai do recorte da tabela. As coordenadas do DOM incluem o zoom A+/A++.
function posicionar(popup, origem) {
    const a = origem.getBoundingClientRect();
    const b = popup.getBoundingClientRect();
    const escala = b.width / popup.offsetWidth || 1;
    const x = Math.max(8, Math.min(a.right - b.width, document.documentElement.clientWidth - b.width - 8));
    const abaixo = a.bottom + 4;
    const y = abaixo + b.height <= window.innerHeight - 8 ? abaixo : Math.max(8, a.top - b.height - 4);
    popup.style.left = x / escala + 'px';
    popup.style.top = y / escala + 'px';
}

export function Controle({ nome, tipo, href, ...props }) {
    const tip = useRef(null);
    const id = useId();
    function mostrar(e) {
        if (e.currentTarget.getAttribute('aria-expanded') === 'true') return;
        tip.current.hidden = false;
        posicionar(tip.current, e.currentTarget);
    }
    const esconder = () => { if (tip.current) tip.current.hidden = true; };
    const Tag = href ? 'a' : 'button';
    return <><Tag {...props} href={href} type={href ? undefined : 'button'} className="cad-icone" aria-label={nome} aria-describedby={id}
        onFocus={mostrar} onBlur={esconder} onMouseEnter={mostrar} onMouseLeave={esconder} onPointerDown={esconder}
        onKeyDown={e => { if (e.key === 'Escape' || e.key === 'Enter' || e.key === ' ') esconder(); }}>
        <IconeCadastro tipo={tipo} /></Tag>{createPortal(
            <span hidden ref={tip} id={id} role="tooltip" className="cad-dica">{nome}</span>, document.body
        )}</>;
}

// 08/12: excluir direto, de dentro do menu: segurar já confirma. Com `impedimento` (do servidor), o botão fica apagado e diz por quê.
function ExcluirNoMenu({ acao, aberto, ocupado, fechar }) {
    const [motivo, setMotivo] = useState(undefined); // undefined = consultando
    useEffect(() => {
        if (!aberto) { setMotivo(undefined); return undefined; }
        let vivo = true;
        // Se a consulta falhar, o botão fica livre: o servidor confere de novo e recusa com o motivo.
        Promise.resolve(acao.impedimento?.() ?? null).then((m) => vivo && setMotivo(m ?? null)).catch(() => vivo && setMotivo(null));
        return () => { vivo = false; };
    }, [aberto]);
    return <Botao role="menuitem" variante="perigo" className="cad-perigo" segurar bloqueado={motivo || null}
        disabled={ocupado || motivo === undefined} onClick={() => { fechar(); acao.executar(); }}>
        <IconeCadastro tipo="excluir" />{acao.rotulo}</Botao>;
}

export default function AcoesCadastro({ nome, link, tool, rotulo, iconePrincipal = 'editar', extras, ocupado, abrir }) {
    const menu = useRef(null);
    const origem = useRef(null);
    const id = useId();
    const [aberto, setAberto] = useState(false);
    function fechar() {
        menu.current.hidePopover();
        origem.current.focus({ preventScroll: true });
    }
    useEffect(() => {
        if (!aberto) return;
        const ajustar = () => posicionar(menu.current, origem.current);
        // O motivo de um botão bloqueado aumenta o menu depois de aberto: reposiciona para não sair da tela.
        const tamanho = new ResizeObserver(ajustar);
        tamanho.observe(menu.current);
        window.addEventListener('scroll', ajustar, true);
        window.addEventListener('resize', ajustar);
        return () => { tamanho.disconnect(); window.removeEventListener('scroll', ajustar, true); window.removeEventListener('resize', ajustar); };
    }, [aberto]);
    function alternar(e) {
        origem.current = e.currentTarget;
        if (menu.current.matches(':popover-open')) { fechar(); return; }
        menu.current.showPopover();
        posicionar(menu.current, origem.current);
        menu.current.querySelector('button')?.focus({ preventScroll: true });
    }
    function teclado(e) {
        if (e.key === 'Escape') { e.preventDefault(); fechar(); return; }
        if (e.key === 'Tab') { fechar(); return; }
        const itens = Array.from(menu.current.querySelectorAll('[role=menuitem]'));
        const i = itens.indexOf(document.activeElement);
        const indice = { ArrowDown: (i + 1) % itens.length, ArrowUp: (i + itens.length - 1) % itens.length, Home: 0, End: itens.length - 1 }[e.key];
        if (indice !== undefined) { e.preventDefault(); itens[indice].focus(); }
    }
    return <div className="cad-acoes">
        {link && <Controle href={link.href} tipo="ficha" nome={link.rotulo + ' de ' + nome} />}
        {tool && <Controle tipo={iconePrincipal} nome={rotulo + ' ' + nome} disabled={ocupado} onClick={() => abrir(tool)} />}
        {extras.length > 0 && <><Controle tipo="mais" nome={'Mais ações de ' + nome} disabled={ocupado}
            aria-haspopup="menu" aria-expanded={aberto} aria-controls={id} onClick={alternar} />
            <div ref={menu} popover="auto" id={id} className="cad-menu" role="menu" aria-label={'Ações de ' + nome}
                onToggle={e => {
                    const visivel = e.currentTarget.matches(':popover-open');
                    setAberto(visivel);
                    if (!visivel && document.activeElement === document.body) origem.current?.focus({ preventScroll: true });
                }} onKeyDown={teclado}>
                {extras.map(a => a.segurar ? <ExcluirNoMenu key={a.tool} acao={a} aberto={aberto} ocupado={ocupado} fechar={fechar} />
                    : <button key={a.tool} type="button" role="menuitem" disabled={ocupado} className={a.perigo ? 'cad-perigo' : ''}
                        onClick={() => { fechar(); abrir(a.tool); }}><IconeCadastro tipo={a.perigo ? 'excluir' : a.icone ?? a.tool} />{a.rotulo}</button>)}
            </div></>}
    </div>;
}
