<?php
// ============================================
//  API: Importar inventario desde Excel
//  Archivo: api/importar.php
//  Requiere: composer require phpoffice/phpspreadsheet
//  O usar: vendor/autoload.php
// ============================================

header('Content-Type: application/json; charset=utf-8');
header('Access-Control-Allow-Origin: *');
header('Access-Control-Allow-Methods: POST, OPTIONS');
header('Access-Control-Allow-Headers: Content-Type, X-Session-Token');

if ($_SERVER['REQUEST_METHOD'] === 'OPTIONS') { exit; }

require_once '../db.php';

// ── Verificar sesión (solo admin puede importar) ──
$token = $_SERVER['HTTP_X_SESSION_TOKEN'] ?? '';
if (!$token) {
    http_response_code(401);
    echo json_encode(['ok' => false, 'error' => 'No autorizado']);
    exit;
}

$stmt = $pdo->prepare(
    "SELECT u.id, u.rol FROM sesiones s
     JOIN usuarios u ON u.id = s.usuario_id
     WHERE s.id = ? AND s.expira_at > NOW() AND u.activo = 1"
);
$stmt->execute([$token]);
$usuario = $stmt->fetch();

if (!$usuario || $usuario['rol'] !== 'admin') {
    http_response_code(403);
    echo json_encode(['ok' => false, 'error' => 'Solo el administrador puede importar']);
    exit;
}

if ($_SERVER['REQUEST_METHOD'] !== 'POST') {
    http_response_code(405);
    echo json_encode(['error' => 'Método no permitido']);
    exit;
}

// ── Verificar archivo ──
if (empty($_FILES['archivo'])) {
    http_response_code(400);
    echo json_encode(['ok' => false, 'error' => 'No se recibió ningún archivo']);
    exit;
}

$file     = $_FILES['archivo'];
$ext      = strtolower(pathinfo($file['name'], PATHINFO_EXTENSION));
$maxSize  = 5 * 1024 * 1024; // 5MB

if (!in_array($ext, ['xlsx', 'xls', 'csv'])) {
    echo json_encode(['ok' => false, 'error' => 'Formato no válido. Usa .xlsx, .xls o .csv']);
    exit;
}

if ($file['size'] > $maxSize) {
    echo json_encode(['ok' => false, 'error' => 'El archivo es muy grande (máximo 5MB)']);
    exit;
}

// ── Mover archivo temporal ──
$tmpPath = sys_get_temp_dir() . '/inventario_' . uniqid() . '.' . $ext;
if (!move_uploaded_file($file['tmp_name'], $tmpPath)) {
    echo json_encode(['ok' => false, 'error' => 'Error al procesar el archivo']);
    exit;
}

// ── Leer el archivo ──
$rows = [];

if ($ext === 'csv') {
    // Leer CSV
    $handle = fopen($tmpPath, 'r');
    $headers = null;
    while (($line = fgetcsv($handle, 1000, ',')) !== false) {
        if (!$headers) {
            $headers = array_map('strtolower', array_map('trim', $line));
            continue;
        }
        if (count($line) >= 2) {
            $rows[] = array_combine(array_slice($headers, 0, count($line)), array_slice($line, 0, count($headers)));
        }
    }
    fclose($handle);
} else {
    // Leer XLSX/XLS usando ZipArchive (sin dependencias extra)
    if ($ext === 'xlsx') {
        $rows = leerXLSX($tmpPath);
    } else {
        // Para .xls legacy, intentar como CSV
        echo json_encode(['ok' => false, 'error' => 'Usa formato .xlsx o .csv. El formato .xls antiguo no es compatible.']);
        unlink($tmpPath);
        exit;
    }
}

unlink($tmpPath);

if (empty($rows)) {
    echo json_encode(['ok' => false, 'error' => 'El archivo está vacío o no tiene el formato correcto']);
    exit;
}

// ── Columnas requeridas ──
$camposRequeridos = ['codigo', 'nombre', 'precio', 'stock'];
$categoriasValidas = ['abarrotes', 'bebidas', 'botanas', 'lacteos', 'limpieza', 'pan'];

$creados    = 0;
$actualizados = 0;
$omitidos   = 0;
$errores    = [];

$pdo->beginTransaction();

try {
    foreach ($rows as $i => $row) {
        $fila = $i + 1;

        // Normalizar claves
        $row = array_change_key_case($row, CASE_LOWER);
        $row = array_map('trim', $row);

        // Saltar filas vacías o de encabezado secundario (la fila de nombres de campo)
        if (empty($row['codigo']) || empty($row['nombre']) || $row['codigo'] === 'codigo') {
            $omitidos++;
            continue;
        }

        // Validar campos requeridos
        $faltantes = [];
        foreach ($camposRequeridos as $campo) {
            if (!isset($row[$campo]) || $row[$campo] === '') {
                $faltantes[] = $campo;
            }
        }
        if (!empty($faltantes)) {
            $errores[] = "Fila $fila: faltan campos: " . implode(', ', $faltantes);
            $omitidos++;
            continue;
        }

        // Validar y normalizar valores
        $codigo   = substr(preg_replace('/\s+/', '', $row['codigo']), 0, 50);
        $nombre   = substr($row['nombre'], 0, 150);
        $categoria = strtolower($row['categoria'] ?? 'abarrotes');
        $precio   = floatval(str_replace(['$', ','], '', $row['precio']));
        $stock    = intval($row['stock']);
        $stockMin = intval($row['stock_minimo'] ?? $row['stock_minimo'] ?? 5);

        if (!in_array($categoria, $categoriasValidas)) {
            $categoria = 'abarrotes';
        }
        if ($precio < 0) {
            $errores[] = "Fila $fila ({$nombre}): precio inválido";
            $omitidos++;
            continue;
        }
        if ($stock < 0) $stock = 0;
        if ($stockMin < 0) $stockMin = 5;

        // ¿Ya existe?
        $check = $pdo->prepare("SELECT id FROM productos WHERE codigo = ?");
        $check->execute([$codigo]);
        $existe = $check->fetch();

        if ($existe) {
            // Actualizar
            $upd = $pdo->prepare(
                "UPDATE productos SET nombre=?, categoria=?, precio=?, stock=?, stock_minimo=?
                 WHERE codigo=?"
            );
            $upd->execute([$nombre, $categoria, $precio, $stock, $stockMin, $codigo]);
            $actualizados++;
        } else {
            // Crear
            $ins = $pdo->prepare(
                "INSERT INTO productos (codigo, nombre, categoria, precio, stock, stock_minimo)
                 VALUES (?,?,?,?,?,?)"
            );
            $ins->execute([$codigo, $nombre, $categoria, $precio, $stock, $stockMin]);
            $creados++;
        }
    }

    $pdo->commit();

    echo json_encode([
        'ok'          => true,
        'creados'     => $creados,
        'actualizados'=> $actualizados,
        'omitidos'    => $omitidos,
        'errores'     => array_slice($errores, 0, 10), // máximo 10 errores
        'total'       => $creados + $actualizados
    ]);

} catch (Exception $e) {
    $pdo->rollBack();
    echo json_encode(['ok' => false, 'error' => 'Error en base de datos: ' . $e->getMessage()]);
}

// ════════════════════════════════════════════
//  Función: leer XLSX sin PhpSpreadsheet
//  Usa ZipArchive + SimpleXML (incluidos en PHP)
// ════════════════════════════════════════════
function leerXLSX($path) {
    $rows = [];

    $zip = new ZipArchive();
    if ($zip->open($path) !== true) return $rows;

    // Leer strings compartidos
    $sharedStrings = [];
    $ssXml = $zip->getFromName('xl/sharedStrings.xml');
    if ($ssXml) {
        $ss = simplexml_load_string($ssXml);
        foreach ($ss->si as $si) {
            // Concatenar todos los <t> dentro del <si>
            $val = '';
            foreach ($si->r as $r) { $val .= (string)$r->t; }
            if (empty($val)) $val = (string)$si->t;
            $sharedStrings[] = $val;
        }
    }

    // Leer primera hoja
    $sheetXml = $zip->getFromName('xl/worksheets/sheet1.xml');
    if (!$sheetXml) {
        // Intentar sheet2 si sheet1 es instrucciones
        $sheetXml = $zip->getFromName('xl/worksheets/sheet2.xml');
    }
    $zip->close();

    if (!$sheetXml) return $rows;

    $sheet = simplexml_load_string($sheetXml);
    $headers = null;
    $skipRows = 0;

    foreach ($sheet->sheetData->row as $row) {
        $rowData = [];
        foreach ($row->c as $cell) {
            $colLetter = preg_replace('/[0-9]/', '', (string)$cell['r']);
            $colIdx    = colToIndex($colLetter) - 1;

            $type = (string)$cell['t'];
            $val  = (string)$cell->v;

            if ($type === 's') {
                $val = $sharedStrings[(int)$val] ?? '';
            } elseif ($type === 'b') {
                $val = $val ? 'TRUE' : 'FALSE';
            }

            // Asegurar que el índice existe
            while (count($rowData) <= $colIdx) $rowData[] = '';
            $rowData[$colIdx] = $val;
        }

        if (!$headers) {
            // Primera fila = headers (nombre de columnas)
            $headers = array_map('strtolower', array_map('trim', $rowData));
            // Si la primera fila parece ser el título grande, saltarla
            if (!in_array('codigo', $headers) && !in_array('nombre', $headers)) {
                $headers = null;
            }
            continue;
        }

        // Saltar fila secundaria de nombres de campo (contiene "codigo" literal)
        if (!empty($rowData[0]) && strtolower(trim($rowData[0])) === 'codigo') {
            continue;
        }

        if (!empty(array_filter($rowData))) {
            $combined = [];
            foreach ($headers as $hi => $hname) {
                $combined[$hname] = $rowData[$hi] ?? '';
            }
            $rows[] = $combined;
        }
    }

    return $rows;
}

function colToIndex($col) {
    $col = strtoupper($col);
    $idx = 0;
    for ($i = 0; $i < strlen($col); $i++) {
        $idx = $idx * 26 + (ord($col[$i]) - 64);
    }
    return $idx;
}
?>
