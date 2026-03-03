<?php
header('Content-Type: application/json');
header('Access-Control-Allow-Origin: *');
header('Access-Control-Allow-Methods: POST, GET');
header('Access-Control-Allow-Headers: Content-Type');

require_once '../db.php';
$method = $_SERVER['REQUEST_METHOD'];
$input = json_decode(file_get_contents('php://input'), true);

// POST — registrar venta completa
if ($method === 'POST') {
    $pdo->beginTransaction();
    try {
        // insertar cabecera de venta
        $stmt = $pdo->prepare("INSERT INTO ventas (total, metodo_pago, recibido, cambio)
                               VALUES (?,?,?,?)");
        $stmt->execute([$input['total'], $input['metodo'], $input['recibido'], $input['cambio']]);
        $ventaId = $pdo->lastInsertId();

        // insertar detalle y descontar stock
        foreach ($input['items'] as $item) {
            $stmt = $pdo->prepare("INSERT INTO venta_detalle
                (venta_id, producto_id, nombre_producto, precio_unitario, cantidad, subtotal)
                VALUES (?,?,?,?,?,?)");
            $stmt->execute([$ventaId, $item['id'], $item['nombre'],
                            $item['precio'], $item['qty'], $item['precio'] * $item['qty']]);

            $stmt2 = $pdo->prepare("UPDATE productos SET stock = stock - ? WHERE id = ?");
            $stmt2->execute([$item['qty'], $item['id']]);
        }

        $pdo->commit();
        echo json_encode(['ok' => true, 'venta_id' => $ventaId]);
    } catch (Exception $e) {
        $pdo->rollBack();
        echo json_encode(['error' => $e->getMessage()]);
    }
}

// GET — historial de ventas
if ($method === 'GET') {
    $stmt = $pdo->query("SELECT v.*, COUNT(d.id) as articulos
                         FROM ventas v
                         LEFT JOIN venta_detalle d ON d.venta_id = v.id
                         GROUP BY v.id ORDER BY v.fecha DESC LIMIT 50");
    echo json_encode($stmt->fetchAll(PDO::FETCH_ASSOC));
}
?>