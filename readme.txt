=== Record de Órdenes Atrasadas ===
Contributors: TuNombre
Tags: woocommerce, orders, delay, alert, email
Requires at least: 5.0
Tested up to: 6.2
Stable tag: 1.0
License: GPLv2 or later
License URI: http://www.gnu.org/licenses/gpl-2.0.html

Envía un correo con la lista de órdenes que llevan más de 24 horas en estado de procesando para alertar a los ejecutivos.

== Description ==

Este plugin para WooCommerce envía un correo electrónico automático cuando hay órdenes que llevan más de 24 horas en estado de procesando. La alerta ayuda a los ejecutivos a identificar cuando se está violando la política de entregas en menos de 24 horas de la empresa.

Características principales:
* Envía un correo diario con las órdenes atrasadas
* Formato de correo compatible con el tema predeterminado de WooCommerce
* Muestra información relevante: número de pedido, valor y tiempo de retraso
* Formateo inteligente de tiempos de retraso (horas, días, semanas, meses)
* Opción para ejecutar la verificación manualmente
* Cumple con las políticas de entrega de la empresa
* Configuración personalizable para destinatarios de correo y horas de retraso
* Optimización de consultas para mejor rendimiento

== Installation ==

1. Sube la carpeta `record-ordenes-atrazadas` al directorio `/wp-content/plugins/`
2. Activa el plugin desde el panel de administración de WordPress
3. Configura las opciones según tus necesidades en "Herramientas" > "Órdenes Atrasadas"
4. El plugin comienza a funcionar automáticamente
5. Para ejecutar una verificación manual, ve a "Herramientas" > "Órdenes Atrasadas"

== Frequently Asked Questions ==

= ¿Con qué frecuencia se envía el correo de alerta? =

El correo se envía diariamente automáticamente a través de los eventos cron de WordPress.

= ¿Puedo ejecutar la verificación manualmente? =

Sí, puedes hacerlo desde la página "Herramientas" > "Órdenes Atrasadas", donde encontrarás un botón para ejecutar la verificación manualmente.

= ¿Qué información se incluye en el correo de alerta? =

El correo incluye: número de pedido, valor del pedido, y tiempo exacto de retraso (formateado inteligentemente a horas, días, semanas o meses según corresponda).

= ¿Puedo personalizar a quién se envían los correos? =

Sí, puedes configurar múltiples direcciones de correo en la página de configuración ("Herramientas" > "Órdenes Atrasadas").

= ¿Puedo cambiar cuántas horas debe tener una orden para considerarse atrasada? =

Sí, puedes cambiar este valor en la página de configuración ("Herramientas" > "Órdenes Atrasadas") para ajustarlo a tus necesidades específicas.

== Changelog ==

= 1.1 =
* Añadida configuración personalizable para destinatarios de correo
* Añadida configuración personalizable para horas de retraso antes de alertar
* Mejoras de seguridad: validación y sanitización de entradas
* Optimización de consultas de base de datos para mejor rendimiento
* Mejoras en el manejo de errores y registro

= 1.0 =
* Versión inicial del plugin
* Implementación de alertas automáticas por correo
* Formateo inteligente de tiempos de retraso
* Opción de verificación manual