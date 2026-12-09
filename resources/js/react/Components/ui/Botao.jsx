import { forwardRef, useEffect, useRef, useState } from 'react';
import FarolDoBotao from './FarolDoBotao';
import Toast from './Toast';

// Mesmo tempo do Blade (partials/bancada: DURACAO_HOLD_MS).
export const DURACAO_SEGURAR_MS = 2000;

/**
 * Botão do sistema: primario (azul da marca), secundario, perigo e fantasma.
 * Com `segurar`, o clique não executa: é preciso manter pressionado (mouse, toque, Enter ou Espaço) por 2 s; a barra
 * enche e o rótulo mostra o percentual. Soltar antes zera e chama `aoSoltarCedo` (nada é enviado). Espelha o Blade.
 * 08/12 (Lucas): com `bloqueado` (o motivo, vindo do servidor) o botão fica apagado e nunca executa; a tentativa faz ele
 * tremer e mostra o motivo. Não usa `disabled`, que engoliria o clique.
 */
export default forwardRef(function Botao({ variante = 'secundario', segurar = false, aoSoltarCedo, onClick, disabled,
    className = '', children, type = 'button', carregando = false, bloqueado = null, ...resto }, ref) {
    const [motivo, setMotivo] = useState(false);
    const botao = useRef(null);
    // O farol precisa da posição do botão; quem passou ref continua recebendo o elemento.
    const ligar = (elemento) => {
        botao.current = elemento;
        if (typeof ref === 'function') ref(elemento);
        else if (ref) ref.current = elemento;
    };
    const [progresso, setProgresso] = useState(0);
    const segurando = useRef(false);
    const inicio = useRef(0);
    const quadro = useRef(null);
    const acao = useRef(onClick);
    acao.current = onClick;

    const parar = (cedo) => {
        if (!segurando.current) return;
        segurando.current = false;
        cancelAnimationFrame(quadro.current);
        setProgresso(0);
        if (cedo) aoSoltarCedo?.();
    };
    const passo = () => {
        if (!segurando.current) return;
        const pct = Math.min(100, ((performance.now() - inicio.current) / DURACAO_SEGURAR_MS) * 100);
        setProgresso(pct);
        if (pct >= 100) {
            segurando.current = false;
            setProgresso(0);
            acao.current?.();
            return;
        }
        quadro.current = requestAnimationFrame(passo);
    };
    const iniciar = () => {
        if (!segurar || disabled || segurando.current) return;
        segurando.current = true;
        inicio.current = performance.now();
        passo();
    };

    useEffect(() => () => cancelAnimationFrame(quadro.current), []);
    useEffect(() => { if (disabled || !segurar || bloqueado) parar(false); }, [disabled, segurar, bloqueado]);
    useEffect(() => { if (!bloqueado) setMotivo(false); }, [bloqueado]);

    const recusar = (e) => {
        e.preventDefault();
        const el = botao.current;
        // Tirar, forçar o cálculo e pôr de novo: a animação recomeça a cada tentativa.
        el.classList.remove('botao--recusa');
        void el.offsetWidth;
        el.classList.add('botao--recusa');
        setMotivo(true);
    };

    const eventos = bloqueado ? {
        // O toque já recusa ao apertar; o clique que vem depois não repete (detail 0 = clique de leitor de tela, que não aperta).
        onClick: (e) => { e.preventDefault(); if (e.detail === 0) recusar(e); },
        onPointerDown: recusar,
        onKeyDown: (e) => { if ((e.key === 'Enter' || e.key === ' ') && !e.repeat) recusar(e); else if (e.key === 'Enter' || e.key === ' ') e.preventDefault(); },
        onAnimationEnd: () => botao.current?.classList.remove('botao--recusa'),
        onContextMenu: (e) => e.preventDefault(),
    } : segurar ? {
        onPointerDown: (e) => { if (e.pointerType !== 'mouse' || e.button === 0) iniciar(); },
        onPointerUp: () => parar(true),
        onPointerLeave: () => parar(true),
        onPointerCancel: () => parar(true),
        onBlur: () => parar(true),
        onKeyDown: (e) => {
            if (e.key !== 'Enter' && e.key !== ' ') return;
            e.preventDefault();
            if (!e.repeat) iniciar();
        },
        onKeyUp: (e) => { if (e.key === 'Enter' || e.key === ' ') parar(true); },
        // O clique (inclusive o que o navegador gera ao soltar) nunca executa uma ação de segurar.
        onClick: (e) => e.preventDefault(),
        onContextMenu: (e) => e.preventDefault(),
    } : {
        onClick,
        // Sem segurar: a repetição automática de uma tecla segurada não dispara de novo.
        onKeyDown: (e) => { if (e.repeat && (e.key === 'Enter' || e.key === ' ')) e.preventDefault(); },
    };

    const peca = <><button ref={ligar} type={bloqueado ? 'button' : type} disabled={disabled} aria-disabled={bloqueado ? true : undefined}
        className={`botao botao--${variante} ${bloqueado ? 'botao--bloqueado ' : ''}${className}`.trim()}
        style={segurar ? { touchAction: 'none', userSelect: 'none', WebkitUserSelect: 'none' } : undefined} {...resto} {...eventos}>
        {segurar && <span className="botao__barra" style={{ width: `${progresso}%` }} aria-hidden="true" />}
        {/* O rótulo original continua ocupando espaço (só fica invisível) enquanto segura: se o botão encolhesse, o mouse sairia de cima dele e o gesto seria cancelado. */}
        <span className="botao__rotulo" style={progresso > 0 ? { visibility: 'hidden' } : undefined}>{children}</span>
        {progresso > 0 && <span className="botao__rotulo botao__progresso" aria-hidden="true"><small>confirmando</small>{Math.floor(progresso)}%</span>}
    </button><FarolDoBotao alvo={botao} ativo={carregando} /></>;

    return bloqueado
        ? <span className="botao-com-motivo">{peca}{motivo && <Toast tipo="atencao" ancorado aoFechar={() => setMotivo(false)}>{bloqueado}</Toast>}</span>
        : peca;
});
