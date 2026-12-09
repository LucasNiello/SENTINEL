import { router, useForm, usePage } from '@inertiajs/react';
import { useState } from 'react';
import Workspace from '../Layouts/Workspace';
import Aviso from '../Components/ui/Aviso';
import Botao from '../Components/ui/Botao';
import Filtros from '../Components/ui/Filtros';
import Paginacao from '../Components/ui/Paginacao';
import Toast from '../Components/ui/Toast';

// 08/12: despesas por setor (dono e Administração). O servidor valida, audita e redireciona de volta.
export default function Despesas({ filtros, total, linhas, paginacao, categorias, setores, hoje }) {
    const { errors, flash } = usePage().props;
    const form = useForm({ descricao: '', valor: '', data: hoje, categoria: '', setor: '' });
    const [editando, setEditando] = useState(null);
    const [soltou, setSoltou] = useState(false);
    const [ocupado, setOcupado] = useState(false);
    const vazio = { descricao: '', valor: '', data: hoje, categoria: '', setor: '' };
    const encerrarEdicao = () => { setEditando(null); form.setData(vazio); form.clearErrors(); };
    const editar = (linha) => { setEditando(linha.id); form.setData({ ...linha.form }); document.getElementById('despesa-descricao')?.focus(); };
    // Segurar até o fim já é a confirmação: não há segunda pergunta.
    const excluir = (id) => router.post(`/despesas/${id}/excluir`, {}, { preserveScroll: true, onStart: () => setOcupado(true),
        onSuccess: () => { if (editando === id) encerrarEdicao(); }, onFinish: () => setOcupado(false) });
    const aplicados = Object.fromEntries(Object.entries(filtros).filter(([, v]) => v));
    const consultar = (params, manterLugar = false) => router.get('/despesas', params, { preserveScroll: manterLugar });
    const campo = (nome, rotulo, extra = {}) => <div className="campo">
        <label htmlFor={`despesa-${nome}`}>{rotulo}</label>
        <input id={`despesa-${nome}`} value={form.data[nome]} onChange={(e) => form.setData(nome, e.target.value)} required {...extra} />
    </div>;
    const recusa = Object.values(errors ?? {})[0];

    return <Workspace titulo="Despesas">
        <header className="page-header cad-cabecalho">
            <p className="eyebrow">Gestão financeira</p>
            <h1>Despesas</h1>
            <p className="intro">O que saiu do caixa, por setor. Entra no lucro do painel e dos Resultados. As excluídas ficam 90 dias na Lixeira.</p>
        </header>
        {flash?.ok && !form.isDirty && <Aviso tipo="sucesso" role="status">{flash.ok}</Aviso>}
        {recusa && <Aviso tipo="erro" role="alert">{recusa}</Aviso>}

        <form className="painel lista-filtros" aria-label={editando ? 'Editar despesa' : 'Lançar despesa'} onSubmit={(e) => { e.preventDefault(); form.post(editando ? `/despesas/${editando}` : '/despesas', { preserveScroll: true, onSuccess: encerrarEdicao }); }}>
            {campo('descricao', 'Descrição', { maxLength: 255 })}
            {campo('valor', 'Valor (R$)', { inputMode: 'decimal', placeholder: '0,00', maxLength: 14 })}
            {campo('data', 'Data', { type: 'date', max: hoje })}
            {campo('categoria', 'Categoria', { list: 'categorias-despesa', maxLength: 60 })}
            <datalist id="categorias-despesa">{categorias.map(c => <option key={c} value={c} />)}</datalist>
            <div className="campo"><label htmlFor="despesa-setor">Setor</label>
                <select id="despesa-setor" value={form.data.setor} onChange={(e) => form.setData('setor', e.target.value)} required>
                    <option value="">Escolha</option>{Object.entries(setores).map(([v, t]) => <option key={v} value={v}>{t}</option>)}
                </select></div>
            <div className="lista-filtros__acoes">
                <Botao type="submit" variante="primario" disabled={form.processing}>{editando ? 'Salvar alteração' : 'Lançar despesa'}</Botao>
                {editando && <Botao variante="fantasma" disabled={form.processing} onClick={encerrarEdicao}>Cancelar edição</Botao>}
            </div>
        </form>

        <Filtros key={JSON.stringify(aplicados)} valores={aplicados} aoAplicar={(v) => consultar(v)} campos={[
            { nome: 'busca', rotulo: 'Buscar', tipo: 'busca', dica: 'Descrição' },
            { nome: 'setor', rotulo: 'Setor', tipo: 'lista', opcoes: setores },
            { nome: 'de', rotulo: 'De', tipo: 'data' },
            { nome: 'ate', rotulo: 'Até', tipo: 'data' },
        ]} />

        <section className="cad-resultados" aria-labelledby="despesas-titulo">
            <header className="cad-resumo"><div><h2 id="despesas-titulo">Despesas encontradas</h2><span className="cad-conta">Total do filtro: {total}</span></div></header>
            {linhas.length === 0 ? <div className="cad-vazio" role="status">Nenhuma despesa com estes filtros.</div>
                : <div className="tabela-rolagem tabela-empilha cad-tabela" tabIndex={0} role="region" aria-labelledby="despesas-titulo">
                    <table>
                        <thead><tr><th scope="col">Data</th><th scope="col">Descrição</th><th scope="col">Categoria</th><th scope="col">Setor</th><th scope="col" className="num">Valor</th><th scope="col">Ações</th></tr></thead>
                        <tbody>{linhas.map(l => <tr key={l.id}>
                            <td data-rotulo="Data">{l.data}</td><td data-rotulo="Descrição">{l.descricao}</td><td data-rotulo="Categoria">{l.categoria}</td>
                            <td data-rotulo="Setor">{l.setor}</td><td data-rotulo="Valor" className="num">{l.valor}</td>
                            <td data-rotulo="Ação"><div className="despesa-acoes">
                                <Botao aria-label={`Editar a despesa ${l.descricao}`} onClick={() => editar(l)}>Editar</Botao>
                                <Botao variante="perigo" segurar disabled={ocupado} aria-label={`Segure para excluir a despesa ${l.descricao}`}
                                    onClick={() => excluir(l.id)} aoSoltarCedo={() => setSoltou(true)}>Segure para excluir</Botao>
                            </div></td>
                        </tr>)}</tbody>
                    </table>
                </div>}
            <Paginacao {...paginacao} aoIr={(pagina) => consultar({ ...aplicados, pagina }, true)} />
        </section>
        {soltou && <Toast tipo="atencao" aoFechar={() => setSoltou(false)}>Para excluir, segure o botão até o fim.</Toast>}
    </Workspace>;
}
