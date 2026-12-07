import { useId } from 'react';
import Campo from './ui/Campo';

// Campos das fichas de cliente (tutor) e de pet. Só desenham o formulário: o servidor continua sendo quem valida (mesmas regras do
// TutorRequest e do PetRequest) e devolve a frase de cada campo que errou.
const sim = (...itens) => itens.map(([valor, rotulo]) => ({ valor, rotulo }));

export const CAMPOS_TUTOR = [
    { nome: 'nome', rotulo: 'Nome', obrigatorio: true, max: 255 },
    { nome: 'tipo_pessoa', rotulo: 'Tipo de pessoa', tipo: 'select', opcoes: sim(['', 'Não informado'], ['fisica', 'Pessoa física'], ['juridica', 'Pessoa jurídica']) },
    { nome: 'documento', rotulo: 'Documento (CPF ou CNPJ)', max: 32 },
    { nome: 'email', rotulo: 'E-mail', tipo: 'email', max: 255 },
    { nome: 'telefone', rotulo: 'Telefone', tipo: 'tel', max: 20 },
    { nome: 'endereco', rotulo: 'Endereço', max: 255 },
];

export const CAMPOS_PET = [
    { nome: 'nome', rotulo: 'Nome', obrigatorio: true, max: 255 },
    { nome: 'especie', rotulo: 'Espécie', obrigatorio: true, tipo: 'select',
        opcoes: sim(['cao', 'Cão'], ['gato', 'Gato'], ['ave', 'Ave'], ['roedor', 'Roedor'], ['reptil', 'Réptil'], ['outro', 'Outro']) },
    { nome: 'raca', rotulo: 'Raça', max: 255 },
    { nome: 'sexo', rotulo: 'Sexo', tipo: 'select', opcoes: sim(['', 'Não informado'], ['macho', 'Macho'], ['femea', 'Fêmea']) },
    { nome: 'data_nascimento', rotulo: 'Nascimento', tipo: 'date' },
    { nome: 'peso_gramas', rotulo: 'Peso (em gramas)', tipo: 'number', min: 0, max: 500000 },
    { nome: 'microchip', rotulo: 'Microchip', max: 32 },
    { nome: 'alertas', rotulo: 'Alertas', tipo: 'textarea', max: 500, largo: true },
    { nome: 'observacoes', rotulo: 'Observações', tipo: 'textarea', max: 500, largo: true },
];

/** O valor do campo como texto (o que o servidor guardou), para comparar com o que a pessoa digitou. */
export const comoTexto = (valor) => (valor === null || valor === undefined ? '' : String(valor));

/** Só o que foi alterado em relação ao cadastro, campo a campo (texto contra texto). */
export function alteracoes(campos, original, edicao) {
    return Object.fromEntries(campos.filter((c) => edicao && Object.hasOwn(edicao, c.nome) && comoTexto(edicao[c.nome]) !== comoTexto(original[c.nome]))
        .map((c) => [c.nome, edicao[c.nome]]));
}

/**
 * Campos de uma ficha. `original` é o cadastro como está gravado; `edicao`, o que a pessoa já mudou (só os campos mudados);
 * `erros`, a frase do servidor por campo. Mudar um campo avisa `aoMudar(nome, valor)`; a ficha-mãe guarda e decide quando salvar.
 */
export default function CamposFicha({ campos, original, edicao, erros = {}, aoMudar, bloqueado = false }) {
    const prefixo = useId();
    return <div className="ficha-campos">
        {campos.map((campo) => {
            const id = `${prefixo}-${campo.nome}`;
            const valor = edicao && Object.hasOwn(edicao, campo.nome) ? edicao[campo.nome] : comoTexto(original[campo.nome]);
            const comum = { id, name: campo.nome, value: valor, disabled: bloqueado, 'aria-invalid': erros[campo.nome] ? true : undefined,
                'aria-describedby': `${id}-info`, onChange: (e) => aoMudar(campo.nome, e.target.value) };
            let controle;
            if (campo.tipo === 'select') {
                controle = <select {...comum}>{(campo.opcoes ?? []).map((o) => <option key={o.valor} value={o.valor}>{o.rotulo}</option>)}</select>;
            } else if (campo.tipo === 'textarea') {
                controle = <textarea {...comum} rows={3} maxLength={campo.max} />;
            } else {
                controle = <input {...comum} type={campo.tipo ?? 'text'} maxLength={campo.max} min={campo.min} max={campo.tipo === 'number' ? campo.max : undefined}
                    inputMode={campo.tipo === 'number' ? 'numeric' : campo.tipo === 'tel' ? 'tel' : undefined} autoComplete="off" />;
            }
            return <Campo key={campo.nome} id={id} rotulo={campo.rotulo} obrigatorio={!!campo.obrigatorio} erro={erros[campo.nome]}
                className={campo.largo ? 'campo--largo' : ''}>{controle}</Campo>;
        })}
    </div>;
}
