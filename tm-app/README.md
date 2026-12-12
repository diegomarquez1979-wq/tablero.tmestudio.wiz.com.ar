# TM Estudio · Dashboard impositivo (PHP)

Dashboard interno del estudio con el estado de cada cliente ante ARCA:

| Módulo | Fuente | Estado |
|---|---|---|
| Domicilio Fiscal Electrónico | WS oficial `veconsumerws` (Ventanilla Electrónica) | **Fase 1 – incluido** |
| Cuentas Tributarias (SCT) | Robot de portal con clave fiscal del estudio | Fase 2 – tablas y pantallas listas |
| Portal IVA (solo lectura) | Robot de portal con clave fiscal del estudio | Fase 2 – tablas y pantallas listas |

Requisitos: PHP 8.1+ con `curl`, `openssl`, `pdo_mysql`, `dom`, `mbstring`. No necesita `ext-soap` ni Composer.

## Estructura

```
config/   config.php (no versionar)
sql/      schema.sql
src/      Db, Crypto (OpenSSL AES-256-GCM), Soap (cURL), Wsaa, Ventanilla, Auth
bin/      scripts de consola y cron
public/   única carpeta expuesta por el servidor web
```

## Puesta en marcha (homologación)

1. **Base**: crear la base `tm_dashboard` y correr `sql/schema.sql`.
2. **Config**: `cp config/config.example.php config/config.php` y completar DB y `cuit_estudio`.
3. **Clave maestra** (una sola vez, fuera del webroot y del backup de la base):
   `php bin/generar_clave_maestra.php /etc/tm-dashboard/master.key`
4. **Certificado de homologación**: generar CSR, obtener el `.crt` en **WSASS** (clave fiscal) y asociarlo al servicio
   `veconsumerws`. Después:
   `php bin/cargar_credencial.php certificado_arca homologacion estudio.crt estudio.key`
   (el `.key` queda cifrado en la base; borrar el archivo).
5. **Usuarios**: `php bin/crear_usuario.php vos@estudio.com "Tu Nombre" admin`
6. **Clientes**: cargar en la tabla `clientes` (CUIT + razón social + responsable).
7. **Probar**: `php bin/sync_dfe.php` y abrir `public/index.php`.

## Pasar a producción

- Certificado de producción en **Administración de Certificados Digitales**, y en **Administrador de Relaciones**
  asociar el servicio "Consumir comunicaciones de Ventanilla Electrónica" al certificado.
- **Cada cliente** delega ese servicio en la CUIT del estudio (Administrador de Relaciones del cliente → Nueva relación).
  Si un cliente no delegó, el WS devuelve error 105 y el dashboard lo muestra en rojo.
- `config.php` → `'ambiente' => 'produccion'` y cargar la credencial con `produccion`.
- Cron: `15 8,13,18 * * 1-5 php /ruta/bin/sync_dfe.php >> /var/log/tm-dfe.log 2>&1`

## Decisiones importantes

- **Listar no es leer.** El proceso automático solo usa `consultarComunicaciones` (lista). Traer el texto completo
  (`consumirComunicacion`) es una acción manual con confirmación, porque puede dejar la comunicación como leída en ARCA.
  Validar en homologación qué estado queda después de consumir.
- **Credenciales del estudio, no de los clientes.** Los clientes delegan en la CUIT del estudio; la base solo guarda
  el certificado, la clave fiscal y la CIT del estudio, cifrados con AES-256-GCM (OpenSSL). La clave maestra vive en un archivo
  aparte con permisos 0400: un backup robado de la base no expone nada.
- **Límites del WS**: rangos de hasta 31 días, comunicaciones de hasta 360 días, 500 resultados por página como máximo.
- Adjuntos (MTOM) no se descargan en esta versión.

## Fase 2: robot para SCT y Portal IVA

ARCA no ofrece webservice para estas dos cosas, así que hay que automatizar el sitio. Esos portales usan mucho
JavaScript, y PHP con cURL es frágil ahí. Lo recomendado es un **worker chico con Playwright** (Node o Python) que:

1. Lee la clave fiscal del estudio desde `credenciales` (descifrando con la misma clave maestra: formato `"v2" + IV(12) + TAG(16) + cifrado`, AES-256-GCM).
2. Entra al portal, recorre cada cliente como representado y **solo lee**.
3. Escribe en `sct_snapshots` y `portal_iva_periodos`, y registra en `sync_log`.

El dashboard PHP ya muestra esas tablas. Correrlo 1 vez por día fuera de horario pico, con pausas entre clientes.
