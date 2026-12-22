<?php

defined('ABSPATH') || exit;

final class UVU_Sales_History {
    private const PAGE_SIZE = 25;
    private const STATES = [
        'NOT_SENT' => 'Sin envío', 'PENDING' => 'Pendiente', 'RUNNING' => 'En proceso',
        'WAITING_CUSTOMER' => 'Esperando vínculo', 'RETRY_PENDING' => 'Reintento programado',
        'REVIEW_REQUIRED' => 'Requiere revisión', 'SENT' => 'Enviado', 'IGNORED' => 'No elegible',
    ];
    private const CUSTOMERS = ['guest' => 'Invitado', 'unlinked' => 'Sin vínculo', 'linked' => 'Vinculado'];
    private const SORT = ['date' => 'Fecha', 'total' => 'Total', 'status' => 'Estado del pedido',
        'customer' => 'Estado del cliente', 'sync' => 'Estado en Softland'];

    public static function eligible($order): bool {
        return $order instanceof WC_Order && $order->get_type() === 'shop_order' && $order->get_customer_id()
            && $order->has_status(['processing', 'completed']) && $order->get_date_paid() && $order->get_payment_method() !== 'cod';
    }

    public static function render(): void {
        if (!function_exists('wc_get_orders')) {
            UVU_Products_View::notice('WooCommerce debe estar activo para consultar los pedidos.', true);
            return;
        }
        $statuses = wc_get_order_statuses();
        $filters = self::filters($statuses);
        self::filter_form($filters, $statuses);
        if ($filters['from'] && $filters['to'] && $filters['from'] > $filters['to']) {
            UVU_Products_View::notice('La fecha inicial debe ser anterior o igual a la final.', true);
            return;
        }
        $needs_links = $filters['sort'] === 'customer' || in_array($filters['customer'], ['linked','unlinked'], true);
        $needs_states = $filters['sort'] === 'sync' || $filters['sync'] !== '';
        $index = $needs_links || $needs_states
            ? UVU_Sales::api('POST', '/history-index', ['links' => $needs_links, 'states' => $needs_states]) : [];
        if (is_wp_error($index)) {
            UVU_Products_View::notice($index->get_error_message(), true);
            return;
        }
        $result = self::find_orders($filters, $index);
        if ($filters['page_num'] > max(1, (int) $result->max_num_pages)) {
            $filters['page_num'] = max(1, (int) $result->max_num_pages);
            $result = self::find_orders($filters, $index);
        }
        $orders = $result->orders;
        $customer_ids = array_values(array_unique(array_filter(array_map(static function ($order) {
            return (int) $order->get_customer_id();
        }, $orders))));
        $details = $orders ? UVU_Sales::api('POST', '/history', [
            'order_ids' => array_map(static function ($order) { return (int) $order->get_id(); }, $orders),
            'customer_ids' => $customer_ids,
        ]) : [];
        $available = !is_wp_error($details);
        if (!$available) {
            UVU_Products_View::notice($details->get_error_message(), true);
            $details = [];
        }
        $by_order = array_column($details['orders'] ?? [], null, 'order_id');
        $links = [];
        foreach ($details['links'] ?? [] as $link) {
            if (($link['status'] ?? '') === 'ACTIVE' && !empty($link['contact_ref'])) {
                $links[$link['customer_id']][] = $link;
            }
        }
        echo '<div class="uvu-admin-card uvu-admin-scroll"><table class="widefat striped uvu-admin-table"><thead><tr>';
        foreach (['Pedido','Fecha','Total','Estado del pedido','Estado del cliente','Auxiliar','Estado en Softland','Folio','Detalle','Acción'] as $heading) {
            echo '<th scope="col">' . esc_html($heading) . '</th>';
        }
        echo '</tr></thead><tbody>';
        if (!$orders) echo '<tr><td colspan="10">No se encontraron pedidos con estos filtros.</td></tr>';
        foreach ($orders as $order) {
            $customer = $order->get_customer_id();
            $active = $links[$customer] ?? [];
            self::row($order, $by_order[$order->get_id()] ?? [], count($active) === 1 ? $active[0] : [], $available);
        }
        echo '</tbody></table></div>';
        self::pagination($filters, (int) $result->max_num_pages, (int) $result->total);
    }

    private static function filters(array $statuses): array {
        $values = [];
        foreach (['search', 'from', 'to', 'status', 'customer', 'sync', 'sort', 'direction'] as $field) {
            $values[$field] = isset($_GET[$field]) && is_string($_GET[$field]) ? sanitize_text_field(wp_unslash($_GET[$field])) : '';
        }
        foreach (['status' => $statuses, 'customer' => self::CUSTOMERS, 'sync' => self::STATES, 'sort' => self::SORT] as $field => $allowed) {
            if (!isset($allowed[$values[$field]])) $values[$field] = $field === 'sort' ? 'date' : '';
        }
        foreach (['from', 'to'] as $field) {
            $date = DateTimeImmutable::createFromFormat('!Y-m-d', $values[$field]);
            if (!$date || $date->format('Y-m-d') !== $values[$field]) $values[$field] = '';
        }
        $values['direction'] = $values['direction'] === 'asc' ? 'asc' : 'desc';
        $values['page_num'] = isset($_GET['page_num']) && is_scalar($_GET['page_num']) ? max(1, absint($_GET['page_num'])) : 1;
        return $values;
    }

    private static function filter_form(array $filters, array $statuses): void {
        $advanced_count = (int) ($filters['customer'] !== '') + (int) ($filters['sync'] !== '')
            + (int) ($filters['sort'] !== 'date' || $filters['direction'] !== 'desc');
        echo '<form method="get" action="' . esc_url(admin_url('admin.php')) . '" class="uvu-admin-card uvu-sales-filters">'
            . '<input type="hidden" name="page" value="' . esc_attr(UVU_Sales::PAGE) . '">'
            . '<div class="uvu-sales-basic uvu-admin-filters">'
            . '<label>Pedido o cliente<input type="search" name="search" placeholder="#146, nombre o correo" value="'
            . esc_attr($filters['search']) . '"></label>'
            . '<fieldset class="uvu-sales-date-range"><legend>Fecha del pedido</legend><div class="uvu-sales-dates uvu-admin-filters">';
        foreach (['from' => 'Desde', 'to' => 'Hasta'] as $field => $label) {
            echo '<label>' . esc_html($label) . '<input type="date" name="' . esc_attr($field)
                . '" value="' . esc_attr($filters[$field]) . '"></label>';
        }
        echo '</div></fieldset>';
        self::filter_select('status', 'Estado del pedido', ['' => 'Todos'] + $statuses, $filters['status']);
        echo '</div><details class="uvu-admin-disclosure uvu-sales-advanced"><summary>Búsqueda avanzada';
        if ($advanced_count) {
            $active_label = sprintf(_n('%s activo', '%s activos', $advanced_count), number_format_i18n($advanced_count));
            echo ' <span class="uvu-sales-active-filters">' . esc_html($active_label) . '</span>';
        }
        echo '</summary><div class="uvu-admin-filters uvu-sales-advanced-fields">';
        foreach ([
            'customer' => ['Estado del cliente', ['' => 'Todos'] + self::CUSTOMERS],
            'sync' => ['Estado en Softland', ['' => 'Todos'] + self::STATES],
            'sort' => ['Ordenar por', self::SORT],
            'direction' => ['Dirección', ['desc' => 'Descendente', 'asc' => 'Ascendente']],
        ] as $field => [$label, $options]) {
            self::filter_select($field, $label, $options, $filters[$field]);
        }
        echo '</div></details><div class="uvu-admin-actions uvu-sales-filter-actions">';
        submit_button('Filtrar', 'primary', 'submit', false);
        echo '<a class="button" href="' . esc_url(UVU_Sales::url('history')) . '">Limpiar</a></div></form>';
    }

    private static function filter_select(string $field, string $label, array $options, string $current): void {
        echo '<label>' . esc_html($label) . '<select name="' . esc_attr($field) . '">';
        foreach ($options as $value => $name) {
            echo '<option value="' . esc_attr($value) . '"' . selected($current, $value, false) . '>' . esc_html($name) . '</option>';
        }
        echo '</select></label>';
    }

    private static function find_orders(array $filters, array $index) {
        $query = [
            'type' => 'shop_order',
            'limit' => self::PAGE_SIZE,
            'page' => $filters['page_num'],
            'paginate' => true,
            'orderby' => 'date',
            'order' => strtoupper($filters['direction']),
            'uvu_sales_history' => true,
        ];
        if ($filters['status']) $query['status'] = $filters['status'];
        if ($filters['search'] !== '') {
            $term = $filters['search'];
            if (substr($term, 0, 1) === '#' && ctype_digit(substr($term, 1))) {
                $query['post__in'] = [absint(substr($term, 1))];
            } elseif (class_exists(\Automattic\WooCommerce\Utilities\OrderUtil::class)
                && \Automattic\WooCommerce\Utilities\OrderUtil::custom_orders_table_usage_is_enabled()) {
                $query['s'] = $term;
            } else {
                $matches = wc_order_search($term);
                if (!$matches) return (object) ['orders' => [], 'total' => 0, 'max_num_pages' => 0];
                $query['post__in'] = $matches;
            }
        }
        if ($filters['from'] || $filters['to']) {
            if ($filters['from'] && $filters['to']) $query['date_created'] = $filters['from'] . '...' . $filters['to'];
            else $query['date_created'] = $filters['from'] ? '>=' . $filters['from'] : '<=' . $filters['to'];
        }

        global $wpdb;
        $hpos = static function ($sql, $order_query, $args) use ($filters, $index) {
            if (empty($args['uvu_sales_history'])) return $sql;
            $table = $order_query->get_table_name('orders');
            return self::clauses($sql, [
                'id' => "$table.id", 'customer' => "$table.customer_id", 'total' => "$table.total_amount",
                'date' => "$table.date_created_gmt", 'status' => "$table.status",
            ], $filters, $index);
        };
        $cpt_args = static function ($args, $original) {
            if (!empty($original['uvu_sales_history'])) $args['uvu_sales_history'] = true;
            return $args;
        };
        $cpt = static function ($sql, $wp_query) use ($wpdb, $filters, $index) {
            if (!$wp_query->get('uvu_sales_history')) return $sql;
            $id = "$wpdb->posts.ID";
            $meta = static function ($key) use ($wpdb, $id) {
                return $wpdb->prepare("SELECT meta_value FROM $wpdb->postmeta WHERE post_id=$id AND meta_key=%s ORDER BY meta_id LIMIT 1", $key);
            };
            return self::clauses($sql, [
                'id' => $id, 'customer' => 'COALESCE(CAST((' . $meta('_customer_user') . ') AS UNSIGNED),0)',
                'total' => 'CAST((' . $meta('_order_total') . ') AS DECIMAL(20,4))',
                'date' => "$wpdb->posts.post_date", 'status' => "$wpdb->posts.post_status",
            ], $filters, $index);
        };
        add_filter('woocommerce_orders_table_query_clauses', $hpos, 10, 3);
        add_filter('woocommerce_order_data_store_cpt_get_orders_query', $cpt_args, 10, 2);
        add_filter('posts_clauses', $cpt, 10, 2);
        try {
            return wc_get_orders($query);
        } finally {
            remove_filter('woocommerce_orders_table_query_clauses', $hpos, 10);
            remove_filter('woocommerce_order_data_store_cpt_get_orders_query', $cpt_args, 10);
            remove_filter('posts_clauses', $cpt, 10);
        }
    }

    private static function list_sql(array $ids): string {
        return implode(',', array_filter(array_map('absint', $ids))) ?: '0';
    }

    private static function clauses(array $sql, array $columns, array $filters, array $index): array {
        $id = $columns['id'];
        $customer = $columns['customer'];
        $linked = self::list_sql($index['linked_ids'] ?? []);
        if ($filters['customer'] === 'guest') $sql['where'] .= " AND $customer=0";
        if ($filters['customer'] === 'linked') $sql['where'] .= " AND $customer>0 AND $customer IN ($linked)";
        if ($filters['customer'] === 'unlinked') $sql['where'] .= " AND $customer>0 AND $customer NOT IN ($linked)";

        $states = $index['states'] ?? [];
        if ($filters['sync'] === 'NOT_SENT') {
            foreach ($states as $ids) $sql['where'] .= " AND $id NOT IN (" . self::list_sql($ids) . ')';
        } elseif ($filters['sync'] !== '') {
            $sql['where'] .= " AND $id IN (" . self::list_sql($states[$filters['sync']] ?? []) . ')';
        }

        $direction = $filters['direction'] === 'asc' ? 'ASC' : 'DESC';
        $sort = $filters['sort'];
        $expression = $columns[$sort] ?? '';
        if ($sort === 'customer') $expression = "CASE WHEN $customer=0 THEN 0 WHEN $customer IN ($linked) THEN 2 ELSE 1 END";
        if ($sort === 'sync') {
            $cases = [];
            foreach (array_keys(self::STATES) as $rank => $state) {
                if (!empty($states[$state])) $cases[] = "WHEN $id IN (" . self::list_sql($states[$state]) . ") THEN $rank";
            }
            $expression = $cases ? 'CASE ' . implode(' ', $cases) . ' ELSE 0 END' : $columns['date'];
        }
        $rest = $sort === 'date' ? "$id $direction" : $columns['date'] . " DESC, $id DESC";
        $sql['orderby'] = "$expression $direction, $rest";
        return $sql;
    }

    private static function row(WC_Order $order, array $history, array $link, bool $available): void {
        $id = $order->get_id();
        $state = $history['state'] ?? 'NOT_SENT';
        $name = $order->get_formatted_billing_full_name();
        $customer = !$order->get_customer_id() ? 'Invitado' : ($link ? 'Vinculado' : ($available ? 'Sin vínculo' : 'Sin verificar'));
        echo '<tr><td><a href="' . esc_url($order->get_edit_order_url()) . '">#' . esc_html($order->get_order_number()) . '</a>';
        if ($name) echo '<br>' . esc_html($name);
        echo '</td><td>' . esc_html(wc_format_datetime($order->get_date_created())) . '</td>'
            . '<td>' . wp_kses_post($order->get_formatted_order_total()) . '</td>';
        foreach ([
            wc_get_order_status_name($order->get_status()), $customer, $history['auxiliary_code'] ?? $link['auxiliary_code'] ?? '—',
            $available ? (self::STATES[$state] ?? $state) : 'Sin verificar',
            $history['softland_folio'] ?? '—', ($history['message'] ?? '') ?: '—',
        ] as $cell) {
            echo '<td>' . esc_html((string) $cell) . '</td>';
        }
        echo '<td>';
        if ($available && in_array($state, ['REVIEW_REQUIRED','WAITING_CUSTOMER','RETRY_PENDING'], true)) {
            UVU_Sales::form('uvu_sales_retry');
            echo '<input type="hidden" name="order_id" value="' . esc_attr($id) . '">';
            submit_button('Reintentar', 'secondary', 'submit', false);
            echo '</form>';
        } elseif ($available && $state === 'NOT_SENT' && UVU_Sales::checkout_enabled() && self::eligible($order)) {
            UVU_Sales::form('uvu_sales_recover', 'uvu_sales_recover_' . $id);
            echo '<input type="hidden" name="order_id" value="' . esc_attr($id) . '">';
            submit_button('Enviar a Softland', 'secondary', 'submit', false);
            echo '</form>';
        }
        echo '</td></tr>';
    }

    private static function pagination(array $filters, int $pages, int $total): void {
        $current = $filters['page_num'];
        unset($filters['page_num']);
        $url = UVU_Sales::url('history', array_filter($filters));
        echo '<div class="uvu-admin-actions uvu-admin-after-grid">';
        echo '<span>' . esc_html(sprintf('%1$s pedidos · Página %2$s de %3$s', number_format_i18n($total), $current, max(1, $pages))) . '</span>';
        if ($current > 1) echo ' <a class="button" href="' . esc_url(add_query_arg('page_num', $current-1, $url)) . '">Anterior</a>';
        if ($current < $pages) echo ' <a class="button" href="' . esc_url(add_query_arg('page_num', $current+1, $url)) . '">Siguiente</a>';
        echo '</div>';
    }
}
