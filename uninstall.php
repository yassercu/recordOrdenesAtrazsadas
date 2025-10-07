<?php
/**
 * Uninstall script for Record de Órdenes Atrasadas
 *
 * Este script se ejecuta cuando el plugin es desinstalado completamente desde WordPress.
 * Elimina todas las configuraciones, tareas programadas y datos del plugin.
 *
 * @package RecordOrdenesAtrasadas
 */

// Evitar acceso directo - Seguridad
if (!defined('WP_UNINSTALL_PLUGIN')) {
    exit;
}

// Registrar en el log la desinstalación
if (defined('WP_DEBUG_LOG') && WP_DEBUG_LOG) {
    error_log('Iniciando desinstalación del plugin Record de Órdenes Atrasadas...');
}

// 1. Eliminar el cron job programado
$timestamp = wp_next_scheduled('record_ordenes_atrazadas_cron_hook');
if ($timestamp) {
    wp_unschedule_event($timestamp, 'record_ordenes_atrazadas_cron_hook');
}
wp_clear_scheduled_hook('record_ordenes_atrazadas_cron_hook');

if (defined('WP_DEBUG_LOG') && WP_DEBUG_LOG) {
    error_log('Cron job eliminado: record_ordenes_atrazadas_cron_hook');
}

// 2. Eliminar todas las opciones de configuración del plugin
$options_to_delete = array(
    // Opciones principales
    'record_ordenes_atrazadas_recipient_emails',
    'record_ordenes_atrazadas_delay_hours',
    'record_ordenes_atrazadas_alert_hour',
    'record_ordenes_atrazadas_settings',
    'record_ordenes_atrazadas_version',
    
    // Registro de alertas
    'record_ordenes_atrazadas_last_alert_sent',
    'record_ordenes_atrazadas_alert_history',
    'record_ordenes_atrazadas_last_cron_check',
    
    // Cualquier otra opción que pueda existir
    'record_ordenes_atrazadas_debug_log',
    'record_ordenes_atrazadas_last_run',
);

foreach ($options_to_delete as $option) {
    if (delete_option($option)) {
        if (defined('WP_DEBUG_LOG') && WP_DEBUG_LOG) {
            error_log('Opción eliminada: ' . $option);
        }
    }
    
    // También eliminar opción de red (multisite)
    if (is_multisite()) {
        if (delete_site_option($option)) {
            if (defined('WP_DEBUG_LOG') && WP_DEBUG_LOG) {
                error_log('Opción de red eliminada: ' . $option);
            }
        }
    }
}

// 3. Limpiar transients y opciones que no siguen el patrón estándar
global $wpdb;

// Eliminar todas las opciones con el prefijo del plugin
$wpdb->query(
    $wpdb->prepare(
        "DELETE FROM {$wpdb->options} 
        WHERE option_name LIKE %s",
        'record_ordenes_atrazadas%'
    )
);

// Eliminar transients (usando la API de WordPress para asegurar compatibilidad)
$transients = $wpdb->get_col(
    $wpdb->prepare(
        "SELECT option_name FROM {$wpdb->options} 
        WHERE option_name LIKE %s 
        OR option_name LIKE %s",
        '%_transient_record_ordenes_atrazadas_%',
        '%_transient_timeout_record_ordenes_atrazadas_%'
    )
);

foreach ($transients as $transient) {
    $transient_name = str_replace(['_transient_', '_transient_timeout_'], '', $transient);
    delete_transient($transient_name);
    
    if (defined('WP_DEBUG_LOG') && WP_DEBUG_LOG) {
        error_log('Transient eliminado: ' . $transient_name);
    }
}

// Eliminar cualquier cron restante (por si acaso)
$cron_events = _get_cron_array();
foreach ($cron_events as $timestamp => $cron) {
    foreach ($cron as $hook => $events) {
        if (strpos($hook, 'record_ordenes_atrazadas') !== false) {
            foreach ($events as $key => $event) {
                wp_unschedule_event($timestamp, $hook, $event['args']);
            }
        }
    }
}

if (defined('WP_DEBUG_LOG') && WP_DEBUG_LOG) {
    error_log('Todas las configuraciones y datos del plugin han sido eliminados correctamente.');
    error_log('Desinstalación del plugin Record de Órdenes Atrasadas completada.');
}

// Nota: No eliminamos ninguna orden de WooCommerce, solo la configuración del plugin