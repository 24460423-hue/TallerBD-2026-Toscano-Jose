# Instalación del sistema de préstamos

El servidor necesita Linux, Apache, PHP 8.1 o posterior con `pdo_mysql` y `mbstring`, y MariaDB 10.6.2 o posterior. Consulta el [manual de instalación](manual_instalacion.pdf) para probar el sistema desde el navegador.

## Importar la base de datos

1. Conéctate con la cuenta de instalación y selecciona la base asignada. Para una instalación nueva usa un esquema vacío. La cuenta necesita permisos para crear las tablas, cargar los datos y crear los procedimientos, la función y el trigger en ese esquema, incluidos `CREATE ROUTINE` y `TRIGGER`. Si el servidor restringe la creación de los objetos, pide al docente que ejecute la importación en esa base.
2. Abre `base_datos.sql` en HeidiSQL y ejecuta todo el archivo. También puedes importarlo desde la terminal de Linux.

   ```bash
   mariadb --default-character-set=utf8mb4 -h HOST -u USUARIO -p BASE_ASIGNADA < base_datos.sql
   ```

   Sustituye `HOST` por el servidor asignado. Si usas una conexión local por socket, omite `-h HOST`.

3. Confirma las seis tablas, las relaciones, los datos de prueba y los objetos programables.

   ```sql
   SHOW TABLES;
   SHOW PROCEDURE STATUS WHERE Db = DATABASE();
   SHOW FUNCTION STATUS WHERE Db = DATABASE();
   SHOW TRIGGERS;
   ```

Cuando corresponda, el responsable del servidor ejecuta `roles_mariadb.sql` en la base asignada después de la importación. Usa los nombres de roles que devuelve el script y configura el rol de gestión como predeterminado de la cuenta de MariaDB que utiliza PHP. Los perfiles `administrador` y `consulta` de la plataforma se gestionan en la tabla `usuarios`.

## Configurar PHP y publicar por FTP

En la VM dedicada puedes guardar los datos de conexión en `/etc/tbd/database.ini`. En un servidor compartido, pide al docente una ruta privada para tu aplicación y que configure `TBD_DB_CONFIG` en el entorno de PHP que atiende sus solicitudes web. El proceso de PHP debe poder leer el archivo. Para `host`, usa el servidor indicado o `localhost` si MariaDB admite la conexión local por socket.

```ini
host = "localhost"
nombre = "NOMBRE_DE_LA_BASE"
usuario = "USUARIO_DE_MARIADB"
contrasena = "CONTRASENA_DE_MARIADB"
```

Con FileZilla, usa el host, puerto y usuario FTP asignados. La VM de prácticas usa el puerto 21. Transfiere al directorio asignado `index.php`, `estilos.css`, `conexion.php`, `sesion.php`, `login.php`, `logout.php`, `equipos.php`, `solicitantes.php`, `prestamos.php` y `devoluciones.php`. Abre `index.php` desde la URL asignada. Conserva el archivo INI fuera del sitio y del repositorio.

## Crear cuentas de la aplicación

Guarda `crear_usuario.php` y `conexion.php` juntos en un directorio de trabajo privado. En Bash, usa una cuenta del sistema que pueda leer el INI. Si el INI usa una ruta distinta, exporta `TBD_DB_CONFIG` también en esa terminal. Crea un usuario con una contraseña nueva de 12 a 72 bytes.

```bash
read -rs -p 'Contraseña de la plataforma: ' clave_tbd
printf '\n'
printf '%s\n' "$clave_tbd" | php crear_usuario.php operador 'Encargado' administrador
unset clave_tbd
```

Para una cuenta de lectura, elige un usuario nuevo y sustituye `administrador` por `consulta`.

Si el servidor solo da acceso por FTP y MariaDB, genera el hash en un equipo con PHP CLI y Bash. Usa ese equipo únicamente para calcular el hash. La contraseña se captura sin mostrarse.

```bash
read -rs -p 'Contraseña de la plataforma: ' clave_tbd
printf '\n'
printf '%s\n' "$clave_tbd" | php -r '$p = rtrim(fgets(STDIN), "\r\n"); echo password_hash($p, PASSWORD_DEFAULT), PHP_EOL;'
unset clave_tbd
```

En la base asignada, una cuenta con permiso de escritura puede crear al usuario. Sustituye el marcador por el hash generado y guarda la contraseña de acceso por separado.

```sql
INSERT INTO usuarios (nombre, usuario, contrasena_hash, perfil)
VALUES ('Encargado', 'operador', 'HASH_GENERADO_POR_PHP', 'administrador');
```

## Probar el flujo principal

1. Entra como administrador. Registra un equipo y un solicitante ficticio. Prueba la edición de ambos y revisa los cambios en los listados.
2. En **Préstamos y devoluciones**, registra un préstamo. El equipo debe aparecer como prestado, salir de la lista de disponibles y aparecer en los préstamos activos.
3. Registra la devolución, indica la condición física y elige **Disponible** o **Mantenimiento**. Abre **Ver historial de préstamos y devoluciones** desde Préstamos o Devoluciones para filtrar por persona o equipo y comprobar el cierre. Revisa el nuevo estado del equipo en el inventario.
4. En **Consultas**, revisa el inventario, los disponibles, los préstamos activos, los vencidos y el historial por persona o equipo.
5. Registra un solicitante independiente con un número institucional `PRUEBA-001`, edítalo y usa **Eliminar** para comprobar el borrado permitido a los registros de prueba sin préstamos. Usa otro número de prueba si ese ya existe.
6. Entra con una cuenta Consulta para verificar el acceso de lectura.

MariaDB ejecuta el registro de préstamos y devoluciones mediante procedimientos transaccionales. Cada uno guarda el movimiento y actualiza el equipo en una unidad. La cuenta autenticada en la plataforma proporciona el identificador de entrega o de recepción.
