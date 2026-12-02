# Tienda propia con Stripe (sin Shopify)

La página /tienda funciona en dos modos (variable `MODO` en web.html):

- `"shopify"` (ahora): el botón «Finalizar compra» abre el pago de Shopify con un enlace de carrito.
- `"stripe"`: el pago se hace con Stripe y los pedidos llegan al panel privado **dashcams.es/pedidos**.

## Piezas

| Archivo | Qué hace |
|---|---|
| `tienda.php` | Recibe el carrito, comprueba precios y existencias en el servidor y crea el pago en Stripe. |
| `stripe-webhook.php` | Stripe lo llama al cobrar: guarda el pedido, descuenta existencias y manda los correos. |
| `pedidos.php` | Panel con contraseña: pedidos, imprimir dirección, marcar como enviado (avisa al cliente), existencias, CSV. |
| `tienda-lib.php` | Funciones comunes y **catálogo con los precios** (lo que se cobra sale de aquí). |

Los datos se guardan fuera de public_html, en `tienda-datos/` (pedidos, existencias, contador).

## Puesta en marcha (cuando se deje Shopify)

1. **Stripe**: crear la cuenta en stripe.com (la abre Jose: datos personales y bancarios).
2. **Configuración**: crear `tienda-config.php` una carpeta por encima de public_html (como `clips-config.php`):
   ```php
   <?php return [
     'stripe_secreto' => 'sk_test_...',          // Desarrolladores > Claves de API
     'stripe_webhook' => 'whsec_...',            // paso 3
     'panel_hash'     => '',                     // paso 4
     'remitente'      => 'pedidos@dashcams.es',  // crear el buzón en Hostinger
     'aviso'          => 'dashcams.esp@gmail.com',
     'remite'         => "Dashcams España\nDirección de remite\nCP Ciudad (Provincia)",
   ];
   ```
3. **Webhook** en Stripe: Desarrolladores > Webhooks > añadir destino `https://dashcams.es/stripe-webhook.php`
   con los eventos `checkout.session.completed` y `checkout.session.async_payment_succeeded`. Copiar el secreto `whsec_...`.
4. **Contraseña del panel**: abrir dashcams.es/pedidos, escribir la contraseña y pegar la línea que devuelve en la configuración.
5. **Códigos de descuento**: crearlos en Stripe > Catálogo de productos > Cupones (con su código de promoción).
6. **Fotos**: copiarlas a `img/tienda/` (ibiza98.jpg, llavero-gracias-a.jpg, llavero-escudo.jpg) y cambiar `CDN` en web.html,
   porque las de Shopify desaparecen al cerrar la tienda.
7. **Políticas**: pasar envíos, devoluciones y condiciones a la web (ahora enlazan a tienda.dashcams.es/policies)
   y añadir la tienda a la política de privacidad.
8. **Pruebas** con claves `sk_test_` y tarjeta 4242 4242 4242 4242; cuando todo vaya bien, cambiar a `sk_live_`
   y a un webhook en modo real, y poner `MODO="stripe"`.

## Existencias iniciales

Las coge del catálogo (`inicial`) la primera vez; después se cambian desde el panel (pestaña Existencias).
