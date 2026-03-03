<?php
// ============================================
//  API: Productos (con precio mayoreo)
//  Archivo: api/productos.php
// ============================================

header('Content-Type: application/json; charset=utf-8');
header('Access-Control-Allow-Origin: *');
header('Access-Control-Allow-Methods: GET, POST, PUT, DELETE, OPTIONS');
header('Access-Control-Allow-Headers: Content-Type, X-Session-Token');
if ($_SERVER['REQUEST_METHOD'] === 'OPTIONS') { exit; }

require_once '../db.php';

$method = $_SERVER['REQUEST_METHOD'];
$input  = json_decode(file_get_contents('php://input'), true) ?? [];

// GET — buscar o listar
if ($method === 'GET') {
    if (!empty($_GET['codigo'])) {
        $stmt = $pdo->prepare("SELECT * FROM productos WHERE codigo = ?");
        $stmt->execute([trim($_GET['codigo'])]);
        $prod = $stmt->fetch();
        if ($prod) {
            // Aplicar precio mayoreo si se pide qty suficiente
            $qty = intval($_GET['qty'] ?? 1);
            if ($prod['precio_mayoreo'] && $qty >= $prod['qty_mayoreo']) {
                $prod['precio_aplicado'] = $prod['precio_mayoreo'];
                $prod['es_mayoreo']      = true;
            } else {
                $prod['precio_aplicado'] = $prod['precio'];
                $prod['es_mayoreo']      = false;
            }
            echo json_encode(['ok' => true, 'producto' => $prod]);
        } else {
            http_response_code(404);
            echo json_encode(['ok' => false, 'error' => 'Producto no encontrado']);
        }
        exit;
    }
    if (!empty($_GET['buscar'])) {
        $q = '%' . $_GET['buscar'] . '%';
        $stmt = $pdo->prepare("SELECT * FROM productos WHERE nombre LIKE ? OR codigo LIKE ? ORDER BY nombre");
        $stmt->execute([$q, $q]);
        echo json_encode(['ok' => true, 'productos' => $stmt->fetchAll()]);
        exit;
    }
    $stmt = $pdo->query("SELECT * FROM productos ORDER BY nombre");
    echo json_encode(['ok' => true, 'productos' => $stmt->fetchAll()]);
    exit;
}

// POST — crear
if ($method === 'POST') {
    foreach (['codigo','nombre','categoria','precio','stock'] as $c) {
        if (!isset($input[$c]) || $input[$c] === '') {
            http_response_code(400);
            echo json_encode(['ok' => false, 'error' => "Campo requerido: $c"]);
            exit;
        }
    }
    $check = $pdo->prepare("SELECT id FROM productos WHERE codigo = ?");
    $check->execute([$input['codigo']]);
    if ($check->fetch()) {
        http_response_code(409);
        echo json_encode(['ok' => false, 'error' => 'El código de barras ya existe']);
        exit;
    }
    $pm = isset($input['precio_mayoreo']) && $input['precio_mayoreo'] !== '' ? floatval($input['precio_mayoreo']) : null;
    $qm = intval($input['qty_mayoreo'] ?? 6);
    $stmt = $pdo->prepare(
        "INSERT INTO productos (codigo, nombre, categoria, precio, precio_mayoreo, qty_mayoreo, stock, stock_minimo, notas)
         VALUES (?,?,?,?,?,?,?,?,?)"
    );
    $stmt->execute([
        trim($input['codigo']), trim($input['nombre']), $input['categoria'],
        floatval($input['precio']), $pm, $qm,
        intval($input['stock']), intval($input['stock_minimo'] ?? 5),
        trim($input['notas'] ?? '')
    ]);
    echo json_encode(['ok' => true, 'id' => $pdo->lastInsertId()]);
    exit;
}

// PUT — editar
if ($method === 'PUT') {
    if (empty($input['id'])) { http_response_code(400); echo json_encode(['ok'=>false,'error'=>'ID requerido']); exit; }
    $pm = isset($input['precio_mayoreo']) && $input['precio_mayoreo'] !== '' ? floatval($input['precio_mayoreo']) : null;
    $qm = intval($input['qty_mayoreo'] ?? 6);
    $stmt = $pdo->prepare(
        "UPDATE productos SET nombre=?, categoria=?, precio=?, precio_mayoreo=?, qty_mayoreo=?, stock=?, stock_minimo=?, notas=?
         WHERE id=?"
    );
    $stmt->execute([
        trim($input['nombre']), $input['categoria'],
        floatval($input['precio']), $pm, $qm,
        intval($input['stock']), intval($input['stock_minimo'] ?? 5),
        trim($input['notas'] ?? ''), intval($input['id'])
    ]);
    echo json_encode(['ok' => true]);
    exit;
}

// DELETE
if ($method === 'DELETE') {
    if (empty($input['id'])) { http_response_code(400); echo json_encode(['ok'=>false,'error'=>'ID requerido']); exit; }
    $pdo->prepare("DELETE FROM productos WHERE id = ?")->execute([intval($input['id'])]);
    echo json_encode(['ok' => true]);
    exit;
}

http_response_code(405);
echo json_encode(['error' => 'Método no permitido']);
?>
