/**
 * @mention picker for internal BC Support notes.
 *
 * The CKEditor 5 editing DOM is used only to detect typed text. Insertion
 * happens through the CKEditor 5 model so that saves and undo work correctly.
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
        let currentMatch = '';

        const getEditor = () => {
          const instances = Drupal.CKEditor5Instances;
          if (!instances) return null;
          const byId = instances.get?.(input.id);
          if (byId) return byId;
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
          currentMatch = '';
        };

        // At the end of a CKEditor paragraph, position.textNode is often null.
        // Reading the browser selection is reliable regardless of the model
        // text-node boundary and does not mutate the editor.
        const textBeforeCaret = () => {
          if (!target.isContentEditable) {
            return input.value.slice(0, input.selectionStart).slice(-200);
          }
          const selection = window.getSelection();
          if (!selection || !selection.isCollapsed || !selection.rangeCount) {
            return '';
          }
          const focus = selection.focusNode;
          if (!focus || !target.contains(focus)) {
            return '';
          }
          const range = selection.getRangeAt(0).cloneRange();
          range.selectNodeContents(target);
          range.setEnd(selection.focusNode, selection.focusOffset);
          return range.toString().slice(-200);
        };

        const matchingToken = () =>
          textBeforeCaret().match(/(?:^|[\s(])(@[\p{L}\p{N}_.-]*)$/u);

        const insert = (name) => {
          const typed = currentMatch;
          if (!typed) return;

          if (target.isContentEditable) {
            const editor = getEditor();
            if (!editor) return;
            let applied = false;
            editor.model.change((writer) => {
              const selection = editor.model.document.selection;
              const position = selection.getFirstPosition();
              if (!position || !selection.isCollapsed ||
                  position.offset < typed.length) {
                return;
              }
              // CKEditor position.offset counts text units, including at the
              // end of a paragraph where position.textNode is null.
              const start = writer.createPositionAt(
                position.parent, position.offset - typed.length
              );
              const range = writer.createRange(start, position);
              editor.model.insertContent(writer.createText('@' + name + ' '), range);
              applied = true;
            });
            if (applied) editor.editing.view.focus();
          }
          else {
            const match = matchingToken();
            if (!match) return;
            const start = input.selectionStart - match[1].length;
            input.setRangeText('@' + name + ' ', start, input.selectionStart, 'end');
            input.dispatchEvent(new Event('input', { bubbles: true }));
            input.focus();
          }
          close();
        };

        const refresh = async () => {
          const match = matchingToken();
          if (!match) {
            close();
            return;
          }
          currentMatch = match[1];
          const query = currentMatch.slice(1);
          const serial = ++requestSerial;

          try {
            const response = await fetch(
              Drupal.url('support/medarbejdere/omtale') + '?q=' + encodeURIComponent(query),
              { credentials: 'same-origin', headers: { Accept: 'application/json' } }
            );
            if (!response.ok) {
              close();
              return;
            }
            const result = await response.json();
            if (serial !== requestSerial) return;

            picker.replaceChildren();
            result.forEach((user) => {
              const option = document.createElement('button');
              option.type = 'button';
              option.className = 'bc-support-mention-option';
              option.setAttribute('role', 'option');
              option.textContent = user.label + (user.name !== user.label ?
                ' (@' + user.name + ')' : '');
              // Prevent pointer focus from moving CKEditor's model caret.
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
          catch (_error) {
            close();
          }
        };

        form.addEventListener('input', (event) => {
          const editable = event.target.closest?.(
            '.ck-editor__editable[contenteditable="true"]'
          );
          if (event.target === input || editable) {
            target = editable || input;
            refresh();
          }
        });
        // Some CKEditor versions do not bubble a native input event for
        // every model update. The keyup fallback also handles typing '@'.
        form.addEventListener('keyup', (event) => {
          const editable = event.target.closest?.(
            '.ck-editor__editable[contenteditable="true"]'
          );
          if (editable) {
            target = editable;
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
          if (!picker.contains(event.target) &&
              !event.target.closest?.('.ck-editor__editable')) {
            close();
          }
        });
      });
    }
  };
})(Drupal, once);
