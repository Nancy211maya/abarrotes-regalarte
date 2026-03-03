<?php
// ============================================
//  API: Exportar a Excel (xlsx nativo)
//  Archivo: api/exportar.php
//  Sin librerías externas — genera XML/ZIP
//  compatible con Excel, LibreOffice, Google Sheets
// ============================================

require_once '../db.php';

// Verificar sesión
$token = $_SERVER['HTTP_X_SESSION_TOKEN'] ?? $_GET['token'] ?? '';
$stmt = $pdo->prepare("SELECT u.id, u.rol FROM sesiones s JOIN usuarios u ON u.id = s.usuario_id WHERE s.id = ? AND s.expira_at > NOW() AND u.activo = 1");
$stmt->execute([$token]);
$usuario = $stmt->fetch();
if (!$usuario) {
    http_response_code(401);
    echo json_encode(['ok' => false, 'error' => 'No autorizado']);
    exit;
}

$tipo   = $_GET['tipo']   ?? 'inventario';
$desde  = $_GET['desde']  ?? date('Y-m-01');
$hasta  = $_GET['hasta']  ?? date('Y-m-d');
$formato = $_GET['formato'] ?? 'xlsx'; // xlsx o csv

// ─────────────────────────────────────────
//  MODO CSV (más simple, sin dependencias)
// ─────────────────────────────────────────
if ($formato === 'csv') {
    exportarCSV($pdo, $tipo, $desde, $hasta);
    exit;
}

// ─────────────────────────────────────────
//  MODO XLSX (formato nativo Excel)
// ─────────────────────────────────────────
exportarXLSX($pdo, $tipo, $desde, $hasta);
exit;

// ══════════════════════════════════════════
//  FUNCIÓN: Exportar CSV
// ══════════════════════════════════════════
function exportarCSV($pdo, $tipo, $desde, $hasta) {
    $fecha = date('Y-m-d');
    header('Content-Type: text/csv; charset=utf-8');
    header('Content-Disposition: attachment; filename="donpepe_' . $tipo . '_' . $fecha . '.csv"');
    header('Cache-Control: no-cache');

    $out = fopen('php://output', 'w');
    // BOM para que Excel abra bien en español
    fputs($out, "\xEF\xBB\xBF");

    if ($tipo === 'inventario') {
        fputcsv($out, ['Código', 'Nombre', 'Categoría', 'Precio Menudeo', 'Precio Mayoreo', 'Qty Mayoreo', 'Stock', 'Stock Mínimo', 'Notas']);
        $rows = $pdo->query("SELECT codigo, nombre, categoria, precio, COALESCE(precio_mayoreo,'') as precio_mayoreo, COALESCE(qty_mayoreo,6) as qty_mayoreo, stock, stock_minimo, COALESCE(notas,'') as notas FROM productos ORDER BY categoria, nombre")->fetchAll(PDO::FETCH_NUM);
        foreach ($rows as $r) fputcsv($out, $r);

    } elseif ($tipo === 'ventas') {
        fputcsv($out, ['Folio', 'Fecha', 'Cajero', 'Artículos', 'Total', 'Método de Pago', 'Recibido', 'Cambio']);
        $rows = $pdo->prepare("SELECT folio, DATE_FORMAT(fecha,'%d/%m/%Y %H:%i'), cajero_nombre, num_articulos, total, metodo_pago, recibido, cambio FROM ventas WHERE DATE(fecha) BETWEEN ? AND ? ORDER BY fecha DESC");
        $rows->execute([$desde, $hasta]);
        foreach ($rows->fetchAll(PDO::FETCH_NUM) as $r) fputcsv($out, $r);

    } elseif ($tipo === 'detalle') {
        fputcsv($out, ['Folio', 'Fecha', 'Cajero', 'Producto', 'Cantidad', 'Precio Unitario', 'Subtotal']);
        $rows = $pdo->prepare("SELECT v.folio, DATE_FORMAT(v.fecha,'%d/%m/%Y %H:%i'), v.cajero_nombre, d.nombre_producto, d.cantidad, d.precio_unitario, d.subtotal FROM venta_detalle d JOIN ventas v ON v.id=d.venta_id WHERE DATE(v.fecha) BETWEEN ? AND ? ORDER BY v.fecha DESC");
        $rows->execute([$desde, $hasta]);
        foreach ($rows->fetchAll(PDO::FETCH_NUM) as $r) fputcsv($out, $r);
    }

    fclose($out);
}

// ══════════════════════════════════════════
//  FUNCIÓN: Exportar XLSX nativo (ZIP + XML)
// ══════════════════════════════════════════
function exportarXLSX($pdo, $tipo, $desde, $hasta) {
    $fecha = date('Y-m-d');
    $nombre = "donpepe_{$tipo}_{$fecha}.xlsx";

    // Obtener datos según tipo
    $hojas = [];

    if ($tipo === 'inventario') {
        $headers = ['Código', 'Nombre', 'Categoría', 'Precio Menudeo ($)', 'Precio Mayoreo ($)', 'Qty p/Mayoreo', 'Stock Actual', 'Stock Mínimo', 'Notas'];
        $rows = $pdo->query("SELECT codigo, nombre, categoria, precio, COALESCE(precio_mayoreo,'') as precio_mayoreo, COALESCE(qty_mayoreo,'') as qty_mayoreo, stock, stock_minimo, COALESCE(notas,'') as notas FROM productos ORDER BY categoria, nombre")->fetchAll(PDO::FETCH_NUM);
        $hojas[] = ['titulo' => 'Inventario', 'headers' => $headers, 'rows' => $rows, 'tipo' => 'inventario'];

        // Hoja de resumen por categoría
        $resumen = $pdo->query("SELECT categoria as 'Categoría', COUNT(*) as 'Total Productos', SUM(stock) as 'Stock Total', ROUND(AVG(precio),2) as 'Precio Promedio', SUM(stock*precio) as 'Valor en Inventario ($)' FROM productos GROUP BY categoria ORDER BY categoria")->fetchAll(PDO::FETCH_NUM);
        $hojas[] = ['titulo' => 'Por Categoría', 'headers' => ['Categoría','Total Productos','Stock Total','Precio Promedio','Valor en Inventario ($)'], 'rows' => $resumen, 'tipo' => 'resumen'];

    } elseif ($tipo === 'ventas') {
        // Hoja 1: Resumen de ventas por día
        $stmtDia = $pdo->prepare("SELECT DATE_FORMAT(fecha,'%d/%m/%Y') as Fecha, COUNT(*) as 'Num Ventas', SUM(num_articulos) as 'Artículos', ROUND(SUM(total),2) as 'Total ($)', ROUND(AVG(total),2) as 'Ticket Promedio' FROM ventas WHERE DATE(fecha) BETWEEN ? AND ? GROUP BY DATE(fecha) ORDER BY DATE(fecha)");
        $stmtDia->execute([$desde, $hasta]);
        $hojas[] = ['titulo' => 'Resumen Diario', 'headers' => ['Fecha','Num Ventas','Artículos','Total ($)','Ticket Promedio'], 'rows' => $stmtDia->fetchAll(PDO::FETCH_NUM), 'tipo' => 'ventas'];

        // Hoja 2: Detalle de cada venta
        $stmtVentas = $pdo->prepare("SELECT folio as 'Folio', DATE_FORMAT(fecha,'%d/%m/%Y %H:%i') as 'Fecha', cajero_nombre as 'Cajero', num_articulos as 'Artículos', total as 'Total ($)', metodo_pago as 'Método', recibido as 'Recibido ($)', cambio as 'Cambio ($)' FROM ventas WHERE DATE(fecha) BETWEEN ? AND ? ORDER BY fecha DESC");
        $stmtVentas->execute([$desde, $hasta]);
        $hojas[] = ['titulo' => 'Detalle Ventas', 'headers' => ['Folio','Fecha','Cajero','Artículos','Total ($)','Método','Recibido ($)','Cambio ($)'], 'rows' => $stmtVentas->fetchAll(PDO::FETCH_NUM), 'tipo' => 'ventas'];

        // Hoja 3: Top productos vendidos en el período
        $stmtTop = $pdo->prepare("SELECT d.nombre_producto as 'Producto', SUM(d.cantidad) as 'Unidades', ROUND(SUM(d.subtotal),2) as 'Ingresos ($)', ROUND(AVG(d.precio_unitario),2) as 'Precio Prom.' FROM venta_detalle d JOIN ventas v ON v.id=d.venta_id WHERE DATE(v.fecha) BETWEEN ? AND ? GROUP BY d.nombre_producto ORDER BY SUM(d.subtotal) DESC LIMIT 30");
        $stmtTop->execute([$desde, $hasta]);
        $hojas[] = ['titulo' => 'Top Productos', 'headers' => ['Producto','Unidades','Ingresos ($)','Precio Promedio'], 'rows' => $stmtTop->fetchAll(PDO::FETCH_NUM), 'tipo' => 'top'];

        // Hoja 4: Por método de pago
        $stmtMet = $pdo->prepare("SELECT metodo_pago as 'Método', COUNT(*) as 'Transacciones', ROUND(SUM(total),2) as 'Total ($)', ROUND(AVG(total),2) as 'Promedio ($)' FROM ventas WHERE DATE(fecha) BETWEEN ? AND ? GROUP BY metodo_pago");
        $stmtMet->execute([$desde, $hasta]);
        $hojas[] = ['titulo' => 'Por Método Pago', 'headers' => ['Método','Transacciones','Total ($)','Promedio ($)'], 'rows' => $stmtMet->fetchAll(PDO::FETCH_NUM), 'tipo' => 'resumen'];

        // Hoja 5: Por cajero
        $stmtCaj = $pdo->prepare("SELECT cajero_nombre as 'Cajero', COUNT(*) as 'Ventas', SUM(num_articulos) as 'Artículos', ROUND(SUM(total),2) as 'Total ($)', ROUND(AVG(total),2) as 'Ticket Promedio' FROM ventas WHERE DATE(fecha) BETWEEN ? AND ? GROUP BY cajero_nombre ORDER BY SUM(total) DESC");
        $stmtCaj->execute([$desde, $hasta]);
        $hojas[] = ['titulo' => 'Por Cajero', 'headers' => ['Cajero','Ventas','Artículos','Total ($)','Ticket Promedio'], 'rows' => $stmtCaj->fetchAll(PDO::FETCH_NUM), 'tipo' => 'resumen'];
    }

    // Generar XLSX
    $xlsx = generarXLSX($hojas, $desde, $hasta, $tipo);

    header('Content-Type: application/vnd.openxmlformats-officedocument.spreadsheetml.sheet');
    header('Content-Disposition: attachment; filename="' . $nombre . '"');
    header('Content-Length: ' . strlen($xlsx));
    header('Cache-Control: no-cache');
    echo $xlsx;
}

// ══════════════════════════════════════════
//  GENERADOR XLSX NATIVO (XML + ZIP)
// ══════════════════════════════════════════
function generarXLSX($hojas, $desde, $hasta, $tipo) {
    // Paleta de colores por tipo de hoja
    $colores = [
        'inventario' => ['hdr_bg' => 'FF1A1612', 'hdr_fg' => 'FFF5A623', 'alt_bg' => 'FFF9F6F2'],
        'ventas'     => ['hdr_bg' => 'FF1A1A2A', 'hdr_fg' => 'FF7ABCD6', 'alt_bg' => 'FFF0F5FA'],
        'resumen'    => ['hdr_bg' => 'FF1A2A1A', 'hdr_fg' => 'FF7ACC7A', 'alt_bg' => 'FFF0FAF0'],
        'top'        => ['hdr_bg' => 'FF2A1A0A', 'hdr_fg' => 'FFF5A623', 'alt_bg' => 'FFFFF8F0'],
    ];

    // shared strings
    $strings = [];
    $sIdx    = [];
    $sheets  = [];
    $sheetsRel = [];
    $sheetFiles= [];

    function strIdx(&$strings, &$sIdx, $val) {
        $val = (string)$val;
        if (!isset($sIdx[$val])) { $sIdx[$val] = count($strings); $strings[] = $val; }
        return $sIdx[$val];
    }

    function colLetter($n) {
        $r=''; $n++;
        while($n>0){ $r=chr(64+(($n-1)%26+1)).$r; $n=intval(($n-1)/26); }
        return $r;
    }

    foreach ($hojas as $si => $hoja) {
        $pal = $colores[$hoja['tipo']] ?? $colores['resumen'];
        $sheetXml  = '<?xml version="1.0" encoding="UTF-8" standalone="yes"?>';
        $sheetXml .= '<worksheet xmlns="http://schemas.openxmlformats.org/spreadsheetml/2006/main">';
        $sheetXml .= '<sheetViews><sheetView tabSelected="' . ($si===0?'1':'0') . '" workbookViewId="0"><selection activeCell="A1" sqref="A1"/></sheetView></sheetViews>';
        $sheetXml .= '<sheetFormatPr defaultRowHeight="16" customHeight="1"/>';

        // Ancho de columnas (auto-estimar)
        $ncols = count($hoja['headers']);
        $sheetXml .= '<cols>';
        foreach ($hoja['headers'] as $ci => $h) {
            $maxLen = strlen($h);
            foreach ($hoja['rows'] as $row) {
                $len = strlen((string)($row[$ci] ?? ''));
                if ($len > $maxLen) $maxLen = $len;
            }
            $width = min(max($maxLen * 1.2 + 2, 10), 45);
            $sheetXml .= '<col min="' . ($ci+1) . '" max="' . ($ci+1) . '" width="' . $width . '" bestFit="1" customWidth="1"/>';
        }
        $sheetXml .= '</cols>';

        $sheetXml .= '<sheetData>';

        // Fila de título del reporte
        $sheetXml .= '<row r="1" ht="22" customHeight="1">';
        $titulo = 'Abarrotes Don Pepe — ' . $hoja['titulo'] . ' — ' . date('d/m/Y');
        $sheetXml .= '<c r="A1" t="s" s="5"><v>' . strIdx($strings,$sIdx,$titulo) . '</v></c>';
        $sheetXml .= '</row>';

        // Fila de período
        $sheetXml .= '<row r="2" ht="14" customHeight="1">';
        $periodoTxt = "Período: {$desde} al {$hasta}   |   Generado: " . date('d/m/Y H:i');
        $sheetXml .= '<c r="A2" t="s" s="6"><v>' . strIdx($strings,$sIdx,$periodoTxt) . '</v></c>';
        $sheetXml .= '</row>';

        // Fila vacía
        $sheetXml .= '<row r="3"></row>';

        // Fila de headers
        $sheetXml .= '<row r="4" ht="20" customHeight="1">';
        foreach ($hoja['headers'] as $ci => $h) {
            $col = colLetter($ci);
            $sheetXml .= '<c r="' . $col . '4" t="s" s="1"><v>' . strIdx($strings,$sIdx,$h) . '</v></c>';
        }
        $sheetXml .= '</row>';

        // Filas de datos
        foreach ($hoja['rows'] as $ri => $row) {
            $rowNum = $ri + 5;
            $isAlt  = ($ri % 2 === 1);
            $sheetXml .= '<row r="' . $rowNum . '" ht="16" customHeight="1">';
            foreach ($hoja['headers'] as $ci => $h) {
                $col  = colLetter($ci);
                $val  = $row[$ci] ?? '';
                $cell = $col . $rowNum;
                // Detectar si es número
                $isNum  = is_numeric($val) && $val !== '';
                $isMon  = stripos($h,'$')!==false || stripos($h,'total')!==false || stripos($h,'precio')!==false || stripos($h,'recibido')!==false || stripos($h,'cambio')!==false || stripos($h,'ingreso')!==false || stripos($h,'promedio')!==false || stripos($h,'valor')!==false;
                $isInt  = stripos($h,'uds')!==false || stripos($h,'stock')!==false || stripos($h,'unidades')!==false || stripos($h,'transac')!==false || stripos($h,'artículo')!==false || stripos($h,'num')!==false || stripos($h,'ventas')!==false || stripos($h,'total prod')!==false;

                if ($isNum && $isMon)       $style = $isAlt ? '3' : '2';  // dinero
                elseif ($isNum && $isInt)   $style = $isAlt ? '4' : '4';  // entero
                elseif ($isNum)             $style = $isAlt ? '3' : '2';
                else                        $style = $isAlt ? '8' : '7';  // texto

                if ($isNum && $val !== '') {
                    $sheetXml .= '<c r="' . $cell . '" s="' . $style . '"><v>' . htmlspecialchars((string)$val) . '</v></c>';
                } else {
                    $sheetXml .= '<c r="' . $cell . '" t="s" s="' . $style . '"><v>' . strIdx($strings,$sIdx,(string)$val) . '</v></c>';
                }
            }
            $sheetXml .= '</row>';
        }

        // Totales si hay filas numéricas
        $hasNums = false;
        foreach ($hoja['headers'] as $ci => $h) {
            if (stripos($h,'$')!==false || stripos($h,'total')!==false) { $hasNums=true; break; }
        }
        if ($hasNums && count($hoja['rows'])>0) {
            $totalRow = count($hoja['rows']) + 5;
            $sheetXml .= '<row r="' . $totalRow . '" ht="18" customHeight="1">';
            foreach ($hoja['headers'] as $ci => $h) {
                $col  = colLetter($ci);
                $cell = $col . $totalRow;
                $isNum  = is_numeric($hoja['rows'][0][$ci] ?? '') && ($hoja['rows'][0][$ci] ?? '') !== '';
                $isMon  = stripos($h,'$')!==false || stripos($h,'total')!==false || stripos($h,'ingreso')!==false;
                if ($ci === 0) {
                    $sheetXml .= '<c r="' . $cell . '" t="s" s="9"><v>' . strIdx($strings,$sIdx,'TOTAL') . '</v></c>';
                } elseif ($isNum && $isMon) {
                    $startRow = 5; $endRow = $totalRow - 1;
                    $sheetXml .= '<c r="' . $cell . '" s="9"><f>=SUM(' . $col . $startRow . ':' . $col . $endRow . ')</f><v>0</v></c>';
                } else {
                    $sheetXml .= '<c r="' . $cell . '" s="9"><v></v></c>';
                }
            }
            $sheetXml .= '</row>';
        }

        $sheetXml .= '</sheetData>';
        $sheetXml .= '<pageMargins left="0.7" right="0.7" top="0.75" bottom="0.75" header="0.3" footer="0.3"/>';
        $sheetXml .= '</worksheet>';

        $sheetFiles[] = $sheetXml;
        $sheetsRel[]  = '<sheet name="' . htmlspecialchars($hoja['titulo']) . '" sheetId="' . ($si+1) . '" r:id="rId' . ($si+1) . '"/>';
    }

    // Shared Strings XML
    $ssXml = '<?xml version="1.0" encoding="UTF-8" standalone="yes"?>';
    $ssXml .= '<sst xmlns="http://schemas.openxmlformats.org/spreadsheetml/2006/main" count="' . count($strings) . '" uniqueCount="' . count($strings) . '">';
    foreach ($strings as $s) {
        $ssXml .= '<si><t xml:space="preserve">' . htmlspecialchars($s) . '</t></si>';
    }
    $ssXml .= '</sst>';

    // Styles XML — colores personalizados por tipo de hoja
    $pal0 = $colores[$hojas[0]['tipo']] ?? $colores['resumen'];
    $stylesXml = '<?xml version="1.0" encoding="UTF-8" standalone="yes"?>
<styleSheet xmlns="http://schemas.openxmlformats.org/spreadsheetml/2006/main">
  <numFmts count="2">
    <numFmt numFmtId="164" formatCode="&quot;$&quot;#,##0.00"/>
    <numFmt numFmtId="165" formatCode="#,##0"/>
  </numFmts>
  <fonts count="5">
    <font><sz val="10"/><name val="Arial"/></font>
    <font><b/><sz val="10"/><color rgb="' . $pal0['hdr_fg'] . '"/><name val="Arial"/></font>
    <font><sz val="10"/><name val="Arial"/></font>
    <font><b/><sz val="11"/><color rgb="' . $pal0['hdr_fg'] . '"/><name val="Arial"/></font>
    <font><sz val="9"/><color rgb="FF888888"/><name val="Arial"/></font>
    <font><b/><sz val="10"/><name val="Arial"/></font>
  </fonts>
  <fills count="7">
    <fill><patternFill patternType="none"/></fill>
    <fill><patternFill patternType="gray125"/></fill>
    <fill><patternFill patternType="solid"><fgColor rgb="' . $pal0['hdr_bg'] . '"/></patternFill></fill>
    <fill><patternFill patternType="solid"><fgColor rgb="' . $pal0['alt_bg'] . '"/></patternFill></fill>
    <fill><patternFill patternType="solid"><fgColor rgb="FFFFFFFF"/></patternFill></fill>
    <fill><patternFill patternType="solid"><fgColor rgb="FF2E2A20"/></patternFill></fill>
    <fill><patternFill patternType="solid"><fgColor rgb="FFF5F5F5"/></patternFill></fill>
  </fills>
  <borders count="3">
    <border><left/><right/><top/><bottom/></border>
    <border><left style="thin"><color rgb="FFCCCCCC"/></left><right style="thin"><color rgb="FFCCCCCC"/></right><top style="thin"><color rgb="FFCCCCCC"/></top><bottom style="thin"><color rgb="FFCCCCCC"/></bottom></border>
    <border><bottom style="medium"><color rgb="' . $pal0['hdr_fg'] . '"/></bottom></border>
  </borders>
  <cellStyleXfs count="1"><xf numFmtId="0" fontId="0" fillId="0" borderId="0"/></cellStyleXfs>
  <cellXfs count="10">
    <xf numFmtId="0"   fontId="0" fillId="0" borderId="0" xfId="0"/>
    <xf numFmtId="0"   fontId="1" fillId="2" borderId="1" xfId="0" applyFont="1" applyFill="1" applyBorder="1"><alignment vertical="center" wrapText="1"/></xf>
    <xf numFmtId="164" fontId="0" fillId="4" borderId="1" xfId="0" applyNumberFormat="1" applyBorder="1"><alignment horizontal="right"/></xf>
    <xf numFmtId="164" fontId="0" fillId="3" borderId="1" xfId="0" applyNumberFormat="1" applyBorder="1"><alignment horizontal="right"/></xf>
    <xf numFmtId="165" fontId="0" fillId="4" borderId="1" xfId="0" applyNumberFormat="1" applyBorder="1"><alignment horizontal="center"/></xf>
    <xf numFmtId="0"   fontId="3" fillId="2" borderId="0" xfId="0" applyFont="1" applyFill="1"><alignment vertical="center"/></xf>
    <xf numFmtId="0"   fontId="4" fillId="0" borderId="0" xfId="0" applyFont="1"><alignment vertical="center"/></xf>
    <xf numFmtId="0"   fontId="0" fillId="4" borderId="1" xfId="0" applyBorder="1"/>
    <xf numFmtId="0"   fontId="0" fillId="3" borderId="1" xfId="0" applyBorder="1" applyFill="1"/>
    <xf numFmtId="164" fontId="5" fillId="5" borderId="2" xfId="0" applyFont="1" applyFill="1" applyNumberFormat="1" applyBorder="1"><alignment horizontal="right"/></xf>
  </cellXfs>
</styleSheet>';

    // Workbook XML
    $workbookXml = '<?xml version="1.0" encoding="UTF-8" standalone="yes"?>';
    $workbookXml .= '<workbook xmlns="http://schemas.openxmlformats.org/spreadsheetml/2006/main" xmlns:r="http://schemas.openxmlformats.org/officeDocument/2006/relationships">';
    $workbookXml .= '<sheets>' . implode('', $sheetsRel) . '</sheets>';
    $workbookXml .= '</workbook>';

    // Workbook rels
    $wbRels = '<?xml version="1.0" encoding="UTF-8" standalone="yes"?>';
    $wbRels .= '<Relationships xmlns="http://schemas.openxmlformats.org/package/2006/relationships">';
    foreach ($sheetFiles as $i => $_) {
        $wbRels .= '<Relationship Id="rId' . ($i+1) . '" Type="http://schemas.openxmlformats.org/officeDocument/2006/relationships/worksheet" Target="worksheets/sheet' . ($i+1) . '.xml"/>';
    }
    $wbRels .= '<Relationship Id="rId' . (count($sheetFiles)+1) . '" Type="http://schemas.openxmlformats.org/officeDocument/2006/relationships/sharedStrings" Target="sharedStrings.xml"/>';
    $wbRels .= '<Relationship Id="rId' . (count($sheetFiles)+2) . '" Type="http://schemas.openxmlformats.org/officeDocument/2006/relationships/styles" Target="styles.xml"/>';
    $wbRels .= '</Relationships>';

    // Root rels
    $rootRels = '<?xml version="1.0" encoding="UTF-8" standalone="yes"?>';
    $rootRels .= '<Relationships xmlns="http://schemas.openxmlformats.org/package/2006/relationships">';
    $rootRels .= '<Relationship Id="rId1" Type="http://schemas.openxmlformats.org/officeDocument/2006/relationships/officeDocument" Target="xl/workbook.xml"/>';
    $rootRels .= '</Relationships>';

    // [Content_Types]
    $contentTypes = '<?xml version="1.0" encoding="UTF-8" standalone="yes"?>';
    $contentTypes .= '<Types xmlns="http://schemas.openxmlformats.org/package/2006/content-types">';
    $contentTypes .= '<Default Extension="rels" ContentType="application/vnd.openxmlformats-package.relationships+xml"/>';
    $contentTypes .= '<Default Extension="xml" ContentType="application/xml"/>';
    $contentTypes .= '<Override PartName="/xl/workbook.xml" ContentType="application/vnd.openxmlformats-officedocument.spreadsheetml.sheet.main+xml"/>';
    foreach ($sheetFiles as $i => $_) {
        $contentTypes .= '<Override PartName="/xl/worksheets/sheet' . ($i+1) . '.xml" ContentType="application/vnd.openxmlformats-officedocument.spreadsheetml.worksheet+xml"/>';
    }
    $contentTypes .= '<Override PartName="/xl/sharedStrings.xml" ContentType="application/vnd.openxmlformats-officedocument.spreadsheetml.sharedStrings+xml"/>';
    $contentTypes .= '<Override PartName="/xl/styles.xml" ContentType="application/vnd.openxmlformats-officedocument.spreadsheetml.styles+xml"/>';
    $contentTypes .= '</Types>';

    // Construir ZIP en memoria
    $tmpFile = tempnam(sys_get_temp_dir(), 'xlsx_');
    $zip = new ZipArchive();
    $zip->open($tmpFile, ZipArchive::CREATE | ZipArchive::OVERWRITE);

    $zip->addFromString('[Content_Types].xml', $contentTypes);
    $zip->addFromString('_rels/.rels', $rootRels);
    $zip->addFromString('xl/workbook.xml', $workbookXml);
    $zip->addFromString('xl/_rels/workbook.xml.rels', $wbRels);
    $zip->addFromString('xl/sharedStrings.xml', $ssXml);
    $zip->addFromString('xl/styles.xml', $stylesXml);
    foreach ($sheetFiles as $i => $sheetXml) {
        $zip->addFromString('xl/worksheets/sheet' . ($i+1) . '.xml', $sheetXml);
    }
    $zip->close();

    $content = file_get_contents($tmpFile);
    unlink($tmpFile);
    return $content;
}
?>
