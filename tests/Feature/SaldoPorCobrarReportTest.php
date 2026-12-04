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
use PhpOffice\PhpSpreadsheet\IOFactory;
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
    public function la_tabla_dinamica_va_por_fraccionamiento_y_anio_y_abre_los_meses(): void
    {
        $this->contrato($this->norte, [
            ['2025-12-01', 200, 0],
            ['2026-11-20', 400, 100],
            ['2026-12-04', 400, 0],
            ['2026-12-20', 400, 0],
            ['2027-01-15', 400, 0],
        ]);
        $this->contrato($this->sur, [['2026-12-10', 500, 0]]);

        $componente = Livewire::actingAs(User::factory()->create())
            ->test(SaldoPorCobrarReport::class)
            ->assertSet('aniosAbiertos', [2026])
            ->assertSee('Por año y mes')
            ->assertSee('Total 2026')
            ->assertDontSee('Total 2027');

        $pivote = $componente->get('pivote');
        $this->assertSame([2025, 2026, 2027], $pivote['anios']);

        $norte = $pivote['celdas'][$this->norte->id];
        $this->assertEquals(200.0, $norte[2025]['total']);
        $this->assertEquals(['total' => 1100.0, 'meses' => [11 => 300.0, 12 => 800.0]], $norte[2026]);
        $this->assertEquals(400.0, $norte[2027]['meses'][1]);
        $this->assertArrayNotHasKey(2025, $pivote['celdas'][$this->sur->id]);

        $this->assertEquals(['total' => 1600.0, 'meses' => [11 => 300.0, 12 => 1300.0]], $pivote['totales'][2026]);

        // Se abren y se cierran por separado.
        $componente->call('abrirAnio', 2027)->assertSet('aniosAbiertos', [2026, 2027])->assertSee('Total 2027');
        $componente->call('abrirAnio', 2026)->assertSet('aniosAbiertos', [2027])->assertDontSee('Total 2026');
    }

    #[Test]
    public function exporta_resumen_tabla_dinamica_y_detalle(): void
    {
        Excel::fake();

        $this->contrato($this->norte, [['2026-11-01', 400, 0], ['2026-12-01', 400, 0]]);
        $this->contrato($this->sur, [['2026-12-10', 500, 0], ['2027-03-10', 500, 0]]);

        Livewire::actingAs(User::factory()->create())
            ->test(SaldoPorCobrarReport::class)
            ->call('exportExcel');

        Excel::assertDownloaded('por_cobrar_2026-12-04_12-00.xlsx', function (SaldoPorCobrarExport $export) {
            [$resumen, $pivote, $detalle] = $export->sheets();

            $this->assertCount(3, $resumen->collection());   // dos fraccionamientos + total
            $this->assertCount(2, $detalle->collection());

            // Título, años, meses, Del Sur (debe más), Del Norte y total.
            $filas = $pivote->array();
            $this->assertCount(6, $filas);
            $this->assertSame([2026, 2027], [$filas[1][1], $filas[1][14]]);
            $this->assertSame(['ENE', 'TOTAL 2026', 'TOTAL 2027', ''], [$filas[2][1], $filas[2][13], $filas[2][26], $filas[2][27]]);

            // Columna B = enero 2026: noviembre es la L, diciembre la M, el año la N.
            $this->assertEquals(['Del Norte', 400.0, 400.0, 800.0], [$filas[4][0], $filas[4][11], $filas[4][12], $filas[4][13]]);
            $this->assertEquals(['Del Sur', 500.0, 500.0, 1000.0], [$filas[3][0], $filas[3][12], $filas[3][16], $filas[3][27]]);
            $this->assertEquals(['TOTAL', 1300.0, 500.0, 1800.0], [$filas[5][0], $filas[5][13], $filas[5][26], $filas[5][27]]);

            return true;
        });
    }

    #[Test]
    public function en_excel_los_meses_del_anio_en_curso_salen_abiertos_y_los_demas_agrupados(): void
    {
        $this->contrato($this->norte, [['2026-12-01', 400, 0], ['2027-03-10', 500, 0]]);

        $componente = Livewire::actingAs(User::factory()->create())->test(SaldoPorCobrarReport::class);

        $archivo = tempnam(sys_get_temp_dir(), 'pc').'.xlsx';
        file_put_contents($archivo, Excel::raw(new SaldoPorCobrarExport(
            titulo: 'PRUEBA',
            porFraccionamiento: $componente->get('porFraccionamiento'),
            totales: $componente->get('totales'),
            contratos: collect(),
            pivote: $componente->get('pivote'),
        ), \Maatwebsite\Excel\Excel::XLSX));

        $hoja = IOFactory::load($archivo)->getSheetByName('Por año y mes');
        unlink($archivo);

        // 2026: B..M meses, N total. 2027: O..Z meses, AA total.
        $this->assertSame('2026', (string) $hoja->getCell('B2')->getValue());
        $this->assertSame('TOTAL 2027', $hoja->getCell('AA3')->getValue());
        $this->assertTrue($hoja->getColumnDimension('M')->getVisible());
        $this->assertSame(1, $hoja->getColumnDimension('M')->getOutlineLevel());
        $this->assertFalse($hoja->getColumnDimension('Q')->getVisible());
        $this->assertSame(1, $hoja->getColumnDimension('Q')->getOutlineLevel());
        $this->assertTrue($hoja->getColumnDimension('AA')->getCollapsed());
        $this->assertEquals(500, $hoja->getCell('AA4')->getValue());
        $this->assertEquals(900, $hoja->getCell('AB4')->getValue());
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
