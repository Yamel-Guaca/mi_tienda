<?php
// C:\xampp\htdocs\mi_tienda\public\carrito.php
declare(strict_types=1);

require_once __DIR__ . '/../includes/db.php';

// Consultar stock actual de la "Sucursal Virtual" para detectar internamente pedidos bajo pedido
$stockByProduct = [];
try {
    $pdo = DB::getConnection();
    $stmtWebBranch = $pdo->prepare("SELECT id FROM branches WHERE LOWER(TRIM(name)) = 'sucursal virtual' LIMIT 1");
    $stmtWebBranch->execute();
    $webBranchId = (int)$stmtWebBranch->fetchColumn();

    if ($webBranchId > 0) {
        $stmtStock = $pdo->prepare("
            SELECT product_id, COALESCE(SUM(quantity), 0) AS stock
            FROM inventory
            WHERE branch_id = ?
            GROUP BY product_id
        ");
        $stmtStock->execute([$webBranchId]);
        while ($row = $stmtStock->fetch(PDO::FETCH_ASSOC)) {
            $stockByProduct[(int)$row['product_id']] = (int)$row['stock'];
        }
    }
} catch (Throwable $e) {
    // Si falla la consulta de stock, el carrito sigue funcionando sin bloquear la venta
}
?>
<!DOCTYPE html>
<html lang="es">
<head>
  <meta charset="UTF-8">
  <title>Carrito de Compras | Plásticos y Desechables Fress-Bolsa</title>
  <meta name="viewport" content="width=device-width, initial-scale=1.0">
  <link rel="preconnect" href="https://fonts.googleapis.com">
  <link href="https://fonts.googleapis.com/css2?family=Poppins:wght@600;700;800&family=Inter:wght@400;500;600;700&display=swap" rel="stylesheet">
  <style>
    :root {
      --azul: #0B2545;
      --azul-dark: #001529;
      --amarillo: #EEB902;
      --amarillo-hover: #d9a700;
      --bg: #F4F6F9;
      --border: #e2e8f0;
    }
    * { box-sizing: border-box; margin: 0; padding: 0; }
    body { font-family: 'Inter', system-ui, sans-serif; background: var(--bg); color: #1f2937; line-height: 1.45; }
    h1, h2, h3 { font-family: 'Poppins', sans-serif; }

    header { background: var(--azul-dark); padding: 14px 20px; border-bottom: 3px solid var(--amarillo); }
    .header-inner { max-width: 1120px; margin: 0 auto; display: flex; justify-content: space-between; align-items: center; gap: 12px; }
    .brand { display: flex; align-items: center; gap: 10px; text-decoration: none; color: #fff; }
    .brand-badge { width: 38px; height: 38px; border-radius: 8px; background: var(--amarillo); color: var(--azul-dark); font-weight: 800; display: flex; align-items: center; justify-content: center; font-family: 'Poppins', sans-serif; }
    .back-link { color: var(--amarillo); text-decoration: none; font-weight: 700; font-size: 14px; }
    .back-link:hover { text-decoration: underline; }

    .container { max-width: 1120px; margin: 28px auto; padding: 0 20px; display: grid; grid-template-columns: 1fr; gap: 24px; }
    @media (min-width: 900px) {
      .container { grid-template-columns: 1.35fr 1fr; align-items: start; }
    }

    .card { background: #fff; padding: 24px; border-radius: 14px; border: 1px solid var(--border); box-shadow: 0 4px 15px rgba(0,0,0,0.04); }
    .card h1, .card h3 { color: var(--azul); font-size: 1.25rem; margin-bottom: 16px; padding-bottom: 10px; border-bottom: 2px solid #f1f5f9; }

    /* Tabla carrito */
    .table-wrap { overflow-x: auto; }
    table { width: 100%; border-collapse: collapse; }
    th, td { padding: 12px 10px; text-align: left; border-bottom: 1px solid #f1f5f9; font-size: 14px; }
    th { background: #f8fafc; color: #475569; font-weight: 700; font-size: 12.5px; text-transform: uppercase; }
    .qty-controls { display: inline-flex; align-items: center; border: 1px solid #cbd5e1; border-radius: 6px; overflow: hidden; }
    .qty-btn { background: #f1f5f9; border: none; padding: 5px 10px; cursor: pointer; font-weight: 800; color: var(--azul); }
    .qty-btn:hover { background: #e2e8f0; }
    .qty-val { padding: 0 10px; font-weight: 700; font-size: 13.5px; }
    .btn-delete { background: #fee2e2; color: #dc2626; border: none; padding: 6px 10px; border-radius: 6px; cursor: pointer; font-weight: 700; font-size: 12px; }
    .btn-delete:hover { background: #fecaca; }

    .badge-order { display: inline-block; margin-top: 4px; background: #fef3c7; color: #92400e; font-size: 11px; font-weight: 700; padding: 2px 7px; border-radius: 5px; }

    .promo-shipping-bar { margin-top: 14px; padding: 10px 14px; border-radius: 8px; background: #eff6ff; border: 1px solid #bfdbfe; color: #1e40af; font-size: 13px; font-weight: 600; }
    .promo-shipping-bar.free { background: #dcfce7; border-color: #86efac; color: #166534; }

    .backorder-notice { margin-top: 10px; padding: 10px 14px; border-radius: 8px; background: #fffbeb; border: 1px solid #fde68a; color: #92400e; font-size: 12.5px; font-weight: 600; display: none; }

    /* Resumen totales */
    .totals-box { margin-top: 18px; padding-top: 14px; border-top: 2px solid #f1f5f9; display: flex; flex-direction: column; gap: 8px; }
    .total-row { display: flex; justify-content: space-between; font-size: 14.5px; color: #475569; }
    .total-row.grand { font-size: 1.25rem; font-weight: 800; color: var(--azul-dark); padding-top: 8px; border-top: 1px dashed #cbd5e1; }

    /* Formulario */
    .form-row { display: grid; grid-template-columns: 1fr; gap: 12px; }
    @media (min-width: 540px) {
      .form-row { grid-template-columns: 1fr 1fr; }
    }
    .form-group { margin-bottom: 12px; }
    .form-group label { display: block; margin-bottom: 5px; font-weight: 600; font-size: 13px; color: #334155; }
    .form-group input, .form-group select { width: 100%; padding: 10px 12px; border: 1px solid #cbd5e1; border-radius: 8px; font-size: 14px; background: #fff; outline: none; }
    .form-group input:focus, .form-group select:focus { border-color: var(--azul); }

    .delivery-options { display: grid; grid-template-columns: 1fr; gap: 8px; margin-bottom: 14px; }
    .delivery-opt { border: 1.5px solid #cbd5e1; border-radius: 8px; padding: 10px 12px; cursor: pointer; display: flex; justify-content: space-between; align-items: center; font-size: 13.5px; transition: all 0.15s; }
    .delivery-opt.selected { border-color: var(--azul); background: #f8fafc; font-weight: 600; }
    .delivery-opt input { margin-right: 8px; }

    .btn-pay { width: 100%; font-size: 15px; font-weight: 800; border: none; padding: 14px; border-radius: 10px; cursor: pointer; margin-top: 10px; display: flex; align-items: center; justify-content: center; gap: 8px; transition: transform 0.15s, opacity 0.2s; }
    .btn-pay:hover { transform: translateY(-1px); }
    .btn-pay:disabled { opacity: 0.6; cursor: not-allowed; }
    .btn-wompi { background: var(--azul); color: #fff; }
    .btn-wa { background: #25D366; color: #fff; }
    .secure-note { text-align: center; font-size: 12px; color: #64748b; margin-top: 10px; }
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
    <a href="catalogo.php" class="back-link">&larr; Seguir comprando</a>
  </div>
</header>

<main class="container">
  <!-- Columna Izquierda: Productos -->
  <section class="card">
    <h1>🛒 Tu Carrito de Compras</h1>

    <div class="table-wrap">
      <table>
        <thead>
          <tr>
            <th>Producto</th>
            <th>Precio</th>
            <th>Cantidad</th>
            <th>Subtotal</th>
            <th></th>
          </tr>
        </thead>
        <tbody id="cart-items"></tbody>
      </table>
    </div>

    <div id="backorder-notice" class="backorder-notice">
      📦 Algunos productos de tu pedido se despachan <strong>bajo pedido</strong> (entrega estimada de 1 a 2 días hábiles tras confirmar el pago).
    </div>

    <div id="shipping-promo-msg" class="promo-shipping-bar"></div>

    <div class="totals-box">
      <div class="total-row">
        <span>Subtotal productos:</span>
        <strong id="cart-subtotal">$0</strong>
      </div>
      <div class="total-row">
        <span>Costo de envío / entrega:</span>
        <strong id="cart-shipping">$0</strong>
      </div>
      <div class="total-row grand">
        <span>Total a Pagar:</span>
        <span id="cart-total">$0</span>
      </div>
    </div>
  </section>

  <!-- Columna Derecha: Datos de Entrega y Pago -->
  <section class="card">
    <h3>📦 Entrega y Facturación</h3>
    <form id="checkout-form">
      <div class="form-group">
        <label>Modalidad de Entrega</label>
        <div class="delivery-options" id="delivery-options">
          <label class="delivery-opt selected">
            <span><input type="radio" name="delivery_mode" value="pickup_danubio" checked onchange="renderCart()"> 🏪 Recoger en Sede Danubio (Soacha)</span>
            <strong style="color:#16a34a;">Gratis</strong>
          </label>
          <label class="delivery-opt">
            <span><input type="radio" name="delivery_mode" value="pickup_veredita" onchange="renderCart()"> 🏪 Recoger en Sede Veredita (Soacha)</span>
            <strong style="color:#16a34a;">Gratis</strong>
          </label>
          <label class="delivery-opt">
            <span><input type="radio" name="delivery_mode" value="domicilio_soacha" onchange="renderCart()"> 🚚 Domicilio en Soacha</span>
            <strong id="label-fee-soacha">$5.000</strong>
          </label>
          <label class="delivery-opt">
            <span><input type="radio" name="delivery_mode" value="envio_bogota" onchange="renderCart()"> 📦 Envío Bogotá / Alrededores</span>
            <strong>$10.000</strong>
          </label>
        </div>
      </div>

      <div class="form-row">
        <div class="form-group">
          <label for="cust_name">Nombre Completo o Negocio *</label>
          <input type="text" id="cust_name" required placeholder="Ej: María López / Panadería El Sol">
        </div>
        <div class="form-group">
          <label for="cust_email">Correo Electrónico *</label>
          <input type="email" id="cust_email" required placeholder="ejemplo@correo.com">
        </div>
      </div>

      <div class="form-row">
        <div class="form-group">
          <label for="cust_doc_type">Tipo Documento *</label>
          <select id="cust_doc_type" required>
            <option value="CC">Cédula de Ciudadanía</option>
            <option value="NIT">NIT (Empresa / Negocio)</option>
            <option value="CE">Cédula de Extranjería</option>
          </select>
        </div>
        <div class="form-group">
          <label for="cust_doc_num">Número de Documento *</label>
          <input type="text" id="cust_doc_num" required placeholder="123456789">
        </div>
      </div>

      <div class="form-group">
        <label for="cust_phone">Teléfono / WhatsApp *</label>
        <input type="tel" id="cust_phone" required placeholder="3001234567">
      </div>

      <div class="form-group" id="address-group" style="display:none;">
        <label for="cust_address">Dirección Exacta y Barrio *</label>
        <input type="text" id="cust_address" placeholder="Ej: Calle 15 # 8-24, Barrio Centro, Soacha">
      </div>

      <button type="submit" id="btn-submit-wompi" class="btn-pay btn-wompi">
        💳 Pagar en Línea con Wompi (Nequi / PSE / Tarjeta)
      </button>
      <button type="button" class="btn-pay btn-wa" onclick="processWhatsAppOrder()">
        💬 Pedir por WhatsApp (Pago Contraentrega / Acordar)
      </button>
      <div class="secure-note">🔒 Tus datos están protegidos. Puedes pagar contraentrega en Soacha pidiendo por WhatsApp.</div>
    </form>
  </section>
</main>

<?php require_once __DIR__ . '/../includes/footer_web.php'; ?>

<script>
const FREE_SHIPPING_SOACHA_MIN = 80000;
const PRODUCT_STOCK_MAP = <?= json_encode($stockByProduct, JSON_UNESCAPED_UNICODE) ?>;
const formatCOP = (val) => '$' + Math.round(Number(val || 0)).toLocaleString('es-CO');

function getProductStock(productId) {
  return Number(PRODUCT_STOCK_MAP[String(productId)] ?? 0);
}

function getDeliveryInfo(subtotal) {
  const selected = document.querySelector('input[name="delivery_mode"]:checked')?.value || 'pickup_danubio';
  document.querySelectorAll('.delivery-opt').forEach(el => {
    const inp = el.querySelector('input');
    el.classList.toggle('selected', inp && inp.checked);
  });

  const addrGroup = document.getElementById('address-group');
  const addrInput = document.getElementById('cust_address');

  if (selected === 'pickup_danubio') {
    addrGroup.style.display = 'none';
    addrInput.required = false;
    return { code: selected, label: 'Recoger en Sede Danubio (Soacha)', fee: 0, addressText: 'Recoge en Sede Danubio' };
  }
  if (selected === 'pickup_veredita') {
    addrGroup.style.display = 'none';
    addrInput.required = false;
    return { code: selected, label: 'Recoger en Sede Veredita (Soacha)', fee: 0, addressText: 'Recoge en Sede Veredita' };
  }

  addrGroup.style.display = 'block';
  addrInput.required = true;

  if (selected === 'domicilio_soacha') {
    const fee = (subtotal >= FREE_SHIPPING_SOACHA_MIN && subtotal > 0) ? 0 : 5000;
    return { code: selected, label: 'Domicilio en Soacha', fee, addressText: addrInput.value.trim() };
  }

  return { code: selected, label: 'Envío Bogotá / Alrededores', fee: 10000, addressText: addrInput.value.trim() };
}

function renderCart() {
  const cart = JSON.parse(localStorage.getItem('cart_v1') || '[]');
  const tbody = document.getElementById('cart-items');
  let subtotal = 0;
  let hasBackorder = false;
  tbody.innerHTML = '';

  if (cart.length === 0) {
    tbody.innerHTML = '<tr><td colspan="5" style="text-align:center; padding:30px; color:#64748b;">Tu carrito está vacío. <a href="catalogo.php" style="color:#0B2545; font-weight:700;">Ver productos</a></td></tr>';
  } else {
    cart.forEach((item, index) => {
      const qty = Number(item.qty || 1);
      const lineSub = Number(item.price || 0) * qty;
      subtotal += lineSub;

      const currentStock = getProductStock(item.id);
      const isBackorder = qty > currentStock;
      if (isBackorder) hasBackorder = true;

      const backorderTag = isBackorder
        ? '<br><span class="badge-order">Bajo pedido (24-48 h)</span>'
        : '';

      tbody.innerHTML += `
        <tr>
          <td><strong>${item.name}</strong>${backorderTag}</td>
          <td>${formatCOP(item.price)}</td>
          <td>
            <div class="qty-controls">
              <button type="button" class="qty-btn" onclick="changeQty(${index}, -1)">−</button>
              <span class="qty-val">${qty}</span>
              <button type="button" class="qty-btn" onclick="changeQty(${index}, 1)">+</button>
            </div>
          </td>
          <td><strong>${formatCOP(lineSub)}</strong></td>
          <td><button type="button" class="btn-delete" onclick="deleteItem(${index})" title="Quitar">✕</button></td>
        </tr>
      `;
    });
  }

  // Mostrar/ocultar aviso amigable de entrega para productos bajo pedido
  const boNotice = document.getElementById('backorder-notice');
  if (boNotice) {
    boNotice.style.display = hasBackorder ? 'block' : 'none';
  }

  // Actualizar etiqueta de domicilio gratis en Soacha
  const lblSoacha = document.getElementById('label-fee-soacha');
  const promoBar  = document.getElementById('shipping-promo-msg');
  if (subtotal >= FREE_SHIPPING_SOACHA_MIN && subtotal > 0) {
    if (lblSoacha) lblSoacha.innerHTML = '<span style="color:#16a34a;">¡Gratis!</span>';
    promoBar.className = 'promo-shipping-bar free';
    promoBar.textContent = '🎉 ¡Tienes DOMICILIO GRATIS en Soacha por superar los $80.000!';
  } else {
    if (lblSoacha) lblSoacha.textContent = '$5.000';
    const faltante = Math.max(0, FREE_SHIPPING_SOACHA_MIN - subtotal);
    promoBar.className = 'promo-shipping-bar';
    promoBar.textContent = subtotal > 0
      ? `🚚 Agrega ${formatCOP(faltante)} más para obtener DOMICILIO GRATIS en Soacha.`
      : '🚚 Domicilio GRATIS en Soacha por compras superiores a $80.000.';
  }

  const delivery = getDeliveryInfo(subtotal);
  const grandTotal = subtotal + (cart.length > 0 ? delivery.fee : 0);

  document.getElementById('cart-subtotal').textContent = formatCOP(subtotal);
  document.getElementById('cart-shipping').textContent = cart.length > 0 ? (delivery.fee === 0 ? 'Gratis ($0)' : formatCOP(delivery.fee)) : '$0';
  document.getElementById('cart-total').textContent = formatCOP(grandTotal);
}

function changeQty(index, delta) {
  const cart = JSON.parse(localStorage.getItem('cart_v1') || '[]');
  if (cart[index]) {
    cart[index].qty += delta;
    if (cart[index].qty <= 0) cart.splice(index, 1);
    localStorage.setItem('cart_v1', JSON.stringify(cart));
    renderCart();
  }
}

function deleteItem(index) {
  const cart = JSON.parse(localStorage.getItem('cart_v1') || '[]');
  cart.splice(index, 1);
  localStorage.setItem('cart_v1', JSON.stringify(cart));
  renderCart();
}

function processWhatsAppOrder() {
  const cart = JSON.parse(localStorage.getItem('cart_v1') || '[]');
  if (cart.length === 0) return alert('El carrito está vacío.');

  const name    = document.getElementById('cust_name').value.trim();
  const phone   = document.getElementById('cust_phone').value.trim();
  const docType = document.getElementById('cust_doc_type').value;
  const docNum  = document.getElementById('cust_doc_num').value.trim();

  let subtotal = cart.reduce((acc, i) => acc + (Number(i.price) * Number(i.qty)), 0);
  const delivery = getDeliveryInfo(subtotal);

  if (!name || !phone) return alert('Por favor ingresa tu nombre y teléfono / WhatsApp.');
  if (delivery.code.startsWith('domicilio') || delivery.code.startsWith('envio')) {
    if (!delivery.addressText) return alert('Por favor ingresa tu dirección de entrega.');
  }

  let text = `*NUEVO PEDIDO WEB - FRESS-BOLSA*\n`;
  text += `*Cliente:* ${name}\n`;
  if (docNum) text += `*Doc:* ${docType} ${docNum}\n`;
  text += `*Tel:* ${phone}\n`;
  text += `*Entrega:* ${delivery.label}\n`;
  if (delivery.addressText) text += `*Dirección:* ${delivery.addressText}\n`;
  text += `\n*Productos:*\n`;

  let faltantes = [];
  cart.forEach(i => {
    const qty = Number(i.qty);
    const sub = Number(i.price) * qty;
    const stock = getProductStock(i.id);
    const tag = qty > stock ? ' _(Bajo pedido)_' : '';
    text += `• ${i.name} x${qty} = ${formatCOP(sub)}${tag}\n`;
    if (qty > stock) {
      faltantes.push(`${i.name} (faltan ${qty - stock})`);
    }
  });

  text += `\n*Subtotal:* ${formatCOP(subtotal)}`;
  text += `\n*Envío:* ${delivery.fee === 0 ? 'Gratis' : formatCOP(delivery.fee)}`;
  text += `\n*TOTAL A PAGAR:* ${formatCOP(subtotal + delivery.fee)}`;

  if (faltantes.length > 0) {
    text += `\n\n_Nota de alistamiento: verificar disponibilidad / conseguir ${faltantes.join(', ')}._`;
  }

  window.open(`https://wa.me/573163766890?text=${encodeURIComponent(text)}`, '_blank');
}

document.getElementById('checkout-form').addEventListener('submit', function (e) {
  e.preventDefault();
  const cart = JSON.parse(localStorage.getItem('cart_v1') || '[]');
  if (cart.length === 0) return alert('El carrito está vacío.');

  let subtotal = cart.reduce((acc, i) => acc + (Number(i.price) * Number(i.qty)), 0);
  const delivery = getDeliveryInfo(subtotal);

  const btnPay = document.getElementById('btn-submit-wompi');
  btnPay.disabled = true;
  btnPay.textContent = 'Conectando con Wompi...';

  const finalAddress = delivery.code.startsWith('pickup')
    ? delivery.addressText
    : `${delivery.label} - ${delivery.addressText}`;

  const payload = {
    customer: {
      name: document.getElementById('cust_name').value.trim(),
      email: document.getElementById('cust_email').value.trim(),
      doc_type: document.getElementById('cust_doc_type').value,
      doc_num: document.getElementById('cust_doc_num').value.trim(),
      phone: document.getElementById('cust_phone').value.trim(),
      address: finalAddress
    },
    delivery_mode: delivery.code,
    items: cart
  };

  fetch('process_order.php', {
    method: 'POST',
    headers: { 'Content-Type': 'application/json' },
    body: JSON.stringify(payload)
  })
  .then(res => res.json())
  .then(data => {
    if (data.success && data.payment_url) {
      localStorage.removeItem('cart_v1');
      window.location.href = data.payment_url;
    } else {
      alert('Error: ' + (data.error || 'No se pudo generar la transacción'));
      btnPay.disabled = false;
      btnPay.textContent = '💳 Pagar en Línea con Wompi (Nequi / PSE / Tarjeta)';
    }
  })
  .catch(() => {
    alert('Error de conexión al procesar el pago.');
    btnPay.disabled = false;
    btnPay.textContent = '💳 Pagar en Línea con Wompi (Nequi / PSE / Tarjeta)';
  });
});

document.addEventListener('DOMContentLoaded', renderCart);
</script>
</body>
</html>