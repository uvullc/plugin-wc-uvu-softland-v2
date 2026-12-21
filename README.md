# UVU Softland para WooCommerce

El menú **UVU Integración → Productos Softland** permite configurar el origen del precio, las bodegas, las listas, los decimales y las reglas de publicación. En **Historial** se consultan las ejecuciones y los resultados por SKU que registra API 1.

## Instalación

1. Aplica [la migración 029](../api-uvu-core-wc-v2/database/029_plugin_product_catalog_settings.sql) después de la 028 y actualiza API 1.
2. Instala y activa el plugin en un sitio con WooCommerce, WordPress 6.5 o posterior y PHP 7.4 o posterior.
3. Abre **UVU Integración → Productos Softland → Conexión** como administrador. Ingresa la URL HTTPS de API 1 que pueda alcanzar el servidor de WordPress, por ejemplo `https://api.tuempresa.cl`, y la API key de la tienda con permiso `PRODUCT_SYNC`. Pulsa **Comprobar y guardar**.
4. Abre **Configuración** y guarda los ajustes. **Origen e inventario** y **Reglas de sincronización** tienen botones de guardado independientes.

Los usuarios con permiso para gestionar WooCommerce pueden consultar el historial y editar la configuración de productos. La edición de la URL y la clave está reservada a quienes administran las opciones de WordPress. La clave queda guardada como opción de WordPress y se utiliza en solicitudes del servidor a API 1.

En **Sincronización**, los usuarios con permiso para gestionar WooCommerce pueden ejecutar manualmente el catálogo completo, solo el stock o solo los precios. La API 1 procesa la ejecución en segundo plano y el plugin abre su detalle en **Historial**. Pulsa **Actualizar estado** para consultar el avance. La aplicación externa puede seguir iniciando y programando ejecuciones mediante API 1.

## Clientes Softland

1. Aplica la [migración 034](../api-uvu-core-wc-v2/database/034_customer_softland.sql), despliega API 2 y después API 1. La tienda y su conexión Softland deben estar activas, con una conexión habilitada inequívoca.
2. Concede `CUSTOMER_LOOKUP` y `CUSTOMER_WRITE` a la clave UVU de la tienda y verifica los permisos SQL Server según la [guía de API 1](../api-uvu-core-wc-v2/README.md#registro-y-vínculos-de-clientes-softland).
3. En **UVU Integración → Clientes Softland → Configuración**, selecciona el modo de búsqueda, el formato de `CodAux` y un cargo Softland para contactos nuevos. Habilita allí el formulario público y permite el registro en **WooCommerce → Ajustes → Cuentas y privacidad → Mi cuenta**.

El registro de **Mi cuenta** solicita nombre y apellido del contacto, RUT, región, comuna, dirección y correo. El teléfono y la razón social son opcionales. El giro aparece y se exige cuando se indica razón social, y se puede filtrar por nombre. Cuando el comprador termina de ingresar un RUT válido, el formulario consulta Softland directamente y precarga giro, región y comuna si son aplicables. Los nombres, correos, teléfonos y direcciones se ingresan en el formulario público y se pueden consultar con los permisos del panel administrativo.

Cuando el registro Softland está habilitado, el plugin escucha el alta de clientes de WooCommerce y de cuentas con rol Cliente. Programa en segundo plano la creación del auxiliar y su contacto cuando la ficha queda completa. Las altas fallidas por indisponibilidad se reintentan y aparecen en **Cuentas → En cola o reintento**. Los datos faltantes, los RUT ya existentes que necesitan validación y las incidencias definitivas aparecen en **Requiere revisión**. Desde ahí puedes completar la ficha y usar **Guardar y reintentar sincronización**, o vincular un auxiliar existente. Un alta automática verifica el RUT antes de insertar aunque la primera búsqueda se haga por `CodAux`.

En **Regiones y comunas**, abre **Editar** en la fila de la región para habilitar o desactivar la región completa y elegir sus comunas visibles. El filtro se aplica tanto al registro público como a la edición de la ficha del cliente. En **Configuración**, la ficha comercial muestra las listas de Softland disponibles y señala las que la conexión no pudo consultar. Para la condición de pago se ofrecen los códigos presentes en fichas comerciales de la empresa. El selector de formato muestra ejemplos de códigos auxiliares, incluidos los ceros iniciales.

**Guardar ficha en WordPress** guarda los datos locales. Si todavía falta el auxiliar, guarda la ficha y usa **Buscar en Softland** para vincular uno existente o crear el que falte. Configura un **Giro por defecto para personas** para poder dar de alta auxiliares sin razón social ni giro. Si la ficha ya tiene un vínculo, **Guardar y actualizar auxiliar en Softland** envía solo los campos marcados en **Configuración → Actualizar auxiliares existentes**. Los campos vacíos conservan el valor que ya está guardado en Softland. El RUT, el CodAux y el contacto conservan su identidad. Los valores comerciales se toman de la configuración de la tienda.

Para instalar esta actualización, aplica [la migración 035](../api-uvu-core-wc-v2/database/035_customer_auxiliary_updates.sql) y actualiza API 2 y API 1. La cuenta SQL Server necesita `UPDATE` en `softland.cwtauxi` para los cambios básicos y en `softland.CWTCVCL` para los comerciales. Si se habilita la condición de venta y el auxiliar no tiene ficha comercial, se puede crear con los campos marcados y los permisos de `INSERT` correspondientes.

En **Clientes Softland**, abre **Administrar vínculo** en la cuenta, completa la ficha si hace falta y busca por RUT o código auxiliar. Selecciona el contacto existente o marca la opción para crearlo. La creación de un auxiliar nuevo se confirma desde su ficha. Si el auxiliar ya se guardó y falla el contacto, puedes reintentar desde la misma cuenta. La gestión de vínculos exige el permiso WordPress `manage_woocommerce`. La configuración del registro exige además `manage_options`.

El formulario con campos de Softland se muestra en **Mi cuenta**. Una cuenta creada desde checkout u otro origen también puede quedar en cola si WooCommerce crea un cliente, y se sincroniza cuando ya dispone de los datos exigidos. Si otro formulario guarda el RUT y códigos Softland en los metadatos `billing_rut`, `billing_region_code` y `billing_commune_code`, el plugin puede reutilizarlos. Los pedidos de invitados no crean una cuenta por este flujo.
