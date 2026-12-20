# UVU Softland para WooCommerce

El menú **WooCommerce → Productos Softland** permite configurar el origen del precio, las bodegas, las listas, los decimales y las reglas de publicación. En **Historial** se consultan las ejecuciones y los resultados por SKU que registra API 1.

## Instalación

1. Aplica [la migración 029](../api-uvu-core-wc-v2/database/029_plugin_product_catalog_settings.sql) después de la 028 y actualiza API 1.
2. Instala y activa el plugin en un sitio con WooCommerce, WordPress 6.5 o posterior y PHP 7.4 o posterior.
3. Abre **WooCommerce → Productos Softland → Conexión** como administrador. Ingresa la URL HTTPS de API 1 que pueda alcanzar el servidor de WordPress, por ejemplo `https://api.tuempresa.cl`, y la API key de la tienda con permiso `PRODUCT_SYNC`. Pulsa **Comprobar y guardar**.
4. Abre **Configuración** y guarda los ajustes. **Origen e inventario** y **Reglas de sincronización** tienen botones de guardado independientes.

Los usuarios con permiso para gestionar WooCommerce pueden consultar el historial y editar la configuración de productos. La edición de la URL y la clave está reservada a quienes administran las opciones de WordPress. La clave queda guardada como opción de WordPress y se utiliza en solicitudes del servidor a API 1.

La aplicación externa inicia y programa las sincronizaciones mediante API 1. En el plugin se consulta el avance recargando **Historial** o el detalle de una ejecución.
