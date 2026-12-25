/**
 * Remove the remaining theme-owned search and welcome strip on support-only
 * customer pages. No changes are made to customer-portal navigation.
 */
(function (Drupal, once) {
  'use strict';

  Drupal.behaviors.bcSupportCustomerOnlyShell = {
    attach(context) {
      if (!document.body.classList.contains('bc-support-customer-only')) {
        return;
      }

      once('bc-support-customer-chrome', 'body.bc-support-customer-only', context).forEach(() => {
        // Drupal regions are removed in hook_page_alter; these theme elements
        // can also be generated directly by the page template.
        document.querySelectorAll('body *').forEach((el) => {
          if (el.children.length > 3 || el.closest('.bc-support-customer-portal')) {
            return;
          }
          if (el.textContent.trim() !== 'Velkommen til Intranet') {
            return;
          }
          const bar = el.closest('header, .region, .block, .welcome-bar, .welcome-strip');
          const target = bar || el.parentElement;
          // Guard against accidentally hiding the body or portal container.
          if (target && target !== document.body && !target.contains(document.querySelector('.bc-support-customer-portal'))) {
            target.hidden = true;
            target.style.setProperty('display', 'none', 'important');
          }
        });
        // Some FDS themes render SØG as a text label plus a standalone
        // magnifier toggle rather than an input or a search form.
        document.querySelectorAll('body a, body button, body span, body label').forEach((el) => {
          if (el.children.length > 1 || el.closest('.bc-support-customer-portal')) {
            return;
          }
          if (el.textContent.trim().toLocaleUpperCase('da-DK') !== 'SØG') {
            return;
          }
          const wrapper = el.closest('[class*="search"], [id*="search"], [class*="Search"]');
          const parent = el.parentElement;
          const target = wrapper || (parent && parent.children.length <= 3 ? parent : el);
          if (target && target !== document.body && !target.contains(document.querySelector('.bc-support-customer-portal'))) {
            target.hidden = true;
            target.style.setProperty('display', 'none', 'important');
          }
        });
        document.querySelectorAll('body input[type="search"], body input[name="keys"], body form[role="search"], body form[action*="/search"]').forEach((el) => {
          if (el.closest('.bc-support-customer-portal')) {
            return;
          }
          const form = el.closest('form');
          const target = form || el.closest('.block') || el;
          if (!target.contains(document.querySelector('.bc-support-customer-portal'))) {
            target.hidden = true;
            target.style.setProperty('display', 'none', 'important');
          }
        });
      });
    }
  };
})(Drupal, once);
