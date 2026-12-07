<?php

namespace App\Http\Controllers;

use App\Services\AuditoriaService;
use App\Services\ContextoUsuario;
use App\Services\DetalhesAuditoria;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Facades\RateLimiter;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;
use Inertia\Inertia;

/**
 * "Meu perfil" (03/12): cada um mexe só no próprio cadastro (nome, telefone, foto e senha). Nenhuma rota recebe id: o alvo é
 * sempre o usuário logado. E-mail, papel, CRMV, setor e status são só leitura (quem muda é o dono ou o Administrador).
 */
class PerfilController extends Controller
{
    /** Tentativas de conferir a senha atual, por pessoa, a cada JANELA_S. */
    private const LIMITE = 5;

    private const JANELA_S = 600;

    private const LADO_DA_FOTO = 256;

    public function __construct(private ContextoUsuario $contexto, private AuditoriaService $auditoria)
    {
    }

    public function mostrar(Request $request)
    {
        $u = $request->user();

        return Inertia::render('Perfil', ['perfil' => [
            'nome' => $u->name,
            'email' => $u->email,
            'telefone' => (string) $u->telefone,
            'papel' => (string) (config('sentinel.rotulos_papeis')[$u->papel] ?? $u->papel),
            'crmv' => $u->crmv,
            'setor' => match ($u->papel) {
                'recepcao', 'veterinario' => 'Clínica',
                'atendente', 'vendedor' => 'Petshop',
                'dono' => 'Clínica e petshop',
                default => '—',
            },
            'supervisor' => match ($u->supervisor_setor) { 'clinica' => 'Clínica', 'petshop' => 'Petshop', default => null },
            'ativo' => $u->ativo !== false,
            'trocarSenha' => (bool) $u->trocar_senha,
        ]]);
    }

    public function salvar(Request $request): JsonResponse
    {
        $dados = $request->validate([
            'name' => ['required', 'string', 'min:3', 'max:120'],
            'telefone' => ['nullable', 'string', 'max:20', 'regex:/^[0-9()+\- ]{8,20}$/'],
        ], [
            'name.*' => 'Informe o nome (de 3 a 120 caracteres).',
            'telefone.*' => 'Informe um telefone válido (só números, espaços, parênteses, + e -).',
        ]);
        $campos = ['name' => trim($dados['name']), 'telefone' => $dados['telefone'] ?? null];

        DB::transaction(function () use ($request, $campos) {
            $request->user()->forceFill($campos)->save();
            $this->auditar('atualizar_meu_perfil', $campos, 'sucesso', 'Perfil atualizado.', true);
        });

        return response()->json(['mensagem' => 'Perfil atualizado.']);
    }

    /** A foto é redesenhada pelo GD num JPEG quadrado: metadados e qualquer conteúdo escondido no arquivo ficam para trás. */
    public function enviarFoto(Request $request): JsonResponse
    {
        $request->validate(
            ['foto' => ['required', 'file', 'mimes:jpg,jpeg,png', 'max:2048', 'dimensions:max_width=4000,max_height=4000']],
            ['foto.*' => 'Envie uma imagem JPG ou PNG de até 2 MB e 4000 × 4000 pixels.'],
        );

        $origem = @imagecreatefromstring((string) file_get_contents($request->file('foto')->getRealPath()));
        if ($origem === false) {
            return response()->json(['mensagem' => 'Não consegui ler essa imagem.'], 422);
        }
        $largura = imagesx($origem);
        $altura = imagesy($origem);
        $lado = min($largura, $altura);
        $destino = imagecreatetruecolor(self::LADO_DA_FOTO, self::LADO_DA_FOTO);
        imagefill($destino, 0, 0, imagecolorallocate($destino, 255, 255, 255)); // PNG transparente vira fundo branco
        imagecopyresampled($destino, $origem, 0, 0, intdiv($largura - $lado, 2), intdiv($altura - $lado, 2), self::LADO_DA_FOTO, self::LADO_DA_FOTO, $lado, $lado);
        ob_start();
        imagejpeg($destino, null, 85);
        $jpeg = (string) ob_get_clean();

        $usuario = $request->user();
        $caminho = 'avatars/'.$usuario->id.'-'.Str::random(20).'.jpg';
        Storage::disk('local')->put($caminho, $jpeg);
        $this->trocarFoto($usuario, $caminho, 'Foto atualizada.');

        return response()->json(['mensagem' => 'Foto atualizada.']);
    }

    public function removerFoto(Request $request): JsonResponse
    {
        $this->trocarFoto($request->user(), null, 'Foto removida.');

        return response()->json(['mensagem' => 'Foto removida.']);
    }

    /** Só a própria foto, do disco privado. */
    public function foto(Request $request)
    {
        $caminho = $request->user()->avatar;
        abort_unless($caminho && Storage::disk('local')->exists($caminho), 404);

        return response(Storage::disk('local')->get($caminho), 200, [
            'Content-Type' => 'image/jpeg', 'Cache-Control' => 'private, max-age=300', 'X-Content-Type-Options' => 'nosniff',
        ]);
    }

    public function trocarSenha(Request $request): JsonResponse
    {
        $usuario = $request->user();
        $chave = 'perfil-senha|'.$usuario->id;
        if (RateLimiter::tooManyAttempts($chave, self::LIMITE)) {
            return response()->json(['mensagem' => 'Muitas tentativas. Aguarde alguns minutos.'], 429);
        }
        $dados = $request->validate([
            'senha_atual' => ['required', 'string', 'max:255'],
            'senha_nova' => ['required', 'string', 'min:8', 'max:72', 'confirmed', 'different:senha_atual'],
        ], [
            'senha_atual.*' => 'Informe a senha atual.',
            'senha_nova.confirmed' => 'A confirmação não é igual à senha nova.',
            'senha_nova.different' => 'A senha nova precisa ser diferente da atual.',
            'senha_nova.*' => 'A senha nova precisa ter de 8 a 72 caracteres.',
        ]);

        RateLimiter::hit($chave, self::JANELA_S);
        if (! Hash::check($dados['senha_atual'], $usuario->password)) {
            $this->auditar('trocar_minha_senha', [], 'negado', 'Senha atual incorreta.', false);

            return response()->json(['mensagem' => 'A senha atual não confere.'], 403);
        }
        RateLimiter::clear($chave);

        DB::transaction(function () use ($request, $usuario, $dados) {
            $usuario->forceFill(['password' => $dados['senha_nova'], 'remember_token' => null, 'trocar_senha' => false])->save();
            // As outras sessões da pessoa caem; esta continua, com id novo.
            DB::table('sessions')->where('user_id', $usuario->id)->where('id', '!=', $request->session()->getId())->delete();
            $this->auditar('trocar_minha_senha', [], 'sucesso', 'Senha trocada.', true);
        });
        $request->session()->regenerate(true);

        return response()->json(['mensagem' => 'Senha trocada.', 'csrf' => csrf_token()]);
    }

    private function trocarFoto($usuario, ?string $caminho, string $mensagem): void
    {
        $anterior = $usuario->avatar;
        $usuario->forceFill(['avatar' => $caminho])->save();
        if ($anterior) {
            Storage::disk('local')->delete($anterior);
        }
        $this->auditar('atualizar_minha_foto', [], 'sucesso', $mensagem, true);
    }

    private function auditar(string $tool, array $parametros, string $resultado, string $mensagem, bool $permitido): void
    {
        app(DetalhesAuditoria::class)->com(['origem' => 'manual'], fn () => $this->auditoria->registrar(
            $tool, 'atualizar', 'User', (int) auth()->id(), $parametros, $resultado, $mensagem, $this->contexto->papel(), $permitido,
        ));
    }
}
