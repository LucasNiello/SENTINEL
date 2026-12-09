import { router } from '@inertiajs/react';
import { useEffect, useRef, useState } from 'react';
import Workspace from '../Layouts/Workspace';
import Confirmacao from '../Components/Confirmacao';
import AcoesCadastro, { IconeCadastro } from '../Components/AcoesCadastro';
import Aviso from '../Components/ui/Aviso';
import Botao from '../Components/ui/Botao';
import CaixaCarregando from '../Components/ui/CaixaCarregando';
import usarCartao from '../Components/usarCartao';
import { gravarCadastro } from '../Components/cadastroApi';

const SETORES = { clinica: 'Clínica', petshop: 'Banho e tosa' };
const SELOS = {
    agendado: ['Agendado', ''], confirmado: ['Confirmado', 'agenda-confirmado'],
    realizado: ['Realizado', 'cad-sucesso'], cancelado: ['Cancelado', 'aud-erro'], faltou: ['Faltou', 'cad-atencao'],
};
// Situação logo depois do horário: no computador ela ficava escondida atrás da rolagem da tabela.
const CAMPOS = [['id', 'ID'], ['hora', 'Horário'], ['status', 'Situação'], ['pet', 'Pet'], ['tutor', 'Tutor'], ['servico', 'Serviço'], ['profissional', 'Profissional'], ['setor', 'Setor']];
const ALTERAR = { tool: 'alterar_status_agendamento', rotulo: 'Alterar situação', icone: 'editar' };

function valor(linha, campo) {
    const v = linha[campo];
    if (campo === 'status') {
        const [texto, classe] = SELOS[v] ?? [v || '—', ''];
        return <span className={`cad-selo ${classe}`}>{texto}</span>;
    }
    return (campo === 'setor' ? SETORES[v] ?? v : v) || '—';
}

function AcoesHorario({ linha, podeMudarStatus, ocupado, abrir, cancelamento, cancelar, soltouCedo }) {
    const { atender, id, pet, hora } = linha;
    const mudar = podeMudarStatus && ['agendado', 'confirmado'].includes(linha.status);
    const nome = `${pet || 'pet'}, ${hora}`;
    const revisar = () => abrir(ALTERAR.tool, { id });
    // Cirurgia e internação pedem CRMV e senha: o cancelamento delas continua no card de "Alterar situação".
    const direto = mudar && cancelamento && !cancelamento.crmv && <Botao variante="perigo" segurar disabled={ocupado} bloqueado={cancelamento.impedimento}
        aria-label={`Segure para cancelar ${nome}`} aoSoltarCedo={soltouCedo} onClick={() => cancelar(id)}>Segure para cancelar</Botao>;
    if (!atender) return mudar
        ? <div className="agenda-acoes"><Botao aria-label={`Alterar situação de ${nome}`} disabled={ocupado} onClick={revisar}>Alterar situação</Botao>{direto}</div>
        : '—';
    const ficha = atender.prontuario_id;
    return <div className="agenda-acoes">
        <a className="botao" aria-label={`${ficha ? 'Abrir prontuário de' : 'Atender'} ${nome}`}
            href={ficha ? `/prontuarios/${ficha}` : `/prontuarios/novo?pet=${atender.pet_id}&agendamento=${id}`}>{ficha ? 'Prontuário' : 'Atender'}</a>
        {mudar && <AcoesCadastro nome={nome} extras={[ALTERAR]} ocupado={ocupado} abrir={revisar} />}
        {direto}
    </div>;
}

export default function Agenda({ podeEmergencia = false, erro, dias, visao, dia, setor, soUmSetor, anterior, proximo, hoje, total, noTeto, podeMudarStatus, podeAgendar, temAtender = false, escopo = 'geral', podeMinha = false, profissionais = [], profissional = null, busca = '', cancelamentos = {} }) {
    const { cartao, setCartao, abrindo, ocupado, setOcupado, erro: erroCartao, trava, abrir } = usarCartao();
    const [aviso, setAviso] = useState('');
    const [consultando, setConsultando] = useState(false);
    const [filtrosAbertos, setFiltrosAbertos] = useState(() => matchMedia('(min-width: 600px)').matches);
    useEffect(() => {
        const tela = matchMedia('(min-width: 600px)');
        const adaptar = () => setFiltrosAbertos(tela.matches);
        const voltar = () => setConsultando(false);
        tela.addEventListener('change', adaptar);
        window.addEventListener('pageshow', voltar);
        return () => { tela.removeEventListener('change', adaptar); window.removeEventListener('pageshow', voltar); };
    }, []);
    const semana = visao === 'semana';
    const aoMensagem = texto => { setAviso(texto); router.reload(); };
    const minha = escopo === 'minha';
    const nomeProfissional = profissionais.find(p => p.id === profissional)?.nome;
    const link = data => '/agenda?' + new URLSearchParams({ visao, dia: data, ...(podeMinha && { escopo }), ...(!minha && setor && { setor }), ...(profissional && { profissional }) });
    const aba = alvo => '/agenda?' + new URLSearchParams({ escopo: alvo, visao, dia });
    // Filtro automático: o que está nos campos. A aba de origem é guardada para o "Limpar busca" voltar a ela.
    const [campos, setCampos] = useState(() => ({ visao, dia, setor: setor ?? '', profissional: String(profissional ?? ''), busca }));
    const [escopoBase] = useState(() => new URLSearchParams(location.search).get('escopo') ?? escopo);
    const [atualizando, setAtualizando] = useState(false);
    const espera = useRef(null);
    const campoBusca = useRef(null);
    useEffect(() => () => clearTimeout(espera.current), []);
    const consultar = valores => {
        clearTimeout(espera.current);
        const dados = { ...valores, busca: valores.busca.trim(), ...(podeMinha && { escopo: escopoBase }) };
        // Na própria agenda não há setor nem profissional; na busca (que olha toda a agenda) a escolha vale.
        if (podeMinha && escopoBase === 'minha' && !dados.busca) { dados.setor = ''; dados.profissional = ''; }
        router.get('/agenda', Object.fromEntries(Object.entries(dados).filter(([, v]) => v)), {
            preserveState: true, preserveScroll: true, replace: true,
            onStart: () => setAtualizando(true), onFinish: () => setAtualizando(false),
        });
    };
    // Lista aplica na hora; texto e data esperam a digitação terminar.
    const mudar = (nome, esperar = 0) => e => {
        const novos = { ...campos, [nome]: e.target.value };
        setCampos(novos);
        clearTimeout(espera.current);
        // Data pela metade (ano ainda sendo digitado) não consulta.
        if (nome === 'dia' && !/^20\d\d-\d\d-\d\d$/.test(novos.dia)) return;
        if (esperar) espera.current = setTimeout(() => consultar(novos), esperar);
        else consultar(novos);
    };
    const limparBusca = () => {
        const novos = { ...campos, busca: '' };
        setCampos(novos);
        consultar(novos);
        // No celular os filtros podem estar fechados: abre antes de focar o campo.
        setFiltrosAbertos(true);
        setTimeout(() => campoBusca.current?.focus());
    };
    const porId = /^#?\d{1,18}$/.test(busca);
    // Na busca por nome, setor e profissional continuam estreitando: a tela diz quais.
    const recorte = porId ? '' : [SETORES[setor], nomeProfissional].filter(Boolean).join(' · ');
    const temAcoes = podeMudarStatus || temAtender;
    const [recusa, setRecusa] = useState('');
    async function cancelar(id) {
        setOcupado(true);
        setRecusa('');
        setAviso('');
        const feito = await gravarCadastro('alterar_status_agendamento', id, { novo_status: 'cancelado' }, cancelamentos[id]?.versao);
        setOcupado(false);
        if (feito.ok) aoMensagem(feito.mensagem); else setRecusa(feito.mensagem);
    }
    const acoes = linha => <AcoesHorario {...{ linha, podeMudarStatus, ocupado, abrir, cancelar }} cancelamento={cancelamentos[linha.id]}
        soltouCedo={() => setAviso('Nada foi gravado. Segure até o fim para cancelar.')} />;
    const periodo = semana && dias.length > 1 ? `${dias[0].rotulo} – ${dias.at(-1).rotulo}` : dias[0]?.rotulo;

    return <Workspace titulo="Agenda">
        <header className="page-header cad-cabecalho">
            <p className="eyebrow">{soUmSetor ? 'Banho e tosa' : 'Clínica e banho e tosa'}</p>
            <h1>Agenda</h1>
            <p className="intro">Consulte os horários e acompanhe os atendimentos por dia ou semana.</p>
            {podeAgendar && <Botao variante="primario" className="cad-novo" disabled={ocupado} onClick={() => abrir('agendar_atendimento')}><IconeCadastro tipo="novo" />Agendar atendimento</Botao>}
            {podeEmergencia && <a className="botao agenda-emergencia" href="/emergencia">Atendimento de emergência</a>}
        </header>

        {podeMinha && <nav className="agenda-abas" aria-label="Qual agenda">
            {[['minha', 'Minha agenda'], ['geral', 'Toda a agenda']].map(([chave, nome]) =>
                <a key={chave} className="botao" href={aba(chave)} aria-current={escopo === chave ? 'page' : undefined} onClick={e => {
                    if (!e.ctrlKey && !e.metaKey && !e.shiftKey && !e.altKey) setConsultando(true);
                }}>{nome}</a>)}
        </nav>}

        <details className="agenda-filtros" open={filtrosAbertos} onToggle={e => setFiltrosAbertos(e.currentTarget.open)}>
            <summary>Filtros <span>{busca ? `Busca: ${busca}${recorte && ` · ${recorte}`}` : <>{semana ? 'Semana' : 'Dia'}{!minha && ` · ${SETORES[setor] || 'Todos os setores'}`}{nomeProfissional && ` · ${nomeProfissional}`}</>}</span></summary>
            <form aria-label="Filtros da agenda" onSubmit={e => { e.preventDefault(); consultar(campos); }}>
                <div className="campo"><label htmlFor="busca">Pet, tutor ou ID</label><input ref={campoBusca} type="search" id="busca" maxLength={100} autoComplete="off" placeholder="Ex.: Luna ou 87" value={campos.busca} onChange={mudar('busca', 500)} /></div>
                <div className="campo"><label htmlFor="visao">Período</label><select id="visao" value={campos.visao} onChange={mudar('visao')}><option value="dia">Dia</option><option value="semana">Semana</option></select></div>
                {!minha && <div className="campo"><label htmlFor="setor">Setor</label><select id="setor" value={soUmSetor ? setor : campos.setor} onChange={mudar('setor')} disabled={soUmSetor}>
                    {!soUmSetor && <option value="">Todos os setores</option>}
                    {Object.entries(SETORES).filter(([k]) => !soUmSetor || setor === k).map(([k, nome]) => <option key={k} value={k}>{nome}</option>)}
                </select></div>}
                {!minha && <div className="campo"><label htmlFor="profissional">Profissional</label><select id="profissional" value={campos.profissional} onChange={mudar('profissional')}>
                    <option value="">Todos os profissionais</option>
                    {profissionais.map(p => <option key={p.id} value={p.id}>{p.nome}</option>)}
                </select></div>}
                <div className="campo"><label htmlFor="dia">Data</label><input type="date" id="dia" value={campos.dia} onChange={mudar('dia', 600)} /></div>
            </form>
        </details>

        <div className="agenda-periodo cad-resumo">
            <div><h2>{busca ? 'Resultado da busca' : minha ? (semana ? 'Minha semana' : 'Meu dia') : (semana ? 'Agenda da semana' : 'Agenda do dia')}</h2>
                <span className="cad-conta" role="status">{atualizando ? 'Consultando…' : <>{busca ? (porId ? 'Pelo ID: os outros filtros não contam' : 'Em todas as datas') : periodo}{!erro && !consultando && ` · ${total} ${total === 1 ? 'agendamento' : 'agendamentos'}`}</>}</span></div>
            {busca ? <Botao onClick={limparBusca}>Limpar busca</Botao> : <nav aria-label="Navegação por data" onClick={e => {
                if (e.target.closest('a') && !e.ctrlKey && !e.metaKey && !e.shiftKey && !e.altKey) setConsultando(true);
            }}>
                <a className="botao" href={link(anterior)} aria-label={semana ? 'Semana anterior' : 'Dia anterior'}>←</a>
                <a className="botao" href={link(hoje)}>Hoje</a>
                <a className="botao" href={link(proximo)} aria-label={semana ? 'Próxima semana' : 'Próximo dia'}>→</a>
            </nav>}
        </div>

        {consultando && <CaixaCarregando texto="Consultando a agenda…" />}
        {!consultando && erro && <Aviso tipo="erro" role="alert">{erro}</Aviso>}
        {erroCartao && <Aviso tipo="erro" role="alert">{erroCartao}</Aviso>}
        {recusa && <Aviso tipo="erro" role="alert">{recusa}</Aviso>}
        {aviso && <Aviso tipo="info" role="status">{aviso}</Aviso>}
        {abrindo && <CaixaCarregando texto="Abrindo o formulário…" />}
        {cartao && <Confirmacao key={cartao.proposta} proposta={cartao} adicionar={aoMensagem} trava={trava} ocupado={ocupado} definirOcupado={setOcupado}
            abrirFormulario={(tool, id) => abrir(tool, { id })} />}

        {!consultando && !erro && <>
            {noTeto && <Aviso tipo="atencao">{busca ? 'A busca mostra só os 200 horários mais recentes. Digite mais do nome para refinar.' : 'A agenda mostra só os 200 primeiros horários do período. Os últimos dias podem estar incompletos: veja um dia de cada vez ou filtre por setor.'}</Aviso>}
            {!total ? <div className="cad-vazio" role="status">{busca ? (porId ? `Não encontrei o agendamento ${busca.replace('#', '')} na agenda que você pode ver.` : `Nenhum agendamento de pet ou tutor com “${busca}”${recorte && ` em ${recorte}`}.`) : <>{minha ? 'Você não tem agendamento' : 'Nenhum agendamento'} {semana ? 'nesta semana' : 'neste dia'}{!minha && ` para ${nomeProfissional || SETORES[setor] || 'os setores consultados'}`}.</>}</div>
                : dias.map((bloco, i) => <section key={bloco.rotulo} className="dia-agenda" aria-labelledby={`dia-${i}`}>
                    <h3 id={`dia-${i}`}>{bloco.semana} <span className="cad-conta">{bloco.rotulo}</span></h3>
                    {!bloco.linhas.length ? <p className="vazio">Nenhum agendamento neste dia.</p>
                        : setor === 'petshop' ? <ol className="agenda-petshop" aria-label="Atendimentos de banho e tosa">
                            {bloco.linhas.map(l => <li key={l.id}><h4>{valor(l, 'hora')} · {valor(l, 'servico')}</h4>
                                <dl className="ficha">{[['id', 'ID'], ['pet', 'Pet'], ['tutor', 'Tutor'], ['profissional', 'Profissional'], ['status', 'Situação']].map(([k, rotulo]) =>
                                    <div className="agenda-dado" key={k}><dt>{rotulo}</dt><dd>{valor(l, k)}</dd></div>)}</dl>
                                {temAcoes && acoes(l)}</li>)}
                        </ol> : <div className="tabela-rolagem tabela-empilha cad-tabela agenda-mobile" tabIndex={0} role="region" aria-labelledby={`dia-${i}`}>
                            <table role="table" aria-labelledby={`dia-${i}`}><thead><tr>
                                {CAMPOS.map(([k, rotulo]) => <th key={k} scope="col">{rotulo}</th>)}
                                {temAcoes && <th scope="col" className="cad-col-acoes">Ações</th>}
                            </tr></thead><tbody>{bloco.linhas.map(l => <tr key={l.id}>
                                {CAMPOS.map(([k, rotulo]) => <td key={k} data-rotulo={rotulo}><div>{valor(l, k)}</div></td>)}
                                {temAcoes && <td data-rotulo="Ação" className="cad-col-acoes">{acoes(l)}</td>}
                            </tr>)}</tbody></table>
                        </div>}
                </section>)}
        </>}
    </Workspace>;
}
