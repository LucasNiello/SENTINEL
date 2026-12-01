<!DOCTYPE html>
<html lang="pt-BR">
<head>
    <meta charset="utf-8">
    <meta name="viewport" content="width=device-width, initial-scale=1">
    <meta name="robots" content="noindex">
    <title>{{ $titulo }}</title>
    <style>
        :root { --fundo: #fff; --texto: #1c1c1c; --suave: #5b5b5b; --linha: #cfcfcf; --destaque: #0b5ed7; }
        @media (prefers-color-scheme: dark) { :root:not([data-print]) { --fundo: #14161a; --texto: #ececec; --suave: #a8a8a8; --linha: #3a3d44; --destaque: #6ea8fe; } }
        * { box-sizing: border-box; }
        body { margin: 0; background: var(--fundo); color: var(--texto); font: 16px/1.5 system-ui, -apple-system, "Segoe UI", sans-serif; }
        main { max-width: 760px; margin: 0 auto; padding: 24px 16px 48px; }
        h1 { font-size: 1.25rem; margin: 0 0 4px; }
        .empresa h2 { font-size: 1.5rem; margin: 0; }
        .empresa p, .meta p { margin: 2px 0; color: var(--suave); }
        .sem-valor { margin: 12px 0; padding: 8px 12px; border: 2px solid var(--texto); font-weight: 700; text-align: center; letter-spacing: .04em; }
        table { width: 100%; border-collapse: collapse; margin: 16px 0; }
        th, td { padding: 6px 8px; border-bottom: 1px solid var(--linha); text-align: left; vertical-align: top; }
        th.num, td.num { text-align: right; font-variant-numeric: tabular-nums; white-space: nowrap; }
        .tabela { overflow-x: auto; }
        .totais { margin-left: auto; max-width: 340px; }
        .totais div { display: flex; justify-content: space-between; gap: 16px; padding: 3px 0; }
        .totais .final { font-weight: 700; font-size: 1.15rem; border-top: 2px solid var(--texto); margin-top: 6px; padding-top: 6px; }
        .acoes { margin-top: 24px; padding: 16px; border: 1px solid var(--linha); border-radius: 8px; }
        .acoes label { display: block; margin: 8px 0 4px; }
        .acoes input[type=text] { width: 100%; max-width: 320px; padding: 8px; font: inherit; }
        button, .botao { font: inherit; padding: 8px 16px; border: 1px solid var(--destaque); background: var(--destaque); color: #fff; border-radius: 6px; cursor: pointer; text-decoration: none; display: inline-block; margin: 6px 6px 0 0; }
        button.secundario { background: transparent; color: var(--destaque); }
        .voltar { margin: 0 0 16px; }
        .voltar a { display: inline-flex; align-items: center; gap: 10px; min-height: 44px; padding: 0 16px; border: 1px solid var(--destaque); border-radius: 8px; color: var(--destaque); text-decoration: none; font-size: 15px; }
        .voltar a:hover, .voltar a:focus-visible { background: var(--destaque); color: #fff; }
        .erro { color: #b00020; }
        .ok { color: #0a6b2d; font-weight: 600; margin: 0 0 12px; }
        .suave { color: var(--suave); font-size: .9rem; }
        .barra { display: flex; flex-wrap: wrap; gap: 8px; margin: 8px 0; }
        .barra button, .barra .botao { margin: 0; }
        .documento { margin-top: 16px; padding-top: 12px; border-top: 1px solid var(--linha); }
        details { margin-top: 8px; }
        .candidato { padding: 12px; border: 2px solid var(--destaque); border-radius: 8px; margin-bottom: 12px; }
        .candidato dl { display: grid; grid-template-columns: max-content 1fr; gap: 2px 12px; margin: 8px 0; }
        .candidato dt { color: var(--suave); } .candidato dd { margin: 0; font-weight: 600; }
        @media print {
            :root { --fundo: #fff; --texto: #000; --suave: #333; --linha: #999; }
            .nao-imprimir { display: none !important; }
            main { padding: 0; max-width: none; }
            body { font-size: 12pt; }
        }
    </style>
</head>
<body>
<main>
    <nav class="voltar nao-imprimir" aria-label="Navegação">
        <a href="{{ $tipo === 'cobranca' ? '/cobrancas' : '/vendas' }}"><span aria-hidden="true">←</span> Voltar para {{ $tipo === 'cobranca' ? 'cobranças' : 'vendas' }}</a>
    </nav>

    <header class="empresa">
        <h2>{{ $empresa['nome_fantasia'] }}</h2>
        @if ($empresa['razao_social'] !== '') <p>{{ $empresa['razao_social'] }}</p> @endif
        @if ($empresa['cnpj'] !== '') <p>CNPJ {{ $empresa['cnpj'] }}</p> @endif
        @if ($empresa['endereco'] !== '') <p>{{ $empresa['endereco'] }}</p> @endif
        @if ($empresa['telefone'] !== '') <p>Telefone {{ $empresa['telefone'] }}</p> @endif
    </header>

    <p class="sem-valor">COMPROVANTE SEM VALOR FISCAL</p>

    <h1>{{ $titulo }}</h1>
    <div class="meta">
        <p>Pago em {{ $pago_em }} · Forma de pagamento: {{ $forma }}</p>
        @if ($cliente) <p>Cliente: {{ $cliente }}@if ($pet) · Pet: {{ $pet }}@endif</p> @endif
        @if ($documento) <p>{{ $documento['rotulo'] }} do cliente: {{ $documento['numero'] }}</p> @endif
        @if ($atendeu) <p>{{ $tipo === 'cobranca' ? 'Atendido por' : 'Vendedor' }}: {{ $atendeu }}</p> @endif
    </div>

    <div class="tabela">
    <table>
        <thead><tr><th>Item</th><th class="num">Qtd</th><th class="num">Valor bruto</th><th class="num">Desconto</th><th class="num">%</th><th class="num">Valor líquido</th></tr></thead>
        <tbody>
        @foreach ($linhas as $l)
            <tr><td>{{ $l['descricao'] }}</td><td class="num">{{ $l['quantidade'] }}</td><td class="num">{{ $l['bruto'] }}</td><td class="num">{{ $l['desconto'] }}</td><td class="num">{{ $l['desconto_pct'] }}</td><td class="num">{{ $l['liquido'] }}</td></tr>
        @endforeach
        </tbody>
    </table>
    </div>

    <div class="totais">
        <div><span>Valor bruto</span><span>{{ $bruto }}</span></div>
        <div><span>Descontos @if ($desconto_total_pct) ({{ $desconto_total_pct }}) @endif</span><span>{{ $desconto_total }}</span></div>
        <div class="final"><span>Total líquido pago</span><span>{{ $total }}</span></div>
        @if ($estornado)
            <div><span>Valor estornado</span><span>{{ $estornado }}</span></div>
            <div class="final"><span>Líquido final</span><span>{{ $liquido_final }}</span></div>
        @endif
    </div>

    <section class="acoes nao-imprimir" aria-label="Opções do recibo">
        <div class="barra">
            <button type="button" onclick="window.print()">Imprimir</button>
            @if ($tipo === 'venda') <a class="botao secundario" href="/vendas/nova">Nova venda</a> @endif
        </div>
    </section>
</main>
</body>
</html>
