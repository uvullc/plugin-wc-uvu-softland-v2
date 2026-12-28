# UVU Softland para WooCommerce · 1.0.0

[Historial de cambios](CHANGELOG.md)

Integra una tienda WooCommerce con Softland desde el menú **Integración** de WordPress.

## Funciones

- **Productos Softland**. Sincroniza el catálogo, el stock o los precios y consulta el resultado en **Historial**.
- **Clientes Softland**. Consulta el estado de las cuentas de WooCommerce y administra su vínculo con auxiliares y contactos de Softland.
- **Ventas Softland**. Configura el envío de pedidos pagados como notas de venta y consulta su estado y folio en el historial.

## Instalación y actualizaciones

1. Descarga el ZIP instalable de [GitHub Releases](https://github.com/uvullc/plugin-wc-uvu-softland-v2/releases).
2. En WordPress, ve a **Plugins → Añadir nuevo → Subir plugin**, selecciona el ZIP y activa el plugin.
3. Abre **Integración**. Si tu tienda aún no está conectada, solicita a tu equipo de soporte los datos de configuración.

Las nuevas versiones aparecen en **Plugins → Plugins instalados** cuando hay una actualización disponible.

**Requisitos**. WordPress 6.5 o superior, PHP 7.4 o superior y WooCommerce activo.

## Configuración de ventas en 1.0.0

Antes de actualizar, pausa los envíos y revisa los pedidos pendientes. Actualiza primero API Softland, después API Core y por último el plugin. En **Integración → Ventas Softland → Configuración**, selecciona un usuario desbloqueado de la empresa y guarda la configuración antes de reanudar los envíos.

- Con **Aprobar automáticamente** activo, se registra la aprobación con el mismo usuario que genera la nota.
- Con la opción desactivada, la nota queda pendiente de aprobación en Softland. El cálculo de stock comprometido de la integración solo incluye notas aprobadas.

El envío automático requiere una cuenta registrada, pago informado y estado procesando o completado. Se excluye el pago contra entrega. Revisa en **Historial** los pedidos pagados antes de la activación o durante una pausa. Confirma que no tengan folio antes de solicitar un envío manual.
