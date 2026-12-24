/**
 * Save a changed ticket billing status using Drupal's CSRF-protected form.
 * Bulk selection and actions remain ordinary form submissions.
 */
(function (Drupal, once) {
  'use strict';
  Drupal.behaviors.bcBillingReportActions = {
    attach(context) {
      once('bcBillingReportActions', 'form.bc-support-billing-list', context).forEach((form) => {
        const target = form.querySelector('input[name="single_id"]');
        const submit = form.querySelector('[data-bc-billing-single-submit]');
        const selectAll = form.querySelector('[data-bc-billing-select-all]');
        if (selectAll) {
          selectAll.addEventListener('change', () => {
            form.querySelectorAll('input[data-bc-billing-select]:not(:disabled)').forEach((checkbox) => {
              checkbox.checked = selectAll.checked;
            });
          });
        }
        form.addEventListener('change', (event) => {
          const select = event.target.closest('select[data-bc-billing-status]');
          if (!select || !target || !submit || select.value === select.dataset.bcBillingCurrent) {
            return;
          }
          target.value = select.dataset.bcBillingCaseId;
          form.requestSubmit(submit);
        });
      });
    },
  };
})(Drupal, once);
