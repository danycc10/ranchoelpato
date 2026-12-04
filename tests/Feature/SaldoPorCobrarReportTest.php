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
    public function descarga_el_excel(): void
    {
        $this->contrato($this->norte, [['2026-11-01', 400, 0]]);

        Livewire::actingAs(User::factory()->create())
            ->test(SaldoPorCobrarReport::class)
            ->call('exportExcel')
            ->assertFileDownloaded('por_cobrar_2026-12-04_12-00.xlsx');
    }

    #[Test]
    public function el_excel_trae_una_tabla_dinamica_de_verdad(): void
    {
        $this->contrato($this->norte, [['2026-11-01', 400, 0], ['2026-12-01', 400, 0]]);
        $this->contrato($this->sur, [['2025-12-10', 300, 0], ['2026-12-10', 500, 0], ['2027-03-10', 500, 0]]);

        $componente = Livewire::actingAs(User::factory()->create())->test(SaldoPorCobrarReport::class);
        $export = new SaldoPorCobrarExport(
            titulo: 'PRUEBA',
            porFraccionamiento: $componente->get('porFraccionamiento'),
            totales: $componente->get('totales'),
            contratos: collect(),
            porMes: $componente->instance()->porMes(porFraccionamiento: true),
        );

        // Datos de la tabla: uno por fraccionamiento y mes.
        $this->assertEquals([
            ['Del Sur', 2025, 'DIC', 1, 300.0],
            ['Del Norte', 2026, 'NOV', 1, 400.0],
            ['Del Norte', 2026, 'DIC', 1, 400.0],
            ['Del Sur', 2026, 'DIC', 1, 500.0],
            ['Del Sur', 2027, 'MAR', 1, 500.0],
        ], $export->registros());

        $archivo = tempnam(sys_get_temp_dir(), 'pc').'.xlsx';
        file_put_contents($archivo, $export->contenido());

        try {
            $zip = new \ZipArchive;
            $this->assertTrue($zip->open($archivo));

            $tabla = $zip->getFromName('xl/pivotTables/pivotTable1.xml');
            $cache = $zip->getFromName('xl/pivotCache/pivotCacheDefinition1.xml');
            $this->assertNotFalse($tabla);
            $this->assertNotFalse($zip->getFromName('xl/pivotCache/pivotCacheRecords1.xml'));
            $this->assertStringContainsString('<pivotCaches>', $zip->getFromName('xl/workbook.xml'));
            $this->assertStringContainsString('pivotTable+xml', $zip->getFromName('[Content_Types].xml'));

            // Lee de la hoja Datos (encabezado + 5 registros) y se arma en «Tabla dinámica».
            $this->assertStringContainsString('<worksheetSource ref="A1:E6" sheet="Datos"/>', $cache);
            $this->assertStringContainsString('recordCount="5"', $cache);
            $this->assertStringContainsString('<location ref="A4:A4"', $tabla);

            // Del Sur debe más: va primero. Años 2025, 2026, 2027: solo 2026 abierto.
            $this->assertStringContainsString('<sharedItems count="2"><s v="Del Sur"/><s v="Del Norte"/></sharedItems>', $cache);
            $this->assertStringContainsString('<item x="0" sd="0"/><item x="1"/><item x="2" sd="0"/>', $tabla);
            $this->assertStringContainsString('<s v="MAR"/><s v="NOV"/><s v="DIC"/>', $cache);
            $zip->close();

            $libro = IOFactory::load($archivo);
            $this->assertSame(['Por fraccionamiento', 'Tabla dinámica', 'Por contrato', 'Datos'], $libro->getSheetNames());
            $this->assertSame('FRACCIONAMIENTO', $libro->getSheetByName('Datos')->getCell('A1')->getValue());
        } finally {
            @unlink($archivo);
        }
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
