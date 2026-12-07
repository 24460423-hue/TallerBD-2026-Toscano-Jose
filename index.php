<?php
declare(strict_types=1);

require_once __DIR__ . '/conexion.php';
require_once __DIR__ . '/sesion.php';

iniciarSesionTbd();
try {
    $pdo = conectarBaseDeDatos();
    $usuarioActual = requerirUsuarioTbd($pdo);
} catch (RuntimeException $error) {
    http_response_code(503);
    exit('No se pudo conectar con MariaDB. Intenta de nuevo.');
}
$nombreActual = htmlspecialchars($usuarioActual['nombre'], ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8');
$perfilActual = $usuarioActual['perfil'] === 'administrador' ? 'Administrador' : 'Consulta';

function escaparConsulta(string|int|null $valor): string
{
    return htmlspecialchars((string) $valor, ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8');
}

function leerFiltro(mixed $valor, int $limite): string
{
    if (!is_string($valor) || !mb_check_encoding($valor, 'UTF-8')) {
        return '';
    }
    return mb_substr(trim($valor), 0, $limite, 'UTF-8');
}

/**
 * $columnas relaciona el nombre de cada campo en la consulta con su encabezado.
 */
function mostrarTablaConsulta(string $idResumen, array $columnas, array $filas, string $sinResultados): void
{
    if ($filas === []) {
        echo '<p class="filtro-historial">' . escaparConsulta($sinResultados) . '</p>';
        return;
    }
    ?>
    <div class="tabla-contenedor" role="region" aria-labelledby="<?= escaparConsulta($idResumen) ?>" tabindex="0">
        <table aria-labelledby="<?= escaparConsulta($idResumen) ?>">
            <thead>
                <tr>
                    <?php foreach ($columnas as $encabezado): ?>
                        <th scope="col"><?= escaparConsulta($encabezado) ?></th>
                    <?php endforeach; ?>
                </tr>
            </thead>
            <tbody>
                <?php foreach ($filas as $fila): ?>
                    <tr>
                        <?php foreach ($columnas as $campo => $encabezado): ?>
                            <td><?= escaparConsulta($fila[$campo]) ?></td>
                        <?php endforeach; ?>
                    </tr>
                <?php endforeach; ?>
            </tbody>
        </table>
    </div>
    <?php
}

$filtroInventario = leerFiltro($_GET['numero_inventario'] ?? null, 50);
$filtroSolicitante = leerFiltro($_GET['nombre_solicitante'] ?? null, 150);
$mostrarHistorial = ($_GET['historial'] ?? null) === '1'
    || isset($_GET['numero_inventario']) || isset($_GET['nombre_solicitante']);
$errorConsultas = null;

try {
    $sqlInventario = "SELECT e.numero_inventario, e.descripcion, c.nombre AS categoria, e.condicion,
                             CASE WHEN e.activo = 0 THEN 'Baja' ELSE CONCAT(
                                 UPPER(LEFT(e.estado, 1)), SUBSTRING(e.estado, 2)
                             ) END AS estado
                      FROM equipos AS e
                      INNER JOIN categorias AS c ON c.id_categoria = e.id_categoria";
    $inventario = $pdo->query($sqlInventario . ' ORDER BY e.numero_inventario')->fetchAll();
    $disponibles = $pdo->query($sqlInventario . "
        WHERE e.activo = 1 AND e.estado = 'disponible'
          AND NOT EXISTS (
              SELECT 1 FROM prestamos AS activo
              WHERE activo.id_equipo = e.id_equipo AND activo.fecha_devolucion IS NULL
          )
        ORDER BY e.numero_inventario")->fetchAll();

    $sqlPrestamos = "SELECT p.id_prestamo, CONCAT(e.numero_inventario, ' · ', e.descripcion) AS equipo,
                            s.nombre AS solicitante,
                            DATE_FORMAT(p.fecha_prestamo, '%d/%m/%Y %H:%i') AS fecha_prestamo,
                            DATE_FORMAT(p.fecha_prevista, '%d/%m/%Y %H:%i') AS fecha_prevista,
                            COALESCE(DATE_FORMAT(p.fecha_devolucion, '%d/%m/%Y %H:%i'), 'Pendiente') AS fecha_devolucion,
                            COALESCE(p.condicion_devolucion, 'Sin devolución') AS condicion_devolucion
                     FROM prestamos AS p
                     INNER JOIN equipos AS e ON e.id_equipo = p.id_equipo
                     INNER JOIN solicitantes AS s ON s.id_solicitante = p.id_solicitante";
    $activos = $pdo->query($sqlPrestamos . '
        WHERE p.fecha_devolucion IS NULL
        ORDER BY p.fecha_prevista, p.id_prestamo')->fetchAll();
    $vencidos = $pdo->query($sqlPrestamos . '
        WHERE prestamo_vencido(p.fecha_prevista, p.fecha_devolucion, NOW()) = 1
        ORDER BY p.fecha_prevista, p.id_prestamo')->fetchAll();

    $filtros = [];
    $parametros = [];
    if ($filtroInventario !== '') {
        $filtros[] = 'e.numero_inventario = :numero_inventario';
        $parametros['numero_inventario'] = $filtroInventario;
    }
    if ($filtroSolicitante !== '') {
        $filtros[] = "s.nombre LIKE :nombre_solicitante ESCAPE '!'";
        $parametros['nombre_solicitante'] = '%' . strtr($filtroSolicitante, [
            '!' => '!!',
            '%' => '!%',
            '_' => '!_',
        ]) . '%';
    }
    $sqlHistorial = $sqlPrestamos;
    if ($filtros !== []) {
        $sqlHistorial .= ' WHERE ' . implode(' AND ', $filtros);
    }
    $historial = $pdo->prepare($sqlHistorial . ' ORDER BY p.fecha_prestamo DESC, p.id_prestamo DESC');
    $historial->execute($parametros);
    $filasHistorial = $historial->fetchAll();
} catch (PDOException $error) {
    http_response_code(503);
    $errorConsultas = 'No se pudieron cargar las consultas. Revisa la conexión y vuelve a intentarlo.';
}

$columnasEquipo = [
    'numero_inventario' => 'Inventario',
    'descripcion' => 'Equipo',
    'categoria' => 'Categoría',
    'condicion' => 'Condición',
];
$columnasPrestamo = [
    'id_prestamo' => 'Préstamo',
    'equipo' => 'Equipo',
    'solicitante' => 'Solicitante',
    'fecha_prestamo' => 'Entrega',
];
?>
<!DOCTYPE html>
<html lang="es">
<head>
    <meta charset="UTF-8">
    <meta name="viewport" content="width=device-width, initial-scale=1.0">
    <title>Préstamos de equipo</title>
    <link rel="stylesheet" href="estilos.css">
</head>
<body>
    <header>
        <h1>Sistema de préstamos de equipo</h1>
        <div class="sesion-actual">
            <p><?= $nombreActual ?> · <?= $perfilActual ?></p>
            <form action="logout.php" method="post" class="acciones-formulario">
                <input type="hidden" name="csrf" value="<?= htmlspecialchars($_SESSION['csrf'], ENT_QUOTES, 'UTF-8') ?>">
                <button type="submit">Cerrar sesión</button>
            </form>
        </div>
        <nav aria-label="Menú principal">
            <ul>
                <li><a href="#inicio">Inicio</a></li>
                <li><a href="#equipos">Equipos</a></li>
                <li><a href="#solicitantes">Solicitantes</a></li>
                <li><a href="#prestamos">Préstamos y devoluciones</a></li>
                <li><a href="#consultas">Consultas</a></li>
            </ul>
        </nav>
    </header>

    <main>
        <section id="inicio">
            <h2>Inicio</h2>
            <p>Consulta la disponibilidad de los equipos y registra préstamos y devoluciones.</p>
        </section>

        <section id="equipos">
            <h2>Equipos</h2>
            <p><a href="equipos.php">Registrar y consultar equipos</a></p>
        </section>

        <section id="solicitantes">
            <h2>Solicitantes</h2>
            <p><a href="solicitantes.php">Registrar y consultar solicitantes</a></p>
        </section>

        <section id="prestamos">
            <h2>Préstamos y devoluciones</h2>
            <p><a href="prestamos.php">Registrar y consultar préstamos</a></p>

            <p><a href="devoluciones.php">Registrar y consultar devoluciones</a></p>
        </section>

        <section id="consultas">
            <h2>Consultas</h2>
            <?php if ($errorConsultas !== null): ?>
                <p role="alert"><?= escaparConsulta($errorConsultas) ?></p>
            <?php else: ?>
                <details class="consulta" open>
                    <summary id="consulta-inventario">Inventario general</summary>
                    <?php mostrarTablaConsulta(
                        'consulta-inventario',
                        $columnasEquipo + ['estado' => 'Estado'],
                        $inventario,
                        'No hay equipos registrados.'
                    ); ?>
                </details>

                <details class="consulta">
                    <summary id="consulta-disponibles">Equipos disponibles</summary>
                    <?php mostrarTablaConsulta(
                        'consulta-disponibles',
                        $columnasEquipo,
                        $disponibles,
                        'No hay equipos disponibles.'
                    ); ?>
                </details>

                <details class="consulta">
                    <summary id="consulta-activos">Préstamos activos</summary>
                    <?php mostrarTablaConsulta(
                        'consulta-activos',
                        $columnasPrestamo + ['fecha_prevista' => 'Devolución prevista'],
                        $activos,
                        'No hay préstamos activos.'
                    ); ?>
                </details>

                <details class="consulta">
                    <summary id="consulta-vencidos">Préstamos vencidos</summary>
                    <?php mostrarTablaConsulta(
                        'consulta-vencidos',
                        $columnasPrestamo + ['fecha_prevista' => 'Devolución prevista'],
                        $vencidos,
                        'No hay préstamos vencidos.'
                    ); ?>
                </details>

                <details class="consulta" <?= $mostrarHistorial ? 'open' : '' ?>>
                    <summary id="consulta-historial">Historial de préstamos</summary>
                    <form class="formulario filtro-historial" method="get" action="index.php#consulta-historial"
                        aria-label="Filtros del historial">
                        <div class="campo">
                            <label for="inventario-historial">Número de inventario</label>
                            <input id="inventario-historial" name="numero_inventario" type="text" maxlength="50"
                                value="<?= escaparConsulta($filtroInventario) ?>">
                        </div>
                        <div class="campo">
                            <label for="solicitante-historial">Nombre del solicitante</label>
                            <input id="solicitante-historial" name="nombre_solicitante" type="text" maxlength="150"
                                value="<?= escaparConsulta($filtroSolicitante) ?>">
                        </div>
                        <div class="acciones-formulario">
                            <button type="submit">Buscar en el historial</button>
                        </div>
                    </form>
                    <?php mostrarTablaConsulta(
                        'consulta-historial',
                        $columnasPrestamo + [
                            'fecha_devolucion' => 'Devolución real',
                            'condicion_devolucion' => 'Condición al regresar',
                        ],
                        $filasHistorial,
                        'No se encontraron préstamos.'
                    ); ?>
                </details>
            <?php endif; ?>
        </section>
    </main>
</body>
</html>
