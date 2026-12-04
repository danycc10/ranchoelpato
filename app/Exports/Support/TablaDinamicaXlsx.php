<?php

namespace App\Exports\Support;

use PhpOffice\PhpSpreadsheet\Cell\Coordinate;
use RuntimeException;
use ZipArchive;

/**
 * Agrega una tabla dinámica de verdad a un .xlsx ya generado.
 *
 * PhpSpreadsheet no sabe escribir tablas dinámicas, así que se meten a mano
 * las partes del paquete: la caché (definición y registros, con los mismos
 * datos que la hoja de origen) y la tabla. Va con refreshOnLoad para que
 * Excel la arme al abrir; por eso no se escriben sus renglones y columnas.
 *
 * Campos de renglón y columna: cada valor distinto se vuelve un elemento, en
 * el orden de $orden o en el de primera aparición. Con $cerrados, esos
 * elementos salen sin detalle (el «+» de Excel).
 */
final class TablaDinamicaXlsx
{
    private const NS = 'http://schemas.openxmlformats.org/spreadsheetml/2006/main';

    private const NS_R = 'http://schemas.openxmlformats.org/officeDocument/2006/relationships';

    private const NS_PAQUETE = 'http://schemas.openxmlformats.org/package/2006/relationships';

    private const TIPO = 'application/vnd.openxmlformats-officedocument.spreadsheetml.';

    /**
     * @param  string  $xlsx  El archivo completo.
     * @param  string  $hojaDatos  Hoja con los datos: encabezados en el renglón 1 y $registros debajo, desde la columna A.
     * @param  array<int, string>  $campos  Los encabezados, en orden.
     * @param  array<int, array<int, string|int|float>>  $registros  Los mismos datos que tiene la hoja.
     * @param  string  $hojaTabla  Hoja (vacía en esa zona) donde va la tabla.
     * @param  string  $celda  Esquina superior izquierda de la tabla.
     * @param  array<int, int>  $renglones  Índices de $campos que van en renglones.
     * @param  array<int, int>  $columnas  Índices de $campos que van en columnas.
     * @param  int  $valores  Índice del campo que se suma.
     * @param  array<int, array<int, string|int>>  $orden  Por campo, el orden de sus elementos.
     * @param  array<int, array<int, string|int>>  $cerrados  Por campo, los elementos que salen cerrados.
     * @param  int  $formato  numFmtId de Excel para los valores (4 = #,##0.00).
     */
    public static function agregar(
        string $xlsx,
        string $hojaDatos,
        array $campos,
        array $registros,
        string $hojaTabla,
        string $celda,
        array $renglones,
        array $columnas,
        int $valores,
        string $nombreValores,
        array $orden = [],
        array $cerrados = [],
        int $formato = 4,
        string $nombre = 'TablaDinamica1',
    ): string {
        $archivo = tempnam(sys_get_temp_dir(), 'td');
        file_put_contents($archivo, $xlsx);

        try {
            $zip = new ZipArchive;

            if ($zip->open($archivo) !== true) {
                throw new RuntimeException('No se pudo abrir el archivo de Excel.');
            }

            $ejes = array_merge($renglones, $columnas);
            $elementos = self::elementos($campos, $registros, $ejes, $orden);

            $zip->addFromString('xl/pivotCache/pivotCacheDefinition1.xml', self::definicionCache($hojaDatos, $campos, $registros, $elementos));
            $zip->addFromString('xl/pivotCache/pivotCacheRecords1.xml', self::registrosCache($campos, $registros, $elementos));
            $zip->addFromString('xl/pivotCache/_rels/pivotCacheDefinition1.xml.rels', self::rels([
                ['rId1', 'pivotCacheRecords', 'pivotCacheRecords1.xml'],
            ]));

            $zip->addFromString('xl/pivotTables/pivotTable1.xml', self::tabla(
                $nombre, $campos, $elementos, $celda, $renglones, $columnas, $valores, $nombreValores, $cerrados, $formato,
            ));
            $zip->addFromString('xl/pivotTables/_rels/pivotTable1.xml.rels', self::rels([
                ['rId1', 'pivotCacheDefinition', '../pivotCache/pivotCacheDefinition1.xml'],
            ]));

            self::ligarHoja($zip, $hojaTabla);
            self::ligarLibro($zip);
            self::tiposDeContenido($zip);

            $zip->close();

            return file_get_contents($archivo);
        } finally {
            @unlink($archivo);
        }
    }

    /**
     * Los valores distintos de cada campo de renglón o columna.
     *
     * @return array<int, array<int, string|int|float>>
     */
    private static function elementos(array $campos, array $registros, array $ejes, array $orden): array
    {
        $elementos = [];

        foreach ($ejes as $i) {
            $vistos = [];

            foreach ($registros as $registro) {
                $vistos[self::llave($registro[$i])] = $registro[$i];
            }

            $ordenados = [];

            foreach ($orden[$i] ?? [] as $valor) {
                if (array_key_exists(self::llave($valor), $vistos)) {
                    $ordenados[self::llave($valor)] = $vistos[self::llave($valor)];
                }
            }

            $elementos[$i] = array_values($ordenados + $vistos);
        }

        return $elementos;
    }

    private static function llave(string|int|float $valor): string
    {
        return (is_string($valor) ? 's:' : 'n:').$valor;
    }

    private static function definicionCache(string $hoja, array $campos, array $registros, array $elementos): string
    {
        $ultima = self::letra(count($campos) - 1).(count($registros) + 1);
        $xml = '<cacheSource type="worksheet"><worksheetSource ref="A1:'.$ultima.'" sheet="'.self::e($hoja).'"/></cacheSource>';
        $xml .= '<cacheFields count="'.count($campos).'">';

        foreach ($campos as $i => $campo) {
            $xml .= '<cacheField name="'.self::e($campo).'" numFmtId="0">';

            if (isset($elementos[$i])) {
                $valores = $elementos[$i];
                $numeros = array_filter($valores, fn ($v) => ! is_string($v));

                if (count($numeros) === count($valores)) {
                    $xml .= '<sharedItems containsSemiMixedTypes="0" containsString="0" containsNumber="1"'
                        .(array_filter($valores, fn ($v) => ! is_int($v)) ? '' : ' containsInteger="1"')
                        .' minValue="'.min($valores).'" maxValue="'.max($valores).'" count="'.count($valores).'">';
                } else {
                    $xml .= '<sharedItems count="'.count($valores).'">';
                }

                foreach ($valores as $valor) {
                    $xml .= self::valor($valor);
                }

                $xml .= '</sharedItems>';
            } else {
                $columna = array_column($registros, $i);
                $enteros = ! array_filter($columna, fn ($v) => ! is_int($v));
                $xml .= '<sharedItems containsSemiMixedTypes="0" containsString="0" containsNumber="1"'
                    .($enteros ? ' containsInteger="1"' : '')
                    .($columna ? ' minValue="'.min($columna).'" maxValue="'.max($columna).'"' : '')
                    .'/>';
            }

            $xml .= '</cacheField>';
        }

        $xml .= '</cacheFields>';

        return self::documento('pivotCacheDefinition', $xml, [
            'r:id' => 'rId1',
            'refreshOnLoad' => '1',
            'createdVersion' => '6',
            'refreshedVersion' => '6',
            'minRefreshableVersion' => '3',
            'recordCount' => (string) count($registros),
        ]);
    }

    private static function registrosCache(array $campos, array $registros, array $elementos): string
    {
        $indices = array_map(
            fn (array $valores) => array_flip(array_map([self::class, 'llave'], $valores)),
            $elementos,
        );

        $xml = '';

        foreach ($registros as $registro) {
            $xml .= '<r>';

            foreach (array_keys($campos) as $i) {
                $xml .= isset($indices[$i])
                    ? '<x v="'.$indices[$i][self::llave($registro[$i])].'"/>'
                    : self::valor($registro[$i]);
            }

            $xml .= '</r>';
        }

        return self::documento('pivotCacheRecords', $xml, ['count' => (string) count($registros)]);
    }

    private static function tabla(
        string $nombre,
        array $campos,
        array $elementos,
        string $celda,
        array $renglones,
        array $columnas,
        int $valores,
        string $nombreValores,
        array $cerrados,
        int $formato,
    ): string {
        $xml = '<location ref="'.$celda.':'.$celda.'" firstHeaderRow="1" firstDataRow="1" firstDataCol="1"/>';
        $xml .= '<pivotFields count="'.count($campos).'">';

        foreach (array_keys($campos) as $i) {
            if (in_array($i, $renglones, true) || in_array($i, $columnas, true)) {
                $eje = in_array($i, $renglones, true) ? 'axisRow' : 'axisCol';
                $cerrar = array_map([self::class, 'llave'], $cerrados[$i] ?? []);

                $xml .= '<pivotField axis="'.$eje.'" showAll="0"><items count="'.(count($elementos[$i]) + 1).'">';

                foreach ($elementos[$i] as $x => $valor) {
                    $xml .= '<item x="'.$x.'"'.(in_array(self::llave($valor), $cerrar, true) ? ' sd="0"' : '').'/>';
                }

                $xml .= '<item t="default"/></items></pivotField>';
            } elseif ($i === $valores) {
                $xml .= '<pivotField dataField="1" numFmtId="'.$formato.'" showAll="0"/>';
            } else {
                $xml .= '<pivotField showAll="0"/>';
            }
        }

        $xml .= '</pivotFields>';
        $xml .= self::lista('rowFields', $renglones);
        $xml .= self::lista('colFields', $columnas);
        $xml .= '<dataFields count="1"><dataField name="'.self::e($nombreValores).'" fld="'.$valores.'" baseField="0" baseItem="0" numFmtId="'.$formato.'"/></dataFields>';
        $xml .= '<pivotTableStyleInfo name="PivotStyleMedium7" showRowHeaders="1" showColHeaders="1" showRowStripes="0" showColStripes="0" showLastColumn="1"/>';

        return self::documento('pivotTableDefinition', $xml, [
            'name' => $nombre,
            'cacheId' => '1',
            'applyNumberFormats' => '0',
            'applyBorderFormats' => '0',
            'applyFontFormats' => '0',
            'applyPatternFormats' => '0',
            'applyAlignmentFormats' => '0',
            'applyWidthHeightFormats' => '1',
            'dataCaption' => 'Valores',
            'updatedVersion' => '6',
            'minRefreshableVersion' => '3',
            'useAutoFormatting' => '1',
            'itemPrintTitles' => '1',
            'createdVersion' => '6',
            'indent' => '0',
            'outline' => '1',
            'outlineData' => '1',
            'multipleFieldFilters' => '0',
            'rowHeaderCaption' => $campos[$renglones[0]] ?? '',
            'colHeaderCaption' => implode(' / ', array_map(fn ($i) => $campos[$i], $columnas)),
        ]);
    }

    private static function lista(string $etiqueta, array $indices): string
    {
        if (! $indices) {
            return '';
        }

        return '<'.$etiqueta.' count="'.count($indices).'">'
            .implode('', array_map(fn ($i) => '<field x="'.$i.'"/>', $indices))
            .'</'.$etiqueta.'>';
    }

    /** La hoja de la tabla apunta a la tabla. */
    private static function ligarHoja(ZipArchive $zip, string $hoja): void
    {
        $ruta = self::rutaDeHoja($zip, $hoja);
        $rels = dirname($ruta).'/_rels/'.basename($ruta).'.rels';

        self::agregarRelacion($zip, $rels, 'pivotTable', '../pivotTables/pivotTable1.xml');
    }

    /** El libro declara la caché. */
    private static function ligarLibro(ZipArchive $zip): void
    {
        $id = self::agregarRelacion($zip, 'xl/_rels/workbook.xml.rels', 'pivotCacheDefinition', 'pivotCache/pivotCacheDefinition1.xml');

        $libro = new \DOMDocument;
        $libro->loadXML($zip->getFromName('xl/workbook.xml'));
        $raiz = $libro->documentElement;

        $caches = $libro->createElementNS(self::NS, 'pivotCaches');
        $cache = $libro->createElementNS(self::NS, 'pivotCache');
        $cache->setAttribute('cacheId', '1');
        $cache->setAttributeNS(self::NS_R, 'r:id', $id);
        $caches->appendChild($cache);

        // Va después de calcPr y antes de lo que el esquema pone al final.
        $despues = null;

        foreach (['smartTagPr', 'smartTagTypes', 'webPublishing', 'fileRecoveryPr', 'webPublishObjects', 'extLst'] as $etiqueta) {
            $despues ??= $libro->getElementsByTagNameNS(self::NS, $etiqueta)->item(0);
        }

        $raiz->insertBefore($caches, $despues);
        $zip->addFromString('xl/workbook.xml', $libro->saveXML());
    }

    private static function tiposDeContenido(ZipArchive $zip): void
    {
        $tipos = new \DOMDocument;
        $tipos->loadXML($zip->getFromName('[Content_Types].xml'));

        foreach ([
            '/xl/pivotCache/pivotCacheDefinition1.xml' => 'pivotCacheDefinition+xml',
            '/xl/pivotCache/pivotCacheRecords1.xml' => 'pivotCacheRecords+xml',
            '/xl/pivotTables/pivotTable1.xml' => 'pivotTable+xml',
        ] as $parte => $tipo) {
            $override = $tipos->createElementNS('http://schemas.openxmlformats.org/package/2006/content-types', 'Override');
            $override->setAttribute('PartName', $parte);
            $override->setAttribute('ContentType', self::TIPO.$tipo);
            $tipos->documentElement->appendChild($override);
        }

        $zip->addFromString('[Content_Types].xml', $tipos->saveXML());
    }

    /** Ruta dentro del paquete (xl/worksheets/sheetN.xml) de la hoja con ese nombre. */
    private static function rutaDeHoja(ZipArchive $zip, string $nombre): string
    {
        $libro = new \DOMDocument;
        $libro->loadXML($zip->getFromName('xl/workbook.xml'));

        $id = null;

        foreach ($libro->getElementsByTagNameNS(self::NS, 'sheet') as $hoja) {
            if ($hoja->getAttribute('name') === $nombre) {
                $id = $hoja->getAttributeNS(self::NS_R, 'id');
            }
        }

        $rels = new \DOMDocument;
        $rels->loadXML($zip->getFromName('xl/_rels/workbook.xml.rels'));

        foreach ($rels->getElementsByTagNameNS(self::NS_PAQUETE, 'Relationship') as $rel) {
            if ($id !== null && $rel->getAttribute('Id') === $id) {
                return 'xl/'.ltrim(preg_replace('#^/?xl/#', '', $rel->getAttribute('Target')), '/');
            }
        }

        throw new RuntimeException("No está la hoja «{$nombre}» en el archivo.");
    }

    /** Agrega una relación al archivo .rels (lo crea si no está) y regresa su Id. */
    private static function agregarRelacion(ZipArchive $zip, string $ruta, string $tipo, string $destino): string
    {
        $rels = new \DOMDocument;
        $actual = $zip->getFromName($ruta);
        $rels->loadXML($actual !== false ? $actual : '<?xml version="1.0" encoding="UTF-8" standalone="yes"?><Relationships xmlns="'.self::NS_PAQUETE.'"/>');

        $ids = [];

        foreach ($rels->getElementsByTagNameNS(self::NS_PAQUETE, 'Relationship') as $rel) {
            $ids[] = $rel->getAttribute('Id');
        }

        $n = count($ids) + 1;

        while (in_array("rId{$n}", $ids, true)) {
            $n++;
        }

        $rel = $rels->createElementNS(self::NS_PAQUETE, 'Relationship');
        $rel->setAttribute('Id', "rId{$n}");
        $rel->setAttribute('Type', self::NS_R.'/'.$tipo);
        $rel->setAttribute('Target', $destino);
        $rels->documentElement->appendChild($rel);

        $zip->addFromString($ruta, $rels->saveXML());

        return "rId{$n}";
    }

    /** @param  array<int, array{0: string, 1: string, 2: string}>  $relaciones */
    private static function rels(array $relaciones): string
    {
        $xml = '<?xml version="1.0" encoding="UTF-8" standalone="yes"?><Relationships xmlns="'.self::NS_PAQUETE.'">';

        foreach ($relaciones as [$id, $tipo, $destino]) {
            $xml .= '<Relationship Id="'.$id.'" Type="'.self::NS_R.'/'.$tipo.'" Target="'.$destino.'"/>';
        }

        return $xml.'</Relationships>';
    }

    private static function documento(string $raiz, string $contenido, array $atributos): string
    {
        $attrs = '';

        foreach ($atributos as $nombre => $valor) {
            $attrs .= ' '.$nombre.'="'.self::e($valor).'"';
        }

        return '<?xml version="1.0" encoding="UTF-8" standalone="yes"?>'
            .'<'.$raiz.' xmlns="'.self::NS.'" xmlns:r="'.self::NS_R.'"'.$attrs.'>'.$contenido.'</'.$raiz.'>';
    }

    private static function valor(string|int|float $valor): string
    {
        return is_string($valor)
            ? '<s v="'.self::e($valor).'"/>'
            : '<n v="'.$valor.'"/>';
    }

    private static function letra(int $indice): string
    {
        return Coordinate::stringFromColumnIndex($indice + 1);
    }

    private static function e(string $texto): string
    {
        return htmlspecialchars($texto, ENT_XML1 | ENT_QUOTES, 'UTF-8');
    }
}
