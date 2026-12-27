# TM Dashboard · Tablado Marquez Estudio Contable

Dashboard impositivo del estudio (PHP 8.3 + MySQL, sin Composer) publicado en **https://clientes.tmestudio.com.ar** (antes tmestudio.wiz.com.ar, que redirige acá).

- **Panel de control**: vencimientos del mes, calendario y seguimiento de presentaciones (quién liquidó cada obligación).
- **Clientes**: ficha con impuestos y vencimientos, facturación (Mis Comprobantes / Aconpy), cuentas tributarias de ARCA, DDJJ de IVA, IIBB ARBA y pagos.
- **Portal del cliente**: resumen impositivo, evolución de facturación y situación fiscal detallada; resumen y reporte en PDF y por mail.
- **Fuentes**: webservices de ARCA, archivos importados y carpetas de Google Drive (DDJJ, VEP, acuses, SCT, aviso de deudas de ARBA, consulta de VEPs).

## Estructura

```
tm-app/        código privado: va FUERA de public_html  (/home/tmestudi/tm-app)
  src/         clases PHP
  assets/      logo para PDF y mails
  bin/         scripts de consola y cron
  sql/         esquema inicial (las tablas nuevas se crean solas)
  config/      config.example.php  → config.php sólo en el servidor
  private/     master.key sólo en el servidor
public_html/   parte web (/home/tmestudi/public_html/clientes.tmestudio.com.ar)
```

`tm-app/config/config.php` y `tm-app/private/master.key` **nunca** se suben al repo (ver `.gitignore`).

## Publicar en cPanel con Git

**Primera vez** (el servidor ya tiene config.php y master.key):

1. cPanel › **Git Version Control** › **Crear** › *Clonar un repositorio*.
2. URL: `git@github.com:diegomarquez1979-wq/tablero.tmestudio.wiz.com.ar.git` (repo privado: necesita una clave de despliegue, ver abajo).
3. Ruta del repositorio: `repositories/tablero.tmestudio.wiz.com.ar` (fuera de `public_html`).
4. **Administrar** › **Extraer o implementar** › **Implementar confirmación HEAD**.

**Cada actualización**: Administrar › Extraer o implementar › **Actualizar desde remoto** y después **Implementar confirmación HEAD**.

`.cpanel.yml` copia `tm-app` y `public_html` a su lugar, no toca la configuración y borra `instalar.php`.

**Repo privado**: en cPanel › *SSH Access* generá una clave, copiá la pública en GitHub › repo › *Settings* › *Deploy keys* (sólo lectura) y cloná con la URL SSH (`git@github.com:diegomarquez1979-wq/tablero.tmestudio.wiz.com.ar.git`).

## Instalación desde cero

Ver `LEEME-INSTALAR.txt`.
