-- EJECUCIÓN ADMINISTRATIVA. Selecciona la base asignada después de importar base_datos.sql.
-- Requiere MariaDB 10.6.2+ y permisos para crear roles y conceder privilegios.
-- Usa cuentas ya creadas por el docente. La aplicación también valida sus perfiles en PHP.
SET @tbd_bd = DATABASE();
SET @tbd_esquema_sql = CONCAT('`', REPLACE(@tbd_bd, '`', '``'), '`');

-- Los roles son globales en MariaDB, por eso el nombre depende de la base.
SET @tbd_prefijo_rol = CONCAT('tbd_', LEFT(SHA2(@tbd_bd, 256), 16));
SET @tbd_rol_consulta = CONCAT(@tbd_prefijo_rol, '_consulta');
SET @tbd_rol_gestion = CONCAT(@tbd_prefijo_rol, '_gestion');

EXECUTE IMMEDIATE CONCAT('CREATE ROLE IF NOT EXISTS ', @tbd_rol_consulta);
EXECUTE IMMEDIATE CONCAT('CREATE ROLE IF NOT EXISTS ', @tbd_rol_gestion);

-- Consulta puede ver el inventario y los préstamos, sin conocer hashes de acceso.
EXECUTE IMMEDIATE CONCAT('GRANT SELECT ON ', @tbd_esquema_sql, '.categorias TO ', @tbd_rol_consulta);
EXECUTE IMMEDIATE CONCAT('GRANT SELECT ON ', @tbd_esquema_sql, '.departamentos TO ', @tbd_rol_consulta);
EXECUTE IMMEDIATE CONCAT('GRANT SELECT ON ', @tbd_esquema_sql, '.equipos TO ', @tbd_rol_consulta);
EXECUTE IMMEDIATE CONCAT('GRANT SELECT ON ', @tbd_esquema_sql, '.solicitantes TO ', @tbd_rol_consulta);
EXECUTE IMMEDIATE CONCAT('GRANT SELECT ON ', @tbd_esquema_sql, '.prestamos TO ', @tbd_rol_consulta);
EXECUTE IMMEDIATE CONCAT('GRANT SELECT (id_usuario, nombre) ON ', @tbd_esquema_sql, '.usuarios TO ', @tbd_rol_consulta);
EXECUTE IMMEDIATE CONCAT('GRANT EXECUTE ON FUNCTION ', @tbd_esquema_sql, '.prestamo_vencido TO ', @tbd_rol_consulta);

-- Gestión incluye consulta y los permisos de escritura que usa la aplicación.
EXECUTE IMMEDIATE CONCAT('GRANT ', @tbd_rol_consulta, ' TO ', @tbd_rol_gestion);
EXECUTE IMMEDIATE CONCAT('GRANT INSERT, UPDATE ON ', @tbd_esquema_sql, '.categorias TO ', @tbd_rol_gestion);
EXECUTE IMMEDIATE CONCAT('GRANT INSERT, UPDATE ON ', @tbd_esquema_sql, '.departamentos TO ', @tbd_rol_gestion);
EXECUTE IMMEDIATE CONCAT('GRANT INSERT, UPDATE ON ', @tbd_esquema_sql, '.equipos TO ', @tbd_rol_gestion);
EXECUTE IMMEDIATE CONCAT('GRANT INSERT, UPDATE, DELETE ON ', @tbd_esquema_sql, '.solicitantes TO ', @tbd_rol_gestion);
EXECUTE IMMEDIATE CONCAT(
    'GRANT INSERT (id_equipo, id_solicitante, id_usuario_entrega, fecha_prestamo, fecha_prevista), ',
    'UPDATE (fecha_devolucion, condicion_devolucion, id_usuario_recibe) ON ',
    @tbd_esquema_sql, '.prestamos TO ', @tbd_rol_gestion
);
EXECUTE IMMEDIATE CONCAT('GRANT SELECT, INSERT ON ', @tbd_esquema_sql, '.usuarios TO ', @tbd_rol_gestion);
EXECUTE IMMEDIATE CONCAT('GRANT EXECUTE ON PROCEDURE ', @tbd_esquema_sql, '.registrar_prestamo TO ', @tbd_rol_gestion);
EXECUTE IMMEDIATE CONCAT('GRANT EXECUTE ON PROCEDURE ', @tbd_esquema_sql, '.registrar_devolucion TO ', @tbd_rol_gestion);

SELECT @tbd_bd AS base_asignada, @tbd_rol_consulta AS rol_consulta, @tbd_rol_gestion AS rol_gestion;

-- El docente sustituye los nombres de la salida y las cuentas autorizadas.
-- Cambia también el host si no es localhost. Luego abre una conexión nueva.
-- GRANT ROL_CONSULTA TO 'CUENTA_CONSULTA'@'localhost';
-- SET DEFAULT ROLE ROL_CONSULTA FOR 'CUENTA_CONSULTA'@'localhost';
-- GRANT ROL_GESTION TO 'CUENTA_APLICACION'@'localhost';
-- SET DEFAULT ROLE ROL_GESTION FOR 'CUENTA_APLICACION'@'localhost';
