import { usePage } from '@inertiajs/react';
import { useEffect, useRef, useState } from 'react';
import { flushSync } from 'react-dom';
import Workspace from '../Layouts/Workspace';
import Aviso from '../Components/ui/Aviso';
import Botao from '../Components/ui/Botao';
import CaixaCarregando from '../Components/ui/CaixaCarregando';
import { csrf } from '../Components/usarCartao';

const SETORES = [['', 'Nenhum'], ['clinica', 'Clínica'], ['petshop', 'Petshop']];
const SITUACOES = [['ativos', 'Ativos'], ['arquivados', 'Arquivados'], ['excluidos', 'Excluídos (lixeira, 90 dias)']];

// Ações que pedem a senha de login de quem age (o servidor confere de novo, com teto de tentativas). Excluir e apagar de vez
// também pedem o "segurar 2 s". O que o servidor devolve uma vez (PIN, senha provisória) fica só no estado deste componente.
const ACOES = {
    pin: { url: (u) => `/supervisao/pins/${u.id}/gerar`, titulo: 'Gerar um PIN novo para', aviso: 'O PIN anterior deixa de valer.', rotulo: 'Gerar novo PIN', segredo: 'pin', rotuloSegredo: 'PIN' },
    senha: { url: (u) => `/supervisao/usuarios/${u.id}/senha`, titulo: 'Gerar uma senha provisória para', aviso: 'A senha atual deixa de valer e as sessões abertas da pessoa são encerradas.', rotulo: 'Gerar senha provisória', segredo: 'senha_provisoria', rotuloSegredo: 'Senha provisória' },
    excluir: { url: (u) => `/supervisao/usuarios/${u.id}/excluir`, titulo: 'Excluir', aviso: 'A pessoa vai para a lixeira por 90 dias e perde o acesso agora. Dá para restaurar nesse prazo.', rotulo: 'Excluir', segurar: true, perigo: true },
    restaurar: { url: (u) => `/supervisao/usuarios/${u.id}/restaurar`, titulo: 'Restaurar', aviso: 'A pessoa volta à lista com a conta desligada.', rotulo: 'Restaurar' },
    definitivo: { url: (u) => `/supervisao/usuarios/${u.id}/excluir-definitivo`, titulo: 'Apagar de vez', aviso: 'Sem volta. Quem tem histórico (agenda, prontuário, vendas) não é apagado.', rotulo: 'Apagar de vez', segurar: true, perigo: true },
};

// Tudo é conferido de novo nas rotas JSON (dono, Administrador, tenant, senha); aqui só se monta a tela.
async function enviar(url, metodo, corpo) {
    const resp = await fetch(url, {
        method: metodo, credentials: 'same-origin', cache: 'no-store',
        headers: { 'Content-Type': 'application/json', Accept: 'application/json', 'X-CSRF-TOKEN': csrf() },
        ...(corpo === undefined ? {} : { body: JSON.stringify(corpo) }),
    }).catch(() => null);
    if (resp && (resp.status === 401 || resp.status === 419)) { window.location.assign('/login'); }
    const dados = resp ? await resp.json().catch(() => ({})) : {};
    return { ok: !!resp && resp.ok, dados };
}

function ChaveConta({ u, aoMudar }) {
    const ativo = u.ativo !== false;
    const [ocupado, setOcupado] = useState(false);
    return <button type="button" className="chave-conta" role="switch" aria-checked={ativo} disabled={ocupado} aria-label={`Conta de ${u.nome}: ${ativo ? 'ativa' : 'inativa'}`}
        onClick={async () => { setOcupado(true); await aoMudar(!ativo); setOcupado(false); }}>
        <span className="chave-conta__trilho" aria-hidden="true"><span className="chave-conta__bola" /></span>
        <span>{ativo ? 'Ativo' : 'Inativo'}</span>
    </button>;
}

function Linha({ u, situacao, ehAdmin, eu, rotulosPapeis, mostrar, recarregar, abrirSenha, abrirForm }) {
    const [setor, setSetor] = useState(u.supervisor_setor || '');
    const [ocupado, setOcupado] = useState(false);
    const ativo = u.ativo !== false;
    const noAr = situacao === 'ativos';
    // O botão só existe quando o setor escolhido difere do salvo; depois de salvar, o foco volta ao seletor (o botão some).
    const alterado = setor !== (u.supervisor_setor || '');
    const seletor = useRef(null);
    useEffect(() => setSetor(u.supervisor_setor || ''), [u.supervisor_setor]);

    async function simples(url, corpo, falha, sucessoPadrao) {
        setOcupado(true);
        const { ok, dados } = await enviar(url, 'POST', corpo);
        setOcupado(false);
        mostrar(ok ? `${dados.mensagem || sucessoPadrao}` : (dados.mensagem || falha), ok ? 'sucesso' : 'erro');
        if (ok) await recarregar();
        return ok;
    }
    async function salvarSetor() {
        const ok = await simples(`/supervisao/supervisores/${u.id}`, { setor: setor === '' ? null : setor }, 'Não consegui salvar. Nada foi gravado.', 'Supervisor atualizado.');
        if (ok) seletor.current?.focus();
    }
    const revogar = () => simples(`/supervisao/pins/${u.id}/revogar`, {}, 'Não consegui revogar o PIN. Nada foi gravado.', 'PIN revogado.');
    const arquivar = () => simples(`/supervisao/usuarios/${u.id}/arquivar`, {}, 'Não consegui arquivar. Nada foi gravado.', 'Arquivado.');
    const desarquivar = () => simples(`/supervisao/usuarios/${u.id}/desarquivar`, {}, 'Não consegui desarquivar. Nada foi gravado.', 'Desarquivado.');
    async function mudarConta(novo) {
        const { ok, dados } = await enviar(`/supervisao/usuarios/${u.id}/ativo`, 'POST', { ativo: novo });
        mostrar(ok ? (dados.mensagem || 'Conta atualizada.') : (dados.mensagem || 'Não consegui alterar a conta. Nada foi gravado.'), ok ? 'sucesso' : 'erro');
        // Recarrega sempre: mostra o estado real do servidor (se falhou, o interruptor volta ao que era).
        recarregar();
    }

    let tdSetor;
    if (u.papel === 'dono') tdSetor = 'Todos (dono)';
    else if (u.papel === 'admin') tdSetor = 'Não autoriza (Administrador)';
    else if (noAr && ativo) tdSetor = <div className="campo">
        <label className="sr-only" htmlFor={`setor-${u.id}`}>Setor que {u.nome} supervisiona</label>
        <select id={`setor-${u.id}`} ref={seletor} value={setor} onChange={(e) => setSetor(e.target.value)}>{SETORES.map(([v, t]) => <option key={v} value={v}>{t}</option>)}</select>
    </div>;
    else tdSetor = u.supervisor_setor === 'clinica' ? 'Clínica' : u.supervisor_setor === 'petshop' ? 'Petshop' : 'Nenhum';

    // Dono e Administrador têm o mesmo poder aqui. O PIN é só de quem pode ter; o de outro dono é do Administrador. Conta inativa não recebe PIN.
    const podePin = noAr && ativo && u.pode_pin && (ehAdmin || u.papel !== 'dono' || u.id === eu);
    const podeGerir = u.pode_gerir === true;

    return <tr className={ativo ? undefined : 'linha-inativa'}>
        <td>{u.nome}{situacao === 'excluidos' && u.restaurar_ate && <small> (restaurar até {u.restaurar_ate})</small>}</td>
        <td>{rotulosPapeis[u.papel] || u.papel}{u.crmv ? <small> {u.crmv}</small> : null}</td>
        <td>{tdSetor}</td>
        <td>{u.pode_pin ? (u.tem_pin ? 'Gerado' : 'Sem PIN') : '—'}</td>
        <td>{(!noAr || !u.pode_ativar)
            ? <span className={`estado-conta${ativo ? '' : ' estado-conta--inativo'}`}>{ativo ? 'Ativo' : 'Inativo'}</span>
            : <ChaveConta u={u} aoMudar={mudarConta} />}</td>
        <td><div className="supervisao-acoes">
            {noAr && ativo && alterado && u.papel !== 'dono' && u.papel !== 'admin' && <Botao variante="secundario" disabled={ocupado} aria-label={`Salvar o setor de ${u.nome}`} onClick={salvarSetor}>Salvar setor</Botao>}
            {podePin && <Botao variante="secundario" aria-label={`Gerar novo PIN para ${u.nome}`} onClick={() => abrirSenha('pin', u)}>Gerar novo PIN</Botao>}
            {podePin && u.tem_pin && <Botao variante="perigo" disabled={ocupado} aria-label={`Revogar o PIN de ${u.nome}`} onClick={revogar}>Revogar PIN</Botao>}
            {noAr && podeGerir && <Botao variante="secundario" aria-label={`Editar o cadastro de ${u.nome}`} onClick={() => abrirForm('editar', u)}>Editar</Botao>}
            {noAr && podeGerir && <Botao variante="secundario" aria-label={`Gerar senha provisória para ${u.nome}`} onClick={() => abrirSenha('senha', u)}>Nova senha</Botao>}
            {noAr && podeGerir && <Botao variante="secundario" disabled={ocupado} aria-label={`Arquivar ${u.nome}`} onClick={arquivar}>Arquivar</Botao>}
            {situacao === 'arquivados' && podeGerir && <Botao variante="secundario" disabled={ocupado} aria-label={`Desarquivar ${u.nome}`} onClick={desarquivar}>Desarquivar</Botao>}
            {situacao !== 'excluidos' && podeGerir && <Botao variante="perigo" aria-label={`Excluir ${u.nome}`} onClick={() => abrirSenha('excluir', u)}>Excluir</Botao>}
            {situacao === 'excluidos' && podeGerir && <Botao variante="secundario" aria-label={`Restaurar ${u.nome}`} onClick={() => abrirSenha('restaurar', u)}>Restaurar</Botao>}
            {situacao === 'excluidos' && podeGerir && <Botao variante="perigo" aria-label={`Apagar ${u.nome} de vez`} onClick={() => abrirSenha('definitivo', u)}>Apagar de vez</Botao>}
        </div></td>
    </tr>;
}

export default function Supervisao({ ehDono, ehAdmin, rotulosPapeis }) {
    const { usuario } = usePage().props;
    const [usuarios, setUsuarios] = useState(null);
    const [situacao, setSituacao] = useState('ativos');
    const [papeis, setPapeis] = useState([]);
    const [aviso, setAviso] = useState(null);
    const [alvo, setAlvo] = useState(null); // { tipo, u }: ação que pede a senha de login
    const [form, setForm] = useState(null); // { modo: 'criar' | 'editar', u?, campos }
    const [segredo, setSegredo] = useState(null); // { para, rotulo, codigo }
    const [gerando, setGerando] = useState(false);
    const senha = useRef(null);
    const caixaSegredo = useRef(null);
    const montado = useRef(true);

    const mostrar = (texto, tipo) => setAviso({ texto, tipo });
    async function carregar(qual = situacao) {
        const { ok, dados } = await enviar(`/supervisao/supervisores?situacao=${qual}`, 'GET');
        if (!montado.current) return;
        if (!ok) { mostrar(dados.mensagem || 'Não consegui carregar a equipe. Tente novamente.', 'erro'); return; }
        setUsuarios(dados.usuarios || []);
        setPapeis(dados.papeis_cadastraveis || []);
    }
    useEffect(() => {
        montado.current = true;
        // Saiu da página sem "Já anotei": o código e a senha não ficam na tela guardada para o Voltar.
        // flushSync: o segredo precisa sair do DOM antes de a página ir para o cache do navegador (Voltar).
        const limpar = () => { flushSync(() => setSegredo(null)); if (senha.current) senha.current.value = ''; };
        window.addEventListener('pagehide', limpar);
        return () => { montado.current = false; window.removeEventListener('pagehide', limpar); };
    }, []);
    useEffect(() => { setUsuarios(null); carregar(situacao); }, [situacao]);
    useEffect(() => { if (segredo) caixaSegredo.current?.focus(); }, [segredo]);

    function abrirSenha(tipo, u) { setSegredo(null); setForm(null); setAlvo({ tipo, u }); setTimeout(() => senha.current?.focus(), 0); }
    function abrirForm(modo, u) {
        setSegredo(null); setAlvo(null);
        setForm({ modo, u, campos: { name: u?.nome ?? '', email: u?.email ?? '', papel: u?.papel ?? papeis[0] ?? 'atendente', crmv: u?.crmv ?? '' } });
    }
    function cancelar() { if (senha.current) senha.current.value = ''; setAlvo(null); setForm(null); }
    const limparSenha = () => { if (senha.current) senha.current.value = ''; };

    function resultado(ok, dados, chaveSegredo, rotulo, para) {
        // A senha não fica na tela depois do envio, com acerto ou erro.
        limparSenha();
        if (!ok) { mostrar(dados.mensagem || 'Não consegui concluir. Nada foi gravado.', 'erro'); senha.current?.focus(); return false; }
        mostrar(dados.mensagem || 'Pronto.', 'sucesso');
        if (chaveSegredo && typeof dados[chaveSegredo] === 'string') setSegredo({ para: dados.para || para, rotulo, codigo: dados[chaveSegredo] });
        setAlvo(null); setForm(null);
        carregar();
        return true;
    }

    async function executarAcao(e) {
        e?.preventDefault();
        if (!alvo || gerando) return;
        const def = ACOES[alvo.tipo];
        setGerando(true);
        const { ok, dados } = await enviar(def.url(alvo.u), 'POST', { senha_atual: senha.current?.value ?? '' });
        setGerando(false);
        resultado(ok, dados, def.segredo, def.rotuloSegredo, alvo.u.nome);
    }

    async function salvarForm(e) {
        e.preventDefault();
        if (!form || gerando) return;
        const criar = form.modo === 'criar';
        setGerando(true);
        const corpo = { ...form.campos, ...(form.campos.papel === 'veterinario' ? {} : { crmv: '' }), senha_atual: senha.current?.value ?? '' };
        const { ok, dados } = await enviar(criar ? '/supervisao/usuarios' : `/supervisao/usuarios/${form.u.id}`, 'POST', corpo);
        setGerando(false);
        resultado(ok, dados, criar ? 'senha_provisoria' : null, 'Senha provisória', form.campos.name);
    }
    const campo = (nome) => (e) => setForm((f) => ({ ...f, campos: { ...f.campos, [nome]: e.target.value } }));

    const def = alvo ? ACOES[alvo.tipo] : null;

    return <Workspace titulo="Supervisão">
        <header className="page-header">
            <p className="eyebrow">Gestão da equipe</p>
            <h1>Supervisão</h1>
            <p className="intro">Cadastre a equipe, marque quem supervisiona cada setor e gere ou revogue o PIN de autorização. O supervisor do setor e o dono autorizam estornos, recontagem de estoque e exclusões só com o PIN, que aparece uma vez só, aqui.</p>
            <div className="painel__acoes"><Botao variante="primario" disabled={form?.modo === 'criar'} onClick={() => abrirForm('criar')}>Novo funcionário</Botao></div>
        </header>

        <div className="supervisao-aviso" role="status" aria-live="polite">{aviso && <Aviso tipo={aviso.tipo}>{aviso.texto}</Aviso>}</div>

        {segredo && <div className="pin-gerado" role="alert">
            <p>{segredo.rotulo} de {segredo.para}:</p>
            <p className="pin-gerado__codigo">{segredo.codigo}</p>
            <p>Anote e entregue à pessoa agora: este código não aparece de novo.{segredo.rotulo === 'PIN' ? ' Um código novo invalida o anterior.' : ' Ela entra com o e-mail cadastrado e esta senha.'}</p>
            <Botao ref={caixaSegredo} variante="primario" onClick={() => setSegredo(null)}>Já anotei</Botao>
        </div>}

        {form && <form className="painel" noValidate onSubmit={salvarForm} aria-label={form.modo === 'criar' ? 'Novo funcionário' : `Editar ${form.u.nome}`}>
            <p className="campo-info gerar-pin-para">{form.modo === 'criar' ? 'Novo funcionário. A senha provisória aparece uma vez, depois de salvar.' : `Editar o cadastro de ${form.u.nome}. Trocar o papel zera o setor de supervisor e o PIN.`}</p>
            <div className="campo"><label htmlFor="func-nome">Nome</label><input id="func-nome" value={form.campos.name} maxLength={120} required onChange={campo('name')} /></div>
            <div className="campo"><label htmlFor="func-email">E-mail (é o login)</label><input id="func-email" type="email" value={form.campos.email} maxLength={190} required autoComplete="off" onChange={campo('email')} /></div>
            <div className="campo"><label htmlFor="func-papel">Papel</label>
                <select id="func-papel" value={form.campos.papel} onChange={campo('papel')}>{papeis.map((p) => <option key={p} value={p}>{rotulosPapeis[p] || p}</option>)}</select></div>
            {form.campos.papel === 'veterinario' && <div className="campo"><label htmlFor="func-crmv">CRMV</label><input id="func-crmv" value={form.campos.crmv} maxLength={20} required onChange={campo('crmv')} /></div>}
            <div className="campo"><label htmlFor="senha-admin">Sua senha de login</label><input type="password" id="senha-admin" ref={senha} autoComplete="current-password" maxLength={255} required /></div>
            <div className="painel__acoes">
                <Botao type="submit" variante="primario" disabled={gerando}>{form.modo === 'criar' ? 'Cadastrar' : 'Salvar'}</Botao>
                <Botao variante="secundario" onClick={cancelar}>Cancelar</Botao>
            </div>
        </form>}

        {alvo && <form className="painel" noValidate onSubmit={executarAcao}>
            <p className="campo-info gerar-pin-para">{def.titulo} {alvo.u.nome}. {def.aviso}</p>
            <div className="campo">
                <label htmlFor="senha-admin">Sua senha de login</label>
                <input type="password" id="senha-admin" ref={senha} autoComplete="current-password" maxLength={255} required />
            </div>
            <div className="painel__acoes">
                {def.segurar
                    ? <Botao variante="perigo" segurar disabled={gerando} onClick={executarAcao}>{def.rotulo}</Botao>
                    : <Botao type="submit" variante="primario" disabled={gerando}>{def.rotulo}</Botao>}
                <Botao variante="secundario" onClick={cancelar}>Cancelar</Botao>
            </div>
            {def.segurar && <p className="campo-info">Para confirmar, mantenha o botão pressionado por 2 segundos.</p>}
        </form>}

        <section className="supervisao-secao" aria-labelledby="titulo-supervisores">
            <h2 id="titulo-supervisores">Equipe</h2>
            <p>Desmarcar ou trocar o setor zera o PIN da pessoa. O dono não é marcado: ele já autoriza em qualquer setor. Gerar PIN pede a sua senha de login. Quem tem histórico nunca é apagado de vez.</p>
            <div className="campo">
                <label htmlFor="situacao-equipe">Mostrar</label>
                <select id="situacao-equipe" value={situacao} onChange={(e) => { cancelar(); setSituacao(e.target.value); }}>{SITUACOES.map(([v, t]) => <option key={v} value={v}>{t}</option>)}</select>
            </div>
            {usuarios === null
                ? <CaixaCarregando texto="Consultando…" />
                : usuarios.length === 0 ? <p className="vazio">Ninguém nesta lista.</p>
                : <div className="tabela-rolagem" id="tabela-supervisores"><table>
                    <thead><tr><th scope="col">Nome</th><th scope="col">Papel</th><th scope="col">Setor que supervisiona</th><th scope="col">PIN</th><th scope="col">Conta</th><th scope="col">Ações</th></tr></thead>
                    <tbody>{usuarios.map((u) => <Linha key={u.id} u={u} situacao={situacao} ehAdmin={ehAdmin} eu={usuario.id} rotulosPapeis={rotulosPapeis}
                        mostrar={mostrar} recarregar={carregar} abrirSenha={abrirSenha} abrirForm={abrirForm} />)}</tbody>
                </table></div>}
        </section>
    </Workspace>;
}
