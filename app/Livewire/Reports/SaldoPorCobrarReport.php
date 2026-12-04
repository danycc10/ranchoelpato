<?php

namespace App\Livewire\Reports;

use App\Exports\SaldoPorCobrarExport;
use App\Models\Fraccionamiento;
use App\Models\Propietario;
use App\Services\Reports\MonthlyIncomeReportData;
use Illuminate\Database\Query\Builder;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;
use Livewire\Attributes\Url;
use Livewire\Component;

/**
 * Cuánto falta por recibir de cada fraccionamiento: lo que queda sin pagar de
 * las cuotas de los contratos vigentes, separado en lo que ya venció y lo que
 * está por vencer.
 *
 * Se suma desde las cuotas (monto − pagado − condonado) y no desde
 * saldo_actual, para poder separar vencido de por vencer.
 *
 * No entran: contratos cancelados, donaciones, casos especiales (su situación
 * está sin resolver), los dados de alta solo para documentos ni las cuotas
 * anuladas.
 */
class SaldoPorCobrarReport extends Component
{
    /** Id con el que se pide el detalle de los lotes sin fraccionamiento. */
    public const SIN_FRACCIONAMIENTO = 0;

    public const MESES = [
        1 => 'Enero', 2 => 'Febrero', 3 => 'Marzo', 4 => 'Abril', 5 => 'Mayo', 6 => 'Junio',
        7 => 'Julio', 8 => 'Agosto', 9 => 'Septiembre', 10 => 'Octubre', 11 => 'Noviembre', 12 => 'Diciembre',
    ];

    /** Expresión de lo que falta por pagar de una cuota. */
    private const PENDIENTE = '(cu.monto - COALESCE(cu.pagado_total, 0) - COALESCE(cu.condonado_total, 0))';

    #[Url(as: 'propietario')]
    public ?int $propietarioId = null;

    /** terreno | servicio | todos */
    #[Url]
    public string $tipo = 'terreno';

    #[Url(as: 'finca')]
    public ?int $fraccionamientoId = null;

    /** Años de la tabla por año y mes que se ven abiertos en sus meses. */
    public array $aniosAbiertos = [];

    private ?Collection $cachePorFraccionamiento = null;

    public function mount(): void
    {
        if (! in_array($this->tipo, ['terreno', 'servicio', 'todos'], true)) {
            $this->tipo = 'terreno';
        }

        if ($this->propietarioId === null && auth()->user()?->propietario_id) {
            $this->propietarioId = (int) auth()->user()->propietario_id;
        }

        $this->aniosAbiertos = [(int) now()->year];
    }

    public function updated(string $property): void
    {
        if (in_array($property, ['propietarioId', 'tipo'], true)) {
            $this->fraccionamientoId = null;
        }
    }

    public function verFraccionamiento(?int $id): void
    {
        $this->fraccionamientoId = $this->fraccionamientoId === $id ? null : $id;
    }

    public function abrirAnio(int $anio): void
    {
        $this->aniosAbiertos = in_array($anio, $this->aniosAbiertos, true)
            ? array_values(array_diff($this->aniosAbiertos, [$anio]))
            : collect([...$this->aniosAbiertos, $anio])->sort()->values()->all();
    }

    public function getPropietariosProperty(): Collection
    {
        return Propietario::orderBy('nombre')->get(['id', 'nombre']);
    }

    /** Las cuotas con algo por pagar de los contratos que cuentan. */
    private function cuotasPendientes(): Builder
    {
        return DB::table('cuotas as cu')
            ->join('contratos as c', 'c.id', '=', 'cu.contrato_id')
            ->leftJoin('lotes as l', 'l.id', '=', 'c.lote_id')
            ->leftJoin('fraccionamientos as f', 'f.id', '=', 'l.fraccionamiento_id')
            ->whereNull('c.deleted_at')
            ->where('c.solo_documentos', false)
            ->whereIn('c.estatus', MonthlyIncomeReportData::REPORTABLE_CONTRACT_STATUSES)
            ->where('cu.estatus', '!=', 'anulada')
            ->whereRaw(self::PENDIENTE.' > 0.005')
            ->when($this->tipo !== 'todos', fn ($q) => $q->where('c.tipo', $this->tipo))
            ->when($this->propietarioId, fn ($q) => $q->where('f.propietario_id', $this->propietarioId));
    }

    /** Columnas de dinero que comparten el resumen y el detalle. */
    private function sumas(Builder $query): Builder
    {
        $hoy = now()->toDateString();

        return $query
            ->selectRaw('COUNT(*) as cuotas')
            ->selectRaw('SUM(CASE WHEN cu.fecha_vencimiento <= ? THEN 1 ELSE 0 END) as cuotas_vencidas', [$hoy])
            ->selectRaw('SUM(CASE WHEN cu.fecha_vencimiento <= ? THEN '.self::PENDIENTE.' ELSE 0 END) as vencido', [$hoy])
            ->selectRaw('SUM('.self::PENDIENTE.') as total')
            ->selectRaw('MAX(cu.fecha_vencimiento) as ultima_cuota');
    }

    /** Un renglón por fraccionamiento, del que más debe al que menos. */
    public function getPorFraccionamientoProperty(): Collection
    {
        return $this->cachePorFraccionamiento ??= $this->sumas($this->cuotasPendientes())
            ->selectRaw('f.id as fraccionamiento_id')
            ->selectRaw("COALESCE(f.nombre, 'Sin fraccionamiento') as nombre")
            ->selectRaw('COUNT(DISTINCT c.id) as contratos')
            ->groupBy('f.id', 'f.nombre')
            ->get()
            ->map(fn (object $fila) => $this->numeros($fila) + [
                'fraccionamiento_id' => $fila->fraccionamiento_id === null
                    ? self::SIN_FRACCIONAMIENTO
                    : (int) $fila->fraccionamiento_id,
                'nombre' => (string) $fila->nombre,
                'contratos' => (int) $fila->contratos,
            ])
            ->sortByDesc('total')
            ->values();
    }

    public function getTotalesProperty(): array
    {
        $filas = $this->porFraccionamiento;

        return [
            'contratos' => (int) $filas->sum('contratos'),
            'cuotas' => (int) $filas->sum('cuotas'),
            'cuotas_vencidas' => (int) $filas->sum('cuotas_vencidas'),
            'vencido' => round((float) $filas->sum('vencido'), 2),
            'por_vencer' => round((float) $filas->sum('por_vencer'), 2),
            'total' => round((float) $filas->sum('total'), 2),
            'ultima_cuota' => $filas->max('ultima_cuota'),
        ];
    }

    /** Lo que debe cada contrato; sin fraccionamiento elegido, todos. */
    public function porContrato(?int $fraccionamientoId = null): Collection
    {
        return $this->sumas($this->deFraccionamiento($this->cuotasPendientes(), $fraccionamientoId))
            ->join('clientes as cl', 'cl.id', '=', 'c.cliente_id')
            ->addSelect([
                'c.id', 'c.uuid', 'c.folio_contrato', 'c.tipo', 'c.servicio_tipo', 'c.estatus', 'c.frecuencia', 'c.saldo_actual',
                'cl.nombres', 'cl.apellidos', 'l.manzana', 'l.lote',
            ])
            ->selectRaw("COALESCE(f.nombre, 'Sin fraccionamiento') as fraccionamiento")
            ->selectRaw('MIN(CASE WHEN cu.fecha_vencimiento <= ? THEN cu.fecha_vencimiento END) as debe_desde', [now()->toDateString()])
            ->groupBy(
                'c.id', 'c.uuid', 'c.folio_contrato', 'c.tipo', 'c.servicio_tipo', 'c.estatus', 'c.frecuencia', 'c.saldo_actual',
                'cl.nombres', 'cl.apellidos', 'l.manzana', 'l.lote', 'f.nombre',
            )
            ->get()
            ->map(fn (object $fila) => $this->numeros($fila) + [
                'id' => (int) $fila->id,
                'uuid' => (string) $fila->uuid,
                'folio' => (string) ($fila->folio_contrato ?? ''),
                'tipo' => (string) $fila->tipo,
                'servicio_tipo' => $fila->servicio_tipo,
                'estatus' => (string) $fila->estatus,
                'frecuencia' => (string) ($fila->frecuencia ?? ''),
                'cliente' => trim(($fila->nombres ?? '').' '.($fila->apellidos ?? '')),
                'fraccionamiento' => (string) $fila->fraccionamiento,
                'manzana' => $fila->manzana,
                'lote' => $fila->lote,
                'debe_desde' => $fila->debe_desde ? substr((string) $fila->debe_desde, 0, 10) : null,
                'saldo_actual' => round((float) $fila->saldo_actual, 2),
            ])
            ->sortBy([['vencido', 'desc'], ['total', 'desc']])
            ->values();
    }

    /**
     * Lo pendiente por mes de vencimiento (periodo AAAA-MM), del más viejo al
     * más nuevo; con $porFraccionamiento, un renglón por mes y fraccionamiento.
     */
    public function porMes(?int $fraccionamientoId = null, bool $porFraccionamiento = false): Collection
    {
        // SUBSTR sirve igual en MySQL que en SQLite (pruebas).
        $periodo = 'SUBSTR(cu.fecha_vencimiento, 1, 7)';

        return $this->deFraccionamiento($this->cuotasPendientes(), $fraccionamientoId)
            ->selectRaw("{$periodo} as periodo")
            ->selectRaw('COUNT(*) as cuotas')
            ->selectRaw('SUM('.self::PENDIENTE.') as total')
            ->when($porFraccionamiento, fn ($q) => $q
                ->selectRaw('f.id as fraccionamiento_id')
                ->selectRaw("COALESCE(f.nombre, 'Sin fraccionamiento') as nombre")
                ->groupBy('f.id', 'f.nombre'))
            ->groupByRaw($periodo)
            ->orderBy('periodo')
            ->get();
    }

    /**
     * Tabla dinámica: un renglón por fraccionamiento (en el orden del resumen)
     * y una columna por año, que se abre en sus meses.
     *
     * celdas[fraccionamiento][año] y totales[año] traen ['total' => x, 'meses' => [mes => x]].
     *
     * @return array{anios: array<int, int>, celdas: array<int, array<int, array{total: float, meses: array<int, float>}>>, totales: array<int, array{total: float, meses: array<int, float>}>}
     */
    public function getPivoteProperty(): array
    {
        $anios = [];
        $celdas = [];
        $totales = [];

        foreach ($this->porMes(porFraccionamiento: true) as $fila) {
            [$anio, $mes] = array_map('intval', explode('-', (string) $fila->periodo));
            $id = $fila->fraccionamiento_id === null ? self::SIN_FRACCIONAMIENTO : (int) $fila->fraccionamiento_id;
            $monto = (float) $fila->total;

            $anios[$anio] = $anio;

            self::sumar($celdas[$id][$anio], $mes, $monto);
            self::sumar($totales[$anio], $mes, $monto);
        }

        ksort($anios);

        return ['anios' => array_values($anios), 'celdas' => $celdas, 'totales' => $totales];
    }

    private static function sumar(?array &$celda, int $mes, float $monto): void
    {
        $celda ??= ['total' => 0.0, 'meses' => []];
        $celda['total'] = round($celda['total'] + $monto, 2);
        $celda['meses'][$mes] = round(($celda['meses'][$mes] ?? 0) + $monto, 2);
    }

    private function deFraccionamiento(Builder $query, ?int $fraccionamientoId): Builder
    {
        return $query
            ->when($fraccionamientoId === self::SIN_FRACCIONAMIENTO, fn ($q) => $q->whereNull('f.id'))
            ->when($fraccionamientoId, fn ($q) => $q->where('f.id', $fraccionamientoId));
    }

    public function getContratosProperty(): Collection
    {
        return $this->fraccionamientoId === null ? collect() : $this->porContrato($this->fraccionamientoId);
    }

    public function getFraccionamientoNombreProperty(): ?string
    {
        if ($this->fraccionamientoId === null) {
            return null;
        }

        return $this->fraccionamientoId === self::SIN_FRACCIONAMIENTO
            ? 'Sin fraccionamiento'
            : Fraccionamiento::whereKey($this->fraccionamientoId)->value('nombre');
    }

    private function numeros(object $fila): array
    {
        $total = round((float) $fila->total, 2);
        $vencido = round((float) $fila->vencido, 2);

        return [
            'cuotas' => (int) $fila->cuotas,
            'cuotas_vencidas' => (int) $fila->cuotas_vencidas,
            'vencido' => $vencido,
            'por_vencer' => round($total - $vencido, 2),
            'total' => $total,
            'ultima_cuota' => $fila->ultima_cuota ? substr((string) $fila->ultima_cuota, 0, 10) : null,
        ];
    }

    public function getTituloProperty(): string
    {
        $partes = ['POR COBRAR AL '.now()->format('d/m/Y')];

        $partes[] = match ($this->tipo) {
            'terreno' => 'TERRENOS',
            'servicio' => 'SERVICIOS',
            default => 'TERRENOS Y SERVICIOS',
        };

        if ($this->propietarioId) {
            $partes[] = mb_strtoupper((string) Propietario::whereKey($this->propietarioId)->value('nombre'));
        }

        return implode(' · ', $partes);
    }

    public function exportExcel()
    {
        $contenido = (new SaldoPorCobrarExport(
            titulo: $this->titulo,
            porFraccionamiento: $this->porFraccionamiento,
            totales: $this->totales,
            contratos: $this->porContrato(),
            porMes: $this->porMes(porFraccionamiento: true),
        ))->contenido();

        return response()->streamDownload(
            function () use ($contenido) {
                echo $contenido;
            },
            'por_cobrar_'.now()->format('Y-m-d_H-i').'.xlsx',
            ['Content-Type' => 'application/vnd.openxmlformats-officedocument.spreadsheetml.sheet'],
        );
    }

    public function render()
    {
        return view('livewire.reports.saldo-por-cobrar-report')
            ->layout('layouts.app');
    }
}
