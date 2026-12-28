# M4 · Pruebas de integración

En cada PR, push a develop, release o main y etiqueta de versión, el flujo package-release valida sintaxis, actualizador y el contenido del ZIP. El borrador depende del resultado del trabajo integration y solo se crea con etiquetas de versión. Los dos repositorios de API tienen sus propios flujos de npm ci y npm test con Node 24. Verificar ambos resultados por separado antes de etiquetar.

## Repetición local con PowerShell 7

Utilizar una carpeta desechable con WordPress 6.9.4 sin wp-config.php ni otros plugins salvo WooCommerce 10.6.1 en wp-content/plugins/woocommerce. Preparar MariaDB 10.6 temporal en 127.0.0.1 puerto 56831 con base uvu_m4 vacía. La cuenta root usa UVU_M4_PASSWORD del proceso. No usar credenciales reales. Requiere PHP con mysqli y extensiones habituales de WooCommerce.

~~~powershell
$zip = ./scripts/package-release.ps1 -OutputDirectory (Join-Path $env:TEMP ([guid]::NewGuid()))
./tests/integration.ps1 -Root RUTA_WP_TEMPORAL -Baseline RUTA_ZIP_0.2.25 -Candidate $zip
~~~

El runner genera wp-config.php, instala WordPress con un prefijo nuevo por escenario y activa WooCommerce y el plugin. Descartar la carpeta y la base temporales al finalizar. No apuntar a un sitio existente. En CI el ZIP base se reconstruye desde el tag v0.2.25.

## Evidencia local de la fase 03

Pasaron la instalación limpia y el reemplazo de archivos desde el ZIP distribuido 0.2.25, cada uno con HPOS activo e inactivo. PHP 8.2.27 y MariaDB 10.6.23. El candidato usa la cabecera 1.0.0.

La prueba usa WC_Order y persistencia reales, invoca los manejadores PHP de checkout clásico y de bloques y simula los catálogos de facturación en caché. Comprueba configuración y pendientes tras actualizar, eventos de cliente repetidos, confirmación desfasada, factura incompleta, boleta, factura al reintentar, limpieza de datos al volver a boleta y conservación del pedido sin respuesta de Core. No prueba el navegador, el reemplazo mediante el actualizador real de WordPress, pasarelas, comunicación con APIs ni escrituras en Softland. Validar esos recorridos en QA.

## B1 · versión de recursos

La cabecera Version del archivo principal determina UVU_SOFTLAND_VERSION, las versiones registradas de estilos y scripts, el parámetro ver del icono de menú y el nombre del ZIP. Cambiar la cabecera al preparar cada versión. La prueba de integración compara la versión registrada en WordPress de cada CSS y JS empaquetado con la cabecera. Se probaron los cuatro escenarios con el paquete 1.0.0 y el ZIP anterior 0.2.25. Repetir con el artefacto definitivo y comprobar en QA la caché del navegador y del CDN, si aplica.
