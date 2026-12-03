import { router } from '@inertiajs/react';
import { useRef, useState } from 'react';
import Workspace from '../Layouts/Workspace';
import Aviso from '../Components/ui/Aviso';
import Botao from '../Components/ui/Botao';
import { csrf } from '../Components/usarCartao';

// O token CSRF muda quando a senha é trocada (sessão regenerada): depois disso a página é recarregada por inteiro.
async function enviar(url, corpo) {
    const arquivo = corpo instanceof FormData;
    const resp = await fetch(url, {
        method: 'POST', credentials: 'same-origin', cache: 'no-store',
        headers: { Accept: 'application/json', 'X-CSRF-TOKEN': csrf(), ...(arquivo ? {} : { 'Content-Type': 'application/json' }) },
        body: arquivo ? corpo : JSON.stringify(corpo),
    }).catch(() => null);
    if (resp && (resp.status === 401 || resp.status === 419)) { window.location.assign('/login'); }
    const dados = resp ? await resp.json().catch(() => ({})) : {};
    const detalhe = dados.errors ? Object.values(dados.errors)[0]?.[0] : null;
    return { ok: !!resp && resp.ok, mensagem: detalhe || dados.mensagem || (resp?.ok ? 'Pronto.' : 'Não consegui concluir. Nada foi gravado.') };
}

export default function Perfil({ perfil }) {
    const [nome, setNome] = useState(perfil.nome);
    const [telefone, setTelefone] = useState(perfil.telefone);
    const [senhas, setSenhas] = useState({ senha_atual: '', senha_nova: '', senha_nova_confirmation: '' });
    const [aviso, setAviso] = useState({});
    const [ocupado, setOcupado] = useState(false);
    const arquivo = useRef(null);

    async function executar(bloco, url, corpo, depois) {
        setOcupado(true);
        const { ok, mensagem } = await enviar(url, corpo);
        setOcupado(false);
        setAviso({ [bloco]: { tipo: ok ? 'sucesso' : 'erro', mensagem } });
        if (ok) depois?.();
    }
    const recado = (bloco) => aviso[bloco] && <Aviso tipo={aviso[bloco].tipo}>{aviso[bloco].mensagem}</Aviso>;
    const recarregar = () => router.reload();

    function enviarFoto(e) {
        const f = e.target.files?.[0];
        if (!f) return;
        const corpo = new FormData();
        corpo.append('foto', f);
        executar('foto', '/perfil/foto', corpo, recarregar);
        e.target.value = '';
    }

    return <Workspace titulo="Meu perfil">
        <header className="page-header">
            <p className="eyebrow">Sua conta</p>
            <h1>Meu perfil</h1>
        </header>
        {perfil.trocarSenha && <Aviso tipo="atencao" titulo="Troque a sua senha">Você entrou com uma senha temporária. Defina uma senha nova para usar o sistema.</Aviso>}
        <div className="perfil">
            <section className="perfil__bloco">
                <h2>Foto</h2>
                <input ref={arquivo} type="file" accept="image/jpeg,image/png" className="sr-only" aria-label="Escolher foto" tabIndex={-1} onChange={enviarFoto} />
                <div className="painel__acoes">
                    <Botao variante="secundario" disabled={ocupado} onClick={() => arquivo.current?.click()}>Escolher foto</Botao>
                    <Botao variante="fantasma" disabled={ocupado} onClick={() => executar('foto', '/perfil/foto/remover', {}, recarregar)}>Remover</Botao>
                </div>
                <p className="campo-info">JPG ou PNG, até 2 MB.</p>
                {recado('foto')}
            </section>

            <form className="perfil__bloco" noValidate onSubmit={(e) => { e.preventDefault(); executar('dados', '/perfil', { name: nome, telefone }, recarregar); }}>
                <h2>Informações</h2>
                <div className="campo"><label htmlFor="perfil-nome">Nome</label><input id="perfil-nome" value={nome} maxLength={120} required onChange={(e) => setNome(e.target.value)} /></div>
                <div className="campo"><label htmlFor="perfil-tel">Telefone</label><input id="perfil-tel" type="tel" value={telefone} maxLength={20} onChange={(e) => setTelefone(e.target.value)} /></div>
                <dl className="perfil__fixos">
                    <dt>E-mail</dt><dd>{perfil.email}</dd>
                    <dt>Papel</dt><dd>{perfil.papel}{perfil.crmv ? ` · CRMV ${perfil.crmv}` : ''}</dd>
                    <dt>Setor</dt><dd>{perfil.setor}{perfil.supervisor ? ` · ★ supervisor: ${perfil.supervisor}` : ''}</dd>
                    <dt>Status</dt><dd>{perfil.ativo ? '● Ativo' : '○ Inativo'}</dd>
                </dl>
                <div className="painel__acoes"><Botao type="submit" variante="primario" disabled={ocupado}>Salvar</Botao></div>
                {recado('dados')}
            </form>

            <form className="perfil__bloco" noValidate onSubmit={(e) => { e.preventDefault(); executar('senha', '/perfil/senha', senhas, () => window.location.reload()); }}>
                <h2>Senha</h2>
                {[['senha_atual', 'Senha atual', 'current-password'], ['senha_nova', 'Senha nova (mínimo 8)', 'new-password'], ['senha_nova_confirmation', 'Repita a senha nova', 'new-password']].map(([campo, rotulo, completar]) =>
                    <div className="campo" key={campo}><label htmlFor={campo}>{rotulo}</label>
                        <input id={campo} type="password" autoComplete={completar} maxLength={255} required value={senhas[campo]} onChange={(e) => setSenhas((s) => ({ ...s, [campo]: e.target.value }))} /></div>)}
                <div className="painel__acoes"><Botao type="submit" variante="primario" disabled={ocupado}>Trocar senha</Botao></div>
                {recado('senha')}
            </form>
        </div>
    </Workspace>;
}
