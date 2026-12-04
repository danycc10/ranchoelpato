<?php

namespace App\Exports\Sheets;

use Maatwebsite\Excel\Concerns\FromArray;
use Maatwebsite\Excel\Concerns\WithEvents;
use Maatwebsite\Excel\Concerns\WithTitle;
use Maatwebsite\Excel\Events\AfterSheet;

/**
 * Hoja para la tabla dinámica: solo el título; la tabla la pone
 * TablaDinamicaXlsx desde CELDA y Excel la llena al abrir.
 */
class SaldoPorCobrarTablaDinamicaSheet implements FromArray, WithEvents, WithTitle
{
    public const NOMBRE = 'Tabla dinámica';

    public const CELDA = 'A4';

    public function __construct(public string $titulo) {}

    public function title(): string
    {
        return self::NOMBRE;
    }

    public function array(): array
    {
        return [
            [$this->titulo],
            ['Usa + / − en cada año para ver sus meses. Si la tabla sale vacía, da clic en «Habilitar edición».'],
        ];
    }

    public function registerEvents(): array
    {
        return [
            AfterSheet::class => function (AfterSheet $event) {
                $sheet = $event->sheet->getDelegate();

                $sheet->getStyle('A1')->getFont()->setName('Dubai Medium')->setBold(true)->setSize(14)->getColor()->setRGB('065F46');
                $sheet->getStyle('A2')->getFont()->setItalic(true)->getColor()->setRGB('6B7280');
                $sheet->getColumnDimension('A')->setWidth(30);
                $sheet->setShowGridlines(false);
            },
        ];
    }
}
