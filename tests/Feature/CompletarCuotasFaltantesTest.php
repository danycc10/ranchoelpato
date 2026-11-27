<?php

namespace Tests\Feature;

use App\Models\Cliente;
use App\Models\Contrato;
use App\Models\ContratoHistorial;
use App\Models\Cuota;
use App\Models\Fraccionamiento;
use App\Models\Lote;
use App\Models\Propietario;
use Carbon\Carbon;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Str;
use PHPUnit\Framework\Attributes\Test;
use Tests\TestCase;

/**
 * Contratos dados de alta borrando la primera cuota del calendario manual:
 * saldo inicial 148,500 pero cuotas por 148,100.
 */
class CompletarCuotasFaltantesTest extends TestCase
{
    use RefreshDatabase;

    #[Test]
    public function sin_aplicar_no_cambia_nada(): void
    {
        $contrato = $this->contratoCorto();

        $this->artisan('app:completar-cuotas-faltantes')
            ->expectsOutputToContain('#371 $100.00→$400.00; +#372 $100.00 18/11/2033')
            ->expectsOutputToContain('No se guardó nada')
            ->assertSuccessful();

        $this->assertEquals(148100, $contrato->cuotas()->sum('monto'));
        $this->assertSame(371, $contrato->cuotas()->count());
    }

    #[Test]
    public function completa_la_ultima_y_agrega_la_que_falta_sin_mover_fechas(): void
    {
        $contrato = $this->contratoCorto();

        $this->artisan('app:completar-cuotas-faltantes', ['--aplicar' => true])->assertSuccessful();

        $cuotas = $contrato->cuotas()->orderBy('numero')->get();

        $this->assertCount(372, $cuotas);
        $this->assertEquals(148500, $cuotas->sum('monto'));
        $this->assertSame('2026-10-09', $cuotas->first()->fecha_vencimiento->toDateString());
        $this->assertEquals(400, $cuotas[370]->monto);
        $this->assertSame('2033-11-11', $cuotas[370]->fecha_vencimiento->toDateString());
        $this->assertEquals(100, $cuotas[371]->monto);
        $this->assertSame('2033-11-18', $cuotas[371]->fecha_vencimiento->toDateString());

        // Lo pagado y el saldo actual ya estaban bien.
        $this->assertSame(8, $cuotas->where('estatus', 'pagada')->count());
        $this->assertEquals(145300, $contrato->fresh()->saldo_actual);

        $historial = ContratoHistorial::where('contrato_id', $contrato->id)->sole();
        $this->assertSame('correccion_cuotas_faltantes', $historial->tipo);
        $this->assertSame(1, (int) $historial->cuotas_creadas);
    }

    #[Test]
    public function si_el_saldo_se_recalculo_con_las_cuotas_cortas_tambien_lo_corrige(): void
    {
        // Al anular un recibo el saldo se recalcula desde las cuotas, que
        // estaban cortas: le faltan los mismos 400.
        $contrato = $this->contratoCorto(saldoActual: 144900);

        $this->artisan('app:completar-cuotas-faltantes', ['--aplicar' => true])->assertSuccessful();

        $this->assertEquals(145300, $contrato->fresh()->saldo_actual);
        $this->assertEquals(148500, $contrato->cuotas()->sum('monto'));
    }

    #[Test]
    public function con_un_hueco_en_las_fechas_lo_deja_para_revisar(): void
    {
        $contrato = $this->contratoCorto();
        $contrato->cuotas()->where('numero', '>', 100)->get()->each(fn (Cuota $c) => $c->update([
            'fecha_vencimiento' => Carbon::parse($c->fecha_vencimiento)->addWeek(),
        ]));

        $this->artisan('app:completar-cuotas-faltantes', ['--aplicar' => true])
            ->expectsOutputToContain('REVISAR: hueco entre')
            ->assertSuccessful();

        $this->assertEquals(148100, $contrato->cuotas()->sum('monto'));
        $this->assertSame(0, ContratoHistorial::where('contrato_id', $contrato->id)->count());
    }

    #[Test]
    public function si_el_saldo_no_cuadra_lo_deja_para_revisar(): void
    {
        $contrato = $this->contratoCorto(saldoActual: 140000);

        $this->artisan('app:completar-cuotas-faltantes', ['--aplicar' => true])
            ->expectsOutputToContain('REVISAR: el saldo actual no cuadra')
            ->assertSuccessful();

        $this->assertEquals(148100, $contrato->cuotas()->sum('monto'));
    }

    #[Test]
    public function no_toca_contratos_que_ya_cuadran(): void
    {
        $contrato = $this->contratoCorto();
        $contrato->cuotas()->where('numero', 371)->update(['monto' => 500]);

        $this->artisan('app:completar-cuotas-faltantes')
            ->expectsOutput('No hay contratos con cuotas faltantes.')
            ->assertSuccessful();
    }

    /**
     * Como el contrato 993: 150,000 con 1,500 de enganche, 400 semanales
     * desde el 09/10/2026, 8 pagadas, y la última de 100 (371 cuotas).
     */
    private function contratoCorto(float $saldoActual = 145300): Contrato
    {
        $propietario = Propietario::create(['nombre' => 'El Pato', 'nombre_legal' => 'INMOBILIARIA EL PATO']);
        $fraccionamiento = Fraccionamiento::create(['nombre' => 'Del Norte', 'propietario_id' => $propietario->id]);
        $lote = Lote::create(['fraccionamiento_id' => $fraccionamiento->id, 'manzana' => '1', 'lote' => '169', 'clave' => 'M1-L169']);
        $cliente = Cliente::create(['nombres' => 'Maria', 'apellidos' => 'Lopez Garza', 'telefono' => '8781234567']);

        $contrato = Contrato::create([
            'cliente_id' => $cliente->id,
            'lote_id' => $lote->id,
            'folio_contrato' => 'CT-PRUEBA',
            'fecha_inicio' => '2026-09-30',
            'frecuencia' => 'semanal',
            'dia_semana' => 5,
            'precio_total' => 150000,
            'enganche' => 1500,
            'saldo_inicial' => 148500,
            'saldo_actual' => $saldoActual,
            'monto_pago' => 400,
            'tipo_recargo' => 'fijo',
            'valor_recargo' => 50,
            'dias_gracia' => 0,
            'estatus' => 'activo',
        ]);

        $fecha = Carbon::parse('2026-10-09');
        $filas = [];

        for ($n = 1; $n <= 371; $n++) {
            $pagada = $n <= 8;
            $filas[] = [
                'uuid' => (string) Str::uuid(),
                'contrato_id' => $contrato->id,
                'numero' => $n,
                'fecha_vencimiento' => $fecha->toDateString(),
                'monto' => $n === 371 ? 100 : 400,
                'pagado_total' => $pagada ? 400 : 0,
                'recargo_aplicado' => 0,
                'estatus' => $pagada ? 'pagada' : 'pendiente',
                'es_anualidad' => false,
                'created_at' => now(),
                'updated_at' => now(),
            ];
            $fecha = $fecha->copy()->addWeek();
        }

        Cuota::insert($filas);

        return $contrato;
    }
}
