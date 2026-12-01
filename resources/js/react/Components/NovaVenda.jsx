import { useEffect, useRef, useState } from 'react';
import Botao from './ui/Botao';
import Aviso from './ui/Aviso';
import { csrf, pedir } from './usarCartao';

// Tela "Nova venda" (01/12): a equipe monta o carrinho SEM o agente. Aqui só se escolhem itens e quantidades; o preço, o setor, o
// estoque e o PIN são decididos pelo servidor quando o card (Revisar → Confirmar) abre. O catálogo listado já vem preso ao setor do papel.
const reais = (centavos) => `R$ ${(Math.trunc(centavos / 100)).toLocaleString('pt-BR')},${String(Math.abs(centavos % 100)).padStart(2, '0')}`;

export default function NovaVenda({ aoRevisar, ocupado }) {
    const [busca, setBusca] = useState('');
    const [itens, setItens] = useState(null);
    const [carrinho, setCarrinho] = useState([]);
    const [erro, setErro] = useState('');
    const [carregando, setCarregando] = useState(false);
    const ultimo = useRef(0);

    async function buscar(nome) {
        const numero = ++ultimo.current;
        setCarregando(true);
        setErro('');
        try {
            const dados = await pedir('/agente/consultar', { method: 'POST', headers: { 'Content-Type': 'application/json', 'X-CSRF-TOKEN': csrf() },
                body: JSON.stringify({ tool: 'consultar_catalogo', filtros: nome.trim() === '' ? {} : { nome: nome.trim() } }) });
            if (numero !== ultimo.current) return;
            if (dados?.tipo !== 'resultado_leitura' || !Array.isArray(dados.resultado)) throw new Error(dados?.mensagem || 'Não consegui consultar o catálogo.');
            setItens(dados.resultado);
        } catch (e) { if (numero === ultimo.current) { setItens([]); setErro(e.message); } }
        finally { if (numero === ultimo.current) setCarregando(false); }
    }
    useEffect(() => { const t = setTimeout(() => buscar(busca), 300); return () => clearTimeout(t); }, [busca]);

    const setorDoCarrinho = carrinho[0]?.setor ?? null;
    const adicionar = (item) => setCarrinho((atual) => {
        const existente = atual.find((l) => l.id === item.id);
        if (existente) return atual.map((l) => (l.id === item.id ? { ...l, quantidade: Math.min(100000, l.quantidade + 1) } : l));
        return atual.length >= 20 ? atual : [...atual, { id: item.id, nome: item.nome_comercial, setor: item.setor, preco: item.preco_centavos, quantidade: 1 }];
    });
    const mudarQuantidade = (id, valor) => setCarrinho((atual) => atual.map((l) => (l.id === id ? { ...l, quantidade: Math.max(1, Math.min(100000, parseInt(valor, 10) || 1)) } : l)));
    const remover = (id) => setCarrinho((atual) => atual.filter((l) => l.id !== id));
    const estimado = carrinho.reduce((s, l) => s + l.preco * l.quantidade, 0);

    return <section className="painel nova-venda" aria-labelledby="titulo-nova-venda">
        <h2 id="titulo-nova-venda">Nova venda</h2>
        <p className="campo-info">Escolha os itens e as quantidades. O preço, o estoque e o desconto são conferidos no passo seguinte (Revisar), antes de gravar.</p>

        <div className="campo">
            <label htmlFor="busca-venda">Buscar item do catálogo</label>
            <input id="busca-venda" type="search" value={busca} maxLength={100} autoComplete="off" onChange={(e) => setBusca(e.target.value)} />
        </div>
        {erro && <Aviso tipo="erro" role="alert">{erro}</Aviso>}
        {carregando && itens === null && <p className="vazio">Consultando…</p>}
        {itens !== null && (itens.length === 0
            ? <p className="vazio">Nenhum item encontrado.</p>
            : <div className="tabela-rolagem" tabIndex={0} role="region" aria-label="Itens do catálogo"><table>
                <thead><tr><th scope="col">Item</th><th scope="col">Setor</th><th scope="col" className="num">Preço</th><th scope="col" className="num">Estoque</th><th scope="col">Ação</th></tr></thead>
                <tbody>{itens.slice(0, 30).map((i) => {
                    const outroSetor = setorDoCarrinho !== null && i.setor !== setorDoCarrinho;
                    return <tr key={i.id}>
                        <td>{i.nome_comercial}</td>
                        <td>{i.setor === 'clinica' ? 'Clínica' : 'Petshop'}</td>
                        <td className="num">{reais(i.preco_centavos)}</td>
                        <td className="num">{i.controla_estoque ? i.estoque : '—'}</td>
                        <td><Botao variante="fantasma" disabled={outroSetor || ocupado} aria-label={`Adicionar ${i.nome_comercial} à venda`} title={outroSetor ? 'A venda é de um setor só.' : undefined} onClick={() => adicionar(i)}>Adicionar</Botao></td>
                    </tr>;
                })}</tbody>
            </table></div>)}

        <h3>Itens da venda</h3>
        {carrinho.length === 0
            ? <p className="vazio">Nenhum item escolhido.</p>
            : <div className="tabela-rolagem" tabIndex={0} role="region" aria-label="Itens da venda"><table>
                <thead><tr><th scope="col">Item</th><th scope="col" className="num">Preço</th><th scope="col">Quantidade</th><th scope="col" className="num">Subtotal</th><th scope="col">Ação</th></tr></thead>
                <tbody>{carrinho.map((l) => <tr key={l.id}>
                    <td>{l.nome}</td>
                    <td className="num">{reais(l.preco)}</td>
                    <td><input type="number" min={1} max={100000} value={l.quantidade} aria-label={`Quantidade de ${l.nome}`} onChange={(e) => mudarQuantidade(l.id, e.target.value)} /></td>
                    <td className="num">{reais(l.preco * l.quantidade)}</td>
                    <td><Botao variante="fantasma" aria-label={`Tirar ${l.nome} da venda`} onClick={() => remover(l.id)}>Tirar</Botao></td>
                </tr>)}</tbody>
            </table></div>}
        <p className="tabela-resumo"><span>Total estimado: {reais(estimado)} (o servidor recalcula)</span></p>
        <div className="painel__acoes">
            <Botao variante="primario" disabled={carrinho.length === 0 || ocupado} onClick={() => aoRevisar(carrinho.map((l) => ({ catalogo_item_id: l.id, quantidade: l.quantidade })))}>Revisar venda</Botao>
            {carrinho.length > 0 && <Botao variante="secundario" disabled={ocupado} onClick={() => setCarrinho([])}>Limpar</Botao>}
        </div>
    </section>;
}
