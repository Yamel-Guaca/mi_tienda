# Manual Técnico y Arquitectura del Sistema

**Proyecto:** Plataforma E-Commerce y Punto de Venta (POS) — *Plásticos y Desechables Fress-Bolsa*
**Ubicación Operativa:** Soacha, Cundinamarca (Sedes: Danubio y Veredita)
**Stack Tecnológico:** PHP 8.x (Strict Types) · MySQL / MariaDB (InnoDB, UTF8MB4) · HTML5 / CSS3 / Vanilla JS · Pasarela Wompi Colombia

---

## 1. Arquitectura General y Estructura de Directorios

El sistema opera bajo una arquitectura monolítica modular desacoplada por capas de acceso, compartiendo una única base de datos transaccional entre el **Punto de Venta físico (POS)**, el **Módulo Contable Consolidado** y la **Tienda Virtual**.

```text
mi_tienda/ (o raíz public_html/)
├── admin/                          # Panel administrativo, POS, caja, inventario, contabilidad y pedidos web
│   ├── cierre_corresponsal.php     # Registro diario de recaudo y movimientos de corresponsal
│   ├── gastos_administrativos.php  # Gastos locales por sede y gastos globales/compartidos
│   ├── manual.php                  # Manual operativo y capacitación en video por rol
│   ├── pedidos_web.php             # Gestión logística y estado de órdenes e-commerce
│   ├── permisos.php                # Control granular de acceso por módulo
│   ├── pos.php                     # Terminal de venta táctil y facturación física
│   ├── reporte_mensual_integral.php# Consolidado mensual tipo Excel (automático + manuales)
│   ├── reportes_ganancias.php      # Cálculo de utilidad por producto con costo congelado + IVA
│   └── usuarios.php                # Gestión de empleados (regla de perfil único)
├── docs/                           # Documentación técnica interna (protegida por .htaccess)
│   ├── .htaccess                   # Bloqueo HTTP 403 (Require all denied)
│   └── MANUAL_TECNICO.md           # Este documento
├── includes/                       # Núcleo compartido, configuración y seguridad
│   ├── .htaccess                   # Bloqueo HTTP 403 (Require all denied)
│   ├── auth_functions.php          # Control de sesiones, roles (1..6), módulos y permisos
│   ├── db.php                      # Singleton de conexión PDO (ERRMODE_EXCEPTION)
│   ├── footer_web.php              # Pie de página institucional de la tienda pública
│   └── wompi_config.php            # Credenciales, ambiente (sandbox/production) y secreto SHA256
├── public/                         # Capa pública accesible por clientes finales
│   ├── carrito.php                 # Carrito en localStorage, cálculo de envío y checkout
│   ├── catalogo.php                # Vitrina virtual, filtros, escalas de precio y carrusel
│   ├── politicas.php               # Políticas legales (Ley 1480 y Ley 1581 Habeas Data)
│   ├── process_order.php           # Endpoint JSON: validación server-side y creación de orden
│   ├── register.php                # Registro seguro de clientes web (aislado de roles admin)
│   └── wompi_webhook.php           # Endpoint receptor de eventos asíncronos de Wompi
└── uploads/                        # Recursos multimedia estáticos
    ├── .htaccess                   # Bloqueo de ejecución de scripts PHP
    ├── banners/                    # Imágenes promocionales del carrusel (1200x340 px)
    └── products/                   # Fotografías de productos (principal y galería)
2. Convenciones de Rutas y Entorno ($basePath)
Portabilidad Local / Producción: El proyecto debe funcionar tanto en subcarpeta local (/mi_tienda/public/catalogo.php) como en raíz de dominio (https://dominio.com/public/catalogo.php).

Cálculo dinámico: Nunca quemar rutas absolutas tipo /mi_tienda/... en HTML, JS o redirecciones. Calcular $basePath a partir de $_SERVER['SCRIPT_NAME'] para resolver rutas hacia uploads/, admin/ y public/.

Zona Horaria y Moneda: Todas las operaciones de fecha/hora en PHP y MySQL deben ejecutarse en America/Bogota (UTC-5) y los montos en pesos colombianos (COP) sin decimales en interfaz, pero almacenados como DECIMAL(12,2) o DECIMAL(14,2) en base de datos.

3. Esquema de Base de Datos y Reglas de Integridad
Motor InnoDB, cotejamiento utf8mb4_unicode_ci.

3.1. Catálogo, Escalas Mayoristas e Inventario
products: Maestro de artículos (active = 1 vigente, visible_web = 1 visible en catálogo, price / price_unit precio base, cost_initial, packaging_qty, has_inner_units, inner_unit_qty, iva_percent).

product_prices: Presentaciones mayoristas vinculadas a product_id (ej. Paquete x 50, Paca x 10, Caja x 1.000). Define unit_level, quantity, iva_percent y envía tier_id al carrito.

product_images: Galería por producto (product_id, filename, is_main = 1 define la portada).

web_categories y web_category_products: Clasificación exclusiva de la tienda virtual sin alterar categories / subcategories.

web_banners: Carrusel principal (1200 x 340 px), ordenado por sort_order ASC donde active = 1.

inventory: Stock físico por sucursal (product_id, branch_id, quantity).

Sedes activas: branch_id = 1 (Danubio), branch_id = 2 (Veredita).

Regla de disponibilidad web: El catálogo suma SUM(quantity) de las sedes habilitadas. Si el resultado es <= 0, se marca como Agotado y se bloquea la compra.

3.2. Órdenes E-Commerce y POS
orders: Cabecera de pedidos físicos y virtuales.

branch_id: Se asigna 2 si delivery_method === 'pickup_veredita'; en cualquier otro caso (pickup_danubio, delivery_soacha, delivery_bogota) se asigna 1 (Danubio).

delivery_method: 'pickup_danubio' | 'pickup_veredita' | 'delivery_soacha' | 'delivery_bogota'.

subtotal, shipping_cost, total (DECIMAL(12,2)): Valores recalculados en backend.

status: 'pendiente' → 'pagado' | 'rechazado' | 'anulado' | 'cancelado'.

fulfillment_status: 'pendiente' → 'preparando' → 'enviado' → 'entregado'.

wompi_reference, wompi_transaction_id, wompi_link_id: Trazabilidad definitiva devuelta por Wompi.

order_items: Detalle inmutable de la compra (order_id, product_id, tier_id, unit_label, product_name, quantity, unit_price, total_cost, subtotal).

3.3. Contabilidad, Gastos, Corresponsal y Ajustes Manuales
gastos: Registro de egresos diarios (fecha, valor, descripcion, tipo, branch_id, anulado).

tipo = 'local' con branch_id asignado: Gastos propios de Danubio o Veredita.

tipo = 'administrativo' con branch_id IS NULL: Gastos compartidos o globales (oficina central, vehículo, impuestos/cámara de comercio) que se contabilizan en la vista consolidada.

purchases: Compras a proveedores (purchase_date, total_amount, provider_name, invoice_number, branch_id).

corresponsal_closures: Cierres diarios de corresponsal bancario (closure_date, branch_id, recaudo).

monthly_manual_adjustments: Almacena los ingresos mensuales editables manualmente desde admin/reporte_mensual_integral.php:

month_year (VARCHAR(7), formato YYYY-MM).

branch_id (INT, 0 = Consolidado / Global).

bemovil (DECIMAL(14,2)).

recaudo_bancolombia (DECIMAL(14,2)).

updated_by (INT NULL), updated_at (TIMESTAMP).

Clave única compuesta: UNIQUE KEY uniq_month_branch (month_year, branch_id) para permitir INSERT ... ON DUPLICATE KEY UPDATE.

3.4. Control de Acceso, Roles y Capacitación
users & roles:

Roles internos (1 a 6): 1 Admin Principal, 2 Supervisor, 3 Cajero POS, 4 Bodega, 5 Domiciliario, 6 Contador.

Rol externo (Cliente Web): Creado únicamente desde public/register.php. require_role() bloquea cualquier acceso hacia /admin/.

training_videos: Repositorio de tutoriales embebidos de YouTube (youtube_id, target_audience: 'todos', 'pos', 'bodega', 'web', 'admin').

4. Arquitectura Contable Multi-Sucursal (Modelo Híbrido)
El sistema implementa un modelo híbrido en admin/reporte_mensual_integral.php para operar los 2 locales sin duplicar datos:

Filtro de vista:

branch_id = 0 (Consolidado): Suma ventas, gastos locales + administrativos globales, compras y corresponsal de ambos locales.

branch_id = 1 o 2 (Individual): Filtra únicamente los movimientos asignados a esa sede.

Fórmula de Utilidad del Sistema: Replica exactamente la lógica de admin/reportes_ganancias.php priorizando oi.total_cost congelado al momento de la venta, o calculándolo dinámicamente desde products / product_prices + iva_percent.

Fórmula de Utilidad Neta Final:

Plaintext
Utilidad Neta Final = (Utilidad Sistema + Bemovil + Recaudo Corresponsal + Recaudo Bancolombia) - Total Gastos Mes
Registro en menú (includes/auth_functions.php): Clave reporte_mensual_integral bajo el área 'Contabilidad y Reportes' con default_roles => [1, 2, 6].

5. Contratos de Endpoints y Flujo Transaccional (Wompi)
Plaintext
[Cliente en public/carrito.php]
       │  1. POST JSON (items, cliente, método entrega)
       ▼
[public/process_order.php]
       │  2. Valida precios y stock en MySQL (server-side)
       │  3. Inserta en `orders` (status = 'pendiente') y `order_items`
       │  4. POST a Wompi API (/v1/payment_links) con llave privada
       ▼
[Pasarela Checkout Wompi] ──(Redirección retorno)──► [public/catalogo.php?order_id=XX]
       │
       │  5. Evento asíncrono server-to-server (transaction.updated)
       ▼
[public/wompi_webhook.php]
       │  6. Valida firma SHA256 (X-Event-Checksum + timestamp + events_secret)
       │  7. Verifica idempotencia (si status ya es 'pagado', detiene ejecución)
       │  8. Inicia transacción PDO (BEGIN):
       │       - UPDATE orders SET status = 'pagado', wompi_transaction_id = ...
       │       - UPDATE inventory SET quantity = GREATEST(0, quantity - qty)
       │     COMMIT
5.1. Creación de Orden (POST public/process_order.php)
Entrada esperada (application/json): Datos del cliente, delivery_method y arreglo items ([{id, tier_id, qty}]).

Reglas obligatorias en servidor (localStorage['cart_v1'] nunca es confiable):

Recalcular precios unitarios consultando products / product_prices en MySQL.

Verificar disponibilidad real en inventory antes de crear la orden.

Calcular envío en backend:

pickup_danubio / pickup_veredita = $0 COP

delivery_soacha = $0 COP si subtotal >= 80000, de lo contrario $5.000 COP

delivery_bogota = $10.000 COP

Rechazar órdenes con total inferior a $1.500 COP (monto mínimo técnico operativo de Wompi).

Crear la orden en estado 'pendiente', solicitar el payment_link a la API de Wompi y responder JSON { "success": true, "checkout_url": "..." }.

5.2. Confirmación Asíncrona (POST public/wompi_webhook.php)
Seguridad: Calcula hash('sha256', ...) concatenando los valores indicados en signature.properties + timestamp + events_secret y lo compara con el header X-Event-Checksum usando hash_equals(). Si falla, responde HTTP 401 Unauthorized.

Idempotencia: Antes de modificar datos, verifica si orders.status === 'pagado'. Si ya fue procesada, responde HTTP 200 sin volver a descontar stock.

Transacción atómica (PDO::beginTransaction): Actualiza orders (status = 'pagado', wompi_transaction_id), descuenta cada ítem de inventory (GREATEST(0, quantity - qty)) en el branch_id correspondiente y ejecuta COMMIT (o ROLLBACK ante cualquier excepción).

6. Seguridad y Protección de Archivos
Contraseñas: Almacenadas exclusivamente con password_hash(..., PASSWORD_DEFAULT) (Bcrypt/Argon2).

Consultas SQL: Uso estricto de PDO con sentencias preparadas (prepare / execute). Prohibido concatenar variables en consultas.

XSS y CSRF: Todo dato renderizado en HTML pasa por htmlspecialchars(..., ENT_QUOTES, 'UTF-8'). Todos los formularios POST en /admin/ validan $_SESSION['csrf_token'] con hash_equals().

Aislamiento de directorios (.htaccess):

includes/.htaccess y docs/.htaccess:

Apache
Options -Indexes
<IfModule mod_authz_core.c>
    Require all denied
</IfModule>
uploads/.htaccess (evita ejecución remota de scripts maliciosos):

Apache
<FilesMatch "\.(php|phtml|php3|php4|php5|php7|phps|sh|pl|py|cgi)$">
    <IfModule mod_authz_core.c>
        Require all denied
    </IfModule>
</FilesMatch>
7. Guía de Despliegue, Respaldos y Escalabilidad
7.1. Variables de Entorno Wompi (includes/wompi_config.php)
Pruebas / QA: 'env' => 'sandbox' con llaves pub_test_... / prv_test_....

Producción: Cambiar a 'env' => 'production' con llaves reales y registrar en el Dashboard de Comercios Wompi (Desarrolladores → Seguimiento de transacciones) la URL HTTPS:
https://tudominio.com/public/wompi_webhook.php (Wompi rechaza webhooks sobre HTTP sin SSL).

PHP
<?php
return [
    'env'           => 'production',
    'public_key'    => 'pub_prod_XXXXXXXXXXXXXXXXXXXXXXXX',
    'private_key'   => 'prv_prod_XXXXXXXXXXXXXXXXXXXXXXXX',
    'events_secret' => 'prod_events_XXXXXXXXXXXXXXXXXXXXX',
    'currency'      => 'COP',
    'redirect_url'  => '[https://tudominio.com/public/catalogo.php](https://tudominio.com/public/catalogo.php)',
];
7.2. Mantenimiento y Respaldos
Base de Datos: Ejecutar mysqldump diario antes del cierre de jornada sobre las tablas críticas (orders, order_items, inventory, invoices, products, users, gastos, purchases, corresponsal_closures, monthly_manual_adjustments).

Auditoría de Logs: Revisar periódicamente error_log de PHP para detectar intentos fallidos de firma en el webhook o errores de conexión.

7.3. Escalabilidad Futura (App Móvil / POS Escritorio)
No duplicar lógica de negocio: Para conectar una aplicación móvil (Capacitor/Android) o cliente de escritorio (PWA/Electron), exponer los flujos de consulta de catálogo, reportes y creación de órdenes como endpoints JSON bajo /api/v1/ con autenticación por token Bearer, reutilizando las mismas reglas de validación de process_order.php e inventory.
```
