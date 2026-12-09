import { useEffect, useRef } from 'react';
import Botao from './ui/Botao';

// 01/12: janela no meio da tela para o PIN de quem autoriza. Só existe na hora de confirmar o que exige PIN; o campo vem de dentro (Reautenticacao)
// e continua sendo o único lugar onde o PIN é digitado: o valor é apagado a cada tentativa e nunca entra nos valores da proposta.
export default function ModalPin({ ocupado, restante, aoAutorizar, aoVoltar, resumo, children }) {
    const dialogo = useRef(null);
    useEffect(() => { const d = dialogo.current; if (d && !d.open) d.showModal(); }, []);
    return <dialog ref={dialogo} className="modal-pin" aria-labelledby="modal-pin-titulo" onCancel={(e) => { e.preventDefault(); if (!ocupado) aoVoltar(); }}>
        <h2 id="modal-pin-titulo">Autorização necessária</h2>
        {resumo && <p className="modal-pin__resumo">Você vai gravar: <strong>{resumo}</strong></p>}
        <form onSubmit={(e) => { e.preventDefault(); if (!ocupado && restante === 0) aoAutorizar(); }}>
            {children}
            <div className="acoes">
                <Botao type="submit" variante="primario" disabled={ocupado || restante > 0}>Autorizar e confirmar</Botao>
                <Botao variante="fantasma" disabled={ocupado} onClick={aoVoltar}>Voltar</Botao>
            </div>
        </form>
    </dialog>;
}
