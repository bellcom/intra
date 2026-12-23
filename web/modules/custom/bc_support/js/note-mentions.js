/**
 * @mention picker for internal BC Support notes.
 *
 * CKEditor 5 must be edited through its model: direct DOM modifications
 * disappear when CKEditor re-renders or submits the form.
 */
(function (Drupal, once) {
  'use strict';

  Drupal.behaviors.bcSupportNoteMentions = {
    attach(context) {
      once('bc-support-mention-form',
        'form.bc-support-note-mentions, form.bc-support-note-edit-form',
        context).forEach((form) => {
        const input = form.querySelector('textarea[name="body[value]"]');
        if (!input) return;

        const picker = document.createElement('div');
        picker.className = 'bc-support-mention-picker';
        picker.setAttribute('role', 'listbox');
        picker.hidden = true;
        (input.closest('.form-item') || input.parentElement).append(picker);

        let target = input;
        let requestSerial = 0;
        let lastToken = '';

        const getEditor = () => {
          const instances = Drupal.CKEditor5Instances;
          if (!instances) return null;
          // Drupal's registry uses the source textarea ID as its key.
          // data-ckeditor5-id is not guaranteed to exist on that textarea.
          const editor = instances.get?.(input.id);
          if (editor) return editor;
          for (const candidate of instances.values?.() || []) {
            if (candidate.sourceElement === input ||
                candidate.sourceElement?.id === input.id) {
              return candidate;
            }
          }
          return null;
        };
        const close = () => {
          requestSerial++;
          picker.hidden = true;
          picker.replaceChildren();
        };
        const prefix = () => {
          if (target.isContentEditable) {
            const editor = getEditor();
            if (!editor) return '';
            const position = editor.model.document.selection.getFirstPosition();
            const text = position?.textNode;
            if (!text) return '';
            const index = position.offset - text.startOffset;
            return text.data.slice(0, index).slice(-100);
          }
          return input.value.slice(0, input.selectionStart).slice(-100);
        };

        const insert = (name) => {
          const mention = '@' + name + ' ';
          if (target.isContentEditable) {
            const editor = getEditor();
            if (!editor) return;
            let applied = false;
            editor.model.change((writer) => {
              const selection = editor.model.document.selection;
              const position = selection.getFirstPosition();
              const text = position?.textNode;
              if (!text || !selection.isCollapsed) return;
              const index = position.offset - text.startOffset;
              const before = text.data.slice(0, index);
              const match = before.match(/@([\p{L}\p{N}_.-]*)$/u);
              if (!match) return;
              const start = writer.createPositionAt(text, index - match[0].length);
              const end = writer.createPositionAt(text, index);
              editor.model.insertContent(writer.createText(mention), writer.createRange(start, end));
              applied = true;
            });
            if (applied) editor.editing.view.focus();
          }
          else {
            const before = input.value.slice(0, input.selectionStart);
            const match = before.match(/@([\p{L}\p{N}_.-]*)$/u);
            if (!match) return;
            const start = input.selectionStart - match[0].length;
            input.setRangeText(mention, start, input.selectionStart, 'end');
            input.dispatchEvent(new Event('input', { bubbles: true }));
            input.focus();
          }
          close();
        };

        const refresh = async () => {
          const match = prefix().match(/(?:^|[\s(])@([\p{L}\p{N}_.-]*)$/u);
          if (!match) { close(); return; }
          lastToken = match[1];
          const serial = ++requestSerial;
          try {
            const response = await fetch(
              Drupal.url('support/medarbejdere/omtale') + '?q=' + encodeURIComponent(lastToken),
              { credentials: 'same-origin', headers: { Accept: 'application/json' } }
            );
            if (!response.ok) { close(); return; }
            const result = await response.json();
            if (serial !== requestSerial) return;
            picker.replaceChildren();
            result.forEach((user) => {
              const option = document.createElement('button');
              option.type = 'button';
              option.className = 'bc-support-mention-option';
              option.setAttribute('role', 'option');
              option.textContent = user.label + (user.name !== user.label ? ' (@' + user.name + ')' : '');
              // Keep CKEditor's model selection intact when clicking the list.
              option.addEventListener('pointerdown', (event) => event.preventDefault());
              option.addEventListener('mousedown', (event) => event.preventDefault());
              option.addEventListener('click', (event) => {
                event.preventDefault();
                insert(user.name);
              });
              picker.append(option);
            });
            picker.hidden = !result.length;
          }
          catch (_error) { close(); }
        };

        form.addEventListener('input', (event) => {
          const editTarget = event.target.closest?.('.ck-editor__editable[contenteditable="true"]');
          if (event.target === input || editTarget) {
            target = editTarget || input;
            refresh();
          }
        });
        form.addEventListener('keydown', (event) => {
          if (!picker.hidden && event.key === 'Escape') {
            close();
            event.preventDefault();
          }
        });
        form.addEventListener('click', (event) => {
          if (!picker.contains(event.target)) close();
        });
      });
    }
  };
})(Drupal, once);
