<?php
declare(strict_types=1);

require_once __DIR__ . '/conexion.php';
require_once __DIR__ . '/sesion.php';

iniciarSesionTbd();

function escapar(string|int $valor): string
{
    return htmlspecialchars((string) $valor, ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8');
}

function volverADevoluciones(string $mensaje, bool $correcto, array $datos = []): never
{
    $_SESSION['aviso_devoluciones'] = [
        'mensaje' => $mensaje,
        'correcto' => $correcto,
        'datos' => $datos,
    ];
    header('Location: devoluciones.php', true, 303);
    exit;
}

function fechaLocalParaMariaDb(mixed $valor): ?string
{
    if (!is_string($valor) || !preg_match('/^[1-9][0-9]{3}-[0-9]{2}-[0-9]{2}T[0-9]{2}:[0-9]{2}$/D', $valor)) {
        return null;
    }

    // Se valida la hora capturada sin cambiar la hora local que se guardará en DATETIME.
    $fecha = DateTimeImmutable::createFromFormat('!Y-m-d\TH:i', $valor, new DateTimeZone('UTC'));
    if ($fecha === false || $fecha->format('Y-m-d\TH:i') !== $valor) {
        return null;
    }

    return $fecha->format('Y-m-d H:i:s');
}

$aviso = $_SESSION['aviso_devoluciones'] ?? null;
unset($_SESSION['aviso_devoluciones']);

$estadosEquipo = ['disponible' => 'Disponible', 'mantenimiento' => 'Mantenimiento'];
$datos = [
    'id_prestamo' => '',
    'fecha_devolucion' => '',
    'condicion_devolucion' => '',
    'estado_equipo' => '',
];
$prestamosActivos = [];
$devoluciones = [];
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

        $idPrestamo = filter_var($_POST['id_prestamo'] ?? '', FILTER_VALIDATE_INT, [
            'options' => ['min_range' => 1, 'max_range' => 4294967295],
        ]);
        $fechaDevolucion = fechaLocalParaMariaDb($_POST['fecha_devolucion'] ?? null);
        $condicion = $_POST['condicion_devolucion'] ?? '';
        $condicion = is_string($condicion) && mb_check_encoding($condicion, 'UTF-8') ? trim($condicion) : '';
        $estado = $_POST['estado_equipo'] ?? '';
        $estado = is_string($estado) && isset($estadosEquipo[$estado]) ? $estado : '';
        $datos = [
            'id_prestamo' => $idPrestamo === false ? '' : (string) $idPrestamo,
            'fecha_devolucion' => $fechaDevolucion === null ? '' : $_POST['fecha_devolucion'],
            'condicion_devolucion' => mb_substr($condicion, 0, 200, 'UTF-8'),
            'estado_equipo' => $estado,
        ];

        if ($idPrestamo === false) {
            volverADevoluciones('Selecciona un préstamo activo.', false, $datos);
        }
        if ($fechaDevolucion === null) {
            volverADevoluciones('Captura una fecha y hora válidas de devolución.', false, $datos);
        }
        if ($condicion === '' || mb_strlen($condicion, 'UTF-8') > 200) {
            volverADevoluciones('Describe la condición física del equipo en hasta 200 caracteres.', false, $datos);
        }
        if ($estado === '') {
            volverADevoluciones('Selecciona el estado del equipo tras la devolución.', false, $datos);
        }

        try {
            // El procedimiento guarda la devolución y actualiza el equipo en una transacción.
            $registrar = $pdo->prepare(
                'CALL registrar_devolucion(:id_prestamo, :id_usuario_recibe, :fecha_devolucion, :condicion_devolucion, :estado_equipo)'
            );
            $registrar->execute([
                'id_prestamo' => $idPrestamo,
                'id_usuario_recibe' => $usuarioActual['id_usuario'],
                'fecha_devolucion' => $fechaDevolucion,
                'condicion_devolucion' => $condicion,
                'estado_equipo' => $estado,
            ]);
            $registrar->closeCursor();
        } catch (PDOException $error) {
            $mensaje = match ((int) ($error->errorInfo[1] ?? 0)) {
                30003 => 'Tu cuenta no tiene permiso para registrar devoluciones.',
                30011 => 'Ese préstamo no está activo o ya fue devuelto.',
                30012 => 'La fecha de devolución debe ser igual o posterior a la entrega.',
                30013 => 'Revisa la condición física y el estado del equipo.',
                30014 => 'El equipo no pudo actualizarse. Revisa el préstamo y el inventario.',
                default => 'No se pudo registrar la devolución. Inténtalo de nuevo.',
            };
            volverADevoluciones($mensaje, false, $datos);
        }
        volverADevoluciones('Devolución registrada.', true);
    }

    if ($esAdministrador) {
        $prestamosActivos = $pdo->query(
            'SELECT p.id_prestamo, e.numero_inventario, e.descripcion, s.nombre AS solicitante
             FROM prestamos AS p
             INNER JOIN equipos AS e ON e.id_equipo = p.id_equipo
             INNER JOIN solicitantes AS s ON s.id_solicitante = p.id_solicitante
             WHERE p.fecha_devolucion IS NULL
             ORDER BY p.fecha_prevista, p.id_prestamo'
        )->fetchAll();
    }
    $devoluciones = $pdo->query(
        'SELECT p.id_prestamo, e.numero_inventario, e.descripcion, s.nombre AS solicitante,
                u.nombre AS encargado, p.fecha_devolucion, p.condicion_devolucion
         FROM prestamos AS p
         INNER JOIN equipos AS e ON e.id_equipo = p.id_equipo
         INNER JOIN solicitantes AS s ON s.id_solicitante = p.id_solicitante
         INNER JOIN usuarios AS u ON u.id_usuario = p.id_usuario_recibe
         WHERE p.fecha_devolucion IS NOT NULL
         ORDER BY p.fecha_devolucion DESC, p.id_prestamo DESC'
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
    <title>Devoluciones | Préstamos de equipo</title>
    <link rel="stylesheet" href="estilos.css">
</head>
<body>
    <header>
        <h1>Devoluciones</h1>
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
                <section aria-labelledby="titulo-registro-devolucion">
                    <h2 id="titulo-registro-devolucion">Registrar devolución</h2>
                    <?php if ($aviso !== null): ?>
                        <p role="<?= $aviso['correcto'] ? 'status' : 'alert' ?>"><?= escapar($aviso['mensaje']) ?></p>
                    <?php endif; ?>
                    <?php if ($prestamosActivos === []): ?>
                        <p>No hay préstamos pendientes de devolución.</p>
                    <?php endif; ?>
                    <form class="formulario" method="post" action="devoluciones.php">
                        <input type="hidden" name="csrf" value="<?= escapar($_SESSION['csrf']) ?>">
                        <div class="campo">
                            <label for="prestamo-devolucion">Préstamo activo</label>
                            <select id="prestamo-devolucion" name="id_prestamo" required>
                                <option value="">Selecciona un préstamo</option>
                                <?php foreach ($prestamosActivos as $prestamo): ?>
                                    <option value="<?= escapar($prestamo['id_prestamo']) ?>"
                                        <?= (string) $prestamo['id_prestamo'] === $datos['id_prestamo'] ? 'selected' : '' ?>>
                                        #<?= escapar($prestamo['id_prestamo']) ?> · <?= escapar($prestamo['numero_inventario']) ?>
                                        · <?= escapar($prestamo['descripcion']) ?> · <?= escapar($prestamo['solicitante']) ?>
                                    </option>
                                <?php endforeach; ?>
                            </select>
                        </div>
                        <div class="campo">
                            <label for="fecha-devolucion">Fecha y hora de devolución</label>
                            <input id="fecha-devolucion" name="fecha_devolucion" type="datetime-local"
                                value="<?= escapar($datos['fecha_devolucion']) ?>" required>
                        </div>
                        <div class="campo">
                            <label for="condicion-devolucion">Condición física al regresar</label>
                            <input id="condicion-devolucion" name="condicion_devolucion" type="text" maxlength="200"
                                value="<?= escapar($datos['condicion_devolucion']) ?>" required>
                        </div>
                        <div class="campo">
                            <label for="estado-devolucion">Estado del equipo tras la devolución</label>
                            <select id="estado-devolucion" name="estado_equipo" required>
                                <option value="">Selecciona un estado</option>
                                <?php foreach ($estadosEquipo as $valor => $etiqueta): ?>
                                    <option value="<?= escapar($valor) ?>" <?= $valor === $datos['estado_equipo'] ? 'selected' : '' ?>>
                                        <?= escapar($etiqueta) ?>
                                    </option>
                                <?php endforeach; ?>
                            </select>
                        </div>
                        <div class="acciones-formulario">
                            <button type="submit" <?= $prestamosActivos === [] ? 'disabled' : '' ?>>Guardar devolución</button>
                        </div>
                    </form>
                </section>
            <?php endif; ?>

            <section aria-labelledby="titulo-devoluciones-registradas">
                <h2 id="titulo-devoluciones-registradas">Devoluciones registradas</h2>
                <?php if (!$esAdministrador): ?>
                    <p>Tu perfil permite consultar estos registros.</p>
                <?php endif; ?>
                <?php if ($devoluciones === []): ?>
                    <p>No hay devoluciones registradas.</p>
                <?php else: ?>
                    <div class="consulta tabla-contenedor" tabindex="0" role="region" aria-labelledby="titulo-devoluciones-registradas">
                        <table>
                            <thead>
                                <tr>
                                    <th scope="col">Préstamo</th>
                                    <th scope="col">Equipo</th>
                                    <th scope="col">Solicitante</th>
                                    <th scope="col">Recibió</th>
                                    <th scope="col">Fecha de devolución</th>
                                    <th scope="col">Condición al regresar</th>
                                </tr>
                            </thead>
                            <tbody>
                                <?php foreach ($devoluciones as $devolucion): ?>
                                    <tr>
                                        <td><?= escapar($devolucion['id_prestamo']) ?></td>
                                        <td><?= escapar($devolucion['numero_inventario']) ?> · <?= escapar($devolucion['descripcion']) ?></td>
                                        <td><?= escapar($devolucion['solicitante']) ?></td>
                                        <td><?= escapar($devolucion['encargado']) ?></td>
                                        <td><?= escapar($devolucion['fecha_devolucion']) ?></td>
                                        <td><?= escapar($devolucion['condicion_devolucion']) ?></td>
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
