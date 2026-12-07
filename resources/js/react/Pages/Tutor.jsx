import { router } from '@inertiajs/react';
import { useState } from 'react';
import Workspace from '../Layouts/Workspace';
import VoltarFicha from '../Components/VoltarFicha';
import Confirmacao from '../Components/Confirmacao';
import Aviso from '../Components/ui/Aviso';
import Botao from '../Components/ui/Botao';
import CaixaCarregando from '../Components/ui/CaixaCarregando';
import usarCartao from '../Components/usarCartao';

const ESPECIES = { cao: 'Cão', gato: 'Gato', ave: 'Ave', roedor: 'Roedor', reptil: 'Réptil', outro: 'Outro' };
const v = (x) => (x ? x : '—');

// Ficha do tutor (só leitura). O cadastro continua nos cards: "Editar o cadastro" abre o card de revisão.
export default function Tutor({ tutor, pets, podeEditar }) {
    const { cartao, abrindo, ocupado, setOcupado, erro, trava, abrir } = usarCartao();
    const [aviso, setAviso] = useState('');
    const aoMensagem = (texto) => { setAviso(texto); router.reload(); };

    return <Workspace titulo="Ficha do tutor">
        <header className="page-header cad-cabecalho ficha-cabecalho">
            <p className="eyebrow">Ficha do tutor</p>
            <h1>{tutor.nome}</h1>
            <p className="intro">Tutor #{tutor.id}</p>
            <div className="cad-novo ficha-acoes"><VoltarFicha padrao="/cadastros?cadastro=tutores" />
                {podeEditar && <Botao disabled={ocupado} onClick={() => abrir('atualizar_tutor', { id: tutor.id })}>Editar o cadastro</Botao>}
            </div>
        </header>
        {erro && <Aviso tipo="erro" role="alert">{erro}</Aviso>}
        {aviso && <Aviso tipo="info" role="status">{aviso}</Aviso>}
        {abrindo && <CaixaCarregando texto="Abrindo o formulário…" />}
        {cartao && <Confirmacao key={cartao.proposta} proposta={cartao} adicionar={aoMensagem} trava={trava} ocupado={ocupado} definirOcupado={setOcupado}
            abrirFormulario={(tool, id) => abrir(tool, { id })} />}

            <section className="bloco" aria-labelledby="titulo-contato">
                <h2 id="titulo-contato">Contato</h2>
                <dl className="ficha contato-tutor">
                    <div><dt>Telefone</dt><dd className="mono">{v(tutor.telefone)}</dd></div>
                    <div><dt>E-mail</dt><dd>{v(tutor.email)}</dd></div>
                    <div><dt>Endereço</dt><dd>{v(tutor.endereco)}</dd></div>
                </dl>
            </section>

        {pets !== null && <section className="bloco" aria-labelledby="titulo-pets">
            <h2 id="titulo-pets">Pets vinculados <span className="cad-conta">({pets.length})</span></h2>
            {pets.length === 0 ? <p className="vazio">Nenhum pet cadastrado.</p>
                : <ul className="pets-do-tutor vinculos-tutor" role="list">{pets.map((p) => <li key={p.id}>
                    <a href={`/pets/${p.id}`}>{p.nome}</a>
                    <span>{ESPECIES[p.especie] ?? v(p.especie)} · Raça: {v(p.raca)}</span>
                </li>)}</ul>}
        </section>}
    </Workspace>;
}
