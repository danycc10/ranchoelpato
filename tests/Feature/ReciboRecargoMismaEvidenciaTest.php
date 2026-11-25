<?php

namespace Tests\Feature;

use App\Livewire\Admin\Recibos\Crear;
use App\Livewire\Admin\Recibos\Index as RecibosIndex;
use App\Models\Cliente;
use App\Models\Cuota;
use App\Models\Recibo;
use App\Models\ReciboPago;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Storage;
use Livewire\Livewire;
use PHPUnit\Framework\Attributes\Test;
use Spatie\Permission\Models\Permission;
use Spatie\Permission\Models\Role;
use Tests\TestCase;

/**
 * Pago y recargo en una sola transferencia: el recibo del recargo apunta al
 * mismo comprobante en vez de subirlo otra vez.
 */
class ReciboRecargoMismaEvidenciaTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();

        Storage::fake('private');
    }

    #[Test]
    public function el_recargo_reusa_el_archivo_del_pago(): void
    {
        $datos = $this->contratoConCuotasVencidas();

        $this->cobrar($datos, mismaEvidencia: true)->assertHasNoErrors();

        $principal = ReciboPago::query()->whereHas('recibo', fn ($r) => $r->where('monto', 400))->sole();
        $recargo = ReciboPago::query()->whereHas('recibo', fn ($r) => $r->where('monto', 100))->sole();

        $this->assertNotNull($principal->evidencia_path);
        $this->assertSame($principal->evidencia_path, $recargo->evidencia_path);
        $this->assertSame($principal->evidencia_disk, $recargo->evidencia_disk);

        // Un solo archivo en el servidor.
        $this->assertCount(1, Storage::disk('private')->allFiles('recibos/evidencias'));
    }

    #[Test]
    public function sin_la_casilla_el_recargo_lleva_su_propio_archivo(): void
    {
        $datos = $this->contratoConCuotasVencidas();

        $this->cobrar($datos, mismaEvidencia: false, archivoRecargo: true)->assertHasNoErrors();

        $principal = ReciboPago::query()->whereHas('recibo', fn ($r) => $r->where('monto', 400))->sole();
        $recargo = ReciboPago::query()->whereHas('recibo', fn ($r) => $r->where('monto', 100))->sole();

        $this->assertNotNull($recargo->evidencia_path);
        $this->assertNotSame($principal->evidencia_path, $recargo->evidencia_path);
        $this->assertCount(2, Storage::disk('private')->allFiles('recibos/evidencias'));
    }

    #[Test]
    public function con_la_casilla_y_el_pago_sin_evidencia_no_guarda(): void
    {
        $datos = $this->contratoConCuotasVencidas();

        $this->cobrar($datos, mismaEvidencia: true, archivoPago: false)
            ->assertHasErrors('recargo_evidencia');

        $this->assertSame(0, Recibo::query()->count());
    }

    #[Test]
    public function quitar_la_evidencia_de_uno_no_borra_el_archivo_del_otro(): void
    {
        $datos = $this->contratoConCuotasVencidas();

        $this->cobrar($datos, mismaEvidencia: true)->assertHasNoErrors();

        $principal = ReciboPago::query()->whereHas('recibo', fn ($r) => $r->where('monto', 400))->sole();
        $recargo = ReciboPago::query()->whereHas('recibo', fn ($r) => $r->where('monto', 100))->sole();
        $archivo = $principal->evidencia_path;

        Livewire::actingAs($this->cajero())
            ->test(RecibosIndex::class)
            ->set('reciboPagoEvidenciaId', $recargo->id)
            ->call('eliminarEvidencia');

        $this->assertNull($recargo->fresh()->evidencia_path);
        $this->assertSame($archivo, $principal->fresh()->evidencia_path);
        Storage::disk('private')->assertExists($archivo);

        // Ya nadie más lo usa: ahora sí se borra.
        Livewire::actingAs($this->cajero())
            ->test(RecibosIndex::class)
            ->set('reciboPagoEvidenciaId', $principal->id)
            ->call('eliminarEvidencia');

        Storage::disk('private')->assertMissing($archivo);
    }

    private function cobrar(array $datos, bool $mismaEvidencia, bool $archivoPago = true, bool $archivoRecargo = false)
    {
        $this->actingAs(User::factory()->create());

        $componente = Livewire::test(Crear::class)
            ->set('cliente_id', $datos['cliente_id'])
            ->set('contrato_id', $datos['contrato_id'])
            ->set('lote_id', $datos['lote_id'])
            ->set('tipos_cobro_id', $datos['tipos_cobro_id'])
            ->set('asociarACuota', true)
            ->set('cuotaIds', $datos['cuota_ids'])
            ->set('fecha', now()->toDateString())
            ->set('pagos', [[
                'forma_pago_id' => $datos['forma_pago_id'],
                'cuentas_bancarias_id' => $datos['cuenta_id'],
                'monto' => 400,
                'referencia' => 'TRF-123',
                'evidencia' => null,
                // Sin archivo, el pago solo pasa si se marca "sin evidencia".
                'sin_evidencia' => ! $archivoPago,
                'orden' => 1,
            ]]);

        if ($archivoPago) {
            $componente->set('pagos.0.evidencia', UploadedFile::fake()->image('transferencia.jpg', 400, 600));
        }

        $componente
            ->set('recargo_forma_pago_id', $datos['forma_pago_id'])
            ->set('recargo_cuentas_bancarias_id', $datos['cuenta_id'])
            ->set('recargo_misma_evidencia', $mismaEvidencia);

        if ($archivoRecargo) {
            $componente->set('recargo_evidencia', UploadedFile::fake()->image('recargo.jpg', 400, 600));
        }

        return $componente
            ->set('guardarConRecargoConfirmado', true)
            ->call('guardar');
    }

    private function contratoConCuotasVencidas(): array
    {
        $ahora = now();

        $cliente = Cliente::create(['nombres' => 'Cliente', 'apellidos' => 'Transferencia', 'telefono' => '8781112233']);

        $propietarioId = DB::table('propietarios')->insertGetId([
            'nombre' => 'Propietario', 'created_at' => $ahora, 'updated_at' => $ahora,
        ]);
        $fraccionamientoId = DB::table('fraccionamientos')->insertGetId([
            'propietario_id' => $propietarioId, 'nombre' => 'Fraccionamiento', 'created_at' => $ahora, 'updated_at' => $ahora,
        ]);
        $loteId = DB::table('lotes')->insertGetId([
            'fraccionamiento_id' => $fraccionamientoId, 'lote' => '1', 'clave' => 'LOTE-TRF', 'created_at' => $ahora, 'updated_at' => $ahora,
        ]);

        $contratoId = DB::table('contratos')->insertGetId([
            'cliente_id' => $cliente->id,
            'lote_id' => $loteId,
            'folio_contrato' => 'CONTRATO-TRF',
            'fecha_inicio' => $ahora->copy()->subMonths(3)->toDateString(),
            'frecuencia' => 'mensual',
            'dia_mes' => 1,
            'precio_total' => 400,
            'enganche' => 0,
            'saldo_inicial' => 400,
            'saldo_actual' => 400,
            'monto_pago' => 200,
            'tipo_recargo' => 'fijo',
            'valor_recargo' => 50,
            'frecuencia_recargo_dias' => 30,
            'dias_gracia' => 0,
            'estatus' => 'activo',
            'tipo' => 'servicio',
            'created_at' => $ahora,
            'updated_at' => $ahora,
        ]);

        $cuotaIds = [];

        foreach ([['numero' => 1, 'dias' => 20], ['numero' => 2, 'dias' => 10]] as $fila) {
            $cuotaIds[] = Cuota::create([
                'contrato_id' => $contratoId,
                'numero' => $fila['numero'],
                'fecha_vencimiento' => $ahora->copy()->subDays($fila['dias'])->toDateString(),
                'monto' => 200,
                'estatus' => 'pendiente',
            ])->id;
        }

        $tipoCobroId = DB::table('tipos_cobro')->insertGetId([
            'nombre' => 'SERVICIO - ELECTRICIDAD', 'categoria' => 'servicio', 'created_at' => $ahora, 'updated_at' => $ahora,
        ]);

        $formaPagoId = DB::table('formas_pago')->insertGetId([
            'nombre' => 'TRANSFERENCIA', 'requiere_cuenta' => true, 'created_at' => $ahora, 'updated_at' => $ahora,
        ]);

        $cuentaId = DB::table('cuentas_bancarias')->insertGetId([
            'propietario_id' => $propietarioId, 'alias' => 'BBVA', 'activa' => true, 'created_at' => $ahora, 'updated_at' => $ahora,
        ]);

        return [
            'cliente_id' => $cliente->id,
            'contrato_id' => $contratoId,
            'lote_id' => $loteId,
            'cuota_ids' => $cuotaIds,
            'tipos_cobro_id' => $tipoCobroId,
            'forma_pago_id' => $formaPagoId,
            'cuenta_id' => $cuentaId,
        ];
    }

    private function cajero(): User
    {
        $usuario = User::factory()->create();

        $rol = Role::findOrCreate('admin', 'web');

        foreach (['admin.ver', 'recibos.ver', 'recibos.editar', 'recibos.evidencias'] as $permiso) {
            $rol->givePermissionTo(Permission::findOrCreate($permiso, 'web'));
        }

        return tap($usuario)->assignRole($rol);
    }
}
