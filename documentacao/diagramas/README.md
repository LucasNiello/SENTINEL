# Diagramas técnicos

Modelos correspondentes à versão funcional [ce226d5](https://github.com/LucasNiello/SENTINEL/tree/ce226d5cc675633ef3927bf17fc46b6376d42c8e). Edite os arquivos Mermaid `.mmd` e revise os PNGs usados na documentação Word e PDF. O dicionário e a matriz de casos de uso completam os diagramas nas seções 16 e 17 da edição 1.4.

| Figura | Fonte editável | O que cobre |
| --- | --- | --- |
| Arquitetura | [Mermaid](arquitetura.mmd) · [PNG](arquitetura.png) | MVC, Laravel, React, Inertia, Blade e MySQL |
| Agente | [Mermaid](agente.mmd) · [PNG](agente.png) | Catálogo, consulta e integração com Anthropic |
| Propostas | [Mermaid](confirmacao.mmd) · [PNG](confirmacao.png) | Escrita, estados, um e dois passos, reconfirmação financeira, cancelamento e Nova conversa |
| Clínica | [Mermaid](clinica.mmd) · [PNG](clinica.png) | Agenda, prontuário, assinatura, adendo e vacinas |
| Financeiro | [Mermaid](financeiro.mmd) · [PNG](financeiro.png) | Cobrança, recebimento, venda, descontos, estornos e estoque |
| Segurança | [Mermaid](seguranca.mmd) · [PNG](seguranca.png) | Reautenticação, isolamento, auditoria, retenção e lixeira |
| DER — Clínica e agenda | [Mermaid](der-clinica.mmd) · [PNG](der-clinica.png) | Tutores, pets, agenda, prontuários, itens e adendos. |
| DER — Financeiro e estoque | [Mermaid](der-financeiro.mmd) · [PNG](der-financeiro.png) | Cobranças, vendas, catálogo, itens e estornos. |
| DER — Identidade e governança | [Mermaid](der-governanca.mmd) · [PNG](der-governanca.png) | Contas, propostas, auditoria, autorizações, despesas e mensagens. |

A proposta de chat acompanha o ciclo da conversa. Sem atividade por duas horas, as propostas da conversa são encerradas na próxima passagem pelo agente. O card novo usa Salvar. Revisar e Confirmar permanecem como contrato de compatibilidade para dois passos. O servidor revalida permissão, tenant e versão financeira antes da gravação.

O [mapa anterior](dados.mmd) permanece como visão resumida. No DER modular, as cardinalidades descrevem a relação por referência. Os nomes abreviados correspondem às tabelas do dicionário da documentação 1.4.
