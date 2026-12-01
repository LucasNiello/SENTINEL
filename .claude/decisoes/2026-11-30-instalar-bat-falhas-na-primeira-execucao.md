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
