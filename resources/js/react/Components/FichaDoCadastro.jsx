import { useEffect, useRef, useState } from 'react';
import Aviso from './ui/Aviso';
import Botao from './ui/Botao';
import { pedir } from './usarCartao';
import { gravarCadastro } from './cadastroApi';

// 29/11: consulta de UM pet (ou UM tutor) no chat: em vez da tabela, o cadastro de verdade (datas, alertas, observações, agenda, contas)
// com os botões do CRUD. Os dados vêm do servidor a cada abertura (nunca de uma cópia velha da conversa); toda gravação abre o card de sempre.
const ESPECIES = { cao: 'Cão', gato: 'Gato', ave: 'Ave', roedor: 'Roedor', reptil: 'Réptil', outro: 'Outro' };
const SEXOS = { macho: 'Macho', femea: 'Fêmea' };
const SELOS = { agendado: 'Agendado', confirmado: 'Confirmado', realizado: 'Realizado', cancelado: 'Cancelado', faltou: 'Faltou',
    aberta: 'Aberta', fechada: 'A receber', paga: 'Paga', cancelada: 'Cancelada' };
const LIMITE = 5;
const v = (x) => (x ? x : '—');
const dataBr = (iso) => (iso ? iso.split('-').reverse().join('/') : null);
const peso = (g) => (g == null ? null : g >= 1000 ? `${(g / 1000).toLocaleString('pt-BR', { maximumFractionDigits: 2 })} kg` : `${g} g`);

function Dados({ itens }) {
    return <dl className="ficha-chat__dados">{itens.filter(([, valor]) => valor).map(([rotulo, valor]) => <div key={rotulo}><dt>{rotulo}</dt><dd>{valor}</dd></div>)}</dl>;
}

function Lista({ titulo, itens, colunas, vazio }) {
    const [todos, setTodos] = useState(false);
    if (itens === null || itens === undefined) return null;
    const visiveis = todos ? itens : itens.slice(0, LIMITE);
    return <details className="ficha-chat__secao" open={itens.length > 0 && itens.length <= LIMITE ? true : undefined}>
        <summary><span>{titulo}</span><span className="ficha-chat__conta">{itens.length}</span></summary>
        {itens.length === 0 ? <p className="vazio">{vazio}</p> : <div className="tabela-rolagem" tabIndex={0} role="region" aria-label={titulo}>
            <table><thead><tr>{colunas.map(([, rotulo]) => <th key={rotulo} scope="col">{rotulo}</th>)}</tr></thead>
                <tbody>{visiveis.map((i) => <tr key={i.id}>{colunas.map(([chave, rotulo]) => <td key={rotulo} data-rotulo={rotulo}>{chave === 'status' ? (SELOS[i.status] ?? i.status) : v(i[chave])}</td>)}</tr>)}</tbody></table>
        </div>}
        {!todos && itens.length > LIMITE && <p><Botao variante="fantasma" onClick={() => setTodos(true)}>Mostrando {LIMITE} de {itens.length}. Ver todos</Botao></p>}
    </details>;
}

export default function FichaDoCadastro({ tipo, id, ocupado, abrirFormulario }) {
    const [dados, setDados] = useState(null);
    const [erro, setErro] = useState('');
    const [rodada, setRodada] = useState(0);

    const [sumiu, setSumiu] = useState(false);
    const [recusa, setRecusa] = useState('');
    const [excluindo, setExcluindo] = useState(false);
    // 08/12: excluir é direto (segurar já confirma), pelo mesmo caminho do card.
    async function excluir(tool, alvo) {
        setExcluindo(true);
        setRecusa('');
        const feito = await gravarCadastro(tool, alvo);
        setExcluindo(false);
        if (!feito.ok) { setRecusa(feito.mensagem); return; }
        setSumiu(true);
        // As outras fichas abertas no chat (a do tutor, por exemplo) se leem de novo.
        window.dispatchEvent(new CustomEvent('sentinel:cartao-encerrado', { detail: { tool, id: alvo } }));
    }
    const tutorDoPet = useRef(null);
    useEffect(() => {
        let vivo = true;
        setErro('');
        setRecusa('');
        pedir(tipo === 'pet' ? `/pets/${id}/ficha` : `/clientes/dados?cliente=${id}`)
            .then((d) => { if (vivo) { tutorDoPet.current = d.tutor?.id ?? null; setDados(d); setSumiu(false); } })
            // 404 depois de já ter aberto: o cadastro foi excluído (ou saiu da lixeira), não é falha da tela.
            .catch((e) => { if (!vivo) return; if (e.status === 404 && tutorDoPet.current !== undefined && dadosRef.current) setSumiu(true); else setErro(e.message); });
        return () => { vivo = false; };
    }, [tipo, id, rodada]);
    const dadosRef = useRef(null);
    dadosRef.current = dados;

    // Depois que um card termina, o cadastro se lê de novo SÓ se o card era deste pet/cliente (a ficha nunca fica com o valor antigo, e um
    // card de agendamento ou de outro cadastro não gera leitura nem linha de auditoria à toa).
    useEffect(() => {
        const reler = (e) => {
            const { tool, id: alvo, tutor_id: tutorAlvo } = e.detail ?? {};
            const nosPets = ['atualizar_pet', 'arquivar_pet', 'reativar_pet', 'excluir_pet'];
            const nosTutores = ['atualizar_tutor', 'excluir_tutor'];
            const meu = tipo === 'pet'
                ? (nosPets.includes(tool) && alvo === id) || (nosTutores.includes(tool) && alvo === tutorDoPet.current) || (tool === 'criar_pet' && tutorAlvo === tutorDoPet.current)
                : (nosTutores.includes(tool) && alvo === id) || (tool === 'criar_pet' && tutorAlvo === id) || nosPets.includes(tool) || tool === 'cadastrar_cliente_com_pets';
            if (meu) setRodada((n) => n + 1);
        };
        window.addEventListener('sentinel:cartao-encerrado', reler);
        return () => window.removeEventListener('sentinel:cartao-encerrado', reler);
    }, [tipo, id]);

    if (sumiu) return <Aviso tipo="info" role="status">Este cadastro não existe mais (foi excluído). Se foi engano, o dono restaura pela Lixeira.</Aviso>;
    if (erro) return <Aviso tipo="erro" role="alert">{erro}</Aviso>;
    if (!dados) return <p className="campo-info" role="status">Abrindo o cadastro…</p>;

    if (tipo === 'pet') {
        const { pet, tutor, pode = {} } = dados;
        return <article className="ficha-chat" aria-label={`Cadastro de ${pet.nome}`}>
            <header className="ficha-chat__topo">
                <div>
                    <p className="eyebrow">Cadastro do pet</p>
                    <h2>{pet.nome} {pet.arquivado && <span className="etiqueta-arquivado">Arquivado</span>}</h2>
                    <p className="ficha-chat__sub">{[ESPECIES[pet.especie] ?? pet.especie, pet.raca].filter(Boolean).join(' · ')}</p>
                </div>
                <div className="ficha-chat__acoes">
                    {pode.atualizar_pet && !pet.arquivado && <Botao variante="primario" disabled={ocupado} onClick={() => abrirFormulario('atualizar_pet', pet.id)}>Editar pet</Botao>}
                    {tutor && pode.atualizar_tutor && <Botao variante="secundario" disabled={ocupado} onClick={() => abrirFormulario('atualizar_tutor', tutor.id)}>Editar cliente</Botao>}
                    {tutor && pode.criar_pet && <Botao variante="secundario" disabled={ocupado} onClick={() => abrirFormulario('criar_pet', null, tutor.id)}>Adicionar pet</Botao>}
                    {!pet.arquivado && pode.arquivar_pet && <Botao variante="fantasma" disabled={ocupado} onClick={() => abrirFormulario('arquivar_pet', pet.id)}>Arquivar</Botao>}
                    {pet.arquivado && pode.reativar_pet && <Botao variante="secundario" disabled={ocupado} onClick={() => abrirFormulario('reativar_pet', pet.id)}>Reativar</Botao>}
                    {pode.excluir_pet && <Botao variante="perigo" segurar disabled={ocupado || excluindo} bloqueado={dados.impedimento_excluir} onClick={() => excluir('excluir_pet', pet.id)}>Segure para excluir o pet</Botao>}
                </div>
            </header>
            <section className="ficha-chat__pet" aria-label="Dados do pet">
                <h3>Dados do pet</h3>
                <Dados itens={[['Sexo', SEXOS[pet.sexo]], ['Nascimento', pet.nascimento], ['Peso', pet.peso], ['Microchip', pet.microchip], ['Observações', pet.observacoes]]} />
            </section>
            {recusa && <Aviso tipo="erro" role="alert">{recusa}</Aviso>}
            {pet.alertas && <Aviso tipo="atencao" titulo="Atenção:">{pet.alertas}</Aviso>}
            {tutor && <section className="ficha-chat__tutor" aria-label="Tutor">
                <h3>Tutor</h3>
                <Dados itens={[['Nome', tutor.nome], ['Telefone', tutor.telefone], ['E-mail', tutor.email], ['Endereço', tutor.endereco]]} />
            </section>}
            <Lista titulo="Agendamentos" itens={dados.agendamentos} vazio="Nenhum agendamento."
                colunas={[['horario', 'Horário'], ['servico', 'Serviço'], ['profissional', 'Profissional'], ['status', 'Situação']]} />
            <Lista titulo="Cobranças" itens={dados.cobrancas} vazio="Nenhuma cobrança."
                colunas={[['id', 'Nº'], ['servico', 'Serviço'], ['total', 'Total'], ['liquido', 'Líquido'], ['status', 'Situação']]} />
            <Lista titulo="Vendas ligadas ao pet" itens={dados.vendas} vazio="Nenhuma venda."
                colunas={[['id', 'Nº'], ['data', 'Data'], ['total', 'Total'], ['liquido', 'Líquido'], ['status', 'Situação']]} />
            <p className="ficha-chat__rodape">
                <a className="botao" href={`/pets/${pet.id}`}>Abrir a ficha completa{dados.podeAtender ? ' e o prontuário' : ''}</a>
                {tutor && <a className="botao" href={`/clientes?cliente=${tutor.id}&pet=${pet.id}`}>Abrir em Clientes</a>}
            </p>
        </article>;
    }

    const { cliente, pode = {} } = dados;
    const ativos = cliente.pets.filter((p) => !p.arquivado);
    return <article className="ficha-chat" aria-label={`Cadastro de ${cliente.nome}`}>
        <header className="ficha-chat__topo">
            <div>
                <p className="eyebrow">Cadastro do cliente</p>
                <h2>{cliente.nome}</h2>
            </div>
            <div className="ficha-chat__acoes">
                {pode.atualizar_tutor && <Botao variante="primario" disabled={ocupado} onClick={() => abrirFormulario('atualizar_tutor', cliente.id)}>Editar cliente</Botao>}
                {pode.criar_pet && <Botao variante="secundario" disabled={ocupado} onClick={() => abrirFormulario('criar_pet', null, cliente.id)}>Adicionar pet</Botao>}
                {pode.excluir_tutor && <Botao variante="perigo" segurar disabled={ocupado || excluindo} bloqueado={cliente.impedimento_excluir} onClick={() => excluir('excluir_tutor', cliente.id)}>Segure para excluir o cliente</Botao>}
            </div>
        </header>
        {recusa && <Aviso tipo="erro" role="alert">{recusa}</Aviso>}
        <Dados itens={[['Documento', cliente.documento], ['Telefone', cliente.telefone], ['E-mail', cliente.email], ['Endereço', cliente.endereco]]} />
        <section className="ficha-chat__tutor" aria-label="Pets do cliente">
            <h3>Pets ({ativos.length})</h3>
            {ativos.length === 0 ? <p className="vazio">Este cliente não tem pets ativos.</p>
                : <ul className="ficha-chat__pets" role="list">{ativos.map((p) => <li key={p.id}>
                    <span><strong>{p.nome}</strong> · {[ESPECIES[p.especie] ?? p.especie, p.raca, peso(p.peso_gramas), dataBr(p.data_nascimento)].filter(Boolean).join(' · ')}
                        {p.alertas && <em className="ficha-chat__alerta"> · Alerta: {p.alertas}</em>}</span>
                    <a className="botao" href={`/clientes?pet=${p.id}`}>Abrir cadastro</a>
                </li>)}</ul>}
        </section>
        <p className="ficha-chat__rodape"><a className="botao" href={`/clientes?cliente=${cliente.id}`}>Abrir em Clientes</a></p>
    </article>;
}
