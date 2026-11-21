<?php

namespace Tests\Feature;

use App\Livewire\Admin\Cuotas\Index as CuotasIndex;
use App\Models\Cliente;
use App\Models\Contrato;
use App\Models\Cuota;
use App\Models\Fraccionamiento;
use App\Models\Lote;
use App\Models\Propietario;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Livewire\Livewire;
use PHPUnit\Framework\Attributes\Test;
use Spatie\Permission\Models\Permission;
use Spatie\Permission\Models\Role;
use Tests\TestCase;

class CuotasFiltroFincaTest extends TestCase
{
    use RefreshDatabase;

    #[Test]
    public function filtra_las_cuotas_por_finca(): void
    {
        $propietario = Propietario::create(['nombre' => 'El Pato']);
        $pato = $this->finca($propietario, 'Rancho El Pato');
        $bosque = $this->finca($propietario, 'El Bosque');

        $this->cuota($pato, 'Cardona');
        $this->cuota($bosque, 'Zamarripa');

        Livewire::actingAs($this->usuario())
            ->test(CuotasIndex::class)
            ->set('mes', '2026-11')
            ->assertSee('Cardona')
            ->assertSee('Zamarripa')
            ->set('fraccionamiento_id', $bosque->id)
            ->assertSee('Zamarripa')
            ->assertDontSee('Cardona')
            ->call('limpiarFiltros')
            ->assertSet('fraccionamiento_id', null);
    }

    #[Test]
    public function cambiar_a_otro_propietario_suelta_la_finca_que_no_es_suya(): void
    {
        $pato = $this->finca(Propietario::create(['nombre' => 'El Pato']), 'Rancho El Pato');
        $otro = Propietario::create(['nombre' => 'Otro']);
        $this->finca($otro, 'El Bosque');

        Livewire::actingAs($this->usuario())
            ->test(CuotasIndex::class)
            ->set('fraccionamiento_id', $pato->id)
            ->set('propietario_id', $pato->propietario_id)
            ->assertSet('fraccionamiento_id', $pato->id)
            ->set('propietario_id', $otro->id)
            ->assertSet('fraccionamiento_id', null)
            // La lista de fincas solo trae las del propietario elegido.
            ->assertViewHas('fraccionamientos', fn ($fincas) => $fincas->pluck('nombre')->all() === ['El Bosque']);
    }

    private function finca(Propietario $propietario, string $nombre): Fraccionamiento
    {
        return Fraccionamiento::create(['propietario_id' => $propietario->id, 'nombre' => $nombre]);
    }

    private function cuota(Fraccionamiento $finca, string $apellido): Cuota
    {
        $lote = Lote::create([
            'fraccionamiento_id' => $finca->id,
            'manzana' => '1',
            'lote' => (string) $finca->id,
            'clave' => 'F'.$finca->id.'-L1',
        ]);

        $cliente = Cliente::create(['nombres' => 'Dora', 'apellidos' => $apellido]);

        $contrato = Contrato::create([
            'cliente_id' => $cliente->id,
            'lote_id' => $lote->id,
            'folio_contrato' => 'CT-'.$finca->id,
            'fecha_inicio' => '2026-01-10',
            'frecuencia' => 'mensual',
            'dia_mes' => 10,
            'precio_total' => 90000,
            'enganche' => 0,
            'saldo_inicial' => 90000,
            'saldo_actual' => 90000,
            'monto_pago' => 1500,
            'tipo_recargo' => 'fijo',
            'valor_recargo' => 100,
            'dias_gracia' => 0,
            'estatus' => 'activo',
            'tipo' => 'terreno',
        ]);

        return Cuota::create([
            'contrato_id' => $contrato->id,
            'numero' => 1,
            'fecha_vencimiento' => '2026-11-10',
            'monto' => 1500,
            'estatus' => 'pendiente',
        ]);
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
