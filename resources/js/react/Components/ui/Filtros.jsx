import { useState } from 'react';
import Botao from './Botao';

// 08/12: barra de filtros das listas. Cada tela só descreve os campos:
// { nome, rotulo, tipo: 'busca' | 'lista' | 'data', opcoes: { valor: texto }, todos: 'Todas', dica }
// `valores` é o que está aplicado; `aoAplicar` recebe só os campos preenchidos.
export default function Filtros({ campos, valores, aoAplicar, ocupado = false }) {
    const [rascunho, setRascunho] = useState(() => Object.fromEntries(campos.map(c => [c.nome, valores[c.nome] ?? ''])));
    const preenchidos = (v) => Object.fromEntries(Object.entries(v).map(([k, t]) => [k, t.trim()]).filter(([, t]) => t !== ''));
    const temFiltro = campos.some(c => valores[c.nome]);
    const ligar = (nome) => ({ id: `filtro-${nome}`, name: nome, value: rascunho[nome], onChange: (e) => setRascunho({ ...rascunho, [nome]: e.target.value }) });

    return <form className="painel cad-filtros lista-filtros" aria-label="Filtros" onSubmit={(e) => { e.preventDefault(); aoAplicar(preenchidos(rascunho)); }}>
        {campos.map(c => <div className={`campo lista-filtros__${c.tipo}`} key={c.nome}>
            <label htmlFor={`filtro-${c.nome}`}>{c.rotulo}</label>
            {c.tipo === 'lista'
                ? <select {...ligar(c.nome)}>
                    <option value="">{c.todos ?? 'Todos'}</option>
                    {Object.entries(c.opcoes).map(([v, t]) => <option key={v} value={v}>{t}</option>)}
                </select>
                : <input {...ligar(c.nome)} type={c.tipo === 'data' ? 'date' : 'search'} maxLength={c.tipo === 'busca' ? 100 : undefined} placeholder={c.dica} />}
        </div>)}
        <div className="lista-filtros__acoes">
            <Botao type="submit" variante="primario" disabled={ocupado}>Filtrar</Botao>
            {temFiltro && <Botao disabled={ocupado} onClick={() => aoAplicar({})}>Limpar</Botao>}
        </div>
    </form>;
}
