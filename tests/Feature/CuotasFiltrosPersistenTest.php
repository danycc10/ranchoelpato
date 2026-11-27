<?php

namespace Tests\Feature;

use App\Livewire\Admin\Cuotas\Index as CuotasIndex;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Livewire\Livewire;
use PHPUnit\Framework\Attributes\Test;
use Spatie\Permission\Models\Permission;
use Spatie\Permission\Models\Role;
use Tests\TestCase;

/**
 * Se filtra Cuotas por un rango, se va a crear un recibo y al regresar el
 * rango debe seguir aplicado.
 */
class CuotasFiltrosPersistenTest extends TestCase
{
    use RefreshDatabase;

    #[Test]
    public function al_volver_sin_filtros_en_la_url_recupera_los_que_tenia(): void
    {
        $usuario = $this->usuario();

        Livewire::actingAs($usuario)
            ->test(CuotasIndex::class)
            ->set('mes', '2026-11')
            ->set('desde', '2026-11-10')
            ->set('hasta', '2026-11-20')
            ->set('estatus', 'vencida');

        // "Ir a cuotas" desde Crear recibo: llega a /cuotas sin query string.
        Livewire::actingAs($usuario)
            ->test(CuotasIndex::class)
            ->assertSet('mes', '2026-11')
            ->assertSet('desde', '2026-11-10')
            ->assertSet('hasta', '2026-11-20')
            ->assertSet('estatus', 'vencida');
    }

    #[Test]
    public function el_rango_de_la_url_no_se_cambia_por_el_mes_completo(): void
    {
        // El botón "atrás" del navegador trae el rango en la URL.
        Livewire::withQueryParams(['mes' => '2026-11', 'desde' => '2026-11-10', 'hasta' => '2026-11-20'])
            ->actingAs($this->usuario())
            ->test(CuotasIndex::class)
            ->assertSet('desde', '2026-11-10')
            ->assertSet('hasta', '2026-11-20');
    }

    #[Test]
    public function la_primera_vez_muestra_el_mes_actual_completo(): void
    {
        Livewire::actingAs($this->usuario())
            ->test(CuotasIndex::class)
            ->assertSet('mes', now()->format('Y-m'))
            ->assertSet('desde', now()->startOfMonth()->toDateString())
            ->assertSet('hasta', now()->endOfMonth()->toDateString());
    }

    #[Test]
    public function limpiar_filtros_tambien_se_recuerda(): void
    {
        $usuario = $this->usuario();

        Livewire::actingAs($usuario)
            ->test(CuotasIndex::class)
            ->set('estatus', 'vencida')
            ->call('limpiarFiltros');

        Livewire::actingAs($usuario)
            ->test(CuotasIndex::class)
            ->assertSet('estatus', 'todas');
    }

    private function usuario(): User
    {
        $usuario = User::factory()->create();
        $rol = Role::findOrCreate('admin', 'web');

        foreach (['admin.ver', 'cuotas.ver'] as $permiso) {
            $rol->givePermissionTo(Permission::findOrCreate($permiso, 'web'));
        }

        return tap($usuario)->assignRole($rol);
    }
}
