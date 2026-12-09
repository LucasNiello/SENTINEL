import { usePage } from '@inertiajs/react';
import { useEffect, useRef, useState } from 'react';
import { flushSync } from 'react-dom';
import Workspace from '../Layouts/Workspace';
import Aviso from '../Components/ui/Aviso';
import Botao from '../Components/ui/Botao';
import CaixaCarregando from '../Components/ui/CaixaCarregando';
import { csrf } from '../Components/usarCartao';
import { IconeCadastro } from '../Components/AcoesCadastro';

// Tudo abre dentro da ficha da própria pessoa. As regras são conferidas de novo nas rotas JSON /supervisao/* (dono,
// Administrador, tenant, senha); aqui só se monta a tela. PIN e senha temporária ficam só no estado da ficha.
const SITUACOES = [['ativos', 'Ativos'], ['arquivados', 'Arquivados'], ['excluidos', 'Excluídos (lixeira, 90 dias)']];
const SETOR_DO_PAPEL = { recepcao: 'Clínica', veterinario: 'Clínica', atendente: 'Petshop', vendedor: 'Petshop', dono: 'Clínica e petshop' };
const NOME_DO_SETOR = { clinica: 'Clínica', petshop: 'Petshop' };

const ACOES = {
    pin: { url: (u) => `/supervisao/pins/${u.id}/gerar`, aviso: 'Gerar um PIN novo. O anterior deixa de valer.', rotulo: 'Gerar novo PIN', segredo: 'pin', rotuloSegredo: 'PIN' },
    senha: { url: (u) => `/supervisao/usuarios/${u.id}/senha`, aviso: 'Gerar uma senha temporária. A atual deixa de valer e as sessões abertas da pessoa são encerradas.', rotulo: 'Gerar senha temporária', segredo: 'senha_provisoria', rotuloSegredo: 'Senha temporária' },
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

/** Selo de supervisor: escudo azul (cor do farol) à direita do nome; o texto "supervisor setor" vai na linha de baixo. */
function Escudo() {
    return <svg className="selo-supervisor" viewBox="0 0 24 24" width="16" height="16" role="img" aria-label="Supervisor">
        <title>Supervisor</title><path d="M12 2 4 5v6c0 5 3.4 9.4 8 11 4.6-1.6 8-6 8-11V5z" />
    </svg>;
}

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

/**
 * Edição da ficha com UM Salvar para tudo (07/12, decisão do Lucas): conta ativa/inativa, dados (nome, e-mail, telefone, papel, CRMV)
 * e supervisão (sim/não + setor). O que mudou fica marcado; o Salvar manda só o que mudou, uma rota por vez (dados, supervisão,
 * conta), e cada rota confere as suas regras de novo no servidor. Se um passo falhar, o que já gravou fica gravado, o que não gravou
 * continua na tela como alteração pendente, e a mensagem diz qual foi qual. Gerar PIN, senha temporária, arquivar e excluir
 * continuam fora: produzem código ou são irreversíveis, e cada um pede a sua própria confirmação.
 */
function FichaEdicao({ u, papeis, rotulosPapeis, verDados, verSupervisao, verConta, aoSalvar, aoEstado, idForm }) {
    const salvoSetor = u.supervisor_setor || '';
    const ativoSalvo = u.ativo !== false;
    const original = { name: u.nome ?? '', email: u.email ?? '', telefone: u.telefone ?? '', papel: u.papel ?? '', crmv: u.crmv ?? '' };
    const [campos, setCampos] = useState(original);
    const [eh, setEh] = useState(!!salvoSetor);
    const [setor, setSetor] = useState(salvoSetor);
    const [ativo, setAtivo] = useState(ativoSalvo);
    const [confirmando, setConfirmando] = useState(false);
    const [erro, setErro] = useState('');
    const [ocupado, setOcupado] = useState(false);

    const mudouDados = verDados && JSON.stringify(campos) !== JSON.stringify(original);
    const papelMudou = verDados && campos.papel !== original.papel;
    const escolhido = eh ? setor : '';
    // Trocar o papel remove o setor e o PIN no servidor: a supervisão digitada junto não vale mais.
    const mudouSup = verSupervisao && !papelMudou && (eh !== !!salvoSetor || escolhido !== salvoSetor);
    const mudouConta = verConta && ativo !== ativoSalvo;
    const total = [mudouDados, mudouSup, mudouConta].filter(Boolean).length;
    useEffect(() => { aoEstado({ total, ocupado, confirmando }); }, [total, ocupado, confirmando]);
    useEffect(() => { setConfirmando(false); }, [campos, eh, setor, ativo]);

    const campo = (nome) => (e) => setCampos((c) => ({ ...c, [nome]: e.target.value }));
    const id = (nome) => `${nome}-${u.id}`;

    async function salvar(e) {
        e.preventDefault();
        if (ocupado || total === 0) return;
        if (mudouSup && eh && !setor) { setErro('Escolha o setor que a pessoa supervisiona.'); return; }
        if (mudouSup && u.tem_pin && !confirmando) { setConfirmando(true); return; }
        setOcupado(true);
        setErro('');
        const feitos = [];
        let falha = null;
        if (mudouDados) {
            const corpo = { ...campos, ...(campos.papel === 'veterinario' ? {} : { crmv: '' }) };
            const r = await enviar(`/supervisao/usuarios/${u.id}`, 'POST', corpo);
            if (r.ok) feitos.push('os dados'); else falha = { passo: 'os dados', texto: r.dados.mensagem || FALHA };
        }
        if (!falha && mudouSup) {
            const r = await enviar(`/supervisao/supervisores/${u.id}`, 'POST', { setor: escolhido === '' ? null : escolhido });
            if (r.ok) feitos.push('a supervisão'); else falha = { passo: 'a supervisão', texto: r.dados.mensagem || FALHA };
        }
        if (!falha && mudouConta) {
            const r = await enviar(`/supervisao/usuarios/${u.id}/ativo`, 'POST', { ativo });
            if (r.ok) feitos.push(ativo ? 'a conta (ativada)' : 'a conta (desativada)'); else falha = { passo: 'a conta', texto: r.dados.mensagem || FALHA };
        }
        setOcupado(false);
        setConfirmando(false);
        if (papelMudou && feitos.includes('os dados')) { setEh(false); setSetor(''); }
        const lista = feitos.join(', ').replace(/, ([^,]*)$/, ' e $1');
        if (falha) {
            setErro(feitos.length ? `Salvei ${lista}, mas não consegui salvar ${falha.passo}: ${falha.texto}` : falha.texto);
            await aoSalvar(feitos.length ? `Salvei ${lista}.` : null, false);
            return;
        }
        await aoSalvar('Alterações salvas.', mudouConta && ativo && !ativoSalvo);
    }

    return <form className="ficha-edicao" id={idForm} noValidate onSubmit={salvar}>
        {verConta && <section className="ficha-bloco">
            <h3>Conta</h3>
            <div className="ficha-conta">
                <button type="button" className="chave-conta" role="switch" aria-checked={ativo} disabled={ocupado} aria-label={`Conta de ${u.nome}`} onClick={() => setAtivo((v) => !v)}>
                    <span className="chave-conta__trilho" aria-hidden="true"><span className="chave-conta__bola" /></span>
                    <span>{ativo ? 'Conta ativa' : 'Conta inativa'}</span>
                </button>
            </div>
        </section>}

        {verDados && <section className="ficha-bloco">
            <h3>Dados</h3>
            <div className="ficha-campos">
                <div className="campo"><label htmlFor={id('nome')}>Nome</label><input id={id('nome')} value={campos.name} maxLength={120} required onChange={campo('name')} /></div>
                <div className="campo"><label htmlFor={id('email')}>E-mail (é o login)</label><input id={id('email')} type="email" value={campos.email} maxLength={190} required autoComplete="off" onChange={campo('email')} /></div>
                <div className="campo"><label htmlFor={id('telefone')}>Telefone</label><input id={id('telefone')} type="tel" inputMode="tel" value={campos.telefone} maxLength={20} autoComplete="off" onChange={campo('telefone')} /></div>
                <div className="campo"><label htmlFor={id('papel')}>Papel</label>
                    <select id={id('papel')} value={campos.papel} onChange={campo('papel')}>{[...new Set([original.papel, ...papeis])].map((p) => <option key={p} value={p}>{rotulosPapeis[p] || p}</option>)}</select></div>
                {campos.papel === 'veterinario' && <div className="campo"><label htmlFor={id('crmv')}>CRMV</label><input id={id('crmv')} value={campos.crmv} maxLength={20} required onChange={campo('crmv')} /></div>}
            </div>
            {papelMudou && <p className="campo-info">Trocar o papel remove o setor de supervisor e o PIN.</p>}
        </section>}

        {verSupervisao && <section className="ficha-bloco">
            <h3>Supervisão</h3>
            <div className="ficha-campos">
                <fieldset className="ficha-opcoes" disabled={papelMudou}>
                    <legend>É supervisor?</legend>
                    {[[false, 'Não'], [true, 'Sim']].map(([valor, rotulo]) => <label key={rotulo}>
                        <input type="radio" name={`eh-sup-${u.id}`} checked={eh === valor} onChange={() => setEh(valor)} /> {rotulo}
                    </label>)}
                </fieldset>
                {eh && <div className="campo"><label htmlFor={id('setor')}>Setor que supervisiona</label>
                    <select id={id('setor')} value={setor} disabled={papelMudou} onChange={(e) => setSetor(e.target.value)}>
                        <option value="">Escolha o setor</option>
                        {Object.entries(NOME_DO_SETOR).map(([v, t]) => <option key={v} value={v}>{t}</option>)}
                    </select></div>}
            </div>
        </section>}

        {confirmando && <Aviso tipo="atencao">O PIN atual desta pessoa será apagado. Confirme para salvar.</Aviso>}
        {erro && <Aviso tipo="erro">{erro}</Aviso>}
    </form>;
}

function Ficha({ u, situacao, ehAdmin, eu, papeis, rotulosPapeis, recarregar, aoMudar, aoSair }) {
    const [pedindo, setPedindo] = useState(null);
    const [segredo, setSegredo] = useState(null);
    const [aviso, setAviso] = useState(null);
    const [ocupado, setOcupado] = useState(false);
    const [oferecerSenha, setOferecerSenha] = useState(false);
    const [edicao, setEdicao] = useState({ total: 0, ocupado: false, confirmando: false });
    const sujo = useRef({});
    const marcar = (chave) => (valor) => { sujo.current[chave] = valor; aoMudar(Object.values(sujo.current).some(Boolean)); };

    // Código na tela ainda não anotado conta como pendência: trocar de ficha pergunta antes.
    useEffect(() => { marcar('segredo')(!!segredo); }, [segredo]);

    const ativo = u.ativo !== false;
    const noAr = situacao === 'ativos';
    const gere = u.pode_gerir === true;
    const marcavel = noAr && ativo && u.papel !== 'dono' && u.papel !== 'admin';
    // O PIN é só de quem pode ter; o do dono é dele ou do Administrador. Conta inativa não recebe PIN.
    // Durante a confirmação de excluir/apagar de vez (ou enquanto arquivar corre), o SALVAR se apaga: uma ação grave por vez.
    const saindo = pedindo === 'excluir' || pedindo === 'definitivo' || ocupado;
    const temEdicao = noAr && (gere || marcavel || !!u.pode_ativar);
    const podePin = noAr && ativo && u.pode_pin && (ehAdmin || u.papel !== 'dono' || u.id === eu);

    function concluir(mensagem, codigo) {
        if (['excluir', 'restaurar', 'definitivo'].includes(pedindo)) { aoSair(mensagem); return; }
        setPedindo(null);
        setOferecerSenha(false);
        setSegredo(codigo ? { ...codigo, alvo: pedindo } : null);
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
    // 07/12 (Lucas): excluir, restaurar e apagar de vez não pedem senha; o gesto de segurar 2 s (ou o clique, no restaurar) basta.
    async function sair(url) {
        setOcupado(true);
        const { ok, dados } = await enviar(url, 'POST', {});
        setOcupado(false);
        if (ok) { aoSair(dados.mensagem || 'Pronto.'); return; }
        setAviso({ tipo: 'erro', texto: dados.mensagem || FALHA });
    }
    const abrir = (tipo) => { setSegredo(null); setAviso(null); setPedindo(tipo); };
    const senhaEm = (...tipos) => tipos.includes(pedindo) && <PedirSenha key={pedindo} tipo={pedindo} u={u} aoConcluir={concluir} aoCancelar={() => setPedindo(null)} />;

    return <div className="ficha-colaborador" id={`ficha-${u.id}`}>
        <div aria-live="polite">{aviso && <Aviso tipo={aviso.tipo}>{aviso.texto}</Aviso>}</div>
        {segredo && !['pin', 'senha'].includes(segredo.alvo) && <Segredo segredo={segredo} aoAnotar={() => setSegredo(null)} />}

        {temEdicao ? <FichaEdicao u={u} papeis={papeis} rotulosPapeis={rotulosPapeis}
            verDados={noAr && gere} verSupervisao={marcavel} verConta={noAr && !!u.pode_ativar}
            idForm={`form-ficha-${u.id}`}
            aoEstado={(e) => { setEdicao(e); marcar('edicao')(e.total > 0); }}
            aoSalvar={async (mensagem, oferecer) => { setSegredo(null); setAviso(mensagem ? { tipo: 'sucesso', texto: mensagem } : null); setOferecerSenha(!!oferecer && gere); await recarregar(); }} />
            : <p className="campo-info">{u.id === eu ? 'Os seus dados não são alterados por aqui.' : noAr ? 'Os dados desta conta não são alterados por aqui.' : `${rotulosPapeis[u.papel] || u.papel} · ${u.email}`}
                {situacao === 'excluidos' && u.restaurar_ate ? ` · restaurar até ${u.restaurar_ate}` : ''}</p>}
        {oferecerSenha && <div className="ficha-conta"><Botao variante="secundario" onClick={() => abrir('senha')}>Gerar senha temporária para o retorno</Botao></div>}

        {noAr && (marcavel || podePin) && u.papel === 'dono' && <p className="campo-info">O dono já autoriza em qualquer setor.</p>}
        {noAr && podePin && <section className="ficha-bloco ficha-bloco--escrita">
            <h3>PIN de autorização</h3>
            {segredo?.alvo === 'pin' ? <Segredo segredo={segredo} aoAnotar={() => setSegredo(null)} /> : <>
                <div className="ficha-linha">
                    <span>PIN: {u.tem_pin ? 'gerado' : 'sem PIN'}</span>
                    <Botao variante="secundario" onClick={() => abrir('pin')}>Gerar novo PIN</Botao>
                    {u.tem_pin && <Botao variante="fantasma" disabled={ocupado} onClick={() => simples(`/supervisao/pins/${u.id}/revogar`, {})}>Revogar</Botao>}
                </div>
                {senhaEm('pin')}
            </>}
        </section>}

        {noAr && gere && <section className="ficha-bloco ficha-bloco--escrita">
            <h3>Acesso</h3>
            {segredo?.alvo === 'senha' ? <Segredo segredo={segredo} aoAnotar={() => setSegredo(null)} /> : <>
                <div className="painel__acoes"><Botao variante="secundario" onClick={() => abrir('senha')}>Gerar senha temporária</Botao></div>
                {senhaEm('senha')}
            </>}
        </section>}

        {(temEdicao || gere) && <div className="ficha-acoes-fim ficha-acoes-fim--pontas">
            {temEdicao ? <Botao type="submit" form={`form-ficha-${u.id}`} variante="primario" className={edicao.total > 0 && !edicao.ocupado && !saindo ? 'botao--pendente' : ''}
                disabled={edicao.ocupado || edicao.total === 0 || saindo}>{edicao.confirmando ? 'CONFIRMAR E SALVAR' : 'SALVAR'}</Botao> : <span />}
            {gere && (pedindo === 'excluir' || pedindo === 'definitivo'
                // Excluir e Apagar de vez: o primeiro clique só abre a confirmação; é nela que se segura 2 s.
                ? <div className="ficha-acoes-fim ficha-acoes-fim--ou">
                    <Botao variante="perigo" segurar disabled={ocupado} onClick={() => sair(`/supervisao/usuarios/${u.id}/${pedindo === 'excluir' ? 'excluir' : 'excluir-definitivo'}`)}>
                        {pedindo === 'excluir' ? 'Segure para excluir' : 'Segure para apagar de vez'}</Botao>
                    <span aria-hidden="true">ou</span>
                    <Botao variante="secundario" disabled={ocupado} onClick={() => setPedindo(null)}>Cancelar</Botao>
                </div>
                : <div className="ficha-acoes-fim">
                    {noAr && <Botao variante="secundario" disabled={ocupado} onClick={() => simples(`/supervisao/usuarios/${u.id}/arquivar`, {})}>Arquivar</Botao>}
                    {situacao === 'arquivados' && <Botao variante="secundario" disabled={ocupado} onClick={() => simples(`/supervisao/usuarios/${u.id}/desarquivar`, {})}>Desarquivar</Botao>}
                    {situacao === 'excluidos' && <Botao variante="secundario" disabled={ocupado} onClick={() => sair(`/supervisao/usuarios/${u.id}/restaurar`)}>Restaurar</Botao>}
                    {situacao !== 'excluidos'
                        ? <Botao variante="perigo" disabled={ocupado} onClick={() => abrir('excluir')}>Excluir</Botao>
                        : <Botao variante="perigo" disabled={ocupado} onClick={() => abrir('definitivo')}>Apagar de vez</Botao>}
                </div>)}
        </div>}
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
        <header className="page-header cad-cabecalho">
            <p className="eyebrow">Gestão da equipe</p>
            <h1>Colaboradores</h1>
            <p className="intro">Abra uma pessoa para editar os dados, a supervisão, o PIN e o acesso.</p>
            <Botao variante="primario" className="cad-novo" disabled={usuarios === null || !papeis.length} aria-expanded={aberta === 'novo'} onClick={() => alternar('novo')}><IconeCadastro tipo="novo" />Novo colaborador</Botao>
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

        <form className="painel cad-filtros colaboradores-filtros" aria-label="Filtros" onSubmit={(e) => e.preventDefault()}>
            <div className="campo"><label htmlFor="busca-col">Buscar</label><input id="busca-col" type="search" placeholder="Nome ou e-mail" value={busca} onChange={(e) => setBusca(e.target.value)} /></div>
            <div className="campo"><label htmlFor="papel-col">Papel</label>
                <select id="papel-col" value={papel} onChange={(e) => setPapel(e.target.value)}><option value="">Todos</option>{papeisDaLista.map((p) => <option key={p} value={p}>{rotulosPapeis[p] || p}</option>)}</select></div>
            <div className="campo"><label htmlFor="situacao-col">Mostrar</label>
                <select id="situacao-col" value={situacao} onChange={(e) => setSituacao(e.target.value)}>{SITUACOES.map(([v, t]) => <option key={v} value={v}>{t}</option>)}</select></div>
        </form>

        {erro && <Aviso tipo="erro" role="alert">{erro} <Botao onClick={() => carregar()}>Tentar novamente</Botao></Aviso>}
        {usuarios === null
            ? !erro && <CaixaCarregando texto="Consultando…" />
            : lista.length === 0 ? <div className="cad-vazio" role="status"><p>Ninguém nesta lista.</p></div>
            : <section className="cad-resultados" aria-labelledby="col-titulo">
                <header className="cad-resumo"><div><h2 id="col-titulo">Colaboradores encontrados</h2>
                    <span className="cad-conta">{lista.length} {lista.length === 1 ? 'pessoa' : 'pessoas'}</span></div></header>
                <div className={`colaboradores${aberta !== null && aberta !== 'novo' ? ' colaboradores--com-ficha' : ''}`}>
                <div className="colaboradores__cabecalho" aria-hidden="true"><span>ID</span><span>Nome</span><span>E-mail</span><span>Setor</span><span>Status</span><span /></div>
                <ul>{lista.map((u) => <li key={u.id} id={`linha-${u.id}`} className={aberta === u.id ? 'colaboradores__item--aberto' : undefined}>
                    <button type="button" className="colaboradores__linha" aria-expanded={aberta === u.id} aria-controls={`ficha-${u.id}`} onClick={() => alternar(u.id)}>
                        <span className="colaboradores__id">{u.id}</span>
                        <span><strong>{u.nome}{u.supervisor_setor && <Escudo />}</strong><small>{rotulosPapeis[u.papel] || u.papel}{u.crmv ? ` · ${u.crmv}` : ''}{u.supervisor_setor ? ` · supervisor ${(NOME_DO_SETOR[u.supervisor_setor] || '').toLowerCase()}` : ''}</small></span>
                        <span className="colaboradores__email">{u.email}</span>
                        <span>{SETOR_DO_PAPEL[u.papel] || '—'}</span>
                        <span data-rotulo="Status"><span className={`cad-selo ${u.ativo !== false ? 'cad-sucesso' : ''}`}>{u.ativo !== false ? 'Ativo' : 'Inativo'}</span></span>
                        <span aria-hidden="true">{aberta === u.id ? '▾' : '▸'}</span>
                    </button>
                    {aberta === u.id && <Ficha u={u} situacao={situacao} ehAdmin={ehAdmin} eu={usuario.id} papeis={papeis} rotulosPapeis={rotulosPapeis}
                        recarregar={carregar} aoMudar={(v) => { sujo.current = v; }}
                        aoSair={(mensagem) => { sujo.current = false; setAberta(null); setNovo({ mensagem }); carregar(); }} />}
                </li>)}</ul>
            </div></section>}
    </Workspace>;
}
