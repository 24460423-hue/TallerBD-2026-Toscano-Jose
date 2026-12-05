# TallerBD-2026-Toscano-Jose

Sistema web de préstamos de equipo tecnológico para el Taller de Bases de Datos. Funciona con Apache, PHP 8 y MariaDB.

## Funciones

- El administrador registra y edita equipos y solicitantes, entrega equipos en préstamo y documenta las devoluciones. Puede enviar equipos a mantenimiento, reactivarlos o darlos de baja conservando su historial.
- El perfil Consulta puede revisar el inventario, los equipos disponibles, los préstamos activos o vencidos y el historial filtrado por persona o equipo.
- MariaDB confirma el préstamo o la devolución junto con el nuevo estado del equipo mediante una transacción. El procedimiento de préstamo evita la entrega simultánea del mismo equipo y el trigger protege los equipos con un préstamo abierto.

## Modelo de datos

| Tabla | Contenido |
| --- | --- |
| `categorias` | Tipos de equipo. |
| `departamentos` | Áreas de los solicitantes. |
| `solicitantes` | Personas que reciben equipos. |
| `equipos` | Identificación, condición y estado del inventario. |
| `usuarios` | Cuentas y perfiles de la aplicación. |
| `prestamos` | Entregas y devoluciones, con sus fechas y responsables. |

## Instalación y pruebas

1. Selecciona el esquema MariaDB asignado e importa [`base_datos.sql`](base_datos.sql). Contiene las seis tablas, datos ficticios, dos procedimientos, la función de vencimiento, el trigger, consultas y una prueba de transacción.
2. Pide al responsable del servidor que ejecute [`roles_mariadb.sql`](roles_mariadb.sql) para configurar los roles de MariaDB según las cuentas autorizadas.
3. Configura la conexión privada de PHP, publica los archivos por FTP y crea las cuentas de la plataforma siguiendo el [manual de instalación](manual_instalacion.pdf) y la [guía de configuración](CONFIGURACION.md).
4. Abre `index.php`, inicia sesión y comprueba el flujo de préstamo, devolución e historial desde el navegador.
