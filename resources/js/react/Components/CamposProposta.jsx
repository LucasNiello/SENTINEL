import { useId } from 'react';
import Campo from './ui/Campo';
import Combobox from './ui/Combobox';

export const valoresIniciais = (campos) => Object.fromEntries(campos.map((c) => [c.nome, c.sensivel ? '' : String(c.valor ?? '')]));

export function condicoesCampo(campo, valores) {
    const condicoes = (campo.condicoes ?? []).filter((c) => String(valores[c.campo] ?? '') === String(c.valor));
    return { proibido: condicoes.some((c) => c.efeito === 'proibido'),
        obrigatorio: campo.obrigatorio || condicoes.some((c) => c.efeito === 'obrigatorio') };
}

export function coletarValores(campos, valores) {
    return Object.fromEntries(campos.flatMap((campo) => {
        const valor = valores[campo.nome] ?? '';
        if (condicoesCampo(campo, valores).proibido) return [[campo.nome, '']];
        return campo.sensivel && valor === '' ? [] : [[campo.nome, valor]];
    }));
}

export default function CamposProposta({ campos, valores, alterar, bloqueado }) {
    const prefixo = useId();
    // 01/12: tutor e pet andam juntos. Escolhido o dono, a lista de pets mostra só os dele (nenhum id fica trocado entre nomes iguais);
    // escolhido o pet, o dono é preenchido; trocar o dono limpa um pet que não é dele; dono com um pet só já traz o pet.
    const petsDoCampo = campos.find((c) => c.nome === 'pet_id')?.opcoes ?? [];
    const ligados = campos.some((c) => c.nome === 'tutor_id') && petsDoCampo.some((o) => o.tutor_id != null);
    const alterarLigado = (nome, valor) => {
        if (!ligados || !['tutor_id', 'pet_id'].includes(nome)) return alterar(nome, valor);
        if (nome === 'pet_id') {
            const pet = petsDoCampo.find((o) => String(o.valor) === String(valor));
            if (pet) alterar('tutor_id', String(pet.tutor_id));
            return alterar('pet_id', valor);
        }
        alterar('tutor_id', valor);
        const doDono = petsDoCampo.filter((o) => String(o.tutor_id) === String(valor));
        const atual = String(valores.pet_id ?? '');
        if (valor === '' || (atual !== '' && !doDono.some((o) => String(o.valor) === atual))) alterar('pet_id', '');
        if (valor !== '' && doDono.length === 1 && (atual === '' || !doDono.some((o) => String(o.valor) === atual))) alterar('pet_id', String(doDono[0].valor));
        return undefined;
    };
    const opcoesDe = (campo) => (campo.opcoes ?? [])
        .filter((o) => !(ligados && campo.nome === 'pet_id' && String(valores.tutor_id ?? '') !== '') || String(o.tutor_id) === String(valores.tutor_id))
        .map((o) => ({ valor: String(o.valor), rotulo: o.rotulo }));    return <fieldset className="card-campos" disabled={bloqueado}>
        {campos.map((campo) => {
            const { proibido, obrigatorio } = condicoesCampo(campo, valores);
            const id = `${prefixo}-${campo.nome}`;
            const props = { id, name: campo.nome, value: valores[campo.nome] ?? '', disabled: proibido,
                required: !!obrigatorio && !(campo.sensivel && campo.informado),
                'aria-invalid': campo.erro ? true : undefined, 'aria-describedby': `${id}-info`,
                onChange: (e) => alterar(campo.nome, e.target.value) };
            // O erro fica só no campo (sem role="alert": o resumo do card é o único alerta e leva até aqui).
            return <Campo key={campo.nome} id={id} rotulo={campo.rotulo || campo.nome} obrigatorio={!!obrigatorio} erro={campo.erro} hidden={proibido}
                info={<>
                    {campo.sensivel && <p className="campo-info">{campo.informado ? `Informado${campo.valor ? `: ${campo.valor}` : ''}. Deixe em branco para manter.` : 'Não informado.'}</p>}
                    {campo.tipo === 'numero' && <p className="campo-info">{campo.inteiro ? 'Informe um número inteiro.' : 'Use ponto nos centavos (ex.: 4567.89).'}{campo.min != null && ` Mínimo: ${campo.min}.`}{campo.max != null && ` Máximo: ${campo.max}.`}</p>}
                </>}>
                {['opcoes', 'referencia'].includes(campo.tipo)
                    ? <Combobox id={id} name={campo.nome} value={valores[campo.nome] ?? ''} opcoes={opcoesDe(campo)}
                        aoMudar={(valor) => alterarLigado(campo.nome, valor)} required={props.required} disabled={proibido} invalido={!!campo.erro} descrito={props['aria-describedby']} />
                    : <input {...props} type={{ email: 'email', data: 'date' }[campo.tipo] || 'text'}
                        inputMode={campo.tipo === 'numero' ? campo.inteiro ? 'numeric' : 'decimal' : undefined}
                        minLength={campo.tipo === 'numero' ? undefined : campo.min}
                        maxLength={campo.tipo === 'numero' ? undefined : campo.max} />}
            </Campo>;
        })}
    </fieldset>;
}
