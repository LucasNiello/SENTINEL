import { useState } from 'react';
import { Controle } from './AcoesCadastro';
import Botao from './ui/Botao';
import Toast from './ui/Toast';
import { csrf, pedir } from './usarCartao';

// Ações de uma despesa na Lixeira: restaurar é um clique; apagar de vez é segurar até o fim. Sem senha (decisão de 08/12).
export default function AcoesDespesa({ linha, ocupado, aoFeito, aoErro }) {
    const [enviando, setEnviando] = useState(false);
    const [soltou, setSoltou] = useState(false);
    async function enviar(acao) {
        setEnviando(true);
        try {
            const dados = await pedir(`/despesas/${linha.id}/${acao}`, { method: 'POST', headers: { Accept: 'application/json', 'X-CSRF-TOKEN': csrf() } });
            aoFeito(dados?.mensagem ?? 'Feito.');
        } catch (e) { aoErro(e.message); setEnviando(false); }
    }
    return <div className="cad-acoes">
        <Controle tipo="restaurar" nome={`Restaurar ${linha.nome}`} disabled={ocupado || enviando} onClick={() => enviar('restaurar')} />
        <Botao variante="perigo" segurar disabled={ocupado || enviando} aria-label={`Segure para apagar de vez ${linha.nome}`}
            onClick={() => enviar('excluir-definitivo')} aoSoltarCedo={() => setSoltou(true)}>Apagar de vez</Botao>
        {soltou && <Toast tipo="atencao" aoFechar={() => setSoltou(false)}>Para apagar de vez, segure o botão até o fim.</Toast>}
    </div>;
}
