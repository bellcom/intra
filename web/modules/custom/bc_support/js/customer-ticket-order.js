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
        let initialOrder = '';

        const rows = () => [...tbody.querySelectorAll('tr.bc-support-order-row')];
        const currentOrder = () => rows()
          .map((row) => row.querySelector('.bc-support-order-handle')?.dataset.bcCaseId)
          .filter(Boolean).join(',');
        const commit = () => {
          if (saving) {
            return;
          }
          const order = currentOrder();
          if (!order || order === initialOrder) {
            return;
          }
          input.value = order;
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
          initialOrder = currentOrder();
          event.dataTransfer.effectAllowed = 'move';
          event.dataTransfer.setData('text/plain', handle.dataset.bcCaseId || '');
          dragging.classList.add('is-dragging');
        });
        tbody.addEventListener('dragover', (event) => {
          if (!dragging) {
            return;
          }
          // Allow a drop anywhere in the tbody, including over the row
          // currently being moved. Reordering often puts the dragged row
          // directly beneath the pointer before the mouse is released.
          event.preventDefault();
          event.dataTransfer.dropEffect = 'move';
          const target = event.target.closest('tr.bc-support-order-row');
          if (!target || target === dragging) {
            return;
          }
          const rect = target.getBoundingClientRect();
          const after = event.clientY > rect.top + rect.height / 2;
          const before = after ? target.nextSibling : target;
          if (before !== dragging) {
            tbody.insertBefore(dragging, before);
          }
        });
        tbody.addEventListener('drop', (event) => {
          if (!dragging) {
            return;
          }
          event.preventDefault();
          dragging.classList.remove('is-dragging');
          dragging = null;
          commit();
        });
        tbody.addEventListener('dragend', () => {
          if (!dragging) {
            return;
          }
          // Some browsers never deliver "drop" after the dragged row has
          // been moved in the DOM. Always commit a changed order on dragend.
          dragging.classList.remove('is-dragging');
          dragging = null;
          commit();
        });

      });
    },
  };
})(Drupal, once);
