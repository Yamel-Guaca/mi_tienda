<?php
// includes/wompi_config.php
return [
    'env'            => 'production', // 'sandbox' o 'production'
    'private_key'    => 'REEMPLAZAR_CON_TU_NUEVA_LLAVE_PRIVADA_WOMPI',
    'events_secret'  => 'REEMPLAZAR_CON_TU_SECRETO_DE_EVENTOS_WOMPI',
    'redirect_url'   => 'https://tudominio.com/public/catalogo.php', // Cambia a tu dominio real con HTTPS
    'dispatch_branch'=> 1 // ID de la sucursal o bodega que despacha pedidos web
];