import { forwardRef, useEffect, useId, useImperativeHandle, useLayoutEffect, useRef, useState } from 'react';
import Campo from './ui/Campo';

// Credenciais ficam somente nos inputs, nunca nos valores da proposta ou no histórico.
// 29/11: errar o PIN (ou confirmar sem PIN) destaca o campo como o erro do login: borda vermelha, texto junto ao campo, aria-invalid e foco.
// O texto é o mesmo para PIN errado, inexistente ou de outra pessoa (o card não diz qual existe). O campo é limpo a cada tentativa.
export default forwardRef(function Reautenticacao({ tipo, bloqueado, erro = '', erroSeq = 0, aoDigitar }, ref) {
    const id = useId();
    const identificador = useRef(null);
    const segredo = useRef(null);
    const [vazio, setVazio] = useState('');
    const crmv = tipo === 'crmv';
    const pin = tipo === 'estorno';
    const mensagem = pin ? (erro || vazio) : '';
    const limpar = () => {
        if (identificador.current) identificador.current.value = '';
        if (segredo.current) segredo.current.value = '';
    };
    useLayoutEffect(() => {
        const campos = [identificador.current, segredo.current];
        return () => campos.forEach((campo) => { if (campo) campo.value = ''; });
    }, []);
    // Erro vindo do servidor: o foco vai para o campo (já limpo), para digitar de novo sem procurar.
    useEffect(() => { if (erroSeq) segredo.current?.focus({ preventScroll: false }); }, [erroSeq]);
    useImperativeHandle(ref, () => ({
        validar: () => {
            if (pin) {
                if (!segredo.current.value.trim()) {
                    setVazio('Digite o PIN de quem autoriza.');
                    segredo.current.focus();
                    return false;
                }
                setVazio('');
                return true;
            }
            return identificador.current.reportValidity() && segredo.current.reportValidity();
        },
        consumir: () => {
            // 29/11: o PIN sozinho identifica quem autoriza; não há e-mail.
            const credenciais = { email_admin: pin ? '' : identificador.current.value, senha_admin: segredo.current.value };
            limpar();
            return credenciais;
        },
        limpar,
    }));
    return <fieldset className="card-autorizacao" disabled={bloqueado} style={{ minWidth: 0 }}>
        <legend>{crmv ? 'Confirme com o seu CRMV e a sua senha' : pin ? 'Autorização do supervisor do setor ou do dono' : 'Autorização de um administrador'}</legend>
        <p className="autorizacao-info">{pin ? 'O PIN' : 'A senha'} só será enviado junto com a confirmação e será apagado após a tentativa.</p>
        {!pin && <div className="campo">
            <label htmlFor={`${id}-identificador`}>{crmv ? 'Seu CRMV (como está no perfil)' : 'E-mail do administrador'}</label>
            <input ref={identificador} id={`${id}-identificador`} type={crmv ? 'text' : 'email'} required maxLength={crmv ? 40 : 255} autoComplete="off" />
        </div>}
        <Campo id={`${id}-segredo`} rotulo={crmv ? 'Sua senha' : pin ? 'PIN de quem autoriza' : 'Senha do administrador'} erro={mensagem}>
            <input ref={segredo} id={`${id}-segredo`} type="password" required={!pin} maxLength={255} autoComplete="new-password"
                aria-invalid={mensagem ? true : undefined} aria-describedby={`${id}-segredo-info`}
                onInput={() => { if (vazio) setVazio(''); if (erro && aoDigitar) aoDigitar(); }} />
        </Campo>
    </fieldset>;
});
