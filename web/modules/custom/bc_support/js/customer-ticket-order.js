/**
 * Accessible drag-and-drop ordering on the customer-only case list.
 * Saves through the existing CSRF-protected Drupal form.
 */
(function (Drupal, once) {
  'use strict';
  Drupal.behaviors.bcCustomerTicketOrder = {
    attach(context) {
      once('bcCustomerTicketOrder', 'form.bc-support-customer-order-form', context).forEach((form) => {
        const tbody = form.querySelector('table.bc-support-order-table tbody');
        const input = form.querySelector('[data-bc-support-order-value]');
        const save = form.querySelector('.bc-support-order-save');
        if (!tbody || !input || !save) {
          return;
        }
        let dragging = null;
        let saving = false;

        const rows = () => [...tbody.querySelectorAll('tr.bc-support-order-row')];
        const commit = () => {
          if (saving) {
            return;
          }
          input.value = rows().map((row) => row.querySelector('.bc-support-order-handle')?.dataset.bcCaseId).filter(Boolean).join(',');
          if (!input.value) {
            return;
          }
          saving = true;
          form.requestSubmit(save);
        };

        // Restrict drag initiation to the handle; dragging a ticket link must
        // never reorder a row.
        tbody.addEventListener('dragstart', (event) => {
          const handle = event.target.closest('.bc-support-order-handle');
          if (!handle) {
            event.preventDefault();
            return;
          }
          dragging = handle.closest('tr.bc-support-order-row');
          if (!dragging) {
            return;
          }
          event.dataTransfer.effectAllowed = 'move';
          event.dataTransfer.setData('text/plain', handle.dataset.bcCaseId || '');
          dragging.classList.add('is-dragging');
        });
        tbody.addEventListener('dragover', (event) => {
          const target = event.target.closest('tr.bc-support-order-row');
          if (!dragging || !target || target === dragging) {
            return;
          }
          event.preventDefault();
          event.dataTransfer.dropEffect = 'move';
          const rect = target.getBoundingClientRect();
          tbody.insertBefore(dragging, event.clientY > rect.top + rect.height / 2 ? target.nextSibling : target);
        });
        tbody.addEventListener('drop', (event) => {
          if (dragging) {
            event.preventDefault();
            dragging.classList.remove('is-dragging');
            dragging = null;
            commit();
          }
        });
        tbody.addEventListener('dragend', () => {
          if (dragging) {
            dragging.classList.remove('is-dragging');
            dragging = null;
          }
        });
        tbody.addEventListener('click', (event) => {
          const button = event.target.closest('.bc-support-order-up, .bc-support-order-down');
          if (!button) {
            return;
          }
          const row = button.closest('tr.bc-support-order-row');
          if (!row) {
            return;
          }
          if (button.classList.contains('bc-support-order-up') && row.previousElementSibling) {
            tbody.insertBefore(row, row.previousElementSibling);
            commit();
          }
          else if (button.classList.contains('bc-support-order-down') && row.nextElementSibling) {
            tbody.insertBefore(row.nextElementSibling, row);
            commit();
          }
        });
      });
    },
  };
})(Drupal, once);
