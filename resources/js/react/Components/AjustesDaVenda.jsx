import { useEffect, useState } from 'react';

// 29/11: preço editado e descontos no card de registrar venda. O servidor recalcula tudo (prévia) e decide o PIN pelos valores:
// preço diferente do catálogo, desconto individual acima de 10% ou qualquer desconto geral pedem o PIN de um supervisor ou do dono.
export const ajustesIniciais = (editor) => editor ? {
    ajustes: editor.linhas.map(({ catalogo_item_id, preco_catalogo_centavos }) => ({
        catalogo_item_id, preco: '', preco_motivo: '', desc_tipo: 'reais', desc_valor: '', desc_motivo: '',
    })),
    desconto_tipo: 'reais', desconto_valor: '', desconto_motivo: '',
} : null;

const reais = (cents) => new Intl.NumberFormat('pt-BR', { style: 'currency', currency: 'BRL' }).format(cents / 100);

export default function AjustesDaVenda({ proposta, editor, valor, alterar, bloqueado, aoPrevia }) {
    const [previa, setPrevia] = useState(editor.financeiro);
    const [erroPrevia, setErroPrevia] = useState(editor.erro_previa ?? '');
    const [calculando, setCalculando] = useState(false);
    useEffect(() => {
        if (bloqueado) return;
        const controller = new AbortController();
        setCalculando(true);
        const timer = setTimeout(async () => {
            try {
                const response = await fetch('/agente/revisar?previa=1', { method: 'POST', credentials: 'same-origin', signal: controller.signal,
                    headers: { 'Content-Type': 'application/json', Accept: 'application/json', 'X-CSRF-TOKEN': document.querySelector('meta[name="csrf-token"]')?.content ?? '' },
                    body: JSON.stringify({ proposta, valores: valor }) });
                const data = await response.json();
                if (!controller.signal.aborted) aoPrevia?.(data.formulario);
                const edicao = data.formulario?.edicao_venda;
                if (!response.ok || !edicao) throw new Error(data.formulario?.erro || data.mensagem || 'Confira os campos para calcular a prévia.');
                if (!controller.signal.aborted) { setPrevia(edicao.financeiro); setErroPrevia(edicao.erro_previa ?? ''); }
            } catch (e) {
                if (!controller.signal.aborted) setErroPrevia(e.message);
            } finally {
                if (!controller.signal.aborted) setCalculando(false);
            }
        }, 350);
        return () => { clearTimeout(timer); controller.abort(); };
    }, [valor, proposta, bloqueado]);
    const linha = (i, dados) => alterar({ ...valor, ajustes: valor.ajustes.map((a, j) => j === i ? { ...a, ...dados } : a) });
    const centavos = (txt) => Math.round(Number(String(txt).replace(',', '.')) * 100);
    return <fieldset className="card-campos" disabled={bloqueado} style={{ minWidth: 0 }}>
        <legend>Preço e descontos</legend>
        <p>Mudar o preço de um item, dar desconto acima de 10% numa linha ou qualquer desconto geral exige o PIN de um supervisor ou do dono. O desconto geral só incide nas linhas sem ajuste.</p>
        {editor.linhas.map((item, i) => {
            const a = valor.ajustes[i];
            const mudouPreco = a.preco !== '' && centavos(a.preco) !== item.preco_catalogo_centavos; // vazio = preço do catálogo (nunca manda o de quando o card abriu)
            return <div className="campo" key={item.catalogo_item_id} style={{ minWidth: 0 }}>
                <strong>{item.descricao} × {item.quantidade}</strong>
                <label>Preço unitário de {item.descricao} (R$)
                    <input inputMode="decimal" maxLength={12} pattern="[0-9]+([,.][0-9]{1,2})?" placeholder={(item.preco_catalogo_centavos / 100).toFixed(2).replace('.', ',')} value={a.preco} onChange={e => linha(i, { preco: e.target.value, ...(e.target.value !== '' ? { desc_valor: '', desc_motivo: '' } : {}) })} />
                </label>
                {mudouPreco && <label>Motivo da mudança de preço de {item.descricao} (exige PIN)
                    <input required maxLength={200} value={a.preco_motivo} onChange={e => linha(i, { preco_motivo: e.target.value })} />
                </label>}
                {item.aceita_desconto && !mudouPreco && <>
                    <label>Tipo do desconto de {item.descricao}<select aria-label={`Tipo do desconto de ${item.descricao}`} value={a.desc_tipo} onChange={e => linha(i, { desc_tipo: e.target.value })}>
                        <option value="reais">R$</option><option value="percentual">%</option></select></label>
                    <label>Desconto de {item.descricao}
                        <input inputMode="decimal" maxLength={12} pattern="[0-9]+([,.][0-9]{1,2})?" value={a.desc_valor} onChange={e => linha(i, { desc_valor: e.target.value })} />
                    </label>
                    {/[1-9]/.test(a.desc_valor) && <label>Motivo do desconto de {item.descricao} (acima de 10% exige PIN)
                        <input required maxLength={200} value={a.desc_motivo} onChange={e => linha(i, { desc_motivo: e.target.value })} />
                    </label>}
                </>}
                {!item.aceita_desconto && <span>Este item não aceita desconto.</span>}
            </div>;
        })}
        <label className="campo">Tipo do desconto geral<select aria-label="Tipo do desconto geral" value={valor.desconto_tipo} onChange={e => alterar({ ...valor, desconto_tipo: e.target.value })}>
            <option value="reais">R$</option><option value="percentual">%</option></select></label>
        <label className="campo">Desconto geral (exige PIN)
            <input inputMode="decimal" maxLength={12} pattern="[0-9]+([,.][0-9]{1,2})?" value={valor.desconto_valor} onChange={e => alterar({ ...valor, desconto_valor: e.target.value })} />
        </label>
        {/[1-9]/.test(valor.desconto_valor) && <label className="campo">Motivo do desconto geral
            <input required maxLength={200} value={valor.desconto_motivo} onChange={e => alterar({ ...valor, desconto_motivo: e.target.value })} />
        </label>}
        <div aria-live="polite" aria-label="Prévia financeira">
            {calculando ? <p>Atualizando prévia…</p> : erroPrevia ? <p role="alert">{erroPrevia}</p> : previa && <>
                <p>Valor bruto: {reais(previa.bruto_centavos)}</p>
                {previa.desconto_linhas_centavos > 0 && <p>Descontos nas linhas: {reais(previa.desconto_linhas_centavos)}</p>}
                <p>Desconto geral: {reais(previa.desconto_centavos)}</p><p>Total líquido: {reais(previa.total_centavos)}</p>
            </>}
        </div>
    </fieldset>;
}
