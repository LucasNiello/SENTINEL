import { csrf } from './usarCartao';

async function post(url, corpo) {
    const resposta = await fetch(url, {
        method: 'POST', credentials: 'same-origin', cache: 'no-store',
        headers: { 'Content-Type': 'application/json', Accept: 'application/json', 'X-CSRF-TOKEN': csrf() },
        body: JSON.stringify(corpo),
    }).catch(() => null);
    if (resposta && (resposta.status === 401 || resposta.status === 419)) window.location.assign('/login');
    const dados = resposta ? await resposta.json().catch(() => null) : null;
    return { ok: !!resposta && resposta.ok, status: resposta?.status, dados: dados ?? {} };
}

const SEM_RESPOSTA = 'Não foi possível concluir. A ação pode ter sido processada; confira a situação antes de tentar de novo.';

/**
 * Grava um cadastro pelo MESMO caminho do card do agente (permissão, tenant, validação, PIN e auditoria são do servidor):
 * abre a proposta (/agente/formulario) e confirma em um passo (/agente/confirmar {proposta, valores}), na mesma ação.
 * A proposta só nasce aqui, na hora de salvar: abrir uma ficha não deixa card pendurado no chat. Se a confirmação for
 * recusada e a proposta seguir aberta, ela é cancelada na hora (nada foi gravado), para não voltar como card ao recarregar.
 *
 * @returns {Promise<{ok: boolean, mensagem: string, erros: Record<string, string>}>} `erros` por campo, quando o servidor aponta.
 */
export async function gravarCadastro(tool, id, valores = {}, versaoVista = null) {
    const aberto = await post('/agente/formulario', { tool, ...(id ? { id } : {}), ...(versaoVista ? { versao_vista: versaoVista } : {}) });
    const proposta = aberto.dados?.proposta;
    if (!aberto.ok || aberto.dados?.tipo !== 'confirmacao_pendente' || typeof proposta !== 'string') {
        return { ok: false, mensagem: aberto.dados?.mensagem || (aberto.status ? 'Não foi possível abrir o cadastro. Nada foi gravado.' : SEM_RESPOSTA), erros: {} };
    }

    const feito = await post('/agente/confirmar', { proposta, valores });
    if (feito.ok && feito.dados?.tipo === 'resultado_escrita') {
        return { ok: true, mensagem: feito.dados.mensagem || 'Salvo.', erros: {} };
    }

    // Recusa: o que for erro de campo volta apontando o campo; a proposta, se seguiu aberta, é cancelada.
    const erros = Object.fromEntries((feito.dados?.formulario?.campos ?? []).filter((campo) => campo.erro).map((campo) => [campo.nome, campo.erro]));
    if (feito.status) await post('/agente/cancelar', { proposta });
    return {
        ok: false,
        mensagem: feito.dados?.formulario?.erro || feito.dados?.mensagem || (feito.status ? 'Não foi possível salvar. Nada foi gravado.' : SEM_RESPOSTA),
        erros,
    };
}
