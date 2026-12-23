/**
 * Lightweight @mention picker for internal BC Support notes.
 * Uses the existing Drupal editor, including CKEditor 5 contenteditable.
 */
(function (Drupal, once) {
  'use strict';
  Drupal.behaviors.bcSupportNoteMentions = {
    attach(context) {
      once('bc-support-mention-form',
        '.bc-support-note-mentions form, form.bc-support-note-edit-form',
        context).forEach((form) => {
        const input = form.querySelector('textarea[name="body[value]"]');
        if (!input) return;
        const picker = document.createElement('div');
        picker.className = 'bc-support-mention-picker';
        picker.setAttribute('role', 'listbox');
        picker.hidden = true;
        input.closest('.form-item')?.append(picker) || input.after(picker);
        let target = input, token = '', current = 0, items = [];
        const close = () => { picker.hidden = true; picker.replaceChildren(); items = []; };
        const selectionText = () => {
          if (target.isContentEditable) {
            const selection = window.getSelection();
            if (!selection || !selection.rangeCount) return '';
            const range = selection.getRangeAt(0).cloneRange();
            if (!target.contains(range.startContainer)) return '';
            range.selectNodeContents(target);
            range.setEnd(selection.anchorNode, selection.anchorOffset);
            return range.toString().slice(-100);
          }
          return target.value.substring(0, target.selectionStart).slice(-100);
        };
        function insert(value) {
          target.focus();
          if (target.isContentEditable) {
            const selection = window.getSelection();
            if (!selection || !selection.rangeCount) return;
            const range = selection.getRangeAt(0);
            const before = selectionText();
            const match = before.match(/@([\p{L}\p{N}_.-]*)$/u);
            if (!match) return;
            for (let i = 0; i < match[0].length; i++) {
              try { document.execCommand('delete', false); } catch (_) { break; }
            }
            document.execCommand('insertText', false, '@' + value + ' ');
          } else {
            const before = target.value.substring(0, target.selectionStart);
            const match = before.match(/@([\p{L}\p{N}_.-]*)$/u);
            if (!match) return;
            const start = target.selectionStart - match[0].length;
            target.setRangeText('@' + value + ' ', start, target.selectionStart, 'end');
            target.dispatchEvent(new Event('input', {bubbles: true}));
          }
          close();
        }
        async function refresh() {
          const value = selectionText();
          const match = value.match(/(?:^|[\s(])@([\p{L}\p{N}_.-]*)$/u);
          if (!match) { close(); return; }
          token = match[1];
          const request = ++current;
          try {
            const response = await fetch(Drupal.url('support/medarbejdere/omtale') + '?q=' + encodeURIComponent(token), {
              credentials: 'same-origin', headers: {'Accept': 'application/json'}
            });
            if (!response.ok) { close(); return; }
            const result = await response.json();
            if (request !== current) return;
            picker.replaceChildren();
            items = result;
            items.forEach((user) => {
              const option = document.createElement('button');
              option.type = 'button';
              option.className = 'bc-support-mention-option';
              option.setAttribute('role', 'option');
              option.textContent = user.label + (user.name !== user.label ? ' (@' + user.name + ')' : '');
              option.addEventListener('mousedown', (event) => {
                event.preventDefault();
                insert(user.name);
              });
              picker.append(option);
            });
            picker.hidden = !items.length;
          } catch (_) { close(); }
        }
        form.addEventListener('input', (event) => {
          if (event.target === input || event.target.isContentEditable && event.target.closest('.ck-editor')) {
            target = event.target.isContentEditable ? event.target : input;
            refresh();
          }
        });
        form.addEventListener('keydown', (event) => {
          if (!picker.hidden && event.key === 'Escape') { close(); event.preventDefault(); }
        });
        form.addEventListener('click', (event) => {
          if (!picker.contains(event.target)) close();
        });
      });
    }
  };
})(Drupal, once);
