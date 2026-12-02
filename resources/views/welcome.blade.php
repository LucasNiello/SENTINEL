<!DOCTYPE html>
<html lang="pt-BR">
<head>
    <meta charset="utf-8">
    <meta name="viewport" content="width=device-width, initial-scale=1, viewport-fit=cover">
    <title>Sentinel — Agente de IA para o seu negócio</title>
    <meta name="description" content="Consulte dados e prepare cadastros em português. O Sentinel pede sua confirmação antes de gravar e registra as ações para auditoria.">
    <meta name="theme-color" content="#0A0E13">
    <link rel="icon" type="image/svg+xml" href="{{ asset('favicon-sentinel.svg') }}">
    <link rel="preconnect" href="https://fonts.googleapis.com">
    <link rel="preconnect" href="https://fonts.gstatic.com" crossorigin>
    <link href="https://fonts.googleapis.com/css2?family=Sora:wght@300;400;500&family=IBM+Plex+Sans:wght@400;500;600&family=IBM+Plex+Mono:wght@400;500&display=swap" rel="stylesheet">
    @vite(['resources/css/landing.css', 'resources/js/landing.js'])
</head>
<body>
    @php
        $acessoUrl = auth()->check() ? url('/agente') : route('login');
        $acessoTexto = auth()->check() ? 'Abrir Sentinel' : 'Entrar no Sentinel';
    @endphp
    <a class="skip-link" href="#conteudo">Pular para o conteúdo</a>
    <div class="loader" data-loader aria-hidden="true" hidden>
        <div class="loader-inner"><x-lighthouse class="loader-symbol" /><span class="wordmark">SENTINEL</span><div class="loader-track"><span></span></div></div>
    </div>
    <header class="site-header">
        <a class="brand" href="#inicio" aria-label="Sentinel — início"><x-lighthouse /> <span>SENTINEL</span></a>
        <a class="header-access" href="{{ $acessoUrl }}" data-access>{{ $acessoTexto }} <span aria-hidden="true">↗</span></a>
    </header>
    <main id="conteudo">
        <div class="story" data-story>
            <div class="lighthouse-stage" data-stage aria-hidden="true">
                <div class="stage-halo"></div>
                <div id="ceu-meteoros" class="ceu-meteoros" aria-hidden="true"></div>
                <div class="lighthouse-fallback"><x-lighthouse class="hero-symbol" /></div>
                <div class="lighthouse-canvas" data-canvas></div>
                <div class="scene-light-wash"></div>
                <div class="stage-caption"><span class="signal-dot"></span><span data-scene-caption>Observar antes de agir.</span></div>
                <div class="story-progress"><i></i><i></i><i></i><i></i></div>
            </div>
            <section class="chapter hero" id="inicio" data-chapter="0" aria-labelledby="hero-title">
                <div class="chapter-content hero-content">
                    <p class="eyebrow"><span class="signal-dot"></span> Agente de IA</p>
                    <h1 id="hero-title">Peça em português.<br><em>O Sentinel executa.</em></h1>
                    <p class="lead">Consulta, cadastra e registra no seu sistema a partir de uma conversa. Nenhum dado é gravado sem a sua confirmação.</p>
                    <div class="actions"><a class="button" href="{{ $acessoUrl }}" data-access>{{ $acessoTexto }} <span aria-hidden="true">↗</span></a><a class="text-link" href="#consulta">Ver como funciona <span aria-hidden="true">↓</span></a></div>
                </div>
                <div class="hero-baseline"><span>Inteligência para agir. Controle para decidir.</span><a href="#consulta" aria-label="Explorar a consulta">Role para explorar <span aria-hidden="true">↓</span></a></div>
            </section>
            <section class="chapter" id="consulta" data-chapter="1" aria-labelledby="consulta-title">
                <div class="chapter-content consult-layout">
                    <div class="chapter-intro">
                    <p class="eyebrow"><span class="chapter-number">01 /</span> Consulta</p>
                    <h2 id="consulta-title">Você pergunta.<br><em>Ele busca nos seus dados.</em></h2>
                    <p class="lead">Menos caminhos até a informação. Mais espaço para o que você precisa resolver.</p>
                    </div>
                    <div class="demo conversation" role="group" aria-label="Demonstração de consulta: agenda de hoje">
                        <div class="demo-heading"><span>Qual é a agenda de hoje?</span><span>Dados de demonstração</span></div>
                        <div class="conversation-body">
                            <img class="demo-shot" src="{{ asset('agenda-de-hoje.png') }}" width="985" height="720" loading="lazy" alt="Conversa com o Sentinel: o usuário pergunta pelos agendamentos de hoje e recebe uma tabela com 5 registros, com horário, pet, tutor, serviço, profissional, setor e status, e o botão Exportar CSV.">
                        </div>
                        <div class="demo-footnote"><span class="signal-dot"></span> Consulta de leitura. Nenhum dado alterado.</div>
                    </div>
                </div>
            </section>
            <section class="chapter" id="confirmacao" data-chapter="2" aria-labelledby="confirmacao-title">
                <div class="chapter-content confirm-layout">
                    <div class="chapter-intro">
                    <p class="eyebrow"><span class="chapter-number">02 /</span> Confirmação humana</p>
                    <h2 id="confirmacao-title">Nada é gravado<br><em>sem você.</em></h2>
                    <p class="lead">E se a IA errar? Ela não grava nada sozinha. Antes de qualquer gravação, o Sentinel mostra o que vai fazer e a sua equipe confirma. Nas ações que apagam, cancelam ou estornam, o botão precisa ser segurado.</p>
                    </div>
                    <div class="demo confirmation" data-confirmation>
                        <div class="demo-heading"><span>REVISAR AÇÃO</span><span>Dados de demonstração</span></div>
                        <div class="confirmation-body">
                            <dl><div class="confirmation-operation"><dt>Ação</dt><dd>Cancelar agendamento</dd></div><div><dt>Cliente</dt><dd>Rafael Mendes</dd></div><div><dt>Horário</dt><dd class="mono">30/11/2026 · 12:00</dd></div></dl>
                            <div class="confirmation-actions" data-hold-controls hidden><button class="hold-button" type="button" data-hold aria-describedby="hold-instructions hold-status"><span class="hold-fill" aria-hidden="true"></span><span class="hold-label">Segure para confirmar</span><span aria-hidden="true">↗</span></button><button class="cancel-button" type="button" data-cancel>Cancelar</button></div>
                            <p class="demo-note" id="hold-instructions">Segure por 2 segundos com mouse, toque, Espaço ou Enter. Esta demonstração não grava dados.</p>
                            <p class="hold-status" id="hold-status" role="status" aria-live="polite" aria-atomic="true">Aguardando sua confirmação.</p>
                            <noscript><p class="demo-note">No sistema, você revisa e confirma antes de gravar. Ative JavaScript para experimentar a demonstração.</p></noscript>
                        </div>
                    </div>
                </div>
            </section>
            <section class="chapter" id="auditoria" data-chapter="3" aria-labelledby="auditoria-title">
                <div class="chapter-content audit-layout">
                    <div class="chapter-intro">
                    <p class="eyebrow"><span class="chapter-number">03 /</span> Auditoria</p>
                    <h2 id="auditoria-title">Cada ação<br><em>fica registrada.</em></h2>
                    <p class="lead">Quem fez, o que pediu e o resultado. Inclusive o que foi negado.</p>
                    </div>
                    <div class="demo audit" role="group" aria-label="Registros fictícios de auditoria">
                        <div class="demo-heading"><span>TRILHA DE AUDITORIA</span><span>Dados de demonstração</span></div>
                        <ol class="audit-list">
                            <li class="reveal-step"><span class="audit-time">30/11 · 12:02</span><span class="event-marker" aria-hidden="true"></span><span><span class="audit-role">recepcao</span><br>agendar_atendimento</span><span class="audit-result">confirmado ↗</span></li>
                            <li class="reveal-step"><span class="audit-time">30/11 · 12:05</span><span class="event-marker" aria-hidden="true"></span><span><span class="audit-role">vendedor</span><br>consultar_agenda</span><span class="audit-result denied">negado: papel</span></li>
                            <li class="reveal-step"><span class="audit-time">30/11 · 12:07</span><span class="event-marker" aria-hidden="true"></span><span><span class="audit-role">dono</span><br>consultar_cobrancas</span><span class="audit-result">executado ↗</span></li>
                        </ol>
                        <div class="audit-private"><span>CPF 123.***.**9-00</span><span>salário [redigido]</span></div>
                    </div>
                    <p class="section-note">A IA nunca recebe CPF nem salário, e a auditoria os mascara.</p>
                </div>
            </section>
            <div class="light-transition" aria-hidden="true"><div class="transition-copy"><span>Da intenção à ação.</span><span>Clareza para seguir.</span></div></div>
        </div>
        <section class="workbench" id="trabalho" aria-labelledby="trabalho-title">
            <div class="workbench-grid">
                <div class="workbench-copy">
                    <p class="eyebrow">Feito sob medida</p>
                    <h2 id="trabalho-title">Seu negócio,<br>do seu jeito.</h2>
                    <p class="lead">O Sentinel é modular e se adapta à rotina de quem o usa, seja uma equipe inteira ou uma pessoa só.</p>
                    <a class="button" href="{{ $acessoUrl }}" data-access>{{ auth()->check() ? 'Abrir Sentinel' : 'Entrar no Sentinel' }} <span aria-hidden="true">↗</span></a>
                </div>
                <div class="modules">
                    <ul class="module-grid"><li><h3>Agenda</h3><p>Horários por profissional e por setor, sem conflito.</p></li><li><h3>Cobrança e venda</h3><p>Com recibo e estorno por itens.</p></li><li><h3>Estoque</h3><p>Baixa automática a cada venda.</p></li><li><h3>Caixa de entrada</h3><p>Mensagens de clientes viram pedido ao agente com um clique.</p></li><li><h3>Sob medida</h3><p>Módulos que se adaptam ao seu negócio, não o contrário.</p></li><li><h3>Dashboard</h3><p>Faturamento, lucro e valores a receber, por período e setor.</p></li><li><h3>Equipe</h3><p>Cada funcionário com seu próprio login e senha.</p></li><li><h3>Permissões graduadas</h3><p>Perfis por função, e a senha de um supervisor para o que é sensível.</p></li><li><h3>Setores</h3><p>Cada setor vê e faz só o que é dele.</p></li></ul>
                    <div class="module-mobile"><h3>No celular</h3><p>Instale o Sentinel no celular e leve o trabalho para onde você está: o atendimento a domicílio, a rua, o balcão. Para quem tem uma equipe e para quem empreende sozinho.</p></div>
                </div>
            </div>
            <footer class="site-footer"><span>SENTINEL</span><p>O farol avisa do perigo antes do erro.</p><a href="#inicio">Voltar ao início ↑</a></footer>
        </section>
    </main>
</body>
</html>
