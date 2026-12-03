<?php
// Walk-Pet: API mínima que guarda datos en MySQL.
// Recibe solicitudes POST con JSON; la acción se indica en la URL:
// api.php?accion=registro | solicitud | perfil.

// Parámetros de conexión a la base de datos.
const DB_HOST = '127.0.0.1';
const DB_NAME = 'walkpet';
const DB_USER = 'root';
const DB_PASS = '';

// Indica que las respuestas de la API se devolverán como JSON en UTF-8.
header('Content-Type: application/json; charset=utf-8');

// Envía una respuesta JSON con su código HTTP y detiene la ejecución.
function responder(array $datos, int $codigo = 200): never {
    http_response_code($codigo);
    echo json_encode($datos, JSON_UNESCAPED_UNICODE);
    exit;
}

// Solo se aceptan solicitudes POST. El cuerpo de la solicitud se interpreta como JSON.
if ($_SERVER['REQUEST_METHOD'] !== 'POST') responder(['error' => 'Método no permitido.'], 405);
$d = json_decode(file_get_contents('php://input'), true) ?: [];

// Crea la conexión PDO y configura el manejo de errores y el formato de resultados.
try {
    $pdo = new PDO('mysql:host=' . DB_HOST . ';dbname=' . DB_NAME . ';charset=utf8mb4', DB_USER, DB_PASS, [
        PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION,
        PDO::ATTR_DEFAULT_FETCH_MODE => PDO::FETCH_ASSOC,
    ]);
} catch (PDOException $e) {
    // Devuelve un error genérico sin revelar detalles internos de la conexión.
    responder(['error' => 'No se pudo conectar a la base de datos.'], 500);
}

// Busca el ID de un usuario por correo normalizado; devuelve null si no existe.
function idPorCorreo(PDO $pdo, string $correo): ?int {
    $st = $pdo->prepare('SELECT id FROM usuarios WHERE correo = ?');
    $st->execute([strtolower(trim($correo))]);
    $id = $st->fetchColumn();
    return $id === false ? null : (int)$id;
}

// Ejecuta la operación indicada por el parámetro "accion" de la URL.
switch ($_GET['accion'] ?? '') {

    case 'registro':
        // Normaliza el correo y comprueba los datos obligatorios y el rol permitido.
        $correo = strtolower(trim($d['correo'] ?? ''));
        $rol = $d['rol'] ?? '';
        if (trim($d['nombre'] ?? '') === '' || trim($d['telefono'] ?? '') === '' || !filter_var($correo, FILTER_VALIDATE_EMAIL) || !in_array($rol, ['dueno', 'paseador'], true))
            responder(['error' => 'Datos de registro incompletos.'], 422);
        // Impide crear otra cuenta con un correo que ya está registrado.
        if (idPorCorreo($pdo, $correo)) responder(['error' => 'Ya existe una cuenta con ese correo.'], 409);

        // Guarda el usuario y sus datos relacionados en una sola transacción.
        // Si ocurre un error, se revierten todas las inserciones.
        try {
            $pdo->beginTransaction();
            $pdo->prepare('INSERT INTO usuarios (nombre, telefono, correo, password_hash, rol) VALUES (?,?,?,?,?)')
                ->execute([trim($d['nombre']), trim($d['telefono']), $correo, password_hash($d['password'] ?? '', PASSWORD_DEFAULT), $rol]);
            $id = (int)$pdo->lastInsertId();

            // Para el rol dueño, guarda los datos de su mascota.
            if ($rol === 'dueno') {
                $m = $d['mascota'] ?? [];
                $pdo->prepare('INSERT INTO mascotas (usuario_id, nombre, tipo, edad, tamano, notas) VALUES (?,?,?,?,?,?)')
                    ->execute([$id, trim($m['nombre'] ?? ''), trim($m['tipo'] ?? ''), (int)($m['edad'] ?? 0), $m['tamano'] ?? 'Mediano', trim($m['notas'] ?? '')]);
            } else {
                // Para el rol paseador, guarda su experiencia, tarifa y descripción.
                $pdo->prepare('INSERT INTO paseadores (usuario_id, experiencia, tarifa, descripcion) VALUES (?,?,?,?)')
                    ->execute([$id, $d['experiencia'] ?? 'Sin experiencia', max(0, (int)($d['tarifa'] ?? 0)), trim($d['descripcion'] ?? '')]);
            }
            $pdo->commit();
        } catch (PDOException $e) {
            $pdo->rollBack();
            responder(['error' => 'No se pudo guardar el registro. Revisa los datos.'], 400);
        }
        responder(['ok' => true], 201);

    case 'solicitud':
        // Obtiene los IDs del solicitante y del destinatario a partir de sus correos.
        $de = idPorCorreo($pdo, $d['de'] ?? '');
        $a  = idPorCorreo($pdo, $d['a'] ?? '');
        if (!$de || !$a) responder(['error' => 'Usuarios no encontrados en la base de datos.'], 404);
        // Registra la solicitud; INSERT IGNORE omite duplicados si ya existe.
        $pdo->prepare('INSERT IGNORE INTO solicitudes (solicitante_id, destinatario_id) VALUES (?, ?)')->execute([$de, $a]);
        responder(['ok' => true], 201);

    case 'perfil':
        // Busca al usuario por correo y actualiza su nombre y teléfono.
        $id = idPorCorreo($pdo, $d['correo'] ?? '');
        if (!$id) responder(['error' => 'Usuario no encontrado.'], 404);
        $pdo->prepare('UPDATE usuarios SET nombre = ?, telefono = ? WHERE id = ?')
            ->execute([trim($d['nombre'] ?? ''), trim($d['telefono'] ?? ''), $id]);
        responder(['ok' => true]);

    default:
        // Devuelve un error si se solicita una acción no contemplada.
        responder(['error' => 'Acción no válida.'], 404);
}