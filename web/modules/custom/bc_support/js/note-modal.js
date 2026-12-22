(function (Drupal, once, $) {
  'use strict';

  Drupal.behaviors.bcSupportNoteModal = {
    attach(context) {
      once('bc-note-modal-cancel', '.bc-support-note-modal-cancel', context).forEach((link) => {
        link.addEventListener('click', (event) => {
          const modal = link.closest('#drupal-modal');
          if (!modal) {
            // Normal non-JavaScript page: keep the actual back link working.
            return;
          }
          event.preventDefault();
          const close = document.querySelector('.ui-dialog-titlebar-close');
          if (close) {
            close.click();
          }
        });
      });

      once('bc-note-modal-listener', 'body', document).forEach((body) => {
        $(body).on('bcSupportNoteSaved', () => {
          try {
            window.sessionStorage.setItem('bc-support.note.scroll', String(window.scrollY));
          } catch (e) {
            // Private browsing may prohibit session storage.
          }
          window.location.reload();
        });
      });

      once('bc-note-modal-scroll', '.bc-support-internal-ticket', context).forEach(() => {
        let saved = null;
        try {
          saved = window.sessionStorage.getItem('bc-support.note.scroll');
          window.sessionStorage.removeItem('bc-support.note.scroll');
        } catch (e) {
          // The page still works without restoring the scroll position.
        }
        if (saved !== null) {
          window.requestAnimationFrame(() => window.scrollTo(0, Number(saved) || 0));
        }
      });
    },
  };
})(Drupal, once, jQuery);
