<?php
declare(strict_types=1);

require_once __DIR__ . '/conexion.php';
require_once __DIR__ . '/sesion.php';

iniciarSesionTbd();

function escapar(string|int $valor): string
{
    return htmlspecialchars((string) $valor, ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8');
}

function volverAEquipos(string $mensaje, bool $correcto, array $datos = [], ?int $editar = null): never
{
    $_SESSION['aviso_equipos'] = [
        'mensaje' => $mensaje,
        'correcto' => $correcto,
        'datos' => $datos,
    ];
    header('Location: equipos.php' . ($editar === null ? '' : '?editar=' . $editar), true, 303);
    exit;
}

function idPositivo(mixed $valor): int|false
{
    return filter_var($valor, FILTER_VALIDATE_INT, [
        'options' => ['min_range' => 1, 'max_range' => 4294967295],
    ]);
}

$aviso = $_SESSION['aviso_equipos'] ?? null;
unset($_SESSION['aviso_equipos']);

$campos = [
    'numero_inventario' => ['Número de inventario', 50, true],
    'descripcion' => ['Descripción', 200, true],
    'condicion' => ['Condición física', 200, true],
    'marca' => ['Marca', 60, false],
    'modelo' => ['Modelo', 80, false],
];
$datos = array_fill_keys(array_keys($campos), '') + ['id_categoria' => ''];
$categorias = [];
$equipos = [];
$equipoEdicion = null;
$estados = ['disponible' => 'Disponible', 'mantenimiento' => 'Mantenimiento'];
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
            exit('La sesión del formulario expiró. Vuelve a Equipos y recarga la página.');
        }

        $accion = $_POST['accion'] ?? (isset($_POST['id_equipo']) ? 'editar' : 'crear');
        if (!in_array($accion, ['crear', 'editar', 'baja', 'reactivar'], true)) {
            volverAEquipos('Selecciona una operación válida.', false);
        }
        $idEquipo = $accion === 'crear' ? null : idPositivo($_POST['id_equipo'] ?? null);
        if ($idEquipo === false) {
            volverAEquipos('Selecciona un equipo válido.', false);
        }

        $guardarDatos = $accion === 'crear' || $accion === 'editar';
        $estado = null;
        if ($guardarDatos) {
            $errorFormulario = null;
            foreach ($campos as $campo => [$etiqueta, $limite, $obligatorio]) {
                $valor = $_POST[$campo] ?? '';
                if (!is_string($valor) || !mb_check_encoding($valor, 'UTF-8')) {
                    $errorFormulario ??= "El campo «$etiqueta» debe contener texto válido.";
                    continue;
                }

                $valor = trim($valor);
                $datos[$campo] = mb_substr($valor, 0, $limite, 'UTF-8');
                if ($obligatorio && $valor === '') {
                    $errorFormulario ??= "El campo «$etiqueta» es obligatorio.";
                } elseif (mb_strlen($valor, 'UTF-8') > $limite) {
                    $errorFormulario ??= "El campo «$etiqueta» admite hasta $limite caracteres.";
                }
            }

            $categoria = idPositivo($_POST['id_categoria'] ?? null);
            if ($categoria === false) {
                $errorFormulario ??= 'Selecciona una categoría.';
            } else {
                $datos['id_categoria'] = (string) $categoria;
            }

            if ($accion === 'editar' && isset($_POST['estado'])) {
                $estado = $_POST['estado'];
                if (!is_string($estado) || !isset($estados[$estado])) {
                    $errorFormulario ??= 'Selecciona un estado válido.';
                } else {
                    $datos['estado'] = $estado;
                }
            }

            if ($errorFormulario !== null) {
                volverAEquipos($errorFormulario, false, $datos, $idEquipo);
            }
        }

        try {
            if ($idEquipo !== null) {
                // El préstamo y los cambios del inventario bloquean primero la misma fila.
                $pdo->beginTransaction();
                $buscar = $pdo->prepare('SELECT activo, estado FROM equipos WHERE id_equipo = ? FOR UPDATE');
                $buscar->execute([$idEquipo]);
                $actual = $buscar->fetch();
                $buscar->closeCursor();
                if ($actual === false) {
                    $pdo->rollBack();
                    volverAEquipos('Ese equipo ya no está registrado.', false);
                }
                if (($accion === 'baja' || $estado !== null) && $actual['estado'] === 'prestado') {
                    $pdo->rollBack();
                    volverAEquipos('Registra la devolución antes de cambiar el estado o dar de baja el equipo.', false, [], $idEquipo);
                }
                if ($estado !== null && (int) $actual['activo'] !== 1) {
                    $pdo->rollBack();
                    volverAEquipos('Reactiva el equipo antes de cambiar su estado.', false, [], $idEquipo);
                }
            }

            if ($guardarDatos) {
                $parametros = [
                    'numero_inventario' => $datos['numero_inventario'],
                    'descripcion' => $datos['descripcion'],
                    'marca' => $datos['marca'] === '' ? null : $datos['marca'],
                    'modelo' => $datos['modelo'] === '' ? null : $datos['modelo'],
                    'condicion' => $datos['condicion'],
                    'id_categoria' => $categoria,
                ];
                if ($accion === 'crear') {
                    $guardar = $pdo->prepare(
                        'INSERT INTO equipos (numero_inventario, descripcion, marca, modelo, condicion, id_categoria)
                         VALUES (:numero_inventario, :descripcion, :marca, :modelo, :condicion, :id_categoria)'
                    );
                } else {
                    $guardar = $pdo->prepare(
                        'UPDATE equipos SET numero_inventario = :numero_inventario, descripcion = :descripcion,
                            marca = :marca, modelo = :modelo, condicion = :condicion, id_categoria = :id_categoria,
                            estado = COALESCE(:estado, estado)
                         WHERE id_equipo = :id_equipo'
                    );
                    $parametros += ['estado' => $estado, 'id_equipo' => $idEquipo];
                }
                $guardar->execute($parametros);
            } else {
                // La baja lógica conserva la clave del equipo y todos sus préstamos.
                $actualizar = $pdo->prepare('UPDATE equipos SET activo = ? WHERE id_equipo = ?');
                $actualizar->execute([$accion === 'reactivar' ? 1 : 0, $idEquipo]);
            }
            if ($pdo->inTransaction()) {
                $pdo->commit();
            }
        } catch (PDOException $error) {
            if ($pdo->inTransaction()) {
                $pdo->rollBack();
            }
            $mensaje = match ((int) ($error->errorInfo[1] ?? 0)) {
                1062 => 'Ese número de inventario ya está registrado.',
                1452 => 'La categoría seleccionada ya no está disponible.',
                30021 => 'Registra la devolución antes de cambiar el estado o dar de baja el equipo.',
                default => 'MariaDB no pudo guardar el equipo. Intenta de nuevo.',
            };
            volverAEquipos($mensaje, false, $guardarDatos ? $datos : [], $idEquipo);
        }
        $mensaje = match ($accion) {
            'crear' => 'Equipo registrado.',
            'editar' => 'Cambios del equipo guardados.',
            'baja' => 'Equipo dado de baja. Su historial se conserva.',
            'reactivar' => 'Equipo reactivado.',
        };
        volverAEquipos($mensaje, true);
    }

    if ($esAdministrador) {
        $categorias = $pdo->query(
            'SELECT id_categoria, nombre FROM categorias ORDER BY nombre'
        )->fetchAll();
        if (isset($_GET['editar'])) {
            $idEditar = idPositivo($_GET['editar']);
            if ($idEditar === false) {
                volverAEquipos('Selecciona un equipo válido.', false);
            }
            $seleccionar = $pdo->prepare(
                'SELECT id_equipo, numero_inventario, descripcion, marca, modelo, condicion, id_categoria, estado, activo
                 FROM equipos WHERE id_equipo = ?'
            );
            $seleccionar->execute([$idEditar]);
            $equipoEdicion = $seleccionar->fetch();
            if ($equipoEdicion === false) {
                volverAEquipos('Ese equipo ya no está registrado.', false);
            }
            foreach (array_keys($datos) as $campo) {
                $datos[$campo] = (string) $equipoEdicion[$campo];
            }
            $datos['estado'] = $equipoEdicion['estado'];
        }
    }
    $equipos = $pdo->query(
        'SELECT e.id_equipo, e.numero_inventario, e.descripcion, e.condicion, e.estado, e.activo, c.nombre AS categoria
         FROM equipos AS e
         INNER JOIN categorias AS c ON c.id_categoria = e.id_categoria
         ORDER BY e.numero_inventario'
    )->fetchAll();
} catch (RuntimeException $error) {
    http_response_code(503);
    $errorServidor = 'No se pudo consultar MariaDB. Revisa la configuración y que las tablas estén instaladas.';
}

if (!empty($aviso['datos'])) {
    $datos = $aviso['datos'] + $datos;
}
?>
<!DOCTYPE html>
<html lang="es">
<head>
    <meta charset="UTF-8">
    <meta name="viewport" content="width=device-width, initial-scale=1.0">
    <title>Equipos | Préstamos de equipo</title>
    <link rel="stylesheet" href="estilos.css">
</head>
<body>
    <header>
        <h1>Equipos</h1>
        <nav aria-label="Navegación del módulo">
            <ul><li><a href="index.php">Volver a inicio</a></li></ul>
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
            <section aria-labelledby="titulo-registro-equipo">
                <h2 id="titulo-registro-equipo"><?= $equipoEdicion === null ? 'Registrar equipo' : 'Editar equipo' ?></h2>
                <?php if ($aviso !== null): ?>
                    <p role="<?= $aviso['correcto'] ? 'status' : 'alert' ?>"><?= escapar($aviso['mensaje']) ?></p>
                <?php endif; ?>
                <?php if ($categorias === []): ?>
                    <p>Agrega una categoría en MariaDB para poder registrar equipos.</p>
                <?php endif; ?>

                <form class="formulario" action="equipos.php" method="post">
                    <input type="hidden" name="csrf" value="<?= escapar($_SESSION['csrf']) ?>">
                    <?php if ($equipoEdicion !== null): ?>
                        <input type="hidden" name="id_equipo" value="<?= escapar($equipoEdicion['id_equipo']) ?>">
                    <?php endif; ?>
                    <div class="campo">
                        <label for="numero-inventario">Número de inventario</label>
                        <input id="numero-inventario" name="numero_inventario" type="text" maxlength="50" value="<?= escapar($datos['numero_inventario']) ?>" required>
                    </div>
                    <div class="campo">
                        <label for="categoria-equipo">Categoría</label>
                        <select id="categoria-equipo" name="id_categoria" required>
                            <option value="">Selecciona una categoría</option>
                            <?php foreach ($categorias as $categoriaFila): ?>
                                <option value="<?= escapar($categoriaFila['id_categoria']) ?>"
                                    <?= (string) $categoriaFila['id_categoria'] === $datos['id_categoria'] ? 'selected' : '' ?>>
                                    <?= escapar($categoriaFila['nombre']) ?>
                                </option>
                            <?php endforeach; ?>
                        </select>
                    </div>
                    <div class="campo">
                        <label for="descripcion-equipo">Descripción</label>
                        <input id="descripcion-equipo" name="descripcion" type="text" maxlength="200" value="<?= escapar($datos['descripcion']) ?>" required>
                    </div>
                    <div class="campo">
                        <label for="condicion-equipo">Condición física</label>
                        <input id="condicion-equipo" name="condicion" type="text" maxlength="200" value="<?= escapar($datos['condicion']) ?>" required>
                    </div>
                    <div class="campo">
                        <label for="marca-equipo">Marca (opcional)</label>
                        <input id="marca-equipo" name="marca" type="text" maxlength="60" value="<?= escapar($datos['marca']) ?>">
                    </div>
                    <div class="campo">
                        <label for="modelo-equipo">Modelo (opcional)</label>
                        <input id="modelo-equipo" name="modelo" type="text" maxlength="80" value="<?= escapar($datos['modelo']) ?>">
                    </div>
                    <?php if ($equipoEdicion !== null && (int) $equipoEdicion['activo'] === 1 && $equipoEdicion['estado'] !== 'prestado'): ?>
                        <div class="campo">
                            <label for="estado-equipo">Estado</label>
                            <select id="estado-equipo" name="estado" required>
                                <?php foreach ($estados as $valor => $etiqueta): ?>
                                    <option value="<?= escapar($valor) ?>" <?= $valor === $datos['estado'] ? 'selected' : '' ?>>
                                        <?= escapar($etiqueta) ?>
                                    </option>
                                <?php endforeach; ?>
                            </select>
                        </div>
                    <?php endif; ?>
                    <div class="acciones-formulario">
                        <?php if ($equipoEdicion === null): ?>
                            <button type="submit" name="accion" value="crear" <?= $categorias === [] ? 'disabled' : '' ?>>Guardar equipo</button>
                        <?php else: ?>
                            <button type="submit" name="accion" value="editar" <?= $categorias === [] ? 'disabled' : '' ?>>Guardar cambios</button>
                            <?php if ((int) $equipoEdicion['activo'] === 0): ?>
                                <button type="submit" name="accion" value="reactivar" formnovalidate>Reactivar</button>
                            <?php elseif ($equipoEdicion['estado'] !== 'prestado'): ?>
                                <button type="submit" name="accion" value="baja" formnovalidate>Dar de baja</button>
                            <?php endif; ?>
                            <a href="equipos.php">Cancelar edición</a>
                        <?php endif; ?>
                    </div>
                </form>
            </section>
            <?php endif; ?>

            <section aria-labelledby="titulo-lista-equipos">
                <h2 id="titulo-lista-equipos">Equipos registrados</h2>
                <?php if (!$esAdministrador): ?>
                    <p>Tu perfil permite consultar estos registros.</p>
                <?php endif; ?>
                <?php if ($equipos === []): ?>
                    <p>Aún no hay equipos registrados.</p>
                <?php else: ?>
                    <div class="consulta tabla-contenedor" tabindex="0" role="region" aria-labelledby="titulo-lista-equipos">
                        <table>
                            <thead>
                                <tr>
                                    <th scope="col">Número de inventario</th>
                                    <th scope="col">Descripción</th>
                                    <th scope="col">Categoría</th>
                                    <th scope="col">Condición física</th>
                                    <th scope="col">Estado</th>
                                    <?php if ($esAdministrador): ?><th scope="col">Acciones</th><?php endif; ?>
                                </tr>
                            </thead>
                            <tbody>
                                <?php foreach ($equipos as $equipo): ?>
                                    <tr>
                                        <td><?= escapar($equipo['numero_inventario']) ?></td>
                                        <td><?= escapar($equipo['descripcion']) ?></td>
                                        <td><?= escapar($equipo['categoria']) ?></td>
                                        <td><?= escapar($equipo['condicion']) ?></td>
                                        <td><?= escapar((int) $equipo['activo'] === 1 ? ucfirst($equipo['estado']) : 'Baja') ?></td>
                                        <?php if ($esAdministrador): ?>
                                            <td><a href="equipos.php?editar=<?= escapar($equipo['id_equipo']) ?>" aria-label="Editar equipo <?= escapar($equipo['numero_inventario']) ?>">Editar</a></td>
                                        <?php endif; ?>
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
