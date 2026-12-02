# instalar.bat — falhas observadas na 1ª execução em c585ee9 (30/11/2026)

Registro só de diagnóstico. Nada foi corrigido ainda; o `.bat` será arrumado depois.
Complementa `2026-11-30-instalar-bat.md`.

## 1. "HTTP / falhou" na etapa "Iniciando SENTINEL" (falso alarme)

**Sintoma.** `ERRO na etapa: Iniciando SENTINEL — HTTP / falhou. Consulte o log Laravel.`
(`instalar.bat:682`). Log: `Laravel PID 28332` às 22:43:31, falha às 22:43:44.

**O que se sabe (verificado depois da falha).**
- `GET http://127.0.0.1:8000/` respondeu 200 (PHP 8.4.28, HTML da landing, cookies de sessão).
- `/up` passou antes (linha 681); falhou só o `/` (primeiro item do `foreach` da 682).
- `storage/logs/laravel.log` sem nenhum erro de 30/11 (só linhas `testing.*` de 29/11).
- Dois `php.exe` vivos: PID 28332 (o `artisan serve` iniciado pelo instalador) e PID 24340 (quem escuta na 8000).

**Correção de um palpite meu.** Eu disse que o PID 24340 era um servidor antigo e mandei
matar os dois. Estava errado: o `artisan serve` sobe um processo filho `php -S` que é quem
escuta na porta, então "um PID pai + um PID filho" é o normal. Nada indica servidor antigo.

**Causa provável (hipótese, não confirmada).** `Http-Ok` (`instalar.bat:485`) usa
`Invoke-WebRequest -TimeoutSec 3` e engole qualquer exceção como `$false`. O servidor embutido
do PHP é de uma thread só e o primeiro `GET /` é o mais lento (views Blade compilando após
`optimize:clear`, sessão em banco, manifest do Vite). Estouro de 3 s na primeira chamada vira
"falhou" sem dizer o motivo. `/up` é leve e passa.

**Pontos a tratar no .bat.**
- Dar mais tempo / repetir o `/`, `/login` e `/agente` até um prazo (como já é feito para `/up`),
  em vez de uma tentativa só de 3 s.
- `Http-Ok` devolver o motivo (timeout, status, exceção) para a mensagem e para o log.
- A mensagem manda "consultar o log Laravel", mas o erro aqui não gera linha lá; apontar
  também para o `sentinel-bootstrap.log`.
- Rodar de novo com o servidor já no ar passa o `Own-Server` e não reinicia: conferir se o
  segundo run não esconde o problema.

## 2. Agendador (RF11): "Acesso negado"

**Sintoma.** Primeira execução: `O sistema não pode encontrar o arquivo especificado.`
(22:41:55). Segunda, com resposta S: `Acesso negado.` e o aviso "O Windows recusou criar a tarefa".

**Leitura.** `schtasks /Create /SC ONLOGON` exige administrador neste ambiente. O comentário
da linha ~648 diz "sem admin", o que não vale aqui. A mensagem manual do instalador também
não avisa que o cmd precisa ser "como administrador".

**Pontos a tratar no .bat.**
- Dizer na mensagem de recusa que o comando manual precisa de cmd como administrador.
- Revisar o comentário "sem admin" ou trocar por um agendamento que dispense admin
  (decisão de arquitetura do RF11: ver CLAUDE.md, não decidir sozinho).
- Investigar o erro "arquivo especificado" da 1ª execução (22:41:55): o `Query` da tarefa
  inexistente é esperado, mas o erro foi registrado como ERRO do passo.

## 3. Observações menores do mesmo log

- `public/storage` aparece `NOT LINKED` no `artisan about` (sem `storage:link`). Conferir se
  alguma tela depende disso.
- Pergunta do `APP_DEBUG=true` no `.env` existente funcionou como projetado (o usuário
  respondeu S).

## 4. PHP portatil sem SQLite (corrigido em 30/11)

**Sintoma.** `php artisan test` no `.sentinel/php-8.4.28` falhou em 59 de 59 testes: "could not find driver (sqlite, :memory:)". O `php -m` do portatil so tinha pdo, pdo_mysql e mysql.
**Causa.** `tests/TestCase.php` usa SQLite em memoria e o instalador nao habilitava `pdo_sqlite`/`sqlite3`. O PHP do Laragon (8.4.27) tem as duas, por isso rodava la.
**Correcao.** `pdo_sqlite` e `sqlite3` entraram na lista `$required` do `instalar.bat`: o instalador as habilita no `php.ini` do portatil. Vale para maquina sem Laragon. O app em si continua em MySQL.
**Pendente.** Rodar `instalar.bat` de novo para o `php.ini` do `.sentinel` receber as extensoes (o `php.ini` atual nao foi tocado a mao).

## 5. Instalador "de apresentacao" (30/11, plano aprovado pelo Lucas)

Calibragem do Lucas: prototipo sem dado sensivel; so a chave da Anthropic nao pode vazar. Sem perguntas no caminho comum.

- **Visual:** banner do farol, etapas numeradas `[n/13]`, painel final com URL, contas, senha da demo, status da IA (sem mostrar a chave), comando para parar o servidor e tempo total.
- **Sem perguntas:** `APP_DEBUG` e `SESSION_ENCRYPT` existentes viram `false`/`true` automaticamente (antes: pergunta e aviso). Pergunta do Agendador removida.
- **RF11 sem administrador:** atalho `SENTINEL-arquivar-expirados.lnk` na pasta Inicializar do usuario (descartado: `schtasks /SC ONLOGON`, que deu "Acesso negado"). Se a tarefa do Agendador ja existir, ela vale.
- **Parar:** o painel acha o `artisan serve` pai (o que escuta e o filho `php -S`; `artisan serve` reinicia o filho quando o `.env` muda).
- **Testado** nesta maquina com `SENTINEL_NONINTERACTIVE=1 SENTINEL_NO_BROWSER=1 SENTINEL_NO_PULL=1`: 13 etapas OK, sem avisos, 2a execucao idempotente, `.env` identico na 1a rodada. `pdo_sqlite`/`sqlite3` ativos no PHP portatil.
- **Nao testado:** MySQL com o Laragon desligado; PC limpo (sem `.sentinel`).

## 6. Emulador Android no instalador (01/12/2026, pedido do Lucas para a apresentacao)

- **Etapa 12/14 "Emulador Android (opcional)"**: pergunta unica "Instalar? (S/N) [S]" (Enter = S; avisa 3 GB, ~20 min, e que aceita as licencas do Android SDK). A resposta fica em `.sentinel\state.json` (`emulador`). Modo automatico so instala com `SENTINEL_EMULADOR=1`; quem ja tem o emulador nao e perguntado.
- Tudo em `%LOCALAPPDATA%\Android`, sem administrador: Java 17 portatil da Microsoft (assinatura conferida), cmdline-tools do Google (SHA-256 fixo, dominio `google.com` liberado em `Download`), `platform-tools`, `emulator`, Android 35 e imagem Google Play x86_64; celular virtual Pixel 6/7 com 4 GB e 4 nucleos (o padrao de 1,5 GB travava o Chrome no 1o boot).
- Gera `abrir-sentinel-no-emulador.bat` (copia na Area de Trabalho): liga o emulador, espera o Android assentar, `adb reverse tcp:8000` e abre `http://localhost:8000` no Chrome (localhost e contexto seguro: o PWA instala sem HTTPS). No fim da instalacao o instalador chama esse atalho (nao abre com `SENTINEL_NO_BROWSER=1`).
- Falha no emulador vira **aviso**, nunca derruba a instalacao. Sem aceleracao (WHPX) avisa como habilitar (admin + reinicio).
- `SENTINEL_ANDROID_DIR` aponta para outra pasta (teste/avancado) e nao mexe no atalho da Area de Trabalho.
- **Testado:** instalacao do zero numa pasta temporaria (119 s, 3,7 GB, apagada depois) e a rodada completa com abertura automatica no emulador, confirmada por captura de tela.
- **Licao:** o script gerado por mim deixou `\r\r\n` em ~150 linhas do `.bat`; normalizado para CRLF unico. Ao editar o `.bat`, conferir fim de linha e a sintaxe do PowerShell (Parser).
