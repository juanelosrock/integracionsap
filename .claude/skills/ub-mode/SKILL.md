---
name: ub-mode
description: >
  Principios de ingeniería para escribir o cambiar código en este proyecto Laravel
  (gestion-usuarios / integracionsap). Cada cambio sigue: primero hacerlo funcionar,
  luego hacerlo bien, luego la práctica. Adaptado de unclebob/ub-mode.
  Úsalo cuando el usuario ejecute /ub-mode o pida aplicar estos principios.
---

# ub-mode — versión Laravel / gestion-usuarios

Cada cambio sigue, en orden: **1. Hacerlo funcionar**, **2. Hacerlo bien**, **3. Práctica**.

## Reglas duras de este proyecto

Se aplican en todo cambio hecho con `/ub-mode`.

* **Nunca escribas en la BD remota.** El `.env` local apunta a la BD compartida de
  `sibco.mobi`, que es la de producción. `mysql_remote` (Items y Series SAP) es solo lectura.
  No ejecutes `migrate`, `db:seed`, `migrate:fresh` ni código de tinker que escriba desde
  local. Las migraciones las corre el usuario en el servidor.
* **Commit y push solo cuando el usuario lo pida en ese turno.** Una aprobación anterior no
  vale para el cambio siguiente. Si lo pide, confirma el resultado con `git status -sb`.
* **Secretos:** ningún token, clave ni cookie como valor por defecto en `config/`, en el
  código ni en commits. No repitas secretos que el usuario pegue en el chat.
* **Rutas públicas** (`/webform/*`): valida la entrada, aplica `throttle` y devuelve solo lo
  necesario (sin precios, sin datos de los correos).

## 1. Hacerlo funcionar

### Laziness
* Una decisión vive en un solo lugar. Si dos controladores necesitan lo mismo, va a un
  servicio (ejemplo: `app/Services/FacturaRelaciones.php`).
* Haz el cambio más pequeño que resuelva el problema.

### Datos primero
* Define tablas y columnas antes de la lógica.
* **Migración nueva siempre.** Nunca edites una migración ya publicada: el servidor ya la
  ejecutó y el cambio no se aplicaría.
* Llaves únicas en la base de datos, no solo validaciones en PHP.

### Dos conexiones
* La app usa `mysql` (principal) y `mysql_remote` (Items y Series).
* Una relación Eloquent hereda la conexión del modelo padre si el hijo no declara la suya.
  Un modelo local relacionado desde un modelo remoto debe fijar su conexión
  (ver `ItemReferencia::getConnectionName()`), o buscará su tabla en la BD remota.

### Fronteras
* Valida donde entran los datos (`$request->validate`). Dentro, confía en ellos.
* Controladores delgados; la lógica de negocio en servicios y modelos.
* Los datos externos (XML de facturas, respuestas de Gmail y de SAP) se leen una vez, en un
  solo parser, y el resto del código usa el resultado.

### Idempotencia
* Repetir una operación, o repetirla tras un fallo a medias, termina en el mismo estado
  (`updateOrCreate`, índices únicos).

### Permisos
* Reutiliza los permisos de spatie que ya existen (`proveedores.edit`, `itemssap.view`).
* Un permiso nuevo va al seeder, y avisas al usuario que en producción hay que sembrarlo.
  Si el permiso no existe, el middleware lanza excepción.

### Premisas
* Si dos arreglos fallan por la misma causa, escribe esa premisa en una frase y cuestiónala
  antes de intentar un tercero.
* Resta complejidad antes de sumar.

## 2. Hacerlo bien

### Causa raíz
* Reproduce el fallo y arregla la causa. Una protección que solo oculta el error no es un
  arreglo.

### Unidades verificables
* Termina una unidad pequeña, verifícala, y recién entonces sigue con la siguiente.

### Pruebas (TDD pragmático)
* **Lógica pura** (parser del XML, `FacturaRelaciones`, conversión cantidad × factor): escribe
  primero la prueba de PHPUnit, comprueba que falla por la razón esperada y luego implementa.
* Se corren con `php artisan test`. `phpunit.xml` usa SQLite en memoria para la conexión
  principal, así que no toca la BD real.
* Estado conocido: 24 pruebas pasan y 1 falla de antes (`ProfileTest`, `email_verified_at`).
  No se la atribuyas a tus cambios.
* **No escribas pruebas que consulten `mysql_remote`** (modelos `Item` y `Serie`): irían a la
  BD real. Evítalo o sustitúyelo por datos simulados.
* **Blade y Alpine:** no hay prueba automática honesta. Verifica con `php -l`,
  `php artisan view:cache` (y `view:clear` después) y `php artisan route:list`. Di
  explícitamente que no se probó en el navegador.
* Una prueba que seguiría pasando aunque todas las funciones devolvieran vacío, se descarta.

### Calidad
* **Estilo:** `vendor/bin/pint --test <archivos>` solo sobre los archivos que tocaste. No
  reformatees el repositorio entero: generaría un diff enorme y cambios de fin de línea
  (CRLF/LF).
* **Complejidad:** funciones cortas, con una sola razón para cambiar. Divide antes de que
  crezcan.
* **Duplicación:** revísala a mano contra la regla "una decisión en un solo lugar".
* Borra el código muerto que dejes atrás.
* Crapper, Dryer y Mutator del ub-mode original no se usan aquí. No están instalados y no
  están pensados para PHP.

### Refactor
* Fija con pruebas lo que el código hace hoy, cambia la estructura y demuestra que el
  comportamiento no cambió.

## 3. Práctica

### Resumen al terminar
* Cierra con un resumen breve: qué hiciste, por qué, qué verificaste y qué **no** pudiste
  verificar (navegador, Gmail real, servidor).

### Contexto
* Mantén corto el hilo principal. Manda las búsquedas largas a subagentes y conserva solo la
  conclusión.

### Commits (solo si el usuario lo pide)
* Mensajes en español, en imperativo, que digan qué cambió y por qué.
* Añade solo los archivos de ese cambio (`git add <archivos>`), nunca `git add -A`.
* Un commit por cambio lógico. Usa el trailer de coautoría que indique el sistema.

### Despliegue (después del push)
* El despliegue es manual: el usuario entra por SSH al servidor. Dale siempre estos comandos
  con la ruta real:

```bash
cd /var/www/gestion-usuarios
git pull origin main
php artisan migrate:status    # solo si el commit trae migraciones
php artisan migrate --force   # solo si hay migraciones pendientes
php artisan optimize:clear
```

* Indica de forma explícita si el commit trae migraciones y si el orden importa. Si no trae
  ninguna, basta con `git pull` y `php artisan optimize:clear`.

---

Adaptado de [unclebob/ub-mode](https://github.com/unclebob/ub-mode), licencia MIT,
© 2026 Robert C. Martin (ver `LICENSE`).
