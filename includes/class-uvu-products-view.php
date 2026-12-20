<?php

defined('ABSPATH') || exit;

final class UVU_Products_View {
    public const UPDATE_FIELDS = [
        'update_name' => 'Nombre',
        'update_regular_price' => 'Precio normal',
        'update_sale_price' => 'Precio de oferta',
        'update_stock' => 'Inventario',
        'update_status' => 'Estado de publicación',
        'update_categories' => 'Categorías',
        'update_shipping' => 'Peso y dimensiones de envío',
    ];

    public static function notice(string $message, bool $error): void {
        echo '<div class="notice ' . ($error ? 'notice-error' : 'notice-success') . '"><p>'
            . esc_html($message) . '</p></div>';
    }

    public static function connection(array $connection): void {
        ?>
        <h2>Conexión con API 1</h2>
        <?php self::open_form('uvu_products_connect'); ?>
        <table class="form-table" role="presentation">
            <tr>
                <th scope="row"><label for="uvu-api-url">URL de API 1</label></th>
                <td><input id="uvu-api-url" name="api_url" type="url" class="regular-text" required
                    placeholder="https://api.tuempresa.cl" value="<?php echo esc_attr($connection['url'] ?? ''); ?>"></td>
            </tr>
            <tr>
                <th scope="row"><label for="uvu-api-key">API key de la tienda</label></th>
                <td>
                    <input id="uvu-api-key" name="api_key" type="password" class="regular-text" autocomplete="new-password"
                        <?php if (empty($connection['key'])) { echo 'required'; } ?>>
                    <p class="description"><?php echo empty($connection['key'])
                        ? 'Usa una API key con permiso PRODUCT_SYNC.'
                        : 'La clave está guardada. Déjala vacía para seguir usando la misma URL y clave.'; ?></p>
                </td>
            </tr>
        </table>
        <?php submit_button('Comprobar y guardar'); ?>
        </form>
        <?php
    }

    public static function catalog($settings, $fields): void {
        echo '<h2>Origen e inventario</h2>';
        if (self::valid_data($settings, ['connection_id', 'regular_price_source', 'manage_stock', 'effective_manage_stock',
            'warehouses', 'deduct_committed_stock', 'sync_softland_categories'])) {
            if (is_array($settings['warehouses'])) {
                self::origin_form($settings);
            } else {
                self::notice('API 1 devolvió una lista de bodegas inválida.', true);
            }
        }
        echo '<hr><h2>Reglas de sincronización</h2>';
        if (self::valid_data($fields, array_merge(array_keys(self::UPDATE_FIELDS), ['regular_price_list_code', 'sale_price_list_code',
            'price_decimals', 'stock_decimals', 'web_disabled_action', 'softland_dimension_unit']))) {
            self::fields_form($fields);
        }
    }

    private static function origin_form(array $settings): void {
        self::open_form('uvu_products_catalog');
        ?>
        <input type="hidden" name="connection_id" value="<?php echo esc_attr($settings['connection_id']); ?>">
        <table class="form-table" role="presentation">
            <tr>
                <th scope="row"><label for="regular_price_source">Precio base en Softland</label></th>
                <td><?php self::select('regular_price_source', $settings['regular_price_source'] ?? '', [
                    '' => 'Sin configurar', 'PRECIO_VTA' => 'PrecioVta (neto)', 'PRECIO_BOL' => 'PrecioBol (con IVA)',
                ]); ?></td>
            </tr>
            <tr>
                <th scope="row"><label for="manage_stock">Seguimiento de stock</label></th>
                <td>
                    <?php self::select('manage_stock', $settings['manage_stock'] === null ? '' : ($settings['manage_stock'] ? '1' : '0'), [
                        '' => 'Heredar configuración', '1' => 'Activar', '0' => 'Desactivar',
                    ]); ?>
                    <p class="description">Valor efectivo: <?php echo esc_html($settings['effective_manage_stock'] === null
                        ? 'sin preferencia de la integración' : ($settings['effective_manage_stock'] ? 'activo' : 'inactivo')); ?>.</p>
                </td>
            </tr>
            <tr>
                <th scope="row"><label for="uvu-warehouses">Bodegas para stock web</label></th>
                <td>
                    <textarea id="uvu-warehouses" name="warehouses" rows="3" class="regular-text"
                        aria-describedby="uvu-warehouses-help"><?php echo esc_textarea(implode("\n", $settings['warehouses'])); ?></textarea>
                    <p id="uvu-warehouses-help" class="description">Ingresa hasta 20 códigos de Softland, separados por comas o saltos de línea.</p>
                </td>
            </tr>
            <tr>
                <th scope="row">Stock comprometido</th>
                <td><?php self::checkbox('deduct_committed_stock', $settings, 'Descontar el saldo comprometido en notas de venta'); ?></td>
            </tr>
            <tr>
                <th scope="row">Categorías de origen</th>
                <td><?php self::checkbox('sync_softland_categories', $settings, 'Usar los grupos y subgrupos de Softland'); ?></td>
            </tr>
        </table>
        <?php submit_button('Guardar origen e inventario'); ?>
        </form>
        <?php
    }

    private static function fields_form(array $fields): void {
        self::open_form('uvu_products_fields');
        ?>
        <table class="form-table" role="presentation">
            <tr>
                <th scope="row" id="uvu-update-label">Actualizar en productos existentes</th>
                <td>
                    <fieldset aria-labelledby="uvu-update-label">
                        <?php foreach (self::UPDATE_FIELDS as $key => $label) {
                            self::checkbox($key, $fields, $label);
                            echo '<br>';
                        } ?>
                    </fieldset>
                </td>
            </tr>
            <?php foreach (['regular_price_list_code' => 'Lista principal', 'sale_price_list_code' => 'Lista de oferta'] as $key => $label) { ?>
                <tr>
                    <th scope="row"><label for="<?php echo esc_attr($key); ?>"><?php echo esc_html($label); ?></label></th>
                    <td><input id="<?php echo esc_attr($key); ?>" name="<?php echo esc_attr($key); ?>" type="text"
                        maxlength="24" pattern="[A-Za-z0-9_\-]{1,24}" class="regular-text"
                        value="<?php echo esc_attr($fields[$key] ?? ''); ?>"></td>
                </tr>
            <?php } ?>
            <tr>
                <th scope="row"><label for="price_decimals">Decimales del precio</label></th>
                <td><?php self::select('price_decimals', $fields['price_decimals'] ?? '', ['' => 'Conservar precisión de Softland'] + range(0, 8)); ?></td>
            </tr>
            <tr>
                <th scope="row"><label for="stock_decimals">Decimales del stock</label></th>
                <td>
                    <?php self::select('stock_decimals', $fields['stock_decimals'], range(0, 6)); ?>
                    <p class="description">El stock fraccionario requiere que WooCommerce acepte cantidades decimales.</p>
                </td>
            </tr>
            <tr>
                <th scope="row"><label for="softland_dimension_unit">Unidad de dimensiones en Softland</label></th>
                <td><?php self::select('softland_dimension_unit', $fields['softland_dimension_unit'] ?? '', [
                    '' => 'Sin configurar', 'm' => 'Metros', 'cm' => 'Centímetros', 'mm' => 'Milímetros',
                    'in' => 'Pulgadas', 'yd' => 'Yardas',
                ]); ?></td>
            </tr>
            <tr>
                <th scope="row"><label for="web_disabled_action">Al desmarcar Para Web</label></th>
                <td><?php self::select('web_disabled_action', $fields['web_disabled_action'], [
                    'KEEP' => 'Conservar publicación', 'DRAFT' => 'Pasar a borrador',
                ]); ?></td>
            </tr>
        </table>
        <?php submit_button('Guardar reglas'); ?>
        </form>
        <?php
    }

    public static function sync(): void {
        $actions = [
            'CATALOG' => ['Sincronizar catálogo completo', 'Crea y publica productos simples habilitados para web en Softland y actualiza los existentes según la configuración de la tienda.'],
            'STOCK' => ['Sincronizar solo stock', 'Actualiza las cantidades de productos existentes que tienen seguimiento de inventario.'],
            'PRICES' => ['Sincronizar solo precios', 'Actualiza los precios normales y de oferta habilitados de productos existentes.'],
        ];
        echo '<h2>Ejecutar una sincronización</h2>';
        foreach ($actions as $mode => [$label, $description]) {
            self::open_form('uvu_products_start_sync');
            echo '<input type="hidden" name="mode" value="' . esc_attr($mode) . '">';
            echo '<p>' . esc_html($description) . '</p>';
            submit_button($label, $mode === 'CATALOG' ? 'primary' : 'secondary', 'submit', false);
            echo '</form>';
        }
    }

    public static function history($result, int $offset, string $sync_id): void {
        if (!self::valid_data($result, ['items', 'next_offset'])) {
            return;
        }
        if (!is_array($result['items'])) {
            self::notice('API 1 devolvió un historial inválido.', true);
            return;
        }
        if ($sync_id !== '') {
            echo '<p><a href="' . esc_url(UVU_Products_Admin::url('history')) . '">Volver al historial</a></p>';
            echo '<h2>Resultado de la sincronización</h2><p><code>' . esc_html($sync_id) . '</code></p>';
            echo '<p>' . esc_html(self::mode($result['mode'] ?? '')) . ' · '
                . esc_html(self::state($result['phase'] ?? '')) . ' · '
                . esc_html((string) ($result['total'] ?? 0)) . ' productos</p>';
            if (in_array($result['phase'] ?? '', ['READING', 'WRITING'], true)) {
                echo '<p><a class="button" href="' . esc_url(UVU_Products_Admin::url('history', ['sync_id' => $sync_id, 'offset' => $offset]))
                    . '">Actualizar estado</a></p>';
            }
            $failure = $result['diagnostic']['cause'] ?? $result['reason'] ?? '';
            if (is_string($failure) && $failure !== '') {
                echo '<p>Motivo: <code>' . esc_html($failure) . '</code></p>';
            }
            self::item_table($result['items']);
        } else {
            echo '<h2>Historial de sincronizaciones</h2>';
            self::history_table($result['items']);
        }
        $parameters = $sync_id === '' ? [] : ['sync_id' => $sync_id];
        echo '<p>';
        if ($offset > 0) {
            echo '<a class="button" href="' . esc_url(UVU_Products_Admin::url('history', $parameters + ['offset' => max(0, $offset - 25)]))
                . '">Anterior</a> ';
        }
        if (is_int($result['next_offset']) && $result['next_offset'] > $offset) {
            echo '<a class="button" href="' . esc_url(UVU_Products_Admin::url('history', $parameters + ['offset' => $result['next_offset']]))
                . '">Siguiente</a>';
        }
        echo '</p>';
    }

    private static function history_table(array $items): void {
        ?>
        <table class="widefat striped">
            <thead><tr><th scope="col">Inicio</th><th scope="col">Tipo</th><th scope="col">Estado</th><th scope="col">Avance</th><th scope="col">Detalle</th></tr></thead>
            <tbody>
            <?php if (!$items) { echo '<tr><td colspan="5">Todavía no hay sincronizaciones.</td></tr>'; } ?>
            <?php foreach ($items as $item) {
                $date = strtotime($item['created_at'] ?? '');
                ?>
                <tr>
                    <td><?php echo esc_html($date === false ? '—' : wp_date('d/m/Y H:i', $date)); ?></td>
                    <td><?php echo esc_html(self::mode($item['mode'] ?? '')); ?></td>
                    <td><?php echo esc_html(self::state($item['phase'] ?? '')); ?></td>
                    <td><?php echo esc_html((string) ($item['progress_done'] ?? 0) . ' / ' . ($item['progress_total'] ?? '—')); ?></td>
                    <td><a href="<?php echo esc_url(UVU_Products_Admin::url('history', ['sync_id' => $item['sync_id']])); ?>">Ver resultado</a></td>
                </tr>
            <?php } ?>
            </tbody>
        </table>
        <?php
    }

    private static function item_table(array $items): void {
        ?>
        <table class="widefat striped">
            <thead><tr><th scope="col">SKU</th><th scope="col">Resultado</th><th scope="col">Stock publicado</th><th scope="col">Precio normal</th><th scope="col">Precio de oferta</th><th scope="col">Motivo</th></tr></thead>
            <tbody>
            <?php if (!$items) { echo '<tr><td colspan="6">Aún no hay resultados por SKU.</td></tr>'; } ?>
            <?php foreach ($items as $item) { ?>
                <tr>
                    <td><?php echo esc_html($item['sku']); ?></td>
                    <td><?php echo esc_html(self::state($item['status'] ?? '')); ?></td>
                    <td><?php echo esc_html((string) ($item['published_stock'] ?? '—')); ?></td>
                    <td><?php echo esc_html($item['regular_price'] ?? '—'); ?></td>
                    <td><?php echo esc_html(($item['sale_price'] ?? null) === '' ? 'Retirado' : ($item['sale_price'] ?? '—')); ?></td>
                    <td><?php echo esc_html($item['reason'] ?? $item['shipping_reason']
                        ?? (($item['mapping_status'] ?? '') === 'CONFLICT' ? 'Conflicto de vínculo' : '—')); ?></td>
                </tr>
            <?php } ?>
            </tbody>
        </table>
        <?php
    }

    private static function open_form(string $action): void {
        echo '<form method="post" action="' . esc_url(admin_url('admin-post.php')) . '">';
        echo '<input type="hidden" name="action" value="' . esc_attr($action) . '">';
        wp_nonce_field($action);
    }

    private static function checkbox(string $name, array $data, string $label): void {
        echo '<label><input name="' . esc_attr($name) . '" type="checkbox" value="1"'
            . checked(true, $data[$name], false) . '> ' . esc_html($label) . '</label>';
    }

    private static function select(string $name, $current, array $options): void {
        echo '<select id="' . esc_attr($name) . '" name="' . esc_attr($name) . '">';
        foreach ($options as $value => $label) {
            echo '<option value="' . esc_attr((string) $value) . '"' . selected((string) $current, (string) $value, false)
                . '>' . esc_html((string) $label) . '</option>';
        }
        echo '</select>';
    }

    private static function valid_data($response, array $keys): bool {
        if (is_wp_error($response)) {
            self::notice($response->get_error_message(), true);
            return false;
        }
        foreach ($keys as $key) {
            if (!is_array($response) || !array_key_exists($key, $response)) {
                self::notice('La respuesta de API 1 está incompleta. Comprueba que esté actualizada.', true);
                return false;
            }
        }
        return true;
    }

    private static function mode(string $mode): string {
        return ['STOCK' => 'Stock', 'PRICES' => 'Precios', 'CATALOG' => 'Catálogo completo'][$mode] ?? '—';
    }

    private static function state(string $state): string {
        return [
            'READING' => 'Leyendo catálogos', 'WRITING' => 'Actualizando', 'COMPLETED' => 'Completada',
            'COMPLETED_WITH_ISSUES' => 'Completada con avisos', 'FAILED' => 'Falló', 'SKIPPED' => 'Omitido',
            'CREATED' => 'Creado', 'UPDATED' => 'Actualizado', 'REVIEW' => 'En revisión',
            'PENDING' => 'Pendiente', 'UNKNOWN' => 'Sin confirmar', 'NOT_SENT' => 'Sin enviar',
        ][$state] ?? '—';
    }
}
