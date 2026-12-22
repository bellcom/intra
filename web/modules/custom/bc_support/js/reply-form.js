(function (Drupal, once) {
  Drupal.behaviors.bcSupportReplyFile = {
    attach(context) {
      once('bc-support-reply-file', '.bc-support-reply-attachments input[type="file"]', context).forEach((input) => {
        const picker = document.createElement('div');
        picker.className = 'bc-support-file-picker';

        const button = document.createElement('span');
        button.className = 'bc-support-file-picker__button';
        button.textContent = Drupal.t('Vælg filer');

        const name = document.createElement('span');
        name.className = 'bc-support-file-picker__name';

        const error = document.createElement('div');
        error.className = 'bc-support-file-picker__error';
        error.setAttribute('role', 'alert');

        const sync = () => {
          const files = Array.from(input.files || []);
          const count = files.length;
          const size = files.reduce((total, file) => total + file.size, 0);
          const invalid = count > 10 || size > 25 * 1024 * 1024 ||
            files.some((file) => file.size > 4 * 1024 * 1024);

          if (invalid) {
            error.textContent = Drupal.t('Vælg højst 10 filer, højst 4 MB pr. fil og 25 MB samlet. Dit svar er bevaret.');
            input.value = '';
          } else {
            error.textContent = '';
          }
          name.textContent = invalid || !count
            ? Drupal.t('Ingen filer valgt')
            : files.map((file) => file.name).join(', ');
        };

        input.classList.add('bc-support-file-picker__input');
        input.parentNode.insertBefore(picker, input);
        picker.appendChild(input);
        picker.appendChild(button);
        picker.appendChild(name);
        picker.appendChild(error);
        input.addEventListener('change', sync);
        sync();
      });
    },
  };
})(Drupal, once);
