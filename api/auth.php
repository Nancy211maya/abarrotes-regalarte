<?php
// ============================================
//  API: Autenticación
//  Archivo: api/auth.php
// ============================================

header('Content-Type: application/json; charset=utf-8');
header('Access-Control-Allow-Origin: *');
header('Access-Control-Allow-Methods: GET, POST, PUT, DELETE, OPTIONS');
header('Access-Control-Allow-Headers: Content-Type, X-Session-Token');

if ($_SERVER['REQUEST_METHOD'] === 'OPTIONS') { exit; }

require_once '../db.php';

$method = $_SERVER['REQUEST_METHOD'];
$input  = json_decode(file_get_contents('php://input'), true) ?? [];
$action = $_GET['action'] ?? '';

// ──────────────────────────────────────────
//  HELPERS
// ──────────────────────────────────────────
function generarToken() {
    return bin2hex(random_bytes(32));
}

function verificarSesion($pdo) {
    $token = $_SERVER['HTTP_X_SESSION_TOKEN'] ?? $_GET['token'] ?? '';
    if (!$token) return null;

    $stmt = $pdo->prepare(
        "SELECT u.id, u.nombre, u.usuario, u.rol
         FROM sesiones s
         JOIN usuarios u ON u.id = s.usuario_id
         WHERE s.id = ? AND s.expira_at > NOW() AND u.activo = 1"
    );
    $stmt->execute([$token]);
    return $stmt->fetch() ?: null;
}

function renovarSesion($pdo, $token) {
    $stmt = $pdo->prepare("UPDATE sesiones SET expira_at = DATE_ADD(NOW(), INTERVAL 8 HOUR) WHERE id = ?");
    $stmt->execute([$token]);
}

// ──────────────────────────────────────────
//  POST: LOGIN
// ──────────────────────────────────────────
if ($method === 'POST' && $action === 'login') {
    $usuario  = trim($input['usuario'] ?? '');
    $password = $input['password'] ?? '';

    if (!$usuario || !$password) {
        http_response_code(400);
        echo json_encode(['ok' => false, 'error' => 'Usuario y contraseña requeridos']);
        exit;
    }

    $stmt = $pdo->prepare("SELECT * FROM usuarios WHERE usuario = ? AND activo = 1");
    $stmt->execute([$usuario]);
    $user = $stmt->fetch();

    if (!$user || !password_verify($password, $user['password'])) {
        http_response_code(401);
        echo json_encode(['ok' => false, 'error' => 'Usuario o contraseña incorrectos']);
        exit;
    }

    // Crear sesión (8 horas)
    $token = generarToken();
    $ip    = $_SERVER['REMOTE_ADDR'] ?? '127.0.0.1';

    $stmt = $pdo->prepare(
        "INSERT INTO sesiones (id, usuario_id, ip, expira_at)
         VALUES (?, ?, ?, DATE_ADD(NOW(), INTERVAL 8 HOUR))"
    );
    $stmt->execute([$token, $user['id'], $ip]);

    // Actualizar último acceso
    $pdo->prepare("UPDATE usuarios SET ultimo_acceso = NOW() WHERE id = ?")->execute([$user['id']]);

    // Limpiar sesiones viejas
    $pdo->exec("DELETE FROM sesiones WHERE expira_at < NOW()");

    echo json_encode([
        'ok'     => true,
        'token'  => $token,
        'nombre' => $user['nombre'],
        'rol'    => $user['rol'],
        'id'     => $user['id']
    ]);
    exit;
}

// ──────────────────────────────────────────
//  POST: LOGOUT
// ──────────────────────────────────────────
if ($method === 'POST' && $action === 'logout') {
    $token = $_SERVER['HTTP_X_SESSION_TOKEN'] ?? $input['token'] ?? '';
    if ($token) {
        $pdo->prepare("DELETE FROM sesiones WHERE id = ?")->execute([$token]);
    }
    echo json_encode(['ok' => true]);
    exit;
}

// ──────────────────────────────────────────
//  GET: VERIFICAR TOKEN
// ──────────────────────────────────────────
if ($method === 'GET' && $action === 'verificar') {
    $token = $_SERVER['HTTP_X_SESSION_TOKEN'] ?? $_GET['token'] ?? '';
    $user  = verificarSesion($pdo);
    if ($user) {
        renovarSesion($pdo, $token);
        echo json_encode(['ok' => true, 'usuario' => $user]);
    } else {
        http_response_code(401);
        echo json_encode(['ok' => false, 'error' => 'Sesión inválida o expirada']);
    }
    exit;
}

// ──────────────────────────────────────────
//  A partir de aquí se requiere autenticación
// ──────────────────────────────────────────
$usuarioActual = verificarSesion($pdo);
if (!$usuarioActual) {
    http_response_code(401);
    echo json_encode(['ok' => false, 'error' => 'No autorizado']);
    exit;
}

// ──────────────────────────────────────────
//  GET: LISTAR USUARIOS (solo admin)
// ──────────────────────────────────────────
if ($method === 'GET' && $action === 'usuarios') {
    if ($usuarioActual['rol'] !== 'admin') {
        http_response_code(403);
        echo json_encode(['ok' => false, 'error' => 'Sin permisos']);
        exit;
    }
    $stmt = $pdo->query(
        "SELECT id, nombre, usuario, rol, activo, ultimo_acceso, created_at
         FROM usuarios ORDER BY rol, nombre"
    );
    echo json_encode(['ok' => true, 'usuarios' => $stmt->fetchAll()]);
    exit;
}

// ──────────────────────────────────────────
//  POST: CREAR USUARIO (solo admin)
// ──────────────────────────────────────────
if ($method === 'POST' && $action === 'crear') {
    if ($usuarioActual['rol'] !== 'admin') {
        http_response_code(403); echo json_encode(['ok' => false, 'error' => 'Sin permisos']); exit;
    }

    $nombre   = trim($input['nombre'] ?? '');
    $usuario  = trim($input['usuario'] ?? '');
    $password = $input['password'] ?? '';
    $rol      = $input['rol'] ?? 'cajero';

    if (!$nombre || !$usuario || !$password) {
        http_response_code(400);
        echo json_encode(['ok' => false, 'error' => 'Todos los campos son requeridos']);
        exit;
    }
    if (strlen($password) < 6) {
        http_response_code(400);
        echo json_encode(['ok' => false, 'error' => 'La contraseña debe tener al menos 6 caracteres']);
        exit;
    }

    // Verificar usuario único
    $check = $pdo->prepare("SELECT id FROM usuarios WHERE usuario = ?");
    $check->execute([$usuario]);
    if ($check->fetch()) {
        http_response_code(409);
        echo json_encode(['ok' => false, 'error' => 'El nombre de usuario ya existe']);
        exit;
    }

    $hash = password_hash($password, PASSWORD_BCRYPT);
    $stmt = $pdo->prepare("INSERT INTO usuarios (nombre, usuario, password, rol) VALUES (?,?,?,?)");
    $stmt->execute([$nombre, $usuario, $hash, $rol]);

    echo json_encode(['ok' => true, 'id' => $pdo->lastInsertId()]);
    exit;
}

// ──────────────────────────────────────────
//  PUT: EDITAR USUARIO (solo admin)
// ──────────────────────────────────────────
if ($method === 'PUT' && $action === 'editar') {
    if ($usuarioActual['rol'] !== 'admin') {
        http_response_code(403); echo json_encode(['ok' => false, 'error' => 'Sin permisos']); exit;
    }

    $id     = intval($input['id'] ?? 0);
    $nombre = trim($input['nombre'] ?? '');
    $rol    = $input['rol'] ?? 'cajero';
    $activo = intval($input['activo'] ?? 1);

    if (!$id || !$nombre) {
        http_response_code(400); echo json_encode(['ok' => false, 'error' => 'Datos incompletos']); exit;
    }

    // Si viene nueva contraseña
    if (!empty($input['password'])) {
        if (strlen($input['password']) < 6) {
            http_response_code(400);
            echo json_encode(['ok' => false, 'error' => 'La contraseña debe tener al menos 6 caracteres']);
            exit;
        }
        $hash = password_hash($input['password'], PASSWORD_BCRYPT);
        $stmt = $pdo->prepare("UPDATE usuarios SET nombre=?, rol=?, activo=?, password=? WHERE id=?");
        $stmt->execute([$nombre, $rol, $activo, $hash, $id]);
    } else {
        $stmt = $pdo->prepare("UPDATE usuarios SET nombre=?, rol=?, activo=? WHERE id=?");
        $stmt->execute([$nombre, $rol, $activo, $id]);
    }

    echo json_encode(['ok' => true]);
    exit;
}

// ──────────────────────────────────────────
//  DELETE: ELIMINAR USUARIO (solo admin)
// ──────────────────────────────────────────
if ($method === 'DELETE' && $action === 'eliminar') {
    if ($usuarioActual['rol'] !== 'admin') {
        http_response_code(403); echo json_encode(['ok' => false, 'error' => 'Sin permisos']); exit;
    }
    $id = intval($input['id'] ?? 0);
    if ($id === $usuarioActual['id']) {
        http_response_code(400); echo json_encode(['ok' => false, 'error' => 'No puedes eliminarte a ti mismo']); exit;
    }
    $pdo->prepare("DELETE FROM usuarios WHERE id = ?")->execute([$id]);
    echo json_encode(['ok' => true]);
    exit;
}

// ──────────────────────────────────────────
//  POST: CAMBIAR MI CONTRASEÑA
// ──────────────────────────────────────────
if ($method === 'POST' && $action === 'cambiar_password') {
    $actual = $input['actual'] ?? '';
    $nueva  = $input['nueva']  ?? '';

    if (!$actual || !$nueva || strlen($nueva) < 6) {
        http_response_code(400);
        echo json_encode(['ok' => false, 'error' => 'Contraseña inválida (mínimo 6 caracteres)']);
        exit;
    }

    $stmt = $pdo->prepare("SELECT password FROM usuarios WHERE id = ?");
    $stmt->execute([$usuarioActual['id']]);
    $user = $stmt->fetch();

    if (!password_verify($actual, $user['password'])) {
        http_response_code(401);
        echo json_encode(['ok' => false, 'error' => 'Contraseña actual incorrecta']);
        exit;
    }

    $hash = password_hash($nueva, PASSWORD_BCRYPT);
    $pdo->prepare("UPDATE usuarios SET password = ? WHERE id = ?")->execute([$hash, $usuarioActual['id']]);
    echo json_encode(['ok' => true]);
    exit;
}

http_response_code(404);
echo json_encode(['error' => 'Acción no encontrada']);
?>
