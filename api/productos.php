<?php
header('Content-Type: application/json');
header('Access-Control-Allow-Origin: *');
header('Access-Control-Allow-Methods: GET, POST, PUT, DELETE');
header('Access-Control-Allow-Headers: Content-Type');

require_once '../db.php';
$method = $_SERVER['REQUEST_METHOD'];
$input = json_decode(file_get_contents('php://input'), true);

// GET — buscar por código o listar todos
if ($method === 'GET') {
    if (isset($_GET['codigo'])) {
        $stmt = $pdo->prepare("SELECT * FROM productos WHERE codigo = ?");
        $stmt->execute([$_GET['codigo']]);
        $prod = $stmt->fetch(PDO::FETCH_ASSOC);
        echo $prod ? json_encode($prod) : json_encode(['error' => 'No encontrado']);
    } else {
        $stmt = $pdo->query("SELECT * FROM productos ORDER BY nombre");
        echo json_encode($stmt->fetchAll(PDO::FETCH_ASSOC));
    }
}

// POST — crear producto
if ($method === 'POST') {
    $stmt = $pdo->prepare("INSERT INTO productos (codigo, nombre, categoria, precio, stock, stock_minimo)
                           VALUES (?,?,?,?,?,?)");
    $stmt->execute([$input['codigo'], $input['nombre'], $input['categoria'],
                    $input['precio'], $input['stock'], $input['stock_minimo'] ?? 5]);
    echo json_encode(['ok' => true, 'id' => $pdo->lastInsertId()]);
}

// PUT — editar producto
if ($method === 'PUT') {
    $stmt = $pdo->prepare("UPDATE productos SET nombre=?, categoria=?, precio=?, stock=?, stock_minimo=?
                           WHERE id=?");
    $stmt->execute([$input['nombre'], $input['categoria'], $input['precio'],
                    $input['stock'], $input['stock_minimo'], $input['id']]);
    echo json_encode(['ok' => true]);
}
?>