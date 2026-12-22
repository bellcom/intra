(function (Drupal, once) {
  'use strict';
  Drupal.behaviors.bcSupportCaseCreateFocus = {
    attach(context) {
      once('bc-support-case-create-focus', '.bc-support-customer-create', context).forEach((form) => {
        // Do not steal focus on a failed submission or a prefilled form.
        if (form.querySelector('.form-item--error, .messages--error, [aria-invalid="true"]')) {
          return;
        }
        const title = form.querySelector('input[name="title"]');
        if (title && !title.value.trim()) {
          requestAnimationFrame(() => {
            title.scrollIntoView({block: 'center', behavior: 'instant'});
            title.focus({preventScroll: true});
          });
        }
      });
    },
  };
})(Drupal, once);
