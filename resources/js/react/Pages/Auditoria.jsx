import { useEffect, useRef, useState } from 'react';
import { Controle, IconeCadastro } from '../Components/AcoesCadastro';
import Workspace from '../Layouts/Workspace';
import Aviso from '../Components/ui/Aviso';
import Botao from '../Components/ui/Botao';
import CaixaCarregando from '../Components/ui/CaixaCarregando';

// Os dados vêm do /auditoria/registros (só admin, só o tenant do usuário, mascarados no servidor). Nada do registro vira HTML:
// o React escapa tudo que é texto.
const RESULTADOS = { sucesso: 'Sucesso', erro: 'Erro', recusado: 'Recusado', negado: 'Negado', cancelado: 'Cancelado', expirado: 'Expirado', revisao_com_erro: 'Revisão com erro' };
const ORIGENS = { agente: 'Agente', formulario: 'Formulário', manual: 'Manual' };
const ENTIDADES = { Lancamento: 'Lançamento', Cliente: 'Cliente', Fornecedor: 'Fornecedor', Funcionario: 'Funcionário', NotaFiscal: 'Nota fiscal', CategoriaLancamento: 'Categoria', AuditLog: 'Auditoria', Lixeira: 'Lixeira' };
const legivel = (t) => (t ? String(t).charAt(0).toUpperCase() + String(t).slice(1).replaceAll('_', ' ') : '');
const OPERACOES = { consultar_auditoria: 'Consultar auditoria', registrar_venda: 'Registrar venda',
    receber_cobranca: 'Receber cobrança', cobrar_atendimento: 'Cobrar atendimento', criar_cliente: 'Cadastrar cliente' };
const rotulo = (mapa, chave) => Object.hasOwn(mapa, chave) ? mapa[chave] : legivel(chave) || '—';
const registro = r => [r.entidade_tipo && rotulo(ENTIDADES, r.entidade_tipo), r.entidade_id != null && '#' + r.entidade_id].filter(Boolean).join(' ') || '—';
const dataHora = data => data?.replace(/^(\d{4})-(\d{2})-(\d{2}) (\d{2}:\d{2}:\d{2})$/, '$3/$2/$1 $4') || '—';
const COLUNAS = ['Data e hora', 'Usuário', 'Papel', 'Operação', 'Registro', 'Resultado', 'Origem', 'Detalhes'];

function Resultado({ valor }) {
    const tons = { sucesso: 'cad-sucesso', negado: 'aud-erro', erro: 'aud-erro', recusado: 'cad-atencao', revisao_com_erro: 'cad-atencao' };
    return <span className={'cad-selo ' + (Object.hasOwn(tons, valor) ? tons[valor] : '')}>{rotulo(RESULTADOS, valor)}</span>;
}
const FILTRO_VAZIO = { de: '', ate: '', usuario: '', tool: '', resultado: '', grupo: '' };

async function buscarJson(url) {
    const resp = await fetch(url, { credentials: 'same-origin', headers: { Accept: 'application/json' } }).catch(() => null);
    if (!resp) throw new Error('Falha ao contatar o servidor.');
    if (resp.status === 401 || resp.status === 419) { window.location.assign('/login'); return null; }
    const dados = await resp.json().catch(() => ({}));
    if (!resp.ok) throw new Error(dados.mensagem || 'Não consegui consultar a auditoria agora. Tente de novo.');
    return dados;
}

// Proposto (o que a IA ou o formulário pediu) × confirmado (o que foi executado) × anterior (o "antes").
function Valores({ titulo, valores }) {
    const vazio = valores === null || valores === undefined || (typeof valores === 'object' && !Object.keys(valores).length);
    return <div>
        <h3>{titulo}</h3>
        {vazio ? <p>Nada registrado.</p>
            : typeof valores !== 'object' ? <p>{String(valores)}</p>
                : <div className="tabela-rolagem"><table><tbody>{Object.entries(valores).map(([campo, valor]) => <tr key={campo}>
                    <th scope="row">{legivel(campo)}</th><td>{valor == null ? '—' : typeof valor === 'object' ? JSON.stringify(valor) : String(valor)}</td>
                </tr>)}</tbody></table></div>}
    </div>;
}

export default function Auditoria({ usuarios, resultados, tools }) {
    const [filtros, setFiltros] = useState(FILTRO_VAZIO);
    const [dados, setDados] = useState(null);
    const [erro, setErro] = useState('');
    const [carregando, setCarregando] = useState(false);
    const [detalhe, setDetalhe] = useState(null);
    const [abrindo, setAbrindo] = useState(null);
    const quadro = useRef(null);
    const ultimo = useRef(0);
    const [aplicados, setAplicados] = useState('');
    const sequenciaDetalhe = useRef(0);
    const origem = useRef(null);
    const parametros = new URLSearchParams(Object.entries(filtros).filter(([, v]) => v)).toString();

    async function carregar(pagina, criterios = aplicados) {
        const numero = ++ultimo.current;
        sequenciaDetalhe.current++;
        setAbrindo(null);
        setDetalhe(null);
        const p = new URLSearchParams(criterios);
        p.set('pagina', pagina);
        setCarregando(true);
        setErro('');
        try {
            const r = await buscarJson(`/auditoria/registros?${p}`);
            if (r && numero === ultimo.current) { setDados(r); setAplicados(criterios); }
        } catch (e) { if (numero === ultimo.current) { setDados(null); setErro(e.message); } }
        finally { if (numero === ultimo.current) setCarregando(false); }
    }
    useEffect(() => { carregar(1); }, []);

    async function abrir(id, botao) {
        const seq = ++sequenciaDetalhe.current; origem.current = botao;
        setAbrindo(id);
        try {
            const r = await buscarJson(`/auditoria/registros/${encodeURIComponent(id)}`);
            if (r && seq === sequenciaDetalhe.current) { setDetalhe({ r }); setTimeout(() => quadro.current?.focus(), 0); }
        } catch (e) { if (seq === sequenciaDetalhe.current) setDetalhe({ erro: e.message }); }
        finally { if (seq === sequenciaDetalhe.current) setAbrindo(null); }
    }

    const campo = (nome) => ({ id: `filtro-${nome}`, name: nome, value: filtros[nome], onChange: (e) => setFiltros({ ...filtros, [nome]: e.target.value }) });
    const r = detalhe?.r;

    return <Workspace titulo="Auditoria">
        <header className="page-header cad-cabecalho">
            <p className="eyebrow">Rastreabilidade</p>
            <h1>Auditoria</h1>
            <p className="intro">Veja quem pediu, o que foi executado e o resultado. Dados pessoais aparecem mascarados.</p>
        </header>

        <form className="painel cad-filtros aud-filtros" aria-label="Filtros da auditoria" aria-busy={carregando} onSubmit={(e) => { e.preventDefault(); carregar(1, parametros); }}>
            <div className="campo"><label htmlFor="filtro-de">Data inicial</label><input type="date" {...campo('de')} /></div>
            <div className="campo"><label htmlFor="filtro-ate">Data final</label><input type="date" {...campo('ate')} /></div>
            <div className="campo"><label htmlFor="filtro-usuario">Usuário</label>
                <select {...campo('usuario')}><option value="">Todos</option>{usuarios.map((u) => <option key={u.id} value={u.id}>{u.nome}</option>)}</select></div>
            <div className="campo"><label htmlFor="filtro-tool">Operação</label>
                <select {...campo('tool')}><option value="">Todas</option>{tools.map((t) => <option key={t} value={t}>{rotulo(OPERACOES, t)}</option>)}</select></div>
            <div className="campo"><label htmlFor="filtro-resultado">Resultado</label>
                <select {...campo('resultado')}><option value="">Todos</option>{resultados.map((x) => <option key={x} value={x}>{rotulo(RESULTADOS, x)}</option>)}</select></div>
            <div className="campo"><label htmlFor="filtro-grupo">Mostrar</label>
                <select {...campo('grupo')}><option value="">Tudo</option><option value="desfechos">Só desfechos</option><option value="revisoes">Só revisões com erro</option></select></div>
            <div className="painel__acoes">
                <Botao type="submit" disabled={carregando}>Buscar</Botao>
            </div>
        </form>

        {carregando && <CaixaCarregando texto="Consultando…" />}
        {erro && <Aviso tipo="erro" role="alert">{erro}</Aviso>}

        <section className="cad-resultados" aria-labelledby="aud-historico">
            <header className="cad-resumo"><div><h2 id="aud-historico">Histórico de operações</h2>
                {dados?.total != null && <span className="cad-conta" role="status">{dados.total} {dados.total === 1 ? 'registro encontrado' : 'registros encontrados'}</span>}
            </div><div className="cad-exportar"><Botao variante="secundario" disabled={carregando}
                onClick={() => window.location.assign('/auditoria/exportar?' + aplicados)}><IconeCadastro tipo="exportar" />Exportar CSV</Botao>
                {dados && parametros !== aplicados && <small>O CSV corresponde à última busca realizada.</small>}</div></header>
            {dados && (dados.registros.length === 0 ? <p className="cad-vazio">{aplicados ? 'Nenhuma operação corresponde aos filtros aplicados.' : 'Nenhuma operação registrada.'}</p>
                : <div className="tabela-rolagem tabela-empilha cad-tabela aud-tabela" tabIndex={0} role="region" aria-labelledby="aud-historico">
                    <table role="table"><caption className="sr-only">Histórico de operações</caption>
                        <thead role="rowgroup"><tr role="row">{COLUNAS.map(t => <th role="columnheader" key={t} scope="col">{t}</th>)}</tr></thead>
                        <tbody role="rowgroup">{dados.registros.map(x => <tr role="row" key={x.id}>
                            {[dataHora(x.data), x.usuario || '—', legivel(x.papel) || '—', rotulo(OPERACOES, x.tool), registro(x),
                                <Resultado valor={x.resultado} />, rotulo(ORIGENS, x.origem)].map((valor, i) =>
                                <td role="cell" key={COLUNAS[i]} data-rotulo={COLUNAS[i]}><div>{valor}</div></td>)}
                            <td role="cell" data-rotulo="Ação" className="cad-col-acoes"><div className="cad-acoes">
                                <Controle tipo="ficha" nome={'Ver detalhes do registro ' + x.id} disabled={abrindo === x.id}
                                    onClick={e => abrir(x.id, e.currentTarget)} />
                            </div></td>
                        </tr>)}</tbody></table>
                </div>)}
        </section>
        {dados && dados.paginas > 1 && <div className="paginacao">
            <Botao variante="secundario" disabled={dados.pagina <= 1 || carregando} onClick={() => carregar(dados.pagina - 1)}>Anterior</Botao>
            <span>Página {dados.pagina} de {dados.paginas}</span>
            <Botao variante="secundario" disabled={dados.pagina >= dados.paginas || carregando} onClick={() => carregar(dados.pagina + 1)}>Próxima</Botao>
        </div>}
        {detalhe && <section ref={quadro} className="detalhe aud-detalhe" tabIndex={-1} aria-labelledby="detalhe-titulo">
            <header><h2 id="detalhe-titulo">{r ? 'Registro #' + r.id : 'Detalhes do registro'}</h2>
                <Botao onClick={() => { setDetalhe(null); origem.current?.focus(); }}>Fechar detalhes</Botao></header>
            {detalhe.erro ? <Aviso tipo="erro" role="alert">{detalhe.erro}</Aviso> : <>
                <dl>{[['Operação', rotulo(OPERACOES, r.tool)], ['Identificador da operação', r.tool], ['Registro', registro(r)],
                    ['Data e hora', dataHora(r.data)], ['Resultado', <Resultado valor={r.resultado} />], ['Origem', rotulo(ORIGENS, r.origem)],
                    ['Responsável', r.usuario], ['Papel', legivel(r.papel)], ['Autorizado por', r.autorizado_por],
                    ['Tempo da IA', r.tempo_ia_ms != null ? r.tempo_ia_ms + ' ms' : null], ['Mensagem', r.mensagem]]
                    .map(([label, valor]) => <div key={label}><dt>{label}</dt><dd>{valor || '—'}</dd></div>)}</dl>
                <div className="aud-valores"><Valores titulo="Proposto" valores={r.proposto} />
                    <Valores titulo="Confirmado" valores={r.confirmado} /><Valores titulo="Anterior" valores={r.anterior} /></div>
            </>}
        </section>}
    </Workspace>;
}
