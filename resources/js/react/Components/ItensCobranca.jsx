import { useEffect, useState } from 'react';
import Botao from './ui/Botao';
import { ValorComTipo } from './AjustesDaVenda';

const centavosDe = (txt) => Math.round(Number(String(txt).replace(',', '.')) * 100);

const NUMERO = '[0-9]+([,.][0-9]{1,2})?';

export const edicaoInicial = (editor) => editor ? {
    versao: editor.versao,
    linhas: editor.linhas.map(({ item_id, quantidade, preco_unitario_centavos, desconto_tipo, desconto_percentual_bp, desconto_linha_centavos }) => ({ item_id, quantidade: String(quantidade), remover: false, motivo: '',
        preco: (preco_unitario_centavos / 100).toFixed(2).replace('.', ','), preco_motivo: '',
        desc_tipo: desconto_tipo === 'percentual' ? 'percentual' : 'reais',
        desc_valor: desconto_tipo === 'percentual' ? (desconto_percentual_bp / 100).toFixed(2).replace('.', ',') : desconto_tipo ? (desconto_linha_centavos / 100).toFixed(2).replace('.', ',') : '',
        desc_motivo: '' })),
    novos: [],
    // O desconto geral volta como foi digitado (% ou R$): reenviar um % como R$ trocaria o que o PIN autorizou.
    desconto_tipo: editor.desconto_geral_tipo === 'percentual' ? 'percentual' : 'reais',
    desconto_valor: editor.desconto_geral_tipo === 'percentual' && editor.desconto_geral_bp != null
        ? (editor.desconto_geral_bp / 100).toFixed(2).replace('.', ',')
        : ((editor.financeiro?.desconto_centavos ?? 0) / 100).toFixed(2).replace('.', ','),
    desconto_motivo: editor.desconto_motivo ?? '',
} : null;

export default function ItensCobranca({ proposta, editor, valor, alterar, bloqueado, aoPrevia }) {
    const [previa, setPrevia] = useState(editor.financeiro);
    const [erroPrevia, setErroPrevia] = useState('');
    const [calculando, setCalculando] = useState(false);
    useEffect(() => {
        if (!editor.financeiro || bloqueado) return;
        const controller = new AbortController();
        setCalculando(true);
        setErroPrevia('');
        const timer = setTimeout(async () => {
            try {
                const response = await fetch('/agente/revisar?previa=1', { method: 'POST', credentials: 'same-origin', signal: controller.signal,
                    headers: { 'Content-Type': 'application/json', Accept: 'application/json', 'X-CSRF-TOKEN': document.querySelector('meta[name="csrf-token"]')?.content ?? '' },
                    body: JSON.stringify({ proposta, valores: valor }) });
                const data = await response.json();
                if (!controller.signal.aborted) aoPrevia?.(data.formulario);
                const financeiro = data.formulario?.edicao_cobranca?.financeiro;
                if (!response.ok || !financeiro) throw new Error(data.formulario?.edicao_cobranca?.erro_previa || data.formulario?.erro || data.mensagem || 'Confira os campos para calcular a prévia.');
                if (!controller.signal.aborted) setPrevia(financeiro);
            } catch (e) {
                if (!controller.signal.aborted) { setPrevia(null); setErroPrevia(e.message); }
            } finally {
                if (!controller.signal.aborted) setCalculando(false);
            }
        }, 350);
        return () => { clearTimeout(timer); controller.abort(); };
    }, [valor, proposta, bloqueado, editor.financeiro]);
    const reais = cents => new Intl.NumberFormat('pt-BR', { style: 'currency', currency: 'BRL' }).format(cents / 100);
    const linha = (indice, dados) => alterar({ ...valor, linhas: valor.linhas.map((l, i) => i === indice ? { ...l, ...dados } : l) });
    const novo = (indice, dados) => alterar({ ...valor, novos: valor.novos.map((l, i) => i === indice ? { ...l, ...dados } : l) });
    const digitado = (v) => /[1-9]/.test(v);
    // Mesmo desenho do card de venda (AjustesDaVenda): uma caixa com uma linha por item e a última para a cobrança toda.
    return <fieldset className="card-campos ajustes-venda" disabled={bloqueado} style={{ minWidth: 0 }}>
        <legend>Itens e descontos</legend>
        <div className="ajustes-caixa">
            {editor.linhas.map((item, i) => {
                const l = valor.linhas[i];
                const mudouPreco = !l.remover && Math.round(Number(String(l.preco).replace(',', '.')) * 100) !== item.preco_unitario_centavos;
                return <div className="ajuste-item" key={item.item_id}>
                    <strong className="ajuste-item__nome">{item.descricao}{item.clinico ? ' · do prontuário (quantidade preservada)' : ''}</strong>
                    <div className="ajuste-item__grade">
                        <div className="valor-tipo"><label>Quantidade
                            <input aria-label={`Quantidade de ${item.descricao}`} type="number" min="1" max="100000" step="1" required disabled={item.clinico || l.remover}
                                value={l.quantidade} onChange={e => linha(i, { quantidade: e.target.value })} /></label>
                            <small>{item.clinico ? 'Fixa: veio do prontuário' : 'Unidades cobradas'}</small></div>
                        <div className="valor-tipo"><label>Preço unitário (R$)
                            <input aria-label={`Preço unitário de ${item.descricao} (R$)`} inputMode="decimal" maxLength={12} pattern={NUMERO} disabled={l.remover || item.ajuste === 'desconto'}
                                value={l.preco} onChange={e => linha(i, { preco: e.target.value, ...(Math.round(Number(String(e.target.value).replace(',', '.')) * 100) !== item.preco_unitario_centavos ? { desc_valor: '', desc_motivo: '' } : {}) })} /></label>
                            <small>{item.ajuste === 'preco' && item.preco_original_centavos != null ? `Preço alterado (original ${reais(item.preco_original_centavos)})` : 'Mudar o preço pede o PIN'}</small></div>
                        {item.aceita_desconto && item.ajuste !== 'preco' && !mudouPreco
                            ? <ValorComTipo rotulo={`Desconto de ${item.descricao}`} tipo={l.desc_tipo} valor={l.desc_valor} aoTipo={t => linha(i, { desc_tipo: t })} aoValor={v => linha(i, { desc_valor: v })}
                                base={centavosDe(l.preco) * Number(l.quantidade || 0)}
                                dica={item.desconto_tipo ? `Bruto ${reais(item.bruto_centavos)} · líquido ${reais(item.bruto_centavos - item.desconto_linha_centavos)} · acima de 10% pede o PIN` : 'Acima de 10% pede o PIN'} />
                            : <small className="ajuste-item__nota">{mudouPreco ? 'Preço mudado: sem desconto neste item.' : item.aceita_desconto === false ? 'Este item não aceita desconto.' : 'Preço alterado: sem desconto neste item.'}</small>}
                        {mudouPreco && <div className="valor-tipo ajuste-item__motivo"><label>Motivo da mudança de preço
                            <input aria-label={`Motivo da mudança de preço de ${item.descricao} (exige PIN)`} required maxLength={200} value={l.preco_motivo} onChange={e => linha(i, { preco_motivo: e.target.value })} /></label>
                            <small>Até 200 caracteres</small></div>}
                        {!mudouPreco && item.aceita_desconto && digitado(l.desc_valor) && !l.remover && <div className="valor-tipo ajuste-item__motivo"><label>Motivo do desconto
                            <input aria-label={`Motivo do desconto de ${item.descricao}`} required maxLength={200} value={l.desc_motivo} onChange={e => linha(i, { desc_motivo: e.target.value })} /></label>
                            <small>Até 200 caracteres</small></div>}
                        <label className="ajuste-item__excluir"><input type="checkbox" checked={l.remover} onChange={e => linha(i, { remover: e.target.checked })} /> Tirar este item da cobrança</label>
                        {l.remover && <div className="valor-tipo ajuste-item__motivo"><label>Motivo da exclusão
                            <input aria-label={`Motivo da exclusão de ${item.descricao}`} required maxLength={200} value={l.motivo} onChange={e => linha(i, { motivo: e.target.value })} /></label>
                            <small>Não devolve estoque nem altera o prontuário</small></div>}
                    </div>
                </div>;
            })}
            {valor.novos.map((item, i) => <div className="ajuste-item" key={`novo-${i}`}>
                <strong className="ajuste-item__nome">Item novo {i + 1}</strong>
                <div className="ajuste-item__grade">
                    <div className="valor-tipo"><label>Item do catálogo
                        <select aria-label={`Item novo ${i + 1}`} required value={item.catalogo_item_id} onChange={e => novo(i, { catalogo_item_id: e.target.value })}>
                            <option value="">Escolha no catálogo</option>
                            {editor.catalogo.map(p => <option key={p.id} value={p.id}>{p.nome_comercial}</option>)}
                        </select></label></div>
                    <div className="valor-tipo"><label>Quantidade
                        <input aria-label={`Quantidade nova ${i + 1}`} type="number" min="1" max="100000" step="1" required value={item.quantidade} onChange={e => novo(i, { quantidade: e.target.value })} /></label></div>
                    <Botao variante="fantasma" onClick={() => alterar({ ...valor, novos: valor.novos.filter((_, j) => i !== j) })}>Retirar inclusão {i + 1}</Botao>
                </div>
            </div>)}
            <div className="ajuste-item ajuste-item--geral">
                <strong className="ajuste-item__nome">Cobrança toda</strong>
                <div className="ajuste-item__grade">
                    <ValorComTipo rotulo="Desconto geral" tipo={valor.desconto_tipo} valor={valor.desconto_valor} aoTipo={t => alterar({ ...valor, desconto_tipo: t })} aoValor={v => alterar({ ...valor, desconto_valor: v })}
                        base={editor.linhas.reduce((soma, item, i) => { const l = valor.linhas[i]; return soma + (!l.remover && item.aceita_desconto && item.ajuste === 'nenhum' && !digitado(l.desc_valor) && centavosDe(l.preco) === item.preco_unitario_centavos ? item.preco_unitario_centavos * Number(l.quantidade || 0) : 0); }, 0)}
                        dica="Pede o PIN · vale nas linhas sem ajuste" />
                    {digitado(valor.desconto_valor) && <div className="valor-tipo ajuste-item__motivo"><label>Motivo do desconto geral
                        <input required maxLength={200} value={valor.desconto_motivo} onChange={e => alterar({ ...valor, desconto_motivo: e.target.value })} /></label>
                        <small>Até 200 caracteres</small></div>}
                </div>
            </div>
        </div>
        <div className="acoes-itens"><Botao variante="secundario" disabled={bloqueado || valor.novos.length >= 20} onClick={() => alterar({ ...valor, novos: [...valor.novos, { catalogo_item_id: '', quantidade: '1' }] })}>Adicionar item</Botao></div>
        <div className="ajustes-previa" aria-live="polite" aria-label="Prévia financeira">
            {calculando ? <p>Atualizando prévia…</p> : erroPrevia ? <p role="alert">{erroPrevia}</p> : previa && <>
                <span>Bruto {reais(previa.bruto_centavos ?? previa.subtotal_centavos)}</span>
                {previa.desconto_linhas_centavos > 0 && <span>Desc. linhas {reais(previa.desconto_linhas_centavos)}</span>}
                <span>Desc. geral {reais(previa.desconto_centavos)}</span>
                <strong>Total {reais(previa.total_centavos)}</strong>
            </>}
        </div>
    </fieldset>;
}
