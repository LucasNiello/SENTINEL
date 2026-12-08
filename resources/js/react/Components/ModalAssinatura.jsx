import { useEffect, useId, useLayoutEffect, useRef, useState } from 'react';
import Aviso from './ui/Aviso';
import Botao from './ui/Botao';
import Campo from './ui/Campo';

// 08/12: assinar e adendar numa janela no centro da tela. O CRMV vem do perfil e é só mostrado (sem campo de texto, o navegador
// não tem onde colocar o e-mail salvo); o servidor continua conferindo CRMV e senha. A senha fica só no input (nunca em estado,
// props, URL ou armazenamento) e é apagada logo no envio.
export default function ModalAssinatura({ titulo, resumo = [], aviso, assinante, textoSegurar, ocupado, erro, faltando = '', aoConfirmar, aoCancelar, aoDigitar, children }) {
    const id = useId();
    const dialogo = useRef(null);
    const senha = useRef(null);
    const botao = useRef(null);
    const [semSenha, setSemSenha] = useState(false);
    const [tentou, setTentou] = useState(false);
    const [soltou, setSoltou] = useState(false);
    const mensagem = (tentou && faltando) || erro;

    // Abre por cima da tela e, ao fechar, devolve o foco a quem abriu (sem rolar: o aviso de sucesso fica no topo).
    useLayoutEffect(() => {
        const janela = dialogo.current;
        const antes = document.activeElement;
        janela.showModal();
        (janela.querySelector('textarea') ?? senha.current)?.focus();
        return () => { janela.close(); antes?.focus?.({ preventScroll: true }); };
    }, []);
    // Recusa do servidor: o foco volta para a senha (já apagada), para digitar de novo sem procurar.
    useEffect(() => { if (erro) senha.current?.focus(); }, [erro]);

    const confirmar = () => {
        setSoltou(false);
        setTentou(true);
        if (faltando) { dialogo.current.querySelector('textarea')?.focus(); return; }
        if (!senha.current.value) { setSemSenha(true); senha.current.focus(); return; }
        const dados = { crmv: assinante.crmv, senha: senha.current.value };
        senha.current.value = '';
        aoConfirmar(dados);
    };

    // O clique no fundo não fecha: um adendo pela metade não se perde por engano.
    return <dialog ref={dialogo} className="modal-assinatura" aria-labelledby={`${id}-titulo`} aria-describedby={aviso ? `${id}-aviso` : undefined}
        onCancel={(e) => { e.preventDefault(); if (!ocupado) aoCancelar(); }}
        onClose={(e) => {
            // O navegador pode fechar sozinho num segundo Esc: durante o envio a janela volta; fora dele, é o mesmo que Voltar.
            const janela = e.currentTarget;
            if (!janela.isConnected || janela.open) return;
            if (ocupado) janela.showModal(); else aoCancelar();
        }}>
        {/* Enter nunca assina: quem assina é o botão segurado. */}
        <form noValidate onSubmit={(e) => e.preventDefault()}>
            <header className="modal-assinatura__topo">
                <h2 id={`${id}-titulo`}>{titulo}</h2>
                <dl className="modal-assinatura__resumo">{resumo.filter(([, valor]) => valor).map(([rotulo, valor]) =>
                    <div key={rotulo}><dt>{rotulo}</dt><dd>{valor}</dd></div>)}</dl>
            </header>
            {aviso && <div id={`${id}-aviso`}><Aviso tipo="atencao" titulo={aviso.titulo}>{aviso.texto}</Aviso></div>}
            {children}
            <p className="modal-assinatura__assinante">
                <span>Assinando como</span>
                <strong>{assinante.nome}</strong>
                <span className="mono">{assinante.crmv ?? 'Sem CRMV no cadastro'}</span>
            </p>
            <Campo id={`${id}-senha`} rotulo="Sua senha de login" erro={semSenha ? 'Digite a sua senha de login.' : ''}>
                <input ref={senha} id={`${id}-senha`} type="password" autoComplete="current-password" maxLength={255} readOnly={ocupado}
                    aria-invalid={semSenha ? true : undefined} aria-describedby={`${id}-senha-info`}
                    onInput={() => { setSemSenha(false); setSoltou(false); if (erro) aoDigitar?.(); }}
                    onKeyDown={(e) => { if (e.key === 'Enter') { e.preventDefault(); botao.current?.focus(); } }} />
            </Campo>
            {/* Rodapé preso: a recusa e os botões aparecem mesmo em tela baixa. */}
            <div className="modal-assinatura__rodape">
                {mensagem && <Aviso tipo="erro" role="alert">{mensagem}</Aviso>}
                <p className="campo-info" role="status">{!assinante.crmv ? 'Sem CRMV no seu cadastro, não dá para assinar.' : ocupado ? 'Conferindo…' : soltou ? 'Você soltou antes do fim. Nada foi gravado.'
                    : 'Segure o botão por 2 segundos (mouse, toque, Enter ou Espaço).'}</p>
                <div className="modal-assinatura__acoes">
                    <Botao ref={botao} variante="primario" segurar disabled={ocupado || !assinante.crmv} aoSoltarCedo={() => setSoltou(true)} onClick={confirmar}>{textoSegurar}</Botao>
                    <Botao variante="secundario" disabled={ocupado} onClick={aoCancelar}>Voltar</Botao>
                </div>
            </div>
        </form>
    </dialog>;
}
