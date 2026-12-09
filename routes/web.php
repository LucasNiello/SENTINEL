<?php

use App\Http\Controllers\AgendaLoteController;
use App\Http\Controllers\AgenteController;
use App\Http\Controllers\AgentePainelController;
use App\Http\Controllers\AuditoriaController;
use App\Http\Controllers\AutenticacaoController;
use App\Http\Controllers\ClinicaTelasController;
use App\Http\Controllers\PainelDonoController;
use App\Http\Controllers\ReactTesteController;
use App\Http\Controllers\SupervisaoController;
use App\Http\Controllers\TelasController;
use App\Http\Middleware\GarantirContaAtiva;
use App\Http\Middleware\HandleInertiaRequests;
use App\Http\Middleware\VarrerConfirmacoesVencidas;
use Illuminate\Support\Facades\Route;

Route::get('/', function () {
    return view('welcome');
});

// RF10: login/logout com o Auth nativo do Laravel (sem cadastro público).
Route::middleware('guest')->group(function () {
    Route::get('/login', [AutenticacaoController::class, 'formulario'])->name('login');
    Route::post('/login', [AutenticacaoController::class, 'entrar'])->middleware('throttle:login');
});

Route::middleware(['auth', GarantirContaAtiva::class, \App\Http\Middleware\ExigirTrocaDeSenha::class])->group(function () {
    Route::post('/logout', [AutenticacaoController::class, 'sair']);

    // 03/12: "Meu perfil", só o do próprio usuário (nenhuma rota recebe id).
    Route::get('/perfil', [\App\Http\Controllers\PerfilController::class, 'mostrar'])->middleware(HandleInertiaRequests::class);
    Route::get('/perfil/foto', [\App\Http\Controllers\PerfilController::class, 'foto'])->middleware('throttle:120,1,perfil-foto');
    Route::post('/perfil', [\App\Http\Controllers\PerfilController::class, 'salvar'])->middleware('throttle:20,1,perfil');
    Route::post('/perfil/foto', [\App\Http\Controllers\PerfilController::class, 'enviarFoto'])->middleware('throttle:10,1,perfil');
    Route::post('/perfil/foto/remover', [\App\Http\Controllers\PerfilController::class, 'removerFoto'])->middleware('throttle:10,1,perfil');
    Route::post('/perfil/senha', [\App\Http\Controllers\PerfilController::class, 'trocarSenha'])->middleware('throttle:10,1,perfil');

    // Migração para React (18/11): página de teste da infraestrutura. 404 com SENTINEL_FRONT=blade (padrão).
    Route::get('/react-teste', ReactTesteController::class)->middleware(HandleInertiaRequests::class);

    // R3: em toda requisição ao agente, as propostas vencidas são auditadas como "expirado" e saem da sessão.
    Route::middleware(VarrerConfirmacoesVencidas::class)->group(function () {
        // Etapa A1: consulta da auditoria em JSON (só admin e só o tenant do usuário — conferido no service).
        // Com teto por usuário: cada tentativa negada também vira uma linha na auditoria.
        Route::get('/auditoria/registros', [AuditoriaController::class, 'registros'])->middleware('throttle:auditoria');
        Route::get('/auditoria/exportar', [AuditoriaController::class, 'exportar'])->middleware('throttle:exportar');
        Route::get('/auditoria/registros/{id}', [AuditoriaController::class, 'registro'])->whereNumber('id')->middleware('throttle:auditoria');

        // T1: o Administrador da clínica só gerencia PINs; a bancada do agente e os cadastros o levam à /supervisao.
        Route::get('/agente', [AgenteController::class, 'index'])->middleware(HandleInertiaRequests::class);

        // Painel lateral do /agente (24/11): só leitura (pendentes do negócio e ações recentes do próprio usuário).
        Route::get('/agente/painel', [AgentePainelController::class, 'mostrar'])->middleware('throttle:120,1,painel-agente');
        // 24/11: importa os e-mails novos do contato da clínica (Mailpit) para "Mensagens novas". POST de propósito (grava).
        Route::post('/agente/caixa/importar', [AgentePainelController::class, 'importar'])->middleware('throttle:30,1,caixa-importar');

        // B3 (Bloco 7): telas da bancada. Os dados vêm das rotas JSON acima e abaixo.
        Route::get('/cadastros', [TelasController::class, 'cadastros'])->middleware(HandleInertiaRequests::class);
        // 27/11: página Clientes (React; no front Blade redireciona para /cadastros). Só leitura: escrever abre o card de sempre.
        Route::get('/clientes', [\App\Http\Controllers\ClientesController::class, 'index'])->middleware([HandleInertiaRequests::class, 'throttle:60,1,telas-clinica']);
        // 09/12: só o motivo que impede excluir, para o menu de Cadastros (abrir o menu não é abrir a ficha).
        Route::get('/cadastros/impedimento/{tipo}/{id}', [\App\Http\Controllers\ClientesController::class, 'impedimento'])
            ->whereIn('tipo', ['pet', 'tutor'])->where('id', '[0-9]{1,18}')->middleware('throttle:120,1,clientes-dados');
        Route::get('/clientes/dados', [\App\Http\Controllers\ClientesController::class, 'dados'])->middleware('throttle:120,1,clientes-dados');
        Route::get('/lixeira', [TelasController::class, 'lixeira'])->middleware(HandleInertiaRequests::class);
        Route::get('/auditoria', [TelasController::class, 'auditoria'])->middleware([HandleInertiaRequests::class, 'throttle:auditoria']);
        // Item I (clínica vet): a tela usa as rotas JSON /supervisao/* abaixo, que conferem tudo de novo.
        Route::get('/supervisao', [TelasController::class, 'supervisao'])->middleware(HandleInertiaRequests::class);
        Route::get('/colaboradores', [TelasController::class, 'supervisao'])->middleware(HandleInertiaRequests::class);

        // Front de 14/11 (F2): telas de LEITURA da clínica + petshop. Cada uma confere domínio, papel (o da tool de leitura) e tenant.
        // Teto próprio (60/min por usuário, 429 em HTML): as cinco telas gravam uma linha de auditoria por acesso,
        // e sem teto um F5 em laço encheria a audit_logs. Balde separado do 'agente-sem-ia', para navegar não gastar o Revisar.
        Route::get('/agenda', [ClinicaTelasController::class, 'agenda'])->middleware([HandleInertiaRequests::class, 'throttle:60,1,telas-clinica']);
        Route::get('/cobrancas', [ClinicaTelasController::class, 'cobrancas'])->middleware([HandleInertiaRequests::class, 'throttle:60,1,telas-clinica']);
        Route::get('/vendas', [ClinicaTelasController::class, 'vendas'])->middleware([HandleInertiaRequests::class, 'throttle:60,1,telas-clinica']);
        Route::get('/vendas/nova', [ClinicaTelasController::class, 'novaVenda'])->middleware([HandleInertiaRequests::class, 'throttle:60,1,telas-clinica']);
        Route::post('/vendas/previa', [ClinicaTelasController::class, 'previaVenda'])->middleware('throttle:agente-sem-ia');
        // 29/11: recibo (comprovante sem valor fiscal) de cobrança e venda PAGAS; documento do cliente só se ele pedir. O controller
        // confere domínio, tenant, papel e setor; o recibo lê tudo do servidor.
        Route::get('/cobrancas/{id}/recibo', [\App\Http\Controllers\ReciboController::class, 'cobranca'])->where('id', '[0-9]{1,18}')->middleware('throttle:60,1,telas-clinica');
        Route::get('/vendas/{id}/recibo', [\App\Http\Controllers\ReciboController::class, 'venda'])->where('id', '[0-9]{1,18}')->middleware('throttle:60,1,telas-clinica');
        // Até 18 dígitos: número maior não cabe em inteiro e daria erro em vez de 404.
        // 29/11: a ficha do pet em JSON para o card do cadastro no chat.
        Route::get('/pets/{id}/ficha', [ClinicaTelasController::class, 'petJson'])->where('id', '[0-9]{1,18}')->middleware('throttle:120,1,ficha-chat');
        Route::get('/pets/{id}', [ClinicaTelasController::class, 'pet'])->where('id', '[0-9]{1,18}')->middleware([HandleInertiaRequests::class, 'throttle:60,1,telas-clinica']);
        // 26/11: atendimento do veterinário (prontuário: abrir, preencher, assinar, adendar). Fora do motor do agente; o controller confere
        // papel (veterinário, ou dono com CRMV), tenant e CRMV+senha. Teto próprio nas gravações.
        // 08/12: atendimento de emergência (veterinário ou dono com CRMV): cadastro, encaixe e prontuário de uma vez.
        Route::get('/emergencia', [\App\Http\Controllers\ProntuarioController::class, 'emergencia'])->middleware([HandleInertiaRequests::class, 'throttle:60,1,telas-clinica']);
        Route::post('/emergencia', [\App\Http\Controllers\ProntuarioController::class, 'abrirEmergencia'])->middleware([HandleInertiaRequests::class, 'throttle:20,1,prontuario-escrita']);
        Route::get('/prontuarios/novo', [\App\Http\Controllers\ProntuarioController::class, 'novo'])->middleware([HandleInertiaRequests::class, 'throttle:60,1,telas-clinica']);
        Route::get('/prontuarios/{id}', [\App\Http\Controllers\ProntuarioController::class, 'mostrar'])->where('id', '[0-9]{1,18}')->middleware([HandleInertiaRequests::class, 'throttle:60,1,telas-clinica']);
        Route::post('/prontuarios', [\App\Http\Controllers\ProntuarioController::class, 'criar'])->middleware('throttle:30,1,prontuario-escrita');
        Route::post('/prontuarios/{id}', [\App\Http\Controllers\ProntuarioController::class, 'atualizar'])->where('id', '[0-9]{1,18}')->middleware('throttle:60,1,prontuario-escrita');
        Route::post('/prontuarios/{id}/assinar', [\App\Http\Controllers\ProntuarioController::class, 'assinar'])->where('id', '[0-9]{1,18}')->middleware('throttle:20,1,prontuario-escrita');
        Route::post('/prontuarios/{id}/vincular', [\App\Http\Controllers\ProntuarioController::class, 'vincular'])->where('id', '[0-9]{1,18}')->middleware('throttle:20,1,prontuario-escrita');
        Route::post('/prontuarios/{id}/adendos', [\App\Http\Controllers\ProntuarioController::class, 'adendar'])->where('id', '[0-9]{1,18}')->middleware('throttle:20,1,prontuario-escrita');
        Route::get('/resultados', [ClinicaTelasController::class, 'resultados'])->middleware([HandleInertiaRequests::class, 'throttle:60,1,telas-clinica']);
        // 23/11: painel do dono. Só o dono (o controller confere papel e tenant); só a aba Clínica grava, e com teto próprio.
        // 08/12: despesas por setor (dono e Administração; o controller confere papel e tenant).
        Route::get('/despesas', [\App\Http\Controllers\DespesaController::class, 'mostrar'])->middleware([HandleInertiaRequests::class, 'throttle:60,1,telas-clinica']);
        Route::post('/despesas', [\App\Http\Controllers\DespesaController::class, 'criar'])->middleware([HandleInertiaRequests::class, 'throttle:30,1,despesas']);
        Route::post('/despesas/{id}/excluir', [\App\Http\Controllers\DespesaController::class, 'excluir'])->whereNumber('id')->middleware([HandleInertiaRequests::class, 'throttle:30,1,despesas']);
        Route::post('/despesas/{id}', [\App\Http\Controllers\DespesaController::class, 'atualizar'])->whereNumber('id')->middleware([HandleInertiaRequests::class, 'throttle:30,1,despesas']);
        // Lixeira das despesas (só o dono), usada pela tela Lixeira.
        Route::get('/lixeira/despesas', [\App\Http\Controllers\DespesaController::class, 'lixeira'])->middleware('throttle:60,1,telas-clinica');
        Route::post('/despesas/{id}/restaurar', [\App\Http\Controllers\DespesaController::class, 'restaurar'])->whereNumber('id')->middleware('throttle:30,1,despesas');
        Route::post('/despesas/{id}/excluir-definitivo', [\App\Http\Controllers\DespesaController::class, 'excluirDefinitivo'])->whereNumber('id')->middleware('throttle:30,1,despesas');
        Route::get('/painel', [PainelDonoController::class, 'mostrar'])->middleware([HandleInertiaRequests::class, 'throttle:60,1,telas-clinica']);
        Route::post('/painel/clinica', [PainelDonoController::class, 'salvarClinica'])->middleware([HandleInertiaRequests::class, 'throttle:20,1,painel-dono']);
        Route::post('/painel/empresa/{setor}', [PainelDonoController::class, 'salvarEmpresa'])->middleware([HandleInertiaRequests::class, 'throttle:20,1,painel-dono']);
        // 15/11: ficha do tutor (só leitura, com os pets dele) e o calendário da ficha de agendamento (JSON, só mostra:
        // a vaga é conferida de novo na gravação). O calendário tem balde próprio (120/min por usuário): uma ficha faz várias
        // leituras (mês, dia, troca de profissional) e não pode gastar o Revisar nem o Cancelar do balde 'agente-sem-ia'.
        Route::get('/tutores/{id}', [ClinicaTelasController::class, 'tutor'])->where('id', '[0-9]{1,18}')->middleware([HandleInertiaRequests::class, 'throttle:60,1,telas-clinica']);
        Route::get('/agenda/disponibilidade', [ClinicaTelasController::class, 'disponibilidade'])->middleware('throttle:120,1,agenda-calendario');

        Route::post('/agente/comando', [AgenteController::class, 'processar'])->middleware('throttle:agente');
        // Salvar e Nova conversa escrevem na mesma sessão. Serializar evita que uma aba restaure o histórico encerrado.
        Route::post('/agente/confirmar', [AgenteController::class, 'confirmar'])->middleware('throttle:agente-confirmar')->block(120, 30);
        Route::post('/agente/revisar', [AgenteController::class, 'revisar'])->middleware('throttle:agente-sem-ia');
        Route::post('/agente/cancelar', [AgenteController::class, 'cancelar'])->middleware('throttle:agente-sem-ia');
        Route::post('/agente/nova', [AgenteController::class, 'nova'])->middleware('throttle:agente-sem-ia')->block(120, 30);
        // 25/11: cancelar agendamentos em lote, só com os ids MARCADOS numa lista que o usuário viu (nunca às cegas).
        Route::post('/agente/agenda/cancelar-lote', [AgendaLoteController::class, 'cancelar'])->middleware('throttle:agente-sem-ia');
        Route::post('/agente/agenda/remarcar-lote', [AgendaLoteController::class, 'remarcar'])->middleware('throttle:agente-sem-ia');
        Route::post('/agente/editar', [AgenteController::class, 'editar'])->middleware('throttle:agente-sem-ia');
        Route::post('/agente/formulario', [AgenteController::class, 'formulario'])->middleware('throttle:agente-sem-ia');
        // B2 (RF05/RNF05): modo manual, lista e busca sem IA.
        Route::post('/agente/consultar', [AgenteController::class, 'consultar'])->middleware('throttle:agente-sem-ia');
        // A3 (RF02): CSV de uma tabela de consulta, reexecutada no servidor.
        Route::post('/agente/exportar', [AgenteController::class, 'exportar'])->middleware('throttle:exportar');

        // Item I (clínica): supervisores de setor (o dono marca) e PIN do estorno (T1, 14/11: o Administrador gera e
        // revoga), em JSON; a tela /supervisao usa estas rotas. Saíram o "meu PIN" do supervisor e o "zerar PIN" do dono.
        Route::get('/supervisao/supervisores', [SupervisaoController::class, 'listar'])->middleware('throttle:agente-sem-ia');
        Route::post('/supervisao/supervisores/{id}', [SupervisaoController::class, 'marcar'])->whereNumber('id')->middleware('throttle:agente-sem-ia');
        Route::post('/supervisao/pins/{id}/gerar', [SupervisaoController::class, 'gerarPin'])->whereNumber('id')->middleware('throttle:agente-sem-ia');
        Route::post('/supervisao/pins/{id}/revogar', [SupervisaoController::class, 'revogarPin'])->whereNumber('id')->middleware('throttle:agente-sem-ia');
        // 26/11: liga ou desliga a conta de um funcionário (só o Administrador/RH; o dono dá a ordem).
        Route::post('/supervisao/usuarios/{id}/ativo', [SupervisaoController::class, 'definirAtivo'])->whereNumber('id')->middleware('throttle:agente-sem-ia');
        // 01/12: cadastro e ciclo de vida da equipe (dono e Administrador, o mesmo poder): criar, editar, senha provisória,
        // arquivar, excluir (lixeira de 90 dias), restaurar e excluir de vez. Ações sensíveis pedem a senha de login de quem age.
        Route::post('/supervisao/usuarios', [SupervisaoController::class, 'criarUsuario'])->middleware('throttle:agente-sem-ia');
        Route::post('/supervisao/usuarios/{id}', [SupervisaoController::class, 'editarUsuario'])->whereNumber('id')->middleware('throttle:agente-sem-ia');
        Route::post('/supervisao/usuarios/{id}/senha', [SupervisaoController::class, 'redefinirSenha'])->whereNumber('id')->middleware('throttle:agente-sem-ia');
        Route::post('/supervisao/usuarios/{id}/arquivar', [SupervisaoController::class, 'arquivarUsuario'])->whereNumber('id')->middleware('throttle:agente-sem-ia');
        Route::post('/supervisao/usuarios/{id}/desarquivar', [SupervisaoController::class, 'desarquivarUsuario'])->whereNumber('id')->middleware('throttle:agente-sem-ia');
        Route::post('/supervisao/usuarios/{id}/excluir', [SupervisaoController::class, 'excluirUsuario'])->whereNumber('id')->middleware('throttle:agente-sem-ia');
        Route::post('/supervisao/usuarios/{id}/restaurar', [SupervisaoController::class, 'restaurarUsuario'])->whereNumber('id')->middleware('throttle:agente-sem-ia');
        Route::post('/supervisao/usuarios/{id}/excluir-definitivo', [SupervisaoController::class, 'excluirUsuarioDeVez'])->whereNumber('id')->middleware('throttle:agente-sem-ia');
    });
});
