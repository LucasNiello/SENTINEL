<?php

namespace Tests\Feature\Clinica;

use App\Models\CategoriaLancamento;
use App\Models\Lancamento;
use App\Services\ResultadosClinica;
use Carbon\CarbonImmutable;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use PHPUnit\Framework\Attributes\DataProvider;
use Tests\TestCase;

class ResultadosDespesasTest extends TestCase
{
    use RefreshDatabase;

    public static function valores(): array
    {
        return [
            'sem despesas' => [[], 0],
            'zero' => [['0.00'], 0],
            'um centavo' => [['0.01'], 1],
            'dez centavos' => [['0.10'], 10],
            'milhar' => [['1234.56'], 123456],
            'limite decimal 10,2' => [['99999999.99'], 9999999999],
            'centavo negativo' => [['-0.01'], -1],
            'negativo' => [['-1234.56'], -123456],
            'limite negativo' => [['-99999999.99'], -9999999999],
            'soma acima do limite de uma linha' => [['99999999.99', '99999999.99', '99999999.99'], 29999999997],
            'sinais mistos' => [['0.01', '0.10', '1234.56', '99999999.99', '-0.01', '-1234.56'], 10000000009],
            'cancelamento exato' => [['99999999.99', '-99999999.99', '0.01'], 1],
        ];
    }

    #[DataProvider('valores')]
    public function test_despesas_e_lucro_em_centavos_exatos(array $valores, int $esperado): void
    {
        $this->assertSame('sqlite', DB::connection()->getDriverName());
        $this->assertSame(':memory:', DB::connection()->getDatabaseName());
        $categoria = CategoriaLancamento::create(['nome' => 'Despesa de teste', 'tipo' => 'despesa', 'tenant_id' => 3]);
        foreach ($valores as $valor) {
            $lancamento = Lancamento::create([
                'descricao' => 'Precisão monetária', 'valor' => $valor, 'status' => 'conciliado',
                'data' => '2026-11-28', 'categoria_lancamento_id' => $categoria->id, 'tenant_id' => 3,
            ]);
            $this->assertSame($valor, $lancamento->fresh()->valor);
        }

        $dia = CarbonImmutable::parse('2026-11-28');
        $resultado = app(ResultadosClinica::class)->resumo(3, $dia->startOfDay(), $dia->endOfDay());
        $this->assertSame($esperado, $resultado['despesas']);
        $this->assertSame(-$esperado, $resultado['lucro']);
        $this->assertSame(0, $resultado['faturamento']);
        $this->assertSame(0, $resultado['liquido']);
    }
}
