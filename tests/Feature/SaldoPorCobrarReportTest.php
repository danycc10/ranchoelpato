<?php

namespace Tests\Feature;

use App\Exports\SaldoPorCobrarExport;
use App\Livewire\Reports\SaldoPorCobrarReport;
use App\Models\Cliente;
use App\Models\Contrato;
use App\Models\Cuota;
use App\Models\Fraccionamiento;
use App\Models\Lote;
use App\Models\Propietario;
use App\Models\User;
use Carbon\Carbon;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Str;
use Livewire\Livewire;
use Maatwebsite\Excel\Facades\Excel;
use PHPUnit\Framework\Attributes\Test;
use Spatie\Permission\Models\Permission;
use Tests\TestCase;

class SaldoPorCobrarReportTest extends TestCase
{
    use RefreshDatabase;

    private int $folio = 0;

    private Propietario $pato;

    private Fraccionamiento $norte;

    private Fraccionamiento $sur;

    protected function setUp(): void
    {
        parent::setUp();

        Carbon::setTestNow('2026-12-04 12:00:00');

        $this->pato = Propietario::create(['nombre' => 'El Pato', 'nombre_legal' => 'INMOBILIARIA EL PATO']);
        $otro = Propietario::create(['nombre' => 'Otro', 'nombre_legal' => 'OTRO SA']);
        $this->norte = Fraccionamiento::create(['nombre' => 'Del Norte', 'propietario_id' => $this->pato->id]);
        $this->sur = Fraccionamiento::create(['nombre' => 'Del Sur', 'propietario_id' => $otro->id]);
    }

    protected function tearDown(): void
    {
        Carbon::setTestNow();

        parent::tearDown();
    }

    #[Test]
    public function se_abre_desde_reportes(): void
    {
        $usuario = User::factory()->create();
        $usuario->givePermissionTo(Permission::findOrCreate('reportes.ver', 'web'));

        $this->actingAs($usuario)->get(route('reportes.index'))->assertOk()->assertSee('Por cobrar por fraccionamiento');
        $this->actingAs($usuario)->get(route('reportes.por.cobrar'))->assertOk()->assertSee('Total por cobrar');
    }

    #[Test]
    public function suma_lo_que_falta_por_fraccionamiento_separando_lo_vencido(): void
    {
        // Norte: vencida de 400 con 100 abonados, una que vence hoy, una pagada,
        // una condonada a medias y una futura.
        $a = $this->contrato($this->norte, [
            ['2026-11-20', 400, 100],
            ['2026-12-04', 400, 0],
            ['2026-10-01', 400, 400, 'pagada'],
            ['2026-12-20', 400, 0, 'pendiente', 150],
            ['2027-01-15', 400, 0],
        ]);
        // Norte: solo futuras.
        $this->contrato($this->norte, [['2027-02-01', 1000, 0]]);
        // Sur: una vencida.
        $this->contrato($this->sur, [['2026-11-01', 500, 0]]);

        // No cuentan: cancelado, caso especial, solo documentos, cuota anulada, borrado.
        $this->contrato($this->norte, [['2026-11-01', 9000, 0]], ['estatus' => 'cancelado']);
        $this->contrato($this->norte, [['2026-11-01', 9000, 0]], ['estatus' => Contrato::ESTATUS_ESPECIAL]);
        $this->contrato($this->norte, [['2026-11-01', 9000, 0]], ['solo_documentos' => true]);
        $this->contrato($this->norte, [['2026-11-01', 9000, 0, 'anulada']]);
        $this->contrato($this->norte, [['2026-11-01', 9000, 0]])->delete();

        $componente = Livewire::actingAs(User::factory()->create())->test(SaldoPorCobrarReport::class);

        $filas = $componente->get('porFraccionamiento')->keyBy('nombre');
        $this->assertSame(['Del Norte', 'Del Sur'], $filas->keys()->all());

        $norte = $filas['Del Norte'];
        $this->assertSame(2, $norte['contratos']);
        $this->assertSame(5, $norte['cuotas']);
        $this->assertSame(2, $norte['cuotas_vencidas']);
        $this->assertEquals(700.0, $norte['vencido']);
        $this->assertEquals(1650.0, $norte['por_vencer']);
        $this->assertEquals(2350.0, $norte['total']);
        $this->assertSame('2027-02-01', $norte['ultima_cuota']);

        $this->assertEquals(500.0, $filas['Del Sur']['vencido']);

        $totales = $componente->get('totales');
        $this->assertSame(3, $totales['contratos']);
        $this->assertEquals(1200.0, $totales['vencido']);
        $this->assertEquals(2850.0, $totales['total']);

        // Detalle: el que debe primero va arriba.
        $componente->call('verFraccionamiento', $this->norte->id)->assertSee($a->folio_contrato);
        $contratos = $componente->get('contratos');
        $this->assertCount(2, $contratos);
        $this->assertSame($a->id, $contratos[0]['id']);
        $this->assertSame('2026-11-20', $contratos[0]['debe_desde']);
        $this->assertEquals(1350.0, $contratos[0]['total']);
    }

    #[Test]
    public function filtra_por_propietario_y_por_tipo_de_contrato(): void
    {
        $terreno = $this->contrato($this->norte, [['2026-11-01', 400, 0]]);
        $this->contrato($this->norte, [['2026-11-01', 250, 0]], [
            'tipo' => 'servicio',
            'servicio_tipo' => 'electricidad',
            'contrato_base_id' => $terreno->id,
        ]);
        $this->contrato($this->sur, [['2026-11-01', 500, 0]]);

        $componente = Livewire::actingAs(User::factory()->create())->test(SaldoPorCobrarReport::class);
        $this->assertEquals(900.0, $componente->get('totales')['total']);

        $componente->set('tipo', 'servicio');
        $this->assertEquals(250.0, $componente->get('totales')['total']);

        $componente->set('tipo', 'todos');
        $this->assertEquals(1150.0, $componente->get('totales')['total']);

        $componente->set('propietarioId', $this->pato->id);
        $this->assertEquals(650.0, $componente->get('totales')['total']);
        $this->assertSame(['Del Norte'], $componente->get('porFraccionamiento')->pluck('nombre')->all());
    }

    #[Test]
    public function desglosa_por_anio_y_mes_de_todos_o_del_fraccionamiento_elegido(): void
    {
        $this->contrato($this->norte, [
            ['2026-11-20', 400, 100],
            ['2026-12-04', 400, 0],
            ['2026-12-20', 400, 0],
            ['2027-01-15', 400, 0],
        ]);
        $this->contrato($this->sur, [['2026-12-10', 500, 0]]);

        $componente = Livewire::actingAs(User::factory()->create())->test(SaldoPorCobrarReport::class);

        [$a2026, $a2027] = $componente->get('porAnioMes');
        $this->assertSame(2026, $a2026['anio']);
        $this->assertEquals(300.0, $a2026['meses'][11]['total']);
        $this->assertEquals(1300.0, $a2026['meses'][12]['total']);
        $this->assertSame(3, $a2026['meses'][12]['cuotas']);
        $this->assertEquals(1600.0, $a2026['total']);
        $this->assertEquals(400.0, $a2027['meses'][1]['total']);

        $componente->call('verFraccionamiento', $this->sur->id)->assertSee('Por año y mes');
        $soloSur = $componente->get('porAnioMes');
        $this->assertCount(1, $soloSur);
        $this->assertEquals([12 => ['total' => 500.0, 'cuotas' => 1]], $soloSur[0]['meses']);
    }

    #[Test]
    public function exporta_resumen_detalle_y_meses(): void
    {
        Excel::fake();

        $this->contrato($this->norte, [['2026-11-01', 400, 0], ['2026-12-01', 400, 0]]);
        $this->contrato($this->sur, [['2026-12-10', 500, 0]]);

        Livewire::actingAs(User::factory()->create())
            ->test(SaldoPorCobrarReport::class)
            ->call('exportExcel');

        Excel::assertDownloaded('por_cobrar_2026-12-04_12-00.xlsx', function (SaldoPorCobrarExport $export) {
            [$resumen, $detalle, $meses] = $export->sheets();

            $this->assertCount(3, $resumen->collection());   // dos fraccionamientos + total
            $this->assertCount(2, $detalle->collection());
            $this->assertSame(['AÑO', 'MES', 'DEL NORTE', 'DEL SUR', 'TOTAL'], $meses->headings());
            $this->assertEquals([
                [2026, 'NOVIEMBRE', 400.0, 0.0, 400.0],
                [2026, 'DICIEMBRE', 400.0, 500.0, 900.0],
                ['TOTAL', '', 800.0, 500.0, 1300.0],
            ], $meses->collection()->all());

            return true;
        });
    }

    /**
     * @param  array<int, array{0: string, 1: float, 2: float, 3?: string, 4?: float}>  $cuotas  [vence, monto, pagado, estatus, condonado]
     */
    private function contrato(Fraccionamiento $fraccionamiento, array $cuotas, array $extra = []): Contrato
    {
        $n = ++$this->folio;
        $lote = Lote::create(['fraccionamiento_id' => $fraccionamiento->id, 'manzana' => '1', 'lote' => (string) $n, 'clave' => "M1-L{$n}"]);
        $cliente = Cliente::create(['nombres' => "Cliente {$n}", 'apellidos' => 'Prueba', 'telefono' => '8780000000']);

        $contrato = Contrato::create($extra + [
            'cliente_id' => $cliente->id,
            'lote_id' => $lote->id,
            'folio_contrato' => "CT-{$n}",
            'fecha_inicio' => '2026-01-01',
            'frecuencia' => 'mensual',
            'dia_mes' => 1,
            'precio_total' => 10000,
            'enganche' => 0,
            'saldo_inicial' => 10000,
            'saldo_actual' => 10000,
            'monto_pago' => 400,
            'tipo_recargo' => 'fijo',
            'valor_recargo' => 0,
            'dias_gracia' => 0,
            'estatus' => 'activo',
            'tipo' => 'terreno',
        ]);

        foreach ($cuotas as $i => $c) {
            Cuota::insert([
                'uuid' => (string) Str::uuid(),
                'contrato_id' => $contrato->id,
                'numero' => $i + 1,
                'fecha_vencimiento' => $c[0],
                'monto' => $c[1],
                'pagado_total' => $c[2],
                'condonado_total' => $c[4] ?? 0,
                'recargo_aplicado' => 0,
                'estatus' => $c[3] ?? ($c[2] > 0 ? 'parcial' : 'pendiente'),
                'es_anualidad' => false,
                'created_at' => now(),
                'updated_at' => now(),
            ]);
        }

        return $contrato;
    }
}
