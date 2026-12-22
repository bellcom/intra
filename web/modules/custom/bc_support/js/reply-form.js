(function (Drupal, once) {
  Drupal.behaviors.bcSupportReplyFile = {
    attach(context) {
      once('bc-support-reply-file', '#bc-support-case-reply-form input[type="file"]', context).forEach((input) => {
        const picker = document.createElement('div');
        picker.className = 'bc-support-file-picker';

        const button = document.createElement('span');
        button.className = 'bc-support-file-picker__button';
        button.textContent = Drupal.t('Vælg filer');

        const name = document.createElement('span');
        name.className = 'bc-support-file-picker__name';

        const sync = () => {
          const files = Array.from(input.files || []);
          name.textContent = files.length
            ? files.map((file) => file.name).join(', ')
            : Drupal.t('Ingen filer valgt');
        };

        input.classList.add('bc-support-file-picker__input');
        input.parentNode.insertBefore(picker, input);
        picker.appendChild(input);
        picker.appendChild(button);
        picker.appendChild(name);
        input.addEventListener('change', sync);
        sync();
      });
    },
  };
})(Drupal, once);
