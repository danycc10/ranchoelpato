<?php

namespace App\Exports\Sheets;

use Maatwebsite\Excel\Concerns\FromArray;
use Maatwebsite\Excel\Concerns\WithColumnFormatting;
use Maatwebsite\Excel\Concerns\WithEvents;
use Maatwebsite\Excel\Concerns\WithHeadings;
use Maatwebsite\Excel\Concerns\WithTitle;
use Maatwebsite\Excel\Events\AfterSheet;
use PhpOffice\PhpSpreadsheet\Style\Fill;

/**
 * Los datos de la tabla dinámica, uno por fraccionamiento y mes. Los
 * encabezados van en el renglón 1 porque de aquí lee la tabla.
 */
class SaldoPorCobrarDatosSheet implements FromArray, WithColumnFormatting, WithEvents, WithHeadings, WithTitle
{
    public const NOMBRE = 'Datos';

    /**
     * @param  array<int, string>  $campos
     * @param  array<int, array<int, string|int|float>>  $registros
     */
    public function __construct(
        public array $campos,
        public array $registros,
    ) {}

    public function title(): string
    {
        return self::NOMBRE;
    }

    public function headings(): array
    {
        return $this->campos;
    }

    public function array(): array
    {
        return $this->registros;
    }

    public function columnFormats(): array
    {
        return ['E' => '"$"#,##0.00'];
    }

    public function registerEvents(): array
    {
        return [
            AfterSheet::class => function (AfterSheet $event) {
                $sheet = $event->sheet->getDelegate();

                $sheet->getStyle('A1:E1')->applyFromArray([
                    'font' => ['bold' => true, 'color' => ['rgb' => 'FFFFFF']],
                    'fill' => ['fillType' => Fill::FILL_SOLID, 'startColor' => ['rgb' => '111827']],
                ]);

                foreach (['A' => 28, 'B' => 8, 'C' => 8, 'D' => 10, 'E' => 16] as $col => $ancho) {
                    $sheet->getColumnDimension($col)->setWidth($ancho);
                }

                $sheet->freezePane('A2');
                $sheet->setAutoFilter($sheet->calculateWorksheetDimension());
            },
        ];
    }
}
