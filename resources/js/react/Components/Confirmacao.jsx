import { useEffect, useRef, useState } from 'react';
import CamposProposta, { coletarValores, valoresIniciais } from './CamposProposta';
import CalendarioAgendamento from './CalendarioAgendamento';
import Reautenticacao from './Reautenticacao';
import ItensLote from './ItensLote';
import ListaDePets, { coletarPets, petsIniciais } from './ui/ListaDePets';
import ItensEstorno, { coletarLinhas, quantidadesIniciais } from './ItensEstorno';
import ItensCobranca, { edicaoInicial } from './ItensCobranca';
import AjustesDaVenda, { ajustesIniciais } from './AjustesDaVenda';
import ModalPin from './ModalPin';
import Aviso from './ui/Aviso';
import Botao from './ui/Botao';
import ResumoErros from './ui/ResumoErros';
import Toast from './ui/Toast';

const exibir = (valor) => valor == null || valor === '' ? 'Não informado' : typeof valor === 'object' ? JSON.stringify(valor) : String(valor);
// O Blade ignora o clique nos 400 ms depois de o Confirmar aparecer porque ali ele surge no lugar do Revisar. Aqui os dois
// botões ficam em posições diferentes; o duplo envio já é barrado pela trava da requisição.
const horaAgora = () => new Date().toLocaleTimeString('pt-BR', { hour: '2-digit', minute: '2-digit' });
// "criado há X" (29/11): a proposta não expira; o card mostra há quanto tempo está aberta.
const haQuanto = (iso) => {
    const min = Math.floor((Date.now() - new Date(iso).getTime()) / 60000);
    if (!Number.isFinite(min) || min < 1) return 'criado agora há pouco';
    if (min < 60) return `criado há ${min} min`;
    const h = Math.floor(min / 60);
    return h < 24 ? `criado há ${h} h` : `criado há ${Math.floor(h / 24)} d`;
};
const SOLTOU_CEDO = 'Você soltou antes da hora, então não fiz nada. Se quiser, é só segurar de novo.';

export default function Confirmacao({ proposta, adicionar, adicionarTabela, trava, ocupado, definirOcupado, abrirFormulario, aoConcluir }) {
    const [dados, setDados] = useState(proposta);
    const [token, setToken] = useState(null);
    const [valores, setValores] = useState(() => valoresIniciais(proposta.formulario?.campos ?? []));
    const [quantidades, setQuantidades] = useState(() => quantidadesIniciais(proposta.formulario?.itens_estorno));
    const [edicaoCobranca, setEdicaoCobranca] = useState(() => edicaoInicial(proposta.formulario?.edicao_cobranca));
    const [ajustesVenda, setAjustesVenda] = useState(() => ajustesIniciais(proposta.formulario?.edicao_venda));
    const [pets, setPets] = useState(() => petsIniciais(proposta.formulario?.lista));
    const [edicaoPendente, setEdicaoPendente] = useState(false);
    const [pinExigido, setPinExigido] = useState(false); // 29/11: a edição da cobrança pede o PIN quando muda preço ou desconto geral
    // 29/11: PIN recusado não encerra a proposta: o erro fica junto ao campo; no bloqueio (429), o tempo restante trava o Confirmar.
    const [erroPin, setErroPin] = useState('');
    // 01/12: o PIN não é campo fixo do card: abre numa janela no meio da tela quando se confirma algo que o exige.
    const [pedindoPin, setPedindoPin] = useState(false);
    const [erroPinSeq, setErroPinSeq] = useState(0);
    const [esperaAte, setEsperaAte] = useState(0);
    const [agora, setAgora] = useState(() => Date.now());
    const restantePin = Math.max(0, Math.ceil((esperaAte - agora) / 1000));
    useEffect(() => {
        if (esperaAte <= Date.now()) return undefined;
        const relogio = setInterval(() => setAgora(Date.now()), 1000);
        return () => clearInterval(relogio);
    }, [esperaAte]);
    useEffect(() => { if (esperaAte && restantePin === 0) setErroPin(''); }, [esperaAte, restantePin]);
    // "criado há X": atualiza a cada 30 s.
    const [tique, setTique] = useState(0);
    useEffect(() => {
        if (!proposta.criado_em) return undefined;
        const relogio = setInterval(() => setTique((n) => n + 1), 30000);
        return () => clearInterval(relogio);
    }, [proposta.criado_em]);
    const tokenEdicao = useRef(null);
    const form = useRef(null);
    const autorizacao = useRef(null);
    const [processando, setProcessando] = useState(false);
    const [salvando, setSalvando] = useState(false); // só o Salvar mostra o farol, não o Cancelar
    const [erro, setErro] = useState('');
    const [encerrado, setEncerrado] = useState(false);
    const [fechamento, setFechamento] = useState(null);
    const [erroSeq, setErroSeq] = useState(0);
    const avisoErro = useRef(null);
    const [etapa, setEtapa] = useState(null);
    const [toast, setToast] = useState(null);
    const montado = useRef(true);
    const cartao = useRef(null);
    const loteComErro = (dados.formulario?.itens ?? []).some((item) => item.erro);
    useEffect(() => { montado.current = true; return () => { montado.current = false; }; }, []);
    // Segurar 2 s só nas ações destrutivas (decisão B): o servidor diz em `segurar`, calculado com os valores revisados.
    // Sem a resposta, o padrão seguro é segurar (igual ao Blade).
    // 26/11: ações da agenda confirmam em UM passo (dados.passo_unico): sem Revisar nem token; o Confirmar manda {proposta, valores}.
    // 06/12: todo card é de um passo (um botão, Salvar); só uma proposta antiga, sem o campo, dizia o contrário e agora também salva direto.
    const passoUnico = dados.passo_unico !== false;
    const pedeAutorizacao = !!(dados.formulario?.reautenticar || pinExigido);
    const ehPin = pedeAutorizacao && (dados.formulario?.tipo_autorizacao || (pinExigido ? 'estorno' : 'admin')) === 'estorno';
    useEffect(() => { if (!ehPin) setPedindoPin(false); }, [ehPin]);
    const condicao = dados.segurar_quando;
    const precisaSegurar = passoUnico
        ? (condicao?.campo ? String(valores[condicao.campo] ?? '') === String(condicao.valor) : dados.segurar === true)
        : dados.segurar !== false;
    const textoEtapa = etapa ?? (passoUnico
        ? (precisaSegurar ? 'Confira os dados. Segure Salvar por 2 segundos para gravar. Se soltar antes, nada é gravado.'
            : dados.formulario?.ficha ? 'Escolha o horário no calendário e clique em Salvar.' : 'Confira os dados e clique em Salvar.')
        : 'Confira os dados e clique em Salvar.');

    async function executar(acao, alteracoes = null, { silencioso = false } = {}) {
        if (trava.current || encerrado || (acao === 'confirmar' && !token && !passoUnico)
            || (acao === 'revisar' && passoUnico)
            || (loteComErro && acao !== 'cancelar')
            || (acao === 'revisar' && (token || edicaoPendente))
            || (acao === 'editar' && !token && !tokenEdicao.current)) return false;
        if (acao === 'confirmar' && restantePin > 0) return false;
        const atuais = alteracoes ? { ...valores, ...alteracoes } : valores;
        if (alteracoes) setValores(atuais);
        if ((acao === 'revisar' || (acao === 'confirmar' && passoUnico)) && !form.current?.reportValidity()) return false;
        if (acao === 'confirmar' && passoUnico && dados.formulario?.ficha && !atuais.inicio) {
            setErro('Escolha o dia e o horário no calendário antes de salvar.');
            setErroSeq((n) => n + 1);
            return false;
        }
        // PIN: só é pedido ao confirmar (a janela abre e o próprio botão dela volta aqui); o Revisar não leva credencial.
        if (acao === 'confirmar' && ehPin && !pedindoPin) { setPedindoPin(true); return false; }
        if (['revisar', 'confirmar'].includes(acao) && pedeAutorizacao && !(ehPin && acao === 'revisar')
            && !autorizacao.current?.validar()) return false;
        const controller = new AbortController();
        trava.current = controller;
        setProcessando(true); setSalvando(acao === 'confirmar');
        definirOcupado(true);
        setErro('');
        const corpo = acao === 'revisar' ? { proposta: proposta.proposta, valores: coletarValores(dados.formulario?.campos ?? [], atuais) }
            : acao === 'confirmar' ? (passoUnico ? { proposta: proposta.proposta, valores: coletarValores(dados.formulario?.campos ?? [], atuais) } : { token }) : acao === 'editar' ? { token: token || tokenEdicao.current } : { proposta: proposta.proposta };
        if (acao === 'confirmar' && dados.plano_ref) corpo.plano_ref = dados.plano_ref;
        if (acao === 'confirmar' && dados.formulario?.revisao_financeira) corpo.revisao_financeira = dados.formulario.revisao_financeira;
        if (['revisar', 'confirmar'].includes(acao) && corpo.valores && dados.formulario?.lista) corpo.valores.pets = coletarPets(pets);
        if (['revisar', 'confirmar'].includes(acao) && corpo.valores && edicaoCobranca) Object.assign(corpo.valores, edicaoCobranca);
        if (['revisar', 'confirmar'].includes(acao) && corpo.valores && ajustesVenda) Object.assign(corpo.valores, ajustesVenda);
        if ((acao === 'revisar' || (acao === 'confirmar' && passoUnico)) && dados.formulario?.itens_estorno) {
            corpo.valores.linhas = coletarLinhas(dados.formulario.itens_estorno, quantidades);
        }
        if (acao === 'confirmar' && pedeAutorizacao) Object.assign(corpo, autorizacao.current.consumir());
        if (['editar', 'cancelar'].includes(acao)) autorizacao.current?.limpar();
        if (acao === 'editar') {
            tokenEdicao.current = corpo.token;
            setToken(null);
            setEdicaoPendente(true);
        }
        // Uma tentativa de confirmação pode consumir o token mesmo quando falha.
        if (acao === 'confirmar' && !passoUnico) setToken(null);
        const timeout = setTimeout(() => controller.abort(), 35000);
        let propostaEncerrada = false;
        let pinRecusado = false;
        try {
            const pedido = fetch(`/agente/${acao}`, {
                method: 'POST', credentials: 'same-origin', signal: controller.signal,
                headers: { 'Content-Type': 'application/json', Accept: 'application/json',
                    'X-CSRF-TOKEN': document.querySelector('meta[name="csrf-token"]')?.content ?? '' },
                body: JSON.stringify(corpo),
            });
            delete corpo.email_admin;
            delete corpo.senha_admin;
            const resposta = await pedido;
            if (resposta.status === 401 || resposta.status === 419) {
                window.location.assign('/login');
                return false;
            }
            const resultado = await resposta.json().catch(() => null);
            if (!montado.current) return false;
            if (!resposta.ok || !resultado || ['erro', 'negado'].includes(resultado.tipo)) {
                if ((acao === 'revisar' || (acao === 'confirmar' && (passoUnico || resultado?.codigo === 'AI_STATE_CHANGED'))) && resultado?.formulario) {
                    setDados((anterior) => ({ ...anterior, plano_ref: resultado.plano_ref, formulario: resultado.formulario }));
                    setValores((anteriores) => ({ ...valoresIniciais(resultado.formulario.campos ?? []), ...anteriores }));
                    if (resultado.formulario.lista) setPets(coletarPets(pets)); // os erros vêm por posição: sem linhas em branco no meio
                    if (resultado.formulario.itens_estorno) {
                        setValores(valoresIniciais(resultado.formulario.campos ?? []));
                        setQuantidades(quantidadesIniciais(resultado.formulario.itens_estorno));
                    }
                    if (passoUnico) setEtapa('Nada foi gravado. Ajuste o que está em destaque e salve de novo.');
                    if ((resultado.formulario.itens ?? []).some((item) => item.erro)) {
                        setToken(null);
                        setEtapa('Peça de novo para montar outro plano, ou clique em Cancelar.');
                    }
                }
                // 29/11: a proposta não é encerrada por PIN (errado, em falta, de outro setor ou bloqueado) nem por estado que mudou: o card segue aberto.
                if (resultado?.proposta_aberta) {
                    // Contrato {token}: o token foi gasto e o servidor devolve outro (mesmos valores revisados); o Confirmar segue habilitado.
                    if (typeof resultado.token === 'string' && resultado.token) setToken(resultado.token);
                    if (resultado.erros?.senha_admin) {
                        // O servidor diz qual campo travou a ação: o PIN. O erro aparece junto ao campo (não no topo); o campo foi limpo e leva o foco.
                        setPinExigido(true);
                        pinRecusado = true;
                        setPedindoPin(true);
                        autorizacao.current?.limpar();
                        setErroPin(resultado.erros.senha_admin);
                        setErroPinSeq((n) => n + 1);
                        if (resultado.segundos) { setAgora(Date.now()); setEsperaAte(Date.now() + resultado.segundos * 1000); }
                        setEtapa(resultado.segundos ? 'Muitas tentativas. Aguarde para tentar de novo. Nada foi gravado.' : 'Corrija o PIN e salve de novo. Nada foi gravado.');
                        return false;
                    }
                    if (resultado.formulario) {
                        // Estado que mudou (preço, estoque, cobrança): o card reabre com o de hoje; o que foi editado nas linhas precisa ser revisto.
                        setEdicaoCobranca(edicaoInicial(resultado.formulario.edicao_cobranca));
                        setAjustesVenda(ajustesIniciais(resultado.formulario.edicao_venda));
                        setQuantidades(quantidadesIniciais(resultado.formulario.itens_estorno));
                        setPinExigido(false);
                        setErroPin('');
                    }
                }
                if (!resultado?.proposta_aberta && (['AI_PROPOSAL_EXPIRED', 'AI_PROPOSAL_UNAVAILABLE', 'AI_CONFIRMATION_INVALID', 'AI_CONFIRMATION_USED',
                    'AI_REAUTH_REQUIRED', 'AI_REAUTH_FAILED', 'AI_REAUTH_RATE_LIMIT'].includes(resultado?.codigo) || resultado?.tipo === 'negado')) {
                    propostaEncerrada = true;
                    setEncerrado(true);
                    setFechamento({ tipo: 'erro', texto: 'Encerrado sem gravar', hora: horaAgora() });
                    setToken(null);
                }
                throw new Error(resultado?.mensagem || 'Não foi possível processar a ação. Tente novamente.');
            }
            if (acao === 'revisar') {
                if (resultado.tipo !== 'revisada' || typeof resultado.token !== 'string' || !resultado.token) {
                    throw new Error('A revisão não retornou uma confirmação válida. Nada foi confirmado.');
                }
                setDados((anterior) => {
                    const formulario = resultado.formulario ?? anterior.formulario;
                    // Revisão aprovada: some qualquer erro que ficou da tentativa anterior (do topo, dos campos e de cada pet da lista).
                    const { erro: _erroTopo, ...semErro } = formulario ?? {};
                    return { ...anterior, ...resultado, formulario: formulario ? { ...semErro,
                        campos: (formulario.campos ?? []).map(({ erro: _erro, ...campo }) => campo),
                        ...(formulario.lista ? { lista: { ...formulario.lista, itens: (formulario.lista.itens ?? []).map((i) => ({ ...i, erros: {} })) } } : {}) } : formulario };
                });
                setToken(resultado.token);
                if (resultado.formulario?.itens_estorno) {
                    setValores(valoresIniciais(resultado.formulario.campos ?? []));
                    setQuantidades(quantidadesIniciais(resultado.formulario.itens_estorno));
                }
                setEtapa(resultado.segurar === false
                    ? 'Revisão concluída. Confira os dados da proposta e clique em Confirmar para executar. Nada foi gravado ainda.'
                    : 'Dados conferidos. Segure Confirmar por 2 segundos. Se soltar antes, nada é gravado.');
            } else if (acao === 'editar') {
                if (resultado.tipo !== 'rascunho' || resultado.proposta !== proposta.proposta) throw new Error('Não foi possível reabrir a proposta. Tente Editar novamente.');
                tokenEdicao.current = null;
                setEdicaoPendente(false);
                setEtapa('Proposta aberta para edição. Revise novamente antes de confirmar.');
                adicionar('Proposta reaberta para edição. A confirmação exige uma nova revisão.', 'msg--agente');
            } else {
                const tipos = acao === 'confirmar' ? ['resultado_escrita'] : ['cancelado', 'expirado'];
                if (!tipos.includes(resultado.tipo) || typeof resultado.mensagem !== 'string') {
                    throw new Error('Resposta inesperada. Confira a situação da proposta antes de tentar novamente.');
                }
                setEncerrado(true);
                setFechamento(acao === 'confirmar' ? { tipo: 'sucesso', texto: passoUnico ? 'Salvo' : 'Confirmado', hora: horaAgora() }
                    : { tipo: 'neutro', texto: resultado.tipo === 'expirado' ? 'Encerrado' : 'Cancelado', hora: horaAgora() });
                setToken(null);
                setEtapa(resultado.mensagem);
                if (!silencioso) adicionar(resultado.mensagem, 'msg--agente');
                if (acao === 'confirmar') aoConcluir?.(resultado);
                // O registro como ficou (agenda, pelo chat): aparece como a tabela da consulta inicial.
                if (!silencioso && acao === 'confirmar' && resultado.registro && adicionarTabela) adicionarTabela(resultado.registro);
            }
            return true;
        } catch (falha) {
            if (!montado.current) return false;
            const mensagem = falha.name === 'AbortError' || falha instanceof TypeError
                ? 'Não foi possível obter a resposta. A ação pode ter sido processada; confira a situação antes de tentar novamente.' : falha.message;
            setErro(mensagem);
            setErroSeq((n) => n + 1);
            if (acao === 'confirmar' && !(passoUnico && !propostaEncerrada)) setEtapa(propostaEncerrada
                ? 'Proposta encerrada. Faça um novo pedido para tentar novamente.'
                : 'Não foi possível salvar. Confira os dados e tente de novo.');
            return false;
        } finally {
            delete corpo.email_admin;
            delete corpo.senha_admin;
            clearTimeout(timeout);
            trava.current = null;
            if (montado.current) { setProcessando(false); setSalvando(false); definirOcupado(false); if (!pinRecusado) setPedindoPin(false); }
        }
    }

    const formulario = dados.formulario ?? {};
    const campos = formulario.campos ?? [];
    // Sem campos de formulário, o card cairia na lista crua dos argumentos (desconto_tipo, versao, linhas…): os editores têm o próprio layout.
    const semArgumentosCrus = campos.length > 0 || !!formulario.edicao_cobranca || !!formulario.edicao_venda;
    const risco = ['leitura', 'escrita', 'exclusao'].includes(dados.risco) ? dados.risco : 'exclusao';
    const bloqueado = ocupado || !!token || edicaoPendente || encerrado;
    function alterarCampo(nome, valor) {
        if (bloqueado) return;
        setValores((anteriores) => ({ ...anteriores, [nome]: valor,
            ...(formulario.ficha && nome === 'catalogo_item_id' ? { profissional_id: '', inicio: '' } : {}) }));
        if (nome === 'modo' && formulario.itens_estorno && valor !== 'itens') {
            setQuantidades(Object.fromEntries(formulario.itens_estorno.map((item) => [item.item_id,
                String(valor === 'tudo_menos_prontuario' && item.origem === 'Prontuário' ? 0 : item.restante)])));
        }
    }
    // Passo único: escolher no calendário só preenche os campos (nada é revisado nem fica travado).
    function alterarSelecao(selecao) {
        if (bloqueado) return;
        setValores((anteriores) => ({ ...anteriores, ...selecao }));
        setErro('');
    }
    // Atalho da ficha (Remarcar, Trocar serviço, Mudar status): esta proposta sai sem gravar e a outra ficha abre, sem IA.
    async function abrirOutra(tool) {
        if (!abrirFormulario || ocupado || !formulario.ficha?.agendamento_id) return;
        if (await executar('cancelar', null, { silencioso: true })) abrirFormulario(tool, formulario.ficha.agendamento_id);
    }
    // O erro aparece num lugar só: no campo (com o resumo no topo do card) ou, se não é de campo, numa linha do card.
    const errosDeCampo = campos.filter((c) => c.erro).length;
    const mensagemErro = erro || formulario.erro || '';
    const aguardando = !!token && !encerrado;
    // Erro: o chat volta ao TOPO do card e o foco vai para o aviso (senão ele fica escondido e ninguém percebe).
    useEffect(() => {
        if (!erroSeq && !formulario.erro) return;
        cartao.current?.scrollIntoView({ block: 'start' });
        avisoErro.current?.focus({ preventScroll: true });
    }, [erroSeq, formulario.erro]);
    // 27/11: o card terminou (confirmado, cancelado ou recusado): avisa a tela de origem para voltar à linha de onde saiu (usarCartao escuta).
    useEffect(() => { if (encerrado) window.dispatchEvent(new CustomEvent('sentinel:cartao-encerrado', { detail: { proposta: proposta.proposta, tool: proposta.tool ?? null, id: proposta.argumentos?.id ?? null, tutor_id: proposta.argumentos?.tutor_id ?? null } })); }, [encerrado]);
    // Card finalizado: vira uma tira pequena (1 linha, no máximo meia largura), para o chat não ficar com um buraco.
    if (encerrado && fechamento) {
        const marca = { sucesso: '✓', erro: '!', neutro: '–' }[fechamento.tipo];
        return <>
            <section ref={cartao} className={`card-tira card-tira--${fechamento.tipo}`} aria-label="Confirmação de ação">
                <span className="card-tira__marca" aria-hidden="true">{marca}</span>
                <span className="card-tira__texto">{formulario.titulo || 'Ação proposta'} · {fechamento.texto}</span>
                <span className="card-tira__hora">{fechamento.hora}</span>
            </section>
            <ItensLote itens={formulario.itens} />
            {fechamento.tipo === 'erro' && mensagemErro && <div ref={avisoErro} tabIndex={-1} className="card-erro"><Aviso tipo="erro" role="alert">{mensagemErro}</Aviso></div>}
        </>;
    }
    return <section ref={cartao} data-cartao-aberto="" className={`card-confirmacao card--risco-${risco}${aguardando ? ' card--aguardando' : ''}${encerrado ? ' card--encerrado' : ''}`}
        aria-label="Confirmação de ação" aria-busy={processando} style={{ overflowWrap: 'anywhere' }}>
        <div className="card-overline"><span>AÇÃO PROPOSTA{dados.criado_em ? <span className="card-criado" data-tique={tique}> · {haQuanto(dados.criado_em)}</span> : null}</span><span className="card-risco">{risco}</span></div>
        <strong className="card-titulo">{formulario.titulo || 'Confirmar a ação'}</strong>
        {dados.mensagem && <p>{dados.mensagem}</p>}
        {mensagemErro && <div ref={avisoErro} tabIndex={-1} className="card-erro">{errosDeCampo > 0
            ? <ResumoErros quantidade={errosDeCampo} container={cartao} />
            : <Aviso tipo="erro" role="alert">{mensagemErro}</Aviso>}</div>}
        <dl className="card-registro" style={{ gridTemplateColumns: 'minmax(0, 1fr) minmax(0, 2fr)' }} hidden={!(formulario.resumo ?? []).length && (semArgumentosCrus || !Object.keys(dados.argumentos ?? {}).length)}>
            {(formulario.resumo ?? []).map((item, i) => <div key={`resumo-${i}`} style={{ display: 'contents' }}><dt>{item.rotulo}</dt><dd>{exibir(item.valor)}</dd></div>)}
            {(semArgumentosCrus ? [] : Object.entries(dados.argumentos ?? {})).map(([nome, valor], i) =>
                <div key={i} style={{ display: 'contents' }}><dt>{nome}</dt><dd>{exibir(valor)}</dd></div>)}
        </dl>
        {(formulario.avisos ?? []).map((aviso, i) => <Aviso key={i} tipo="atencao" className="msg msg--aviso">{exibir(aviso)}</Aviso>)}
        <ItensLote itens={formulario.itens} />
        {formulario.lista && <ListaDePets lista={formulario.lista} pets={pets} aoMudar={(novos) => { if (!bloqueado) setPets(novos); }} bloqueado={bloqueado} />}
        {formulario.ficha && abrirFormulario && !encerrado && (formulario.ficha.atalhos ?? []).length > 0 && <div className="ficha-atalhos">
            <span>Prefere outra ação com este agendamento?</span>
            {formulario.ficha.atalhos.map((atalho) => <Botao key={atalho.tool} variante="fantasma" disabled={ocupado} onClick={() => abrirOutra(atalho.tool)}>{atalho.rotulo}</Botao>)}
        </div>}
        <form ref={form} className="card-form" onSubmit={(evento) => { evento.preventDefault(); if (!passoUnico && !token) executar('revisar'); else if (!precisaSegurar) executar('confirmar'); }}>
            <CamposProposta campos={formulario.ficha ? campos.filter((c) => !['profissional_id', 'inicio'].includes(c.nome)) : campos} valores={valores} bloqueado={ocupado || !!token || edicaoPendente || encerrado}
                alterar={alterarCampo} />
            {formulario.edicao_cobranca && edicaoCobranca && <ItensCobranca proposta={proposta.proposta} editor={formulario.edicao_cobranca} valor={edicaoCobranca} alterar={setEdicaoCobranca} bloqueado={bloqueado}
                aoPrevia={(f) => setPinExigido(!!f?.reautenticar && f?.tipo_autorizacao === 'estorno')} />}
            {formulario.edicao_venda && ajustesVenda && <AjustesDaVenda proposta={proposta.proposta} editor={formulario.edicao_venda} valor={ajustesVenda} alterar={setAjustesVenda} bloqueado={bloqueado}
                aoPrevia={(f) => setPinExigido(!!f?.reautenticar && f?.tipo_autorizacao === 'estorno')} />}
            {formulario.itens_estorno && <ItensEstorno itens={formulario.itens_estorno} quantidades={quantidades} bloqueado={bloqueado}
                alterar={(id, quantidade) => { if (!bloqueado) { setQuantidades((anteriores) => ({ ...anteriores, [id]: quantidade })); setValores((anteriores) => ({ ...anteriores, modo: 'itens' })); } }} />}
            {formulario.ficha && <CalendarioAgendamento ficha={formulario.ficha} valores={valores} bloqueado={ocupado || !!token || edicaoPendente || encerrado}
                selecionar={(selecao) => passoUnico ? alterarSelecao(selecao) : executar('revisar', selecao)} recarregar={erroSeq} erros={campos.filter((c) => ['inicio', 'profissional_id'].includes(c.nome)).map((c) => c.erro)} />}
        </form>
        {(() => {
            const reaut = <Reautenticacao key={formulario.tipo_autorizacao || (pinExigido ? 'estorno' : 'admin')}
                ref={autorizacao} tipo={formulario.tipo_autorizacao || (pinExigido ? 'estorno' : undefined)} bloqueado={ocupado || edicaoPendente}
                erro={restantePin > 0 ? `${erroPin.replace(/ Aguarde.*$/, '')} Aguarde ${restantePin} s para tentar de novo.`.trim() : erroPin}
                erroSeq={erroPinSeq} aoDigitar={() => { if (restantePin === 0) setErroPin(''); }} />;
            if (!pedeAutorizacao || encerrado) return null;
            if (!ehPin) return reaut; // CRMV e senha de administrador seguem no card
            return pedindoPin ? <ModalPin ocupado={ocupado} restante={restantePin} resumo={formulario.titulo} aoAutorizar={() => executar('confirmar')}
                aoVoltar={() => { autorizacao.current?.limpar(); setErroPin(''); setPedindoPin(false); }}>{reaut}</ModalPin> : null;
        })()}
        {ehPin && !encerrado && <Aviso tipo="atencao" className="card-pin-aviso">Esta alteração pede o PIN de um supervisor ou do dono. Ele será pedido quando você clicar em Salvar.</Aviso>}
        <p className="card-etapa" role="status">{processando ? 'Processando…' : textoEtapa}</p>
        {!encerrado && <div className="acoes">
            {!passoUnico && !token && !edicaoPendente && !loteComErro && <Botao variante="primario" className="btn-revisar" disabled={ocupado} onClick={() => executar('revisar')}>Revisar</Botao>}
            {!passoUnico && (token || edicaoPendente) && !loteComErro && (!(formulario.itens?.length) || campos.length > 0 || formulario.reautenticar) && <Botao variante="secundario" disabled={ocupado} onClick={() => executar('editar')}>Editar</Botao>}
            {!loteComErro && <Botao variante={precisaSegurar ? 'perigo' : 'primario'} className="btn-confirmar" disabled={ocupado || restantePin > 0 || (!passoUnico && !token)}
                segurar={precisaSegurar} carregando={salvando} aoSoltarCedo={() => setToast({ tipo: 'atencao', texto: SOLTOU_CEDO })}
                onClick={() => executar('confirmar')}>{passoUnico ? 'Salvar' : 'Confirmar'}</Botao>}
            <Botao variante="fantasma" className="btn-cancelar" disabled={ocupado} onClick={() => executar('cancelar')}>Cancelar</Botao>
        </div>}
        {toast && <Toast tipo={toast.tipo} aoFechar={() => setToast(null)}>{toast.texto}</Toast>}
    </section>;
}
