<?php
declare(strict_types=1);

require_once __DIR__ . '/conexion.php';
require_once __DIR__ . '/sesion.php';

iniciarSesionTbd();

function escapar(string|int $valor): string
{
    return htmlspecialchars((string) $valor, ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8');
}

function volverAPrestamos(string $mensaje, bool $correcto, array $datos = []): never
{
    $_SESSION['aviso_prestamos'] = [
        'mensaje' => $mensaje,
        'correcto' => $correcto,
        'datos' => $datos,
    ];
    header('Location: prestamos.php', true, 303);
    exit;
}

function fechaLocalParaMariaDb(mixed $valor): ?string
{
    if (!is_string($valor) || !preg_match('/^[1-9][0-9]{3}-[0-9]{2}-[0-9]{2}T[0-9]{2}:[0-9]{2}$/D', $valor)) {
        return null;
    }

    // El formulario captura la hora local tal como se guardará en DATETIME.
    $fecha = DateTimeImmutable::createFromFormat('!Y-m-d\TH:i', $valor, new DateTimeZone('UTC'));
    if ($fecha === false || $fecha->format('Y-m-d\TH:i') !== $valor) {
        return null;
    }

    return $fecha->format('Y-m-d H:i:s');
}

$aviso = $_SESSION['aviso_prestamos'] ?? null;
unset($_SESSION['aviso_prestamos']);

$datos = [
    'id_equipo' => '',
    'id_solicitante' => '',
    'fecha_prestamo' => '',
    'fecha_prevista' => '',
];
$equipos = [];
$solicitantes = [];
$prestamosActivos = [];
$errorServidor = null;

try {
    $pdo = conectarBaseDeDatos();
    $usuarioActual = requerirUsuarioTbd($pdo);
    $esAdministrador = $usuarioActual['perfil'] === 'administrador';

    if ($_SERVER['REQUEST_METHOD'] === 'POST') {
        if (!$esAdministrador) {
            http_response_code(403);
            exit('No tienes permiso para realizar esta operación.');
        }

        $csrf = $_POST['csrf'] ?? '';
        if (!is_string($csrf) || !hash_equals($_SESSION['csrf'], $csrf)) {
            http_response_code(403);
            exit('La sesión del formulario expiró. Recarga la página e inténtalo de nuevo.');
        }

        $opcionesId = ['options' => ['min_range' => 1, 'max_range' => 4294967295]];
        $idEquipo = filter_var($_POST['id_equipo'] ?? '', FILTER_VALIDATE_INT, $opcionesId);
        $idSolicitante = filter_var($_POST['id_solicitante'] ?? '', FILTER_VALIDATE_INT, $opcionesId);
        $fechaPrestamo = fechaLocalParaMariaDb($_POST['fecha_prestamo'] ?? null);
        $fechaPrevista = fechaLocalParaMariaDb($_POST['fecha_prevista'] ?? null);
        $datos = [
            'id_equipo' => $idEquipo === false ? '' : (string) $idEquipo,
            'id_solicitante' => $idSolicitante === false ? '' : (string) $idSolicitante,
            'fecha_prestamo' => $fechaPrestamo === null ? '' : $_POST['fecha_prestamo'],
            'fecha_prevista' => $fechaPrevista === null ? '' : $_POST['fecha_prevista'],
        ];

        if ($idEquipo === false || $idSolicitante === false) {
            volverAPrestamos('Selecciona el equipo y el solicitante.', false, $datos);
        }
        if ($fechaPrestamo === null || $fechaPrevista === null) {
            volverAPrestamos('Captura fechas y horas válidas de entrega y devolución.', false, $datos);
        }
        if ($fechaPrevista < $fechaPrestamo) {
            volverAPrestamos('La devolución prevista debe ser igual o posterior a la entrega.', false, $datos);
        }

        try {
            // El procedimiento comprueba la disponibilidad y registra el préstamo en una transacción.
            $registrar = $pdo->prepare(
                'CALL registrar_prestamo(:id_equipo, :id_solicitante, :id_usuario_entrega, :fecha_prestamo, :fecha_prevista)'
            );
            $registrar->execute([
                'id_equipo' => $idEquipo,
                'id_solicitante' => $idSolicitante,
                'id_usuario_entrega' => $usuarioActual['id_usuario'],
                'fecha_prestamo' => $fechaPrestamo,
                'fecha_prevista' => $fechaPrevista,
            ]);
            $registrar->closeCursor();
        } catch (PDOException $error) {
            $mensaje = match ((int) ($error->errorInfo[1] ?? 0)) {
                30001 => 'El equipo ya no está disponible. Selecciona otro.',
                30002 => 'La devolución prevista debe ser igual o posterior a la entrega.',
                30003 => 'Tu cuenta no tiene permiso para registrar préstamos.',
                1452 => 'El equipo o el solicitante seleccionado ya no está disponible.',
                default => 'No se pudo registrar el préstamo. Inténtalo de nuevo.',
            };
            volverAPrestamos($mensaje, false, $datos);
        }
        volverAPrestamos('Préstamo registrado.', true);
    }

    if ($esAdministrador) {
        $equipos = $pdo->query(
            "SELECT e.id_equipo, e.numero_inventario, e.descripcion
             FROM equipos AS e
             WHERE e.activo = 1 AND e.estado = 'disponible'
               AND NOT EXISTS (
                   SELECT 1 FROM prestamos AS p
                   WHERE p.id_equipo = e.id_equipo AND p.fecha_devolucion IS NULL
               )
             ORDER BY e.numero_inventario"
        )->fetchAll();
        $solicitantes = $pdo->query(
            'SELECT id_solicitante, numero_institucional, nombre
             FROM solicitantes
             ORDER BY nombre, numero_institucional'
        )->fetchAll();
    }
    $prestamosActivos = $pdo->query(
        'SELECT p.id_prestamo, e.numero_inventario, e.descripcion, s.nombre AS solicitante,
                u.nombre AS encargado, p.fecha_prestamo, p.fecha_prevista
         FROM prestamos AS p
         INNER JOIN equipos AS e ON e.id_equipo = p.id_equipo
         INNER JOIN solicitantes AS s ON s.id_solicitante = p.id_solicitante
         INNER JOIN usuarios AS u ON u.id_usuario = p.id_usuario_entrega
         WHERE p.fecha_devolucion IS NULL
         ORDER BY p.fecha_prevista, p.id_prestamo'
    )->fetchAll();
} catch (RuntimeException $error) {
    http_response_code(503);
    $errorServidor = 'No se pudo consultar MariaDB. Revisa la configuración y vuelve a intentarlo.';
}

if (!empty($aviso['datos'])) {
    $datos = $aviso['datos'];
}
?>
<!DOCTYPE html>
<html lang="es">
<head>
    <meta charset="UTF-8">
    <meta name="viewport" content="width=device-width, initial-scale=1.0">
    <title>Préstamos | Préstamos de equipo</title>
    <link rel="stylesheet" href="estilos.css">
</head>
<body>
    <header>
        <h1>Préstamos</h1>
        <nav aria-label="Navegación del módulo">
            <ul>
                <li><a href="index.php">Volver a inicio</a></li>
                <li><a href="index.php?historial=1#consulta-historial">Ver historial de préstamos y devoluciones</a></li>
            </ul>
        </nav>
    </header>
    <main>
        <?php if ($errorServidor !== null): ?>
            <section aria-labelledby="titulo-error">
                <h2 id="titulo-error">Conexión a MariaDB</h2>
                <p role="alert"><?= escapar($errorServidor) ?></p>
            </section>
        <?php else: ?>
            <?php if ($esAdministrador): ?>
                <section aria-labelledby="titulo-registro-prestamo">
                    <h2 id="titulo-registro-prestamo">Registrar préstamo</h2>
                    <?php if ($aviso !== null): ?>
                        <p role="<?= $aviso['correcto'] ? 'status' : 'alert' ?>"><?= escapar($aviso['mensaje']) ?></p>
                    <?php endif; ?>
                    <?php if ($equipos === []): ?>
                        <p>No hay equipos disponibles para prestar.</p>
                    <?php endif; ?>
                    <?php if ($solicitantes === []): ?>
                        <p>Registra un solicitante para poder guardar el préstamo.</p>
                    <?php endif; ?>
                    <form class="formulario" method="post" action="prestamos.php">
                        <input type="hidden" name="csrf" value="<?= escapar($_SESSION['csrf']) ?>">
                        <div class="campo">
                            <label for="equipo-prestamo">Equipo disponible</label>
                            <select id="equipo-prestamo" name="id_equipo" required>
                                <option value="">Selecciona un equipo</option>
                                <?php foreach ($equipos as $equipo): ?>
                                    <option value="<?= escapar($equipo['id_equipo']) ?>"
                                        <?= (string) $equipo['id_equipo'] === $datos['id_equipo'] ? 'selected' : '' ?>>
                                        <?= escapar($equipo['numero_inventario']) ?> · <?= escapar($equipo['descripcion']) ?>
                                    </option>
                                <?php endforeach; ?>
                            </select>
                        </div>
                        <div class="campo">
                            <label for="solicitante-prestamo">Solicitante</label>
                            <select id="solicitante-prestamo" name="id_solicitante" required>
                                <option value="">Selecciona un solicitante</option>
                                <?php foreach ($solicitantes as $solicitante): ?>
                                    <option value="<?= escapar($solicitante['id_solicitante']) ?>"
                                        <?= (string) $solicitante['id_solicitante'] === $datos['id_solicitante'] ? 'selected' : '' ?>>
                                        <?= escapar($solicitante['nombre']) ?> · <?= escapar($solicitante['numero_institucional']) ?>
                                    </option>
                                <?php endforeach; ?>
                            </select>
                        </div>
                        <div class="campo">
                            <label for="fecha-prestamo">Fecha y hora de entrega</label>
                            <input type="datetime-local" id="fecha-prestamo" name="fecha_prestamo"
                                value="<?= escapar($datos['fecha_prestamo']) ?>" required>
                        </div>
                        <div class="campo">
                            <label for="fecha-prevista">Fecha y hora previstas de devolución</label>
                            <input type="datetime-local" id="fecha-prevista" name="fecha_prevista"
                                value="<?= escapar($datos['fecha_prevista']) ?>" required>
                        </div>
                        <div class="acciones-formulario">
                            <button type="submit" <?= $equipos === [] || $solicitantes === [] ? 'disabled' : '' ?>>Guardar préstamo</button>
                        </div>
                    </form>
                </section>
            <?php endif; ?>

            <section aria-labelledby="titulo-prestamos-activos">
                <h2 id="titulo-prestamos-activos">Préstamos activos</h2>
                <?php if (!$esAdministrador): ?>
                    <p>Tu perfil permite consultar estos registros.</p>
                <?php endif; ?>
                <?php if ($prestamosActivos === []): ?>
                    <p>No hay préstamos activos.</p>
                <?php else: ?>
                    <div class="consulta tabla-contenedor" tabindex="0" role="region" aria-labelledby="titulo-prestamos-activos">
                        <table>
                            <thead>
                                <tr>
                                    <th scope="col">Préstamo</th>
                                    <th scope="col">Equipo</th>
                                    <th scope="col">Solicitante</th>
                                    <th scope="col">Entregó</th>
                                    <th scope="col">Entrega</th>
                                    <th scope="col">Devolución prevista</th>
                                </tr>
                            </thead>
                            <tbody>
                                <?php foreach ($prestamosActivos as $prestamo): ?>
                                    <tr>
                                        <td><?= escapar($prestamo['id_prestamo']) ?></td>
                                        <td><?= escapar($prestamo['numero_inventario']) ?> · <?= escapar($prestamo['descripcion']) ?></td>
                                        <td><?= escapar($prestamo['solicitante']) ?></td>
                                        <td><?= escapar($prestamo['encargado']) ?></td>
                                        <td><?= escapar($prestamo['fecha_prestamo']) ?></td>
                                        <td><?= escapar($prestamo['fecha_prevista']) ?></td>
                                    </tr>
                                <?php endforeach; ?>
                            </tbody>
                        </table>
                    </div>
                <?php endif; ?>
            </section>
        <?php endif; ?>
    </main>
</body>
</html>
