<?php
/**
 * Plugin Name: Record de Órdenes Atrasadas
 * Description: Envía un correo con la lista de órdenes que llevan más de 24 horas en estado de procesando para alertar a los ejecutivos.
 * Version: 1.2.3
 * Author: CuDev
 * Text Domain: record-ordenes-atrazadas
 */

// Evitar acceso directo
if (!defined('ABSPATH')) {
    exit;
}

 class RecordOrdenesAtrasadas {
    
    public function __construct() {
        // Usar plugins_loaded para asegurar que WooCommerce esté cargado
        add_action('plugins_loaded', array($this, 'init'));
        add_action('record_ordenes_atrazadas_cron_hook', array($this, 'send_delayed_orders_email_with_log'));
        add_action('admin_menu', array($this, 'add_admin_menu'));
        add_action('admin_post_manual_check_orders', array($this, 'manual_check_orders'));
        add_action('admin_post_save_record_ordenes_atrazadas_settings', array($this, 'save_settings'));
        add_action('admin_post_test_email', array($this, 'test_email'));
        add_action('admin_post_reschedule_cron', array($this, 'handle_reschedule_cron'));
        
        add_filter('plugin_action_links_' . plugin_basename(__FILE__), array($this, 'add_plugin_action_links'));
        // add_action('woocommerce_admin_order_actions_end', array($this, 'add_woocommerce_order_action'));
        add_action('admin_enqueue_scripts', array($this, 'enqueue_admin_styles'));

        // Agregar acción para verificar el cron diariamente
        add_action('admin_init', array($this, 'verify_cron_scheduled'));

        // Sistema de respaldo: verificar y enviar alerta si no se ha enviado hoy
        add_action('init', array($this, 'fallback_daily_check'));

        // Asegurar que el submenú de WooCommerce se resalte como activo al acceder a la página
        add_filter('parent_file', array($this, 'highlight_wc_menu_parent'));
        add_filter('submenu_file', array($this, 'highlight_wc_submenu'));

        // Cargar archivo de traducción
        add_action('plugins_loaded', array($this, 'load_textdomain'));
    }
    
    public function load_textdomain() {
        load_plugin_textdomain('record-ordenes-atrazadas', false, dirname(plugin_basename(__FILE__)) . '/languages');
    }
    
    public function init() {
        // Solo proceder si WooCommerce está activo
        if (!class_exists('WooCommerce')) {
            error_log(__('WooCommerce no está activo. El plugin Record de Órdenes Atrasadas requiere WooCommerce para funcionar.', 'record-ordenes-atrazadas'));
            return;
        }

        // Asegurar que la tarea esté programada
        $this->schedule_cron_event();
    }
    
    /**
     * Programa el evento cron si no está programado o si está en el pasado
     */
    public function schedule_cron_event() {
        $timestamp = wp_next_scheduled('record_ordenes_atrazadas_cron_hook');
        $now = time(); // UTC timestamp
        
        // Si no está programado o la próxima ejecución está en el pasado, reprogramar
        if (!$timestamp || $timestamp < $now) {
            // Limpiar cualquier programación existente
            if ($timestamp) {
                wp_clear_scheduled_hook('record_ordenes_atrazadas_cron_hook');
            }
            
            // Obtener hora configurada para alertas (formato HH:MM)
            $alert_hour = $this->get_setting('alert_hour', '07:00');
            
            // Obtener la fecha y hora local de WordPress
            $local_date = date('Y-m-d', current_time('timestamp'));
            $today_alert_time_local = strtotime($local_date . ' ' . $alert_hour . ':00');
            
            // Convertir el tiempo local a UTC
            $offset = get_option('gmt_offset') * HOUR_IN_SECONDS;
            $today_alert_time_utc = $today_alert_time_local - $offset;
            
            // Obtener el tiempo actual en la zona horaria local de WordPress
            $now_local = current_time('timestamp');
            
            // Si ya pasó la hora de hoy, programar para mañana a la misma hora
            if ($now_local >= $today_alert_time_local) {
                $first_run = $today_alert_time_utc + DAY_IN_SECONDS;
            } else {
                $first_run = $today_alert_time_utc;
            }
            
            $schedule_result = wp_schedule_event($first_run, 'daily', 'record_ordenes_atrazadas_cron_hook');
            
            if (false === $schedule_result) {
                error_log(__('Error al programar el evento de cron para Record de Órdenes Atrasadas', 'record-ordenes-atrazadas'));
            } else {
                $next_run = wp_next_scheduled('record_ordenes_atrazadas_cron_hook');
                $next_run_local = date_i18n('Y-m-d H:i:s', $next_run + $offset);
                error_log(sprintf(
                    __('Evento de cron programado exitosamente. Próxima ejecución: %s (hora local de WordPress)', 'record-ordenes-atrazadas'),
                    $next_run_local
                ));
            }
        }
    }
    
    /**
     * Verifica que el cron esté programado cada vez que se accede al admin
     */
    public function verify_cron_scheduled() {
        // Solo verificar una vez cada hora para no sobrecargar
        $last_check = get_option('record_ordenes_atrazadas_last_cron_check', 0);
        $current_time = time();
        
        // Verificar cada hora
        if ($current_time - $last_check > 3600) {
            if (!class_exists('WooCommerce')) {
                return;
            }
            
            $timestamp = wp_next_scheduled('record_ordenes_atrazadas_cron_hook');
            $now = current_time('timestamp');
            
            // Si no está programado o está en el pasado, reprogramar
            if (!$timestamp || $timestamp < $now) {
                error_log(__('Tarea cron no encontrada o en el pasado. Re-programando...', 'record-ordenes-atrazadas'));
                $this->schedule_cron_event();
            }
            
            update_option('record_ordenes_atrazadas_last_cron_check', $current_time);
        }
    }
    
    /**
     * Sistema de respaldo: verifica si debe enviar alerta aunque el cron haya fallado
     * Se ejecuta en cada carga de página, pero solo envía una vez al día después de la hora configurada
     */
    public function fallback_daily_check() {
        // Solo ejecutar si WooCommerce está activo
        if (!class_exists('WooCommerce')) {
            return;
        }
        
        $now = current_time('timestamp');
        $alert_hour = $this->get_setting('alert_hour', '07:00');
        $today_alert_time = strtotime(date('Y-m-d', $now) . ' ' . $alert_hour . ':00');
        
        // Solo verificar si ya pasó la hora configurada de hoy
        if ($now < $today_alert_time) {
            return;
        }
        
        // Verificar si ya se envió la alerta hoy
        $last_alert_sent = get_option('record_ordenes_atrazadas_last_alert_sent', 0);
        $today_start = strtotime('today 00:00:00', $now);
        
        // Si ya se envió la alerta hoy, no hacer nada
        if ($last_alert_sent >= $today_start) {
            return;
        }
        
        // Verificar si hay órdenes atrasadas
        $delayed_orders = $this->get_delayed_orders();
        
        // Si no hay órdenes atrasadas, registrar que se verificó pero no enviar
        if (empty($delayed_orders)) {
            // Actualizar la última verificación pero no la última alerta enviada
            return;
        }
        
        // Hay órdenes atrasadas y no se ha enviado alerta hoy, enviar ahora
        error_log(__('[FALLBACK] Enviando alerta de órdenes atrasadas mediante sistema de respaldo', 'record-ordenes-atrazadas'));
        $this->send_delayed_orders_email_with_log();
    }
    
    /*
    public function add_woocommerce_order_action($order) {
        ?>
        <li class="wide">
            <a href="<?php echo admin_url('tools.php?page=check-delayed-orders'); ?>" class="button button-primary">
                <?php _e('Revisar Órdenes Atrasadas', 'record-ordenes-atrazadas'); ?>
            </a>
        </li>
        <?php
    }
    */
    
    public function add_plugin_action_links($links) {
        // Apuntar al submenú bajo WooCommerce
        $settings_link = '<a href="' . admin_url('admin.php?page=check-delayed-orders') . '">' . __('Pedidos Atrasados', 'record-ordenes-atrazadas') . '</a>';
        array_unshift($links, $settings_link);
        return $links;
    }
    
    /**
     * Encolar estilos CSS y JavaScript para la página de administración
     */
    public function enqueue_admin_styles($hook) {
        // Solo cargar en nuestra página de administración
        if ($hook !== 'tools_page_check-delayed-orders' && $hook !== 'woocommerce_page_check-delayed-orders') {
            return;
        }
        
        // Cargar archivo CSS
        wp_enqueue_style(
            'record-ordenes-atrazadas-admin',
            plugins_url('assets/admin-style.css', __FILE__),
            array(),
            '1.2.0'
        );
        
        // Cargar jQuery (ya incluido en WordPress)
        wp_enqueue_script('jquery');
        
        // Cargar archivo JavaScript
        wp_enqueue_script(
            'record-ordenes-atrazadas-admin',
            plugins_url('assets/admin-script.js', __FILE__),
            array('jquery'),
            '1.2.0',
            true
        );
        
        // Pasar datos al JavaScript
        wp_localize_script(
            'record-ordenes-atrazadas-admin',
            'roaData',
            array(
                'ajaxUrl' => admin_url('admin-ajax.php'),
                'nonce' => wp_create_nonce('roa_ajax_nonce'),
                'strings' => array(
                    'processing' => __('Procesando...', 'record-ordenes-atrazadas'),
                    'checking' => __('Verificando órdenes...', 'record-ordenes-atrazadas'),
                    'sending' => __('Enviando correo...', 'record-ordenes-atrazadas'),
                    'completed' => __('¡Completado!', 'record-ordenes-atrazadas'),
                    'error' => __('Error al procesar', 'record-ordenes-atrazadas'),
                    'invalidEmail' => __('Email inválido', 'record-ordenes-atrazadas'),
                    'duplicateEmail' => __('Este email ya está agregado', 'record-ordenes-atrazadas'),
                    'emailAdded' => __('Email agregado', 'record-ordenes-atrazadas'),
                    'emailRemoved' => __('Email eliminado', 'record-ordenes-atrazadas'),
                )
            )
        );
    }
    
    public function add_admin_menu() {
        // Solo submenú bajo WooCommerce, visible para administradores y managers de tienda (capacidad manage_woocommerce)
        add_submenu_page(
            'woocommerce',
            __('Registro de Pedidos Atrasados', 'record-ordenes-atrazadas'),
            __('Pedidos Atrasados', 'record-ordenes-atrazadas'),
            'manage_woocommerce',
            'check-delayed-orders',
            array($this, 'admin_page')
        );
    }

    // Resalta el menú padre de WooCommerce cuando estamos en nuestra página
    public function highlight_wc_menu_parent($parent_file) {
        if (isset($_GET['page']) && $_GET['page'] === 'check-delayed-orders') {
            return 'woocommerce';
        }
        return $parent_file;
    }

    // Resalta nuestro submenú como activo
    public function highlight_wc_submenu($submenu_file) {
        if (isset($_GET['page']) && $_GET['page'] === 'check-delayed-orders') {
            return 'check-delayed-orders';
        }
        return $submenu_file;
    }
    
    public function admin_page() {
        // Seguridad adicional: solo administradores/gestores de tienda
        if (!current_user_can('manage_woocommerce')) {
            wp_die(__('No tiene permisos suficientes para acceder a esta página.', 'record-ordenes-atrazadas'));
        }
        ?>
        <div class="wrap roa-settings-container">
            <h1>
                <span class="dashicons dashicons-email-alt" style="font-size: 32px; width: 32px; height: 32px;"></span>
                <?php _e('Registro de Pedidos Atrasados', 'record-ordenes-atrazadas'); ?>
            </h1>
            <p class="description">
                <?php _e('Sistema de alertas automáticas para órdenes con más tiempo del configurado en estado de procesamiento.', 'record-ordenes-atrazadas'); ?>
            </p>
            
            <?php
            // Mostrar notificaciones
            if (isset($_GET['settings_saved'])) {
                echo '<div class="notice notice-success is-dismissible"><p><span class="dashicons dashicons-yes-alt"></span> ' . __('Configuración guardada correctamente.', 'record-ordenes-atrazadas') . '</p></div>';
            }
            
            if (isset($_GET['result'])) {
                if ($_GET['result'] == 'success') {
                    echo '<div class="notice notice-success is-dismissible"><p><span class="dashicons dashicons-yes-alt"></span> ' . __('Verificación manual completada. Se enviaron correos de alerta.', 'record-ordenes-atrazadas') . '</p></div>';
                } elseif ($_GET['result'] == 'no_delayed') {
                    echo '<div class="notice notice-info is-dismissible"><p><span class="dashicons dashicons-info"></span> ' . __('No se encontraron órdenes atrasadas en este momento.', 'record-ordenes-atrazadas') . '</p></div>';
                } elseif ($_GET['result'] == 'email_failed') {
                    echo '<div class="notice notice-error is-dismissible"><p><span class="dashicons dashicons-warning"></span> ' . __('Se encontraron órdenes atrasadas pero falló el envío del correo. Revise el log del sistema.', 'record-ordenes-atrazadas') . '</p></div>';
                } elseif ($_GET['result'] == 'test_email_success') {
                    echo '<div class="notice notice-success is-dismissible"><p><span class="dashicons dashicons-yes-alt"></span> ' . __('Correo de prueba enviado exitosamente. Revise su buzón.', 'record-ordenes-atrazadas') . '</p></div>';
                } elseif ($_GET['result'] == 'test_email_failed') {
                    echo '<div class="notice notice-error is-dismissible"><p><span class="dashicons dashicons-warning"></span> ' . __('Falló el envío del correo de prueba. Revise el log del sistema.', 'record-ordenes-atrazadas') . '</p></div>';
                }
            }
            
            if (isset($_GET['cron_rescheduled'])) {
                echo '<div class="notice notice-success is-dismissible"><p><span class="dashicons dashicons-yes-alt"></span> ' . __('Tarea cron reprogramada exitosamente.', 'record-ordenes-atrazadas') . '</p></div>';
            }
            ?>
            
            <!-- Tarjeta de Configuración -->
            <div class="roa-card">
                <h2><span class="dashicons dashicons-admin-settings roa-icon"></span><?php _e('Configuración del Sistema', 'record-ordenes-atrazadas'); ?></h2>
                <form method="post" action="<?php echo admin_url('admin-post.php'); ?>">
                    <input type="hidden" name="action" value="save_record_ordenes_atrazadas_settings">
                    <?php wp_nonce_field('save_record_ordenes_atrazadas_settings', 'settings_nonce'); ?>
                    
                    <table class="form-table" role="presentation">
                        <tr>
                            <th scope="row">
                                <label for="roa-email-input">
                                    <span class="dashicons dashicons-email" style="color: #2271b1;"></span>
                                    <?php _e('Emails de Destinatarios', 'record-ordenes-atrazadas'); ?>
                                </label>
                            </th>
                            <td>
                                <div id="roa-email-tags-container">
                                    <!-- Input visible para agregar emails -->
                                    <input 
                                        type="text"
                                        id="roa-email-input"
                                        placeholder="<?php _e('Escriba un email y presione Enter o coma (,)', 'record-ordenes-atrazadas'); ?>"
                                        autocomplete="off"
                                    />
                                    
                                    <!-- Campo oculto que almacena los emails (formato original) -->
                                    <textarea 
                                        id="recipient_emails"
                                        name="recipient_emails" 
                                        style="display: none;"
                                    ><?php echo esc_textarea($this->get_setting('recipient_emails', get_option('admin_email'))); ?></textarea>
                                    
                                    <!-- Área donde se mostrarán los tags -->
                                    <div id="roa-tags-display"></div>
                                    
                                    <p class="roa-description" style="margin-top: 12px;">
                                        <span class="dashicons dashicons-info" style="font-size: 16px; vertical-align: middle;"></span>
                                        <?php _e('Agregue emails uno por uno. Puede separarlos con Enter o coma. Las alertas se enviarán a todos los emails configurados.', 'record-ordenes-atrazadas'); ?>
                                    </p>
                                    
                                    <div class="roa-email-count" style="margin-top: 8px;">
                                        <span class="dashicons dashicons-yes" style="color: #00a32a;"></span>
                                        <span class="roa-email-count">0 email(s) configurado(s)</span>
                                    </div>
                                </div>
                            </td>
                        </tr>
                        <tr>
                            <th scope="row">
                                <label for="alert_hour">
                                    <span class="dashicons dashicons-clock" style="color: #0073aa;"></span>
                                    <?php _e('Hora de Envío de Alertas', 'record-ordenes-atrazadas'); ?>
                                </label>
                            </th>
                            <td>
                                <input 
                                    type="time" 
                                    id="alert_hour"
                                    name="alert_hour" 
                                    value="<?php echo esc_attr($this->get_setting('alert_hour', '07:00')); ?>" 
                                    class="regular-text"
                                    style="max-width: 150px;"
                                />
                                <p class="roa-description">
                                    <span class="dashicons dashicons-info" style="font-size: 16px; vertical-align: middle;"></span>
                                    <?php _e('Hora del día (formato 24 horas) en que se enviarán las alertas automáticas. Ejemplo: 07:00 para las 7:00 AM.', 'record-ordenes-atrazadas'); ?>
                                </p>
                            </td>
                        </tr>
                    </table>
                    
                    <?php submit_button(__('Guardar Configuración', 'record-ordenes-atrazadas'), 'primary large', 'submit', false); ?>
                </form>
            </div>
            
            <!-- Tarjeta de Acciones Manuales -->
            <div class="roa-card">
                <h2><span class="dashicons dashicons-admin-tools roa-icon"></span><?php _e('Acciones Manuales', 'record-ordenes-atrazadas'); ?></h2>
                <p><?php _e('Ejecute verificaciones manuales o pruebe la configuración de correo de su sitio.', 'record-ordenes-atrazadas'); ?></p>
                
                <div class="roa-action-buttons">
                    <form method="post" action="<?php echo admin_url('admin-post.php'); ?>" style="display: inline-block;">
                        <input type="hidden" name="action" value="manual_check_orders">
                        <?php wp_nonce_field('manual_check_orders', 'manual_check_nonce'); ?>
                        <button type="submit" class="button button-primary button-large">
                            <span class="dashicons dashicons-search"></span>
                            <?php _e('Verificar Órdenes Atrasadas', 'record-ordenes-atrazadas'); ?>
                        </button>
                    </form>
                    
                    <form method="post" action="<?php echo admin_url('admin-post.php'); ?>" style="display: inline-block;">
                        <input type="hidden" name="action" value="test_email">
                        <?php wp_nonce_field('test_email', 'test_email_nonce'); ?>
                        <button type="submit" class="button button-secondary button-large">
                            <span class="dashicons dashicons-email-alt"></span>
                            <?php _e('Enviar Correo de Prueba', 'record-ordenes-atrazadas'); ?>
                        </button>
                    </form>
                </div>
            </div>
            
            <!-- Tarjeta de Información del Sistema -->
            <div class="roa-card">
                <h2><span class="dashicons dashicons-info roa-icon"></span><?php _e('Información del Sistema', 'record-ordenes-atrazadas'); ?></h2>
                <?php $this->display_email_config_info(); ?>
                <?php $this->display_cron_info(); ?>
            </div>
            
            <!-- Tarjeta de Órdenes Atrasadas -->
            <?php
            $delayed_orders = $this->get_delayed_orders();
            ?>
            <div class="roa-card">
                <h2>
                    <span class="dashicons dashicons-cart roa-icon"></span>
                    <?php _e('Órdenes Atrasadas Actualmente', 'record-ordenes-atrazadas'); ?>
                    <?php if (!empty($delayed_orders)): ?>
                        <span class="roa-badge roa-badge-error"><?php echo count($delayed_orders); ?></span>
                    <?php else: ?>
                        <span class="roa-badge roa-badge-success">0</span>
                    <?php endif; ?>
                </h2>
                
                <?php if (!empty($delayed_orders)): ?>
                    <div class="roa-orders-table">
                        <?php echo $this->build_orders_table_html($delayed_orders, 'admin'); ?>
                    </div>
                <?php else: ?>
                    <div class="roa-no-orders">
                        <span class="dashicons dashicons-yes-alt"></span>
                        <p><strong><?php _e('¡Todo está al día!', 'record-ordenes-atrazadas'); ?></strong></p>
                        <p><?php _e('No hay órdenes atrasadas en este momento.', 'record-ordenes-atrazadas'); ?></p>
                    </div>
                <?php endif; ?>
            </div>
        </div>
        <?php
    }
    
    public function save_settings() {
        // Verificar nonce
        if (!isset($_POST['settings_nonce']) || !wp_verify_nonce($_POST['settings_nonce'], 'save_record_ordenes_atrazadas_settings')) {
            wp_die(__('No está autorizado para realizar esta acción.', 'record-ordenes-atrazadas'));
        }
        
        // Verificar permisos del usuario
        if (!current_user_can('manage_woocommerce')) {
            wp_die(__('No tiene permisos suficientes para realizar esta acción.', 'record-ordenes-atrazadas'));
        }
        
        // Sanitizar y guardar configuración
        $recipient_emails = isset($_POST['recipient_emails']) ? sanitize_textarea_field($_POST['recipient_emails']) : '';
        $delay_hours = isset($_POST['delay_hours']) ? absint($_POST['delay_hours']) : 24;
        $alert_hour = isset($_POST['alert_hour']) ? sanitize_text_field($_POST['alert_hour']) : '07:00';
        
        // Validar que las horas sean al menos 1
        if ($delay_hours < 1) {
            $delay_hours = 24;
        }
        
        // Validar formato de hora (HH:MM)
        if (!preg_match('/^([01]?[0-9]|2[0-3]):[0-5][0-9]$/', $alert_hour)) {
            $alert_hour = '07:00';
        }
        
        // Guardar configuración
        update_option('record_ordenes_atrazadas_recipient_emails', $recipient_emails);
        update_option('record_ordenes_atrazadas_delay_hours', $delay_hours);
        update_option('record_ordenes_atrazadas_alert_hour', $alert_hour);
        
        // Redirigir con mensaje de éxito
        $redirect_url = admin_url('admin.php?page=check-delayed-orders&settings_saved=1');
        wp_redirect($redirect_url);
        exit;
    }
    
    public function get_setting($setting_name, $default = '') {
        switch ($setting_name) {
            case 'recipient_emails':
                return get_option('record_ordenes_atrazadas_recipient_emails', $default);
            case 'delay_hours':
                return get_option('record_ordenes_atrazadas_delay_hours', $default);
            case 'alert_hour':
                return get_option('record_ordenes_atrazadas_alert_hour', $default);
            default:
                return $default;
        }
    }
    
    public function manual_check_orders() {
        // Verificar nonce
        if (!isset($_POST['manual_check_nonce']) || !wp_verify_nonce($_POST['manual_check_nonce'], 'manual_check_orders')) {
            wp_die(__('No está autorizado para realizar esta acción.', 'record-ordenes-atrazadas'));
        }
        
        // Verificar permisos del usuario
        if (!current_user_can('manage_woocommerce')) {
            wp_die(__('No tiene permisos suficientes para realizar esta acción.', 'record-ordenes-atrazadas'));
        }
        
        // Sanitizar entradas
        $action = isset($_POST['action']) ? sanitize_text_field($_POST['action']) : '';
        if ($action !== 'manual_check_orders') {
            wp_die(__('Acción no válida.', 'record-ordenes-atrazadas'));
        }
        
        // Ejecutar la verificación manual con logging y lock para evitar duplicados
        $result = $this->send_delayed_orders_email_with_log();
        
        // Redirigir con resultado
        $redirect_url = admin_url('admin.php?page=check-delayed-orders');
        if ($result === true) {
            $redirect_url = add_query_arg('result', 'success', $redirect_url);
        } else {
            // Verificar si el resultado es falso porque no había órdenes atrasadas o por error de envío
            $delayed_orders = $this->get_delayed_orders();
            if (empty($delayed_orders)) {
                $redirect_url = add_query_arg('result', 'no_delayed', $redirect_url);
            } else {
                // Hubo órdenes atrasadas pero falló el envío de correo
                $redirect_url = add_query_arg('result', 'email_failed', $redirect_url);
            }
        }
        
        wp_redirect(esc_url_raw($redirect_url));
        exit;
    }
    
    public function send_delayed_orders_email() {
        error_log(__('Iniciando función de envío de correo de órdenes atrasadas...', 'record-ordenes-atrazadas'));
        
        // Verificar si WooCommerce está activo
        if (!class_exists('WooCommerce')) {
            error_log(__('WooCommerce no está activo. El plugin Record de Órdenes Atrasadas requiere WooCommerce para funcionar.', 'record-ordenes-atrazadas'));
            return false;
        }

        $delayed_orders = $this->get_delayed_orders();
        
        if (empty($delayed_orders)) {
            error_log(__('No se encontraron órdenes atrasadas para enviar alerta. Total encontradas: 0', 'record-ordenes-atrazadas'));
            return false; // No hay órdenes atrasadas
        } else {
            error_log(__('Se encontraron ', 'record-ordenes-atrazadas') . count($delayed_orders) . __(' órdenes atrasadas para enviar alerta', 'record-ordenes-atrazadas'));
        }
        
        // Obtener emails de destinatarios desde la configuración
        $recipient_emails_setting = $this->get_setting('recipient_emails', get_option('admin_email'));
        error_log(__('Configuración de emails de destinatarios: ', 'record-ordenes-atrazadas') . $recipient_emails_setting);
        
        $recipient_emails = array_filter(array_map('trim', explode("\n", $recipient_emails_setting)));
        
        // Si no hay emails configurados, usar el email de administración por defecto
        if (empty($recipient_emails)) {
            $recipient_emails = array(get_option('admin_email'));
            error_log(__('Usando email de administración por defecto: ', 'record-ordenes-atrazadas') . get_option('admin_email'));
        } else {
            error_log(__('Emails de destinatarios procesados: ', 'record-ordenes-atrazadas') . print_r($recipient_emails, true));
        }
        
        $subject = __('Alerta: Órdenes Atrasadas - Política de Entrega Incumplida', 'record-ordenes-atrazadas');
        
        // Crear el contenido del email
        $message = $this->build_email_content($delayed_orders);
        
        // Permitir que otros plugins o temas modifiquen el contenido del correo
        $message = apply_filters('record_ordenes_atrazadas_email_content', $message, $delayed_orders);
        
        // Establecer encabezados para asegurar que el correo se envíe como HTML
        $headers = array(
            'Content-Type: text/html; charset=UTF-8'
        );
        
        // Agregar hook para capturar errores de PHPMailer
        add_action('wp_mail_failed', array($this, 'log_mailer_errors'), 10, 1);
        
        $sent = true;
        $successful_sends = 0;
        $failed_sends = 0;
        
        foreach ($recipient_emails as $email) {
            if (!is_email($email)) {
                error_log(__('Email inválido omitido: ', 'record-ordenes-atrazadas') . $email);
                continue; // Saltar emails inválidos
            }
            
            error_log(__('Intentando enviar email a: ', 'record-ordenes-atrazadas') . $email);
            
            $email_sent = wp_mail($email, $subject, $message, $headers);
            if (!$email_sent) {
                $sent = false; // Si algún email falla, marcar como fallido
                $failed_sends++;
                error_log(__('Error al enviar email de alerta a: ', 'record-ordenes-atrazadas') . $email);
            } else {
                $successful_sends++;
                error_log(__('Email de alerta enviado con éxito a: ', 'record-ordenes-atrazadas') . $email);
            }
        }
        
        error_log(__('Resultado del envío: ', 'record-ordenes-atrazadas') . $successful_sends . __(' exitosos, ', 'record-ordenes-atrazadas') . $failed_sends . __(' fallidos', 'record-ordenes-atrazadas'));
        
        // Remover el hook de errores
        remove_action('wp_mail_failed', array($this, 'log_mailer_errors'), 10);
        
        return $successful_sends > 0; // Devolver true si al menos un email se envió con éxito
    }
    
    public function send_delayed_orders_email_with_log() {
        // Evitar ejecuciones simultáneas o repetidas en una ventana corta (p. ej., cron + fallback + múltiples visitas)
        if (get_transient('record_ordenes_atrazadas_sending_lock')) {
            error_log(__('Ejecución en curso detectada. Saltando para evitar correos duplicados.', 'record-ordenes-atrazadas'));
            return false;
        }
        // Establecer un lock por 5 minutos
        set_transient('record_ordenes_atrazadas_sending_lock', 1, 5 * MINUTE_IN_SECONDS);

        try {
            error_log(__('Ejecutando verificación de órdenes atrasadas vía cron', 'record-ordenes-atrazadas'));
            $result = $this->send_delayed_orders_email();
            if ($result) {
                // Registrar la fecha/hora de envío de la alerta
                update_option('record_ordenes_atrazadas_last_alert_sent', current_time('timestamp'));
                error_log(__('Verificación de órdenes atrasadas completada, email(s) enviado(s)', 'record-ordenes-atrazadas'));
                
                // Registrar en historial de alertas
                $this->log_alert_sent();
            } else {
                error_log(__('Verificación de órdenes atrasadas completada, pero no se enviaron emails (posiblemente no había órdenes atrasadas)', 'record-ordenes-atrazadas'));
            }
            return $result;
        } finally {
            // Liberar el lock
            delete_transient('record_ordenes_atrazadas_sending_lock');
        }
    }
    
    /**
     * Registra cada alerta enviada en un historial
     */
    private function log_alert_sent() {
        $history = get_option('record_ordenes_atrazadas_alert_history', array());
        
        // Añadir nueva entrada al historial
        $history[] = array(
            'timestamp' => current_time('timestamp'),
            'date' => current_time('mysql'),
            'delayed_count' => count($this->get_delayed_orders())
        );
        
        // Mantener solo los últimos 30 registros
        if (count($history) > 30) {
            $history = array_slice($history, -30);
        }
        
        update_option('record_ordenes_atrazadas_alert_history', $history);
    }
    
    public function test_email() {
        // Verificar nonce
        if (!isset($_POST['test_email_nonce']) || !wp_verify_nonce($_POST['test_email_nonce'], 'test_email')) {
            wp_die(__('No está autorizado para realizar esta acción.', 'record-ordenes-atrazadas'));
        }
        
        // Verificar permisos del usuario
        if (!current_user_can('manage_woocommerce')) {
            wp_die(__('No tiene permisos suficientes para realizar esta acción.', 'record-ordenes-atrazadas'));
        }
        
        error_log(__('Iniciando prueba de correo...', 'record-ordenes-atrazadas'));
        
        // Agregar hook para capturar errores
        add_action('wp_mail_failed', array($this, 'log_mailer_errors'), 10, 1);
        
        // Prueba de envío de email
        $test_email = get_option('admin_email');
        $subject = __('Prueba de correo - Record de Órdenes Atrasadas', 'record-ordenes-atrazadas');
        $message = '<h2>' . __('Correo de Prueba', 'record-ordenes-atrazadas') . '</h2>';
        $message .= '<p>' . __('Este es un correo de prueba del plugin Record de Órdenes Atrasadas.', 'record-ordenes-atrazadas') . '</p>';
        $message .= '<p>' . __('Si puede ver este mensaje, significa que la configuración de correo de su sitio está funcionando correctamente.', 'record-ordenes-atrazadas') . '</p>';
        $message .= '<p><strong>' . __('Fecha y hora:', 'record-ordenes-atrazadas') . '</strong> ' . current_time('mysql') . '</p>';
        
        $headers = array('Content-Type: text/html; charset=UTF-8');
        
        error_log(__('Enviando correo de prueba a: ', 'record-ordenes-atrazadas') . $test_email);
        $sent = wp_mail($test_email, $subject, $message, $headers);
        
        // Remover el hook de errores
        remove_action('wp_mail_failed', array($this, 'log_mailer_errors'), 10);
        
        $redirect_url = admin_url('admin.php?page=check-delayed-orders');
        if ($sent) {
            error_log(__('Correo de prueba enviado exitosamente', 'record-ordenes-atrazadas'));
            $redirect_url = add_query_arg('result', 'test_email_success', $redirect_url);
        } else {
            error_log(__('Falló el envío del correo de prueba', 'record-ordenes-atrazadas'));
            $redirect_url = add_query_arg('result', 'test_email_failed', $redirect_url);
        }
        
        wp_redirect(esc_url_raw($redirect_url));
        exit;
    }
    
    private function get_delayed_orders() {
        // Verificar si WooCommerce está activo
        if (!class_exists('WooCommerce')) {
            return array();
        }

        // Obtener las horas de retraso configuradas (por defecto 24)
        $delay_hours = $this->get_setting('delay_hours', 24);
        
        // Fecha límite: horas configuradas atrás
        $date_threshold = strtotime('-' . $delay_hours . ' hours', current_time('timestamp', 1));
        $date_threshold_formatted = gmdate('Y-m-d H:i:s', $date_threshold);
        
        // Consultar órdenes en estado processing con campos mínimos
        $order_ids = wc_get_orders(array(
            'status' => 'processing',
            'date_created' => '<' . $date_threshold_formatted,
            'limit' => -1, // Obtener todas las órdenes que cumplan la condición
            'orderby' => 'date_created',
            'order' => 'ASC',
            'return' => 'ids' // Solo obtener IDs para mejor rendimiento
        ));
        
        $delayed_orders = array();
        
        foreach ($order_ids as $order_id) {
            // Obtener solo los datos necesarios para cada orden
            $order = wc_get_order($order_id);
            if (!$order) {
                continue; // Saltar si no se puede obtener la orden
            }
            
            $order_date = $order->get_date_created();
            $date_created_timestamp = $order_date->getTimestamp();
            
            // Confirmar que la orden tiene más de las horas configuradas antes de agregarla
            if ($date_created_timestamp <= $date_threshold) {
                $log_msg = sprintf(
                    __('Orden encontrada como atrasada: #%d Fecha creación: %s Atraso calculado: %s', 'record-ordenes-atrazadas'),
                    $order->get_id(),
                    $order_date->date_i18n(),
                    human_time_diff($date_created_timestamp, current_time('timestamp', 1))
                );
                error_log($log_msg);
                
                $delay_time = human_time_diff($date_created_timestamp, current_time('timestamp', 1));
                $formatted_delay = $this->format_delay_time($date_created_timestamp, $delay_hours);
                
                $delayed_orders[] = array(
                    'id' => $order->get_id(),
                    'total' => $order->get_formatted_order_total(),
                    'date_created' => $order_date->date_i18n(),
                    'delay_time' => $formatted_delay,
                    'delay_exact' => $delay_time,
                    'status' => wc_get_order_status_name($order->get_status())
                );
            }
        }
        
        return $delayed_orders;
    }
    
    /**
     * Construye la tabla HTML de órdenes atrasadas de forma reutilizable
     * @param array $delayed_orders Array de órdenes atrasadas
     * @param string $context 'admin' o 'email' para determinar el estilo
     * @return string HTML de la tabla
     */
    private function build_orders_table_html($delayed_orders, $context = 'admin') {
        if (empty($delayed_orders)) {
            return '';
        }
        
        $is_email = ($context === 'email');
        $table_class = $is_email ? 'order-table' : 'wp-list-table widefat fixed striped';
        
        ob_start();
        ?>
        <table class="<?php echo esc_attr($table_class); ?>">
            <thead>
                <tr>
                    <th style="width: <?php echo $is_email ? 'auto' : '12%'; ?>;"><strong><?php _e('No. de Pedido', 'record-ordenes-atrazadas'); ?></strong></th>
                    <th style="width: <?php echo $is_email ? 'auto' : '12%'; ?>;"><strong><?php _e('Valor', 'record-ordenes-atrazadas'); ?></strong></th>
                    <?php if (!$is_email): ?>
                    <th style="width: 20%;"><strong><?php _e('Fecha de Creación', 'record-ordenes-atrazadas'); ?></strong></th>
                    <?php endif; ?>
                    <th style="width: <?php echo $is_email ? 'auto' : '12%'; ?>;"><strong><?php _e('Estado', 'record-ordenes-atrazadas'); ?></strong></th>
                    <th style="width: <?php echo $is_email ? 'auto' : '24%'; ?>;"><strong><?php _e('Tiempo de Atraso', 'record-ordenes-atrazadas'); ?></strong></th>
                    <?php if (!$is_email): ?>
                    <th style="width: 10%;"><strong><?php _e('Acción', 'record-ordenes-atrazadas'); ?></strong></th>
                    <?php endif; ?>
                </tr>
            </thead>
            <tbody>
                <?php foreach ($delayed_orders as $order): ?>
                <tr>
                    <td>
                        <?php if ($is_email): ?>
                            <?php echo esc_html('#' . $order['id']); ?>
                        <?php else: ?>
                            <strong><a href="<?php echo esc_url(get_edit_post_link($order['id'])); ?>" target="_blank"><?php echo esc_html('#' . $order['id']); ?></a></strong>
                        <?php endif; ?>
                    </td>
                    <td><?php echo $is_email ? esc_html(strip_tags($order['total'])) : wp_kses_post($order['total']); ?></td>
                    <?php if (!$is_email): ?>
                    <td><?php echo esc_html($order['date_created']); ?></td>
                    <?php endif; ?>
                    <td>
                        <?php if ($is_email): ?>
                            <?php echo esc_html($order['status']); ?>
                        <?php else: ?>
                            <span class="roa-badge roa-badge-info"><?php echo esc_html($order['status']); ?></span>
                        <?php endif; ?>
                    </td>
                    <td>
                        <?php if ($is_email): ?>
                            <?php echo esc_html($order['delay_time']); ?> (aprox. <?php echo esc_html($order['delay_exact']); ?>)
                        <?php else: ?>
                            <span class="roa-badge roa-badge-warning"><?php echo esc_html($order['delay_time']); ?></span>
                            <br><small><?php echo esc_html('(' . $order['delay_exact'] . ')'); ?></small>
                        <?php endif; ?>
                    </td>
                    <?php if (!$is_email): ?>
                    <td>
                        <a href="<?php echo esc_url(get_edit_post_link($order['id'])); ?>" class="button button-small" target="_blank">
                            <span class="dashicons dashicons-edit"></span>
                        </a>
                    </td>
                    <?php endif; ?>
                </tr>
                <?php endforeach; ?>
            </tbody>
        </table>
        <?php
        return ob_get_clean();
    }
    
    private function format_delay_time($order_timestamp, $configured_hours = 24) {
        $current_time = current_time('timestamp', 1);
        $time_diff = $current_time - $order_timestamp;
        
        // Si es mayor o igual al doble del tiempo configurado (por ejemplo 48 horas si está configurado a 24), mostrar "más de 1 día"
        $configured_seconds = $configured_hours * 3600;
        if ($time_diff >= $configured_seconds * 2 && $time_diff < $configured_seconds * 4) {
            return __('más de 1 día', 'record-ordenes-atrazadas');
        }
        
        // Calcular días, semanas y meses
        $days = floor($time_diff / 86400);
        $weeks = floor($days / 7);
        $months = floor($days / 30);
        
        // Calcular días restantes
        $remaining_days = $days % 7;
        $remaining_days_from_month = $days % 30;
        
        if ($months >= 1) {
            return sprintf(
                /* translators: %d: number of months, %d: number of days */
                __('más de %d mes(es) y %d día(s)', 'record-ordenes-atrazadas'), 
                $months, 
                $remaining_days_from_month
            );
        } else if ($weeks >= 2) {
            // Si es exactamente 14 días, mostrar "1 semana"
            if ($days == 14) {
                return __('1 semana', 'record-ordenes-atrazadas');
            } else if ($weeks >= 2) {
                return sprintf(
                    /* translators: %d: number of weeks, %d: number of days */
                    __('%d semana(s) y %d día(s)', 'record-ordenes-atrazadas'), 
                    $weeks, 
                    $remaining_days
                );
            }
        } else if ($days >= 1) {
            return sprintf(
                /* translators: %d: number of days, %d: number of hours */
                __('%d día(s) y %d hora(s)', 'record-ordenes-atrazadas'), 
                $days, 
                floor(($time_diff % 86400) / 3600)
            );
        } else {
            $hours = floor($time_diff / 3600);
            return sprintf(
                /* translators: %d: number of hours */
                __('%d hora(s)', 'record-ordenes-atrazadas'), 
                $hours
            );
        }
        
        return __('menos de 1 hora', 'record-ordenes-atrazadas');
    }
    
    private function build_email_content($delayed_orders) {
        ob_start();
        
        // Cargar CSS con manejo de errores
        $css_file = plugin_dir_path(__FILE__) . 'assets/email-style.css';
        $css_content = '';
        
        if (file_exists($css_file)) {
            $css_content = file_get_contents($css_file);
            if ($css_content === false) {
                error_log(__('Error al leer el archivo CSS de email', 'record-ordenes-atrazadas'));
                $css_content = $this->get_default_email_styles();
            }
        } else {
            error_log(__('Archivo CSS de email no encontrado, usando estilos por defecto', 'record-ordenes-atrazadas'));
            $css_content = $this->get_default_email_styles();
        }
        ?>
        <!DOCTYPE html>
        <html>
        <head>
            <meta charset="UTF-8">
            <title><?php _e('Alerta de Órdenes Atrasadas', 'record-ordenes-atrazadas'); ?></title>
            <style>
                <?php echo $css_content; ?>
            </style>
        </head>
        <body>
            <div class="email-container">
                <div class="email-header">
                    <h1><?php _e('Alerta de Órdenes Atrasadas', 'record-ordenes-atrazadas'); ?></h1>
                </div>
                <div class="email-content">
                    <p><?php _e('Estimado equipo,', 'record-ordenes-atrazadas'); ?></p>
                    <div class="alert-message">
                        <strong><?php _e('¡Atención!', 'record-ordenes-atrazadas'); ?></strong> <?php _e('Se ha detectado que se está violando la política de entregas en menos de 24 horas de la empresa.', 'record-ordenes-atrazadas'); ?>
                    </div>
                    <p><?php _e('A continuación se detallan las órdenes que llevan más de 24 horas en estado de procesamiento:', 'record-ordenes-atrazadas'); ?></p>
                    
                    <?php echo $this->build_orders_table_html($delayed_orders, 'email'); ?>
                    
                    <p><?php _e('Le recomendamos revisar estas órdenes de inmediato para cumplir con la política de entrega de la empresa.', 'record-ordenes-atrazadas'); ?></p>
                    
                    <p><?php _e('Saludos cordiales,', 'record-ordenes-atrazadas'); ?><br>
                    <?php _e('Sistema de Alertas Automáticas', 'record-ordenes-atrazadas'); ?></p>
                </div>
            </div>
        </body>
        </html>
        <?php
        return ob_get_clean();
    }
    
    /**
     * Mostrar información de configuración de correo para debugging
     */
    private function display_email_config_info() {
        echo '<table class="widefat">';
        echo '<tr><td><strong>' . __('Email de administración:', 'record-ordenes-atrazadas') . '</strong></td><td>' . esc_html(get_option('admin_email')) . '</td></tr>';
        echo '<tr><td><strong>' . __('Nombre del sitio:', 'record-ordenes-atrazadas') . '</strong></td><td>' . esc_html(get_bloginfo('name')) . '</td></tr>';
        echo '<tr><td><strong>' . __('Función mail() de PHP disponible:', 'record-ordenes-atrazadas') . '</strong></td><td>' . (function_exists('mail') ? __('Sí', 'record-ordenes-atrazadas') : __('No', 'record-ordenes-atrazadas')) . '</td></tr>';
        
        // Verificar si hay un plugin de SMTP activo
        $smtp_plugins = array(
            'wp-mail-smtp/wp_mail_smtp.php' => 'WP Mail SMTP',
            'easy-wp-smtp/easy-wp-smtp.php' => 'Easy WP SMTP',
            'post-smtp/postman-smtp.php' => 'Post SMTP',
            'wp-ses/wp-ses.php' => 'WP SES'
        );
        
        $active_smtp = __('Ninguno detectado', 'record-ordenes-atrazadas');
        foreach ($smtp_plugins as $plugin_path => $plugin_name) {
            if (is_plugin_active($plugin_path)) {
                $active_smtp = $plugin_name;
                break;
            }
        }
        
        echo '<tr><td><strong>' . __('Plugin SMTP activo:', 'record-ordenes-atrazadas') . '</strong></td><td>' . esc_html($active_smtp) . '</td></tr>';
        
        // Mostrar próximo evento cron programado
        $next_cron = wp_next_scheduled('record_ordenes_atrazadas_cron_hook');
        if ($next_cron) {
            $next_run = date_i18n(get_option('date_format') . ' ' . get_option('time_format'), $next_cron);
            echo '<tr><td><strong>' . __('Próxima ejecución automática:', 'record-ordenes-atrazadas') . '</strong></td><td>' . esc_html($next_run) . '</td></tr>';
        } else {
            echo '<tr><td><strong>' . __('Próxima ejecución automática:', 'record-ordenes-atrazadas') . '</strong></td><td>' . __('No programada', 'record-ordenes-atrazadas') . '</td></tr>';
        }
        
        echo '</table>';
    }
    
    /**
     * Manejar la reprogramación manual del cron
     */
    public function handle_reschedule_cron() {
        // Verificar nonce
        if (!isset($_POST['reschedule_nonce']) || !wp_verify_nonce($_POST['reschedule_nonce'], 'reschedule_cron')) {
            wp_die(__('No está autorizado para realizar esta acción.', 'record-ordenes-atrazadas'));
        }
        
        // Verificar permisos del usuario
        if (!current_user_can('manage_woocommerce')) {
            wp_die(__('No tiene permisos suficientes para realizar esta acción.', 'record-ordenes-atrazadas'));
        }
        
        // Limpiar el cron existente
        wp_clear_scheduled_hook('record_ordenes_atrazadas_cron_hook');
        
        // Re-programar el cron
        $this->schedule_cron_event();
        
        // Redirigir con mensaje de éxito
        $redirect_url = admin_url('admin.php?page=check-delayed-orders&cron_rescheduled=1');
        wp_redirect($redirect_url);
        exit;
    }
    
    /**
     * Mostrar información detallada sobre el estado del cron
     */
    private function display_cron_info() {
        echo '<hr style="margin: 20px 0; border: 0; border-top: 1px solid #ddd;">';
        echo '<h3 style="margin-top: 20px;"><span class="dashicons dashicons-clock" style="color: #2271b1;"></span> ' . __('Estado de la Tarea Programada', 'record-ordenes-atrazadas') . '</h3>';
        
        $timestamp = wp_next_scheduled('record_ordenes_atrazadas_cron_hook');
        $now = current_time('timestamp');
        
        echo '<table class="widefat">';
        echo '<tr><td style="width: 40%;"><strong>' . __('Nombre de la tarea:', 'record-ordenes-atrazadas') . '</strong></td><td><code>record_ordenes_atrazadas_cron_hook</code></td></tr>';
        echo '<tr><td><strong>' . __('Hora programada:', 'record-ordenes-atrazadas') . '</strong></td><td>' . esc_html($this->get_setting('alert_hour', '07:00')) . ' ' . __('(hora local de WordPress)', 'record-ordenes-atrazadas') . '</td></tr>';
        
        if ($timestamp) {
            $next_run = date_i18n('Y-m-d H:i:s', $timestamp);
            $time_until = human_time_diff($timestamp, $now);
            
            // Verificar si el timestamp está en el pasado
            if ($timestamp < $now) {
                echo '<tr><td><strong>' . __('Estado:', 'record-ordenes-atrazadas') . '</strong></td><td><span style="color: #d63638; font-weight: bold;">⚠ ' . __('La próxima ejecución está en el pasado', 'record-ordenes-atrazadas') . '</span></td></tr>';
                echo '<tr><td><strong>' . __('Próxima ejecución:', 'record-ordenes-atrazadas') . '</strong></td><td><span style="color: #d63638;">' . esc_html($next_run) . '</span></td></tr>';
                echo '<tr><td colspan="2">';
                echo '<div style="background: #fff3cd; border-left: 4px solid #ffc107; padding: 12px; margin-top: 10px;">';
                echo '<p style="margin: 0;"><strong>⚠ ' . __('Advertencia:', 'record-ordenes-atrazadas') . '</strong> ' . __('La tarea debió ejecutarse pero no lo hizo. Use el botón de re-programar o el sistema de respaldo se encargará automáticamente.', 'record-ordenes-atrazadas') . '</p>';
                echo '</div>';
                echo '</td></tr>';
            } else {
                echo '<tr><td><strong>' . __('Estado:', 'record-ordenes-atrazadas') . '</strong></td><td><span style="color: #00a32a; font-weight: bold;">✓ ' . __('Programada correctamente', 'record-ordenes-atrazadas') . '</span></td></tr>';
                echo '<tr><td><strong>' . __('Próxima ejecución:', 'record-ordenes-atrazadas') . '</strong></td><td>' . esc_html($next_run) . '</td></tr>';
                echo '<tr><td><strong>' . __('Tiempo restante:', 'record-ordenes-atrazadas') . '</strong></td><td>' . esc_html($time_until) . '</td></tr>';
            }
            
            echo '<tr><td><strong>' . __('Frecuencia:', 'record-ordenes-atrazadas') . '</strong></td><td>' . __('Diaria (cada 24 horas)', 'record-ordenes-atrazadas') . '</td></tr>';
        } else {
            echo '<tr><td><strong>' . __('Estado:', 'record-ordenes-atrazadas') . '</strong></td><td><span style="color: #d63638; font-weight: bold;">✗ ' . __('NO PROGRAMADA', 'record-ordenes-atrazadas') . '</span></td></tr>';
            echo '<tr><td colspan="2">';
            echo '<div style="background: #fff3cd; border-left: 4px solid #ffc107; padding: 12px; margin-top: 10px;">';
            echo '<p style="margin: 0;"><strong>⚠ ' . __('Advertencia:', 'record-ordenes-atrazadas') . '</strong> ' . __('La tarea programada no está activa. Las alertas automáticas no se enviarán.', 'record-ordenes-atrazadas') . '</p>';
            echo '<p style="margin: 10px 0 0 0;">' . __('Solución: Use el botón de re-programar o desactive y vuelva a activar el plugin.', 'record-ordenes-atrazadas') . '</p>';
            echo '</div>';
            echo '</td></tr>';
        }
        
        // Información sobre alertas enviadas
        echo '<tr style="background: #f0f6fc;"><td colspan="2" style="padding-top: 15px;"><strong>' . __('📧 Sistema de Alertas', 'record-ordenes-atrazadas') . '</strong></td></tr>';
        
        $last_alert_sent = get_option('record_ordenes_atrazadas_last_alert_sent', 0);
        $today_start = strtotime('today 00:00:00', $now);
        
        if ($last_alert_sent > 0) {
            $last_alert_date = date_i18n('Y-m-d H:i:s', $last_alert_sent);
            $alert_sent_today = ($last_alert_sent >= $today_start);
            
            echo '<tr><td><strong>' . __('Última alerta enviada:', 'record-ordenes-atrazadas') . '</strong></td><td>' . esc_html($last_alert_date) . '</td></tr>';
            
            if ($alert_sent_today) {
                echo '<tr><td><strong>' . __('Estado de hoy:', 'record-ordenes-atrazadas') . '</strong></td><td><span style="color: #00a32a; font-weight: bold;">✓ ' . __('Alerta ya enviada hoy', 'record-ordenes-atrazadas') . '</span></td></tr>';
            } else {
                echo '<tr><td><strong>' . __('Estado de hoy:', 'record-ordenes-atrazadas') . '</strong></td><td><span style="color: #d63638; font-weight: bold;">✗ ' . __('No se ha enviado alerta hoy', 'record-ordenes-atrazadas') . '</span></td></tr>';
            }
        } else {
            echo '<tr><td><strong>' . __('Última alerta enviada:', 'record-ordenes-atrazadas') . '</strong></td><td>' . __('Nunca', 'record-ordenes-atrazadas') . '</td></tr>';
            echo '<tr><td><strong>' . __('Estado de hoy:', 'record-ordenes-atrazadas') . '</strong></td><td><span style="color: #d63638; font-weight: bold;">✗ ' . __('No se ha enviado alerta hoy', 'record-ordenes-atrazadas') . '</span></td></tr>';
        }
        
        // Sistema de respaldo
        $alert_hour = $this->get_setting('alert_hour', '07:00');
        $today_alert_time = strtotime(date('Y-m-d', $now) . ' ' . $alert_hour . ':00');
        if ($now >= $today_alert_time && (!$last_alert_sent || $last_alert_sent < $today_start)) {
            echo '<tr><td colspan="2">';
            echo '<div style="background: #d1f0ff; border-left: 4px solid #0073aa; padding: 12px; margin-top: 10px;">';
            echo '<p style="margin: 0;"><strong>🛡️ ' . __('Sistema de Respaldo Activo:', 'record-ordenes-atrazadas') . '</strong> ' . sprintf(__('Ya pasaron las %s y no se ha enviado la alerta de hoy. El sistema de respaldo enviará la alerta automáticamente en la próxima carga de página si hay órdenes atrasadas.', 'record-ordenes-atrazadas'), $alert_hour) . '</p>';
            echo '</div>';
            echo '</td></tr>';
        }
        
        echo '</table>';
        
        // Botón para re-programar manualmente
        if (!$timestamp || $timestamp < $now) {
            echo '<form method="post" action="' . admin_url('admin-post.php') . '" style="margin-top: 15px;">';
            echo '<input type="hidden" name="action" value="reschedule_cron">';
            wp_nonce_field('reschedule_cron', 'reschedule_nonce');
            echo '<button type="submit" class="button button-primary">';
            echo '<span class="dashicons dashicons-update"></span> ' . __('Re-programar Tarea Ahora', 'record-ordenes-atrazadas');
            echo '</button>';
            echo '</form>';
        }
        
        // Mostrar historial de alertas (últimas 5)
        $this->display_alert_history();
    }
    
    /**
     * Muestra el historial de alertas enviadas
     */
    private function display_alert_history() {
        $history = get_option('record_ordenes_atrazadas_alert_history', array());
        
        if (empty($history)) {
            return;
        }
        
        echo '<hr style="margin: 20px 0; border: 0; border-top: 1px solid #ddd;">';
        echo '<h4 style="margin-top: 15px;">' . __('📊 Historial de Alertas (Últimas 5)', 'record-ordenes-atrazadas') . '</h4>';
        echo '<table class="widefat striped">';
        echo '<thead><tr>';
        echo '<th>' . __('Fecha y Hora', 'record-ordenes-atrazadas') . '</th>';
        echo '<th>' . __('Órdenes Atrasadas', 'record-ordenes-atrazadas') . '</th>';
        echo '</tr></thead>';
        echo '<tbody>';
        
        // Mostrar las últimas 5 entradas (en orden inverso)
        $recent_history = array_slice(array_reverse($history), 0, 5);
        
        foreach ($recent_history as $entry) {
            echo '<tr>';
            echo '<td>' . esc_html(date_i18n('Y-m-d H:i:s', $entry['timestamp'])) . '</td>';
            echo '<td>' . esc_html($entry['delayed_count']) . '</td>';
            echo '</tr>';
        }
        
        echo '</tbody>';
        echo '</table>';
    }
    
    /**
     * Registrar errores de wp_mail en el log
     */
    public function log_mailer_errors($wp_error) {
        $error_message = $wp_error->get_error_message();
        error_log(__('Error de wp_mail: ', 'record-ordenes-atrazadas') . $error_message);
        
        // Obtener información adicional si está disponible
        $error_data = $wp_error->get_error_data();
        if ($error_data) {
            error_log(__('Datos adicionales del error: ', 'record-ordenes-atrazadas') . print_r($error_data, true));
        }
    }
    
    /**
     * Proporcionar estilos CSS por defecto para emails
     */
    private function get_default_email_styles() {
        return '
            body {
                font-family: Arial, sans-serif;
                margin: 0;
                padding: 20px;
                background-color: #f5f5f5;
            }
            .email-container {
                max-width: 600px;
                margin: 0 auto;
                background-color: #ffffff;
                border-radius: 4px;
                box-shadow: 0 1px 3px rgba(0,0,0,0.1);
            }
            .email-header {
                background-color: #333;
                color: #fff;
                padding: 20px;
                text-align: center;
                border-radius: 4px 4px 0 0;
            }
            .email-content {
                padding: 20px;
            }
            .alert-message {
                background-color: #f8d7da;
                color: #721c24;
                padding: 10px;
                border: 1px solid #f5c6cb;
                border-radius: 4px;
                margin-bottom: 20px;
            }
            .order-table {
                width: 100%;
                border-collapse: collapse;
                margin-top: 20px;
            }
            .order-table th,
            .order-table td {
                border: 1px solid #ddd;
                padding: 8px;
                text-align: left;
            }
            .order-table th {
                background-color: #f2f2f2;
            }
            .order-table tr:nth-child(even) {
                background-color: #f9f9f9;
            }
            .order-table td {
                vertical-align: top;
            }
            .order-table th {
                font-weight: bold;
            }
        ';
    }
}

// Inicializar la clase del plugin
new RecordOrdenesAtrasadas();

// Activar el cron cuando el plugin se activa
register_activation_hook(__FILE__, 'activate_record_ordenes_atrazadas');

function activate_record_ordenes_atrazadas() {
    // Solo proceder si WooCommerce está activo
    if (!class_exists('WooCommerce')) {
        return;
    }
    
    // Limpiar cualquier programación existente
    wp_clear_scheduled_hook('record_ordenes_atrazadas_cron_hook');
    
    // Programar para ejecutarse a las 9 AM mañana
    $first_run = strtotime('tomorrow 09:00:00');
    $result = wp_schedule_event($first_run, 'daily', 'record_ordenes_atrazadas_cron_hook');
    
    if ($result !== false) {
        error_log(sprintf(
            'Plugin Record de Órdenes Atrasadas activado. Primera ejecución programada para: %s',
            date('Y-m-d H:i:s', $first_run)
        ));
    } else {
        error_log('Error al programar la tarea cron durante la activación del plugin');
    }
}

// Desactivar el cron cuando el plugin se desactiva
register_deactivation_hook(__FILE__, 'deactivate_record_ordenes_atrazadas');

function deactivate_record_ordenes_atrazadas() {
    // Limpiar el cron hook si existe
    $timestamp = wp_clear_scheduled_hook('record_ordenes_atrazadas_cron_hook');
    
    if ($timestamp !== false) {
        error_log('Tarea cron de Record de Órdenes Atrasadas eliminada durante la desactivación');
    }
    
    // Limpiar opciones de verificación
    delete_option('record_ordenes_atrazadas_last_cron_check');
}