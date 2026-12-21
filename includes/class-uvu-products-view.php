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
        echo '<div class="notice inline ' . ($error ? 'notice-error' : 'notice-success') . '"><p>'
            . esc_html($message) . '</p></div>';
    }

    public static function connection(array $connection): void {
        ?>
        <section class="uvu-admin-card uvu-admin-narrow" aria-labelledby="uvu-connection-title">
            <header class="uvu-admin-card-head"><h2 id="uvu-connection-title">Conexión con API 1</h2></header>
            <?php self::open_form('uvu_products_connect'); ?>
            <div class="uvu-admin-card-body uvu-admin-fields uvu-admin-single">
                <label for="uvu-api-url">URL de API 1
                    <input id="uvu-api-url" name="api_url" type="url" required
                        placeholder="https://api.tuempresa.cl" value="<?php echo esc_attr($connection['url'] ?? ''); ?>">
                </label>
                <div class="uvu-admin-field">
                    <label for="uvu-api-key">API key de la tienda</label>
                    <input id="uvu-api-key" name="api_key" type="password" autocomplete="new-password"
                        aria-describedby="uvu-api-key-help" <?php if (empty($connection['key'])) echo 'required'; ?>>
                    <p id="uvu-api-key-help" class="description"><?php echo empty($connection['key'])
                        ? 'Usa una API key con permiso PRODUCT_SYNC.'
                        : 'Deja este campo vacío para conservar la clave si mantienes la misma URL.'; ?></p>
                </div>
            </div>
            <footer class="uvu-admin-card-foot"><?php submit_button('Comprobar y guardar', 'primary', 'submit', false); ?></footer>
            </form>
        </section>
        <?php
    }

    public static function catalog($settings, $fields, $price_lists, $warehouses): void {
        echo '<div class="uvu-admin-grid uvu-admin-wide-left">';
        echo '<section class="uvu-admin-card" aria-labelledby="uvu-origin-title"><header class="uvu-admin-card-head">'
            . '<h2 id="uvu-origin-title">Origen e inventario</h2></header>';
        if (self::valid_data($settings, ['connection_id', 'regular_price_source', 'manage_stock', 'effective_manage_stock',
            'warehouses', 'deduct_committed_stock', 'sync_softland_categories'])) {
            if (is_array($settings['warehouses'])) self::origin_form($settings, $warehouses);
            else self::notice('API 1 devolvió una lista de bodegas inválida.', true);
        }
        echo '</section><section class="uvu-admin-card" aria-labelledby="uvu-rules-title"><header class="uvu-admin-card-head">'
            . '<h2 id="uvu-rules-title">Reglas de sincronización</h2></header>';
        if (self::valid_data($fields, array_merge(array_keys(self::UPDATE_FIELDS), ['regular_price_list_code', 'sale_price_list_code',
            'price_decimals', 'stock_decimals', 'web_disabled_action', 'softland_dimension_unit']))) {
            $options = null;
            if (is_array($price_lists) && isset($price_lists['items']) && is_array($price_lists['items'])) {
                $options = [];
                foreach ($price_lists['items'] as $item) {
                    if (!isset($item['code'], $item['name']) || !is_string($item['code']) || !is_string($item['name'])
                        || !preg_match('/\A[A-Za-z0-9_-]{1,24}\z/', $item['code'])) continue;
                    $options[$item['code']] = $item['name'] === $item['code'] ? $item['code'] : $item['name'] . ' (' . $item['code'] . ')';
                }
            }
            self::fields_form($fields, $options, is_wp_error($price_lists) ? $price_lists->get_error_message() : '');
        }
        echo '</section></div>';
    }

    private static function origin_form(array $settings, $warehouses): void {
        self::open_form('uvu_products_catalog');
        ?>
        <input type="hidden" name="connection_id" value="<?php echo esc_attr($settings['connection_id']); ?>">
        <div class="uvu-admin-card-body uvu-admin-fields">
            <label for="regular_price_source">Precio base en Softland
                <?php self::select('regular_price_source', $settings['regular_price_source'] ?? '', [
                    '' => 'Sin configurar', 'PRECIO_VTA' => 'PrecioVta (neto)', 'PRECIO_BOL' => 'PrecioBol (con IVA)',
                ]); ?>
            </label>
            <div class="uvu-admin-field">
                <label for="manage_stock">Seguimiento de stock</label>
                <?php self::select('manage_stock', $settings['manage_stock'] === null ? '' : ($settings['manage_stock'] ? '1' : '0'), [
                    '' => 'Heredar configuración', '1' => 'Activar', '0' => 'Desactivar',
                ]); ?>
                <p class="description">Valor efectivo: <?php echo esc_html($settings['effective_manage_stock'] === null
                    ? 'sin preferencia de la integración' : ($settings['effective_manage_stock'] ? 'activo' : 'inactivo')); ?>.</p>
            </div>
            <?php self::warehouse_picker($settings, $warehouses); ?>
            <div class="uvu-admin-full uvu-admin-checks uvu-admin-single">
                <?php self::checkbox('deduct_committed_stock', $settings, 'Descontar el saldo comprometido en notas de venta'); ?>
                <?php self::checkbox('sync_softland_categories', $settings, 'Usar los grupos y subgrupos de Softland'); ?>
            </div>
        </div>
        <footer class="uvu-admin-card-foot"><?php submit_button('Guardar origen e inventario', 'primary', 'submit', false); ?></footer>
        </form>
        <?php
    }

    private static function warehouse_picker(array $settings, $catalog): void {
        $saved = [];
        foreach ($settings['warehouses'] as $code) {
            if (is_string($code)) $saved[strtoupper($code)] = $code;
        }
        $available = is_array($catalog) && ($catalog['connection_id'] ?? null) === $settings['connection_id']
            && isset($catalog['items']) && is_array($catalog['items']);
        $rows = [];
        if ($available) {
            foreach ($catalog['items'] as $item) {
                if (!isset($item['code'], $item['name']) || !is_string($item['code']) || !is_string($item['name'])
                    || !preg_match('/\A[A-Za-z0-9_-]{1,24}\z/', $item['code'])) continue;
                $rows[strtoupper($item['code'])] ??= [$item['code'], $item['name']];
            }
        }
        foreach (array_diff_key($saved, $rows) as $key => $code) {
            $rows[$key] = [$code, $available ? 'No disponible en Softland' : 'Bodega guardada'];
        }
        ?>
        <details class="uvu-admin-disclosure uvu-admin-full uvu-warehouse-picker" data-uvu-warehouse-picker>
            <summary>Bodegas para stock web <span class="uvu-warehouse-count" data-uvu-warehouse-count aria-live="polite">
                <?php echo esc_html(count($saved) . ' de 20 seleccionadas'); ?>
            </span></summary>
            <div class="uvu-warehouse-body">
                <?php if ($available) { ?>
                    <input type="hidden" name="warehouse_selection" value="1">
                    <?php if ($rows) { ?>
                        <div class="uvu-admin-field" data-uvu-warehouse-filter hidden>
                            <label for="uvu-warehouse-search">Buscar bodega</label>
                            <input id="uvu-warehouse-search" type="search" placeholder="Buscar por código o nombre" autocomplete="off">
                        </div>
                    <?php } else { ?>
                        <p class="description">Softland no devolvió bodegas para esta conexión.</p>
                    <?php } ?>
                <?php } else { ?>
                    <p class="description"><?php echo esc_html(is_wp_error($catalog) ? $catalog->get_error_message() : 'No se pudieron cargar las bodegas de esta conexión.'); ?> Se conservará la selección guardada.</p>
                <?php } ?>
                <?php if ($rows) { ?>
                    <div class="uvu-warehouse-list" data-uvu-warehouse-list tabindex="0" role="group" aria-label="Bodegas de Softland">
                        <div class="uvu-warehouse-columns" aria-hidden="true"><span></span><span>Código</span><span>Bodega</span></div>
                        <?php foreach ($rows as $key => [$code, $name]) { ?>
                            <label class="uvu-warehouse-row" data-uvu-warehouse-row>
                                <input type="checkbox" name="warehouses[]" value="<?php echo esc_attr($code); ?>"<?php checked(isset($saved[$key])); disabled(!$available); ?>>
                                <span><?php echo esc_html($code); ?></span><span><?php echo esc_html($name); ?></span>
                            </label>
                        <?php } ?>
                        <p class="description uvu-warehouse-empty" data-uvu-warehouse-empty role="status" hidden>No hay bodegas que coincidan con la búsqueda.</p>
                    </div>
                <?php } ?>
                <p class="description">El stock web suma las existencias de las bodegas seleccionadas.</p>
                <p data-uvu-warehouse-limit class="description" role="status" hidden>Puedes seleccionar hasta 20 bodegas.</p>
            </div>
        </details>
        <?php
    }

    private static function fields_form(array $fields, ?array $price_options, string $price_list_error): void {
        self::open_form('uvu_products_fields');
        ?>
        <div class="uvu-admin-card-body uvu-admin-fields">
            <?php foreach (['regular_price_list_code' => ['Lista principal', 'Usar el precio base de Softland'],
                'sale_price_list_code' => ['Lista de oferta', 'Sin lista de oferta']] as $key => [$label, $empty]) {
                $saved = $fields[$key] ?? '';
                $options = ['' => $empty] + ($price_options ?? []);
                if ($saved !== '' && !isset($options[$saved])) {
                    $options[$saved] = $saved . ($price_options === null ? ' (guardada)' : ' (guardada, fuera del catálogo vigente)');
                }
                ?>
                <label for="<?php echo esc_attr($key); ?>"><?php echo esc_html($label); ?>
                    <?php self::select($key, $saved, $options, $price_options === null); ?>
                </label>
            <?php } ?>
            <?php if ($price_options === null) { ?>
                <p class="description uvu-admin-full"><?php echo esc_html($price_list_error ?: 'No se pudieron cargar las listas de Softland.'); ?> Se conservarán las selecciones guardadas.</p>
            <?php } ?>
            <label for="price_decimals">Decimales del precio
                <?php self::select('price_decimals', $fields['price_decimals'] ?? '', ['' => 'Conservar precisión de Softland'] + range(0, 8)); ?>
            </label>
            <div class="uvu-admin-field">
                <label for="stock_decimals">Decimales del stock</label>
                <?php self::select('stock_decimals', $fields['stock_decimals'], range(0, 6)); ?>
                <p class="description">El stock fraccionario requiere que WooCommerce acepte cantidades decimales.</p>
            </div>
            <label class="uvu-admin-full" for="web_disabled_action">Al desmarcar Para Web
                <?php self::select('web_disabled_action', $fields['web_disabled_action'], [
                    'KEEP' => 'Conservar publicación', 'DRAFT' => 'Pasar a borrador',
                ]); ?>
            </label>
            <label class="uvu-admin-full" for="softland_dimension_unit">Unidad de dimensiones en Softland
                <?php self::select('softland_dimension_unit', $fields['softland_dimension_unit'] ?? '', [
                    '' => 'Sin configurar', 'm' => 'Metros', 'cm' => 'Centímetros', 'mm' => 'Milímetros',
                    'in' => 'Pulgadas', 'yd' => 'Yardas',
                ]); ?>
            </label>
            <details class="uvu-admin-full uvu-admin-disclosure">
                <summary>Campos de productos existentes</summary>
                <fieldset class="uvu-admin-checks">
                    <legend class="screen-reader-text">Actualizar en productos existentes</legend>
                    <?php foreach (self::UPDATE_FIELDS as $key => $label) self::checkbox($key, $fields, $label); ?>
                </fieldset>
            </details>
        </div>
        <footer class="uvu-admin-card-foot"><?php submit_button('Guardar reglas', 'primary', 'submit', false); ?></footer>
        </form>
        <?php
    }

    public static function sync(): void {
        $actions = [
            'CATALOG' => ['Catálogo completo', '▦', 'Sincronizar catálogo completo',
                'Crea y publica productos simples habilitados para web en Softland y actualiza los existentes según la configuración de la tienda.'],
            'STOCK' => ['Solo stock', '↕', 'Sincronizar solo stock',
                'Actualiza las cantidades de los productos existentes con seguimiento de inventario.'],
            'PRICES' => ['Solo precios', '$', 'Sincronizar solo precios',
                'Actualiza los precios normales y de oferta habilitados de los productos existentes.'],
        ];
        echo '<header class="uvu-admin-hero"><div><h2>Ejecutar una sincronización</h2>'
            . '<p>Elige qué información actualizar en WooCommerce.</p></div><a class="button" href="'
            . esc_url(UVU_Products_Admin::url('history')) . '">Ver historial <span aria-hidden="true">&rarr;</span></a></header>'
            . '<div class="uvu-admin-grid uvu-admin-three">';
        foreach ($actions as $mode => [$title, $icon, $label, $description]) {
            echo '<section class="uvu-admin-card uvu-admin-sync-card"><div class="uvu-admin-card-body">'
                . '<span class="uvu-admin-icon" aria-hidden="true">' . esc_html($icon) . '</span>'
                . '<h3>' . esc_html($title) . '</h3><p>' . esc_html($description) . '</p></div><div class="uvu-admin-card-foot">';
            self::open_form('uvu_products_start_sync');
            echo '<input type="hidden" name="mode" value="' . esc_attr($mode) . '">';
            submit_button($label, $mode === 'CATALOG' ? 'primary' : 'secondary', 'submit', false);
            echo '</form></div></section>';
        }
        echo '</div>';
    }
    public static function history($result, int $offset, string $sync_id): void {
        if (!self::valid_data($result, ['items', 'next_offset'])) return;
        if (!is_array($result['items'])) {
            self::notice('API 1 devolvió un historial inválido.', true);
            return;
        }
        if ($sync_id !== '') {
            $phase = $result['phase'] ?? '';
            echo '<a class="uvu-admin-back" href="' . esc_url(UVU_Products_Admin::url('history')) . '">← Volver al historial</a>'
                . '<header class="uvu-admin-hero"><div><h2>' . esc_html(self::mode($result['mode'] ?? '')) . '</h2><p>'
                . esc_html((string) ($result['total'] ?? 0)) . ' productos · <code>' . esc_html($sync_id) . '</code></p>';
            $failure = $result['diagnostic']['cause'] ?? $result['reason'] ?? '';
            if (is_string($failure) && $failure !== '') echo '<p>Motivo: <code>' . esc_html($failure) . '</code></p>';
            echo '</div><div class="uvu-admin-actions">';
            self::state_badge($phase);
            if (in_array($phase, ['READING', 'WRITING'], true)) {
                echo '<a class="button" href="' . esc_url(UVU_Products_Admin::url('history', ['sync_id' => $sync_id, 'offset' => $offset]))
                    . '">Actualizar estado</a>';
            }
            echo '</div></header><section class="uvu-admin-card"><header class="uvu-admin-card-head"><h2>Resultado por SKU</h2></header>';
            self::item_table($result['items']);
        } else {
            echo '<section class="uvu-admin-card"><header class="uvu-admin-card-head"><h2>Historial de sincronizaciones</h2></header>';
            self::history_table($result['items']);
        }
        $parameters = $sync_id === '' ? [] : ['sync_id' => $sync_id];
        $next = is_int($result['next_offset']) && $result['next_offset'] > $offset;
        if ($offset > 0 || $next) {
            echo '<nav class="uvu-admin-card-foot uvu-admin-actions" aria-label="Páginas del historial">';
            if ($offset > 0) echo '<a class="button" href="' . esc_url(UVU_Products_Admin::url('history', $parameters + ['offset' => max(0, $offset - 25)])) . '">Anterior</a>';
            if ($next) echo '<a class="button" href="' . esc_url(UVU_Products_Admin::url('history', $parameters + ['offset' => $result['next_offset']])) . '">Siguiente</a>';
            echo '</nav>';
        }
        echo '</section>';
    }

    private static function history_table(array $items): void {
        ?>
        <div class="uvu-admin-scroll"><table class="widefat uvu-admin-table">
            <thead><tr><th scope="col">Inicio</th><th scope="col">Tipo</th><th scope="col">Estado</th><th scope="col">Avance</th><th scope="col">Detalle</th></tr></thead>
            <tbody>
            <?php if (!$items) echo '<tr><td colspan="5">Todavía no hay sincronizaciones.</td></tr>'; ?>
            <?php foreach ($items as $item) {
                $date = strtotime($item['created_at'] ?? '');
                $done = $item['progress_done'] ?? 0;
                $total = $item['progress_total'] ?? null;
                ?>
                <tr>
                    <td><?php echo esc_html($date === false ? '—' : wp_date('d/m/Y H:i', $date)); ?></td>
                    <td><?php echo esc_html(self::mode($item['mode'] ?? '')); ?></td>
                    <td><?php self::state_badge($item['phase'] ?? ''); ?></td>
                    <td class="uvu-admin-progress"><?php
                        if (is_numeric($done) && is_numeric($total) && $total > 0) {
                            echo '<progress aria-hidden="true" value="' . esc_attr(max(0, min($done, $total)))
                                . '" max="' . esc_attr($total) . '"></progress>';
                        }
                        echo esc_html($done . ' / ' . ($total ?? '—'));
                    ?></td>
                    <td><a href="<?php echo esc_url(UVU_Products_Admin::url('history', ['sync_id' => $item['sync_id']])); ?>">Ver resultado</a></td>
                </tr>
            <?php } ?>
            </tbody>
        </table></div>
        <?php
    }

    private static function item_table(array $items): void {
        ?>
        <div class="uvu-admin-scroll"><table class="widefat uvu-admin-table">
            <thead><tr><th scope="col">SKU</th><th scope="col">Resultado</th><th scope="col">Stock publicado</th><th scope="col">Precio normal</th><th scope="col">Precio de oferta</th><th scope="col">Motivo</th></tr></thead>
            <tbody>
            <?php if (!$items) echo '<tr><td colspan="6">Aún no hay resultados por SKU.</td></tr>'; ?>
            <?php foreach ($items as $item) { ?>
                <tr>
                    <td><?php echo esc_html($item['sku']); ?></td>
                    <td><?php self::state_badge($item['status'] ?? ''); ?></td>
                    <td><?php echo esc_html((string) ($item['published_stock'] ?? '—')); ?></td>
                    <td><?php echo esc_html($item['regular_price'] ?? '—'); ?></td>
                    <td><?php echo esc_html(($item['sale_price'] ?? null) === '' ? 'Retirado' : ($item['sale_price'] ?? '—')); ?></td>
                    <td><?php echo esc_html($item['reason'] ?? $item['shipping_reason']
                        ?? (($item['mapping_status'] ?? '') === 'CONFLICT' ? 'Conflicto de vínculo' : '—')); ?></td>
                </tr>
            <?php } ?>
            </tbody>
        </table></div>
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

    private static function select(string $name, $current, array $options, bool $disabled = false): void {
        echo '<select id="' . esc_attr($name) . '" name="' . esc_attr($name) . '"' . ($disabled ? ' disabled' : '') . '>';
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

    public static function badge(string $label, string $tone = 'neutral'): void {
        echo '<span class="uvu-admin-badge is-' . esc_attr($tone) . '">' . esc_html($label) . '</span>';
    }

    private static function state_badge(string $state): void {
        $tone = [
            'COMPLETED' => 'success', 'CREATED' => 'success', 'UPDATED' => 'success',
            'COMPLETED_WITH_ISSUES' => 'warning', 'REVIEW' => 'warning', 'UNKNOWN' => 'warning',
            'FAILED' => 'error', 'READING' => 'progress', 'WRITING' => 'progress', 'PENDING' => 'progress',
        ][$state] ?? 'neutral';
        self::badge(self::state($state), $tone);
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
