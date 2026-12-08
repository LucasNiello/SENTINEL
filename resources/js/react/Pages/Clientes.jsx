import { useCallback, useEffect, useRef, useState } from 'react';
import Workspace from '../Layouts/Workspace';
import Confirmacao from '../Components/Confirmacao';
import Aviso from '../Components/ui/Aviso';
import Botao from '../Components/ui/Botao';
import CaixaCarregando from '../Components/ui/CaixaCarregando';
import Campo from '../Components/ui/Campo';
import CamposFicha, { CAMPOS_PET, CAMPOS_TUTOR, alteracoes, comoTexto } from '../Components/FichaCadastro';
import { gravarCadastro } from '../Components/cadastroApi';
import { cancelarProposta, usarCancelarAoSair } from '../Components/usarCartao';

const ESPECIES = { cao: 'Cão', gato: 'Gato', ave: 'Ave', roedor: 'Roedor', reptil: 'Réptil', outro: 'Outro' };
const csrf = () => document.querySelector('meta[name="csrf-token"]')?.content ?? '';
const dataBr = (iso) => (iso ? iso.split('-').reverse().join('/') : null);
const peso = (g) => (g == null ? null : g >= 1000 ? `${(g / 1000).toLocaleString('pt-BR', { maximumFractionDigits: 2 })} kg` : `${g} g`);

async function pedir(url, opcoes = {}) {
    const resposta = await fetch(url, { credentials: 'same-origin', headers: { Accept: 'application/json', ...(opcoes.headers ?? {}) }, ...opcoes });
    if (resposta.status === 401 || resposta.status === 419) { window.location.assign('/login'); throw new Error('Sessão expirada.'); }
    const dados = await resposta.json().catch(() => null);
    if (!resposta.ok) throw new Error(dados?.mensagem || (resposta.status === 403 ? 'Você não tem permissão para esta operação.' : 'Não foi possível concluir. Tente novamente.'));
    return dados;
}

// Um pet, recolhido em uma linha; ao abrir, os campos já ficam editáveis (afiliados à ficha do cliente: um SALVAR só, no fim dela).
// Arquivar (com o motivo), Reativar e Excluir ficam na linha de baixo; Arquivar e Excluir pedem o segurar de 2 s numa confirmação.
function LinhaDoPet({ pet, aberto, alternar, foco, pode, ocupado, edicao, erros, aoMudar, pedindo, aoPedir, motivo, aoMotivo, aoExecutar }) {
    const id = `pet-${pet.id}`;
    const editavel = pode.atualizar_pet && !pet.arquivado;
    const detalhes = [['Raça', pet.raca], ['Sexo', pet.sexo === 'macho' ? 'Macho' : pet.sexo === 'femea' ? 'Fêmea' : null], ['Nascimento', dataBr(pet.data_nascimento)],
        ['Peso', peso(pet.peso_gramas)], ['Microchip', pet.microchip], ['Alertas', pet.alertas], ['Observações', pet.observacoes],
        ['Arquivado em', dataBr(pet.arquivado_em)]].filter(([, v]) => v);
    const confirmando = pedindo?.chave === id ? pedindo.tipo : null;
    const textoSegurar = { arquivar: 'Segure para arquivar', excluir: 'Segure para excluir' }[confirmando];
    const executar = () => (confirmando === 'arquivar' ? aoExecutar('arquivar_pet', pet.id, { observacoes: motivo }) : aoExecutar('excluir_pet', pet.id));
    return <li id={id} className={`pet-item${pet.arquivado ? ' pet-item--arquivado' : ''}${foco ? ' pet-item--foco' : ''}`}>
        <button type="button" className="pet-linha" aria-expanded={aberto} aria-controls={`${id}-corpo`} onClick={alternar}>
            <span className="pet-seta" aria-hidden="true">▸</span>
            <span className="pet-nome">{pet.nome}</span>
            <span className="pet-especie">{ESPECIES[pet.especie] ?? pet.especie}</span>
            {pet.arquivado && <span className="etiqueta-arquivado">Arquivado</span>}
        </button>
        {aberto && <div id={`${id}-corpo`} className="pet-corpo">
            {editavel
                ? <section className="ficha-bloco"><h3>Dados do pet</h3>
                    <CamposFicha campos={CAMPOS_PET} original={pet} edicao={edicao} erros={erros} aoMudar={aoMudar} bloqueado={ocupado} /></section>
                : <dl className="pet-dados">{detalhes.map(([r, v]) => <div key={r}><dt>{r}</dt><dd>{v}</dd></div>)}</dl>}
            {confirmando === 'arquivar' && <Campo id={`${id}-motivo`} rotulo="Motivo do arquivamento" obrigatorio>
                <textarea id={`${id}-motivo`} rows={2} maxLength={500} value={motivo} onChange={(e) => aoMotivo(e.target.value)} />
            </Campo>}
            <div className="ficha-acoes-fim ficha-acoes-fim--pontas">
                <a className="botao" href={`/pets/${pet.id}`}>Ficha do pet</a>
                {confirmando
                    ? <div className="ficha-acoes-fim ficha-acoes-fim--ou">
                        <Botao variante="perigo" segurar disabled={ocupado || (confirmando === 'arquivar' && motivo.trim() === '')} onClick={executar}>{textoSegurar}</Botao>
                        <span aria-hidden="true">ou</span>
                        <Botao variante="secundario" disabled={ocupado} onClick={() => aoPedir(null)}>Cancelar</Botao>
                    </div>
                    : <div className="ficha-acoes-fim">
                        {!pet.arquivado && pode.arquivar_pet && <Botao variante="secundario" disabled={ocupado} onClick={() => aoPedir({ chave: id, tipo: 'arquivar' })}>Arquivar</Botao>}
                        {pet.arquivado && pode.reativar_pet && <Botao variante="secundario" disabled={ocupado} onClick={() => aoExecutar('reativar_pet', pet.id)}>Reativar</Botao>}
                        {pode.excluir_pet && <Botao variante="perigo" disabled={ocupado} onClick={() => aoPedir({ chave: id, tipo: 'excluir' })}>Excluir</Botao>}
                    </div>}
            </div>
        </div>}
    </li>;
}

export default function Clientes({ clienteInicial = null, petInicial = null, pode = {} }) {
    const [busca, setBusca] = useState('');
    const [lista, setLista] = useState(null);
    const [erro, setErro] = useState('');
    const [clienteId, setClienteId] = useState(clienteInicial);
    const [cliente, setCliente] = useState(null);
    const [abertos, setAbertos] = useState(() => new Set(petInicial ? [petInicial] : []));
    const [foco, setFoco] = useState(petInicial);
    const [cartao, setCartao] = useState(null);
    const [aviso, setAviso] = useState('');
    const [mostrarArq, setMostrarArq] = useState(false);
    const [ocupado, setOcupado] = useState(false);
    const [abrindo, setAbrindo] = useState(false);
    const trava = useRef(null);
    // Fichas afiliadas (07/12): o que foi alterado no cliente e nos pets fica aqui, só os campos mudados; um SALVAR grava tudo.
    const [edicoes, setEdicoes] = useState({}); // { tutor: {campo: valor}, 'pet-12': {...} }
    const [errosFicha, setErrosFicha] = useState({}); // { tutor: {campo: frase}, 'pet-12': {...} }
    const [salvando, setSalvando] = useState(false);
    const [saida, setSaida] = useState(null); // { tipo: 'sucesso'|'erro', texto }
    const [pedindo, setPedindo] = useState(null); // confirmação de arquivar/excluir: { chave, tipo }
    const [motivo, setMotivo] = useState('');
    usarCancelarAoSair(cartao?.proposta, trava);
    const atual = useRef(clienteInicial);
    const montado = useRef(true);
    const rolar = useRef(petInicial);
    const topoDetalhe = useRef(null);
    useEffect(() => { montado.current = true; return () => { montado.current = false; }; }, []);

    const carregarLista = useCallback(async (texto, sinal) => {
        try {
            const dados = await pedir(`/clientes/dados?busca=${encodeURIComponent(texto)}`, { signal: sinal });
            if (montado.current) { setLista(dados.clientes); setErro(''); }
        } catch (e) { if (e.name !== 'AbortError' && montado.current) setErro(e.message); }
    }, []);
    // Digitar filtra com uma pequena espera; a primeira carga é na hora.
    useEffect(() => {
        const controller = new AbortController();
        const espera = setTimeout(() => carregarLista(busca, controller.signal), lista === null ? 0 : 300);
        return () => { clearTimeout(espera); controller.abort(); };
    }, [busca, carregarLista]);

    const carregarCliente = useCallback(async (id) => {
        try {
            const dados = await pedir(`/clientes/dados?cliente=${id}`);
            // Resposta velha (clicou noutro cliente depois) é descartada.
            if (montado.current && atual.current === id) { setCliente(dados.cliente); setErro(''); }
        } catch (e) { if (montado.current && atual.current === id) { setErro(e.message); setCliente(null); } }
    }, []);
    useEffect(() => { atual.current = clienteId; if (clienteId) carregarCliente(clienteId); else setCliente(null); }, [clienteId, carregarCliente]);

    // Buscar pelo pet: ao abrir o dono, a página rola até o pet e o realça por instantes.
    useEffect(() => {
        if (!cliente || !rolar.current) return undefined;
        const petAlvo = rolar.current;
        rolar.current = null;
        if (cliente.pets.some((p) => p.id === petAlvo && p.arquivado)) setMostrarArq(true);
        let fim;
        const quadro = requestAnimationFrame(() => {
            const alvo = document.getElementById(`pet-${petAlvo}`);
            if (!alvo) return;
            const reduzido = matchMedia('(prefers-reduced-motion: reduce)').matches;
            alvo.scrollIntoView({ block: 'center', behavior: reduzido ? 'auto' : 'smooth' });
            alvo.querySelector('button')?.focus({ preventScroll: true });
            fim = setTimeout(() => setFoco(null), 2500);
        });
        return () => { cancelAnimationFrame(quadro); clearTimeout(fim); };
    }, [cliente]);

    function abrirCliente(id, petId = null) {
        if (Object.keys(edicoes).length && !window.confirm('Há alterações não salvas neste cliente. Abrir outro mesmo assim?')) return;
        setEdicoes({}); setErrosFicha({}); setSaida(null); setPedindo(null); setMotivo('');
        rolar.current = petId;
        setFoco(petId);
        setAbertos(petId ? new Set([petId]) : new Set());
        setCartao(null);
        setAviso('');
        setErro('');
        setClienteId(id);
        history.replaceState(null, '', `/clientes?cliente=${id}${petId ? `&pet=${petId}` : ''}`);
        if (id === clienteId) carregarCliente(id);
        else setCliente(null);
        if (!petId) requestAnimationFrame(() => topoDetalhe.current?.focus());
    }

    async function abrirCartao(tool, { id, tutor_id } = {}) {
        if (ocupado || trava.current) return;
        if (cartao) cancelarProposta(cartao.proposta);
        const controller = new AbortController();
        trava.current = controller;
        setOcupado(true);
        setAbrindo(true);
        setCartao(null);
        setAviso('');
        try {
            const dados = await pedir('/agente/formulario', { method: 'POST', signal: controller.signal,
                headers: { 'Content-Type': 'application/json', 'X-CSRF-TOKEN': csrf() }, body: JSON.stringify({ tool, id, tutor_id }) });
            if (!montado.current) return;
            if (dados?.tipo !== 'confirmacao_pendente' || typeof dados.proposta !== 'string') throw new Error('Não foi possível abrir o formulário. Tente novamente.');
            setCartao(dados);
        } catch (e) { if (montado.current) setErro(e.name === 'AbortError' ? 'Demorou demais. Tente novamente.' : e.message); }
        finally { trava.current = null; if (montado.current) { setOcupado(false); setAbrindo(false); } }
    }

    // O card avisa o desfecho por esta função: depois de gravar (ou cancelar), a lista e o cadastro abertos são lidos de novo.
    const aoMensagem = (texto) => {
        setAviso(texto);
        carregarLista(busca);
        if (clienteId) carregarCliente(clienteId);
    };

    const pendentes = Object.keys(edicoes).length;
    const ocupadoFicha = ocupado || salvando;

    function mudar(chave, original, campos, nome, valor) {
        setErrosFicha((e) => (e[chave]?.[nome] ? { ...e, [chave]: { ...e[chave], [nome]: undefined } } : e));
        setEdicoes((anterior) => {
            const doItem = { ...(anterior[chave] ?? {}), [nome]: valor };
            if (comoTexto(valor) === comoTexto(original[nome])) delete doItem[nome];
            const novo = { ...anterior };
            if (Object.keys(doItem).length) novo[chave] = doItem; else delete novo[chave];
            return novo;
        });
    }

    // Um SALVAR para tudo: tutor primeiro, depois cada pet alterado, cada um pelo caminho do agente (permissão, tenant, validação e
    // auditoria do servidor). Se um passo falhar, o que já gravou fica gravado, a tela diz qual falhou e o resto continua pendente.
    async function salvarTudo(evento) {
        evento?.preventDefault();
        if (salvando || ocupado || !pendentes || pedindo || !cliente) return;
        setSalvando(true);
        setErrosFicha({});
        setSaida(null);
        const alvos = [
            ...(edicoes.tutor ? [{ chave: 'tutor', tool: 'atualizar_tutor', id: cliente.id, campos: CAMPOS_TUTOR, original: cliente, nome: 'os dados do cliente' }] : []),
            ...cliente.pets.filter((p) => edicoes[`pet-${p.id}`]).map((p) => ({ chave: `pet-${p.id}`, tool: 'atualizar_pet', id: p.id, campos: CAMPOS_PET, original: p, nome: `o pet ${p.nome}` })),
        ];
        const feitos = [];
        let falha = null;
        const restante = { ...edicoes };
        for (const alvo of alvos) {
            const r = await gravarCadastro(alvo.tool, alvo.id, alteracoes(alvo.campos, alvo.original, edicoes[alvo.chave]));
            if (!r.ok) { falha = { alvo, texto: r.mensagem, erros: r.erros }; break; }
            feitos.push(alvo.nome);
            delete restante[alvo.chave];
        }
        setEdicoes(restante);
        const lista = feitos.join(', ').replace(/, ([^,]*)$/, ' e $1');
        if (falha) {
            setErrosFicha({ [falha.alvo.chave]: falha.erros });
            if (falha.alvo.chave !== 'tutor') setAbertos((a) => new Set(a).add(Number(falha.alvo.chave.slice(4))));
            setSaida({ tipo: 'erro', texto: feitos.length ? `Salvei ${lista}, mas não consegui salvar ${falha.alvo.nome}: ${falha.texto}` : falha.texto });
        } else {
            setSaida({ tipo: 'sucesso', texto: 'Alterações salvas.' });
        }
        if (feitos.length) { carregarLista(busca); await carregarCliente(clienteId); }
        if (montado.current) setSalvando(false);
    }

    // Arquivar, reativar e excluir (pet ou cliente): a mesma gravação, sem campos; arquivar leva o motivo.
    async function acao(tool, id, valores = {}, sair = false) {
        if (salvando || ocupado) return;
        setSalvando(true);
        setSaida(null);
        const r = await gravarCadastro(tool, id, valores);
        if (!montado.current) return;
        setSalvando(false);
        setPedindo(null);
        setMotivo('');
        setSaida({ tipo: r.ok ? 'sucesso' : 'erro', texto: r.mensagem });
        if (!r.ok) return;
        carregarLista(busca);
        if (sair) { setClienteId(null); setCliente(null); setEdicoes({}); history.replaceState(null, '', '/clientes'); } else await carregarCliente(clienteId);
    }

    const ativos = cliente?.pets.filter((p) => !p.arquivado) ?? [];
    const arquivados = cliente?.pets.filter((p) => p.arquivado) ?? [];
    const alternar = (id) => setAbertos((atual) => { const novo = new Set(atual); if (novo.has(id)) novo.delete(id); else novo.add(id); return novo; });
    const pets = (itens) => <ul className="pet-pilha">{itens.map((p) => <LinhaDoPet key={p.id} pet={p} aberto={abertos.has(p.id)} alternar={() => alternar(p.id)}
        foco={foco === p.id} pode={pode} ocupado={ocupadoFicha} edicao={edicoes[`pet-${p.id}`]} erros={errosFicha[`pet-${p.id}`] ?? {}}
        aoMudar={(nome, valor) => mudar(`pet-${p.id}`, p, CAMPOS_PET, nome, valor)} pedindo={pedindo} aoPedir={(x) => { setPedindo(x); setMotivo(''); }}
        motivo={motivo} aoMotivo={setMotivo} aoExecutar={(tool, id, valores) => acao(tool, id, valores)} />)}</ul>;

    return <Workspace titulo="Clientes">
        <header className="page-header cad-cabecalho">
            <p className="eyebrow">Organização</p>
            <h1>Clientes</h1>
            <p className="intro">Busque pelo nome do tutor, do pet ou pelo microchip.</p>
            {pode.cadastrar_cliente_com_pets && <Botao variante="primario" className="cad-novo" disabled={ocupado} onClick={() => { setClienteId(null); history.replaceState(null, '', '/clientes'); abrirCartao('cadastrar_cliente_com_pets'); }}>Novo cliente</Botao>}
        </header>
        <div className={`clientes ${!clienteId && !cartao && !abrindo ? 'clientes-sem-selecao' : ''}`}>
            <section className="clientes-lista" aria-label="Lista de clientes">
                <div className="clientes-topo">
                    <label htmlFor="busca-cliente">Buscar por cliente ou por pet</label>
                </div>
                <input id="busca-cliente" type="search" className="clientes-busca" maxLength={60} value={busca} placeholder="Nome do cliente, do pet ou microchip" onChange={(e) => setBusca(e.target.value)} />
                <p className="cad-conta" role="status">{lista === null ? (erro ? '' : 'Carregando…') : lista.length === 0 ? 'Nenhum cliente encontrado.' : `${lista.length} ${lista.length === 1 ? 'cliente encontrado' : 'clientes encontrados'}${lista.length >= 30 ? ' (mostrando os 30 primeiros: refine a busca)' : ''}.`}</p>
                {!clienteId && !!lista?.length && <p className="campo-info">Selecione um tutor para ver o contato e os pets vinculados.</p>}
                <ul className="clientes-itens">
                    {(lista ?? []).map((c) => {
                        const achados = c.pets.filter((p) => p.achado);
                        return <li key={c.id}><button type="button" className="cliente-item" aria-current={c.id === clienteId ? 'true' : undefined}
                            onClick={() => abrirCliente(c.id, achados[0]?.id ?? null)}>
                            <strong>{c.nome}</strong>
                            {c.telefone && <span className="cliente-sub">{c.telefone}</span>}
                            <span className="cliente-sub">{c.pets.length === 0 ? 'Sem pets' : c.pets.map((p) => p.nome + (p.arquivado ? ' (arquivado)' : '')).join(', ')}</span>
                            {achados.length > 0 && <span className="cliente-achado">Pet encontrado: {achados.map((p) => p.nome).join(', ')}</span>}
                        </button></li>;
                    })}
                </ul>
            </section>
            <section className="clientes-detalhe" aria-label="Cadastro do cliente" ref={topoDetalhe} tabIndex={-1}>
                {erro && <Aviso tipo="erro" role="alert">{erro}</Aviso>}
                {aviso && <Aviso tipo="info" role="status">{aviso}</Aviso>}
                {saida && <Aviso tipo={saida.tipo === 'sucesso' ? 'sucesso' : 'erro'} role={saida.tipo === 'sucesso' ? 'status' : 'alert'}>{saida.texto}</Aviso>}
                {abrindo && <CaixaCarregando texto="Abrindo o formulário…" />}
                {cartao && <Confirmacao key={cartao.proposta} proposta={cartao} adicionar={aoMensagem} trava={trava} ocupado={ocupado} definirOcupado={setOcupado}
                    abrirFormulario={(tool, id) => abrirCartao(tool, { id })} />}
                {clienteId && !cliente && !cartao && !erro && <CaixaCarregando texto="Carregando cadastro…" />}
                {cliente && <article className="cliente-ficha">
                    <header className="cliente-cabeca">
                        <h2>{cliente.nome}</h2>
                    </header>
                    <a className="clientes-voltar-busca" href="#busca-cliente">Voltar à busca</a>
                    {pode.atualizar_tutor
                        ? <section className="ficha-bloco"><h3>Dados do cliente</h3>
                            <CamposFicha campos={CAMPOS_TUTOR} original={cliente} edicao={edicoes.tutor} erros={errosFicha.tutor ?? {}} bloqueado={ocupadoFicha}
                                aoMudar={(nome, valor) => mudar('tutor', cliente, CAMPOS_TUTOR, nome, valor)} /></section>
                        : <dl className="pet-dados">{[['Documento', cliente.documento], ['E-mail', cliente.email], ['Telefone', cliente.telefone], ['Endereço', cliente.endereco]]
                            .filter(([, v]) => v).map(([r, v]) => <div key={r}><dt>{r}</dt><dd>{v}</dd></div>)}</dl>}
                    <h3>Pets ({ativos.length})</h3>
                    {ativos.length === 0 ? <p className="campo-info">Este cliente não tem pets ativos.</p> : pets(ativos)}
                    {arquivados.length > 0 && <details className="pets-arquivados" open={mostrarArq} onToggle={(e) => setMostrarArq(e.currentTarget.open)}>
                        <summary>Arquivados ({arquivados.length})</summary>
                        {pets(arquivados)}
                    </details>}
                    {pedindo?.chave === 'tutor' && pedindo.tipo === 'excluir' && <p className="campo-info">O cliente e o cadastro dele vão para a lixeira (90 dias). Quem tem histórico não é excluído.</p>}
                    <div className="ficha-acoes-fim ficha-acoes-fim--pontas">
                        {(pode.atualizar_tutor || pode.atualizar_pet)
                            ? <Botao type="button" variante="primario" className={pendentes && !ocupadoFicha && !pedindo ? 'botao--pendente' : ''}
                                disabled={ocupadoFicha || !pendentes || !!pedindo} onClick={salvarTudo}>SALVAR</Botao>
                            : <span />}
                        {pedindo?.chave === 'tutor' && pedindo.tipo === 'excluir'
                            ? <div className="ficha-acoes-fim ficha-acoes-fim--ou">
                                <Botao variante="perigo" segurar disabled={ocupadoFicha} onClick={() => acao('excluir_tutor', cliente.id, {}, true)}>Segure para excluir</Botao>
                                <span aria-hidden="true">ou</span>
                                <Botao variante="secundario" disabled={ocupadoFicha} onClick={() => setPedindo(null)}>Cancelar</Botao>
                            </div>
                            : <div className="ficha-acoes-fim">
                                <a className="botao" href={`/tutores/${cliente.id}`}>Ficha do tutor</a>
                                {pode.criar_pet && <Botao variante="secundario" disabled={ocupadoFicha} onClick={() => abrirCartao('criar_pet', { tutor_id: cliente.id })}>Adicionar pet</Botao>}
                                {pode.excluir_tutor && <Botao variante="perigo" disabled={ocupadoFicha} onClick={() => { setPedindo({ chave: 'tutor', tipo: 'excluir' }); setMotivo(''); }}>Excluir</Botao>}
                            </div>}
                    </div>
                </article>}
            </section>
        </div>
    </Workspace>;
}
