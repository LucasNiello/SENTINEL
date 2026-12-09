# Manutenção do SENTINEL

A referência funcional desta revisão é [ce226d5](https://github.com/LucasNiello/SENTINEL/tree/ce226d5cc675633ef3927bf17fc46b6376d42c8e). As decisões anteriores continuam em `.claude/decisoes`.

## Instalação e ambiente

Use Git, Composer 2, PHP 8.4.27 ou compatível com o lock, Node 22.13+ compatível com o lock e MySQL 8.4. No Windows, disponibilize as extensões PHP pedidas pelo Composer e o cliente MySQL. O Laragon pode fornecer o MySQL e o PHP. Execute `instalar.bat` para o fluxo assistido. Ele verifica versões, prepara os ativos, valida a conexão e pode usar runtime portátil local. A validação existente em MySQL descartável não estabelece compatibilidade com todas as configurações Windows.

No fluxo manual, crie um schema e um usuário dedicados antes de configurar `.env`. Em instalação nova, copie `.env.example` para `.env`, configure `APP_URL`, `DB_CONNECTION=mysql`, `DB_HOST`, `DB_PORT`, `DB_DATABASE`, `DB_USERNAME` e `DB_PASSWORD`. Confirme host, porta e schema antes de executar comandos que escrevam no banco. Mantenha o arquivo local e `APP_DEBUG=false` fora de desenvolvimento.

```sh
composer install
composer check-platform-reqs
php artisan key:generate
php artisan migrate
npm ci
npm run build
php artisan serve
```

Use `php artisan key:generate` somente para inicializar uma instalação nova. Preserve a chave ao atualizar ou restaurar dados existentes. Use `npm run dev` para recompilação interativa. Quando apropriado, ajuste `SENTINEL_FRONT=react` para a interface operacional React. Use seeders somente em bases de desenvolvimento ou demonstração autorizadas e confira o comportamento de `DatabaseSeeder` para o domínio configurado.

## Anthropic

Configure `SENTINEL_IA_PROVEDOR=anthropic`, `ANTHROPIC_API_KEY` e `ANTHROPIC_MODEL` no ambiente privado. Valide a conectividade e a cota sem imprimir a chave. Se houver falha de TLS, confira o CA usado pelo PHP e o proxy. Para apresentação sem provedor, use consultas estruturadas e formulários. A validação externa na versão final permanece pendente.

## Atualização, cópia e recuperação

1. Registre o commit em uso, o schema, a versão MySQL e a saída de `php artisan migrate:status`.
2. Faça uma cópia protegida da configuração e um dump consistente do schema correto. Para tabelas transacionais, use `mysqldump --single-transaction --result-file=<arquivo> -h <host> -P <porta> -u <usuario> -p <schema>`. Informe a senha no prompt. Preserve separadamente os arquivos privados usados pela instalação.
3. Restaure a cópia em outra instância ou outro schema para testar a recuperação. Aponte um ambiente separado a essa cópia e verifique as contagens antes de testar migrations e ações.
4. Atualize com `composer install`, `npm ci` e `npm run build`. Aplique apenas as migrations pendentes validadas. Em operação de risco, interrompa gravações antes do backup final. Ao recuperar, valide versão da aplicação, chave, schema, saldos e amostras de registros antes de reabrir.
5. Limpe cache de configuração com `php artisan config:clear` quando houver mudança de ambiente. Evite `migrate:fresh` e reseed em bases com dados a preservar.

A correção de uma migration histórica não é reaplicada onde seu nome já foi registrado. Compare o esquema e o histórico em cópia isolada. Datas históricas ausentes dependem de fonte confiável para reconstrução.

## Demonstração local

No computador de homologação, execute `C:\Users\mathe\SENTINEL-demo\Iniciar.ps1`. A aplicação atende em `http://127.0.0.1:8167`, com MySQL privado em `127.0.0.1:33627/sentinel_demo`. Execute `Parar.ps1` para encerrá-la e consulte `Credenciais.ps1` na conta Windows autorizada. Essa cópia usa armazenamento e credenciais locais. O Laragon original permanece em `127.0.0.1:3306`.

## Conferência depois da manutenção

- Confirme o destino no Laravel e execute `php artisan migrate:status`. Compare as contagens e os saldos com a cópia validada. Preserve a instância antiga se o resultado divergir.
- Confira a página de login, uma consulta de agenda, uma prévia de venda sem gravação e um recibo existente. Revise os registros de auditoria antes de liberar acesso.
- No ambiente de demonstração, consulte `mysql.log` e `web.err.log` na pasta dos scripts. Confirme que as portas 33627 e 8167 pertencem aos processos da demonstração antes de reiniciar. O MySQL do Laragon usa a porta 3306.
- Use o [DER modular](diagramas/README.md) e o dicionário da documentação 1.4 para identificar as entidades afetadas antes de alterar regras ou migrações.

## Mapa de manutenção

| Área | Fonte |
| --- | --- |
| HTTP, sessão e trava entre confirmar e Nova conversa | `routes/web.php`, `AgenteController`, `ConfirmacoesPendentes`, `ConversaAgente` |
| Papéis, setor e ferramentas | `ContextoUsuario`, `CatalogoDaClinica`, `ConstrutoresDeTool`, controllers e middleware |
| Financeiro | `CobrancaService`, `VendaService`, `PlanoEstorno`, `ReciboController` |
| Clínica, agenda e estoque | `AgendaService`, `ProntuarioService`, `CatalogoService` |
| UI | `resources/js/react/Pages`, `Components`, `tema.css`, `resources/css` |
| Esquema e inicialização | `database/migrations`, `database/seeders`, `config/sentinel.php` |
| Testes | `tests/Feature/Clinica`, `tests/browser`, `tests/Concurrency/mysql.php` |

## Diagnóstico e validação

| Sintoma | Ação |
| --- | --- |
| MySQL erro 1045 | Confira usuário e grants no schema. |
| MySQL conexão recusada | Confira processo, porta, bind e credenciais do ambiente escolhido. |
| Ativos ausentes | Confira `public/build/manifest.json` e refaça o build. |
| Login ou sessão instável | Confira URL, cookie, relógio, driver da sessão e chave. |
| Valor mudou no card | Revise o valor reapresentado. Confira versão sob trava e auditoria ao investigar. |
| Recibo indisponível | Confira pagamento registrado, tenant, setor e papel. |
| Lixeira mantém registro antigo | Confira retenção configurada e dependências que impedem exclusão. |

Execute `php artisan test` ou filtre a classe afetada. Para testes de navegador, use os scripts em `tests/browser` e o Playwright do ambiente de testes. Use MySQL descartável para a suíte de concorrência. A I5.2 registrou 1.730 testes PHP, 23.592 asserções e 10 suítes JavaScript. A I6 registrou 670 testes PHP direcionados, 15.379 asserções, três suítes de navegador e build. Esses resultados não devem ser somados como testes exclusivos.
