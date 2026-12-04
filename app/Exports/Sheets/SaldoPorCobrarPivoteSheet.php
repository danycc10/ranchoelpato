<?php

namespace App\Exports\Sheets;

use App\Livewire\Reports\SaldoPorCobrarReport;
use Illuminate\Support\Collection;
use Maatwebsite\Excel\Concerns\FromArray;
use Maatwebsite\Excel\Concerns\WithEvents;
use Maatwebsite\Excel\Concerns\WithTitle;
use Maatwebsite\Excel\Events\AfterSheet;
use PhpOffice\PhpSpreadsheet\Cell\Coordinate;
use PhpOffice\PhpSpreadsheet\Style\Alignment;
use PhpOffice\PhpSpreadsheet\Style\Border;
use PhpOffice\PhpSpreadsheet\Style\Fill;

/**
 * La tabla por año y mes como en pantalla: un renglón por fraccionamiento y
 * una columna por año; los meses de cada año van agrupados con el +/− de
 * Excel y solo el año en curso sale abierto.
 */
class SaldoPorCobrarPivoteSheet implements FromArray, WithEvents, WithTitle
{
    private const FORMATO = '"$"#,##0.00;-"$"#,##0.00;"—"';

    /** Renglón donde empiezan los fraccionamientos: título y dos de encabezado. */
    private const PRIMER_RENGLON = 4;

    /**
     * @param  array{anios: array<int, int>, celdas: array, totales: array}  $pivote
     */
    public function __construct(
        public string $titulo,
        public array $pivote,
        public Collection $porFraccionamiento,
        public float $total,
        public int $anioAbierto,
        public string $mesActual,
    ) {}

    public function title(): string
    {
        return 'Por año y mes';
    }

    public function array(): array
    {
        $anios = $this->pivote['anios'];
        $encabezadoAnios = ['FRACCIONAMIENTO'];
        $encabezadoMeses = [''];

        foreach ($anios as $anio) {
            foreach (SaldoPorCobrarReport::MESES as $mes => $nombre) {
                $encabezadoAnios[] = $mes === 1 ? $anio : '';
                $encabezadoMeses[] = mb_strtoupper(mb_substr($nombre, 0, 3));
            }
            $encabezadoAnios[] = '';
            $encabezadoMeses[] = "TOTAL {$anio}";
        }

        $encabezadoAnios[] = 'TOTAL';
        $encabezadoMeses[] = '';

        $filas = [[$this->titulo], $encabezadoAnios, $encabezadoMeses];

        foreach ($this->porFraccionamiento as $f) {
            $filas[] = [
                $f['nombre'],
                ...$this->celdas($this->pivote['celdas'][$f['fraccionamiento_id']] ?? []),
                $f['total'],
            ];
        }

        $filas[] = ['TOTAL', ...$this->celdas($this->pivote['totales']), $this->total];

        return $filas;
    }

    /** Doce meses y el total de cada año, en orden. */
    private function celdas(array $datos): array
    {
        $celdas = [];

        foreach ($this->pivote['anios'] as $anio) {
            foreach (array_keys(SaldoPorCobrarReport::MESES) as $mes) {
                $celdas[] = $datos[$anio]['meses'][$mes] ?? 0.0;
            }
            $celdas[] = $datos[$anio]['total'] ?? 0.0;
        }

        return $celdas;
    }

    /** Número de columna (1 = A) del mes de un año; mes 13 es el total del año. */
    private function columna(int $posicionAnio, int $mes): int
    {
        return 2 + $posicionAnio * 13 + ($mes - 1);
    }

    public function registerEvents(): array
    {
        return [
            AfterSheet::class => function (AfterSheet $event) {
                $sheet = $event->sheet->getDelegate();
                $anios = $this->pivote['anios'];
                $ultima = Coordinate::stringFromColumnIndex(2 + count($anios) * 13);
                $ultimoRenglon = self::PRIMER_RENGLON + $this->porFraccionamiento->count();
                $col = fn (int $i) => Coordinate::stringFromColumnIndex($i);

                // Título.
                $sheet->mergeCells("A1:{$ultima}1");
                $sheet->getStyle("A1:{$ultima}1")->applyFromArray([
                    'font' => ['name' => 'Dubai Medium', 'bold' => true, 'size' => 14, 'color' => ['rgb' => 'FFFFFF']],
                    'alignment' => ['horizontal' => Alignment::HORIZONTAL_CENTER, 'vertical' => Alignment::VERTICAL_CENTER],
                    'fill' => ['fillType' => Fill::FILL_SOLID, 'startColor' => ['rgb' => '065F46']],
                ]);
                $sheet->getRowDimension(1)->setRowHeight(26);

                // Encabezados: el año sobre sus trece columnas.
                $sheet->mergeCells('A2:A3');
                $sheet->mergeCells("{$ultima}2:{$ultima}3");

                foreach ($anios as $i => $anio) {
                    $sheet->mergeCells($col($this->columna($i, 1)).'2:'.$col($this->columna($i, 13)).'2');
                }

                $sheet->getStyle("A2:{$ultima}3")->applyFromArray([
                    'font' => ['name' => 'Dubai Medium', 'bold' => true, 'color' => ['rgb' => 'FFFFFF']],
                    'alignment' => ['horizontal' => Alignment::HORIZONTAL_CENTER, 'vertical' => Alignment::VERTICAL_CENTER],
                    'fill' => ['fillType' => Fill::FILL_SOLID, 'startColor' => ['rgb' => '111827']],
                ]);

                // Dinero.
                $sheet->getStyle("B4:{$ultima}{$ultimoRenglon}")->getNumberFormat()->setFormatCode(self::FORMATO);

                // Renglón de total.
                $sheet->getStyle("A{$ultimoRenglon}:{$ultima}{$ultimoRenglon}")->applyFromArray([
                    'font' => ['bold' => true],
                    'fill' => ['fillType' => Fill::FILL_SOLID, 'startColor' => ['rgb' => 'D1FAE5']],
                    'borders' => ['top' => ['borderStyle' => Border::BORDER_THIN]],
                ]);

                // Renglones de fraccionamientos, sin el de total.
                $desde = self::PRIMER_RENGLON;
                $hasta = $ultimoRenglon - 1;

                foreach ($anios as $i => $anio) {
                    $abierto = $anio === $this->anioAbierto;

                    foreach (array_keys(SaldoPorCobrarReport::MESES) as $mes) {
                        $letra = $col($this->columna($i, $mes));
                        $periodo = sprintf('%d-%02d', $anio, $mes);

                        $sheet->getColumnDimension($letra)
                            ->setWidth(13)
                            ->setOutlineLevel(1)
                            ->setVisible($abierto);

                        if ($periodo < $this->mesActual) {
                            $sheet->getStyle("{$letra}{$desde}:{$letra}{$ultimoRenglon}")->getFont()->getColor()->setRGB('B91C1C');
                        } elseif ($periodo === $this->mesActual && $hasta >= $desde) {
                            $sheet->getStyle("{$letra}{$desde}:{$letra}{$hasta}")->getFill()
                                ->setFillType(Fill::FILL_SOLID)->getStartColor()->setRGB('FEF3C7');
                        }
                    }

                    // Total del año: la columna que queda a la vista al cerrar el grupo.
                    $letra = $col($this->columna($i, 13));
                    $sheet->getColumnDimension($letra)->setWidth(16)->setCollapsed(! $abierto);
                    $sheet->getStyle("{$letra}2:{$letra}{$ultimoRenglon}")->applyFromArray([
                        'font' => ['bold' => true],
                        'borders' => ['left' => ['borderStyle' => Border::BORDER_THIN, 'color' => ['rgb' => '9CA3AF']]],
                    ]);

                    if ($anio < $this->anioAbierto) {
                        $sheet->getStyle("{$letra}{$desde}:{$letra}{$ultimoRenglon}")->getFont()->getColor()->setRGB('B91C1C');
                    }
                }

                $sheet->getColumnDimension('A')->setWidth(28);
                $sheet->getColumnDimension($ultima)->setWidth(18);
                $sheet->getStyle("{$ultima}2:{$ultima}{$ultimoRenglon}")->getFont()->setBold(true);

                $sheet->setShowSummaryRight(true);
                $sheet->freezePane('B4');
                $sheet->setShowGridlines(false);
            },
        ];
    }
}
