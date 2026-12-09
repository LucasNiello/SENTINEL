import AcoesCadastro, { IconeCadastro } from './AcoesCadastro';
import ExportarConsulta from './ExportarConsulta';
import Botao from './ui/Botao';

export const tiposCadastro = {
    lixeira: [null, 'Registros removidos', 'registro', 'registros'],
    tutores: ['Novo tutor', 'Tutores cadastrados', 'tutor', 'tutores'],
    pets: ['Novo pet', 'Pets cadastrados', 'pet', 'pets'],
    catalogo: ['Novo item', 'Catálogo de produtos e serviços', 'item', 'itens'],
    clientes: ['Novo cliente', 'Clientes cadastrados', 'cliente', 'clientes'],
    fornecedores: ['Novo fornecedor', 'Fornecedores cadastrados', 'fornecedor', 'fornecedores'],
    funcionarios: ['Novo funcionário', 'Funcionários cadastrados', 'funcionário', 'funcionários'],
    lancamentos: ['Novo lançamento', 'Lançamentos cadastrados', 'lançamento', 'lançamentos'],
    notas_fiscais: ['Nova nota fiscal', 'Notas fiscais', 'nota fiscal', 'notas fiscais'],
    categorias: ['Nova categoria', 'Categorias de lançamento', 'categoria', 'categorias'],
};

const prioridade = {
    lixeira: ['id', 'nome', 'tipo', 'situacao', 'excluido_em', 'restaurar_ate'],
    tutores: ['id', 'nome', 'telefone', 'email', 'documento', 'endereco'],
    pets: ['id', 'nome', 'especie', 'raca', 'inativado_em', 'tutor_id', 'sexo', 'data_nascimento', 'peso_gramas', 'alertas', 'observacoes'],
    catalogo: ['id', 'nome_comercial', 'setor', 'preco_centavos', 'estoque', 'estoque_minimo', 'tipo', 'categoria', 'controla_estoque', 'exige_receita', 'alerta'],
};
const rotulos = { id: 'ID', nome: 'Nome', email: 'E-mail', endereco: 'Endereço', especie: 'Espécie', raca: 'Raça',
    data_nascimento: 'Nascimento', peso_gramas: 'Peso', tutor_id: 'Tutor', observacoes: 'Observações', inativado_em: 'Situação',
    nome_comercial: 'Nome comercial', preco_centavos: 'Preço', controla_estoque: 'Controla estoque', estoque_minimo: 'Estoque mínimo', exige_receita: 'Exige receita',
    descricao: 'Descrição', numero: 'Número', data_admissao: 'Admissão', data_demissao: 'Demissão', data_emissao: 'Emissão' };
const legivel = s => s.replaceAll('_', ' ').replace(/^./, c => c.toLocaleUpperCase('pt-BR'));
const rotulosLixeira = { tipo: 'Tipo de registro', situacao: 'Situação', excluido_em: 'Removido em', restaurar_ate: 'Restaurar até' };
const termos = { cao: 'Cão', femea: 'Fêmea', reptil: 'Réptil', clinica: 'Clínica', servico: 'Serviço', farmacia: 'Farmácia',
    internacao: 'Internação', racao: 'Ração', acessorio: 'Acessório', saida: 'Saída' };
const enumerados = new Set(['especie', 'sexo', 'tipo', 'categoria', 'setor', 'status']);
const numericas = new Set(['estoque', 'valor', 'peso_gramas', 'preco_centavos']);
const reais = new Intl.NumberFormat('pt-BR', { style: 'currency', currency: 'BRL' });
const quilos = new Intl.NumberFormat('pt-BR', { maximumFractionDigits: 3 });
const dataHora = new Intl.DateTimeFormat('pt-BR', { dateStyle: 'short', timeStyle: 'short', timeZone: 'America/Sao_Paulo' });

function dataLocal(valor, civil) {
    const texto = String(valor);
    const data = /^(\d{4})-(\d\d)-(\d\d)(?:$|T)/.exec(texto);
    if (!data) return texto;
    if (civil || texto.length === 10) return [data[3], data[2], data[1]].join('/');
    const instante = new Date(texto);
    return Number.isNaN(instante.getTime()) ? texto : dataHora.format(instante);
}

function Selo({ tipo = '', children }) {
    return <span className={'cad-selo ' + tipo}>{children}</span>;
}
function valorCelula(chave, campo, linha) {
    const v = linha[campo];
    if (chave === 'catalogo' && campo === 'inativado_em') return v ? <Selo>Arquivado</Selo> : <Selo tipo="cad-sucesso">Ativo</Selo>;
    if (chave === 'pets' && campo === 'inativado_em') return v
        ? <span className="cad-valor"><Selo>Inativo</Selo><small>{dataLocal(v, false)}</small></span>
        : <Selo tipo="cad-sucesso">Ativo</Selo>;
    if (v == null || v === '') return '—';
    if (chave === 'lixeira') {
        if (campo === 'situacao') return <Selo tipo={v === 'Na lixeira' ? 'cad-atencao' : ''}>{v}</Selo>;
        if (campo === 'excluido_em' || campo === 'restaurar_ate') return dataLocal(v, false);
    }
    if (chave === 'catalogo' && campo === 'estoque') {
        const controla = linha.controla_estoque;
        const negativo = controla === true && Number(v) < 0;
        return <span className="cad-valor">{String(v)}{typeof controla === 'boolean' && <Selo tipo={negativo ? 'cad-atencao' : ''}>
            {!controla ? 'Sem controle' : negativo ? 'Estoque negativo' : 'Estoque normal'}</Selo>}</span>;
    }
    if (campo === 'preco_centavos' && Number.isFinite(Number(v))) return reais.format(Number(v) / 100);
    if (campo === 'peso_gramas' && Number.isFinite(Number(v))) return quilos.format(Number(v) / 1000) + ' kg';
    if (campo === 'data' || campo.startsWith('data_')) return dataLocal(v, true);
    if (typeof v === 'boolean') return v ? 'Sim' : 'Não';
    if (enumerados.has(campo) && typeof v === 'string') return termos[v] ?? legivel(v);
    if (['alertas', 'observacoes', 'alerta'].includes(campo) && typeof v === 'string' && v.length > 56)
        return <details className="cad-nota"><summary>{v.slice(0, 48)}…</summary><p>{v}</p></details>;
    return typeof v === 'object' ? JSON.stringify(v) : String(v);
}

export default function ResultadoCadastros({ cadastro, consulta, colunas, temAcoes, ocupado, abrirFormulario, linkDaLinha, acoesExtras, prepararPedido, acoesProprias }) {
    const { chave, tipo, filtrado, pendente, limpar } = cadastro;
    const [, titulo, singular, plural] = tipo;
    const feminino = ['categorias', 'notas_fiscais'].includes(chave);
    const lixeira = chave === 'lixeira';
    const rotuloCampo = c => (lixeira && rotulosLixeira[c]) || rotulos[c] || legivel(c);
    const linhas = consulta.resultado;
    const n = linhas.length;
    const ordem = (prioridade[chave] ?? []).filter(c => colunas.includes(c));
    const campos = [...ordem, ...colunas.filter(c => !ordem.includes(c))];
    const classe = c => numericas.has(c) ? 'num' : c === 'id' ? 'cad-id' : ['nome', 'nome_comercial', 'descricao'].includes(c) ? 'cad-nome' : undefined;
    const exportavel = n > 0 && typeof consulta.exportar === 'string' && consulta.exportar;
    return <section className="cad-resultados" aria-labelledby="cad-resultado">
        <header className="cad-resumo"><div><h2 id="cad-resultado">{titulo}</h2>
            <span className="cad-conta">{n} {n === 1 ? singular : plural} encontrad{feminino ? 'a' : 'o'}{n !== 1 && 's'}</span></div>
            {exportavel && <div className="cad-exportar"><ExportarConsulta consulta={consulta.exportar} ocupado={ocupado} icone={<IconeCadastro tipo="exportar" />} />
                {pendente && <small>O CSV corresponde à última busca realizada.</small>}</div>}
        </header>
        {consulta.mensagem && n > 0 && <p>{consulta.mensagem}</p>}
        {!n ? <div className="cad-vazio">{lixeira && <IconeCadastro tipo="excluir" />}<p>{feminino ? 'Nenhuma' : 'Nenhum'} {singular} {filtrado ? 'corresponde aos filtros aplicados.' : lixeira ? 'removido encontrado.' : feminino ? 'encontrada.' : 'encontrado.'}</p>
            {filtrado && <Botao onClick={limpar}>Limpar filtros</Botao>}</div>
        : <div className="tabela-rolagem tabela-empilha cad-tabela" role="region" aria-labelledby="cad-resultado" tabIndex={0}>
            <table role="table"><caption className="sr-only">{titulo}</caption><thead role="rowgroup"><tr role="row">
                {campos.map(c => <th role="columnheader" scope="col" className={classe(c)} key={c}>{rotuloCampo(c)}</th>)}
                {temAcoes && <th role="columnheader" scope="col" className="cad-col-acoes">Ações</th>}
            </tr></thead><tbody role="rowgroup">{linhas.map((linha, i) => {
                const tool = lixeira ? linha.acao?.tool : linha.acao?.tool || consulta.editar;
                const excluir = lixeira && tool?.startsWith('excluir_definitivo_');
                const extras = excluir ? [{ tool, rotulo: 'Excluir definitivamente', perigo: true }] : acoesExtras?.(linha) ?? [];
                return <tr role="row" key={lixeira ? linha.tipo + ':' + linha.id : linha.id ?? i}>
                    {campos.map(c => <td role="cell" className={classe(c)} key={c} data-rotulo={rotuloCampo(c)}><div>{valorCelula(chave, c, linha)}</div></td>)}
                    {temAcoes && <td role="cell" className="cad-col-acoes" data-rotulo="Ação">
                        {!linha.sem_acao && (acoesProprias?.(linha) ?? <AcoesCadastro nome={linha.nome || linha.nome_comercial || linha.descricao || ('registro #' + linha.id)}
                            link={Number.isInteger(linha.id) ? linkDaLinha?.(linha) : null} tool={excluir ? null : tool}
                            iconePrincipal={lixeira ? 'restaurar' : 'editar'} rotulo={linha.acao?.rotulo || 'Editar'} extras={extras} ocupado={ocupado}
                            abrir={tool => abrirFormulario(tool, linha.id)} />)}
                        {!linha.sem_acao && prepararPedido && typeof linha.pedido === 'string' && <button disabled={ocupado} onClick={() => prepararPedido(linha.pedido)}>Pedir ao agente</button>}
                    </td>}
                </tr>;
            })}</tbody></table>
        </div>}
    </section>;
}
