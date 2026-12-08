import { router } from '@inertiajs/react';
import { useEffect, useRef, useState } from 'react';
import Workspace from '../Layouts/Workspace';
import VoltarFicha from '../Components/VoltarFicha';
import Aviso from '../Components/ui/Aviso';
import Botao from '../Components/ui/Botao';
import Combobox from '../Components/ui/Combobox';
import { csrf, pedir } from '../Components/usarCartao';

const TIPOS = { consulta: 'Consulta', retorno: 'Retorno', vacinacao: 'Vacinação', exame: 'Exame', cirurgia: 'Cirurgia', internacao: 'Internação', emergencia: 'Emergência' };
const CAMPOS = [['anamnese', 'Anamnese', 'Queixa do tutor e histórico do animal.'], ['exame_fisico', 'Exame físico', 'Achados do exame.'],
    ['diagnostico', 'Diagnóstico', 'Diagnóstico ou suspeita.'], ['conduta', 'Conduta', 'Tratamento, prescrição e orientações.']];
const v = (x) => (x ? x : '—');

const enviar = (url, corpo) => pedir(url, { method: 'POST', headers: { 'Content-Type': 'application/json', 'X-CSRF-TOKEN': csrf() }, body: JSON.stringify(corpo) });

// CRMV e senha: só nos inputs (refs). Nunca em estado, props, URL ou armazenamento. A senha é limpa logo no envio; o CRMV não é segredo (aparece no avatar).
function Conferencia({ rotulo, textoSegurar, ocupado, erro, aoConfirmar, aoCancelar, children }) {
    const crmv = useRef(null);
    const senha = useRef(null);
    const bloco = useRef(null);
    // O bloco nasce no fim da página: leva a tela até ele e põe o foco no primeiro campo.
    useEffect(() => {
        const suave = !window.matchMedia('(prefers-reduced-motion: reduce)').matches;
        crmv.current?.focus({ preventScroll: true });
        bloco.current?.scrollIntoView({ behavior: suave ? 'smooth' : 'auto', block: 'center' });
    }, []);
    const confirmar = async () => {
        const dados = { crmv: crmv.current?.value ?? '', senha: senha.current?.value ?? '' };
        if (senha.current) senha.current.value = '';
        await aoConfirmar(dados);
    };
    return <div ref={bloco} className="prontuario-conferencia" role="group" aria-label={rotulo}>
        {children}
        <div className="campo"><label htmlFor="conf-crmv">Seu CRMV</label><input id="conf-crmv" ref={crmv} type="text" autoComplete="off" maxLength={40} /></div>
        <div className="campo"><label htmlFor="conf-senha">Sua senha de login</label><input id="conf-senha" ref={senha} type="password" autoComplete="current-password" maxLength={255} /></div>
        {/* A recusa aparece aqui, junto do botão: no topo da página ela ficava fora da vista. */}
        {erro && <Aviso tipo="erro" role="alert">{erro}</Aviso>}
        <p className="campo-info" role="status">{ocupado ? 'Conferindo…' : 'Segure o botão por 2 segundos. Se soltar antes, nada é feito.'}</p>
        <div className="painel__acoes">
            <Botao variante="primario" segurar disabled={ocupado} onClick={confirmar}>{textoSegurar}</Botao>
            <Botao variante="fantasma" disabled={ocupado} onClick={aoCancelar}>Voltar</Botao>
        </div>
    </div>;
}

export default function Prontuario({ prontuario, pet, agendamento, tipos, permissoes, catalogo = [], encaixes = [] }) {
    const novo = prontuario === null;
    const editavel = permissoes.editar;
    const [form, setForm] = useState(() => ({
        tipo: prontuario?.tipo ?? 'consulta', anamnese: prontuario?.anamnese ?? '', exame_fisico: prontuario?.exame_fisico ?? '',
        diagnostico: prontuario?.diagnostico ?? '', conduta: prontuario?.conduta ?? '', entrada_em: prontuario?.entrada_em ?? '', alta_em: prontuario?.alta_em ?? '',
        cobrar_servico: prontuario?.cobrar_servico ?? true,
        itens: (prontuario?.itens ?? []).map(({ catalogo_item_id, quantidade, cobrar }) => ({ catalogo_item_id, quantidade, cobrar })),
    }));
    const nomes = Object.fromEntries([...catalogo.map((i) => [i.id, i.nome]), ...(prontuario?.itens ?? []).map((i) => [i.catalogo_item_id, i.nome])]);
    const [novoItem, setNovoItem] = useState('');
    const [encaixe, setEncaixe] = useState('');
    // Versão salva: assinar só é permitido sem alterações pendentes (o servidor assina o que está gravado, não o que está na tela).
    const [base, setBase] = useState(form);
    const sujo = !novo && JSON.stringify(form) !== JSON.stringify(base);
    const [aviso, setAviso] = useState(null);
    const [ocupado, setOcupado] = useState(false);
    const [assinando, setAssinando] = useState(false);
    const [adendando, setAdendando] = useState(false);
    const [textoAdendo, setTextoAdendo] = useState('');

    const muda = (campo) => (e) => setForm({ ...form, [campo]: e.target.value });
    const mudaItem = (indice, campos) => setForm({ ...form, itens: form.itens.map((item, i) => (i === indice ? { ...item, ...campos } : item)) });
    const adicionarItem = () => {
        if (!novoItem) return;
        setForm({ ...form, itens: [...form.itens, { catalogo_item_id: Number(novoItem), quantidade: 1, cobrar: true }] });
        setNovoItem('');
    };
    const mostrar = (tipo, texto) => setAviso({ tipo, texto });
    // O aviso fica no topo e os botões no fim da página: a tela vai até ele (a recusa de assinar e de adendo fica no próprio bloco).
    const topoDoAviso = useRef(null);
    const erroNoBloco = (assinando || adendando) && aviso?.tipo === 'erro' ? aviso.texto : '';
    useEffect(() => { if (aviso && !erroNoBloco) topoDoAviso.current?.scrollIntoView({ block: 'center' }); }, [aviso]);

    async function acao(fn, aoSucesso) {
        setOcupado(true);
        setAviso(null);
        try { aoSucesso(await fn()); } catch (e) { mostrar('erro', e.message); } finally { setOcupado(false); }
    }

    const salvar = () => acao(
        () => (novo ? enviar('/prontuarios', { ...form, pet_id: pet.id, agendamento_id: agendamento?.id ?? null }) : enviar(`/prontuarios/${prontuario.id}`, form)),
        (r) => { if (novo && r.url) window.location.assign(r.url); else { setBase(form); mostrar('sucesso', r.mensagem); } },
    );
    const assinar = (dados) => acao(() => enviar(`/prontuarios/${prontuario.id}/assinar`, dados),
        (r) => { setAssinando(false); mostrar('sucesso', r.mensagem); router.reload(); });
    const vincular = () => acao(() => enviar(`/prontuarios/${prontuario.id}/vincular`, { agendamento_id: Number(encaixe) }),
        (r) => { mostrar('sucesso', r.mensagem); router.reload(); });
    const adendar = (dados) => acao(() => enviar(`/prontuarios/${prontuario.id}/adendos`, { ...dados, texto: textoAdendo }),
        (r) => { setAdendando(false); setTextoAdendo(''); mostrar('sucesso', r.mensagem); router.reload(); });

    return <Workspace titulo="Prontuário">
        <header className="page-header cad-cabecalho ficha-cabecalho">
            <p className="eyebrow">Atendimento</p>
            <h1>{novo ? 'Novo prontuário' : 'Prontuário'} · {pet.nome}</h1>
            <p className="intro">
                {pet.tutor ? `Tutor: ${pet.tutor}. ` : ''}{agendamento ? `Atendimento de ${agendamento.horario}${agendamento.servico ? ` (${agendamento.servico})` : ''}. ` : 'Sem agendamento vinculado. '}
                {pet.arquivado ? 'Este pet está arquivado. ' : ''}
                {!novo && <span className={`cad-selo ${prontuario.assinado ? 'cad-sucesso' : 'cad-atencao'}`}>{prontuario.assinado ? 'Assinado' : 'Rascunho'}</span>}
            </p>
            <div className="cad-novo ficha-acoes"><VoltarFicha padrao={`/pets/${pet.id}`} rotulo="Ficha do pet" /></div>
        </header>

        {aviso && !erroNoBloco && <div ref={topoDoAviso}><Aviso tipo={aviso.tipo} role={aviso.tipo === 'erro' ? 'alert' : 'status'}>{aviso.texto}</Aviso></div>}

        {prontuario?.assinado ? <article className="documento-clinico" aria-labelledby="titulo-registro">
            <header><h2 id="titulo-registro">{TIPOS[prontuario.tipo] ?? prontuario.tipo}</h2>
                <p>{[prontuario.data, prontuario.veterinario].filter(Boolean).join(' · ')}</p>
            </header>
            {(prontuario.tipo === 'internacao' || prontuario.entrada_em || prontuario.alta_em) && <dl className="ficha">
                <dt>Entrada</dt><dd>{v(prontuario.entrada_em?.replace('T', ' '))}</dd>
                <dt>Alta</dt><dd>{v(prontuario.alta_em?.replace('T', ' '))}</dd>
            </dl>}
            {CAMPOS.map(([k, rotulo]) => <section key={k}><h3>{rotulo}</h3>
                <p className="texto-ficha">{v(prontuario[k])}</p></section>)}
        </article> : <form className="prontuario-form registro-clinico" onSubmit={(e) => { e.preventDefault(); if (editavel) salvar(); }}>
            <h2>Dados do atendimento</h2>
            <div className="campo">
                <label htmlFor="p-tipo">Tipo do atendimento</label>
                <select id="p-tipo" value={form.tipo} onChange={muda('tipo')} disabled={!editavel || assinando}>{tipos.map((t) => <option key={t} value={t}>{TIPOS[t] ?? t}</option>)}</select>
            </div>
            {form.tipo === 'internacao' && <div className="prontuario-form__linha">
                <div className="campo"><label htmlFor="p-entrada">Entrada</label><input id="p-entrada" type="datetime-local" value={form.entrada_em} onChange={muda('entrada_em')} disabled={!editavel || assinando} /></div>
                <div className="campo"><label htmlFor="p-alta">Alta</label><input id="p-alta" type="datetime-local" value={form.alta_em} onChange={muda('alta_em')} disabled={!editavel || assinando} /></div>
            </div>}
            <h2>Evolução clínica</h2>
            {CAMPOS.map(([k, rotulo, dica]) => <div className="campo" key={k}>
                <label htmlFor={`p-${k}`}>{rotulo}</label>
                <textarea id={`p-${k}`} rows={4} maxLength={10000} value={form[k]} onChange={muda(k)} disabled={!editavel || assinando} placeholder={editavel ? dica : ''} />
            </div>)}
            <fieldset className="bloco" disabled={!editavel || assinando}>
                <legend>Itens usados e cobrança</legend>
                <p className="campo-info">Marque o que deve ser cobrado. Os valores aparecem só na cobrança.</p>
                <label><input type="checkbox" checked={form.cobrar_servico} onChange={(e) => setForm({ ...form, cobrar_servico: e.target.checked })} /> Cobrar o atendimento{agendamento?.servico ? ` (${agendamento.servico})` : ''}</label>
                {form.itens.length === 0 && <p className="vazio">Nenhum item registrado.</p>}
                {form.itens.map((item, i) => <div className="prontuario-form__linha" key={i}>
                    <span>{nomes[item.catalogo_item_id] ?? `Item #${item.catalogo_item_id}`}</span>
                    <label>Quantidade <input type="number" min="1" max="1000" step="1" required value={item.quantidade} onChange={(e) => mudaItem(i, { quantidade: e.target.value === '' ? '' : Number(e.target.value) })} /></label>
                    <label><input type="checkbox" checked={item.cobrar} onChange={(e) => mudaItem(i, { cobrar: e.target.checked })} /> Cobrar</label>
                    {editavel && <Botao variante="fantasma" onClick={() => setForm({ ...form, itens: form.itens.filter((_, j) => j !== i) })}>Remover</Botao>}
                </div>)}
                {editavel && <div className="prontuario-form__linha">
                    <div className="campo"><label htmlFor="p-item">Adicionar item</label>
                        <Combobox id="p-item" value={novoItem} textoVazio="Escolha…" placeholder="Digite para buscar o item"
                            opcoes={catalogo.map((i) => ({ valor: String(i.id), rotulo: i.nome }))} aoMudar={setNovoItem} /></div>
                    <Botao variante="secundario" disabled={!novoItem} onClick={adicionarItem}>Adicionar</Botao>
                </div>}
            </fieldset>
            {editavel && <div className="painel__acoes">
                <Botao type="submit" variante="primario" disabled={ocupado || assinando}>{novo ? 'Salvar rascunho' : 'Salvar alterações'}</Botao>
                {!novo && !assinando && permissoes.assinar && <Botao variante="secundario" disabled={ocupado || sujo} onClick={() => setAssinando(true)}>Assinar prontuário…</Botao>}
            </div>}
            {editavel && sujo && <p className="campo-info" role="status">Há alterações não salvas. Salve antes de assinar: o que é assinado é a versão gravada.</p>}
        </form>}

        {assinando && permissoes.assinar && <Conferencia rotulo="Assinar o prontuário" textoSegurar="Assinar o prontuário" ocupado={ocupado} erro={erroNoBloco} aoConfirmar={assinar} aoCancelar={() => { setAssinando(false); setAviso(null); }}>
            <Aviso tipo="atencao" titulo="Assinar é definitivo.">Depois de assinado, o prontuário não pode mais ser alterado: só dá para registrar um adendo. Salve as alterações antes de assinar.</Aviso>
        </Conferencia>}

        {!novo && encaixes.length > 0 && <section className="bloco" aria-labelledby="titulo-vinculo">
            <h2 id="titulo-vinculo">Vincular ao encaixe de emergência</h2>
            <p className="campo-info">Sem o vínculo, este atendimento não pode ser cobrado. É feito uma única vez.</p>
            <div className="campo"><label htmlFor="p-encaixe">Encaixe</label>
                <select id="p-encaixe" value={encaixe} onChange={(e) => setEncaixe(e.target.value)}>
                    <option value="">Escolha…</option>
                    {encaixes.map((a) => <option key={a.id} value={a.id}>{a.horario}{a.servico ? ` · ${a.servico}` : ''}</option>)}
                </select></div>
            <p><Botao variante="secundario" disabled={ocupado || !encaixe || sujo} onClick={vincular}>Vincular</Botao></p>
        </section>}

        {!novo && prontuario.assinado && <section className="bloco" aria-labelledby="titulo-assinatura">
            <h2 id="titulo-assinatura">Assinatura</h2>
            <dl className="ficha"><dt>Assinado por</dt><dd>{v(prontuario.assinado_por)}</dd><dt>Em</dt><dd className="mono">{v(prontuario.assinado_em)}</dd></dl>
        </section>}

        {!novo && prontuario.assinado && <section className="bloco" aria-labelledby="titulo-adendos">
            <h2 id="titulo-adendos">Adendos <span className="cad-conta">({prontuario.adendos.length})</span></h2>
            {prontuario.adendos.length === 0 ? <p className="vazio">Nenhum adendo registrado.</p>
                : <ul className="prontuario__adendos-lista" role="list">{prontuario.adendos.map((a, i) => <li key={i} className="prontuario">
                    <p className="prontuario__nota"><span className="mono">{a.em}</span> · {v(a.autor)}</p>
                    <p className="prontuario__texto">{a.texto}</p>
                </li>)}</ul>}
            {permissoes.adendar && !adendando && <p><Botao variante="secundario" disabled={ocupado} onClick={() => setAdendando(true)}>Registrar adendo…</Botao></p>}
            {permissoes.adendar && adendando && <Conferencia rotulo="Registrar adendo" textoSegurar="Registrar adendo" ocupado={ocupado} erro={erroNoBloco} aoConfirmar={adendar} aoCancelar={() => { setAdendando(false); setAviso(null); }}>
                <div className="campo"><label htmlFor="p-adendo">Texto do adendo</label>
                    <textarea id="p-adendo" rows={4} maxLength={5000} value={textoAdendo} onChange={(e) => setTextoAdendo(e.target.value)} /></div>
            </Conferencia>}
        </section>}
    </Workspace>;
}
