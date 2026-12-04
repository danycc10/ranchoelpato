<?php

namespace App\Exports\Sheets;

use Illuminate\Support\Collection;
use Maatwebsite\Excel\Concerns\FromCollection;
use Maatwebsite\Excel\Concerns\WithColumnFormatting;
use Maatwebsite\Excel\Concerns\WithEvents;
use Maatwebsite\Excel\Concerns\WithHeadings;
use Maatwebsite\Excel\Concerns\WithTitle;
use Maatwebsite\Excel\Events\AfterSheet;
use PhpOffice\PhpSpreadsheet\Style\Alignment;
use PhpOffice\PhpSpreadsheet\Style\Fill;

class SaldoPorCobrarSheet implements FromCollection, WithColumnFormatting, WithEvents, WithHeadings, WithTitle
{
    /**
     * @param  array<int, string>  $columnasDinero
     * @param  array<string, int>  $anchos
     */
    public function __construct(
        public string $nombre,
        public string $titulo,
        public array $encabezados,
        public Collection $filas,
        public array $columnasDinero,
        public array $anchos,
        public bool $ultimaEsTotal = false,
    ) {}

    public function title(): string
    {
        return $this->nombre;
    }

    public function headings(): array
    {
        return $this->encabezados;
    }

    public function collection(): Collection
    {
        return $this->filas;
    }

    public function columnFormats(): array
    {
        return array_fill_keys($this->columnasDinero, '"$"#,##0.00');
    }

    public function registerEvents(): array
    {
        return [
            AfterSheet::class => function (AfterSheet $event) {
                $sheet = $event->sheet->getDelegate();
                $highestCol = $sheet->getHighestColumn();

                $sheet->insertNewRowBefore(1, 1);
                $sheet->mergeCells("A1:{$highestCol}1");
                $sheet->setCellValue('A1', $this->titulo);

                $sheet->getStyle("A1:{$highestCol}1")->applyFromArray([
                    'font' => ['name' => 'Dubai Medium', 'bold' => true, 'size' => 14, 'color' => ['rgb' => 'FFFFFF']],
                    'alignment' => ['horizontal' => Alignment::HORIZONTAL_CENTER, 'vertical' => Alignment::VERTICAL_CENTER],
                    'fill' => ['fillType' => Fill::FILL_SOLID, 'startColor' => ['rgb' => '065F46']],
                ]);
                $sheet->getRowDimension(1)->setRowHeight(26);

                $sheet->freezePane('A3');
                $sheet->setAutoFilter("A2:{$highestCol}2");

                $sheet->getStyle("A2:{$highestCol}2")->applyFromArray([
                    'font' => ['name' => 'Dubai Medium', 'bold' => true, 'color' => ['rgb' => 'FFFFFF']],
                    'alignment' => ['horizontal' => Alignment::HORIZONTAL_CENTER],
                    'fill' => ['fillType' => Fill::FILL_SOLID, 'startColor' => ['rgb' => '111827']],
                ]);

                $highestRow = $sheet->getHighestRow();

                for ($r = 3; $r <= $highestRow; $r++) {
                    if ($r % 2 === 0) {
                        $sheet->getStyle("A{$r}:{$highestCol}{$r}")->applyFromArray([
                            'fill' => ['fillType' => Fill::FILL_SOLID, 'startColor' => ['rgb' => 'ECFDF5']],
                        ]);
                    }
                }

                if ($this->ultimaEsTotal && $highestRow > 2) {
                    $sheet->getStyle("A{$highestRow}:{$highestCol}{$highestRow}")->applyFromArray([
                        'font' => ['bold' => true],
                        'fill' => ['fillType' => Fill::FILL_SOLID, 'startColor' => ['rgb' => 'D1FAE5']],
                    ]);
                }

                foreach ($this->anchos as $col => $ancho) {
                    $sheet->getColumnDimension($col)->setWidth($ancho);
                }

                $sheet->setShowGridlines(false);
            },
        ];
    }
}
