import { router } from '@inertiajs/react';
import { useRef, useState } from 'react';
import Workspace from '../Layouts/Workspace';
import Confirmacao from '../Components/Confirmacao';
import Aviso from '../Components/ui/Aviso';
import Toast from '../Components/ui/Toast';
import Botao from '../Components/ui/Botao';
import CaixaCarregando from '../Components/ui/CaixaCarregando';
import usarCartao from '../Components/usarCartao';
import Filtros from '../Components/ui/Filtros';
import Paginacao from '../Components/ui/Paginacao';
import PainelDetalhe from '../Components/ui/PainelDetalhe';
import { Controle } from '../Components/AcoesCadastro';
import { gravarCadastro } from '../Components/cadastroApi';

// Cobranças e Vendas: a mesma tela com colunas e ações diferentes (o servidor manda as duas coisas).
const SELOS = { aberta: ['Aberta', ''], 'a receber': ['A receber', 'cad-atencao'], paga: ['Paga', 'cad-sucesso'], cancelada: ['Cancelada', 'aud-erro'] };
const PAGAMENTOS = { dinheiro: 'Dinheiro', pix: 'Pix', cartao: 'Cartão' };
const NUMERICAS = ['bruto', 'desconto', 'desconto_pct', 'total', 'estornado', 'liquido'];
const vazio = (v) => v === '' || v === null || v === undefined;

// 08/12: a linha mostra só o ícone da ação principal; todas as ações, com texto, ficam no painel ao lado.
const ICONES = { editar_cobranca: 'editar', receber_cobranca: 'receber', cancelar_cobranca: 'cancelar_cobranca', receber_venda: 'receber', cancelar_venda: 'cancelar_cobranca' };
// Ordem de importância: a primeira que existir para a situação é a principal.
const PRINCIPAIS = ['receber_cobranca', 'editar_cobranca', 'receber_venda'];

export default function Financeiro({ titulo, rota, intro, erro, linhas, colunas, resumo, paginacao, status, setor, busca = '', de = '', ate = '', opcoesStatus, acoes, podeNovaVenda = false, semCobranca = null }) {
    const { cartao, setCartao, abrindo, ocupado, setOcupado, erro: erroCartao, trava, abrir } = usarCartao();
    const [aviso, setAviso] = useState('');
    const [filtrando, setFiltrando] = useState(false);
    const [selecionado, setSelecionado] = useState(null);
    const aplicados = Object.fromEntries(Object.entries({ status, setor, busca, de, ate }).filter(([, v]) => v));
    const consultar = (params, manterLugar = false) => router.get(rota, params,
        { preserveScroll: manterLugar, onStart: () => setFiltrando(!manterLugar), onFinish: () => setFiltrando(false) });
    // 29/11: depois de receber com o menor preço aplicado, o aviso diz o que mudou e a linha da cobrança fica destacada (a mesma
    // marcação do chat: linha-destaque). O id é o da linha em que o usuário abriu o card.
    const [destaque, setDestaque] = useState(null);
    const ultimoId = useRef(null);
    // A linha mexida fica destacada na tabela depois de qualquer ação que deu certo (receber, editar, cancelar).
    const aoMensagem = (texto) => { setAviso(texto); setDestaque(ultimoId.current); router.reload(); };
    const abrirComId = (tool, params) => { ultimoId.current = params?.id ?? null; return abrir(tool, params); };
    // 08/12: cancelar é direto (segurar já confirma), pelo mesmo caminho do card: o servidor confere papel, setor e situação.
    const [recusa, setRecusa] = useState('');
    async function cancelar(id) {
        setOcupado(true);
        setRecusa('');
        ultimoId.current = id;
        const feito = await gravarCadastro(rota === '/vendas' ? 'cancelar_venda' : 'cancelar_cobranca', id);
        setOcupado(false);
        if (feito.ok) aoMensagem(feito.mensagem); else setRecusa(feito.mensagem);
    }
    const acoesDe = (s, l) => (l?.sem_acao ? [] : Object.values(acoes?.[s] ?? {}));
    const temRecibo = (l) => l.status === 'paga' && !l.sem_acao && ['/cobrancas', '/vendas'].includes(rota); // 29/11: comprovante sem valor fiscal
    const temAcao = linhas.some((l) => acoesDe(l.status, l).length > 0 || temRecibo(l));
    const aberto = linhas.find((l) => l.id === selecionado) ?? null;
    // Na tabela vão as colunas do dia a dia; com o painel aberto saem a data e o pagamento. O painel mostra tudo.
    // Com o painel aberto a tabela fica estreita: o serviço (ou o tutor) também sai, o painel mostra, senão o Total ficava cortado.
    const naTabela = ['id', 'pet', ...(aberto ? [] : [rota === '/vendas' ? 'tutor' : 'servico']), 'status', 'total', ...(aberto ? [] : [rota === '/vendas' ? 'data' : 'atendimento', 'forma_pagamento'])];
    const chaves = naTabela.filter(k => Object.hasOwn(colunas, k));
    const selo = (l) => <span className={`cad-selo ${SELOS[l.status]?.[1] ?? ''}`}>{SELOS[l.status]?.[0] ?? (l.status || '—')}</span>;
    const valor = (l, k) => (k === 'status' ? selo(l) : k === 'forma_pagamento' ? (PAGAMENTOS[l[k]] ?? (l[k] || '—')) : vazio(l[k]) ? '—' : l[k]);
    const recibo = (l) => `${rota}/${l.id}/recibo`;

    function principal(l) {
        const nome = 'registro ' + l.id;
        if (temRecibo(l)) return <Controle href={recibo(l)} target="_blank" rel="noopener" tipo="recibo" nome={`Ver o recibo do ${nome}`} />;
        const opcoes = acoesDe(l.status, l);
        const acao = PRINCIPAIS.map(t => opcoes.find(a => a.tool === t)).find(Boolean);
        return acao ? <Controle tipo={ICONES[acao.tool]} nome={`${acao.rotulo} o ${nome}`} disabled={ocupado} onClick={() => abrirComId(acao.tool, { id: l.id })} /> : '—';
    }

    return <Workspace titulo={titulo}>
        <header className="page-header cad-cabecalho">
            <p className="eyebrow">Financeiro</p>
            <h1>{titulo}</h1>
            <p className="intro">{intro}</p>
            {podeNovaVenda && <div className="painel__acoes"><a className="botao botao-principal" href="/vendas/nova">Nova venda</a></div>}
        </header>

        <Filtros key={JSON.stringify(aplicados)} valores={aplicados} ocupado={filtrando} aoAplicar={(v) => consultar(v)} campos={[
            { nome: 'busca', rotulo: 'Buscar', tipo: 'busca', dica: rota === '/vendas' ? 'Cliente, pet ou nº da venda' : 'Pet, tutor ou nº da cobrança' },
            { nome: 'status', rotulo: 'Situação', tipo: 'lista', todos: 'Todas', opcoes: opcoesStatus },
            ...(rota === '/vendas' ? [{ nome: 'setor', rotulo: 'Setor', tipo: 'lista', opcoes: { clinica: 'Clínica', petshop: 'Petshop' } }] : []),
            { nome: 'de', rotulo: 'De', tipo: 'data' },
            { nome: 'ate', rotulo: 'Até', tipo: 'data' },
        ]} />

        {filtrando && <CaixaCarregando texto="Consultando…" />}
        {!filtrando && erro && <Aviso tipo="erro" role="alert">{erro}</Aviso>}
        {erroCartao && <Aviso tipo="erro" role="alert">{erroCartao}</Aviso>}
        {/* O aviso sai no toast do topo da tela (fixo na janela): a tela é longa e o botão fica lá embaixo, então um aviso no corpo da página não era visto. */}
        {recusa && <Toast tipo="erro" aoFechar={() => setRecusa('')}>{recusa}</Toast>}
        {aviso && !recusa && <Toast tipo="info" aoFechar={() => setAviso('')}>{aviso}</Toast>}
        {abrindo && <CaixaCarregando texto="Abrindo o formulário…" />}
        {cartao && <Confirmacao key={cartao.proposta} proposta={cartao} adicionar={aoMensagem} trava={trava} ocupado={ocupado} definirOcupado={setOcupado}
            abrirFormulario={(tool, id) => abrirComId(tool, { id })} />}

        {semCobranca?.total > 0 && <section className="painel fin-pendentes" aria-labelledby="fin-pendentes">
            <h2 id="fin-pendentes">Atendimentos realizados sem {rota === '/vendas' ? 'venda' : 'cobrança'} ({semCobranca.total})</h2>
            <ul>{semCobranca.linhas.map((a) => <li key={a.id}>
                <span>ID {a.id} · {a.horario} · {a.pet} · {a.servico}</span>
                <Botao disabled={ocupado} aria-label={`Gerar a ${rota === '/vendas' ? 'venda' : 'cobrança'} do atendimento de ${a.pet}, ${a.horario}`}
                    onClick={() => abrirComId('cobrar_atendimento', { id: a.id })}>{rota === '/vendas' ? 'Gerar venda' : 'Gerar cobrança'}</Botao>
            </li>)}</ul>
        </section>}

        {!erro && !filtrando && <>
            <dl className="kpis kpis--3 fin-indicadores" aria-label="Soma de tudo o que o filtro encontrou">
                <div className="kpi"><dt>Total do filtro</dt><dd>{resumo.total}</dd></div>
                <div className="kpi"><dt>Estornado</dt><dd>{resumo.estornado}</dd></div>
                <div className="kpi kpi--destaque"><dt>Líquido</dt><dd>{resumo.liquido}</dd><p>Só do que foi pago.</p></div>
            </dl>

            <section className="cad-resultados" aria-labelledby="fin-titulo">
                <header className="cad-resumo"><div><h2 id="fin-titulo">{titulo} encontradas</h2>
                    <span className="cad-conta">{resumo.registros} {resumo.registros === 1 ? 'registro encontrado' : 'registros encontrados'}</span></div></header>

                {linhas.length === 0
                    ? <div className="cad-vazio" role="status">Nenhum registro com estes filtros.</div>
                    : <div className={`lista-com-painel ${aberto ? 'lista-com-painel--aberto' : ''}`}>
                        <div>
                            <div className="tabela-rolagem tabela-empilha financeiro-mobile cad-tabela fin-tabela" tabIndex={0} role="region" aria-labelledby="fin-titulo">
                                <table role="table" aria-labelledby="fin-titulo">
                                    <thead><tr>
                                        {chaves.map((k) => <th key={k} scope="col" className={NUMERICAS.includes(k) ? 'num' : undefined}>{colunas[k]}</th>)}
                                        {temAcao && <th scope="col" className="cad-col-acoes">Ações</th>}
                                    </tr></thead>
                                    <tbody>{linhas.map((l) => <tr key={l.id} onClick={() => setSelecionado(l.id)} aria-selected={aberto?.id === l.id}
                                        className={`fin-linha ${destaque !== null && destaque === l.id ? 'linha-destaque' : ''}`}>
                                        {chaves.map((k) => <td key={k} data-rotulo={colunas[k]} className={NUMERICAS.includes(k) ? 'num' : undefined}>
                                            <div>{k === 'id'
                                                ? <button type="button" className="fin-abrir" aria-label={`Ver os detalhes do registro ${l.id}`}>{l.id}</button>
                                                : valor(l, k)}</div>
                                        </td>)}
                                        {temAcao && <td data-rotulo="Ação" className="cad-col-acoes" onClick={(e) => e.stopPropagation()}><div className="cad-acoes">{principal(l)}</div></td>}
                                    </tr>)}</tbody>
                                </table>
                            </div>
                            <Paginacao {...paginacao} ocupado={filtrando} aoIr={(pagina) => { setSelecionado(null); consultar({ ...aplicados, pagina }, true); }} />
                        </div>
                        {aberto && <PainelDetalhe titulo={`${rota === '/vendas' ? 'Venda' : 'Cobrança'} ${aberto.id}`}
                            subtitulo={[aberto.pet, aberto.tutor].filter(Boolean).join(' · ')} selo={selo(aberto)} aoFechar={() => setSelecionado(null)} acoesNoTopo
                            dados={Object.keys(colunas).filter(k => !['id', 'status', 'pet', 'tutor'].includes(k)).map(k => [colunas[k], valor(aberto, k)])}>
                            {(temRecibo(aberto) || acoesDe(aberto.status, aberto).length > 0) && <>
                                {temRecibo(aberto) && <a className="botao botao-principal" href={recibo(aberto)} target="_blank" rel="noopener">Ver recibo</a>}
                                {acoesDe(aberto.status, aberto).map(a => ['cancelar_cobranca', 'cancelar_venda'].includes(a.tool)
                                    ? <Botao key={`${a.tool}-${aberto.id}`} variante="perigo" segurar disabled={ocupado} aria-label={`Segure para cancelar o registro ${aberto.id}`}
                                        aoSoltarCedo={() => setAviso('Nada foi gravado. Segure até o fim para cancelar.')} onClick={() => cancelar(aberto.id)}>Segure para cancelar</Botao>
                                    : <Botao key={a.tool} variante={['receber_cobranca', 'receber_venda'].includes(a.tool) ? 'primario' : undefined}
                                        aria-label={`${a.rotulo} o registro ${aberto.id}`} disabled={ocupado} onClick={() => abrirComId(a.tool, { id: aberto.id })}>{a.rotulo}</Botao>)}
                            </>}
                        </PainelDetalhe>}
                    </div>}
            </section>
        </>}
    </Workspace>;
}
