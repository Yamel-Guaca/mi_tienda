<?php
/**
 * =====================================================================================
 * MANUAL INTERACTIVO DE USUARIO Y OPERACIÓN EN CAJA (admin/manual.php)
 * =====================================================================================
 */

ini_set('display_errors', 0);
ini_set('display_startup_errors', 0);
error_reporting(E_ALL);

require_once __DIR__ . '/../includes/auth_functions.php';

// Administradores (1), Supervisores (2) y Cajeros (3) pueden consultar el manual
require_role([1, 2, 3]);

if (session_status() === PHP_SESSION_NONE) {
    session_start();
}

header('X-Frame-Options: SAMEORIGIN');
header('X-Content-Type-Options: nosniff');
header('Referrer-Policy: same-origin');
header('Permissions-Policy: geolocation=(), microphone=(), camera=()');

$user_name = $_SESSION['user']['name'] ?? $_SESSION['user_name'] ?? 'Usuario';
$user_role = (int)($_SESSION['user']['role_id'] ?? $_SESSION['role_id'] ?? 3);
$is_admin  = ($user_role === 1);
?>
<!DOCTYPE html>
<html lang="es">
<head>
    <meta charset="UTF-8">
    <meta name="viewport" content="width=device-width, initial-scale=1.0">
    <title>Manual de Cajeros y Guía de Operación</title>
    <style>
        :root {
            --primary: #2563eb;
            --primary-hover: #1d4ed8;
            --success: #16a34a;
            --warning: #d97706;
            --danger: #dc2626;
            --dark: #1e293b;
            --light-bg: #f8fafc;
            --border: #e2e8f0;
        }

        body {
            font-family: system-ui, -apple-system, sans-serif;
            background-color: #f1f5f9;
            color: #334155;
            margin: 0;
            padding: 0;
        }

        header {
            background: #0f172a;
            color: #fff;
            padding: 16px 24px;
            display: flex;
            justify-content: space-between;
            align-items: center;
            box-shadow: 0 4px 6px -1px rgba(0, 0, 0, 0.1);
            flex-wrap: wrap;
            gap: 12px;
        }

        header h1 {
            margin: 0;
            font-size: 20px;
            display: flex;
            align-items: center;
            gap: 10px;
        }

        .header-actions {
            display: flex;
            gap: 10px;
            align-items: center;
            flex-wrap: wrap;
        }

        .back-btn {
            background: var(--primary);
            color: #fff;
            text-decoration: none;
            padding: 8px 16px;
            border-radius: 6px;
            font-weight: 600;
            font-size: 14px;
            transition: background 0.2s;
        }

        .back-btn:hover {
            background: var(--primary-hover);
        }

        .back-btn.secondary {
            background: #334155;
        }

        .back-btn.secondary:hover {
            background: #475569;
        }

        .container {
            max-width: 1200px;
            margin: 30px auto;
            padding: 0 20px 40px 20px;
        }

        .hero {
            background: #fff;
            padding: 25px;
            border-radius: 12px;
            box-shadow: 0 2px 8px rgba(0,0,0,0.05);
            margin-bottom: 25px;
            border-left: 5px solid var(--primary);
        }

        .hero h2 {
            margin-top: 0;
            color: var(--dark);
        }

        .hero p {
            margin-bottom: 0;
            color: #64748b;
            line-height: 1.6;
        }

        .search-bar {
            margin-bottom: 25px;
        }

        .search-bar input {
            width: 100%;
            padding: 14px 18px;
            border-radius: 8px;
            border: 1px solid var(--border);
            font-size: 15px;
            box-sizing: border-box;
            outline: none;
            box-shadow: 0 2px 4px rgba(0,0,0,0.02);
        }

        .search-bar input:focus {
            border-color: var(--primary);
            box-shadow: 0 0 0 3px rgba(37, 99, 235, 0.15);
        }

        .modules-grid {
            display: grid;
            grid-template-columns: repeat(auto-fit, minmax(320px, 1fr));
            gap: 20px;
        }

        .card {
            background: #fff;
            border-radius: 10px;
            border: 1px solid var(--border);
            padding: 20px;
            display: flex;
            flex-direction: column;
            justify-content: space-between;
            transition: transform 0.2s, box-shadow 0.2s;
            position: relative;
        }

        .card:hover {
            transform: translateY(-3px);
            box-shadow: 0 10px 15px -3px rgba(0, 0, 0, 0.1);
        }

        .card-badge {
            position: absolute;
            top: 14px;
            right: 14px;
            font-size: 11px;
            font-weight: 700;
            padding: 3px 8px;
            border-radius: 12px;
            text-transform: uppercase;
        }

        .badge-new {
            background: #dcfce7;
            color: #166534;
        }

        .badge-updated {
            background: #dbeafe;
            color: #1e40af;
        }

        .card-header {
            display: flex;
            align-items: center;
            gap: 12px;
            margin-bottom: 12px;
        }

        .card-icon {
            font-size: 28px;
            background: #eff6ff;
            padding: 10px;
            border-radius: 8px;
            display: flex;
            align-items: center;
            justify-content: center;
            width: 48px;
            height: 48px;
            flex-shrink: 0;
        }

        .card-title {
            font-size: 18px;
            font-weight: 700;
            color: var(--dark);
            margin: 0;
            padding-right: 65px;
        }

        .card-desc {
            font-size: 14px;
            color: #64748b;
            line-height: 1.5;
            margin-bottom: 20px;
        }

        .btn-open {
            background: var(--primary);
            color: #fff;
            border: none;
            padding: 10px 16px;
            border-radius: 6px;
            font-size: 14px;
            font-weight: 600;
            cursor: pointer;
            width: 100%;
            transition: background 0.2s;
            display: flex;
            justify-content: center;
            align-items: center;
            gap: 8px;
        }

        .btn-open:hover {
            background: var(--primary-hover);
        }

        .modal-overlay {
            position: fixed;
            top: 0;
            left: 0;
            right: 0;
            bottom: 0;
            background: rgba(15, 23, 42, 0.6);
            display: none;
            justify-content: center;
            align-items: center;
            z-index: 1000;
            padding: 20px;
            backdrop-filter: blur(2px);
        }

        .modal-content {
            background: #fff;
            border-radius: 12px;
            max-width: 780px;
            width: 100%;
            max-height: 85vh;
            overflow-y: auto;
            box-shadow: 0 20px 25px -5px rgba(0, 0, 0, 0.2);
            animation: fadeIn 0.2s ease-out;
        }

        @keyframes fadeIn {
            from { opacity: 0; transform: scale(0.97); }
            to { opacity: 1; transform: scale(1); }
        }

        .modal-header {
            padding: 20px 25px;
            border-bottom: 1px solid var(--border);
            display: flex;
            justify-content: space-between;
            align-items: center;
            position: sticky;
            top: 0;
            background: #fff;
            z-index: 10;
        }

        .modal-header h3 {
            margin: 0;
            font-size: 20px;
            color: var(--dark);
            display: flex;
            align-items: center;
            gap: 10px;
        }

        .modal-close {
            background: none;
            border: none;
            font-size: 24px;
            cursor: pointer;
            color: #94a3b8;
            padding: 0;
            line-height: 1;
        }

        .modal-close:hover {
            color: #334155;
        }

        .modal-body {
            padding: 25px;
            line-height: 1.7;
            color: #334155;
        }

        .step-list {
            padding-left: 20px;
            margin-bottom: 20px;
        }

        .step-list li {
            margin-bottom: 12px;
        }

        .step-list strong {
            color: var(--dark);
        }

        .tip-box {
            background: #eff6ff;
            border-left: 4px solid var(--primary);
            padding: 12px 16px;
            border-radius: 0 6px 6px 0;
            margin: 15px 0;
            font-size: 13px;
            color: #1e40af;
        }

        .success-box {
            background: #f0fdf4;
            border-left: 4px solid var(--success);
            padding: 12px 16px;
            border-radius: 0 6px 6px 0;
            margin: 15px 0;
            font-size: 13px;
            color: #166534;
        }

        .warn-box {
            background: #fef2f2;
            border-left: 4px solid #ef4444;
            padding: 12px 16px;
            border-radius: 0 6px 6px 0;
            margin: 15px 0;
            font-size: 13px;
            color: #991b1b;
        }

        .shortcut-badge {
            background: #e2e8f0;
            color: #334155;
            padding: 2px 6px;
            border-radius: 4px;
            font-family: monospace;
            font-size: 12px;
        }

        .no-results {
            display: none;
            text-align: center;
            background: #fff;
            padding: 30px;
            border-radius: 10px;
            border: 1px solid var(--border);
            color: #64748b;
            grid-column: 1 / -1;
        }
    </style>
</head>
<body>

<header>
    <h1>📖 Guía Rápida para Cajeros y Operación</h1>
    <div class="header-actions">
        <?php if ($is_admin): ?>
            <a href="dashboard.php" class="back-btn secondary">📊 Dashboard</a>
        <?php endif; ?>
        <?php if ($is_admin || $user_role === 3): ?>
            <a href="reporte_transferencias.php" class="back-btn secondary">📲 Reporte Bancario</a>
        <?php endif; ?>
        <a href="invoices_list.php" class="back-btn secondary">📋 Facturas</a>
        <a href="pos.php?mode=tactil" class="back-btn">🛒 Volver al POS</a>
    </div>
</header>

<div class="container">
    <div class="hero">
        <h2>Hola, <?= htmlspecialchars($user_name, ENT_QUOTES, 'UTF-8') ?> 👋</h2>
        <p>Aquí encontrarás los pasos sencillos para atender en caja: cómo registrar ventas, cobrar transferencias individuales o múltiples (Nequi/Bancolombia/DaviPlata), vincular transferencias que llegan tarde, dar vueltos de excedentes en transferencias, anular facturas y hacer tu cierre de turno sin descuadres.</p>
    </div>

    <div class="search-bar">
        <input type="text" id="manualSearch" placeholder="🔍 ¿Qué necesitas hacer? (ej: varias transferencias, vinculacion tardia, vuelto transferencia, pico, anular factura, cierre de caja)..." onkeyup="filterModules()">
    </div>

    <div class="modules-grid">

        <!-- MÓDULO 1: VENTAS Y COBROS EN CAJA -->
        <div class="card" data-keywords="pos ventas caja productos facturacion cobrar efectivo nequi daviplata bancolombia transferencia pago virtual mixto">
            <span class="card-badge badge-new">Importante</span>
            <div>
                <div class="card-header">
                    <div class="card-icon">🛒</div>
                    <h3 class="card-title">Cómo Realizar una Venta</h3>
                </div>
                <p class="card-desc">Paso a paso para buscar productos, armar el pedido del cliente y cobrar en efectivo, transferencia o pagos combinados.</p>
            </div>
            <button class="btn-open" onclick="openModal('modal-pos')">Ver Pasos ➔</button>
        </div>

        <!-- MÓDULO 2: PAGOS VIRTUALES MÚLTIPLES Y EXCEDENTES -->
        <div class="card" data-keywords="transferencia nequi bancolombia daviplata pago virtual varias transferencias abonos multiples vuelto pico excedente demora celular señal tardia vincular 1 hora">
            <span class="card-badge badge-updated">Actualizado</span>
            <div>
                <div class="card-header">
                    <div class="card-icon">📲</div>
                    <h3 class="card-title">Transferencias Múltiples y Vueltos</h3>
                </div>
                <p class="card-desc">Cómo seleccionar una o varias transferencias para una misma factura, vincular transferencias tardías (< 1h) y dar vuelto si transfieren de más.</p>
            </div>
            <button class="btn-open" onclick="openModal('modal-transferencias')">Ver Pasos ➔</button>
        </div>

        <!-- MÓDULO 3: APERTURA Y CIERRE DE CAJA -->
        <div class="card" data-keywords="caja arqueo apertura cierre efectivo billetes monedas dinero reporte descuadre sobrante faltante pico vuelto transferencia">
            <span class="card-badge badge-updated">Actualizado</span>
            <div>
                <div class="card-header">
                    <div class="card-icon">💵</div>
                    <h3 class="card-title">Apertura y Cierre de Caja</h3>
                </div>
                <p class="card-desc">Cómo iniciar tu turno con la base, contar los billetes al cierre y entender cómo se descuentan los vueltos dados por transferencias.</p>
            </div>
            <button class="btn-open" onclick="openModal('modal-caja')">Ver Pasos ➔</button>
        </div>

        <!-- MÓDULO 4: HISTORIAL, ANULACIONES Y AUDITORÍA -->
        <div class="card" data-keywords="anular factura cancelar listado facturas liberar transferencia disponible reporte bancario auditoria">
            <span class="card-badge badge-new">Nuevo</span>
            <div>
                <div class="card-header">
                    <div class="card-icon">📋</div>
                    <h3 class="card-title">Facturas, Anulaciones y Reporte</h3>
                </div>
                <p class="card-desc">Cómo filtrar facturas por método de pago, anular una venta liberando automáticamente sus transferencias y auditar ingresos bancarios.</p>
            </div>
            <button class="btn-open" onclick="openModal('modal-anulaciones')">Ver Pasos ➔</button>
        </div>

        <!-- MÓDULO 5: CREACIÓN DE CLIENTES -->
        <div class="card" data-keywords="clientes cliente crear registrar pos cedula nit consumidor final correo telefono direccion factura">
            <div>
                <div class="card-header">
                    <div class="card-icon">👤</div>
                    <h3 class="card-title">Registrar Datos de Clientes</h3>
                </div>
                <p class="card-desc">Cómo buscar un cliente frecuente o crear uno nuevo con su Cédula o NIT antes de imprimir su factura.</p>
            </div>
            <button class="btn-open" onclick="openModal('modal-clientes')">Ver Pasos ➔</button>
        </div>

        <!-- MÓDULO 6: PRODUCTOS RETIRADOS / CATÁLOGO -->
        <div class="card" data-keywords="producto no aparece buscador catalogo lista negra descontinuado agotado presentacion paquete unidad">
            <div>
                <div class="card-header">
                    <div class="card-icon">🏷️</div>
                    <h3 class="card-title">Búsqueda y Presentaciones</h3>
                </div>
                <p class="card-desc">Cómo elegir entre unidad, paquete o caja al vender, y por qué algunos productos descontinuados ya no salen en el buscador.</p>
            </div>
            <button class="btn-open" onclick="openModal('modal-productos')">Ver Pasos ➔</button>
        </div>

        <!-- MÓDULO 7: COMPRAS Y RECEPCIÓN DE MERCANCÍA -->
        <div class="card" data-keywords="compras proveedores facturas mercancia inventario cajas unidades recibo">
            <div>
                <div class="card-header">
                    <div class="card-icon">📦</div>
                    <h3 class="card-title">Ingreso de Compras</h3>
                </div>
                <p class="card-desc">Cómo registrar las facturas cuando llega pedido de un proveedor para que se sume al inventario y se descuente del efectivo.</p>
            </div>
            <button class="btn-open" onclick="openModal('modal-compras')">Ver Pasos ➔</button>
        </div>

        <!-- MÓDULO 8: IMPRESIÓN DE TIRILLAS -->
        <div class="card" data-keywords="impresion reimpresion tirilla ticket recibo factura soporte gasto anulada remitente vuelto">
            <span class="card-badge badge-updated">Actualizado</span>
            <div>
                <div class="card-header">
                    <div class="card-icon">🖨️</div>
                    <h3 class="card-title">Impresión y Reimpresiones</h3>
                </div>
                <p class="card-desc">Cómo leer el desglose de transferencias y vueltos en la tirilla impresa, reimprimir recibos y reconocer comprobantes anulados.</p>
            </div>
            <button class="btn-open" onclick="openModal('modal-impresion')">Ver Pasos ➔</button>
        </div>

        <div id="noResultsBox" class="no-results">
            No encontramos resultados para tu búsqueda. Prueba buscando con otra palabra (ejemplo: <strong>transferencia</strong>, <strong>vuelto</strong>, <strong>anular</strong> o <strong>cierre</strong>).
        </div>

    </div>
</div>

<!-- ================= MODALES CON EL CONTENIDO DEL MANUAL ================= -->

<!-- MODAL 1: CÓMO REALIZAR UNA VENTA -->
<div id="modal-pos" class="modal-overlay">
    <div class="modal-content">
        <div class="modal-header">
            <h3>🛒 Cómo Realizar una Venta</h3>
            <button class="modal-close" onclick="closeModal('modal-pos')">&times;</button>
        </div>
        <div class="modal-body">
            <ol class="step-list">
                <li><strong>Verifica la apertura:</strong> Antes de atender al primer cliente, asegúrate de haber abierto tu turno en caja.</li>
                <li><strong>Busca los productos:</strong> Escribe el nombre o código en la barra de búsqueda, o pasa el producto por el lector de código de barras.</li>
                <li><strong>Revisa cantidades y presentación:</strong> Confirma si el cliente lleva unidades sueltas, paquetes o cajas completas.</li>
                <li><strong>Asigna el cliente:</strong> Si el cliente no pide factura a su nombre, déjalo como <strong>Consumidor Final</strong>. Si pide sus datos, búscalo o créalo en <strong>"+ Nuevo Cliente"</strong>.</li>
                <li><strong>Elige cómo paga el cliente:</strong>
                    <ul>
                        <li><span class="shortcut-badge">Efectivo</span>: Escribe con cuánto paga el cliente para ver cuánto debes devolverle de cambio.</li>
                        <li><span class="shortcut-badge">Pago Virtual</span>: Abre la lista de transferencias bancarias recibidas en tiempo real para seleccionar una o varias.</li>
                    </ul>
                </li>
                <li><strong>Finaliza la venta:</strong> Presiona <strong>"Confirmar Cobro"</strong> para guardar el pedido, descontar la mercancía del inventario e imprimir el recibo.</li>
            </ol>

            <div class="tip-box">
                💡 <strong>Pagos combinados (Mixtos):</strong> Si un cliente paga una parte por transferencia y completa el resto en efectivo (o viceversa), selecciona primero la transferencia y escribe en el campo de efectivo el saldo restante.
            </div>
        </div>
    </div>
</div>

<!-- MODAL 2: PAGOS CON TRANSFERENCIA MÚLTIPLES Y EXCEDENTES -->
<div id="modal-transferencias" class="modal-overlay">
    <div class="modal-content">
        <div class="modal-header">
            <h3>📲 Transferencias Múltiples, Tardías y Vueltos</h3>
            <button class="modal-close" onclick="closeModal('modal-transferencias')">&times;</button>
        </div>
        <div class="modal-body">
            <h4>1. Cobro con una o varias transferencias (Abonos múltiples)</h4>
            <p>Cuando un cliente (o grupo de clientes) paga una misma factura haciendo <strong>2 o más transferencias</strong> (por ejemplo, mitad desde Nequi y mitad desde Bancolombia):</p>
            <ol class="step-list">
                <li>Haz clic en el botón de pago <strong>Pago Virtual</strong> en el POS.</li>
                <li>En la lista de alertas bancarias disponibles, marca con clic <strong>todas las transferencias</strong> que correspondan a esa venta. El sistema irá sumando automáticamente el total acumulado.</li>
                <li>Si aún falta un saldo pequeño, puedes completarlo ingresando ese valor en el campo de <strong>Efectivo</strong>.</li>
                <li>Presiona <strong>Confirmar Cobro</strong>. Todas las transferencias seleccionadas quedarán vinculadas a esa misma factura.</li>
            </ol>

            <h4>2. ¿Qué pasa si el cliente transfiere un valor mayor al total? ("Picos")</h4>
            <p>Si la cuenta cuesta por ejemplo <strong>$6.535</strong> y el cliente transfiere cerrado <strong>$6.600</strong> (o <strong>$10.000</strong>):</p>
            <ul class="step-list">
                <li>Selecciona la transferencia en el modal de <strong>Pago Virtual</strong>.</li>
                <li>El sistema detectará automáticamente el excedente (<strong>$65</strong> o <strong>$3.465</strong>) y te mostrará en pantalla cuánto debes <strong>devolver en efectivo de la gaveta</strong>.</li>
                <li><strong>No te preocupes por el cuadre:</strong> El sistema registra ese vuelto en efectivo automáticamente para que al cerrar turno no te aparezca como dinero faltante.</li>
            </ul>

            <h4>3. Vinculación tardía de transferencias (&lt; 1 hora)</h4>
            <p>Si el SMS del banco tardó en llegar y tuviste que registrar temporalmente la factura en <strong>Efectivo</strong> mientras el cliente esperaba:</p>
            <ol class="step-list">
                <li>Cuando llegue la alerta bancaria (antes de que pase <strong>1 hora</strong>), entra a <strong>Reporte Bancario</strong>.</li>
                <li>Haz clic en el botón azul <strong>🔗 Vincular</strong> de esa transferencia disponible.</li>
                <li>Selecciona la factura reciente cobrada en efectivo: el sistema convertirá automáticamente el efectivo de caja a <strong>Pago Virtual</strong> y ajustará el cuadre.</li>
            </ol>

            <div class="success-box">
                ✅ <strong>Seguridad en caja:</strong> Cada transferencia seleccionada pasa inmediatamente a estado <em>Usado</em>, evitando que un mismo mensaje bancario sea cobrado dos veces por error.
            </div>

            <h4 style="color:#991b1b;">¿Qué hacer si la transferencia no aparece en la lista?</h4>
            <ul class="step-list">
                <li><strong>Espera unos segundos y pulsa Actualizar:</strong> La señal celular del banco puede tardar entre 10 y 30 segundos en enviar el SMS.</li>
                <li><strong>Si el celular de notificaciones está sin señal o apagado:</strong> Pídele al encargado o administrador que verifique el ingreso directamente en la app bancaria antes de entregar la mercancía.</li>
            </ul>
        </div>
    </div>
</div>

<!-- MODAL 3: APERTURA Y CIERRE DE CAJA -->
<div id="modal-caja" class="modal-overlay">
    <div class="modal-content">
        <div class="modal-header">
            <h3>💵 Apertura y Cierre de Caja</h3>
            <button class="modal-close" onclick="closeModal('modal-caja')">&times;</button>
        </div>
        <div class="modal-body">
            <h5 style="margin-bottom:8px; color:var(--dark);">1. Al iniciar tu turno (Apertura):</h5>
            <ol class="step-list">
                <li>Entra a <strong>Caja / Arqueo</strong>.</li>
                <li>Cuenta el dinero base que tienes en el cajón, escribe el valor exacto y presiona <strong>"Abrir Caja"</strong>.</li>
            </ol>

            <h5 style="margin-bottom:8px; color:var(--dark);">2. Al terminar tu turno (Arqueo y Cierre):</h5>
            <ol class="step-list">
                <li>Cuenta todos los billetes y monedas físicos que hay en el cajón y anota la cantidad de cada denominación en la tabla del sistema.</li>
                <li>El sistema calculará automáticamente el efectivo contado y lo comparará contra:
                    <ul>
                        <li><strong>Ventas totales</strong> del turno.</li>
                        <li><strong>Ventas virtuales aplicadas</strong> (el valor exacto cubierto por transferencias).</li>
                        <li><strong>Gastos y compras</strong> pagados desde la caja.</li>
                    </ul>
                </li>
                <li>Presiona <strong>"Cerrar Caja"</strong> e imprime tu tirilla de cierre para entregarla junto con el efectivo.</li>
            </ol>

            <div class="tip-box">
                💡 <strong>Vueltos por transferencias en el cierre:</strong> Si durante el turno entregaste efectivo de la gaveta para devolver excedentes ("picos") de transferencias, el reporte de cierre mostrará el renglón informativo <em>"↳ Vueltos transf. (efect.)"</em> y lo descontará automáticamente de tu base esperada para que tu caja cuadre en <strong>$0</strong>.
            </div>

            <div class="warn-box">
                ⚠️ <strong>Evita descuadres:</strong> Si sacaste dinero en efectivo de la caja para pagar un domicilio, un gasto menor o una compra a proveedor, regístralo inmediatamente en el sistema para que no te aparezca como dinero faltante al cerrar.
            </div>
        </div>
    </div>
</div>

<!-- MODAL 4: HISTORIAL, ANULACIONES Y AUDITORÍA -->
<div id="modal-anulaciones" class="modal-overlay">
    <div class="modal-content">
        <div class="modal-header">
            <h3>📋 Listado de Facturas, Anulaciones y Reporte Bancario</h3>
            <button class="modal-close" onclick="closeModal('modal-anulaciones')">&times;</button>
        </div>
        <div class="modal-body">
            <h4>1. Consulta y filtros en Listado de Facturas</h4>
            <ul class="step-list">
                <li>En <strong>Facturas (<code>invoices_list.php</code>)</strong> puedes buscar por número de factura, nombre de cliente, rango de fechas o filtrar por <strong>Método de Pago</strong> (<em>Solo Efectivo</em>, <em>Con Transferencia</em> o <em>Pagos Múltiples / Mixtos</em>).</li>
                <li>Cada fila indica con etiquetas si la factura se pagó con múltiples transferencias (ej. <code>📲 Virtual (x2)</code>) y si hubo vuelto entregado desde gaveta.</li>
            </ul>

            <h4>2. Anulación de Facturas (Administradores y Supervisores)</h4>
            <ol class="step-list">
                <li>Al anular una factura indicando el motivo contable, el sistema devuelve automáticamente los productos al inventario.</li>
                <li><strong>Liberación automática de transferencias:</strong> Si la factura anulada estaba pagada con una o varias transferencias bancarias, el sistema las libera automáticamente devolviéndolas al estado <strong>Disponible</strong> para que puedan usarse al refacturar correctamente.</li>
            </ol>

            <h4>3. Reporte y Auditoría de Transferencias</h4>
            <p>En <strong>Reporte Bancario (<code>reporte_transferencias.php</code>)</strong> se puede auditar cada mensaje recibido del banco, ver el remitente, el monto transferido, cuánto se aplicó a la factura, cuánto se devolvió en efectivo y exportar todo a Excel (CSV).</p>
        </div>
    </div>
</div>

<!-- MODAL 5: REGISTRAR DATOS DE CLIENTES -->
<div id="modal-clientes" class="modal-overlay">
    <div class="modal-content">
        <div class="modal-header">
            <h3>👤 Registrar Datos de Clientes</h3>
            <button class="modal-close" onclick="closeModal('modal-clientes')">&times;</button>
        </div>
        <div class="modal-body">
            <h5 style="margin-bottom:8px; color:var(--dark);">1. Si el cliente ya ha comprado antes:</h5>
            <ol class="step-list">
                <li>En el cuadro de cliente en la pantalla de ventas, escribe su número de <strong>Cédula, NIT o Nombre</strong>.</li>
                <li>Haz clic sobre su nombre en la lista para cargarlo en la venta.</li>
            </ol>

            <h5 style="margin-bottom:8px; color:var(--dark);">2. Si es un cliente nuevo:</h5>
            <ol class="step-list">
                <li>Haz clic en el botón <strong>"+ Nuevo Cliente"</strong> junto al buscador de clientes.</li>
                <li>Completa los datos que te entregue el cliente:
                    <ul>
                        <li><strong>Tipo y Número de Documento:</strong> Cédula o NIT (escríbelo sin puntos ni guiones).</li>
                        <li><strong>Nombre Completo o Empresa:</strong> Tal como debe aparecer en el recibo.</li>
                        <li><strong>Teléfono y Correo Electrónico:</strong> Útiles para contacto o envío de soportes.</li>
                        <li><strong>Dirección:</strong> Si el cliente solicita envío o factura completa.</li>
                    </ul>
                </li>
                <li>Presiona <strong>"Guardar Cliente"</strong>. Quedará seleccionado automáticamente para terminar su venta.</li>
            </ol>

            <div class="warn-box">
                ⚠️ <strong>Recuerda:</strong> Si el cliente no necesita sus datos en el recibo, deja seleccionada la opción <strong>Consumidor Final (222222222222)</strong> para agilizar la fila.
            </div>
        </div>
    </div>
</div>

<!-- MODAL 6: BÚSQUEDA Y PRESENTACIONES -->
<div id="modal-productos" class="modal-overlay">
    <div class="modal-content">
        <div class="modal-header">
            <h3>🏷️ Búsqueda y Presentaciones de Productos</h3>
            <button class="modal-close" onclick="closeModal('modal-productos')">&times;</button>
        </div>
        <div class="modal-body">
            <ol class="step-list">
                <li><strong>Diferentes presentaciones:</strong> Muchos artículos del local tienen precio por <em>unidad</em>, por <em>paquete</em> o por <em>caja</em>. Asegúrate de elegir la presentación correcta antes de cobrar para que el precio y el inventario queden bien.</li>
                <li><strong>Productos que no aparecen en el buscador:</strong> Si buscas un artículo y no sale en la lista, significa que el administrador lo desactivó temporalmente o lo retiró del catálogo (productos descontinuados). Consulta con el encargado antes de ofrecerlo.</li>
            </ol>

            <div class="tip-box">
                💡 <strong>Consejo:</strong> Si no encuentras un producto por su nombre completo, intenta escribir solo una palabra clave corta o escanear su código de barras.
            </div>
        </div>
    </div>
</div>

<!-- MODAL 7: INGRESO DE COMPRAS -->
<div id="modal-compras" class="modal-overlay">
    <div class="modal-content">
        <div class="modal-header">
            <h3>📦 Ingreso de Compras a Proveedores</h3>
            <button class="modal-close" onclick="closeModal('modal-compras')">&times;</button>
        </div>
        <div class="modal-body">
            <p>Cuando llegue mercancía de un proveedor y se pague o reciba en el local, sigue estos pasos:</p>
            <ol class="step-list">
                <li><strong>Datos de la factura:</strong> Escribe el nombre del proveedor, el número de factura y la fecha. (Tu sucursal ya viene seleccionada automáticamente).</li>
                <li><strong>Agrega los productos recibidos:</strong> Busca cada artículo, indica cuántas cajas o paquetes llegaron y el costo que cobró el proveedor. Si el proveedor regaló unidades de muestra, marca <strong>"¿Es Obsequio?"</strong>.</li>
                <li><strong>Guarda la compra:</strong> Revisa que el total coincida con el papel del proveedor y haz clic en <strong>"Guardar e Imprimir Soporte"</strong>. Esto suma la mercancía al inventario al instante.</li>
            </ol>
        </div>
    </div>
</div>

<!-- MODAL 8: IMPRESIÓN Y REIMPRESIONES -->
<div id="modal-impresion" class="modal-overlay">
    <div class="modal-content">
        <div class="modal-header">
            <h3>🖨️ Impresión y Reimpresiones</h3>
            <button class="modal-close" onclick="closeModal('modal-impresion')">&times;</button>
        </div>
        <div class="modal-body">
            <ul class="step-list">
                <li><strong>Recibos de Venta detallados:</strong> Se imprimen al terminar cada venta. Cuando el cliente paga por transferencia, la tirilla detalla cada transferencia recibida junto con el <strong>nombre del remitente</strong> y muestra el <strong>Vuelto (Efectivo)</strong> entregado si hubo excedente.</li>
                <li><strong>Reimpresiones:</strong> Si el cliente pide una copia adicional, puedes buscar la venta en <strong>Facturas</strong> y darle en <strong>Reimprimir</strong>.</li>
                <li><strong>Tirilla de Cierre de Caja:</strong> Se imprime al finalizar tu turno con el resumen de ventas, pagos virtuales, vueltos entregados y cuadre final.</li>
            </ul>

            <div class="warn-box">
                🚫 <strong>Recibos Anulados:</strong> Si se reimprime una factura que fue anulada, saldrá marcada claramente con el aviso <strong>"*** FACTURA ANULADA ***"</strong> y el detalle contable de quién la anuló y por qué motivo.
            </div>
        </div>
    </div>
</div>

<script>
function openModal(modalId) {
    const modal = document.getElementById(modalId);
    if (modal) modal.style.display = 'flex';
}

function closeModal(modalId) {
    const modal = document.getElementById(modalId);
    if (modal) modal.style.display = 'none';
}

document.addEventListener('keydown', function(event) {
    if (event.key === 'Escape') {
        document.querySelectorAll('.modal-overlay').forEach(modal => {
            modal.style.display = 'none';
        });
    }
});

window.onclick = function(event) {
    const modals = document.querySelectorAll('.modal-overlay');
    modals.forEach(modal => {
        if (event.target === modal) {
            modal.style.display = 'none';
        }
    });
};

function filterModules() {
    const input = document.getElementById('manualSearch').value.toLowerCase().trim();
    const cards = document.querySelectorAll('.card');
    const noResults = document.getElementById('noResultsBox');
    let visibleCount = 0;

    cards.forEach(card => {
        const keywords = (card.getAttribute('data-keywords') || '').toLowerCase();
        const title = card.querySelector('.card-title').textContent.toLowerCase();
        const desc = card.querySelector('.card-desc').textContent.toLowerCase();

        if (keywords.includes(input) || title.includes(input) || desc.includes(input)) {
            card.style.display = 'flex';
            visibleCount++;
        } else {
            card.style.display = 'none';
        }
    });

    if (noResults) {
        noResults.style.display = visibleCount === 0 ? 'block' : 'none';
    }
}
</script>

</body>
</html>