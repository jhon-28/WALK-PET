<?php
// Walk-Pet: API que guarda y consulta datos en MySQL.
// Recibe solicitudes POST con JSON; la acción se indica en la URL (api.php?accion=...).
//   Públicas:       registro | login | sesion | logout
//   Con sesión:     perfil | lista | solicitud | quiero_paseador
//   Administrador:  admin_resumen | admin_decidir

// Parámetros de conexión a la base de datos.
const DB_HOST = '127.0.0.1';
const DB_NAME = 'walkpet';
const DB_USER = 'root';
const DB_PASS = '';

const EXPERIENCIAS = ['Sin experiencia', 'Menos de 1 año', '1 a 3 años', 'Más de 3 años'];
const TAMANOS = ['Pequeño', 'Mediano', 'Grande'];

// La sesión de PHP recuerda quién inició sesión (la cookie no es accesible desde JavaScript).
session_start(['cookie_httponly' => true, 'cookie_samesite' => 'Lax']);

// Indica que las respuestas de la API se devolverán como JSON en UTF-8.
header('Content-Type: application/json; charset=utf-8');

// Envía una respuesta JSON con su código HTTP y detiene la ejecución.
function responder(array $datos, int $codigo = 200): never
{
    http_response_code($codigo);
    echo json_encode($datos, JSON_UNESCAPED_UNICODE);
    exit;
}

// Solo se aceptan solicitudes POST. El cuerpo de la solicitud se interpreta como JSON.
if ($_SERVER['REQUEST_METHOD'] !== 'POST')
    responder(['error' => 'Método no permitido.'], 405);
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

/* ---------- Funciones auxiliares ---------- */

// Ejecuta una consulta preparada y devuelve todas las filas.
function filas(PDO $pdo, string $sql, array $params = []): array
{
    $st = $pdo->prepare($sql);
    $st->execute($params);
    return $st->fetchAll();
}

// Devuelve la primera fila de una consulta, o null si no hay resultados.
function fila(PDO $pdo, string $sql, array $params = []): ?array
{
    return filas($pdo, $sql, $params)[0] ?? null;
}

// Usuario que tiene la sesión iniciada (se lee de la base de datos en cada solicitud).
function usuarioActual(PDO $pdo): ?array
{
    if (empty($_SESSION['uid']))
        return null;
    return fila($pdo, 'SELECT id, nombre, telefono, correo, rol FROM usuarios WHERE id = ?', [$_SESSION['uid']]);
}

// Exige una sesión iniciada con uno de los roles indicados; si no, responde con error.
function requerir(PDO $pdo, array $roles): array
{
    $u = usuarioActual($pdo);
    if (!$u)
        responder(['error' => 'Debes iniciar sesión.'], 401);
    if (!in_array($u['rol'], $roles, true))
        responder(['error' => 'No tienes permiso para esta acción.'], 403);
    return $u;
}

// Completa los datos del usuario con lo propio de su rol (mascota, datos de paseador, solicitud).
function perfilCompleto(PDO $pdo, array $u): array
{
    if ($u['rol'] === 'dueno') {
        $u['mascota'] = fila($pdo, 'SELECT nombre, tipo, edad, tamano, notas FROM mascotas WHERE usuario_id = ? LIMIT 1', [$u['id']]);
        $u['solicitud_paseador'] = fila($pdo, 'SELECT estado, experiencia, tarifa, descripcion FROM solicitudes_paseador WHERE usuario_id = ?', [$u['id']]);
    } elseif ($u['rol'] === 'paseador') {
        $u['paseador'] = fila($pdo, 'SELECT experiencia, tarifa, descripcion FROM paseadores WHERE usuario_id = ?', [$u['id']]);
    }
    return $u;
}

// Valida los datos de la mascota y los devuelve ya limpios; responde con error si faltan datos.
function datosMascota(array $m): array
{
    $edad = filter_var($m['edad'] ?? null, FILTER_VALIDATE_INT, ['options' => ['min_range' => 0, 'max_range' => 30]]);
    if (trim($m['nombre'] ?? '') === '' || trim($m['tipo'] ?? '') === '' || $edad === false)
        responder(['error' => 'Completa los datos de la mascota (nombre, especie/raza y edad entre 0 y 30).'], 422);
    $tamano = in_array($m['tamano'] ?? '', TAMANOS, true) ? $m['tamano'] : 'Mediano';
    return [trim($m['nombre']), trim($m['tipo']), $edad, $tamano, trim($m['notas'] ?? '')];
}

// Valida experiencia y tarifa de un paseador y los devuelve ya limpios.
function datosPaseador(array $p): array
{
    $tarifa = filter_var($p['tarifa'] ?? null, FILTER_VALIDATE_INT, ['options' => ['min_range' => 1]]);
    if (!in_array($p['experiencia'] ?? '', EXPERIENCIAS, true) || $tarifa === false)
        responder(['error' => 'Indica tu experiencia y una tarifa por paseo mayor a 0.'], 422);
    return [$p['experiencia'], $tarifa, trim($p['descripcion'] ?? '')];
}

/* ---------- Acciones ---------- */

try {
    switch ($_GET['accion'] ?? '') {

        // Registro: solo existe la cuenta de dueño de mascota.
        case 'registro':
            $correo = strtolower(trim($d['correo'] ?? ''));
            $password = (string) ($d['password'] ?? '');
            if (trim($d['nombre'] ?? '') === '' || trim($d['telefono'] ?? '') === '' || !filter_var($correo, FILTER_VALIDATE_EMAIL))
                responder(['error' => 'Datos de registro incompletos.'], 422);
            if (strlen($password) < 8)
                responder(['error' => 'La contraseña debe tener mínimo 8 caracteres.'], 422);
            $mascota = datosMascota($d['mascota'] ?? []);
            // Impide crear otra cuenta con un correo que ya está registrado.
            if (fila($pdo, 'SELECT id FROM usuarios WHERE correo = ?', [$correo]))
                responder(['error' => 'Ya existe una cuenta con ese correo.'], 409);

            // Guarda el usuario y su mascota en una sola transacción.
            try {
                $pdo->beginTransaction();
                $pdo->prepare('INSERT INTO usuarios (nombre, telefono, correo, password_hash, rol) VALUES (?,?,?,?,?)')
                    ->execute([trim($d['nombre']), trim($d['telefono']), $correo, password_hash($password, PASSWORD_DEFAULT), 'dueno']);
                $id = (int) $pdo->lastInsertId();
                $pdo->prepare('INSERT INTO mascotas (usuario_id, nombre, tipo, edad, tamano, notas) VALUES (?,?,?,?,?,?)')
                    ->execute([$id, ...$mascota]);
                $pdo->commit();
            } catch (PDOException $e) {
                $pdo->rollBack();
                responder(['error' => 'No se pudo guardar el registro. Revisa los datos.'], 400);
            }
            responder(['ok' => true], 201);

        // Inicio de sesión: comprueba la contraseña y guarda el usuario en la sesión.
        case 'login':
            $row = fila($pdo, 'SELECT id, password_hash FROM usuarios WHERE correo = ?', [strtolower(trim($d['correo'] ?? ''))]);
            if (!$row || !password_verify((string) ($d['password'] ?? ''), $row['password_hash']))
                responder(['error' => 'Correo o contraseña incorrectos.'], 401);
            session_regenerate_id(true);
            $_SESSION['uid'] = (int) $row['id'];
            responder(['ok' => true, 'usuario' => perfilCompleto($pdo, usuarioActual($pdo))]);

        // Indica si hay una sesión activa (para no perderla al recargar la página).
        case 'sesion':
            $u = usuarioActual($pdo);
            responder(['usuario' => $u ? perfilCompleto($pdo, $u) : null]);

        case 'logout':
            $_SESSION = [];
            session_destroy();
            responder(['ok' => true]);

        // Actualiza todos los datos del registro: cuenta, contraseña (opcional) y datos del rol.
        case 'perfil':
            $u = requerir($pdo, ['dueno', 'paseador', 'admin']);
            $correo = strtolower(trim($d['correo'] ?? ''));
            $password = (string) ($d['password'] ?? '');
            if (trim($d['nombre'] ?? '') === '' || trim($d['telefono'] ?? '') === '' || !filter_var($correo, FILTER_VALIDATE_EMAIL))
                responder(['error' => 'Nombre, teléfono y un correo válido son obligatorios.'], 422);
            if ($password !== '' && strlen($password) < 8)
                responder(['error' => 'La nueva contraseña debe tener mínimo 8 caracteres.'], 422);
            if (fila($pdo, 'SELECT id FROM usuarios WHERE correo = ? AND id <> ?', [$correo, $u['id']]))
                responder(['error' => 'Ese correo ya pertenece a otra cuenta.'], 409);
            // Valida antes de escribir para no dejar cambios a medias.
            $mascota = $u['rol'] === 'dueno' ? datosMascota($d['mascota'] ?? []) : null;
            $paseador = $u['rol'] === 'paseador' ? datosPaseador($d) : null;

            try {
                $pdo->beginTransaction();
                $pdo->prepare('UPDATE usuarios SET nombre = ?, telefono = ?, correo = ? WHERE id = ?')
                    ->execute([trim($d['nombre']), trim($d['telefono']), $correo, $u['id']]);
                if ($password !== '')
                    $pdo->prepare('UPDATE usuarios SET password_hash = ? WHERE id = ?')->execute([password_hash($password, PASSWORD_DEFAULT), $u['id']]);
                if ($mascota)
                    $pdo->prepare('UPDATE mascotas SET nombre = ?, tipo = ?, edad = ?, tamano = ?, notas = ? WHERE usuario_id = ?')
                        ->execute([...$mascota, $u['id']]);
                if ($paseador)
                    $pdo->prepare('UPDATE paseadores SET experiencia = ?, tarifa = ?, descripcion = ? WHERE usuario_id = ?')
                        ->execute([...$paseador, $u['id']]);
                $pdo->commit();
            } catch (PDOException $e) {
                $pdo->rollBack();
                error_log('DBERR: ' . $e->getMessage());
                responder(['error' => 'No se pudieron guardar los cambios.'], 400);
            }
            responder(['ok' => true, 'usuario' => perfilCompleto($pdo, usuarioActual($pdo))]);

        // El dueño pide ser paseador; queda pendiente hasta que un administrador lo revise.
        case 'quiero_paseador':
            $u = requerir($pdo, ['dueno']);
            [$exp, $tarifa, $desc] = datosPaseador($d);
            // REPLACE permite volver a solicitar después de un rechazo (la fila vuelve a "pendiente").
            $pdo->prepare('REPLACE INTO solicitudes_paseador (usuario_id, experiencia, tarifa, descripcion) VALUES (?,?,?,?)')
                ->execute([$u['id'], $exp, $tarifa, $desc]);
            responder(['ok' => true], 201);

        // Lista principal: el dueño ve paseadores disponibles; el paseador ve mascotas.
        case 'lista':
            $u = requerir($pdo, ['dueno', 'paseador']);
            if ($u['rol'] === 'dueno') {
                $items = filas(
                    $pdo,
                    'SELECT u.id, u.nombre, p.experiencia, p.tarifa, p.descripcion,
                            EXISTS(SELECT 1 FROM solicitudes s WHERE s.solicitante_id = ? AND s.destinatario_id = u.id) AS hecho
                     FROM usuarios u JOIN paseadores p ON p.usuario_id = u.id
                     WHERE u.rol = \'paseador\' ORDER BY u.nombre',
                    [$u['id']]
                );
            } else {
                $items = filas(
                    $pdo,
                    'SELECT u.id, u.nombre AS dueno, m.nombre, m.tipo, m.edad, m.tamano, m.notas,
                            EXISTS(SELECT 1 FROM solicitudes s WHERE s.solicitante_id = ? AND s.destinatario_id = u.id) AS hecho
                     FROM mascotas m JOIN usuarios u ON u.id = m.usuario_id
                     WHERE u.rol = \'dueno\' ORDER BY m.nombre',
                    [$u['id']]
                );
            }
            responder(['items' => $items]);

        // Envía la solicitud (dueño -> paseador) o la aceptación (paseador -> mascota).
        case 'solicitud':
            $u = requerir($pdo, ['dueno', 'paseador']);
            $destino = fila($pdo, 'SELECT id FROM usuarios WHERE id = ? AND rol = ?', [(int) ($d['a'] ?? 0), $u['rol'] === 'dueno' ? 'paseador' : 'dueno']);
            if (!$destino)
                responder(['error' => 'Usuario no encontrado.'], 404);
            // INSERT IGNORE omite duplicados si ya existe.
            $pdo->prepare('INSERT IGNORE INTO solicitudes (solicitante_id, destinatario_id) VALUES (?, ?)')->execute([$u['id'], $destino['id']]);
            responder(['ok' => true], 201);

        // Panel del administrador: dueños, mascotas, aspirantes a paseador y paseadores activos.
        case 'admin_resumen':
            requerir($pdo, ['admin']);
            responder([
                'duenos' => filas($pdo, 'SELECT id, nombre, telefono, correo, creado_en FROM usuarios WHERE rol = \'dueno\' ORDER BY nombre'),
                'mascotas' => filas(
                    $pdo,
                    'SELECT m.nombre, m.tipo, m.edad, m.tamano, m.notas, u.nombre AS dueno
                     FROM mascotas m JOIN usuarios u ON u.id = m.usuario_id ORDER BY m.nombre'
                ),
                'aspirantes' => filas(
                    $pdo,
                    'SELECT u.id, u.nombre, u.telefono, u.correo, s.experiencia, s.tarifa, s.descripcion, s.creado_en
                     FROM solicitudes_paseador s JOIN usuarios u ON u.id = s.usuario_id
                     WHERE s.estado = \'pendiente\' ORDER BY s.creado_en'
                ),
                'paseadores' => filas(
                    $pdo,
                    'SELECT u.id, u.nombre, u.telefono, u.correo, p.experiencia, p.tarifa, u.creado_en
                     FROM usuarios u JOIN paseadores p ON p.usuario_id = u.id WHERE u.rol = \'paseador\' ORDER BY u.nombre'
                ),
            ]);

        // El administrador aprueba (crea la cuenta de paseador con los datos del aspirante) o rechaza.
        case 'admin_decidir':
            requerir($pdo, ['admin']);
            $id = (int) ($d['usuario_id'] ?? 0);
            $dec = $d['decision'] ?? '';
            if (!in_array($dec, ['aprobar', 'rechazar'], true))
                responder(['error' => 'Decisión no válida.'], 422);

            try {
                $pdo->beginTransaction();
                $s = fila($pdo, 'SELECT experiencia, tarifa, descripcion FROM solicitudes_paseador WHERE usuario_id = ? AND estado = \'pendiente\' FOR UPDATE', [$id]);
                if (!$s) {
                    $pdo->rollBack();
                    responder(['error' => 'Esa solicitud ya no está pendiente.'], 404);
                }

                if ($dec === 'rechazar') {
                    $pdo->prepare('UPDATE solicitudes_paseador SET estado = \'rechazada\' WHERE usuario_id = ?')->execute([$id]);
                } else {
                    // La cuenta pasa a ser de paseador con los mismos datos de acceso y los de la solicitud.
                    $pdo->prepare('INSERT INTO paseadores (usuario_id, experiencia, tarifa, descripcion) VALUES (?,?,?,?)')
                        ->execute([$id, $s['experiencia'], $s['tarifa'], $s['descripcion']]);
                    $pdo->prepare('UPDATE usuarios SET rol = \'paseador\' WHERE id = ? AND rol = \'dueno\'')->execute([$id]);
                    $pdo->prepare('DELETE FROM solicitudes_paseador WHERE usuario_id = ?')->execute([$id]);
                    // Limpia solicitudes de paseo de su etapa anterior como dueño.
                    $pdo->prepare('DELETE FROM solicitudes WHERE solicitante_id = ? OR destinatario_id = ?')->execute([$id, $id]);
                }
                $pdo->commit();
            } catch (PDOException $e) {
                if ($pdo->inTransaction())
                    $pdo->rollBack();
                responder(['error' => 'No se pudo guardar la decisión.'], 400);
            }
            responder(['ok' => true]);

        default:
            // Devuelve un error si se solicita una acción no contemplada.
            responder(['error' => 'Acción no válida.'], 404);
    }
} catch (PDOException $e) {
    // Cualquier fallo inesperado de la base de datos se informa sin revelar detalles internos.
    error_log('DBERR: ' . $e->getMessage());
    responder(['error' => 'Error en la base de datos.'], 500);
}