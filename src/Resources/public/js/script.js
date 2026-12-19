/**
 * Novo SGA - Customers
 * @author Rogerio Lino <rogeriolino@gmail.com>
 */
(function () {
    'use strict'

    const documento = document.querySelector('input[name$="[documento]"]');
    if (!documento || typeof App === 'undefined') {
        return;
    }

    documento.value = App.formatDocument(documento.value);
    documento.addEventListener('input', () => {
        documento.value = App.formatDocument(documento.value);
    });
})();
