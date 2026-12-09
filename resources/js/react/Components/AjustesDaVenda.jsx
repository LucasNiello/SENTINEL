import { useEffect, useId, useState } from 'react';

// 29/11: preço editado e descontos no card de registrar venda. O servidor recalcula tudo (prévia) e decide o PIN pelos valores:
// preço diferente do catálogo, desconto individual acima de 10% ou qualquer desconto geral pedem o PIN de um supervisor ou do dono.
// 01/12: layout compacto: valor + símbolo (% ou R$) num campo só, com uma dica curta embaixo; % é o padrão. O PIN não é campo do card:
// o Confirmacao abre a janela do PIN quando precisa.
export const ajustesIniciais = (editor) => editor ? {
    ajustes: editor.linhas.map(({ catalogo_item_id }) => ({
        catalogo_item_id, preco: '', preco_motivo: '', desc_tipo: 'percentual', desc_valor: '', desc_motivo: '',
    })),
    desconto_tipo: 'percentual', desconto_valor: '', desconto_motivo: '',
} : null;

const reais = (cents) => new Intl.NumberFormat('pt-BR', { style: 'currency', currency: 'BRL' }).format(cents / 100);
const NUMERO = '[0-9]+([,.][0-9]{1,2})?';

// Equivalência na tela (só para o colaborador conferir; quem calcula de verdade é o servidor): 7 % de R$ 150,00 = R$ 10,50 e
// R$ 3,00 de R$ 150,00 = 2,00 %. Percentual com fração de centavo arredonda para baixo, como no servidor.
export function equivalencia(tipo, texto, baseCentavos) {
    const n = Number(String(texto).replace(',', '.'));
    if (!(n > 0) || !(baseCentavos > 0)) return '';
    if (tipo === 'percentual') return `= ${reais(Math.floor(baseCentavos * Math.round(n * 100) / 10000))}`;
    return `= ${(Math.round(n * 100) * 100 / baseCentavos).toLocaleString('pt-BR', { minimumFractionDigits: 2, maximumFractionDigits: 2 })} %`;
}

// Campo de digitação com a caixa de símbolo colada (só "%" ou "R$"), rótulo em cima e dica pequena embaixo.
export function ValorComTipo({ rotulo, tipo, valor, aoTipo, aoValor, dica, base = 0 }) {
    const equivale = equivalencia(tipo, valor, base);
    const id = useId();
    return <div className="valor-tipo">
        <label htmlFor={id}>{rotulo}</label>
        <span className="valor-tipo__grupo">
            <input id={id} inputMode="decimal" maxLength={12} pattern={NUMERO} value={valor} aria-describedby={`${id}-dica`} onChange={(e) => aoValor(e.target.value)} />
            <select aria-label={`Tipo: ${rotulo}`} value={tipo} onChange={(e) => aoTipo(e.target.value)}>
                <option value="percentual">%</option><option value="reais">R$</option>
            </select>
        </span>
        {equivale && <output className="valor-tipo__equivale" aria-live="polite">{equivale}</output>}
        <small id={`${id}-dica`}>{dica}</small>
    </div>;
}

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
    const digitado = (v) => /[1-9]/.test(v);
    return <fieldset className="card-campos ajustes-venda" disabled={bloqueado} style={{ minWidth: 0 }}>
        <legend>Preço e descontos</legend>
        <div className="ajustes-caixa">
        {editor.linhas.map((item, i) => {
            const a = valor.ajustes[i];
            const mudouPreco = a.preco !== '' && centavos(a.preco) !== item.preco_catalogo_centavos; // vazio = preço do catálogo (nunca manda o de quando o card abriu)
            return <div className="ajuste-item" key={item.catalogo_item_id}>
                <strong className="ajuste-item__nome">{item.descricao} × {item.quantidade}</strong>
                <div className="ajuste-item__grade">
                    <div className="valor-tipo">
                        <label>Preço unitário (R$)
                            <input aria-label={`Preço unitário de ${item.descricao} (R$)`} inputMode="decimal" maxLength={12} pattern={NUMERO} placeholder={(item.preco_catalogo_centavos / 100).toFixed(2).replace('.', ',')}
                                value={a.preco} onChange={e => linha(i, { preco: e.target.value, ...(e.target.value !== '' ? { desc_valor: '', desc_motivo: '' } : {}) })} />
                        </label>
                        <small>Vazio = preço do catálogo</small>
                    </div>
                    {item.aceita_desconto && !mudouPreco
                        ? <ValorComTipo rotulo={`Desconto de ${item.descricao}`} tipo={a.desc_tipo} valor={a.desc_valor} aoTipo={(t) => linha(i, { desc_tipo: t })} aoValor={(v) => linha(i, { desc_valor: v })}
                            base={item.preco_catalogo_centavos * item.quantidade} dica="Acima de 10% pede o PIN" />
                        : <small className="ajuste-item__nota">{mudouPreco ? 'Preço mudado: sem desconto neste item.' : 'Este item não aceita desconto.'}</small>}
                    {mudouPreco && <div className="valor-tipo ajuste-item__motivo"><label>Motivo da mudança de preço
                        <input required maxLength={200} aria-label={`Motivo da mudança de preço de ${item.descricao}`} value={a.preco_motivo} onChange={e => linha(i, { preco_motivo: e.target.value })} /></label>
                        <small>Mudar o preço pede o PIN</small></div>}
                    {!mudouPreco && item.aceita_desconto && digitado(a.desc_valor) && <div className="valor-tipo ajuste-item__motivo"><label>Motivo do desconto
                        <input required maxLength={200} aria-label={`Motivo do desconto de ${item.descricao}`} value={a.desc_motivo} onChange={e => linha(i, { desc_motivo: e.target.value })} /></label>
                        <small>Até 200 caracteres</small></div>}
                </div>
            </div>;
        })}
        <div className="ajuste-item ajuste-item--geral">
            <strong className="ajuste-item__nome">Venda toda</strong>
            <div className="ajuste-item__grade">
                <ValorComTipo rotulo="Desconto geral" tipo={valor.desconto_tipo} valor={valor.desconto_valor} aoTipo={(t) => alterar({ ...valor, desconto_tipo: t })} aoValor={(v) => alterar({ ...valor, desconto_valor: v })}
                    base={editor.linhas.reduce((soma, item, i) => soma + (item.aceita_desconto && valor.ajustes[i].preco === '' && !digitado(valor.ajustes[i].desc_valor) ? item.preco_catalogo_centavos * item.quantidade : 0), 0)}
                    dica="Pede o PIN · vale nas linhas sem ajuste" />
                {digitado(valor.desconto_valor) && <div className="valor-tipo ajuste-item__motivo"><label>Motivo do desconto geral
                    <input required maxLength={200} value={valor.desconto_motivo} onChange={e => alterar({ ...valor, desconto_motivo: e.target.value })} /></label>
                    <small>Até 200 caracteres</small></div>}
            </div>
        </div>
        </div>
        <div className="ajustes-previa" aria-live="polite" aria-label="Prévia financeira">
            {calculando ? <p>Atualizando prévia…</p> : erroPrevia ? <p role="alert">{erroPrevia}</p> : previa && <>
                <span>Bruto {reais(previa.bruto_centavos)}</span>
                {previa.desconto_linhas_centavos > 0 && <span>Desc. linhas {reais(previa.desconto_linhas_centavos)}</span>}
                <span>Desc. geral {reais(previa.desconto_centavos)}</span>
                <strong>Total {reais(previa.total_centavos)}</strong>
            </>}
        </div>
    </fieldset>;
}
