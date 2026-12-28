<?php
// Solo para el entorno temporal de integration.ps1. Cada fase arranca WordPress de nuevo.
if (PHP_SAPI !== 'cli' || !getenv('UVU_M4_ROOT')) exit(1);
[$script,$phase,$mode] = $argv;
function check_m4($condition, $message) {
    if (!$condition) throw new RuntimeException($message);
}
$_SERVER['HTTP_HOST'] = 'm4.invalid';
$_SERVER['REQUEST_URI'] = '/';
$_SERVER['SERVER_PROTOCOL'] = 'HTTP/1.1';
$_SERVER['REQUEST_METHOD'] = 'GET';
if ($phase === 'install') define('WP_INSTALLING', true);
$root = getenv('UVU_M4_ROOT');
check_m4(is_file($root.'/.uvu-m4'), 'Se requiere un entorno aislado.');
require $root.'/wp-load.php';
require_once ABSPATH.'wp-admin/includes/plugin.php';
add_filter('pre_wp_mail', '__return_true');
add_filter('pre_http_request', static function () { return new WP_Error('offline'); });
$plugin = 'uvu-softland-products/uvu-softland-products.php';
if ($phase === 'install') {
    require_once ABSPATH.'wp-admin/includes/upgrade.php';
    check_m4(!is_blog_installed(), 'La instalación debe estar vacía.');
    wp_install('M4','m4admin','admin@example.invalid',false,'',wp_generate_password(32));
} elseif ($phase === 'activate') {
    foreach (['woocommerce/woocommerce.php',$plugin] as $file) {
        $result = activate_plugin($file);
        if (is_wp_error($result)) throw new RuntimeException($result->get_error_message());
    }
    update_option('woocommerce_custom_orders_table_enabled',$mode);
} else {
    check_m4(is_plugin_active($plugin) && class_exists('UVU_Sales'), 'Plugin inactivo.');
    check_m4(Automattic\WooCommerce\Utilities\OrderUtil::custom_orders_table_usage_is_enabled() === ($mode==='yes'), 'Modo HPOS incorrecto.');
    $connection = ['url'=>'https://m4.invalid','key'=>'uvu_'.str_repeat('x',43)];
    if ($phase === 'seed') {
        check_m4(get_plugin_data(WP_PLUGIN_DIR.'/'.$plugin,false,false)['Version']==='0.2.25','Origen incorrecto.');
        update_option('uvu_softland_products_connection',$connection,false);
        update_option('uvu_softland_sales_enabled',time()-60,false);
        UVU_Customers::enable(true);
        update_option('uvu_softland_sale_outbox_765','pending',false);
    } else {
        if ($phase === 'upgrade') {
            check_m4(UVU_Products_Api::connection()===$connection && UVU_Sales::checkout_enabled() && UVU_Customers::enabled(),'Configuración perdida.');
            check_m4(in_array(765,UVU_Sales::outbox()->get_data()['orders'],true),'Pendiente perdido.');
        } else {
            check_m4(!UVU_Sales::checkout_enabled() && !UVU_Customers::enabled(),'Activación inicial inesperada.');
            update_option('uvu_softland_sales_enabled',time()-60,false);
            UVU_Customers::enable(true);
        }
        $id = wp_create_user('comprador',wp_generate_password(32),'comprador@example.invalid');
        check_m4(is_int($id),'Error al crear cliente.');
        wp_set_current_user($id);
        UVU_Customers::queue_customer($id);
        $event = get_user_meta($id,'_uvu_customer_outbox',true);
        UVU_Customers::queue_customer($id);
        check_m4(!empty($event['event_id']) && $event===get_user_meta($id,'_uvu_customer_outbox',true),'Evento duplicado.');
        foreach (['anterior', $event['event_id']] as $token) {
            $ack=new WP_REST_Request('POST');
            $ack->set_header('Content-Type','application/json');
            $ack->set_body(wp_json_encode(['confirmed'=>[['customer_id'=>$id,'event_id'=>$token]]]));
            UVU_Customers::confirm_outbox($ack);
            check_m4(metadata_exists('user',$id,'_uvu_customer_outbox')===($token==='anterior'),'Confirmación de cliente incorrecta.');
        }
        $order = wc_create_order(['customer_id'=>$id]);
        $_POST['uvu_document']=['type'=>'F'];
        $errors=new WP_Error();
        UVU_Checkout_Document::validate_classic([],$errors);
        check_m4($errors->get_error_code()==='uvu_document','Factura incompleta aceptada.');
        $_POST['uvu_document']=['type'=>'B'];
        $errors=new WP_Error();
        UVU_Checkout_Document::validate_classic([],$errors);
        UVU_Checkout_Document::save_classic($order);
        check_m4(!$errors->has_errors() && $order->get_meta('uvu_document_type')==='B','Boleta clásica.');
        $request=new WP_REST_Request('POST');
        update_option('uvu_softland_products_connection',$connection,false);
        update_user_meta($id,'billing_rut','12.345.678-5');
        $cache='uvu_customer_catalogs_'.substr(hash('sha256',$connection['url'].'|'.$connection['key']),0,22);
        $row=['code'=>'1','name'=>'Ejemplo','region_code'=>'1'];
        set_transient($cache,['activities'=>[$row],'regions'=>[$row],'communes'=>[$row],'contact_roles'=>[]],60);
        $invoice=['type'=>'F','rut'=>'12.345.678-5','business_name'=>'Comercio M4','address'=>'Dirección M4',
            'region_code'=>'1','commune_code'=>'1','activity_code'=>'1'];
        $request->set_param('extensions',['uvu-document'=>$invoice]);
        UVU_Checkout_Document::save_block($order,$request);
        $request->set_param('extensions',[]);
        UVU_Checkout_Document::save_block($order,$request);
        check_m4($order->get_meta('uvu_document_type')==='F' && !empty($order->get_meta('_uvu_invoice_details')['rut']),'Factura perdida al reintentar.');
        $request->set_param('extensions',['uvu-document'=>['type'=>'B']]);
        UVU_Checkout_Document::save_block($order,$request);
        $order->save();
        $oid=$order->get_id();
        $order=wc_get_order($oid);
        check_m4($order->get_meta('uvu_document_type')==='B' && !$order->get_meta('_uvu_invoice_details'),'Boleta de bloques.');
        $order->set_payment_method('bacs');
        $order->set_date_paid(time());
        $order->set_status('processing');
        $order->save();
        do_action('woocommerce_payment_complete',$oid);
        UVU_Sales::notify($oid);
        $orders=UVU_Sales::outbox()->get_data()['orders'];
        check_m4(count(array_keys($orders,$oid,true))===1,'Pendiente perdido o duplicado al fallar Core.');
        $request->set_header('Content-Type','application/json');
        $request->set_body(wp_json_encode(['confirmed'=>[$oid]]));
        UVU_Sales::acknowledge($request);
        check_m4(!in_array($oid,UVU_Sales::outbox()->get_data()['orders'],true),'Confirmación no aplicada.');
        $version=get_plugin_data(WP_PLUGIN_DIR.'/'.$plugin,false,false)['Version'];
        wp_set_current_user(get_user_by('login','m4admin')->ID);
        $_GET['page']=UVU_Products_Admin::PAGE;
        UVU_Products_Admin::menu_style();
        UVU_Customers::enqueue();
        ob_start();
        UVU_Checkout_Document::classic_fields();
        ob_end_clean();
        $assets=plugins_url('assets/',WP_PLUGIN_DIR.'/'.$plugin);
        foreach (['css'=>wp_styles(),'js'=>wp_scripts()] as $extension=>$registry) {
            foreach (glob(dirname(WP_PLUGIN_DIR.'/'.$plugin).'/assets/*.'.$extension) as $file) {
                $url=$assets.basename($file);
                $matches=array_filter($registry->registered,static function ($entry) use ($url) {
                    return $entry->src===$url;
                });
                check_m4(count($matches)===1 && reset($matches)->ver===$version,'Versión o registro incorrecto de '.basename($file));
            }
        }
        echo "OK $phase HPOS=$mode WP=".get_bloginfo('version').' WC='.WC_VERSION." UVU=$version".PHP_EOL;
    }
}
echo "M4_DONE\n";
