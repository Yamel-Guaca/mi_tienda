<!-- C:\xampp\htdocs\mi_tienda\includes\footer_web.php -->
<style>
  .site-footer {
    background: #001529;
    color: #cbd5e1;
    margin-top: 50px;
    border-top: 4px solid #EEB902;
    font-family: 'Inter', system-ui, sans-serif;
    font-size: 14px;
  }
  .footer-wrap {
    max-width: 1120px;
    margin: 0 auto;
    padding: 40px 20px 25px;
    display: grid;
    grid-template-columns: repeat(auto-fit, minmax(230px, 1fr));
    gap: 28px;
  }
  .footer-col h4 {
    color: #fff;
    font-family: 'Poppins', sans-serif;
    font-size: 15px;
    margin-bottom: 12px;
    text-transform: uppercase;
    letter-spacing: 0.4px;
  }
  .footer-col p {
    line-height: 1.6;
    color: #94a3b8;
    margin-bottom: 8px;
  }
  .footer-links {
    list-style: none;
    padding: 0;
    margin: 0;
  }
  .footer-links li {
    margin-bottom: 8px;
  }
  .footer-links a {
    color: #cbd5e1;
    text-decoration: none;
    transition: color 0.2s;
  }
  .footer-links a:hover {
    color: #EEB902;
  }
  .footer-badges {
    display: flex;
    flex-wrap: wrap;
    gap: 8px;
    margin-top: 10px;
  }
  .pay-pill {
    background: rgba(255,255,255,0.08);
    border: 1px solid rgba(255,255,255,0.12);
    color: #fff;
    padding: 4px 10px;
    border-radius: 6px;
    font-size: 12px;
    font-weight: 600;
  }
  .footer-bottom {
    background: #000d1a;
    text-align: center;
    padding: 16px 20px;
    font-size: 12px;
    color: #64748b;
    border-top: 1px solid rgba(255,255,255,0.06);
  }
  .wa-float {
    position: fixed;
    bottom: 22px;
    left: 22px;
    background: #25D366;
    color: #fff;
    padding: 11px 16px;
    border-radius: 50px;
    font-weight: 700;
    font-size: 14px;
    text-decoration: none;
    box-shadow: 0 6px 18px rgba(37, 211, 102, 0.35);
    z-index: 250;
    display: flex;
    align-items: center;
    gap: 8px;
  }
  .wa-float:hover {
    background: #1ebe5d;
  }
</style>

<a class="wa-float" href="https://wa.me/573163766890?text=Hola%2C%20necesito%20ayuda%20con%20un%20pedido%20en%20la%20tienda%20virtual" target="_blank" rel="noopener">
  <span>💬</span> ¿Necesitas ayuda?
</a>

<footer class="site-footer">
  <div class="footer-wrap">
    <div class="footer-col">
      <h4>Plásticos y Desechables Fress-Bolsa</h4>
      <p>Venta al por mayor y al detal de bolsas plásticas, empaques, desechables, icopor y artículos para negocio y hogar.</p>
      <p>📍 <strong>Soacha, Cundinamarca</strong><br>Sedes Danubio y Veredita</p>
    </div>

    <div class="footer-col">
      <h4>Navegación</h4>
      <ul class="footer-links">
        <li><a href="catalogo.php">Catálogo de Productos</a></li>
        <li><a href="carrito.php">Mi Carrito de Compras</a></li>
        <li><a href="register.php">Crear Cuenta de Cliente</a></li>
      </ul>
    </div>

    <div class="footer-col">
      <h4>Atención y Legal</h4>
      <ul class="footer-links">
        <li><a href="https://wa.me/573163766890" target="_blank" rel="noopener">📱 WhatsApp: +57 316 376 6890</a></li>
        <li><a href="politicas.php#envios">Tiempos y Cobertura de Envío</a></li>
        <li><a href="politicas.php#devoluciones">Política de Cambios y Retracto</a></li>
        <li><a href="politicas.php#privacidad">Tratamiento de Datos Personales</a></li>
      </ul>
    </div>

    <div class="footer-col">
      <h4>Medios de Pago Seguros</h4>
      <p>Paga en línea con total respaldo o coordina tu pedido por WhatsApp:</p>
      <div class="footer-badges">
        <span class="pay-pill">💳 Wompi</span>
        <span class="pay-pill">🏦 PSE</span>
        <span class="pay-pill">📱 Nequi</span>
        <span class="pay-pill">🟣 Daviplata</span>
        <span class="pay-pill">💵 Contraentrega / Efectivo</span>
      </div>
    </div>
  </div>

  <div class="footer-bottom">
    &copy; <?= date('Y') ?> Plásticos y Desechables Fress-Bolsa — Todos los derechos reservados. | Soacha, Colombia.
  </div>
</footer>