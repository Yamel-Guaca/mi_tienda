<?php
// C:\xampp\htdocs\mi_tienda\public\politicas.php
declare(strict_types=1);
?>
<!DOCTYPE html>
<html lang="es">
<head>
  <meta charset="UTF-8">
  <title>Políticas y Condiciones | Plásticos y Desechables Fress-Bolsa</title>
  <meta name="viewport" content="width=device-width, initial-scale=1.0">
  <link rel="preconnect" href="https://fonts.googleapis.com">
  <link href="https://fonts.googleapis.com/css2?family=Poppins:wght@600;700;800&family=Inter:wght@400;500;600;700&display=swap" rel="stylesheet">
  <style>
    :root {
      --azul: #0B2545;
      --azul-dark: #001529;
      --amarillo: #EEB902;
      --bg: #F4F6F9;
      --border: #e2e8f0;
    }
    * { box-sizing: border-box; margin: 0; padding: 0; }
    body { font-family: 'Inter', system-ui, sans-serif; background: var(--bg); color: #1f2937; line-height: 1.6; }
    h1, h2, h3 { font-family: 'Poppins', sans-serif; color: var(--azul); }

    header { background: var(--azul-dark); padding: 14px 20px; border-bottom: 3px solid var(--amarillo); }
    .header-inner { max-width: 1000px; margin: 0 auto; display: flex; justify-content: space-between; align-items: center; gap: 12px; }
    .brand { display: flex; align-items: center; gap: 10px; text-decoration: none; color: #fff; }
    .brand-badge { width: 38px; height: 38px; border-radius: 8px; background: var(--amarillo); color: var(--azul-dark); font-weight: 800; display: flex; align-items: center; justify-content: center; font-family: 'Poppins', sans-serif; }
    .back-link { color: var(--amarillo); text-decoration: none; font-weight: 700; font-size: 14px; }
    .back-link:hover { text-decoration: underline; }

    .container { max-width: 1000px; margin: 30px auto; padding: 0 20px; }
    .quick-nav { display: flex; flex-wrap: wrap; gap: 10px; margin-bottom: 22px; }
    .quick-nav a { background: #fff; border: 1px solid var(--border); color: var(--azul); padding: 8px 16px; border-radius: 20px; text-decoration: none; font-size: 13.5px; font-weight: 700; transition: all 0.15s; }
    .quick-nav a:hover { background: var(--azul); color: #fff; }

    .policy-card { background: #fff; border: 1px solid var(--border); border-radius: 14px; padding: 28px; margin-bottom: 22px; box-shadow: 0 4px 12px rgba(0,0,0,0.03); scroll-margin-top: 24px; }
    .policy-card h2 { font-size: 1.25rem; margin-bottom: 12px; padding-bottom: 10px; border-bottom: 2px solid #f1f5f9; display: flex; align-items: center; gap: 8px; }
    .policy-card p { margin-bottom: 12px; font-size: 14.5px; color: #334155; }
    .policy-card ul { margin: 8px 0 14px 20px; color: #334155; font-size: 14.5px; }
    .policy-card li { margin-bottom: 6px; }
    .highlight-box { background: #f8fafc; border-left: 4px solid var(--amarillo); padding: 12px 16px; border-radius: 6px; font-size: 13.5px; color: #1e293b; margin-top: 10px; }
  </style>
</head>
<body>

<header>
  <div class="header-inner">
    <a href="catalogo.php" class="brand">
      <div class="brand-badge">FB</div>
      <div>
        <strong style="display:block; font-size:14px;">FRESS-BOLSA</strong>
        <span style="font-size:11px; color:#EEB902;">Plásticos y Desechables</span>
      </div>
    </a>
    <a href="catalogo.php" class="back-link">&larr; Volver al Catálogo</a>
  </div>
</header>

<main class="container">
  <h1 style="font-size:1.6rem; margin-bottom:8px;">Políticas de Servicio y Atención al Cliente</h1>
  <p style="color:#64748b; font-size:14px; margin-bottom:20px;">Información transparente sobre despachos, garantías y protección de datos de <strong>Plásticos y Desechables Fress-Bolsa</strong>.</p>

  <nav class="quick-nav">
    <a href="#envios">🚚 Tiempos y Cobertura de Envío</a>
    <a href="#devoluciones">🔄 Cambios, Garantías y Retracto</a>
    <a href="#privacidad">🔒 Tratamiento de Datos Personales</a>
  </nav>

  <section id="envios" class="policy-card">
    <h2>🚚 Tiempos y Cobertura de Envío</h2>
    <p>Realizamos entregas locales y despachos rápidos para pedidos al detal y al por mayor:</p>
    <ul>
      <li><strong>Recogida en Tienda (Sin costo):</strong> Puedes reclamar tu pedido sin costo adicional en nuestras sedes de <strong>Danubio</strong> o <strong>Veredita</strong> en Soacha, una vez recibas la confirmación de que tu orden está lista.</li>
      <li><strong>Domicilios en Soacha:</strong> Entregas el mismo día o máximo al siguiente día hábil para pedidos confirmados antes de las 3:00 p. m. Tarifa estándar de <strong>$5.000 COP</strong>, o <strong>GRATIS</strong> en compras superiores a <strong>$80.000 COP</strong>.</li>
      <li><strong>Envíos a Bogotá y alrededores:</strong> Entrega entre 1 y 2 días hábiles según zona y volumen de mercancía, con tarifa base de <strong>$10.000 COP</strong> (para pedidos voluminosos por pacas o cajas se coordina el flete previamente por WhatsApp).</li>
    </ul>
    <div class="highlight-box">
      <strong>Importante:</strong> Verifica que el teléfono y la dirección estén completos al finalizar la compra para evitar retrasos en la entrega.
    </div>
  </section>

  <section id="devoluciones" class="policy-card">
    <h2>🔄 Política de Cambios, Garantías y Derecho de Retracto</h2>
    <p>De conformidad con el Estatuto del Consumidor en Colombia (Ley 1480 de 2011):</p>
    <ul>
      <li><strong>Garantía por defecto de fábrica o error en despacho:</strong> Si recibes un producto con defectos de sellado, averías o una referencia distinta a la solicitada, reporta el caso dentro de las primeras <strong>48 horas</strong> siguientes a la entrega a nuestra línea de WhatsApp (+57 316 376 6890) adjuntando foto del producto para gestionar el cambio inmediato sin costo.</li>
      <li><strong>Derecho de Retracto:</strong> Para compras realizadas a través de medios electrónicos (web o pasarela Wompi), el cliente podrá ejercer el derecho de retracto dentro de los <strong>cinco (5) días hábiles</strong> siguientes a la entrega del bien, siempre que el producto se devuelva en su empaque original, sellado, limpio y sin haber sido usado o abierto.</li>
      <li><strong>Excepciones por higiene e inocuidad:</strong> Por normas sanitarias, no se aceptan devoluciones de productos desechables, bolsas, envases o empaques para alimentos cuyos paquetes hayan sido abiertos o manipulados.</li>
    </ul>
  </section>

  <section id="privacidad" class="policy-card">
    <h2>🔒 Política de Tratamiento de Datos Personales (Habeas Data)</h2>
    <p>En cumplimiento de la Ley 1581 de 2012 y el Decreto 1377 de 2013, <strong>Plásticos y Desechables Fress-Bolsa</strong> informa que los datos suministrados en nuestra tienda virtual (nombre, documento, correo, teléfono y dirección) serán utilizados exclusivamente para:</p>
    <ul>
      <li>Procesar, facturar y despachar los pedidos realizados por el cliente.</li>
      <li>Enviar notificaciones sobre el estado de preparación y entrega de las órdenes.</li>
      <li>Atender solicitudes, cambios, garantías o requerimientos de soporte.</li>
    </ul>
    <p>En ningún caso vendemos, cedemos ni compartimos tus datos personales con terceros no relacionados con la logística de entrega o la pasarela de pagos certificada (Wompi). Puedes solicitar la actualización o supresión de tus datos escribiendo a nuestro canal oficial de WhatsApp.</p>
  </section>
</main>

<?php require_once __DIR__ . '/../includes/footer_web.php'; ?>
</body>
</html>