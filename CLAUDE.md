# apiGrupoAlba · Backend de Grupo Alba Salud

Antes de hacer cualquier cosa, leer y seguir los estándares comunes de Oridhean Soft (forma de trabajo,
ramas, commits, tickets, UI). Acá va solo lo propio de este repo.

@oridhean-standards/CLAUDE.md

Si la carpeta `oridhean-standards/` está vacía: `git submodule update --init`. Para traer la última
versión del estándar: `git submodule update --remote`.

## Stack

Laravel 9 (PHP ^8.0; en el servidor corre PHP 8.2). MySQL. Frontend en el repo `frontGrupoAlbaSalud`.

## Ramas y deploy

- Flujo común: `<nombre>-dev` → `pre-produccion` → `main` (ver `oridhean-standards/equipo/forma-de-trabajo.md`).
- **El push a `main` despliega dos sistemas a la vez**: Alba (`apis/apigrupoalbasalud`) y OSV
  (`apis/apiosvsalud`) en Hostinger, con el mismo código (`.github/workflows/deploy.yml`). Un cambio
  en este repo impacta en los dos.
- El deploy hace backup del código en el servidor, sube con `rsync` (sin `vendor/`, `storage/`,
  `public/` ni `.env`) y limpia y regenera cachés de Laravel. **No corre migraciones**: si un cambio
  trae migración o DDL, hay que correrla a mano en producción y avisarlo en la subida.
- Seguir el deploy con `gh run list -b main -L 1`.

## Entorno local

- `.env` local: base `db_alba` en el MySQL de Laragon (`127.0.0.1:3306`, usuario `root`).
- PHP local: el de Laragon (`C:\laragon\bin\php\php-8.3.30-Win32-vs16-x64\php.exe`); `php` no está en el PATH de Git Bash.
- Hay una segunda conexión, `mysql_soporte` (variables `DB_SECOND_*`).
- **No correr `php artisan migrate` a ciegas.** En producción varios cambios de base se aplicaron a mano y
  no figuran en la tabla `migrations` (al 2026-12-11, 12 migraciones "Pending" cuyas tablas y columnas ya
  existen). Antes de migrar, verificar qué crea cada pendiente; para una migración nueva, correr solo esa
  con `--path` o entregar el DDL.
- Copia local de producción: `mysqldump --single-transaction` por SSH (ver acceso en el hPanel de Hostinger,
  Avanzado → Acceso SSH) y carga en `db_alba` quitando los `DEFINER`.
- No hay acceso SSH a Hostinger desde las máquinas de los devs; la clave del deploy está solo en los
  secretos de GitHub.
