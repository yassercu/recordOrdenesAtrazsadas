/**
 * JavaScript para Record de Órdenes Atrasadas
 * Gestiona el campo de tags de emails y las animaciones de carga
 */

(function($) {
    'use strict';

    // Sistema de Tags para Emails
    const EmailTags = {
        init: function() {
            this.container = $('#roa-email-tags-container');
            this.input = $('#roa-email-input');
            this.hiddenInput = $('#recipient_emails');
            this.tagsDisplay = $('#roa-tags-display');
            
            if (!this.container.length) return;
            
            this.emails = [];
            this.loadExistingEmails();
            this.bindEvents();
            this.render();
        },

        loadExistingEmails: function() {
            const existingEmails = this.hiddenInput.val();
            if (existingEmails) {
                // Separar por saltos de línea (formato original del plugin)
                this.emails = existingEmails
                    .split(/\n+/)
                    .map(email => email.trim())
                    .filter(email => email.length > 0);
            }
        },

        bindEvents: function() {
            const self = this;
            
            // Agregar email al presionar Enter o coma
            this.input.on('keydown', function(e) {
                if (e.key === 'Enter' || e.key === ',') {
                    e.preventDefault();
                    self.addEmail();
                }
            });

            // Agregar email al perder el foco
            this.input.on('blur', function() {
                self.addEmail();
            });

            // Delegar eventos de eliminar tag
            this.tagsDisplay.on('click', '.roa-tag-remove', function(e) {
                e.preventDefault();
                const email = $(this).closest('.roa-email-tag-item').data('email');
                self.removeEmail(email);
            });
        },

        addEmail: function() {
            const email = this.input.val().trim().replace(',', '');
            
            if (!email) return;

            // Validar formato de email
            if (!this.isValidEmail(email)) {
                const msg = (typeof roaData !== 'undefined' && roaData.strings.invalidEmail) 
                    ? roaData.strings.invalidEmail + ': ' + email
                    : 'Email inválido: ' + email;
                this.showError(msg);
                return;
            }

            // Evitar duplicados
            if (this.emails.includes(email)) {
                const msg = (typeof roaData !== 'undefined' && roaData.strings.duplicateEmail) 
                    ? roaData.strings.duplicateEmail
                    : 'Este email ya está agregado';
                this.showError(msg);
                this.input.val('');
                return;
            }

            this.emails.push(email);
            this.input.val('');
            this.updateHiddenInput();
            this.render();
            const successMsg = (typeof roaData !== 'undefined' && roaData.strings.emailAdded) 
                ? roaData.strings.emailAdded
                : 'Email agregado';
            this.showSuccess(successMsg);
        },

        removeEmail: function(email) {
            this.emails = this.emails.filter(e => e !== email);
            this.updateHiddenInput();
            this.render();
            const msg = (typeof roaData !== 'undefined' && roaData.strings.emailRemoved) 
                ? roaData.strings.emailRemoved
                : 'Email eliminado';
            this.showSuccess(msg);
        },

        isValidEmail: function(email) {
            const regex = /^[^\s@]+@[^\s@]+\.[^\s@]+$/;
            return regex.test(email);
        },

        updateHiddenInput: function() {
            // Guardar como separado por saltos de línea (formato original)
            this.hiddenInput.val(this.emails.join('\n'));
        },

        render: function() {
            this.tagsDisplay.empty();

            if (this.emails.length === 0) {
                this.tagsDisplay.html(
                    '<p class="roa-no-tags">No hay emails configurados. Comience escribiendo un email y presione Enter o coma (,)</p>'
                );
                return;
            }

            this.emails.forEach(email => {
                const tag = $('<div class="roa-email-tag-item" data-email="' + email + '">')
                    .append('<span class="roa-tag-email">' + this.escapeHtml(email) + '</span>')
                    .append('<button type="button" class="roa-tag-remove" title="Eliminar"><span class="dashicons dashicons-no-alt"></span></button>');
                this.tagsDisplay.append(tag);
            });

            // Actualizar contador
            $('.roa-email-count').text(this.emails.length + ' email(s) configurado(s)');
        },

        escapeHtml: function(text) {
            const div = document.createElement('div');
            div.textContent = text;
            return div.innerHTML;
        },

        showError: function(message) {
            this.showNotification(message, 'error');
        },

        showSuccess: function(message) {
            this.showNotification(message, 'success');
        },

        showNotification: function(message, type) {
            const notification = $('<div class="roa-notification roa-notification-' + type + '">')
                .text(message)
                .appendTo(this.container);

            setTimeout(() => {
                notification.fadeOut(300, function() {
                    $(this).remove();
                });
            }, 2000);
        }
    };

    // Sistema de Loading/Progress
    const LoadingManager = {
        init: function() {
            this.bindForms();
        },

        bindForms: function() {
            // Capturar el submit de los formularios de acciones manuales
            $('form').on('submit', function(e) {
                const $form = $(this);
                const action = $form.find('input[name="action"]').val();

                console.log('ROA: Formulario enviado, action=' + action);

                // Solo aplicar loading a las acciones manuales, no al formulario de configuración
                if (action === 'manual_check_orders' || action === 'test_email') {
                    const $button = $form.find('button[type="submit"]');
                    
                    // Verificar que el botón existe
                    if ($button.length === 0) {
                        console.error('ROA: No se encontró el botón de submit');
                        return true;
                    }
                    
                    console.log('ROA: Mostrando spinner para acción=' + action);
                    LoadingManager.showLoading($button);
                    
                    // Agregar indicador visual de que se está procesando
                    $('body').css('cursor', 'wait');
                    
                    // Agregar un timeout de seguridad por si la redirección falla
                    setTimeout(function() {
                        // Si después de 10 segundos no se recargó la página, ocultar el loading
                        if ($button.length && $button.hasClass('roa-button-loading')) {
                            console.warn('ROA: Timeout alcanzado, ocultando spinner');
                            LoadingManager.hideLoading($button);
                            $('body').css('cursor', 'default');
                            alert('La operación está tardando más de lo esperado. Por favor, revise el estado manualmente o revise los logs del sistema.');
                        }
                    }, 10000);
                }
                
                // Permitir que el formulario se envíe normalmente
                return true;
            });
        },

        showLoading: function($button) {
            if (!$button || $button.length === 0) {
                console.error('ROA: showLoading - botón inválido');
                return;
            }
            
            console.log('ROA: showLoading ejecutado');
            const originalText = $button.html();
            $button.data('original-text', originalText);
            
            const loadingText = (typeof roaData !== 'undefined' && roaData.strings.processing) 
                ? roaData.strings.processing
                : 'Procesando...';
            const loadingHTML = '<span class="roa-spinner"></span> <span class="roa-loading-text">' + loadingText + '</span>';
            $button.html(loadingHTML);
            $button.prop('disabled', true);
            $button.addClass('roa-button-loading');
            console.log('ROA: Spinner mostrado correctamente');
        },

        hideLoading: function($button) {
            if (!$button || $button.length === 0) return;
            
            const originalText = $button.data('original-text');
            if (originalText) {
                $button.html(originalText);
            }
            $button.prop('disabled', false);
            $button.removeClass('roa-button-loading');
        }
    };

    // Progress Bar para operaciones largas
    const ProgressBar = {
        create: function(container, message) {
            const html = `
                <div class="roa-progress-container">
                    <div class="roa-progress-message">${message}</div>
                    <div class="roa-progress-bar">
                        <div class="roa-progress-fill"></div>
                    </div>
                    <div class="roa-progress-percent">0%</div>
                </div>
            `;
            $(container).append(html);
            return $('.roa-progress-container');
        },

        update: function(percent) {
            $('.roa-progress-fill').css('width', percent + '%');
            $('.roa-progress-percent').text(Math.round(percent) + '%');
        },

        complete: function(message) {
            this.update(100);
            $('.roa-progress-message').text(message || '¡Completado!');
            setTimeout(() => {
                $('.roa-progress-container').fadeOut(300, function() {
                    $(this).remove();
                });
            }, 1500);
        },

        remove: function() {
            $('.roa-progress-container').remove();
        }
    };

    // Animación de conteo para badges
    const CountAnimation = {
        animate: function($element, targetValue) {
            const startValue = parseInt($element.text()) || 0;
            const duration = 1000;
            const stepTime = 20;
            const steps = duration / stepTime;
            const increment = (targetValue - startValue) / steps;
            let currentValue = startValue;

            const timer = setInterval(() => {
                currentValue += increment;
                if ((increment > 0 && currentValue >= targetValue) || 
                    (increment < 0 && currentValue <= targetValue)) {
                    currentValue = targetValue;
                    clearInterval(timer);
                }
                $element.text(Math.round(currentValue));
            }, stepTime);
        }
    };

    // Efecto de pulse en cards al actualizar
    const CardEffects = {
        pulse: function($card) {
            $card.addClass('roa-pulse-animation');
            setTimeout(() => {
                $card.removeClass('roa-pulse-animation');
            }, 600);
        },

        highlight: function($element) {
            $element.addClass('roa-highlight-animation');
            setTimeout(() => {
                $element.removeClass('roa-highlight-animation');
            }, 1000);
        }
    };

    // Inicializar todo cuando el DOM esté listo
    $(document).ready(function() {
        console.log('ROA: Inicializando sistema de Record de Órdenes Atrasadas...');
        
        EmailTags.init();
        console.log('ROA: Sistema de tags inicializado');
        
        LoadingManager.init();
        console.log('ROA: LoadingManager inicializado');

        // Animar contadores al cargar la página
        $('.roa-badge').each(function() {
            const value = parseInt($(this).text());
            if (!isNaN(value)) {
                $(this).text('0');
                CountAnimation.animate($(this), value);
            }
        });

        // Efecto de entrada para los cards
        $('.roa-card').each(function(index) {
            const $card = $(this);
            setTimeout(() => {
                $card.addClass('roa-card-visible');
            }, index * 100);
        });
        
        console.log('ROA: Sistema completamente inicializado');
    });

    // Exponer funciones globalmente para uso externo si es necesario
    window.ROA = {
        EmailTags: EmailTags,
        LoadingManager: LoadingManager,
        ProgressBar: ProgressBar,
        CountAnimation: CountAnimation,
        CardEffects: CardEffects
    };

})(jQuery);
