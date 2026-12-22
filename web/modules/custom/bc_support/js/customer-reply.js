(function (Drupal, once) {
  'use strict';

  Drupal.behaviors.bcSupportCustomerReply = {
    attach(context) {
      once('bc-support-customer-reply', '#bc-support-customer-reply-editor', context).forEach((wrapper) => {
        let observer;
        const focusEditor = () => {
          const editor = wrapper.querySelector('.ck-editor__editable[contenteditable="true"]');
          if (editor) {
            editor.focus({preventScroll: true});
            if (observer) {
              observer.disconnect();
            }
            return;
          }
          if (!observer) {
            observer = new MutationObserver(focusEditor);
            observer.observe(wrapper, {childList: true, subtree: true});
            window.setTimeout(() => {
              if (observer) observer.disconnect();
            }, 4000);
          }
        };
        const activate = () => {
          wrapper.scrollIntoView({block: 'start', behavior: 'instant'});
          focusEditor();
        };
        // Same-page links do not reload Drupal behaviours, so explicitly
        // focus the editor when customers use the Reply action.
        once('bc-support-customer-reply-action', 'a.bc-support-customer-reply-action', document)
          .forEach((link) => link.addEventListener('click', () => {
            window.requestAnimationFrame(activate);
          }));
        if (window.location.hash === '#bc-support-customer-reply-editor') {
          window.requestAnimationFrame(activate);
        }
      });
    },
  };
})(Drupal, once);
