# Menú a tu Medida

Menú a tu Medida es un e-commerce gastronómico desarrollado para la materia Portales y Comercio Electrónico. Permite consultar el menú, armar un carrito, confirmar un pedido y pagar en el checkout alojado de Mercado Pago. El comercio administra platos, categorías, imágenes y stock desde un panel protegido.

## Tecnologías y arquitectura

- PHP 8.4.1 o superior con `pdo_mysql`, Composer 2, Laravel 13 y MySQL 8.4.
- Blade, Bootstrap, CSS y JavaScript para la interfaz. Node.js 22.12+ o 24 LTS y npm para compilar con Vite.
- PHPUnit para pruebas funcionales y de concurrencia. La suite general requiere `pdo_sqlite`.

El proyecto usa MVC. Las rutas conectan las solicitudes con los controladores, los modelos Eloquent representan los datos y sus relaciones, y Blade renderiza las pantallas. Los servicios de Mercado Pago crean y concilian las órdenes externas. El navegador nunca recibe el Access Token.

| Carpeta | Contenido |
| --- | --- |
| `routes/` | Rutas web y tareas programadas |
| `app/Http/Controllers/` | Catálogo, autenticación, administración, carrito, checkout y pagos |
| `app/Models/` | Usuarios, platos, categorías, pedidos e ítems |
| `app/Http/` | Servicios de creación y conciliación de Mercado Pago |
| `resources/views/` y `public/` | Vistas Blade y recursos de la tienda |
| `database/` | Migraciones, factories y seeders |
| `tests/` | Pruebas funcionales y de concurrencia |

## Instalar desde una copia nueva

1. Creá una base MySQL vacía para esta instalación y una cuenta con permisos solo sobre esa base. Usá un entorno local o de demostración separado para las pruebas.
2. Instalá las dependencias y creá el archivo de entorno. En PowerShell:

   ```powershell
   composer install
   composer check-platform-reqs
   Copy-Item .env.example .env
   npm ci
   npm run build
   ```

3. Configurá `.env` antes de migrar. La plantilla arranca con SQLite, así que hay que seleccionar MySQL explícitamente. Reemplazá los valores de ejemplo y guardá la contraseña de MySQL solo en tu archivo local.

   ```dotenv
   APP_URL=http://menuatumedida-laravel.test
   DB_CONNECTION=mysql
   DB_HOST=127.0.0.1
   DB_PORT=3306
   DB_DATABASE=menuatumedida_local
   DB_USERNAME=usuario_local
   DB_PASSWORD=
   MP_TEST_CHECKOUT_ENABLED=false
   ```

4. Generá la clave de aplicación, aplicá las migraciones, cargá el catálogo y prepará el almacenamiento de imágenes públicas.

   ```powershell
   php artisan key:generate --no-interaction
   php artisan migrate --no-interaction
   php artisan db:seed --class=MenuSeeder --no-interaction
   php artisan storage:link --no-interaction
   php artisan app:create-admin-user
   ```

   El último comando solicita los datos del administrador de forma interactiva. Los platos del seeder arrancan con stock cero. Ingresá al panel en `/admin/login` y cargá stock en un plato antes de probar el carrito. La compradora se registra desde la portada.

5. Abrí el sitio en Laravel Herd con la URL local de la instalación. Si usás otro servidor web local, configurá su raíz pública en `public/` y ajustá `APP_URL` a la dirección que uses.

## Funcionalidades

| Comprador | Administrador |
| --- | --- |
| Consultar menú, categorías y detalles de los platos | Gestionar platos, precios, stock, imágenes y disponibilidad |
| Registrarse, iniciar sesión y editar el perfil | Crear, editar y eliminar categorías |
| Agregar productos al carrito, editar cantidades y revisar el total | Acceder a un panel separado protegido por rol |
| Confirmar pedidos y consultar sus estados | Cargar stock para una demostración |

El carrito guarda la selección en sesión. El checkout vuelve a validar las cantidades, los precios y la disponibilidad del servidor. Al confirmar, guarda el pedido y sus ítems en una transacción y reserva el stock durante **15 minutos**. La reserva reduce la disponibilidad para otros compradores. El stock físico se descuenta al verificar la acreditación. Vencer o cancelar una reserva impaga libera disponibilidad.

## Mercado Pago Checkout Pro vía Orders API

El checkout está desactivado por defecto. Para una demostración autorizada, usá exclusivamente las credenciales de **Prueba** de la aplicación de Mercado Pago:

- `APP_URL` debe ser la URL HTTPS pública de esa instalación de demo. De ahí salen las URLs de retorno.
- Guardá el Access Token en `MP_TEST_ACCESS_TOKEN` y el secreto de notificaciones en `MP_WEBHOOK_SECRET`, solo en el `.env` local. El flujo de redirección alojado usa el Access Token en el servidor.
- En Mercado Pago Developers, configurá el evento **Order** del entorno Prueba hacia la URL pública de la demo, seguida de `/mercadopago/webhook`.
- Dejá un único scheduler activo desde la carpeta de la demo con `php artisan schedule:work --no-interaction`. Ejecuta `orders:expire` y `orders:reconcile-mercadopago`.
- Activá `MP_TEST_CHECKOUT_ENABLED=true` solo durante una prueba controlada. Una vez conciliado el resultado y sin intentos pendientes, volvé a `false`.

La aplicación crea la orden externa con `POST /v1/orders` y vincula su referencia con el pedido local. Usa una clave de idempotencia por intento y reutiliza el enlace alojado si ya se guardó. El retorno del navegador muestra el pedido. El webhook verifica la firma y la conciliación confirma el estado, la moneda y el importe por API. Una acreditación repetida no vuelve a descontar stock.

No se versionan `.env`, tokens, secretos, datos de tarjetas, bases privadas ni registros de la demo.

## Pruebas y demostración

La suite general usa SQLite en memoria. Las pruebas de concurrencia requieren un MySQL separado, con un esquema cuyo nombre empiece por `stage5_test_`, migrado y accesible solo con credenciales de prueba.

```powershell
php artisan test --no-interaction
php artisan test --no-interaction --filter=MySqlCheckoutConcurrencyTest
```

Para el segundo comando, configurá las variables `DB_*` del proceso de prueba hacia el MySQL aislado. Verificá el nombre del esquema y los permisos antes de migrar. Nunca apuntes esas pruebas a la base principal ni a la demo. Los escenarios automáticos de pagos usan respuestas simuladas.

**Instalación y concurrencia verificadas.** En una copia limpia se usaron PHP 8.5.12, Composer 2.8.12, Node.js 24.18.0, npm 11.16.0 y MySQL 8.4.9. Se instalaron las dependencias desde sus lockfiles, se compiló Vite y se aplicaron las 12 migraciones. `MenuSeeder` cargó 4 categorías y 16 platos. La prueba de instalación aprobó 54 aserciones y los 3 casos MySQL aprobaron 21.

**Suite general.** En SQLite en memoria pasaron 121 casos con 680 aserciones. Los 3 casos específicos de MySQL se omitieron en esa corrida y pasaron por separado en la instancia aislada.

**Evidencia en Mercado Pago, modo Prueba.** Los pedidos de demo **#5 y #6** registraron una transacción acreditada cada uno, por **$13.900 ARS** y **1 Pancakes** por pedido. Ambos pasaron a `paid`. El stock bajó de 10 a 8 en total y no quedaron reservas ni intentos pendientes. El registro local no permite confirmar cuál de las dos vías disparó la conciliación del #5. Los intentos previos cancelados se conservaron como historial.

**Recorrido para la defensa.** Mostrá el catálogo y el detalle de un plato, iniciá sesión como compradora, agregá una unidad y revisá el total en el checkout. Mostrá cómo el panel administra el stock. Para explicar la pasarela, usá la evidencia de los pedidos #5 y #6 con el checkout desactivado. Una nueva demostración de pago requiere habilitar temporalmente el modo Prueba y realizar manualmente una compra con tarjeta ficticia.
