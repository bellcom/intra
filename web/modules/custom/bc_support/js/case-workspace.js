(function (Drupal, once) {
  'use strict';
  Drupal.behaviors.bcSupportQuickSave = {
    attach(context) {
      once('bc-support-quick-autosave', '.bc-support-quick-form select.bc-support-autosave', context).forEach((select) => {
        select.addEventListener('change', () => {
          const form = select.closest('form');
          const save = form && form.querySelector('.bc-support-quick-actions .button, .bc-support-quick-actions input[type="submit"]');
          if (save && !save.disabled) {
            save.click();
          }
        });
      });
    },
  };

  // The Reply button opens a separate case tab. Jump to the actual editor
  // (not the top of the case) and focus it after CKEditor 5 initializes.
  Drupal.behaviors.bcSupportReplyFocus = {
    attach(context) {
      once('bc-support-reply-focus', '#bc-support-reply-editor', context).forEach((wrapper) => {
        if (window.location.hash !== '#bc-support-reply-editor') {
          return;
        }
        let done = false;
        let observer;
        const focusEditor = () => {
          if (done) {
            return;
          }
          const richEditor = wrapper.querySelector('.ck-editor__editable[contenteditable="true"]');
          if (richEditor) {
            done = true;
            if (observer) {
              observer.disconnect();
            }
            richEditor.scrollIntoView({behavior: 'auto', block: 'center'});
            richEditor.focus({preventScroll: true});
            return;
          }
          // Wait for Drupal's asynchronous CKEditor initialization.
          // Only focus the textarea if it is not being replaced by CKEditor.
          const textarea = wrapper.querySelector('textarea');
          if (textarea && !wrapper.querySelector('.ck-editor')) {
            textarea.scrollIntoView({behavior: 'auto', block: 'center'});
          }
        };
        observer = new MutationObserver(focusEditor);
        observer.observe(wrapper, {subtree: true, childList: true, attributes: true, attributeFilter: ['contenteditable']});
        focusEditor();
        // Keep watching for the editor until it initializes, then release.
        window.setTimeout(() => {
          observer.disconnect();
          if (!done) {
            const field = wrapper.querySelector('textarea');
            if (field && field.offsetParent !== null) {
              field.focus({preventScroll: true});
            }
          }
        }, 4000);
      });
    },
  };

  // Keep the selected queue and the reading position during ticket navigation.
  Drupal.behaviors.bcSupportQueuePosition = {
    attach(context) {
      once('bc-support-queue-position', '.bc-support-cases, .bc-support-internal-ticket', context).forEach((root) => {
        const storage = window.sessionStorage;
        const prefix = 'bc-support.queue.';
        const isQueue = root.classList.contains('bc-support-cases');
        const rememberPosition = () => {
          try {
            storage.setItem(prefix + 'scroll', String(window.scrollY));
          } catch (e) { /* Storage may be disabled. */ }
        };
        if (isQueue) {
          try {
            storage.setItem(prefix + 'url', window.location.pathname + window.location.search);
            const saved = storage.getItem(prefix + 'scroll');
            if (saved !== null && history.scrollRestoration !== 'manual') {
              history.scrollRestoration = 'manual';
            }
            if (saved !== null) {
              window.requestAnimationFrame(() => window.scrollTo(0, Number(saved) || 0));
              storage.removeItem(prefix + 'scroll');
            }
          } catch (e) { /* Continue without restoring the position. */ }
          root.querySelectorAll('a[href], form').forEach((element) => {
            element.addEventListener(element.tagName === 'FORM' ? 'submit' : 'click', rememberPosition);
          });
        } else {
          const back = root.querySelector('.bc-support-ticket-header__back');
          if (back) {
            try {
              const url = storage.getItem(prefix + 'url');
              if (url && url.startsWith('/support/sager') && !url.startsWith('//')) {
                back.setAttribute('href', url);
              }
            } catch (e) { /* Keep Drupal's normal back link. */ }
            back.addEventListener('click', rememberPosition);
          }
          root.querySelectorAll('.bc-support-side__filter').forEach((link) => link.addEventListener('click', rememberPosition));
        }
      });
    },
  };
})(Drupal, once);
