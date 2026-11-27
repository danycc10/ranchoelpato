<?php

namespace Tests\Feature;

use App\Livewire\Admin\Contratos\Create;
use App\Models\Cliente;
use App\Models\Fraccionamiento;
use App\Models\Lote;
use App\Models\Propietario;
use App\Models\User;
use App\Services\Contratos\ContratoPlanService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Livewire\Livewire;
use PHPUnit\Framework\Attributes\Test;
use Tests\TestCase;

/**
 * Firmado el miércoles 30/09 con pago en viernes, el primer pago calculado es
 * el 02/10. Cuando se acuerda empezar el 09/10, el calendario debe arrancar
 * ese día con el saldo completo, sin borrar cuotas a mano.
 */
class ContratoFechaPrimerPagoTest extends TestCase
{
    use RefreshDatabase;

    #[Test]
    public function el_calendario_arranca_en_la_fecha_capturada_con_el_saldo_completo(): void
    {
        $plan = ContratoPlanService::generarCuotas($this->datos(['fecha_primer_pago' => '2026-10-09']), null);

        $this->assertSame('2026-10-09', $plan[0]['fecha_vencimiento']);
        $this->assertSame('2026-10-16', $plan[1]['fecha_vencimiento']);
        $this->assertEquals(148500, array_sum(array_column($plan, 'monto')));
        $this->assertCount(372, $plan);
    }

    #[Test]
    public function sin_fecha_capturada_sigue_el_siguiente_dia_de_pago(): void
    {
        $plan = ContratoPlanService::generarCuotas($this->datos(), null);

        $this->assertSame('2026-10-02', $plan[0]['fecha_vencimiento']);
        $this->assertEquals(148500, array_sum(array_column($plan, 'monto')));
    }

    #[Test]
    public function el_alta_usa_la_fecha_capturada_en_el_calendario(): void
    {
        $componente = $this->alta()
            ->assertSet('previewCuotas.0.fecha_vencimiento', '2026-10-02')
            ->set('fecha_primer_pago', '2026-10-09')
            ->assertSet('previewCuotas.0.fecha_vencimiento', '2026-10-09');

        $suma = collect($componente->get('previewCuotas'))->sum('monto');
        $this->assertEquals(148500, $suma);

        $componente->set('step', 1)->call('next')->assertHasNoErrors();
    }

    #[Test]
    public function la_fecha_debe_caer_en_el_dia_de_pago(): void
    {
        $this->alta()
            ->set('fecha_primer_pago', '2026-10-08')
            ->set('step', 1)
            ->call('next')
            ->assertHasErrors('fecha_primer_pago')
            ->assertSee('El primer pago debe caer en viernes.');
    }

    #[Test]
    public function la_fecha_no_puede_ser_antes_del_inicio(): void
    {
        $this->alta()
            ->set('fecha_primer_pago', '2026-09-25')
            ->set('step', 1)
            ->call('next')
            ->assertHasErrors('fecha_primer_pago');
    }

    private function datos(array $extra = []): array
    {
        return array_merge([
            'fecha_inicio' => '2026-09-30',
            'frecuencia' => 'semanal',
            'dia_semana' => 5,
            'dia_mes' => null,
            'saldo_inicial' => 148500,
            'monto_pago' => 400,
        ], $extra);
    }

    private function alta()
    {
        $this->actingAs(User::factory()->create());

        $propietario = Propietario::create(['nombre' => 'El Pato', 'nombre_legal' => 'INMOBILIARIA EL PATO']);
        $fraccionamiento = Fraccionamiento::create(['nombre' => 'Del Norte', 'propietario_id' => $propietario->id]);
        $lote = Lote::create([
            'fraccionamiento_id' => $fraccionamiento->id,
            'manzana' => '1',
            'lote' => '169',
            'clave' => 'M1-L169',
            'estatus' => 'disponible',
        ]);
        $cliente = Cliente::create(['nombres' => 'Maria', 'apellidos' => 'Lopez Garza', 'telefono' => '8781234567']);

        return Livewire::test(Create::class)
            ->set('cliente_id', $cliente->id)
            ->set('fraccionamiento_id', $fraccionamiento->id)
            ->set('manzana', '1')
            ->set('lote_id', $lote->id)
            ->set('fecha_inicio', '2026-09-30')
            ->set('frecuencia', 'semanal')
            ->set('dia_semana', 5)
            ->set('precio_total', 150000)
            ->set('enganche', 1500)
            ->set('monto_pago', 400);
    }
}
