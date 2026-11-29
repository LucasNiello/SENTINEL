import { useEffect, useState } from 'react';
import Botao from './ui/Botao';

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
    return <fieldset className="card-campos" disabled={bloqueado} style={{ minWidth: 0 }}>
        <legend>Itens da cobrança</legend>
        <label className="campo">Tipo de desconto<select aria-label="Tipo de desconto" value={valor.desconto_tipo} onChange={e => alterar({ ...valor, desconto_tipo: e.target.value })}>
            <option value="reais">R$</option><option value="percentual">%</option>
        </select></label>
        <label className="campo">Desconto geral<input inputMode="decimal" required maxLength={15} pattern="[0-9]+([,.][0-9]{1,2})?" value={valor.desconto_valor} onChange={e => alterar({ ...valor, desconto_valor: e.target.value })} /></label>
        <label className="campo">Motivo do desconto<input maxLength={200} required={/[1-9]/.test(valor.desconto_valor)} value={valor.desconto_motivo} onChange={e => alterar({ ...valor, desconto_motivo: e.target.value })} /></label>
        <p>O desconto geral exige o PIN de um supervisor ou do dono e só incide nas linhas sem ajuste. Desconto numa linha: até 10% sem PIN; acima, com PIN. Percentuais com fração de centavo arredondam para baixo.</p>
        <div aria-live="polite" aria-label="Prévia financeira">
            {calculando ? <p>Atualizando prévia…</p> : erroPrevia ? <p>{erroPrevia}</p> : previa && <>
                <p>Valor bruto: {reais(previa.bruto_centavos ?? previa.subtotal_centavos)}</p>
                {previa.desconto_linhas_centavos > 0 && <p>Descontos nas linhas: {reais(previa.desconto_linhas_centavos)}</p>}
                <p>Desconto geral: {reais(previa.desconto_centavos)}</p><p>Total líquido: {reais(previa.total_centavos)}</p>
            </>}
        </div>
        <p>Os valores serão recalculados pelo servidor ao confirmar. Exclusão clínica não devolve estoque nem altera o prontuário.</p>
        {editor.linhas.map((item, i) => <div className="campo" key={item.item_id} style={{ minWidth: 0 }}>
            <strong>{item.descricao}</strong>
            {item.clinico && <span>Prontuário — quantidade consumida preservada</span>}
            <label>Quantidade de {item.descricao}
                <input type="number" min="1" max="100000" step="1" required disabled={item.clinico || valor.linhas[i].remover}
                    value={valor.linhas[i].quantidade} onChange={e => linha(i, { quantidade: e.target.value })} />
            </label>
            <label>Preço unitário de {item.descricao} (R$)
                <input inputMode="decimal" maxLength={12} pattern="[0-9]+([,.][0-9]{1,2})?" disabled={valor.linhas[i].remover || item.ajuste === 'desconto'}
                    value={valor.linhas[i].preco} onChange={e => linha(i, { preco: e.target.value })} />
            </label>
            {item.ajuste === 'preco' && item.preco_original_centavos != null && <span>Preço alterado (original {reais(item.preco_original_centavos)})</span>}
            {!valor.linhas[i].remover && Math.round(Number(String(valor.linhas[i].preco).replace(',', '.')) * 100) !== item.preco_unitario_centavos && <label>Motivo da mudança de preço de {item.descricao} (exige PIN)
                <input required maxLength={200} value={valor.linhas[i].preco_motivo} onChange={e => linha(i, { preco_motivo: e.target.value })} />
            </label>}
            {item.aceita_desconto && item.ajuste !== 'preco' && <div className="campo">
                <label>Tipo do desconto de {item.descricao}<select aria-label={`Tipo do desconto de ${item.descricao}`} value={valor.linhas[i].desc_tipo} disabled={valor.linhas[i].remover}
                    onChange={e => linha(i, { desc_tipo: e.target.value })}><option value="reais">R$</option><option value="percentual">%</option></select></label>
                <label>Desconto de {item.descricao}
                    <input inputMode="decimal" maxLength={12} pattern="[0-9]+([,.][0-9]{1,2})?" disabled={valor.linhas[i].remover}
                        value={valor.linhas[i].desc_valor} onChange={e => linha(i, { desc_valor: e.target.value })} />
                </label>
                {item.desconto_tipo && <span>Bruto {reais(item.bruto_centavos)}, desconto {reais(item.desconto_linha_centavos)}, líquido {reais(item.bruto_centavos - item.desconto_linha_centavos)}</span>}
                {/[1-9]/.test(valor.linhas[i].desc_valor) && !valor.linhas[i].remover && <label>Motivo do desconto de {item.descricao} (acima de 10% exige PIN)
                    <input required maxLength={200} value={valor.linhas[i].desc_motivo} onChange={e => linha(i, { desc_motivo: e.target.value })} />
                </label>}
            </div>}
            {item.aceita_desconto === false && <span>Este item não aceita desconto.</span>}
            <label><input type="checkbox" checked={valor.linhas[i].remover} onChange={e => linha(i, { remover: e.target.checked })} /> Excluir financeiramente {item.descricao}</label>
            {valor.linhas[i].remover && <label>Motivo da exclusão de {item.descricao}
                <input required maxLength={200} value={valor.linhas[i].motivo} onChange={e => linha(i, { motivo: e.target.value })} />
            </label>}
        </div>)}
        {valor.novos.map((item, i) => <div className="campo" key={i} style={{ minWidth: 0 }}>
            <label>Item novo {i + 1}<select aria-label={`Item novo ${i + 1}`} required value={item.catalogo_item_id} onChange={e => novo(i, { catalogo_item_id: e.target.value })}>
                <option value="">Escolha no catálogo</option>
                {editor.catalogo.map(p => <option key={p.id} value={p.id}>{p.nome_comercial}</option>)}
            </select></label>
            <label>Quantidade nova {i + 1}<input type="number" min="1" max="100000" step="1" required value={item.quantidade} onChange={e => novo(i, { quantidade: e.target.value })} /></label>
            <Botao variante="fantasma" onClick={() => alterar({ ...valor, novos: valor.novos.filter((_, j) => i !== j) })}>Retirar inclusão {i + 1}</Botao>
        </div>)}
        <Botao variante="secundario" disabled={bloqueado || valor.novos.length >= 20} onClick={() => alterar({ ...valor, novos: [...valor.novos, { catalogo_item_id: '', quantidade: '1' }] })}>Adicionar item</Botao>
    </fieldset>;
}
