/**
 * Display local public image links inline in both staff and customer threads.
 * Does not fetch external/remote URLs or bypass server access controls.
 */
(function (Drupal, once) {
  Drupal.behaviors.bcSupportCorrespondenceImages = {
    attach(context) {
      once('bc-support-local-image-link',
        '.bc-support-correspondence .bc-support-ticket-entry__body a[href]',
        context).forEach((link) => {
        if (link.querySelector('img') || !link.getAttribute('href')) {
          return;
        }
        let url;
        try {
          url = new URL(link.getAttribute('href'), window.location.href);
        } catch (_error) {
          return;
        }
        if (url.origin !== window.location.origin ||
            !/^\/sites\/default\/files\/(?:[^?#]*\/)?[^/?#]+\.(?:jpe?g|png|webp|gif)$/i.test(url.pathname) ||
            url.search || url.hash) {
          return;
        }
        const image = document.createElement('img');
        image.loading = 'lazy';
        image.decoding = 'async';
        image.alt = link.textContent.trim().slice(0, 160) || Drupal.t('Vedhæftet billede');
        image.className = 'bc-support-inline-linked-image';
        image.style.cssText = 'display:block;max-width:100%;max-height:420px;width:auto;height:auto;object-fit:contain;margin:.75rem 0 1.25rem;';
        const originalLabel = link.textContent;
        image.addEventListener('error', () => {
          link.textContent = originalLabel;
        }, { once: true });
        link.replaceChildren(image);
        link.classList.add('bc-support-image-link');
        link.title = Drupal.t('Åbn billedet');
        image.src = url.href;
      });
    },
  };
})(Drupal, once);
