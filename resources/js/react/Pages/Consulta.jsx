import { useEffect, useRef, useState } from 'react';
import { tiposCadastro } from '../Components/ResultadoCadastros';
import { IconeCadastro } from '../Components/AcoesCadastro';
import Workspace from '../Layouts/Workspace';
import Confirmacao from '../Components/Confirmacao';
import TabelaConsulta from '../Components/TabelaConsulta';
import AcoesDespesa from '../Components/AcoesDespesa';
import Aviso from '../Components/ui/Aviso';
import Botao from '../Components/ui/Botao';
import CaixaCarregando from '../Components/ui/CaixaCarregando';
import usarCartao, { csrf, pedir } from '../Components/usarCartao';
import { gravarCadastro } from '../Components/cadastroApi';

// Cadastros e Lixeira (mesma tela). Filtros, RBAC e tenant são conferidos de novo no /agente/consultar; toda gravação passa pelo card.
export default function Consulta({ titulo, intro, entidades, cadastroInicial = null, podeArquivarPet = false, podeReativarPet = false, podeDarEntradaEstoque = false, podeAjustarEstoque = false, podeArquivarItem = false, podeReativarItem = false, comDespesas = false }) {
    const chaves = Object.keys(entidades);
    const [chave, setChave] = useState(cadastroInicial && entidades[cadastroInicial] ? cadastroInicial : chaves[0]);
    const entidade = entidades[chave];
    const [filtros, setFiltros] = useState({});
    const ehCadastro = titulo === 'Cadastros';
    const tipo = tiposCadastro[chave] ?? ['Novo registro', entidade.rotulo, 'registro', 'registros'];
    const [aplicados, setAplicados] = useState({});
    const [consulta, setConsulta] = useState(null);
    const [erro, setErro] = useState('');
    const [aviso, setAviso] = useState('');
    const [carregando, setCarregando] = useState(false);
    const { cartao, abrindo, ocupado, setOcupado, erro: erroCartao, trava, abrir } = usarCartao();
    const ultimo = useRef(0);
    const filtrosRef = useRef(filtros);
    filtrosRef.current = filtros;

    async function buscar(mensagemDepois = '') {
        const numero = ++ultimo.current;
        const enviar = Object.fromEntries(Object.entries(filtrosRef.current).filter(([, v]) => String(v).trim() !== '').map(([k, v]) => [k, String(v).trim()]));
        setCarregando(true);
        setErro('');
        try {
            // 08/12: na Lixeira, as despesas vêm de rota própria (não são ferramenta do agente) e entram na mesma lista.
            const soDespesas = comDespesas && enviar.tipo === 'despesa';
            const dados = soDespesas ? { tipo: 'resultado_leitura', resultado: [], colunas: ['tipo', 'id', 'nome', 'situacao', 'excluido_em', 'restaurar_ate'] }
                : await pedir('/agente/consultar', { method: 'POST', headers: { 'Content-Type': 'application/json', 'X-CSRF-TOKEN': csrf() },
                    body: JSON.stringify({ tool: entidade.consultar, filtros: enviar }) });
            if (comDespesas && (soDespesas || !enviar.tipo) && Array.isArray(dados?.resultado)) {
                const extra = await pedir(`/lixeira/despesas?${new URLSearchParams(enviar.nome ? { nome: enviar.nome } : {})}`);
                if (!Array.isArray(extra?.resultado)) throw new Error('Não consegui consultar as despesas excluídas. Tente de novo.');
                if (extra.resultado.length) {
                    dados.resultado = [...dados.resultado, ...extra.resultado];
                    dados.mensagem = null;
                    dados.exportar = null; // o CSV é da consulta do agente e deixaria as despesas de fora
                }
            }
            if (numero !== ultimo.current) return;
            if (dados?.tipo !== 'resultado_leitura' || !Array.isArray(dados.resultado)) throw new Error(dados?.mensagem || 'Não consegui fazer a consulta. Tente de novo.');
            setAplicados(enviar);
            setConsulta(dados);
            setAviso([mensagemDepois, typeof dados.aviso === 'string' ? dados.aviso : ''].filter(Boolean).join(' '));
        } catch (e) { if (numero === ultimo.current) { setConsulta(null); setErro(e.message); } }
        finally { if (numero === ultimo.current) setCarregando(false); }
    }

    // Trocar de cadastro zera os filtros e busca de novo; a primeira carga também.
    useEffect(() => { setFiltros({}); filtrosRef.current = {}; setConsulta(null); buscar(); }, [chave]);

    // Depois de gravar (ou cancelar) o card, a lista se atualiza sozinha com os filtros atuais.
    const aoMensagem = (texto) => buscar(texto);

    const acoesProprias = (linha) => linha.despesa ? <AcoesDespesa linha={linha} ocupado={ocupado} aoFeito={buscar} aoErro={setErro} /> : null;
    const linkDaLinha = (linha) => chave === 'pets' ? { href: `/pets/${linha.id}`, rotulo: 'Ver ficha' } : chave === 'tutores' ? { href: `/tutores/${linha.id}`, rotulo: 'Ver ficha' } : null;
    // O motivo vem das rotas de tela, nunca da consulta do agente (que a IA lê).
    const impedimentoDe = (linha) => pedir(`/cadastros/impedimento/${chave === 'pets' ? 'pet' : 'tutor'}/${linha.id}`).then((d) => d.impedimento ?? null);
    async function excluirDireto(linha) {
        setOcupado(true);
        setErro('');
        const feito = await gravarCadastro(entidade.excluir, linha.id);
        setOcupado(false);
        if (feito.ok) buscar(feito.mensagem); else setErro(feito.mensagem);
    }
    const acoesExtras = (linha) => {
        const extras = [];
        if (chave === 'catalogo' && podeDarEntradaEstoque && linha.tipo === 'produto' && linha.controla_estoque === true) {
            extras.push({ tool: 'dar_entrada_estoque', rotulo: 'Entrada de estoque' });
        }
        // 01/12: recontagem, arquivar e reativar item pedem o PIN do supervisor do setor (ou do dono) no card.
        if (chave === 'catalogo') {
            if (podeAjustarEstoque && !linha.inativado_em && linha.tipo === 'produto' && linha.controla_estoque === true) extras.push({ tool: 'ajustar_estoque', rotulo: 'Ajustar estoque' });
            if (linha.inativado_em) { if (podeReativarItem) extras.push({ tool: 'reativar_item_catalogo', rotulo: 'Reativar' }); }
            else if (podeArquivarItem) extras.push({ tool: 'arquivar_item_catalogo', rotulo: 'Arquivar' });
        }
        if (chave === 'pets') {
            if (linha.inativado_em) { if (podeReativarPet) extras.push({ tool: 'reativar_pet', rotulo: 'Reativar pet' }); }
            else if (podeArquivarPet) extras.push({ tool: 'arquivar_pet', rotulo: 'Arquivar pet' });
        }
        // 08/12: cliente e pet saem direto, segurando; o item do catálogo pede PIN e continua no card.
        if (entidade.excluir && ['tutores', 'pets'].includes(chave)) {
            extras.push({ tool: entidade.excluir, rotulo: 'Segure para excluir', perigo: true, segurar: true,
                impedimento: () => impedimentoDe(linha), executar: () => excluirDireto(linha) });
        } else if (entidade.excluir) extras.push({ tool: entidade.excluir, rotulo: 'Mover para lixeira', perigo: true });
        return extras;
    };

    const cadastro = {
        chave, tipo, filtrado: Object.keys(aplicados).length > 0,
        pendente: entidade.filtros.some(({ campo }) => (filtros[campo] ?? '').trim() !== (aplicados[campo] ?? '')),
        limpar: () => { setFiltros({}); filtrosRef.current = {}; buscar(); },
    };

    return <Workspace titulo={titulo}>
        <header className="page-header cad-cabecalho">
            <p className="eyebrow">{titulo === 'Lixeira' ? 'Gestão de registros' : 'Organização'}</p>
            <h1>{titulo}</h1>
            <p className="intro">{ehCadastro ? 'Consulte e organize seus registros.' :
                `Consulte os registros removidos. Restaurar ou excluir definitivamente pede a senha de administrador${comDespesas ? '; nas despesas, não' : ''}.`}</p>
            {ehCadastro && entidade.criar && <Botao variante="primario" className="cad-novo" disabled={ocupado} onClick={() => abrir(entidade.criar)}>
                <IconeCadastro tipo="novo" />{tipo[0]}</Botao>}
        </header>

        <form id="form-consulta" className="painel cad-filtros" aria-label="Filtros" aria-busy={carregando} onSubmit={(e) => { e.preventDefault(); buscar(); }}>
            {chaves.length > 1 && <div className="campo">
                <label htmlFor="entidade">Cadastro</label>
                <select id="entidade" value={chave} onChange={(e) => setChave(e.target.value)}>
                    {chaves.map((k) => <option key={k} value={k}>{entidades[k].rotulo}</option>)}
                </select>
            </div>}
            <div id="filtros" className="filtros">
                {entidade.filtros.map((f) => <div className="campo" key={`${chave}-${f.campo}`}>
                    <label htmlFor={`filtro-${f.campo}`}>{f.rotulo}</label>
                    {f.tipo === 'lista'
                        ? <select id={`filtro-${f.campo}`} name={f.campo} value={filtros[f.campo] ?? ''} onChange={(e) => setFiltros({ ...filtros, [f.campo]: e.target.value })}>
                            <option value="">Todos</option>
                            {Object.entries(f.opcoes).map(([v, t]) => <option key={v} value={v}>{t}</option>)}
                        </select>
                        : <input id={`filtro-${f.campo}`} name={f.campo} type={f.tipo === 'data' ? 'date' : 'text'} maxLength={f.tipo === 'texto' ? 100 : undefined}
                            value={filtros[f.campo] ?? ''} onChange={(e) => setFiltros({ ...filtros, [f.campo]: e.target.value })} />}
                </div>)}
            </div>
            <div className="painel__acoes">
                <Botao type="submit" variante="secundario" disabled={carregando}>Buscar</Botao>
            </div>
        </form>

        {carregando && <CaixaCarregando texto="Consultando…" />}
        {erro && <Aviso tipo="erro" role="alert">{erro}</Aviso>}
        {erroCartao && <Aviso tipo="erro" role="alert">{erroCartao}</Aviso>}
        {abrindo && <CaixaCarregando texto="Abrindo o formulário…" />}
        {cartao && <Confirmacao key={cartao.proposta} proposta={cartao} adicionar={aoMensagem} trava={trava} ocupado={ocupado} definirOcupado={setOcupado}
            abrirFormulario={(tool, id) => abrir(tool, { id })} />}
        <div id="historico" aria-live="polite">
            {consulta && <TabelaConsulta key={`${chave}-${consulta.exportar ?? ''}-${consulta.resultado.length}`} cadastro={cadastro} consulta={consulta} ocupado={ocupado} abrirFormulario={(tool, id) => abrir(tool, { id })}
                adicionar={(texto) => setAviso(texto)} prepararPedido={() => {}} linkDaLinha={linkDaLinha} acoesExtras={acoesExtras} acoesProprias={acoesProprias} />}
            {aviso && <Aviso tipo="info" role="status">{aviso}</Aviso>}
        </div>
    </Workspace>;
}
