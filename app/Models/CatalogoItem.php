<?php

namespace App\Models;

use App\Models\Concerns\ComArquivamento;
use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Database\Eloquent\SoftDeletes;

/** Serviços e produtos dos dois setores. Preço em centavos (inteiro), nunca float. */
#[Fillable(['tipo', 'setor', 'categoria', 'nome_comercial', 'preco_centavos', 'cobranca_por', 'controla_estoque', 'estoque', 'estoque_minimo', 'exige_receita', 'permite_desconto', 'tenant_id'])]
class CatalogoItem extends Model
{
    use ComArquivamento, SoftDeletes;

    public const TIPOS = ['servico', 'produto'];

    public const SETORES = ['clinica', 'petshop'];

    /** Categorias por setor: banho na clínica ou vacina no petshop é recusado. */
    public const CATEGORIAS = [
        'clinica' => ['consulta', 'vacina', 'cirurgia', 'internacao', 'exame', 'microchipagem', 'farmacia'],
        'petshop' => ['banho', 'tosa', 'racao', 'petisco', 'acessorio', 'brinquedo', 'cama', 'higiene'],
    ];

    public const COBRANCA_POR = ['unidade', 'diaria'];

    protected $table = 'catalogo_itens';

    /** Código da tela de venda: gerado ao cadastrar (id com 4 dígitos), nunca digitado nem vindo da IA. */
    /** "Anti-inflamatório (uso vet.)" → "anti inflamatorio uso vet": a busca ignora maiúscula, acento e pontuação. */
    public static function normalizarBusca(string $texto): string
    {
        $ascii = \Illuminate\Support\Str::ascii(mb_strtolower($texto));

        return trim(preg_replace('/[^a-z0-9]+/', ' ', $ascii));
    }

    protected static function booted(): void
    {
        static::saving(function (self $item) {
            if ($item->isDirty('nome_comercial') || $item->busca === null) {
                $item->busca = self::normalizarBusca((string) $item->nome_comercial);
            }
        });

        static::created(function (self $item) {
            if ($item->codigo === null) {
                $item->forceFill(['codigo' => str_pad((string) $item->id, 4, '0', STR_PAD_LEFT)])->saveQuietly();
            }
        });
    }

    public function agendamentos(): HasMany
    {
        return $this->hasMany(Agendamento::class);
    }

    public function prontuarioItens(): HasMany
    {
        return $this->hasMany(ProntuarioItem::class);
    }

    public function cobrancaItens(): HasMany
    {
        return $this->hasMany(CobrancaItem::class);
    }

    public function vendaItens(): HasMany
    {
        return $this->hasMany(VendaItem::class);
    }

    protected function casts(): array
    {
        return [
            'tenant_id' => 'integer',
            'preco_centavos' => 'integer',
            'estoque' => 'integer',
            'estoque_minimo' => 'integer',
            'controla_estoque' => 'boolean',
            'exige_receita' => 'boolean',
            'permite_desconto' => 'boolean',
            'arquivado_em' => 'datetime',
            'inativado_em' => 'datetime',
        ];
    }
}
