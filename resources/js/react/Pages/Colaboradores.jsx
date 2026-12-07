import { usePage } from '@inertiajs/react';
import { useEffect, useRef, useState } from 'react';
import { flushSync } from 'react-dom';
import Workspace from '../Layouts/Workspace';
import Aviso from '../Components/ui/Aviso';
import Botao from '../Components/ui/Botao';
import CaixaCarregando from '../Components/ui/CaixaCarregando';
import { csrf } from '../Components/usarCartao';

// Tudo abre dentro da ficha da própria pessoa. As regras são conferidas de novo nas rotas JSON /supervisao/* (dono,
// Administrador, tenant, senha); aqui só se monta a tela. PIN e senha temporária ficam só no estado da ficha.
const SITUACOES = [['ativos', 'Ativos'], ['arquivados', 'Arquivados'], ['excluidos', 'Excluídos (lixeira, 90 dias)']];
const SETOR_DO_PAPEL = { recepcao: 'Clínica', veterinario: 'Clínica', atendente: 'Petshop', vendedor: 'Petshop', dono: 'Clínica e petshop' };
const NOME_DO_SETOR = { clinica: 'Clínica', petshop: 'Petshop' };

const ACOES = {
    pin: { url: (u) => `/supervisao/pins/${u.id}/gerar`, aviso: 'Gerar um PIN novo. O anterior deixa de valer.', rotulo: 'Gerar novo PIN', segredo: 'pin', rotuloSegredo: 'PIN' },
    senha: { url: (u) => `/supervisao/usuarios/${u.id}/senha`, aviso: 'Gerar uma senha temporária. A atual deixa de valer e as sessões abertas da pessoa são encerradas.', rotulo: 'Gerar senha temporária', segredo: 'senha_provisoria', rotuloSegredo: 'Senha temporária' },
    excluir: { url: (u) => `/supervisao/usuarios/${u.id}/excluir`, aviso: 'A pessoa vai para a lixeira por 90 dias e perde o acesso agora. Dá para restaurar nesse prazo.', rotulo: 'Excluir', segurar: true },
    restaurar: { url: (u) => `/supervisao/usuarios/${u.id}/restaurar`, aviso: 'A pessoa volta à lista com a conta desligada.', rotulo: 'Restaurar' },
    definitivo: { url: (u) => `/supervisao/usuarios/${u.id}/excluir-definitivo`, aviso: 'Sem volta. Quem tem histórico (agenda, prontuário, vendas) não é apagado.', rotulo: 'Apagar de vez', segurar: true },
};

async function enviar(url, metodo, corpo) {
    const resp = await fetch(url, {
        method: metodo, credentials: 'same-origin', cache: 'no-store',
        headers: { 'Content-Type': 'application/json', Accept: 'application/json', 'X-CSRF-TOKEN': csrf() },
        ...(corpo === undefined ? {} : { body: JSON.stringify(corpo) }),
    }).catch(() => null);
    if (resp && (resp.status === 401 || resp.status === 419)) { window.location.assign('/login'); }
    const dados = resp ? await resp.json().catch(() => ({})) : {};
    return { ok: !!resp && resp.ok, status: resp?.status, dados };
}

const FALHA = 'Não consegui concluir. Nada foi gravado.';

/** O código gerado pelo servidor, mostrado uma vez. Sai do DOM antes de a página ir para o cache do navegador (Voltar). */
function Segredo({ segredo, aoAnotar }) {
    const botao = useRef(null);
    useEffect(() => {
        botao.current?.scrollIntoView({ block: 'nearest' });
        botao.current?.focus();
        const limpar = () => flushSync(aoAnotar);
        window.addEventListener('pagehide', limpar);
        return () => window.removeEventListener('pagehide', limpar);
    }, []);
    return <div className="segredo" role="alert">
        <p>{segredo.rotulo} de {segredo.para}</p>
        <p className="segredo__codigo">{segredo.codigo}</p>
        <p className="segredo__atencao">Anote e entregue à pessoa agora: este código não aparece de novo.</p>
        <Botao ref={botao} variante="primario" onClick={aoAnotar}>Já anotei</Botao>
    </div>;
}

/** Pedido da senha de login de quem age, logo abaixo do botão clicado. */
function PedirSenha({ tipo, u, aoConcluir, aoCancelar }) {
    const def = ACOES[tipo];
    const senha = useRef(null);
    const [erro, setErro] = useState('');
    const [ocupado, setOcupado] = useState(false);
    useEffect(() => { senha.current?.focus(); }, []);

    async function executar(e) {
        e?.preventDefault();
        if (ocupado) return;
        setOcupado(true);
        setErro('');
        const { ok, dados } = await enviar(def.url(u), 'POST', { senha_atual: senha.current?.value ?? '' });
        if (senha.current) senha.current.value = '';
        setOcupado(false);
        if (!ok) { setErro(dados.mensagem || FALHA); senha.current?.focus(); return; }
        const codigo = def.segredo ? dados[def.segredo] : null;
        aoConcluir(dados.mensagem || 'Pronto.', typeof codigo === 'string' ? { para: dados.para || u.nome, rotulo: def.rotuloSegredo, codigo } : null);
    }

    return <form className="ficha-confirmar" noValidate onSubmit={executar}>
        <p>{def.aviso}</p>
        <div className="campo"><label htmlFor={`senha-${u.id}`}>Sua senha de login</label>
            <input type="password" id={`senha-${u.id}`} ref={senha} autoComplete="current-password" maxLength={255} required /></div>
        {erro && <Aviso tipo="erro">{erro}</Aviso>}
        <div className="painel__acoes">
            {def.segurar
                ? <Botao variante="perigo" segurar disabled={ocupado} onClick={executar}>{def.rotulo}</Botao>
                : <Botao type="submit" variante="primario" disabled={ocupado}>{def.rotulo}</Botao>}
            <Botao variante="fantasma" onClick={aoCancelar}>Cancelar</Botao>
        </div>
        {def.segurar && <p className="campo-info">Para confirmar, mantenha o botão pressionado por 2 segundos.</p>}
    </form>;
}

/** Nome, e-mail, papel e CRMV: cadastro novo (u = null) ou edição. */
function Dados({ u, papeis, rotulosPapeis, aoConcluir, aoMudar, aoCancelar }) {
    const original = { name: u?.nome ?? '', email: u?.email ?? '', papel: u?.papel ?? papeis[0] ?? 'atendente', crmv: u?.crmv ?? '' };
    const [campos, setCampos] = useState(original);
    const [erro, setErro] = useState('');
    const [ocupado, setOcupado] = useState(false);
    const senha = useRef(null);
    const mudou = JSON.stringify(campos) !== JSON.stringify(original);
    useEffect(() => { aoMudar?.(mudou); }, [mudou]);
    const campo = (nome) => (e) => setCampos((c) => ({ ...c, [nome]: e.target.value }));
    const id = (nome) => `${nome}-${u?.id ?? 'novo'}`;

    async function salvar(e) {
        e.preventDefault();
        if (ocupado) return;
        setOcupado(true);
        setErro('');
        const corpo = { ...campos, ...(campos.papel === 'veterinario' ? {} : { crmv: '' }), senha_atual: senha.current?.value ?? '' };
        const { ok, dados } = await enviar(u ? `/supervisao/usuarios/${u.id}` : '/supervisao/usuarios', 'POST', corpo);
        if (senha.current) senha.current.value = '';
        setOcupado(false);
        if (!ok) { setErro(dados.mensagem || FALHA); return; }
        const codigo = !u && typeof dados.senha_provisoria === 'string' ? { para: dados.para || campos.name, rotulo: 'Senha temporária', codigo: dados.senha_provisoria } : null;
        aoConcluir(dados.mensagem || 'Salvo.', codigo);
    }

    return <form className="ficha-bloco" noValidate onSubmit={salvar}>
        <h3>Dados</h3>
        <div className="ficha-campos">
            <div className="campo"><label htmlFor={id('nome')}>Nome</label><input id={id('nome')} value={campos.name} maxLength={120} required onChange={campo('name')} /></div>
            <div className="campo"><label htmlFor={id('email')}>E-mail (é o login)</label><input id={id('email')} type="email" value={campos.email} maxLength={190} required autoComplete="off" onChange={campo('email')} /></div>
            <div className="campo"><label htmlFor={id('papel')}>Papel</label>
                <select id={id('papel')} value={campos.papel} onChange={campo('papel')}>{papeis.map((p) => <option key={p} value={p}>{rotulosPapeis[p] || p}</option>)}</select></div>
            {campos.papel === 'veterinario' && <div className="campo"><label htmlFor={id('crmv')}>CRMV</label><input id={id('crmv')} value={campos.crmv} maxLength={20} required onChange={campo('crmv')} /></div>}
        </div>
        {u && campos.papel !== original.papel && <p className="campo-info">Trocar o papel remove o setor de supervisor e o PIN.</p>}
        {(!u || mudou) && <div className="campo ficha-senha"><label htmlFor={id('senha')}>Sua senha de login</label><input type="password" id={id('senha')} ref={senha} autoComplete="current-password" maxLength={255} required /></div>}
        {erro && <Aviso tipo="erro">{erro}</Aviso>}
        <div className="painel__acoes">
            <Botao type="submit" variante="primario" disabled={ocupado || (!!u && !mudou)}>{u ? 'Salvar dados' : 'Cadastrar'}</Botao>
            {aoCancelar && <Botao variante="fantasma" onClick={aoCancelar}>Cancelar</Botao>}
        </div>
    </form>;
}

/** É supervisor? Se for, de qual setor. Mudar apaga o PIN: quem já tem PIN confirma antes. */
function Supervisao({ u, aoConcluir, aoMudar }) {
    const salvo = u.supervisor_setor || '';
    const [eh, setEh] = useState(!!salvo);
    const [setor, setSetor] = useState(salvo);
    const [confirmando, setConfirmando] = useState(false);
    const [erro, setErro] = useState('');
    const [ocupado, setOcupado] = useState(false);
    useEffect(() => { setEh(!!salvo); setSetor(salvo); setConfirmando(false); }, [salvo]);
    const escolhido = eh ? setor : '';
    const mudou = eh !== !!salvo || escolhido !== salvo;
    useEffect(() => { aoMudar(mudou); }, [mudou]);

    async function salvar() {
        if (u.tem_pin && !confirmando) { setConfirmando(true); return; }
        setOcupado(true);
        setErro('');
        const { ok, dados } = await enviar(`/supervisao/supervisores/${u.id}`, 'POST', { setor: escolhido === '' ? null : escolhido });
        setOcupado(false);
        setConfirmando(false);
        if (!ok) { setErro(dados.mensagem || FALHA); return; }
        aoConcluir(dados.mensagem || 'Supervisão atualizada.', null);
    }

    return <>
        <div className="ficha-campos">
            <fieldset className="ficha-opcoes">
                <legend>É supervisor?</legend>
                {[[false, 'Não'], [true, 'Sim']].map(([valor, rotulo]) => <label key={rotulo}>
                    <input type="radio" name={`eh-sup-${u.id}`} checked={eh === valor} onChange={() => { setEh(valor); setConfirmando(false); }} /> {rotulo}
                </label>)}
            </fieldset>
            {eh && <div className="campo"><label htmlFor={`setor-${u.id}`}>Setor que supervisiona</label>
                <select id={`setor-${u.id}`} value={setor} onChange={(e) => { setSetor(e.target.value); setConfirmando(false); }}>
                    <option value="">Escolha o setor</option>
                    {Object.entries(NOME_DO_SETOR).map(([v, t]) => <option key={v} value={v}>{t}</option>)}
                </select></div>}
        </div>
        {confirmando && <Aviso tipo="atencao">O PIN atual desta pessoa será apagado. Confirme para salvar.</Aviso>}
        {erro && <Aviso tipo="erro">{erro}</Aviso>}
        {mudou && <div className="painel__acoes"><Botao variante="primario" disabled={ocupado || (eh && !setor)} onClick={salvar}>{confirmando ? 'Confirmar e salvar' : 'Salvar supervisão'}</Botao></div>}
    </>;
}

function Ficha({ u, situacao, ehAdmin, eu, papeis, rotulosPapeis, recarregar, aoMudar, aoSair }) {
    const [pedindo, setPedindo] = useState(null);
    const [segredo, setSegredo] = useState(null);
    const [aviso, setAviso] = useState(null);
    const [ocupado, setOcupado] = useState(false);
    const [oferecerSenha, setOferecerSenha] = useState(false);
    const sujo = useRef({});
    const marcar = (chave) => (valor) => { sujo.current[chave] = valor; aoMudar(Object.values(sujo.current).some(Boolean)); };

    // Código na tela ainda não anotado conta como pendência: trocar de ficha pergunta antes.
    useEffect(() => { marcar('segredo')(!!segredo); }, [segredo]);

    const ativo = u.ativo !== false;
    const noAr = situacao === 'ativos';
    const gere = u.pode_gerir === true;
    const marcavel = noAr && ativo && u.papel !== 'dono' && u.papel !== 'admin';
    // O PIN é só de quem pode ter; o do dono é dele ou do Administrador. Conta inativa não recebe PIN.
    const podePin = noAr && ativo && u.pode_pin && (ehAdmin || u.papel !== 'dono' || u.id === eu);

    function concluir(mensagem, codigo) {
        if (['excluir', 'restaurar', 'definitivo'].includes(pedindo)) { aoSair(mensagem); return; }
        setPedindo(null);
        setOferecerSenha(false);
        setSegredo(codigo);
        setAviso({ tipo: 'sucesso', texto: mensagem });
        recarregar();
    }
    async function simples(url, corpo) {
        setOcupado(true);
        const { ok, dados } = await enviar(url, 'POST', corpo);
        setOcupado(false);
        setPedindo(null);
        if (ok && /arquivar$/.test(url)) { aoSair(dados.mensagem || 'Pronto.'); return ok; }
        setAviso({ tipo: ok ? 'sucesso' : 'erro', texto: dados.mensagem || (ok ? 'Pronto.' : FALHA) });
        await recarregar();
        return ok;
    }
    const abrir = (tipo) => { setSegredo(null); setAviso(null); setPedindo(tipo); };
    const senhaEm = (...tipos) => tipos.includes(pedindo) && <PedirSenha key={pedindo} tipo={pedindo} u={u} aoConcluir={concluir} aoCancelar={() => setPedindo(null)} />;

    return <div className="ficha-colaborador" id={`ficha-${u.id}`}>
        <div aria-live="polite">{aviso && <Aviso tipo={aviso.tipo}>{aviso.texto}</Aviso>}</div>
        {segredo && <Segredo segredo={segredo} aoAnotar={() => setSegredo(null)} />}

        {noAr && <div className="ficha-conta">
            {u.pode_ativar
                ? <button type="button" className="chave-conta" role="switch" aria-checked={ativo} disabled={ocupado} aria-label={`Conta de ${u.nome}`}
                    onClick={async () => { const ok = await simples(`/supervisao/usuarios/${u.id}/ativo`, { ativo: !ativo }); setOferecerSenha(ok && !ativo && gere); }}>
                    <span className="chave-conta__trilho" aria-hidden="true"><span className="chave-conta__bola" /></span>
                    <span>{ativo ? 'Conta ativa' : 'Conta inativa'}</span>
                </button>
                : <span>Conta {ativo ? 'ativa' : 'inativa'}</span>}
            {oferecerSenha && <Botao variante="secundario" onClick={() => abrir('senha')}>Gerar senha temporária para o retorno</Botao>}
        </div>}

        {noAr && gere && <Dados key={`${u.nome}|${u.email}|${u.papel}|${u.crmv}`} u={u} papeis={papeis} rotulosPapeis={rotulosPapeis} aoConcluir={concluir} aoMudar={marcar('dados')} />}
        {!(noAr && gere) && <p className="campo-info">{u.id === eu ? 'Os seus dados não são alterados por aqui.' : noAr ? 'Os dados desta conta não são alterados por aqui.' : `${rotulosPapeis[u.papel] || u.papel} · ${u.email}`}
            {situacao === 'excluidos' && u.restaurar_ate ? ` · restaurar até ${u.restaurar_ate}` : ''}</p>}

        {noAr && (marcavel || podePin) && <section className="ficha-bloco">
            <h3>Supervisão</h3>
            {marcavel && <Supervisao u={u} aoConcluir={concluir} aoMudar={marcar('supervisao')} />}
            {u.papel === 'dono' && <p className="campo-info">O dono já autoriza em qualquer setor.</p>}
            {podePin && <div className="ficha-linha">
                <span>PIN: {u.tem_pin ? 'gerado' : 'sem PIN'}</span>
                <Botao variante="secundario" onClick={() => abrir('pin')}>Gerar novo PIN</Botao>
                {u.tem_pin && <Botao variante="fantasma" disabled={ocupado} onClick={() => simples(`/supervisao/pins/${u.id}/revogar`, {})}>Revogar</Botao>}
            </div>}
            {senhaEm('pin')}
        </section>}

        {noAr && gere && <section className="ficha-bloco">
            <h3>Acesso</h3>
            <div className="painel__acoes"><Botao variante="secundario" onClick={() => abrir('senha')}>Gerar senha temporária</Botao></div>
            {senhaEm('senha')}
        </section>}

        {gere && <section className="ficha-bloco">
            <div className="ficha-linha ficha-linha--pontas">
                {noAr && <Botao variante="fantasma" disabled={ocupado} onClick={() => simples(`/supervisao/usuarios/${u.id}/arquivar`, {})}>Arquivar</Botao>}
                {situacao === 'arquivados' && <Botao variante="secundario" disabled={ocupado} onClick={() => simples(`/supervisao/usuarios/${u.id}/desarquivar`, {})}>Desarquivar</Botao>}
                {situacao === 'excluidos' && <Botao variante="secundario" onClick={() => abrir('restaurar')}>Restaurar</Botao>}
                {situacao !== 'excluidos'
                    ? <Botao variante="perigo" onClick={() => abrir('excluir')}>Excluir</Botao>
                    : <Botao variante="perigo" onClick={() => abrir('definitivo')}>Apagar de vez</Botao>}
            </div>
            {senhaEm('excluir', 'restaurar', 'definitivo')}
        </section>}
    </div>;
}

export default function Colaboradores({ ehAdmin, rotulosPapeis }) {
    const { usuario } = usePage().props;
    const [usuarios, setUsuarios] = useState(null);
    const [papeis, setPapeis] = useState([]);
    const [situacao, setSituacao] = useState('ativos');
    const [busca, setBusca] = useState('');
    const [papel, setPapel] = useState('');
    const [aberta, setAberta] = useState(null); // id da pessoa, 'novo' ou null
    const [novo, setNovo] = useState(null); // { mensagem, segredo } depois de cadastrar
    const [erro, setErro] = useState('');
    const sujo = useRef(false);
    const pedido = useRef(0);

    async function carregar(qual = situacao) {
        const meu = ++pedido.current;
        setErro('');
        const { ok, status, dados } = await enviar(`/supervisao/supervisores?situacao=${qual}`, 'GET');
        if (meu !== pedido.current) return;
        if (!ok || !Array.isArray(dados.usuarios)) {
            setUsuarios(null);
            setAberta(null);
            setNovo(null);
            setPapeis([]);
            setErro(status === 403 ? 'Seu perfil não tem acesso à equipe.' : dados.mensagem || 'Não consegui carregar a equipe.');
            return;
        }
        setErro('');
        setUsuarios(dados.usuarios || []);
        setPapeis(dados.papeis_cadastraveis || []);
    }
    useEffect(() => { setUsuarios(null); setAberta(null); sujo.current = false; carregar(situacao); return () => { pedido.current++; }; }, [situacao]);

    // Uma ficha por vez; com alteração não salva, pergunta antes de fechar. A ficha aberta rola até ficar visível.
    function alternar(id) {
        if (sujo.current && !window.confirm('Há alterações não salvas nesta ficha. Fechar mesmo assim?')) return;
        sujo.current = false;
        setNovo(null);
        const abrir = aberta === id ? null : id;
        setAberta(abrir);
        if (abrir !== null) setTimeout(() => document.getElementById(`linha-${abrir}`)?.scrollIntoView({ block: 'start', behavior: 'smooth' }), 0);
    }

    const termo = busca.trim().toLowerCase();
    const lista = (usuarios || []).filter((u) => u.id === aberta || ((!papel || u.papel === papel) && (!termo || `${u.nome} ${u.email}`.toLowerCase().includes(termo))));
    const papeisDaLista = [...new Set((usuarios || []).map((u) => u.papel))];

    return <Workspace titulo="Colaboradores">
        <header className="page-header">
            <p className="eyebrow">Gestão da equipe</p>
            <h1>Colaboradores</h1>
            <p className="intro">Abra uma pessoa para editar os dados, a supervisão, o PIN e o acesso.</p>
            <div className="painel__acoes"><Botao variante="primario" disabled={usuarios === null || !papeis.length} aria-expanded={aberta === 'novo'} onClick={() => alternar('novo')}>+ Novo colaborador</Botao></div>
        </header>

        {aberta === 'novo' && <div className="ficha-colaborador ficha-colaborador--nova" id="linha-novo">
            <Dados u={null} papeis={papeis} rotulosPapeis={rotulosPapeis} aoCancelar={() => { sujo.current = false; setAberta(null); }}
                aoMudar={(v) => { sujo.current = v; }}
                aoConcluir={(mensagem, segredo) => { sujo.current = false; setAberta(null); setNovo({ mensagem, segredo }); carregar(); }} />
        </div>}
        {novo && <div className="colaboradores-resultado">
            <Aviso tipo="sucesso">{novo.mensagem}</Aviso>
            {novo.segredo && <Segredo segredo={novo.segredo} aoAnotar={() => setNovo(null)} />}
        </div>}

        <div className="colaboradores-filtros">
            <div className="campo"><label htmlFor="busca-col">Buscar</label><input id="busca-col" type="search" placeholder="Nome ou e-mail" value={busca} onChange={(e) => setBusca(e.target.value)} /></div>
            <div className="campo"><label htmlFor="papel-col">Papel</label>
                <select id="papel-col" value={papel} onChange={(e) => setPapel(e.target.value)}><option value="">Todos</option>{papeisDaLista.map((p) => <option key={p} value={p}>{rotulosPapeis[p] || p}</option>)}</select></div>
            <div className="campo"><label htmlFor="situacao-col">Mostrar</label>
                <select id="situacao-col" value={situacao} onChange={(e) => setSituacao(e.target.value)}>{SITUACOES.map(([v, t]) => <option key={v} value={v}>{t}</option>)}</select></div>
        </div>

        {erro && <Aviso tipo="erro" role="alert">{erro} <Botao onClick={() => carregar()}>Tentar novamente</Botao></Aviso>}
        {usuarios === null
            ? !erro && <CaixaCarregando texto="Consultando…" />
            : lista.length === 0 ? <p className="vazio" role="status">Ninguém nesta lista.</p>
            : <div className="colaboradores">
                <div className="colaboradores__cabecalho" aria-hidden="true"><span>ID</span><span>Nome</span><span>E-mail</span><span>Setor</span><span>Status</span><span /></div>
                <ul>{lista.map((u) => <li key={u.id} id={`linha-${u.id}`}>
                    <button type="button" className="colaboradores__linha" aria-expanded={aberta === u.id} aria-controls={`ficha-${u.id}`} onClick={() => alternar(u.id)}>
                        <span className="colaboradores__id">{u.id}</span>
                        <span><strong>{u.nome}</strong><small>{rotulosPapeis[u.papel] || u.papel}{u.crmv ? ` · ${u.crmv}` : ''}</small></span>
                        <span className="colaboradores__email">{u.email}</span>
                        <span>{SETOR_DO_PAPEL[u.papel] || '—'}{u.supervisor_setor && <small className="colaboradores__selo">★ Supervisor: {NOME_DO_SETOR[u.supervisor_setor]}</small>}</span>
                        <span className={u.ativo !== false ? 'colaboradores__ativo' : 'colaboradores__inativo'}>{u.ativo !== false ? '● Ativo' : '○ Inativo'}</span>
                        <span aria-hidden="true">{aberta === u.id ? '▾' : '▸'}</span>
                    </button>
                    {aberta === u.id && <Ficha u={u} situacao={situacao} ehAdmin={ehAdmin} eu={usuario.id} papeis={papeis} rotulosPapeis={rotulosPapeis}
                        recarregar={carregar} aoMudar={(v) => { sujo.current = v; }}
                        aoSair={(mensagem) => { sujo.current = false; setAberta(null); setNovo({ mensagem }); carregar(); }} />}
                </li>)}</ul>
            </div>}
    </Workspace>;
}
