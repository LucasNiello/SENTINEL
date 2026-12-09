import { useForm, usePage } from '@inertiajs/react';
import { useState } from 'react';
import Workspace from '../Layouts/Workspace';
import Aviso from '../Components/ui/Aviso';
import Botao from '../Components/ui/Botao';
import Combobox from '../Components/ui/Combobox';

const ESPECIES = { cao: 'Cão', gato: 'Gato', ave: 'Ave', roedor: 'Roedor', reptil: 'Réptil', outro: 'Outro' };

// 08/12: um formulário curto para quem está com o animal na mesa. O servidor cria cadastro (se faltar), encaixe e prontuário.
export default function Emergencia({ pets, servicos, especies }) {
    const { errors } = usePage().props;
    const [novo, setNovo] = useState(false);
    const [semTutor, setSemTutor] = useState(false);
    const form = useForm({ pet_id: '', pet_nome: '', especie: '', tutor_nome: '', tutor_telefone: '', servico_id: String(servicos[0]?.id ?? '') });
    const recusa = Object.values(errors ?? {})[0];
    const campo = (nome, rotulo, extra = {}) => <div className="campo">
        <label htmlFor={`em-${nome}`}>{rotulo}</label>
        <input id={`em-${nome}`} value={form.data[nome]} onChange={(e) => form.setData(nome, e.target.value)} {...extra} />
    </div>;
    function enviar(e) {
        e.preventDefault();
        form.transform((d) => (novo
            ? { ...d, pet_id: null, tutor_nome: semTutor ? '' : d.tutor_nome, tutor_telefone: semTutor ? '' : d.tutor_telefone }
            : { pet_id: d.pet_id || null, servico_id: d.servico_id }));
        form.post('/emergencia');
    }

    return <Workspace titulo="Emergência">
        <header className="page-header">
            <p className="eyebrow">Atendimento</p>
            <h1>Atendimento de emergência</h1>
            <p className="intro">Abre o encaixe e o prontuário de uma vez. A cobrança nasce quando o prontuário for assinado, e você escolhe nele o que cobrar.</p>
        </header>
        {recusa && <Aviso tipo="erro" role="alert">{recusa}</Aviso>}
        <form className="painel emergencia" onSubmit={enviar}>
            <fieldset><legend>Animal</legend>
                <label className="emergencia__opcao"><input type="checkbox" checked={novo} onChange={(e) => setNovo(e.target.checked)} /> Não está cadastrado</label>
                {novo ? <>
                    {campo('pet_nome', 'Nome do animal', { required: true, maxLength: 255 })}
                    <div className="campo"><label htmlFor="em-especie">Espécie</label>
                        <select id="em-especie" value={form.data.especie} required onChange={(e) => form.setData('especie', e.target.value)}>
                            <option value="">Escolha</option>{especies.map(v => <option key={v} value={v}>{ESPECIES[v] ?? v}</option>)}
                        </select></div>
                    <label className="emergencia__opcao"><input type="checkbox" checked={semTutor} onChange={(e) => setSemTutor(e.target.checked)} /> Tutor não identificado</label>
                    {!semTutor && <>
                        {campo('tutor_nome', 'Nome do tutor', { required: true, maxLength: 255 })}
                        {campo('tutor_telefone', 'Telefone do tutor', { inputMode: 'tel', maxLength: 20 })}
                    </>}
                </> : <div className="campo"><label htmlFor="em-pet">Pet (digite o nome do pet ou do tutor)</label>
                    <Combobox id="em-pet" value={form.data.pet_id} required opcoes={pets} aoMudar={(v) => form.setData('pet_id', v)} placeholder="Digite para buscar" /></div>}
            </fieldset>
            <div className="campo"><label htmlFor="em-servico">Consulta</label>
                <select id="em-servico" value={form.data.servico_id} required onChange={(e) => form.setData('servico_id', e.target.value)}>
                    {servicos.map(s => <option key={s.id} value={s.id}>{s.nome}</option>)}
                </select></div>
            <div><Botao type="submit" variante="primario" disabled={form.processing} carregando={form.processing}>Abrir o atendimento</Botao> <a className="botao" href="/agenda">Voltar à agenda</a></div>
        </form>
    </Workspace>;
}
