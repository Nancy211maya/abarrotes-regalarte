<?php
// ============================================
//  API: Alertas de stock por Email
//  Archivo: api/alertas.php
//  
//  Cómo funciona:
//  - GET ?accion=verificar  → revisa stock y envía alertas si hay productos bajos
//  - GET ?accion=config      → obtiene configuración de alertas
//  - POST ?accion=config     → guarda configuración
//  - GET ?accion=test        → envía correo de prueba
//  - GET ?accion=log         → historial de alertas enviadas
// ============================================

header('Content-Type: application/json; charset=utf-8');
header('Access-Control-Allow-Origin: *');
header('Access-Control-Allow-Methods: GET, POST, OPTIONS');
header('Access-Control-Allow-Headers: Content-Type, X-Session-Token');
if ($_SERVER['REQUEST_METHOD'] === 'OPTIONS') { exit; }

require_once '../db.php';

// Verificar sesión (solo admin)
$token = $_SERVER['HTTP_X_SESSION_TOKEN'] ?? '';
$stmt = $pdo->prepare("SELECT u.id, u.rol, u.nombre FROM sesiones s JOIN usuarios u ON u.id = s.usuario_id WHERE s.id = ? AND s.expira_at > NOW() AND u.activo = 1");
$stmt->execute([$token]);
$usuario = $stmt->fetch();
if (!$usuario || $usuario['rol'] !== 'admin') {
    http_response_code(401);
    echo json_encode(['ok' => false, 'error' => 'No autorizado']);
    exit;
}

$accion = $_GET['accion'] ?? '';
$input  = json_decode(file_get_contents('php://input'), true) ?? [];

// ─────────────────────────────────────────
//  GET CONFIG
// ─────────────────────────────────────────
if ($accion === 'config') {
    $configs = $pdo->query("SELECT * FROM alertas_config ORDER BY id")->fetchAll();
    echo json_encode(['ok' => true, 'configs' => $configs]);
    exit;
}

// ─────────────────────────────────────────
//  POST CONFIG
// ─────────────────────────────────────────
if ($accion === 'guardar_config' && $_SERVER['REQUEST_METHOD'] === 'POST') {
    $tipo    = $input['tipo']    ?? 'email';
    $destino = trim($input['destino'] ?? '');
    $activo  = intval($input['activo'] ?? 1);
    $alerta_stock  = intval($input['alerta_stock'] ?? 1);
    $alerta_ventas = intval($input['alerta_ventas'] ?? 0);

    if (!$destino) {
        echo json_encode(['ok' => false, 'error' => 'El destino es requerido']);
        exit;
    }

    // Upsert: si ya existe para este tipo, actualizar; si no, crear
    $existe = $pdo->prepare("SELECT id FROM alertas_config WHERE tipo = ?");
    $existe->execute([$tipo]);
    $reg = $existe->fetch();

    if ($reg) {
        $pdo->prepare("UPDATE alertas_config SET destino=?, activo=?, alerta_stock=?, alerta_ventas=? WHERE id=?")
            ->execute([$destino, $activo, $alerta_stock, $alerta_ventas, $reg['id']]);
    } else {
        $pdo->prepare("INSERT INTO alertas_config (tipo, destino, activo, alerta_stock, alerta_ventas) VALUES (?,?,?,?,?)")
            ->execute([$tipo, $destino, $activo, $alerta_stock, $alerta_ventas]);
    }
    echo json_encode(['ok' => true]);
    exit;
}

// ─────────────────────────────────────────
//  VERIFICAR Y ENVIAR ALERTAS DE STOCK
// ─────────────────────────────────────────
if ($accion === 'verificar' || $accion === 'test') {
    // Obtener productos con stock bajo o agotado
    $prods = $pdo->query(
        "SELECT nombre, codigo, stock, stock_minimo, categoria
         FROM productos
         WHERE stock <= stock_minimo
         ORDER BY stock ASC"
    )->fetchAll();

    if (empty($prods) && $accion !== 'test') {
        echo json_encode(['ok' => true, 'enviado' => false, 'mensaje' => 'Stock en orden, sin alertas que enviar']);
        exit;
    }

    // Obtener configuraciones activas
    $configs = $pdo->query("SELECT * FROM alertas_config WHERE activo = 1 AND alerta_stock = 1")->fetchAll();

    if (empty($configs)) {
        echo json_encode(['ok' => true, 'enviado' => false, 'mensaje' => 'No hay destinos de alerta configurados']);
        exit;
    }

    $enviados = 0;
    $errores  = [];

    foreach ($configs as $cfg) {
        if ($cfg['tipo'] === 'email') {
            $resultado = enviarEmailAlerta($cfg['destino'], $prods, $accion === 'test');
            if ($resultado['ok']) {
                $enviados++;
                registrarLog($pdo, 'stock_email', $cfg['destino'], 'ok', count($prods).' productos con alerta');
            } else {
                $errores[] = $resultado['error'];
                registrarLog($pdo, 'stock_email', $cfg['destino'], 'error', $resultado['error']);
            }
        }
        // WhatsApp via API de terceros (Twilio/CallMeBot) - ver notas abajo
        if ($cfg['tipo'] === 'whatsapp') {
            $resultado = enviarWhatsApp($cfg['destino'], $prods, $accion === 'test');
            if ($resultado['ok']) {
                $enviados++;
                registrarLog($pdo, 'stock_whatsapp', $cfg['destino'], 'ok', count($prods).' productos');
            } else {
                $errores[] = $resultado['error'];
                registrarLog($pdo, 'stock_whatsapp', $cfg['destino'], 'error', $resultado['error']);
            }
        }
    }

    echo json_encode([
        'ok'             => true,
        'enviado'        => $enviados > 0,
        'num_enviados'   => $enviados,
        'num_productos'  => count($prods),
        'errores'        => $errores
    ]);
    exit;
}

// ─────────────────────────────────────────
//  LOG DE ALERTAS
// ─────────────────────────────────────────
if ($accion === 'log') {
    $logs = $pdo->query(
        "SELECT * FROM alertas_log ORDER BY created_at DESC LIMIT 50"
    )->fetchAll();
    echo json_encode(['ok' => true, 'logs' => $logs]);
    exit;
}

// ══════════════════════════════════════════
//  FUNCIONES HELPER
// ══════════════════════════════════════════

function enviarEmailAlerta($destino, $productos, $esTest = false) {
    $fecha  = date('d/M/Y H:i');
    $total  = count($productos);
    $agotados = array_filter($productos, fn($p) => $p['stock'] == 0);
    $bajos    = array_filter($productos, fn($p) => $p['stock'] > 0);

    // Generar tabla HTML de productos
    $filasHTML = '';
    foreach ($productos as $p) {
        $estado = $p['stock'] == 0 ? '🔴 AGOTADO' : '🟡 Stock bajo';
        $color  = $p['stock'] == 0 ? '#e05c5c' : '#f5a623';
        $filasHTML .= "
        <tr style='border-bottom:1px solid #eee;'>
          <td style='padding:8px 12px;'>{$p['nombre']}</td>
          <td style='padding:8px 12px;font-family:monospace;color:#666;'>{$p['codigo']}</td>
          <td style='padding:8px 12px;text-align:center;font-weight:700;color:{$color};'>{$p['stock']}</td>
          <td style='padding:8px 12px;text-align:center;color:#999;'>{$p['stock_minimo']}</td>
          <td style='padding:8px 12px;'><span style='background:{$color}22;color:{$color};padding:2px 8px;border-radius:3px;font-size:11px;font-weight:700;'>{$estado}</span></td>
        </tr>";
    }

    $asunto = $esTest
        ? "[PRUEBA] Abarrotes Don Pepe - Alerta de stock"
        : "⚠ Alerta de stock — {$total} producto(s) requieren atención";

    $cuerpo = "
    <!DOCTYPE html>
    <html><head><meta charset='UTF-8'></head>
    <body style='font-family:Arial,sans-serif;background:#f5f5f5;padding:20px;'>
      <div style='max-width:600px;margin:0 auto;background:#fff;border-radius:10px;overflow:hidden;box-shadow:0 2px 10px rgba(0,0,0,.1);'>
        <div style='background:#1a1612;padding:24px;text-align:center;'>
          <div style='font-size:28px;font-weight:900;letter-spacing:3px;color:#f5a623;'>ABARROTES DON PEPE</div>
          <div style='color:#8a7a66;font-size:13px;margin-top:4px;'>Sistema POS — Alerta automática de inventario</div>
        </div>
        " . ($esTest ? "<div style='background:#fff3cd;border:1px solid #f5a623;padding:12px 20px;text-align:center;font-weight:700;color:#856404;'>⚠ ESTE ES UN CORREO DE PRUEBA</div>" : "") . "
        <div style='padding:24px;'>
          <h2 style='color:#e05c5c;margin:0 0 6px;'>⚠ Alerta de inventario</h2>
          <p style='color:#666;margin:0 0 20px;font-size:14px;'>Generada el {$fecha} · {$total} producto(s) requieren reposición</p>

          <div style='display:flex;gap:12px;margin-bottom:20px;'>
            <div style='flex:1;background:#fff5f5;border:1px solid #ffcccc;border-radius:8px;padding:14px;text-align:center;'>
              <div style='font-size:28px;font-weight:900;color:#e05c5c;'>" . count($agotados) . "</div>
              <div style='font-size:12px;color:#e05c5c;font-weight:700;'>AGOTADOS</div>
            </div>
            <div style='flex:1;background:#fffbf0;border:1px solid #ffe8a0;border-radius:8px;padding:14px;text-align:center;'>
              <div style='font-size:28px;font-weight:900;color:#f5a623;'>" . count($bajos) . "</div>
              <div style='font-size:12px;color:#f5a623;font-weight:700;'>STOCK BAJO</div>
            </div>
          </div>

          <table style='width:100%;border-collapse:collapse;font-size:13px;border:1px solid #eee;border-radius:8px;overflow:hidden;'>
            <thead>
              <tr style='background:#1a1612;color:#f5a623;'>
                <th style='padding:10px 12px;text-align:left;font-size:11px;letter-spacing:1px;'>PRODUCTO</th>
                <th style='padding:10px 12px;text-align:left;font-size:11px;letter-spacing:1px;'>CÓDIGO</th>
                <th style='padding:10px 12px;text-align:center;font-size:11px;letter-spacing:1px;'>STOCK</th>
                <th style='padding:10px 12px;text-align:center;font-size:11px;letter-spacing:1px;'>MÍN.</th>
                <th style='padding:10px 12px;font-size:11px;letter-spacing:1px;'>ESTADO</th>
              </tr>
            </thead>
            <tbody>{$filasHTML}</tbody>
          </table>

          <div style='background:#f9f9f9;border-radius:8px;padding:16px;margin-top:20px;font-size:13px;color:#666;'>
            💡 <strong>Acción requerida:</strong> Ingresa al sistema POS e ingresa las cantidades cuando surtas los productos.
            <br><br>
            <a href='http://localhost/abarrotes' style='background:#f5a623;color:#1a1612;padding:10px 20px;border-radius:6px;text-decoration:none;font-weight:700;display:inline-block;'>Ir al Sistema POS →</a>
          </div>
        </div>
        <div style='background:#f5f5f5;padding:14px 24px;text-align:center;font-size:11px;color:#999;border-top:1px solid #eee;'>
          Abarrotes Don Pepe · Sistema POS v2.0 · Generado automáticamente
        </div>
      </div>
    </body></html>";

    // Headers del email
    $headers  = "MIME-Version: 1.0\r\n";
    $headers .= "Content-Type: text/html; charset=UTF-8\r\n";
    $headers .= "From: Sistema POS Don Pepe <no-reply@donpepe.local>\r\n";
    $headers .= "X-Mailer: PHP/" . phpversion();

    $enviado = mail($destino, $asunto, $cuerpo, $headers);

    if ($enviado) {
        return ['ok' => true];
    } else {
        return ['ok' => false, 'error' => "No se pudo enviar a {$destino}. Verifica la config de mail en PHP/XAMPP"];
    }
}

function enviarWhatsApp($numero, $productos, $esTest = false) {
    // ─────────────────────────────────────────────────────────
    //  Opción gratuita: CallMeBot API
    //  1. Agrega +34 644 59 78 74 a tus contactos de WhatsApp
    //  2. Envía "I allow callmebot to send me messages" al número
    //  3. Recibirás tu API key
    //  4. Configúrala en ajustes del sistema
    // ─────────────────────────────────────────────────────────
    
    $apiKey = $GLOBALS['pdo']->query("SELECT valor FROM configuracion WHERE clave='whatsapp_api_key' LIMIT 1")->fetchColumn();
    
    if (!$apiKey) {
        return ['ok' => false, 'error' => 'API key de WhatsApp no configurada. Ve a Configuración del sistema.'];
    }

    $total    = count($productos);
    $agotados = count(array_filter($productos, fn($p) => $p['stock'] == 0));
    $lista    = implode("\n", array_map(fn($p) => "• {$p['nombre']}: {$p['stock']} uds", array_slice($productos, 0, 8)));
    if ($total > 8) $lista .= "\n• ...y " . ($total - 8) . " más";

    $mensaje = $esTest
        ? "🧪 PRUEBA - Abarrotes Don Pepe\nSistema POS funcionando correctamente ✓"
        : "⚠ ALERTA DE STOCK\nAbarrotes Don Pepe\n\n🔴 {$agotados} agotados\n📦 {$total} con stock bajo\n\n{$lista}\n\n📱 Ingresa al sistema para actualizar.";

    $url = "https://api.callmebot.com/whatsapp.php?phone={$numero}&text=" . urlencode($mensaje) . "&apikey={$apiKey}";

    $ctx = stream_context_create(['http' => ['timeout' => 10]]);
    $resp = @file_get_contents($url, false, $ctx);

    if ($resp !== false && strpos($resp, 'Message queued') !== false) {
        return ['ok' => true];
    }
    return ['ok' => false, 'error' => "Error al enviar WhatsApp a {$numero}. Verifica el número y API key."];
}

function registrarLog($pdo, $tipo, $destino, $resultado, $mensaje) {
    $pdo->prepare("INSERT INTO alertas_log (tipo, mensaje, enviado_a, resultado) VALUES (?,?,?,?)")
        ->execute([$tipo, $mensaje, $destino, $resultado]);
}

http_response_code(400);
echo json_encode(['error' => 'Acción no válida']);
?>
