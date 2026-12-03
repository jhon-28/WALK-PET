<?php

// ================================================================
// CONFIGURACIÓN DE LA CONEXIÓN A LA BASE DE DATOS
// ================================================================
// Define las constantes con los datos de acceso a MySQL.
// En XAMPP, el usuario predeterminado suele ser "root" sin contraseña.
const DB_HOST = '127.0.0.1';
const DB_NAME = 'walkpet';
const DB_USER = 'root';
const DB_PASS = '';

// ================================================================
// INICIO DE LA SESIÓN Y CONFIGURACIÓN DE LA RESPUESTA
// ================================================================
// Recupera o crea una sesión para conservar el identificador del usuario.
session_start();
// Indica al navegador o cliente que todas las respuestas están en JSON UTF-8.
header('Content-Type: application/json; charset=utf-8');

// ================================================================
// UTILIDADES GENERALES
// ================================================================

// Crea y devuelve una única conexión PDO reutilizable durante la petición.
function db(): PDO {
    // static conserva la conexión entre las llamadas a esta función.
    static $pdo = null;

    if (!$pdo) {
        try {
            // Construye la cadena de conexión con el servidor, la base y UTF-8.
            $pdo = new PDO('mysql:host=' . DB_HOST . ';dbname=' . DB_NAME . ';charset=utf8mb4', DB_USER, DB_PASS, [
                // Convierte los errores SQL en excepciones de PHP.
                PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION,
                // Hace que las consultas devuelvan arreglos asociativos por nombre.
                PDO::ATTR_DEFAULT_FETCH_MODE => PDO::FETCH_ASSOC,
            ]);
        } catch (PDOException $e) {
            // Si MySQL no está disponible, finaliza la petición con HTTP 500.
            responder(['error' => 'No se pudo conectar a la base de datos.'], 500);
        }
    }

    return $pdo;
}

// Convierte un arreglo PHP en JSON, establece el estado HTTP y termina.
function responder(array $datos, int $codigo = 200): never {
    http_response_code($codigo);
    echo json_encode($datos, JSON_UNESCAPED_UNICODE);
    exit;
}

// Lee el cuerpo JSON enviado por el cliente y lo convierte en un arreglo.
function entrada(): array {
    $cuerpo = file_get_contents('php://input');
    return json_decode($cuerpo, true) ?: [];
}

// Impide ejecutar una acción cuando no llegó mediante una petición POST.
function soloPost(): void {
    if ($_SERVER['REQUEST_METHOD'] !== 'POST') {
        responder(['error' => 'Método no permitido.'], 405);
    }
}

// Obtiene los datos públicos del usuario identificado por la sesión activa.
function usuarioActual(): array {
    // Si no existe el identificador en la sesión, el usuario no inició sesión.
    if (empty($_SESSION['uid'])) {
        responder(['error' => 'Inicia sesión.'], 401);
    }

    // Busca al usuario en la tabla usuarios por el ID almacenado en sesión.
    $st = db()->prepare('SELECT id, nombre, telefono, correo, rol FROM usuarios WHERE id = ?');
    $st->execute([$_SESSION['uid']]);
    $u = $st->fetch();

    // Si el usuario fue eliminado, destruye la sesión y rechaza la petición.
    if (!$u) {
        session_destroy();
        responder(['error' => 'Sesión inválida.'], 401);
    }

    return $u;
}

// ================================================================
// ACCIONES DE LA API
// ================================================================

// Registra una cuenta de dueño o paseador y sus datos relacionados.
function registro(): void {
    soloPost();
    $d = entrada();

    // Extrae y normaliza los datos comunes del formulario.
    $nombre = trim($d['nombre'] ?? '');
    $tel = trim($d['telefono'] ?? '');
    $correo = strtolower(trim($d['correo'] ?? ''));
    $pass = $d['password'] ?? '';
    $rol = $d['rol'] ?? '';

    // Valida que haya nombre y teléfono, y que el correo tenga formato válido.
    if ($nombre === '' || $tel === '' || !filter_var($correo, FILTER_VALIDATE_EMAIL)) {
        responder(['error' => 'Revisa nombre, teléfono y correo.'], 422);
    }

    // Exige una contraseña con al menos ocho caracteres.
    if (strlen($pass) < 8) {
        responder(['error' => 'La contraseña debe tener mínimo 8 caracteres.'], 422);
    }

    // Solo permite los roles utilizados por la aplicación.
    if (!in_array($rol, ['dueno', 'paseador'], true)) {
        responder(['error' => 'Rol inválido.'], 422);
    }

    $pdo = db();

    // Comprueba que el correo no pertenezca ya a otra cuenta.
    $st = $pdo->prepare('SELECT 1 FROM usuarios WHERE correo = ?');
    $st->execute([$correo]);
    if ($st->fetch()) {
        responder(['error' => 'Ya existe una cuenta con ese correo. Inicia sesión.'], 409);
    }

    try {
        // Una transacción evita guardar solo una parte del registro si falla otra inserción.
        $pdo->beginTransaction();

        // Inserta la cuenta y cifra la contraseña con el algoritmo seguro de PHP.
        $pdo->prepare('INSERT INTO usuarios (nombre, telefono, correo, password_hash, rol) VALUES (?,?,?,?,?)')
            ->execute([$nombre, $tel, $correo, password_hash($pass, PASSWORD_DEFAULT), $rol]);

        // Recupera el ID generado para vincular mascota o datos profesionales.
        $id = (int)$pdo->lastInsertId();

        if ($rol === 'dueno') {
            // Para dueños, valida e inserta los datos de su mascota.
            $m = $d['mascota'] ?? [];
            if (trim($m['nombre'] ?? '') === '' || trim($m['tipo'] ?? '') === '') {
                throw new InvalidArgumentException('Faltan datos de la mascota.');
            }

            $pdo->prepare('INSERT INTO mascotas (usuario_id, nombre, tipo, edad, tamano, notas) VALUES (?,?,?,?,?,?)')
                ->execute([
                    $id,
                    trim($m['nombre']),
                    trim($m['tipo']),
                    (int)($m['edad'] ?? 0),
                    $m['tamano'] ?? 'Mediano',
                    trim($m['notas'] ?? ''),
                ]);
        } else {
            // Para paseadores, guarda experiencia, tarifa y descripción profesional.
            $pdo->prepare('INSERT INTO paseadores (usuario_id, experiencia, tarifa, descripcion) VALUES (?,?,?,?)')
                ->execute([
                    $id,
                    $d['experiencia'] ?? 'Sin experiencia',
                    max(0, (int)($d['tarifa'] ?? 0)),
                    trim($d['descripcion'] ?? ''),
                ]);
        }

        // Confirma todas las inserciones realizadas dentro de la transacción.
        $pdo->commit();
    } catch (InvalidArgumentException $e) {
        // Revierte cambios y responde que faltan datos válidos de la mascota.
        $pdo->rollBack();
        responder(['error' => $e->getMessage()], 422);
    } catch (PDOException $e) {
        // Revierte cambios y responde ante un error de inserción en MySQL.
        $pdo->rollBack();
        responder(['error' => 'No se pudo crear la cuenta. Revisa los datos.'], 400);
    }

    // Indica que la cuenta fue creada correctamente con el estado HTTP 201.
    responder(['ok' => true], 201);
}

// Inicia sesión verificando el correo y la contraseña del usuario.
function login(): void {
    soloPost();
    $d = entrada();

    // Busca el ID y el hash cifrado asociados al correo indicado.
    $st = db()->prepare('SELECT id, password_hash FROM usuarios WHERE correo = ?');
    $st->execute([strtolower(trim($d['correo'] ?? ''))]);
    $u = $st->fetch();

    // Rechaza el acceso si el correo no existe o la contraseña no coincide.
    if (!$u || !password_verify($d['password'] ?? '', $u['password_hash'])) {
        responder(['error' => 'Correo o contraseña incorrectos.'], 401);
    }

    // Cambia el ID de sesión por seguridad y guarda el ID del usuario autenticado.
    session_regenerate_id(true);
    $_SESSION['uid'] = (int)$u['id'];

    // Devuelve los datos públicos del usuario recién autenticado.
    responder(['usuario' => usuarioActual()]);
}

// Comprueba la sesión y devuelve el usuario autenticado.
function sesion(): void {
    responder(['usuario' => usuarioActual()]);
}

// Cierra la sesión eliminando sus datos y su estado almacenado.
function logout(): void {
    $_SESSION = [];
    session_destroy();
    responder(['ok' => true]);
}

// Devuelve la lista adecuada según el rol del usuario autenticado.
function lista(): void {
    $yo = usuarioActual();

    if ($yo['rol'] === 'dueno') {
        // Los dueños ven todos los paseadores y si ya les enviaron una solicitud.
        $sql = 'SELECT u.id, u.nombre, p.experiencia, p.tarifa, p.descripcion,
                       EXISTS(SELECT 1 FROM solicitudes s
                              WHERE s.solicitante_id = :yo
                                AND s.destinatario_id = u.id) AS solicitado
                FROM usuarios u
                JOIN paseadores p ON p.usuario_id = u.id
                ORDER BY u.creado_en DESC';
    } else {
        // Los paseadores ven dueños, datos de sus mascotas y solicitudes recibidas/enviadas.
        $sql = 'SELECT u.id, u.nombre AS dueno, m.nombre, m.tipo, m.edad, m.tamano, m.notas,
                       EXISTS(SELECT 1 FROM solicitudes s
                              WHERE s.solicitante_id = :yo
                                AND s.destinatario_id = u.id) AS solicitado
                FROM usuarios u
                JOIN mascotas m ON m.usuario_id = u.id
                ORDER BY u.creado_en DESC';
    }

    $st = db()->prepare($sql);
    // Sustituye :yo por el ID del usuario para calcular el campo solicitado.
    $st->execute([':yo' => $yo['id']]);

    responder(['items' => $st->fetchAll()]);
}

// Crea una solicitud desde el usuario actual hacia otro usuario de rol contrario.
function solicitar(): void {
    soloPost();
    $yo = usuarioActual();
    $destino = (int)(entrada()['destinatario_id'] ?? 0);

    // Verifica que el destinatario exista y tenga el rol opuesto.
    $st = db()->prepare('SELECT rol FROM usuarios WHERE id = ?');
    $st->execute([$destino]);
    $d = $st->fetch();

    if (!$d || $d['rol'] === $yo['rol']) {
        responder(['error' => 'Destinatario inválido.'], 422);
    }

    // IGNORE evita crear una solicitud duplicada y mantiene la restricción única.
    db()->prepare('INSERT IGNORE INTO solicitudes (solicitante_id, destinatario_id) VALUES (?, ?)')
        ->execute([$yo['id'], $destino]);

    responder(['ok' => true], 201);
}

// Actualiza el nombre y el teléfono del usuario autenticado.
function perfil(): void {
    soloPost();
    $yo = usuarioActual();
    $d = entrada();

    $nombre = trim($d['nombre'] ?? '');
    $tel = trim($d['telefono'] ?? '');

    // Rechaza la actualización si alguno de los dos campos quedó vacío.
    if ($nombre === '' || $tel === '') {
        responder(['error' => 'Completa nombre y teléfono.'], 422);
    }

    // Modifica únicamente la fila cuyo ID coincide con el usuario de la sesión.
    db()->prepare('UPDATE usuarios SET nombre = ?, telefono = ? WHERE id = ?')
        ->execute([$nombre, $tel, $yo['id']]);

    // Devuelve una nueva consulta con los datos ya actualizados.
    responder(['usuario' => usuarioActual()]);
}

// ================================================================
// ENRUTADOR PRINCIPAL
// ================================================================

// Lista blanca de acciones: impide ejecutar funciones no habilitadas para la API.
$acciones = ['registro', 'login', 'sesion', 'logout', 'lista', 'solicitar', 'perfil'];

// Obtiene la acción de ?accion= en la URL; por ejemplo: ?accion=login.
$accion = $_GET['accion'] ?? '';

// Responde con HTTP 404 si la acción no está incluida en la lista blanca.
if (!in_array($accion, $acciones, true)) {
    responder(['error' => 'Acción no válida.'], 404);
}

// Ejecuta la función que tiene el mismo nombre que la acción solicitada.
$accion();