import { useEffect, useLayoutEffect, useState } from 'react';
import { createPortal } from 'react-dom';
import FarolCarregando from './FarolCarregando';

// 08/12 (Lucas): o farol sai de trás do botão enquanto a ação dele carrega. Sem espaço em cima, sai por baixo, de ponta-cabeça.
const ESPERA_MS = 300; // ação rápida não pisca o farol
const SAIDA_MS = 200;
const TAMANHO = 44;
const FOLGA = 5; // o desenho não encosta na borda do próprio quadro

export default function FarolDoBotao({ alvo, ativo }) {
    const [fase, setFase] = useState(null); // null | 'entrando' | 'saindo'
    const [lugar, setLugar] = useState(null);

    useEffect(() => {
        if (ativo) {
            const espera = setTimeout(() => setFase('entrando'), ESPERA_MS);
            return () => clearTimeout(espera);
        }
        setFase((atual) => (atual ? 'saindo' : null));
        const saida = setTimeout(() => setFase(null), SAIDA_MS);
        return () => clearTimeout(saida);
    }, [ativo]);

    useLayoutEffect(() => {
        if (!fase) return undefined;
        const medir = () => {
            const r = alvo.current?.getBoundingClientRect();
            if (!r) return;
            const baixo = r.top < TAMANHO + 8;
            setLugar({ baixo, left: r.left + r.width / 2 - TAMANHO / 2, top: baixo ? r.bottom - FOLGA : r.top - TAMANHO + FOLGA });
        };
        medir();
        window.addEventListener('scroll', medir, true);
        window.addEventListener('resize', medir);
        return () => { window.removeEventListener('scroll', medir, true); window.removeEventListener('resize', medir); };
    }, [fase, alvo]);

    if (!fase || !lugar) return null;
    return createPortal(<div className={`farol-botao${lugar.baixo ? ' farol-botao--baixo' : ''}${fase === 'saindo' ? ' farol-botao--saindo' : ''}`}
        style={{ left: lugar.left, top: lugar.top }} aria-hidden="true">
        <div className="farol-botao__corpo"><FarolCarregando /></div>
    </div>, document.body);
}
