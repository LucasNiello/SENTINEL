# 30/11 — instalar.bat (revisão completa, estado atual do GitHub)

Pedido do Lucas: o .bat instala tudo e deixa o SENTINEL pronto para rodar com o estado atual do GitHub; reconhece se o banco
já está plantado; sem suíte de testes; PHP 8.4.27 ou o mais novo; farol e meteoros funcionando; senha do MySQL em outra máquina.
Só a clínica veterinária + petshop (um tenant); o resto da contabilidade foi descartado.

## O que foi decidido (e a alternativa descartada)

- **PHP**: piso obrigatório 8.4.27, linha 8.4 (a testada). Se o site oficial (windows.php.net) tem 8.4.x mais nova, baixa para
  `.sentinel/php-*` (SHA256 do releases.json) e usa essa; o PHP do Laragon nunca é alterado. 8.5 deixou de ser aceito (não testado).
  Descartado: só avisar quando < 8.4.27 (era o comportamento antigo). Limite honesto: o SHA256 vem da mesma origem do zip, protege
  de corrupção, não de site comprometido (o PHP do Windows não é assinado).
- **ApexOne/antivírus**: se o php.exe baixado for bloqueado ou removido, o .bat PAUSA, mostra a pasta a liberar (Exception List do
  Behavior Monitoring) e espera Enter para tentar de novo (S desiste). Não interativo: falha com a mensagem.
- **Certificados**: PHP portátil não traz cacert.pem; baixa de curl.se (SHA256 de curl.se/ca/cacert.pem.sha256) e grava
  curl.cainfo/openssl.cafile só no php.ini da pasta `.sentinel`. Teste de HTTPS até api.anthropic.com (sem chave; 401 = ok) na Validação.
- **Banco plantado**: marcadores (11 contas @clinica.sentinel.br, tutores do tenant da clínica, "Larissa Campos", 2 empresas).
  Faltou algum → `db:seed` (idempotente). O guard antigo (users/lancamentos/clientes/...: tabelas da contabilidade) e o
  `state.seedPending` saíram. Descartado: manter "só planta em banco vazio" (deixava banco antigo sem empresas e sem movimento).
- **DEMO_SENHA**: .env > variável de ambiente > padrão da demo da banca (`Sentinel@2026`, decisão do Lucas, constante no .bat versionado).
  Validação (12+ caracteres, fora da lista de fracas) antes de gravar. Produção real nunca usa senha fixa em arquivo. O prompt de
  senha antes do MySQL saiu: a senha só é resolvida depois do `migrate`, se for preciso plantar.
- **Senha do MySQL em outra máquina**: sem MySQL → instala/gerencia um próprio (já existia); Laragon root vazio → já funcionava.
  Novo, quando há MySQL com senha desconhecida: `SENTINEL_DB_USER`/`SENTINEL_DB_PASSWORD`; até 3 tentativas digitadas; Enter =
  criar MySQL próprio isolado em porta livre (Start-ManagedMySql), sem tocar no existente. Nunca reseta nem adivinha senha de servidor.
- **Sem suíte de testes**: saiu a etapa `artisan test`, o hash e o `pdo_sqlite` da lista de extensões.
- **Atualizar código**: melhor esforço, só git (sem GitHub CLI): fetch + merge --ff-only no upstream da branch atual, sem prompt de
  credencial (GIT_TERMINAL_PROMPT=0), com prazo. Qualquer falha vira aviso e segue. `SENTINEL_NO_PULL=1` desliga. Se o pull trocar o
  próprio instalar.bat, o instalador sai com código 10 e o wrapper o roda de novo. Descartado: exigir git + gh logado (frágil).
- **Wrapper cmd** num bloco único (o cmd já leu tudo antes de executar) com UM `exit /b` no fim: dois `exit /b` em blocos aninhados
  perdiam o código de saída (comprovado em teste).
- **Farol e meteoros** são Three.js gerado por código (sem textura/modelo): precisam de `three` (npm ci) e do build. O .bat agora
  confere no manifest login.js/landing.js/app.jsx, o chunk three-core, o fonts-manifest, e faz GET do JS do login e do app pelo servidor.
- **Tenant**: nenhum texto do .bat cita número; o marcador usa `ClinicaSeeder::TENANT`. Renomear/mudar o tenant não foi pedido.

## Correções da revisão (1a passada)
- Reinício: `SENTINEL_RESTARTED` passa a ser setado só no pai, depois do `call` (o filho herdava e nunca pausava em falha).
- Movimento da demo: marcador = Larissa OU >= 300 agendamentos no tenant (o ClinicaSeeder sozinho deixa ~40, com o movimento ~800), para
  excluir a Larissa depois não regravar o movimento por cima. Conta de login apagada volta no próximo seed (mesmo comportamento do ClinicaSeeder).
- PHP: se o mais novo não puder ser baixado/executado, usa o PHP existente que cumpre o piso 8.4.27, com aviso (não fica preso no ApexOne).
- cacert.pem: download dentro de try (sem rede vira aviso) e leitura do .sha256 por Invoke-WebRequest tratando byte[].

## Verificação feita
- Execução completa do .bat numa cópia isolada da origin/main (banco descartável, não interativo): baixou o PHP 8.4.28 portátil, cacert,
  composer, npm ci + build, conferiu farol/meteoros, TLS até a Anthropic ok, subiu o servidor e entregou o JS do login e do app (porta 8001).
- Sintaxe do PowerShell (Parser) e do PHP (`php -l`) do payload; wrapper cmd testado (ok, falha, reinício ok/falha, com LF e CRLF).
- `seed-status` só leitura no banco real (apontou movimento e empresas faltando: schema antigo).
- Plantio num banco descartável `sentinel_bat_teste` (apagado depois): do zero (11 contas, 18 tutores...), idempotência e recuperação parcial.
- Não verificado de verdade: MySQL próprio isolado (exige download), o fluxo de pausa do ApexOne, Update-Codigo com troca do .bat.
