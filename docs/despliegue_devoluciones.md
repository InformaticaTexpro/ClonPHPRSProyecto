# Despliegue conjunto de C&P y Devoluciones en VPS

El alcance incluye el código y esquema de Solicitud de Clientes / C&P y Devoluciones. Cada cambio de esquema de C&P se decide con el inventario del clon. La auditoría y los ensayos de esta preparación se realizaron en LOCAL.

## Fase A — Respaldo e inventario

Reservar una ventana de mantenimiento. Detener escrituras de aplicaciones y tareas programadas, incluidas las de ciclos de C&P. Registrar versión de aplicación, versión de MySQL/MariaDB, base y configuración. Respaldar MySQL completo y el directorio de adjuntos. Registrar el manifiesto y SHA-256 de los archivos. Ejemplo con InnoDB:

```sh
mysqldump --single-transaction --routines --triggers --events --no-tablespaces --skip-add-drop-table --host=HOST --user=USUARIO -p BASE > antes.sql
sha256sum antes.sql > antes.sql.sha256
```

Guardar el esquema y conteos exactos de todas las tablas, en particular `usuario`, `usuario_vendedor`, `perfil`, `usuario_perfil`, `menu`, `perfil_menu`, `usuario_menu` y todas las tablas `cliente_solicitud%`, `cliente_ciclo%` y `devolucion%`. `information_schema.TABLES.TABLE_ROWS` puede ser una estimación.

```sql
SELECT COUNT(*) AS tablas FROM information_schema.TABLES
WHERE TABLE_SCHEMA=DATABASE() AND TABLE_TYPE='BASE TABLE';

SELECT CONCAT('SELECT ',QUOTE(TABLE_NAME),' AS tabla, COUNT(*) AS filas FROM `',
              REPLACE(TABLE_NAME,'`','``'),'`;') AS consulta
FROM information_schema.TABLES
WHERE TABLE_SCHEMA=DATABASE() AND TABLE_TYPE='BASE TABLE'
ORDER BY TABLE_NAME;
```

Ejecutar las consultas generadas en la misma base y conservar sus salidas. Guardar las definiciones `SHOW CREATE TABLE` y una exportación ordenada por PK de las columnas existentes. Sin PK, ordenar por todas las columnas y comparar el multiconjunto de filas.

## Fase B — Restauración en clon aislado

Restaurar en una base vacía de la misma versión y configuración que el servidor destino. Usar archivos de adjuntos separados, tareas detenidas, envío de correos deshabilitado y credenciales Softland de solo lectura. Confirmar que los conteos, la exportación de datos y el manifiesto coinciden con el respaldo.

## Fase C — Auditoría C&P y Devoluciones

Ejecutar desde el repositorio con PHP CLI y PDO MySQL. Usar una cuenta con permisos de lectura sobre todas las tablas auditadas e introducir la clave en el entorno protegido como `CP_AUDIT_PASSWORD`.

```sh
php scripts/auditar_esquema_cp.php --host=HOST_CLON --port=3306 --database=BASE_CLON --user=LECTOR > auditoria-cp-antes.json
```

El script abre una transacción de solo lectura y reporta versión, motor, collation, tablas, columnas y tipos, expresiones generadas, índices, restricciones, FKs declaradas, conteos, secuencias, máximos de correlativos por tipo/año, estados, duplicados, huérfanos, catálogos y permisos C&P. Los controles que dependen de objetos faltantes devuelven `null`. Los duplicados cuentan **grupos** y los huérfanos cuentan **filas**. Las referencias de sistema con usuario `0` en historiales se excluyen del control de huérfanos. Un informe emitido correctamente puede contener hallazgos pendientes. Usar el clon para los conteos exactos y cruces de tablas.

[El contrato de C&P](../database/cp_esquema_requerido.json) enumera cada columna con su definición y cada índice del esquema actual. Las nueve tablas propias son las siguientes.

| Tabla | PK, unicidad y referencias de aplicación |
| --- | --- |
| `cliente_solicitud` | PK `id`. Únicas `correlativo`, `(tipo,rut_activo)` y `ficha_origen_activa`. Referencias a solicitud de origen/anterior, ciclo y usuarios. |
| `cliente_solicitud_ficha` | PK `solicitud_id`, referencia a solicitud. |
| `cliente_solicitud_historial` | PK `id`, índice `(solicitud_id,id)`. Incluye los eventos PRODIN. |
| `cliente_solicitud_secuencia` | PK `(tipo,anio)` y contador `ultimo`. Comparar `ultimo` contra los correlativos emitidos. |
| `cliente_solicitud_catalogo` | PK `id`. Única `(tipo,codigo)` e índice `(tipo,activo,orden)`. |
| `cliente_solicitud_responsable` | PK `id`, correo único y configuración de notificaciones. |
| `cliente_ciclo_comercial` | PK `id`, `rut_bloqueado` único. Referencias a ciclo anterior, solicitud de origen y vendedor. |
| `cliente_ciclo_historial` | PK `id`. Índices `(ciclo_id,id)` y `(accion,creado_en)`. |
| `cliente_ciclo_alerta` | PK `id`, única `(ciclo_id,tipo)` e índice `(estado,fecha_alerta)`. |

Comparar las expresiones completas de `rut_activo`, `ficha_origen_activa` y `rut_bloqueado` con el contrato. Las dos primeras cubren solicitudes activas y rechazos apelables. La tercera aplica la reserva de los ciclos vigentes o convertidos. El informe evalúa también colisiones con las expresiones objetivo aunque no estén instaladas. Las migraciones propias de C&P establecen relaciones lógicas y no declaran FKs. Las FKs existentes en el clon se inventarían y se conservan.

Revisar los catálogos configurables por `(tipo,codigo)` y sus códigos activos.

- `ORIGEN`: `LLAMADO_EMPRESA`, `LLAMADO_VENDEDOR`, `FORMULARIO_WEB`, `WHATSAPP`, `REFERIDO_CLIENTE`, `GOOGLE_INTERNET`, `REDES_SOCIALES`.
- `RUBRO`: `METALURGICA`, `MADERERA`, `MINERA`, `DISTRIBUIDORA`, `OTROS`.
- `FORMA_PAGO`: `CONTADO`.
- `MOTIVO_RECHAZO`: `CLIENTE_EXISTENTE`, `OTRA_CARTERA`, `CONDICION_CREDITICIA`, `ANTECEDENTES_INSUFICIENTES`, `DATOS_INCONSISTENTES`, `FUERA_POLITICA`, `SOLICITUD_DUPLICADA`, `OTRO`.

Verificar `ventas_clientes_prospectos` y `cobranza_clientes_prospectos` con sus rutas `/src/modulo/ventas/clientes-prospectos/index.html` y `/src/modulo/cobranza/clientes-prospectos/index.html`. Ventas requiere el permiso activo de Ventas y Cobranzas el permiso de gestión. `administracion`, `admin` e `is_admin` acceden a gestión por el rol de la cuenta. Confirmar además los dos destinatarios activos de Cobranzas y sus preferencias para Prospectos y Fichas. El informe omite direcciones de correo.

Para Devoluciones, comparar las tablas `devolucion%`, catálogos, menú y perfiles con `006`, `002` y `007`. Verificar InnoDB, tipos y claves para las relaciones con `usuario`, y colisiones de URL/código en menú. `CREATE TABLE IF NOT EXISTS` conserva una tabla preexistente aunque su definición difiera.

## Fase D — Actualización C&P

Usar [008_cp_columnas_nulas_aditivas.sql](../database/migrations/008_cp_columnas_nulas_aditivas.sql) únicamente cuando la auditoría identifique alguna de sus columnas faltantes. Comprueba la existencia de las tablas y columnas mediante `information_schema` y agrega solo las columnas simples anulables listadas para solicitudes y fichas. Los valores nuevos son `NULL`. Conserva los valores, tipos y configuraciones existentes. Si un objeto homónimo difiere del contrato, registrar el hallazgo y resolverlo antes de publicar C&P.

**Requiere validar resultado de auditoría del clon antes de autorizar:** modificar una columna existente, expresión generada o ENUM, crear o reconstruir índices únicos/PK, añadir FKs, crear tablas operativas faltantes o completar catálogos y permisos. La falta de una tabla de secuencias, ciclos o historial puede indicar datos en otro esquema o una instalación parcial. Validar el origen de esos datos y cualquier máximo de correlativo antes de diseñar el delta. Los índices no únicos que falten, las tablas realmente nuevas y las semillas por código se pueden proponer después de confirmar el objeto ausente, la compatibilidad de tipos y la configuración. Mantener las filas, secuencias y permisos actuales.

Las migraciones históricas se usan como referencia del esquema. La aprobación del VPS requiere un delta nuevo y preciso para los hallazgos que queden fuera de `008`, probado y reaplicado en el clon.

| Archivo | Riesgo con datos existentes | Tratamiento |
| --- | --- | --- |
| `001_devoluciones_catalogos.sql` | La creación se protege con `IF NOT EXISTS`, pero los UPSERT reescriben nombres, indicaciones de Calidad, orden y parámetros de resolución/destino. | Usar `006` en el futuro despliegue. |
| `003_devoluciones_menu_permisos.sql` | Los UPSERT reconfiguran el menú, activan permisos existentes y conceden la ruta de Facturación a otras áreas. | Usar `007`. |
| `004_devoluciones_accesos_por_area.sql` | UPSERT de menús y permisos. `DELETE` de `perfil_menu` para las asociaciones del menú de Facturación con Ventas, Bodega y Laboratorio. | Usar `007`. Conservar las asociaciones históricas y el control de scopes. |
| `005_devoluciones_control_calidad.sql` | Aditiva y reaplicable en MariaDB. `ADD COLUMN IF NOT EXISTS` requiere comprobar el dialecto del VPS. | Usar el control por `information_schema` en `007`. |
| `crear_solicitudes_clientes_prospectos.sql` | Creaciones protegidas y semillas por ausencia. Modifica la columna generada de RUT activo y retira/recrea su índice único con DDL incondicional. Reforma la PK de secuencias si falta `tipo`. Rellena códigos de ficha y marcas de catálogo. Actualiza menús y desactiva asociaciones históricas de Ventas y Cobranzas. | Usar como referencia del contrato. |
| `agregar_rechazo_apelacion_clientes.sql` | Usa `information_schema` y semillas faltantes. Modifica el `ENUM` de solicitud y la expresión generada de RUT activo. Validar estados existentes y ausencia de colisiones de claves activas con la nueva expresión. | Preparar un delta específico si falta la capacidad. |
| `crear_ciclos_comerciales_clientes.sql` | Usa `IF NOT EXISTS` y compara metadatos. Puede ejecutar `MODIFY COLUMN`, reemplazar PK e índices o recrear claves foráneas. Revisar tipos incompatibles, duplicados, huérfanos y reconstrucciones/locks. | Revisar las DDL necesarias sobre la copia antes de autorizar un delta. |
| `configurar_permisos_clientes_prospectos_produccion.sql` | El UPSERT puede reactivar asociaciones de Administración/Admin y desactivar las de Ventas/Cobranzas. | Conservar los permisos actuales. Validar el acceso efectivo con las cuentas previstas. |

## Fase E — Actualización Devoluciones

| Orden | Migración | Efecto aditivo e idempotente |
| --- | --- | --- |
| 1 | `006_devoluciones_catalogos_aditivos.sql` | Crea los cuatro catálogos ausentes e inserta solo códigos faltantes. |
| 2 | `002_devoluciones_nucleo.sql` | Crea las trece tablas de núcleo faltantes, incluida la de correlativos. |
| 3 | `007_devoluciones_calidad_accesos_aditivos.sql` | Agrega la columna de recepción y tabla de Calidad si faltan. Inserta solo los menús y asociaciones ausentes. |

Ante una tabla preexistente incompatible, preparar y ensayar un delta aditivo específico antes de continuar. Usar un solo ejecutor que se detenga en el primer error. La DDL puede confirmar implícitamente y tomar bloqueos.

## Fase F — Segunda ejecución e idempotencia

Repetir los mismos archivos en el clon, en el mismo orden y con las escrituras detenidas. Repetir la auditoría. La segunda ejecución debe conservar esquema, filas, correlativos, menús y asociaciones. Revisar los logs de la primera y segunda aplicación.

## Fase G — Comparación antes/después

Comparar tablas, restricciones, secuencias, correlativos, conteos, filas y SHA-256 de adjuntos. Cada fila preexistente debe permanecer idéntica en todas sus columnas preexistentes. Las únicas diferencias esperadas son objetos nuevos y filas nuevas de catálogo o acceso aprobadas. Una diferencia no explicada detiene el despliegue.

## Fase H — Despliegue VPS

En la ventana autorizada, repetir el respaldo y las comprobaciones de inventario. Contrastar con el clon antes de aplicar el mismo conjunto aprobado de deltas. Repetir la comparación con las escrituras aún detenidas y publicar el código de ambos módulos. Ante un error, detener el proceso, mantener la ventana de mantenimiento y evaluar una recuperación desde el respaldo probado. El procedimiento carece de `DROP TABLE`, `TRUNCATE`, borrado de solicitudes, ciclos o historiales, reinicio de secuencias, reemplazo de tablas, sobrescritura de filas existentes y escrituras en Softland.

## Fase I — Configuración

Configurar el entorno de PHP del VPS antes de abrir el acceso.

```dotenv
DEVOLUCIONES_ALLOWED_PROFILES=administracion,admin
CLIENT_SOLICITUD_MAIL_ENABLED=true
CLIENT_SOLICITUD_MAIL_TEST_MODE=false
```

`DEVOLUCIONES_ALLOWED_PROFILES` acepta códigos de perfiles activos separados por comas, con espacios y mayúsculas opcionales. Basta con que la cuenta tenga un perfil de la lista. `is_admin` conserva el acceso administrativo. Los scopes, permisos de negocio y asociaciones activas de menú siguen aplicándose. Con una lista explícita, el campo `usuario.area` por sí solo no concede acceso. Verificar que las cuentas de cada área tengan el perfil y menú habilitados antes de incorporar el código a la lista.

En LOCAL, dejar ausente o vacía la variable conserva el acceso por área existente. Para probar perfiles activos explícitos usar `administracion,admin,facturacion,gerencia,ventas,bodega,laboratorio`. Para habilitar un área posteriormente en VPS, agregar su código a la misma variable, recargar la configuración de PHP según el entorno y comprobar `/api/auth/me`, la URL directa y `/api/devoluciones/contexto` con una cuenta de esa área. El cambio de variable se puede revertir sin tocar MySQL.

Verificar el almacenamiento persistente de adjuntos. Si corresponde, fijar `DEVOLUCIONES_STORAGE_DIR` a un directorio privado fuera de la raíz web, con los permisos de lectura/escritura del proceso PHP y respaldado junto con MySQL. Mantener la cuenta Softland con acceso de solo lectura. Mantener las credenciales Graph del correo de C&P en la configuración del servidor y probar el envío únicamente en la ventana autorizada del despliegue.

## Fase J — Pruebas post despliegue

- C&P: verificar creación, bandeja, historial, gestión y liberación según los roles y estados vigentes. Confirmar que Ventas queda fuera de la gestión global.
- Correo C&P: confirmar que el envío inicial llega a los dos responsables actuales de Cobranzas y que el reenvío de una observada respeta sus preferencias. Comprobar que las respuestas que notifican llegan al vendedor originador registrado en la solicitud o ciclo. Mantener los correos desactivados durante los ensayos locales.
- Devoluciones: verificar menú, URL directa, API y acceso a adjuntos con Administración/Admin e `is_admin`. Confirmar bloqueo de Facturación, Gerencia, Ventas, Bodega y Laboratorio con la allowlist inicial.
- Softland: validar una consulta de solo lectura con la cuenta prevista y mantener el ERP fuera de cualquier migración.
