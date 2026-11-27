<?php

namespace Tests\Feature;

use App\Livewire\Admin\Contratos\Create;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Livewire\Livewire;
use PHPUnit\Framework\Attributes\Test;
use Tests\TestCase;

/**
 * En producción se borró la primera cuota del calendario manual para mover
 * la fecha del primer pago: el contrato quedó con 148,500 de saldo y cuotas
 * por 148,100. El calendario manual ya no se puede guardar si no cuadra.
 */
class ContratoCalendarioManualCuadraTest extends TestCase
{
    use RefreshDatabase;

    #[Test]
    public function no_deja_avanzar_si_falta_una_cuota(): void
    {
        $this->componente([
            ['fecha_vencimiento' => '2026-10-09', 'monto' => 400],
            ['fecha_vencimiento' => '2026-10-16', 'monto' => 400],
        ], saldo: 1200)
            ->call('next')
            ->assertHasErrors('previewCuotas')
            ->assertSee('faltan $400.00');
    }

    #[Test]
    public function no_deja_avanzar_si_sobra(): void
    {
        $this->componente([
            ['fecha_vencimiento' => '2026-10-09', 'monto' => 400],
            ['fecha_vencimiento' => '2026-10-16', 'monto' => 400],
            ['fecha_vencimiento' => '2026-10-23', 'monto' => 500],
        ], saldo: 1200)
            ->call('next')
            ->assertHasErrors('previewCuotas')
            ->assertSee('sobran $100.00');
    }

    #[Test]
    public function deja_avanzar_si_las_cuotas_suman_el_saldo(): void
    {
        $this->componente([
            ['fecha_vencimiento' => '2026-10-09', 'monto' => 400],
            ['fecha_vencimiento' => '2026-10-16', 'monto' => 400],
            ['fecha_vencimiento' => '2026-10-23', 'monto' => 400],
        ], saldo: 1200)
            ->call('next')
            ->assertHasNoErrors('previewCuotas');
    }

    private function componente(array $cuotas, float $saldo)
    {
        $this->actingAs(User::factory()->create());

        return Livewire::test(Create::class)
            ->set('precio_total', $saldo + 1500)
            ->set('enganche', 1500)
            ->set('monto_pago', 400)
            ->assertSet('saldo_inicial', $saldo)
            ->set('usar_configuracion_manual', true)
            ->set('previewCuotas', collect($cuotas)->map(fn ($c, $i) => $c + [
                'numero' => $i + 1,
                'concepto' => null,
                'es_anualidad' => false,
            ])->all())
            ->set('step', 3);
    }
}
