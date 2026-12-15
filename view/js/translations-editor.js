/**
 * Botón «Guardar traducciones» de partials/translations/editor.html.twig.
 *
 * Cada texto se guarda solo al cambiar (hx-trigger="change"). El botón envía
 * los que queden pendientes en la página y dice cuántos son. Pendiente = el
 * valor no es el que devolvió el servidor, o el servidor lo rechazó.
 */
(function () {
    'use strict';

    function iniciar() {
        var tabla = document.querySelector('.traducciones-tabla tbody');
        var boton = document.querySelector('[data-guardar-traducciones]');
        if (!tabla || !boton) {
            return;
        }
        var texto = boton.querySelector('[data-texto]');

        function pendientes() {
            return Array.prototype.filter.call(tabla.querySelectorAll('[name="texto"]'), function (campo) {
                return campo.value !== campo.defaultValue || campo.closest('tr').classList.contains('danger');
            });
        }

        function actualizar() {
            var n = pendientes().length;
            boton.disabled = n === 0;
            texto.textContent = boton.getAttribute('data-guardar-traducciones') + (n > 0 ? ' (' + n + ')' : '');
        }

        boton.addEventListener('click', function () {
            pendientes().forEach(function (campo) {
                // Al pulsar el botón, el campo activo ya se está guardando.
                if (!campo.classList.contains('htmx-request')) {
                    campo.dispatchEvent(new Event('change', {bubbles: true}));
                }
            });
        });
        tabla.addEventListener('input', actualizar);
        // Al guardar, el servidor devuelve la fila y sustituye a la anterior.
        new MutationObserver(actualizar).observe(tabla, {childList: true});
        window.addEventListener('beforeunload', function (evt) {
            if (pendientes().length > 0) {
                evt.preventDefault();
            }
        });
        actualizar();
    }

    if (document.readyState === 'loading') {
        document.addEventListener('DOMContentLoaded', iniciar);
    } else {
        iniciar();
    }
})();
