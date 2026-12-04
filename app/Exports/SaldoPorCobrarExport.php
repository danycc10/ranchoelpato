<?php

namespace App\Exports;

use App\Exports\Sheets\SaldoPorCobrarDatosSheet;
use App\Exports\Sheets\SaldoPorCobrarSheet;
use App\Exports\Sheets\SaldoPorCobrarTablaDinamicaSheet;
use App\Exports\Support\TablaDinamicaXlsx;
use App\Livewire\Reports\SaldoPorCobrarReport;
use Illuminate\Support\Carbon;
use Illuminate\Support\Collection;
use Maatwebsite\Excel\Concerns\WithMultipleSheets;
use Maatwebsite\Excel\Excel as Formato;
use Maatwebsite\Excel\Facades\Excel;

class SaldoPorCobrarExport implements WithMultipleSheets
{
    public function __construct(
        public string $titulo,
        public Collection $porFraccionamiento,
        public array $totales,
        public Collection $contratos,
        public Collection $porMes,
    ) {}

    /** Campos de la hoja Datos, de donde lee la tabla dinámica. */
    public const CAMPOS = ['FRACCIONAMIENTO', 'AÑO', 'MES', 'CUOTAS', 'POR_COBRAR'];

    /**
     * El archivo listo para descargar: lo que arma Laravel Excel más la
     * tabla dinámica (fraccionamientos en renglones, años y meses en
     * columnas; solo el año en curso abierto).
     */
    public function contenido(): string
    {
        $anios = array_unique(array_column($this->registros(), 1));

        return TablaDinamicaXlsx::agregar(
            xlsx: Excel::raw($this, Formato::XLSX),
            hojaDatos: SaldoPorCobrarDatosSheet::NOMBRE,
            campos: self::CAMPOS,
            registros: $this->registros(),
            hojaTabla: SaldoPorCobrarTablaDinamicaSheet::NOMBRE,
            celda: SaldoPorCobrarTablaDinamicaSheet::CELDA,
            renglones: [0],
            columnas: [1, 2],
            valores: 4,
            nombreValores: 'Por cobrar',
            orden: [
                0 => $this->porFraccionamiento->pluck('nombre')->all(),
                1 => collect($anios)->sort()->values()->all(),
                2 => array_values(array_map([self::class, 'mes'], array_keys(SaldoPorCobrarReport::MESES))),
            ],
            cerrados: [1 => array_values(array_diff($anios, [(int) now()->year]))],
        );
    }

    /**
     * Un registro por fraccionamiento y mes, ordenado por año y mes.
     *
     * @return array<int, array{0: string, 1: int, 2: string, 3: int, 4: float}>
     */
    public function registros(): array
    {
        return $this->porMes
            ->map(function (object $fila) {
                [$anio, $mes] = array_map('intval', explode('-', (string) $fila->periodo));

                return [(string) $fila->nombre, $anio, self::mes($mes), (int) $fila->cuotas, round((float) $fila->total, 2)];
            })
            ->values()
            ->all();
    }

    private static function mes(int $mes): string
    {
        return mb_strtoupper(mb_substr(SaldoPorCobrarReport::MESES[$mes], 0, 3));
    }

    public function sheets(): array
    {
        $resumen = $this->porFraccionamiento->map(fn (array $f) => [
            $f['nombre'],
            $f['contratos'],
            $f['cuotas'],
            $f['cuotas_vencidas'],
            $f['vencido'],
            $f['por_vencer'],
            $f['total'],
            $this->fecha($f['ultima_cuota']),
        ]);

        $resumen->push([
            'TOTAL',
            $this->totales['contratos'],
            $this->totales['cuotas'],
            $this->totales['cuotas_vencidas'],
            $this->totales['vencido'],
            $this->totales['por_vencer'],
            $this->totales['total'],
            $this->fecha($this->totales['ultima_cuota']),
        ]);

        $contratos = $this->contratos
            ->sortBy([['fraccionamiento', 'asc'], ['manzana', 'asc'], ['lote', 'asc']])
            ->map(fn (array $c) => [
                $c['fraccionamiento'],
                $c['manzana'] ?? '',
                $c['lote'] ?? '',
                $c['folio'],
                $c['cliente'],
                mb_strtoupper($c['servicio_tipo'] ? $c['tipo'].' · '.$c['servicio_tipo'] : $c['tipo']),
                mb_strtoupper($c['estatus']),
                $c['cuotas'],
                $c['cuotas_vencidas'],
                $this->fecha($c['debe_desde']),
                $c['vencido'],
                $c['por_vencer'],
                $c['total'],
                $this->fecha($c['ultima_cuota']),
            ])
            ->values();

        return [
            new SaldoPorCobrarSheet(
                nombre: 'Por fraccionamiento',
                titulo: $this->titulo,
                encabezados: ['FRACCIONAMIENTO', 'CONTRATOS', 'CUOTAS_PENDIENTES', 'CUOTAS_VENCIDAS', 'VENCIDO', 'POR_VENCER', 'TOTAL_POR_COBRAR', 'ULTIMA_CUOTA'],
                filas: $resumen,
                columnasDinero: ['E', 'F', 'G'],
                anchos: ['A' => 30, 'B' => 12, 'C' => 18, 'D' => 16, 'E' => 18, 'F' => 18, 'G' => 20, 'H' => 14],
                ultimaEsTotal: true,
            ),
            new SaldoPorCobrarTablaDinamicaSheet($this->titulo),
            new SaldoPorCobrarSheet(
                nombre: 'Por contrato',
                titulo: $this->titulo,
                encabezados: ['FRACCIONAMIENTO', 'MANZANA', 'LOTE', 'CONTRATO', 'CLIENTE', 'TIPO', 'ESTATUS', 'CUOTAS_PENDIENTES', 'CUOTAS_VENCIDAS', 'DEBE_DESDE', 'VENCIDO', 'POR_VENCER', 'TOTAL_POR_COBRAR', 'ULTIMA_CUOTA'],
                filas: $contratos,
                columnasDinero: ['K', 'L', 'M'],
                anchos: ['A' => 24, 'B' => 10, 'C' => 10, 'D' => 16, 'E' => 34, 'F' => 16, 'G' => 12, 'H' => 18, 'I' => 16, 'J' => 13, 'K' => 16, 'L' => 16, 'M' => 18, 'N' => 13],
            ),
            new SaldoPorCobrarDatosSheet(self::CAMPOS, $this->registros()),
        ];
    }

    private function fecha(?string $fecha): string
    {
        return $fecha ? Carbon::parse($fecha)->format('d/m/Y') : '';
    }
}
