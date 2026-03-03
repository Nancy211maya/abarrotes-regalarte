<?php
// ============================================
//  API: Reportes de ventas
//  Archivo: api/reportes.php
// ============================================

header('Content-Type: application/json; charset=utf-8');
header('Access-Control-Allow-Origin: *');
header('Access-Control-Allow-Methods: GET, OPTIONS');
header('Access-Control-Allow-Headers: Content-Type, X-Session-Token');

if ($_SERVER['REQUEST_METHOD'] === 'OPTIONS') { exit; }

require_once '../db.php';

// Verificar sesión
$token = $_SERVER['HTTP_X_SESSION_TOKEN'] ?? '';
$stmt = $pdo->prepare(
    "SELECT u.id, u.rol, u.nombre FROM sesiones s
     JOIN usuarios u ON u.id = s.usuario_id
     WHERE s.id = ? AND s.expira_at > NOW() AND u.activo = 1"
);
$stmt->execute([$token]);
$usuario = $stmt->fetch();
if (!$usuario) { http_response_code(401); echo json_encode(['ok'=>false,'error'=>'No autorizado']); exit; }

$tipo = $_GET['tipo'] ?? 'resumen';

// ─────────────────────────────────────────
//  RESUMEN GENERAL (tarjetas KPI)
// ─────────────────────────────────────────
if ($tipo === 'resumen') {
    // Hoy
    $hoy = $pdo->query("SELECT COUNT(*) as ventas, COALESCE(SUM(total),0) as monto FROM ventas WHERE DATE(fecha)=CURDATE()")->fetch();
    // Esta semana
    $semana = $pdo->query("SELECT COUNT(*) as ventas, COALESCE(SUM(total),0) as monto FROM ventas WHERE YEARWEEK(fecha,1)=YEARWEEK(NOW(),1)")->fetch();
    // Este mes
    $mes = $pdo->query("SELECT COUNT(*) as ventas, COALESCE(SUM(total),0) as monto FROM ventas WHERE YEAR(fecha)=YEAR(NOW()) AND MONTH(fecha)=MONTH(NOW())")->fetch();
    // Ticket promedio hoy
    $promHoy = $hoy['ventas'] > 0 ? $hoy['monto'] / $hoy['ventas'] : 0;
    // Productos con stock bajo
    $stockBajo = $pdo->query("SELECT COUNT(*) as n FROM productos WHERE stock <= stock_minimo AND stock > 0")->fetchColumn();
    $sinStock  = $pdo->query("SELECT COUNT(*) as n FROM productos WHERE stock = 0")->fetchColumn();
    // Total productos
    $totalProds = $pdo->query("SELECT COUNT(*) FROM productos")->fetchColumn();

    echo json_encode([
        'ok' => true,
        'hoy'        => ['ventas'=>(int)$hoy['ventas'],   'monto'=>round($hoy['monto'],2)],
        'semana'     => ['ventas'=>(int)$semana['ventas'],'monto'=>round($semana['monto'],2)],
        'mes'        => ['ventas'=>(int)$mes['ventas'],   'monto'=>round($mes['monto'],2)],
        'prom_hoy'   => round($promHoy, 2),
        'stock_bajo' => (int)$stockBajo,
        'sin_stock'  => (int)$sinStock,
        'total_prods'=> (int)$totalProds,
    ]);
    exit;
}

// ─────────────────────────────────────────
//  VENTAS POR DÍA (últimos 30 días)
// ─────────────────────────────────────────
if ($tipo === 'por_dia') {
    $stmt = $pdo->query(
        "SELECT DATE(fecha) as dia,
                COUNT(*) as num_ventas,
                COALESCE(SUM(total),0) as monto
         FROM ventas
         WHERE fecha >= DATE_SUB(CURDATE(), INTERVAL 29 DAY)
         GROUP BY DATE(fecha)
         ORDER BY dia ASC"
    );
    $rows = $stmt->fetchAll();

    // Rellenar días sin ventas
    $resultado = [];
    for ($i = 29; $i >= 0; $i--) {
        $dia = date('Y-m-d', strtotime("-$i days"));
        $encontrado = array_filter($rows, fn($r) => $r['dia'] === $dia);
        $e = reset($encontrado);
        $resultado[] = [
            'dia'        => $dia,
            'label'      => date('d/m', strtotime($dia)),
            'num_ventas' => $e ? (int)$e['num_ventas'] : 0,
            'monto'      => $e ? round($e['monto'], 2) : 0,
        ];
    }
    echo json_encode(['ok' => true, 'datos' => $resultado]);
    exit;
}

// ─────────────────────────────────────────
//  VENTAS POR HORA (hoy)
// ─────────────────────────────────────────
if ($tipo === 'por_hora') {
    $stmt = $pdo->query(
        "SELECT HOUR(fecha) as hora, COUNT(*) as num_ventas, COALESCE(SUM(total),0) as monto
         FROM ventas WHERE DATE(fecha) = CURDATE()
         GROUP BY HOUR(fecha) ORDER BY hora"
    );
    $rows = $stmt->fetchAll();
    $resultado = [];
    for ($h = 6; $h <= 22; $h++) {
        $e = array_filter($rows, fn($r) => (int)$r['hora'] === $h);
        $e = reset($e);
        $resultado[] = [
            'hora'       => $h,
            'label'      => sprintf('%02d:00', $h),
            'num_ventas' => $e ? (int)$e['num_ventas'] : 0,
            'monto'      => $e ? round($e['monto'], 2) : 0,
        ];
    }
    echo json_encode(['ok' => true, 'datos' => $resultado]);
    exit;
}

// ─────────────────────────────────────────
//  TOP PRODUCTOS MÁS VENDIDOS
// ─────────────────────────────────────────
if ($tipo === 'top_productos') {
    $periodo = $_GET['periodo'] ?? 'mes'; // hoy | semana | mes | todo
    $where = match($periodo) {
        'hoy'    => "WHERE DATE(v.fecha) = CURDATE()",
        'semana' => "WHERE YEARWEEK(v.fecha,1) = YEARWEEK(NOW(),1)",
        'mes'    => "WHERE YEAR(v.fecha)=YEAR(NOW()) AND MONTH(v.fecha)=MONTH(NOW())",
        default  => ""
    };
    $stmt = $pdo->query(
        "SELECT d.nombre_producto as nombre,
                SUM(d.cantidad) as unidades,
                SUM(d.subtotal) as monto
         FROM venta_detalle d
         JOIN ventas v ON v.id = d.venta_id
         $where
         GROUP BY d.nombre_producto
         ORDER BY unidades DESC
         LIMIT 10"
    );
    echo json_encode(['ok' => true, 'datos' => $stmt->fetchAll()]);
    exit;
}

// ─────────────────────────────────────────
//  VENTAS POR MÉTODO DE PAGO
// ─────────────────────────────────────────
if ($tipo === 'por_metodo') {
    $stmt = $pdo->query(
        "SELECT metodo_pago, COUNT(*) as num, COALESCE(SUM(total),0) as monto
         FROM ventas
         WHERE YEAR(fecha)=YEAR(NOW()) AND MONTH(fecha)=MONTH(NOW())
         GROUP BY metodo_pago"
    );
    echo json_encode(['ok' => true, 'datos' => $stmt->fetchAll()]);
    exit;
}

// ─────────────────────────────────────────
//  VENTAS POR CAJERO (este mes)
// ─────────────────────────────────────────
if ($tipo === 'por_cajero') {
    $stmt = $pdo->query(
        "SELECT cajero_nombre, COUNT(*) as num_ventas, COALESCE(SUM(total),0) as monto
         FROM ventas
         WHERE YEAR(fecha)=YEAR(NOW()) AND MONTH(fecha)=MONTH(NOW())
         GROUP BY cajero_nombre ORDER BY monto DESC"
    );
    echo json_encode(['ok' => true, 'datos' => $stmt->fetchAll()]);
    exit;
}

// ─────────────────────────────────────────
//  ALERTAS DE STOCK
// ─────────────────────────────────────────
if ($tipo === 'alertas_stock') {
    $stmt = $pdo->query(
        "SELECT nombre, codigo, stock, stock_minimo, categoria,
                CASE WHEN stock=0 THEN 'agotado' ELSE 'bajo' END as nivel
         FROM productos
         WHERE stock <= stock_minimo
         ORDER BY stock ASC
         LIMIT 20"
    );
    echo json_encode(['ok' => true, 'datos' => $stmt->fetchAll()]);
    exit;
}

// ─────────────────────────────────────────
//  VENTAS POR CATEGORÍA (este mes)
// ─────────────────────────────────────────
if ($tipo === 'por_categoria') {
    $stmt = $pdo->query(
        "SELECT p.categoria, SUM(d.cantidad) as unidades, SUM(d.subtotal) as monto
         FROM venta_detalle d
         JOIN ventas v ON v.id = d.venta_id
         JOIN productos p ON p.id = d.producto_id
         WHERE YEAR(v.fecha)=YEAR(NOW()) AND MONTH(v.fecha)=MONTH(NOW())
         GROUP BY p.categoria ORDER BY monto DESC"
    );
    echo json_encode(['ok' => true, 'datos' => $stmt->fetchAll()]);
    exit;
}

http_response_code(400);
echo json_encode(['error' => 'Tipo de reporte no válido']);
?>
