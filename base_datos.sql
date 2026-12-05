-- Sistema de control de préstamos de equipo tecnológico.
-- Selecciona primero la base asignada. Este archivo no crea ni cambia de base.
-- CLI: mariadb -h HOST -u CUENTA -p --database=BASE_ASIGNADA < base_datos.sql
-- HeidiSQL: elige la base asignada y ejecuta este archivo como script SQL.
-- Es compatible con una base vacía. Al repetirlo conserva filas y rutinas existentes.
SET NAMES utf8mb4;

-- 1. Tablas y relaciones

CREATE TABLE IF NOT EXISTS categorias (
    id_categoria INT UNSIGNED AUTO_INCREMENT,
    nombre VARCHAR(50) NOT NULL,
    PRIMARY KEY (id_categoria),
    UNIQUE (nombre)
) ENGINE=InnoDB;


CREATE TABLE IF NOT EXISTS departamentos (
    id_departamento INT UNSIGNED AUTO_INCREMENT,
    nombre VARCHAR(100) NOT NULL,
    PRIMARY KEY (id_departamento),
    UNIQUE (nombre)
) ENGINE=InnoDB;

CREATE TABLE IF NOT EXISTS solicitantes (
    id_solicitante INT UNSIGNED AUTO_INCREMENT,
    numero_institucional VARCHAR(30) NOT NULL,
    nombre VARCHAR(150) NOT NULL,
    id_departamento INT UNSIGNED NOT NULL,

    PRIMARY KEY (id_solicitante),
    UNIQUE (numero_institucional),

    CONSTRAINT fk_solicitantes_departamento
        FOREIGN KEY (id_departamento)
        REFERENCES departamentos (id_departamento)
        ON DELETE RESTRICT
        ON UPDATE RESTRICT
) ENGINE=InnoDB;

CREATE TABLE IF NOT EXISTS equipos (
    id_equipo INT UNSIGNED AUTO_INCREMENT,
    numero_inventario VARCHAR(50) NOT NULL,
    descripcion VARCHAR(200) NOT NULL,
    marca VARCHAR(60),
    modelo VARCHAR(80),
    condicion VARCHAR(200) NOT NULL,
    estado ENUM('disponible', 'prestado', 'mantenimiento')
        NOT NULL DEFAULT 'disponible',
    activo INT UNSIGNED NOT NULL DEFAULT 1,
    id_categoria INT UNSIGNED NOT NULL,

    PRIMARY KEY (id_equipo),
    UNIQUE (numero_inventario),

    CONSTRAINT chk_equipos_activo
        CHECK (activo IN (0, 1)),

    CONSTRAINT fk_equipos_categoria
        FOREIGN KEY (id_categoria)
        REFERENCES categorias (id_categoria)
        ON DELETE RESTRICT
        ON UPDATE RESTRICT
) ENGINE=InnoDB;

CREATE TABLE IF NOT EXISTS usuarios (
    id_usuario INT UNSIGNED AUTO_INCREMENT,
    nombre VARCHAR(150) NOT NULL,
    usuario VARCHAR(50) NOT NULL,
    contrasena_hash VARCHAR(255) NOT NULL,
    perfil VARCHAR(20) NOT NULL,
    activo INT UNSIGNED NOT NULL DEFAULT 1,

    PRIMARY KEY (id_usuario),
    UNIQUE (usuario),

    CONSTRAINT chk_usuarios_perfil
        CHECK (perfil IN ('administrador', 'consulta')),

    CONSTRAINT chk_usuarios_activo
        CHECK (activo IN (0, 1))
) ENGINE=InnoDB;

CREATE TABLE IF NOT EXISTS prestamos (
    id_prestamo INT UNSIGNED AUTO_INCREMENT,
    id_equipo INT UNSIGNED NOT NULL,
    id_solicitante INT UNSIGNED NOT NULL,
    id_usuario_entrega INT UNSIGNED NOT NULL,
    fecha_prestamo DATETIME NOT NULL,
    fecha_prevista DATETIME NOT NULL,
    fecha_devolucion DATETIME NULL,
    condicion_devolucion VARCHAR(200) NULL,
    id_usuario_recibe INT UNSIGNED NULL,

    PRIMARY KEY (id_prestamo),

    CONSTRAINT chk_prestamos_fecha_prevista
        CHECK (fecha_prevista >= fecha_prestamo),

    CONSTRAINT chk_prestamos_devolucion
        CHECK (
            (
                fecha_devolucion IS NULL
                AND condicion_devolucion IS NULL
                AND id_usuario_recibe IS NULL
            )
            OR
            (
                fecha_devolucion IS NOT NULL
                AND condicion_devolucion IS NOT NULL
                AND id_usuario_recibe IS NOT NULL
                AND fecha_devolucion >= fecha_prestamo
            )
        ),

    CONSTRAINT fk_prestamos_equipo
        FOREIGN KEY (id_equipo)
        REFERENCES equipos (id_equipo)
        ON DELETE RESTRICT
        ON UPDATE RESTRICT,

    CONSTRAINT fk_prestamos_solicitante
        FOREIGN KEY (id_solicitante)
        REFERENCES solicitantes (id_solicitante)
        ON DELETE RESTRICT
        ON UPDATE RESTRICT,

    CONSTRAINT fk_prestamos_entrega
        FOREIGN KEY (id_usuario_entrega)
        REFERENCES usuarios (id_usuario)
        ON DELETE RESTRICT
        ON UPDATE RESTRICT,

    CONSTRAINT fk_prestamos_recibe
        FOREIGN KEY (id_usuario_recibe)
        REFERENCES usuarios (id_usuario)
        ON DELETE RESTRICT
        ON UPDATE RESTRICT
) ENGINE=InnoDB;

-- 2. Procedimientos almacenados
-- Importar después de las tablas, con la base del proyecto seleccionada.
-- Llamar sin una transacción abierta; el procedimiento inicia y termina la suya.
DELIMITER //

CREATE PROCEDURE IF NOT EXISTS registrar_prestamo(
    IN p_id_equipo INT UNSIGNED,
    IN p_id_solicitante INT UNSIGNED,
    IN p_id_usuario_entrega INT UNSIGNED,
    IN p_fecha_prestamo DATETIME,
    IN p_fecha_prevista DATETIME
)
SQL SECURITY INVOKER
MODIFIES SQL DATA
BEGIN
    DECLARE EXIT HANDLER FOR SQLEXCEPTION
    BEGIN
        ROLLBACK;
        RESIGNAL;
    END;

    START TRANSACTION;

    IF p_fecha_prestamo IS NULL OR p_fecha_prevista IS NULL
        OR p_fecha_prevista < p_fecha_prestamo THEN
        SIGNAL SQLSTATE '45000'
            SET MYSQL_ERRNO = 30002,
                MESSAGE_TEXT = 'Las fechas del préstamo no son válidas.';
    END IF;

    -- La actualización bloquea el equipo y comprueba su estado en un solo paso.
    UPDATE equipos
    SET estado = 'prestado'
    WHERE id_equipo = p_id_equipo
        AND activo = 1
        AND estado = 'disponible';

    IF ROW_COUNT() <> 1 THEN
        SIGNAL SQLSTATE '45000'
            SET MYSQL_ERRNO = 30001,
                MESSAGE_TEXT = 'El equipo no está disponible para préstamo.';
    END IF;

    -- Si un préstamo previo sigue abierto, se revierte incluso si el estado decía disponible.
    IF EXISTS (
        SELECT 1
        FROM prestamos
        WHERE id_equipo = p_id_equipo AND fecha_devolucion IS NULL
    ) THEN
        SIGNAL SQLSTATE '45000'
            SET MYSQL_ERRNO = 30001,
                MESSAGE_TEXT = 'El equipo no está disponible para préstamo.';
    END IF;

    IF NOT EXISTS (
        SELECT 1
        FROM usuarios
        WHERE id_usuario = p_id_usuario_entrega
            AND activo = 1
            AND perfil = 'administrador'
    ) THEN
        SIGNAL SQLSTATE '45000'
            SET MYSQL_ERRNO = 30003,
                MESSAGE_TEXT = 'La entrega requiere un administrador activo.';
    END IF;

    INSERT INTO prestamos (
        id_equipo,
        id_solicitante,
        id_usuario_entrega,
        fecha_prestamo,
        fecha_prevista
    ) VALUES (
        p_id_equipo,
        p_id_solicitante,
        p_id_usuario_entrega,
        p_fecha_prestamo,
        p_fecha_prevista
    );

    COMMIT;
END//

DELIMITER ;

DELIMITER //

CREATE PROCEDURE IF NOT EXISTS registrar_devolucion(
    IN p_id_prestamo INT UNSIGNED,
    IN p_id_usuario_recibe INT UNSIGNED,
    IN p_fecha_devolucion DATETIME,
    IN p_condicion_devolucion VARCHAR(200),
    IN p_estado VARCHAR(20)
)
SQL SECURITY INVOKER
MODIFIES SQL DATA
BEGIN
    DECLARE v_id_equipo INT UNSIGNED;
    DECLARE v_id_bloqueado INT UNSIGNED;
    DECLARE v_equipo_del_prestamo INT UNSIGNED;
    DECLARE v_fecha_prestamo DATETIME;
    DECLARE v_devolucion_registrada DATETIME;
    DECLARE v_sin_fila BOOLEAN DEFAULT FALSE;

    DECLARE CONTINUE HANDLER FOR NOT FOUND SET v_sin_fila = TRUE;
    DECLARE EXIT HANDLER FOR SQLEXCEPTION
    BEGIN
        ROLLBACK;
        RESIGNAL;
    END;

    START TRANSACTION;

    -- Primero se identifica el equipo, sin tomar aún el bloqueo del préstamo.
    SELECT id_equipo INTO v_id_equipo
    FROM prestamos
    WHERE id_prestamo = p_id_prestamo;

    IF v_sin_fila THEN
        SIGNAL SQLSTATE '45000'
            SET MYSQL_ERRNO = 30011,
                MESSAGE_TEXT = 'El préstamo no existe o ya fue devuelto.';
    END IF;

    -- Mantener el orden equipo → préstamo evita invertir el orden de los bloqueos.
    SELECT id_equipo INTO v_id_bloqueado
    FROM equipos
    WHERE id_equipo = v_id_equipo
    FOR UPDATE;

    IF v_sin_fila THEN
        SIGNAL SQLSTATE '45000'
            SET MYSQL_ERRNO = 30011,
                MESSAGE_TEXT = 'El préstamo no existe o ya fue devuelto.';
    END IF;

    SELECT id_equipo, fecha_prestamo, fecha_devolucion
        INTO v_equipo_del_prestamo, v_fecha_prestamo, v_devolucion_registrada
    FROM prestamos
    WHERE id_prestamo = p_id_prestamo
    FOR UPDATE;

    IF v_sin_fila OR v_equipo_del_prestamo <> v_id_equipo
        OR v_devolucion_registrada IS NOT NULL THEN
        SIGNAL SQLSTATE '45000'
            SET MYSQL_ERRNO = 30011,
                MESSAGE_TEXT = 'El préstamo no existe o ya fue devuelto.';
    END IF;

    IF p_fecha_devolucion IS NULL OR p_fecha_devolucion < v_fecha_prestamo THEN
        SIGNAL SQLSTATE '45000'
            SET MYSQL_ERRNO = 30012,
                MESSAGE_TEXT = 'La devolución requiere una fecha igual o posterior a la entrega.';
    END IF;

    IF p_condicion_devolucion IS NULL OR p_condicion_devolucion NOT REGEXP '[^[:space:]]'
        OR p_estado IS NULL OR BINARY p_estado NOT IN ('disponible', 'mantenimiento') THEN
        SIGNAL SQLSTATE '45000'
            SET MYSQL_ERRNO = 30013,
                MESSAGE_TEXT = 'Indica la condición física y un estado válido.';
    END IF;

    SELECT id_usuario INTO v_id_bloqueado
    FROM usuarios
    WHERE id_usuario = p_id_usuario_recibe AND activo = 1 AND perfil = 'administrador'
    LOCK IN SHARE MODE;

    IF v_sin_fila THEN
        SIGNAL SQLSTATE '45000'
            SET MYSQL_ERRNO = 30003,
                MESSAGE_TEXT = 'La devolución requiere un administrador activo.';
    END IF;

    -- Una lectura con bloqueo comprueba el estado actual, incluso tras una espera.
    SELECT id_prestamo INTO v_id_bloqueado
    FROM prestamos
    WHERE id_equipo = v_id_equipo
        AND id_prestamo <> p_id_prestamo
        AND fecha_devolucion IS NULL
    LIMIT 1
    FOR UPDATE;

    IF NOT v_sin_fila THEN
        SIGNAL SQLSTATE '45000'
            SET MYSQL_ERRNO = 30014,
                MESSAGE_TEXT = 'El equipo tiene más de un préstamo activo. Revisa los registros.';
    END IF;

    UPDATE prestamos
    SET fecha_devolucion = p_fecha_devolucion,
        condicion_devolucion = TRIM(p_condicion_devolucion),
        id_usuario_recibe = p_id_usuario_recibe
    WHERE id_prestamo = p_id_prestamo;

    UPDATE equipos
    SET condicion = TRIM(p_condicion_devolucion), estado = p_estado
    WHERE id_equipo = v_id_equipo;

    COMMIT;
END//

DELIMITER ;

-- 3. Función de vencimiento y trigger de integridad
DELIMITER //

-- El momento de consulta se recibe como parámetro para poder repetir la prueba.
CREATE FUNCTION IF NOT EXISTS prestamo_vencido(
    p_fecha_prevista DATETIME,
    p_fecha_devolucion DATETIME,
    p_momento DATETIME
)
RETURNS TINYINT UNSIGNED
DETERMINISTIC
NO SQL
SQL SECURITY INVOKER
RETURN IF(
    p_fecha_devolucion IS NULL AND p_fecha_prevista < p_momento,
    1,
    0
)//

CREATE TRIGGER IF NOT EXISTS validar_estado_equipo
BEFORE UPDATE ON equipos
FOR EACH ROW
BEGIN
    DECLARE v_prestamo_abierto INT UNSIGNED DEFAULT NULL;
    DECLARE CONTINUE HANDLER FOR NOT FOUND SET v_prestamo_abierto = NULL;

    -- Una entrega abierta impide dar de baja el equipo o sacarlo de préstamo.
    IF (OLD.activo <> NEW.activo AND NEW.activo = 0)
        OR (OLD.estado <> NEW.estado AND NEW.estado <> 'prestado') THEN
        SELECT id_prestamo INTO v_prestamo_abierto
        FROM prestamos
        WHERE id_equipo = OLD.id_equipo AND fecha_devolucion IS NULL
        LIMIT 1
        FOR UPDATE;

        IF v_prestamo_abierto IS NOT NULL THEN
            SIGNAL SQLSTATE '45000'
                SET MYSQL_ERRNO = 30021,
                    MESSAGE_TEXT = 'El equipo tiene un préstamo abierto. Registra primero la devolución.';
        END IF;
    END IF;
END//

DELIMITER ;

-- 4. Datos ficticios iniciales
-- No contienen usuarios utilizables para iniciar sesión. Las cuentas reales
-- del aplicativo se crean después con crear_usuario.php.
START TRANSACTION;

INSERT INTO categorias (nombre)
VALUES ('Computadoras'), ('Proyectores'), ('Accesorios')
ON DUPLICATE KEY UPDATE nombre = nombre;

INSERT INTO departamentos (nombre)
VALUES ('Soporte técnico'), ('Administración')
ON DUPLICATE KEY UPDATE nombre = nombre;

SET @tbd_demo_computadoras = (SELECT id_categoria FROM categorias WHERE nombre = 'Computadoras');
SET @tbd_demo_proyectores = (SELECT id_categoria FROM categorias WHERE nombre = 'Proyectores');
SET @tbd_demo_accesorios = (SELECT id_categoria FROM categorias WHERE nombre = 'Accesorios');
SET @tbd_demo_soporte = (SELECT id_departamento FROM departamentos WHERE nombre = 'Soporte técnico');
SET @tbd_demo_admin = (SELECT id_departamento FROM departamentos WHERE nombre = 'Administración');

INSERT INTO solicitantes (numero_institucional, nombre, id_departamento)
VALUES
    ('DEMO-TBD-001', 'Solicitante ficticio de soporte', @tbd_demo_soporte),
    ('DEMO-TBD-002', 'Solicitante ficticio de administración', @tbd_demo_admin)
ON DUPLICATE KEY UPDATE numero_institucional = numero_institucional;

-- El usuario histórico está inactivo y su valor de hash es inutilizable.
INSERT INTO usuarios (nombre, usuario, contrasena_hash, perfil, activo)
VALUES ('Operador ficticio histórico', 'demo_tbd_historico', 'SIN_ACCESO', 'administrador', 0)
ON DUPLICATE KEY UPDATE usuario = usuario;

INSERT INTO equipos (numero_inventario, descripcion, marca, modelo, condicion, estado, activo, id_categoria)
VALUES
    ('DEMO-TBD-001', 'Laptop de demostración', NULL, 'Demo 14', 'Buen estado', 'disponible', 1, @tbd_demo_computadoras),
    ('DEMO-TBD-002', 'Proyector de demostración', NULL, 'Proyección A', 'Buen estado', 'prestado', 1, @tbd_demo_proyectores),
    ('DEMO-TBD-003', 'Kit de electrónica de demostración', NULL, NULL, 'Completo', 'prestado', 1, @tbd_demo_accesorios),
    ('DEMO-TBD-004', 'Laptop de demostración en revisión', NULL, 'Demo 15', 'Pantalla intermitente', 'mantenimiento', 1, @tbd_demo_computadoras),
    ('DEMO-TBD-005', 'Adaptador de demostración retirado', NULL, NULL, 'Daño permanente', 'mantenimiento', 0, @tbd_demo_accesorios)
ON DUPLICATE KEY UPDATE numero_inventario = numero_inventario;

SET @tbd_demo_ahora = NOW();
SET @tbd_demo_operador = (SELECT id_usuario FROM usuarios WHERE usuario = 'demo_tbd_historico');
SET @tbd_demo_solicitante_1 = (SELECT id_solicitante FROM solicitantes WHERE numero_institucional = 'DEMO-TBD-001');
SET @tbd_demo_solicitante_2 = (SELECT id_solicitante FROM solicitantes WHERE numero_institucional = 'DEMO-TBD-002');

-- Reconstruye préstamos abiertos solo si esos equipos no tienen historial.
INSERT INTO prestamos (id_equipo, id_solicitante, id_usuario_entrega, fecha_prestamo, fecha_prevista)
SELECT e.id_equipo, @tbd_demo_solicitante_1, @tbd_demo_operador,
    @tbd_demo_ahora - INTERVAL 7 DAY, @tbd_demo_ahora - INTERVAL 2 DAY
FROM equipos AS e
WHERE e.numero_inventario = 'DEMO-TBD-002' AND e.activo = 1 AND e.estado = 'prestado'
    AND NOT EXISTS (SELECT 1 FROM prestamos AS p WHERE p.id_equipo = e.id_equipo);

INSERT INTO prestamos (id_equipo, id_solicitante, id_usuario_entrega, fecha_prestamo, fecha_prevista)
SELECT e.id_equipo, @tbd_demo_solicitante_2, @tbd_demo_operador,
    @tbd_demo_ahora - INTERVAL 1 DAY, @tbd_demo_ahora + INTERVAL 7 DAY
FROM equipos AS e
WHERE e.numero_inventario = 'DEMO-TBD-003' AND e.activo = 1 AND e.estado = 'prestado'
    AND NOT EXISTS (SELECT 1 FROM prestamos AS p WHERE p.id_equipo = e.id_equipo);

-- Historial de un equipo retirado; el préstamo cerrado sigue consultable.
INSERT INTO prestamos (
    id_equipo, id_solicitante, id_usuario_entrega, fecha_prestamo, fecha_prevista,
    fecha_devolucion, condicion_devolucion, id_usuario_recibe
)
SELECT e.id_equipo, @tbd_demo_solicitante_1, @tbd_demo_operador,
    @tbd_demo_ahora - INTERVAL 30 DAY, @tbd_demo_ahora - INTERVAL 27 DAY,
    @tbd_demo_ahora - INTERVAL 28 DAY, 'Daño permanente', @tbd_demo_operador
FROM equipos AS e
WHERE e.numero_inventario = 'DEMO-TBD-005' AND e.activo = 0
    AND NOT EXISTS (SELECT 1 FROM prestamos AS p WHERE p.id_equipo = e.id_equipo);

COMMIT;

-- 5. Consultas de referencia

-- Inventario completo y situación operativa.
SELECT e.numero_inventario, e.descripcion, c.nombre AS categoria, e.marca, e.modelo,
    e.condicion, IF(e.activo = 0, 'baja', e.estado) AS situacion
FROM equipos AS e
JOIN categorias AS c ON c.id_categoria = e.id_categoria
ORDER BY e.numero_inventario;

-- Inventario que se puede prestar.
SELECT e.numero_inventario, e.descripcion, c.nombre AS categoria
FROM equipos AS e
JOIN categorias AS c ON c.id_categoria = e.id_categoria
WHERE e.activo = 1 AND e.estado = 'disponible'
    AND NOT EXISTS (
        SELECT 1 FROM prestamos AS p
        WHERE p.id_equipo = e.id_equipo AND p.fecha_devolucion IS NULL
    )
ORDER BY e.numero_inventario;

-- Préstamos activos y responsables.
SELECT e.numero_inventario, e.descripcion, s.nombre AS solicitante,
    p.fecha_prestamo, p.fecha_prevista, u.nombre AS entregado_por
FROM prestamos AS p
JOIN equipos AS e ON e.id_equipo = p.id_equipo
JOIN solicitantes AS s ON s.id_solicitante = p.id_solicitante
JOIN usuarios AS u ON u.id_usuario = p.id_usuario_entrega
WHERE p.fecha_devolucion IS NULL
ORDER BY p.fecha_prevista;

-- Préstamos activos cuya fecha prevista ya pasó.
SELECT e.numero_inventario, e.descripcion, s.nombre AS solicitante, p.fecha_prevista
FROM prestamos AS p
JOIN equipos AS e ON e.id_equipo = p.id_equipo
JOIN solicitantes AS s ON s.id_solicitante = p.id_solicitante
WHERE p.fecha_devolucion IS NULL AND prestamo_vencido(p.fecha_prevista, p.fecha_devolucion, NOW()) = 1
ORDER BY p.fecha_prevista;

-- Historial por número de inventario o institucional. Deja el otro en NULL.
SET @tbd_historial_equipo = 'DEMO-TBD-005';
SET @tbd_historial_solicitante = NULL;
SELECT e.numero_inventario, e.descripcion, s.numero_institucional, s.nombre AS solicitante,
    p.fecha_prestamo, p.fecha_prevista, p.fecha_devolucion, p.condicion_devolucion,
    entrega.nombre AS entregado_por, recibe.nombre AS recibido_por
FROM prestamos AS p
JOIN equipos AS e ON e.id_equipo = p.id_equipo
JOIN solicitantes AS s ON s.id_solicitante = p.id_solicitante
JOIN usuarios AS entrega ON entrega.id_usuario = p.id_usuario_entrega
LEFT JOIN usuarios AS recibe ON recibe.id_usuario = p.id_usuario_recibe
WHERE (@tbd_historial_equipo IS NOT NULL AND BINARY e.numero_inventario = BINARY @tbd_historial_equipo)
    OR (@tbd_historial_solicitante IS NOT NULL AND BINARY s.numero_institucional = BINARY @tbd_historial_solicitante)
ORDER BY p.fecha_prestamo DESC;

-- 6. Prueba de transacción sin dejar cambios
SET @tbd_prueba_numero = CONCAT('PRUEBA-TX-', LEFT(REPLACE(UUID(), '-', ''), 16));
START TRANSACTION;
INSERT INTO solicitantes (numero_institucional, nombre, id_departamento)
VALUES (@tbd_prueba_numero, 'Alta temporal', @tbd_demo_soporte);
UPDATE solicitantes SET nombre = 'Cambio temporal'
WHERE BINARY numero_institucional = BINARY @tbd_prueba_numero;
SELECT nombre AS visible_en_la_transaccion
FROM solicitantes WHERE BINARY numero_institucional = BINARY @tbd_prueba_numero;
ROLLBACK;
SELECT COUNT(*) AS filas_persistidas_esperadas_cero
FROM solicitantes WHERE BINARY numero_institucional = BINARY @tbd_prueba_numero;

-- Casos adicionales para ejecutar a mano EXCLUSIVAMENTE en una base de pruebas.
-- Sustituye los parámetros por IDs válidos y usa un administrador activo.
-- CALL registrar_prestamo(ID_EQUIPO_DISPONIBLE, ID_SOLICITANTE, ID_ADMIN,
--     NOW(), NOW() + INTERVAL 1 DAY);
-- Repite el CALL en otra sesión: el segundo registro debe fallar con 30001.
-- En un equipo disponible distinto, pasa un ID de solicitante inexistente:
-- debe fallar la FK, dejar el equipo disponible y no insertar un préstamo.
-- CALL registrar_devolucion(ID_PRESTAMO_ACTIVO, ID_ADMIN,
--     NOW(), 'Buen estado', 'disponible');
