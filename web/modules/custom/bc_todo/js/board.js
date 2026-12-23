(function (Drupal, once, drupalSettings, $) {
  'use strict';

  Drupal.behaviors.bcTodo = {
    attach(context) {
      once('bc-todo', '[data-bc-todo]', context).forEach(init);
    }
  };

  function init(root) {
    const get = name => root.querySelector('[data-todo="' + name + '"]');
    const config = drupalSettings.bcTodo;
    const page = get('workspace');
    const status = get('status');
    const dialog = get('dialog');
    const edit = get('edit');
    let lists = [], recipients = [], tasks = [], selected = null, editing = null, busy = true;
    let token = '', driver, noteOnly = false, notesVisible = false;
    const noteOverrides = new Map();
    const apiBase = new URL(config.apiUrl, window.location.href);
    const el = (tag, cls, value) => {
      const node = document.createElement(tag);
      if (cls) node.className = cls;
      if (value !== undefined) node.textContent = value;
      return node;
    };
    function message(value, error = false) {
      status.textContent = value;
      status.classList.toggle('is-error', error);
      get('dialog-status').textContent = error && dialog.open ? value : '';
    }
    function setBusy(value) {
      busy = value;
      root.setAttribute('aria-busy', String(value));
      root.querySelectorAll('button,input,select,textarea').forEach(item => {
        item.disabled = value;
      });
    }
    function fail(xhr) {
      setBusy(false);
      // Restore existing task state if a mutation failed.
      if (selected !== null) renderTasks();
      const code = xhr && Number.isInteger(xhr.status) && xhr.status > 0
        ? ' (HTTP ' + xhr.status + ')' : '';
      message('Handlingen mislykkedes' + code + '. Forsøg igen, eller genindlæs siden.', true);
      if (code) console.error('BC Todo: anmodningen mislykkedes' + code);
    }
    // Scope CSRF and failure handling to the module's own API requests.
    $.ajaxPrefilter((options, originalOptions, jqXHR) => {
      const destination = new URL(options.url, window.location.href);
      if (destination.origin !== apiBase.origin ||
          !destination.pathname.startsWith(apiBase.pathname)) return;
      if (!/^(GET|HEAD)$/i.test(options.type)) {
        jqXHR.setRequestHeader('X-CSRF-Token', token);
      }
      jqXHR.fail(fail);
    });
    function request(action, params, done) {
      if (busy) return;
      closeMenus();
      setBusy(true);
      message('Arbejder …');
      try {
        driver.request(action, params, response => {
          setBusy(false);
          if (!response || response.denied) {
            fail();
            return;
          }
          done(response);
        });
      }
      catch (error) {
        fail();
        console.error(error);
      }
    }
    function button(label, fn, cls = '') {
      const b = el('button', cls, label);
      b.type = 'button';
      b.addEventListener('click', fn);
      return b;
    }
    function showNewList(show, focus = false) {
      get('new-list').hidden = !show;
      get('list-toggle').setAttribute('aria-expanded', String(show));
      if (show && focus) get('new-list').elements.name.focus();
    }
    function renderTabs() {
      const tabs = get('tabs');
      tabs.replaceChildren();
      lists.forEach(list => {
        const id = Number(list.id);
        const b = button(list.name, () => {
          if (busy) return;
          selected = id;
          get('tag').value = '';
          noteOverrides.clear();
          tasks = [];
          renderTasks();
          renderTabs();
          loadTasks();
        }, 'bc-todo-tab');
        b.setAttribute('aria-pressed', String(selected === id));
        b.title = Number(list.shared) ? 'Fælles liste' : 'Privat liste';
        tabs.append(b);
      });
      page.hidden = selected === null;
    }
    function loadLists(prefer) {
      request('loadLists', {}, data => {
        lists = data.list || [];
        recipients = (data.recipients || []).slice().sort((a, b) => a.name.localeCompare(b.name, 'da'));
        const wanted = prefer === undefined ? selected : Number(prefer);
        const previous = selected;
        selected = lists.some(l => Number(l.id) === wanted) ? wanted :
          (lists.length ? Number(lists[0].id) : null);
        if (previous !== selected) {
          noteOverrides.clear();
          tasks = [];
          get('tag').value = '';
        }
        renderTabs();
        showNewList(selected === null);
        if (selected !== null) loadTasks();
        else message('Opret din første opgaveliste.');
      });
    }
    function loadTasks(successMessage = '') {
      if (selected === null) return;
      request('loadTasks', {
        list: selected,
        compl: get('completed').checked ? 1 : 0,
        sort: Number(get('sort').value),
        search: '',
      }, data => {
        tasks = data.list || [];
        const tag = get('tag');
        const prev = tag.value;
        const values = [...new Set(tasks.flatMap(tagsOf))].sort((a, b) => a.localeCompare(b, 'da'));
        tag.replaceChildren(new Option('Alle tags', ''));
        values.forEach(value => tag.add(new Option(value, value)));
        if (values.includes(prev)) tag.value = prev;
        renderTasks();
        message(typeof successMessage === 'string' ? successMessage : '');
      });
    }
    function tagsOf(task) {
      return (task.tags || '').split(',').map(t => t.trim()).filter(Boolean);
    }
    function matchesSearch(task, term) {
      if (!term) return true;
      return [task.title, task.note, task.tags].some(value =>
        String(value || '').toLocaleLowerCase('da-DK').includes(term));
    }
    // Linkify both titles and notes without ever interpreting user text as HTML.
    function linkedText(parent, value) {
      String(value || '').split(/(https?:\/\/[^\s<>"'\u0000-\u001f\u007f]+)/gi).forEach((part, i) => {
        if (!(i % 2)) {
          parent.append(document.createTextNode(part));
          return;
        }
        // Keep ordinary sentence punctuation and unmatched closing brackets
        // outside the link, but preserve balanced parentheses in URL paths.
        let link = part;
        let previous;
        do {
          previous = link;
          link = link.replace(/[.,;:!?]+$/, '');
          for (const [open, close] of [['(', ')'], ['[', ']'], ['{', '}']]) {
            if (link.endsWith(close) && link.split(close).length > link.split(open).length) {
              link = link.slice(0, -1);
            }
          }
        } while (link !== previous);
        try {
          const parsed = new URL(link);
          if (!['http:', 'https:'].includes(parsed.protocol) || !parsed.hostname) throw new Error('Invalid URL');
        }
        catch {
          parent.append(document.createTextNode(part));
          return;
        }
        const a = el('a', '', link);
        a.href = link;
        a.target = '_blank';
        a.rel = 'noopener noreferrer';
        parent.append(a);
        if (link.length < part.length) parent.append(document.createTextNode(part.slice(link.length)));
      });
    }
    function localDate(offset = 0) {
      const now = new Date();
      const d = new Date(now.getFullYear(), now.getMonth(), now.getDate() + offset);
      return [d.getFullYear(), String(d.getMonth() + 1).padStart(2, '0'), String(d.getDate()).padStart(2, '0')].join('-');
    }
    function deadline(task, complete) {
      if (!task.duedate) return el('span', '');
      const [y, m, d] = task.duedate.split('-').map(Number);
      const date = new Date(y, m - 1, d);
      const today = localDate();
      let cls = '', label = new Intl.DateTimeFormat('da-DK', {
        day: 'numeric', month: 'short',
        ...(y !== Number(today.slice(0, 4)) ? {year: 'numeric'} : {}),
      }).format(date);
      if (!complete) {
        if (task.duedate < today) { label = 'Forfalden'; cls = 'overdue'; }
        else if (task.duedate === today) { label = 'I dag'; cls = 'today'; }
        else if (task.duedate === localDate(1)) { label = 'I morgen'; cls = 'tomorrow'; }
      }
      const node = el('span', 'bc-todo-due ' + cls, label);
      node.title = task.duedate.split('-').reverse().join('.');
      node.setAttribute('aria-label', label + ' · Deadline ' + node.title);
      return node;
    }
    function closeSubmenus(panel) {
      panel.querySelectorAll('.bc-todo-submenu').forEach(menu => { menu.hidden = true; });
      panel.querySelectorAll('.bc-todo-submenu-toggle').forEach(toggle => {
        toggle.setAttribute('aria-expanded', 'false');
      });
    }
    function closeMenus() {
      root.querySelectorAll('.bc-todo-actions').forEach(actions => {
        const panel = actions.querySelector('.bc-todo-action-panel');
        closeSubmenus(panel);
        panel.hidden = true;
        actions.querySelector('.bc-todo-menu-toggle').setAttribute('aria-expanded', 'false');
      });
    }
    function placeMenu(panel) {
      panel.classList.remove('opens-up', 'opens-left');
      const rect = panel.getBoundingClientRect();
      if (rect.right > window.innerWidth - 8) panel.classList.add('opens-left');
      if (rect.bottom > window.innerHeight - 8 && rect.top > panel.offsetHeight) {
        panel.classList.add('opens-up');
      }
    }
    function submenu(panel, id, label, entries, emptyMessage = '') {
      const group = el('div', 'bc-todo-action-group');
      const menu = el('div', 'bc-todo-submenu');
      menu.id = id;
      menu.hidden = true;
      const trigger = button(label, () => open(false), 'bc-todo-submenu-toggle');
      trigger.setAttribute('aria-controls', id);
      trigger.setAttribute('aria-expanded', 'false');
      entries.forEach(entry => {
        const item = button(entry.label, entry.action);
        if (entry.current !== undefined) item.setAttribute('aria-current', String(entry.current));
        menu.append(item);
      });
      if (!entries.length) menu.append(el('p', 'bc-todo-menu-empty', emptyMessage));
      function open(focus) {
        if (busy) return;
        closeSubmenus(panel);
        menu.hidden = false;
        trigger.setAttribute('aria-expanded', 'true');
        menu.classList.remove('opens-left', 'opens-up');
        if (window.innerWidth > 720) {
          const rect = menu.getBoundingClientRect();
          if (rect.right > window.innerWidth - 8) menu.classList.add('opens-left');
          if (rect.bottom > window.innerHeight - 8 && rect.top > menu.offsetHeight) {
            menu.classList.add('opens-up');
          }
        }
        if (focus) menu.querySelector('button')?.focus();
      }
      trigger.addEventListener('keydown', event => {
        if (event.key === 'ArrowRight' || event.key === 'ArrowDown') {
          event.preventDefault();
          open(true);
        }
      });
      menu.addEventListener('keydown', event => {
        if (event.key === 'ArrowLeft') {
          event.preventDefault();
          closeSubmenus(panel);
          trigger.focus();
        }
      });
      // Hover opens a flyout on desktop; click/keyboard works on all devices.
      trigger.addEventListener('pointerenter', event => {
        if (event.pointerType === 'mouse' && window.innerWidth > 720) open(false);
      });
      group.append(trigger, menu);
      return group;
    }
    function actionMenu(task) {
      const actions = el('div', 'bc-todo-actions');
      const panel = el('div', 'bc-todo-action-panel');
      panel.hidden = true;
      panel.id = 'bc-todo-actions-' + task.id;
      const toggle = button('▾', () => {
        if (busy) return;
        const wasOpen = !panel.hidden;
        closeMenus();
        if (!wasOpen) {
          panel.hidden = false;
          placeMenu(panel);
          toggle.setAttribute('aria-expanded', 'true');
        }
      }, 'bc-todo-menu-toggle');
      toggle.title = 'Handlinger';
      toggle.setAttribute('aria-label', 'Handlinger for ' + task.title);
      toggle.setAttribute('aria-expanded', 'false');
      toggle.setAttribute('aria-controls', panel.id);
      panel.append(button('Redigér', () => { closeMenus(); openEditor(task); }));
      panel.append(button('Redigér bemærkning', () => { closeMenus(); openEditor(task, true); }));
      panel.append(submenu(panel, panel.id + '-priority', 'Prioritet', [2, 1, 0, -1].map(value => ({
        label: value > 0 ? '+' + value : String(value),
        current: Number(task.prio) === value,
        action: () => request('setTaskPriority', {id: task.id, priority: value}, loadTasks),
      }))));
      const targets = lists.filter(list => Number(list.id) !== selected);
      panel.append(submenu(panel, panel.id + '-move', 'Flyt til liste', targets.map(list => ({
        label: list.name,
        action: () => request('moveTask', {id: task.id, from: selected, to: Number(list.id)}, loadTasks),
      })), 'Ingen andre tilgængelige lister.'));
      panel.append(submenu(panel, panel.id + '-transfer', 'Overfør til bruger', recipients.map(user => ({
        label: user.name,
        action: () => {
          closeMenus();
          if (window.confirm('Overfør opgaven til ' + user.name + '? Den flyttes til brugerens private liste Modtagne opgaver.')) {
            request('transferTask', {id: task.id, from: selected, recipient: Number(user.id)}, () =>
              loadTasks('Opgaven er overført til ' + user.name + '.'));
          }
        },
      })), 'Ingen andre aktive brugere har adgang til BC Todo.'));
      panel.append(button('Slet', () => {
        closeMenus();
        if (window.confirm('Vil du slette opgaven?')) {
          request('deleteTask', {id: task.id}, loadTasks);
        }
      }, 'bc-todo-delete'));
      // When leaving a flyout for a regular action, collapse the flyout.
      Array.from(panel.children).filter(item => item.tagName === 'BUTTON').forEach(item => {
        item.addEventListener('pointerenter', event => {
          if (event.pointerType === 'mouse') closeSubmenus(panel);
        });
      });
      actions.append(toggle, panel);
      return actions;
    }
    function setAllNotes(value) {
      notesVisible = value;
      noteOverrides.clear();
      get('notes-show').setAttribute('aria-pressed', String(value));
      get('notes-hide').setAttribute('aria-pressed', String(!value));
      renderTasks();
    }
    function renderTasks() {
      const container = get('tasks');
      const filter = get('tag').value;
      const resetTag = get('tag-clear');
      resetTag.hidden = !filter;
      resetTag.setAttribute('aria-label', filter ? 'Fjern tagfilter: ' + filter : 'Fjern tagfilter');
      const term = get('search').value.trim().toLocaleLowerCase('da-DK');
      const visible = tasks.filter(task =>
        (!filter || tagsOf(task).includes(filter)) && matchesSearch(task, term));
      container.replaceChildren();
      get('count').textContent = visible.length;
      if (!visible.length) {
        container.append(el('p', 'bc-todo-empty', 'Ingen opgaver i denne visning.'));
        return;
      }
      visible.forEach(task => {
        const row = el('div', 'bc-todo-task');
        // Double-click anywhere in the row except existing interactive controls.
        // Leave single clicks, text selection and the action menu unchanged.
        row.addEventListener('dblclick', event => {
          if (busy || dialog.open || event.button !== 0 ||
              event.target.closest('a,button,input,select,textarea,label,.bc-todo-actions')) return;
          event.preventDefault();
          closeMenus();
          openEditor(task);
        });
        const complete = Number(task.compl) === 1;
        if (complete) row.classList.add('is-complete');
        const body = el('div', 'bc-todo-task-body');
        const title = el('div', 'bc-todo-task-title');
        const id = Number(task.id);
        let noteToggle = el('span', 'bc-todo-note-space');
        if (task.note) {
          const note = el('div', 'bc-todo-note');
          note.id = 'bc-todo-note-' + id;
          linkedText(note, task.note);
          let open = noteOverrides.has(id) ? noteOverrides.get(id) : notesVisible;
          noteToggle = button('', () => {
            open = !open;
            noteOverrides.set(id, open);
            updateNote();
          }, 'bc-todo-note-toggle');
          noteToggle.setAttribute('aria-controls', note.id);
          function updateNote() {
            note.hidden = !open;
            noteToggle.textContent = open ? '▾' : '▸';
            noteToggle.setAttribute('aria-expanded', String(open));
            noteToggle.setAttribute('aria-label', (open ? 'Skjul' : 'Vis') + ' bemærkning: ' + task.title);
            noteToggle.title = open ? 'Skjul bemærkning' : 'Vis bemærkning';
          }
          updateNote();
          body.append(title, note);
        }
        else body.append(title);
        row.append(noteToggle);
        const tick = el('input', 'bc-todo-complete');
        tick.type = 'checkbox';
        tick.checked = complete;
        tick.setAttribute('aria-label', (complete ? 'Genåbn: ' : 'Afslut: ') + task.title);
        tick.addEventListener('change', () => {
          request('completeTask', {id: task.id, compl: tick.checked ? 1 : 0}, loadTasks);
        });
        row.append(tick);
        const prio = Number(task.prio);
        if (prio !== 0) title.append(el('span', 'bc-todo-prio p' + prio, prio > 0 ? '+' + prio : '-1'));
        tagsOf(task).forEach(tag => {
          const active = filter === tag;
          const chip = button(tag, () => {
            get('tag').value = active ? '' : tag;
            renderTasks();
            get('tag').focus();
          }, 'bc-todo-tag');
          chip.setAttribute('aria-pressed', String(active));
          chip.title = active ? 'Fjern filter: ' + tag : 'Filtrér efter: ' + tag;
          title.append(chip);
        });
        const text = el('span', 'bc-todo-title-text');
        linkedText(text, task.title);
        title.append(text);
        row.append(body, deadline(task, complete), actionMenu(task));
        container.append(row);
      });
    }
    function openEditor(task = null, onlyNote = false) {
      if (busy) return;
      editing = task;
      noteOnly = Boolean(task && onlyNote);
      get('dialog-title').textContent = noteOnly ? 'Redigér bemærkning' : task ? 'Redigér opgave' : 'Ny opgave';
      edit.querySelectorAll('[data-edit-full]').forEach(field => { field.hidden = noteOnly; });
      // The pencil opens the full editor without discarding the quick draft.
      edit.elements.title.value = task ? task.title : get('new-task').elements.title.value;
      edit.elements.note.value = task ? task.note || '' : '';
      edit.elements.tags.value = task ? task.tags || '' : '';
      edit.elements.prio.value = task ? String(task.prio) : '0';
      edit.elements.duedate.value = task ? task.duedate || '' : '';
      get('dialog-status').textContent = '';
      dialog.showModal();
      (noteOnly ? edit.elements.note : edit.elements.title).focus();
    }
    root.addEventListener('click', event => {
      if (!event.target.closest('.bc-todo-actions')) closeMenus();
    });
    document.addEventListener('click', event => {
      if (!root.contains(event.target) && root.isConnected) closeMenus();
    });
    root.addEventListener('keydown', event => {
      if (event.key === 'Escape') {
        const menu = root.querySelector('.bc-todo-menu-toggle[aria-expanded="true"]');
        if (menu) {
          closeMenus();
          menu.focus();
          event.preventDefault();
        }
      }
    });
    get('list-toggle').addEventListener('click', () => showNewList(get('new-list').hidden, true));
    get('list-cancel').addEventListener('click', () => showNewList(false));
    get('new-list').addEventListener('submit', event => {
      event.preventDefault();
      const f = event.currentTarget;
      const name = f.elements.name.value.trim();
      if (!name) return;
      request('addList', {name, shared: f.elements.shared.checked}, response => {
        f.reset();
        loadLists(response.id);
      });
    });
    get('new-task').addEventListener('submit', event => {
      event.preventDefault();
      const f = event.currentTarget;
      const title = f.elements.title.value.trim();
      if (!title) return;
      request('newTask', {title, list: selected, tag: ''}, () => {
        f.reset();
        loadTasks();
      });
    });
    get('full-add').addEventListener('click', () => openEditor());
    get('cancel').addEventListener('click', () => dialog.close());
    edit.addEventListener('submit', event => {
      event.preventDefault();
      const values = Object.fromEntries(new FormData(edit));
      const creating = !editing;
      const done = () => {
        if (creating) get('new-task').reset();
        dialog.close();
        loadTasks();
      };
      if (noteOnly && editing) {
        request('editNote', {id: editing.id, note: values.note}, done);
        return;
      }
      values.prio = Number(values.prio);
      values.list = selected;
      if (editing) values.id = editing.id;
      request(editing ? 'editTask' : 'fullNewTask', values, done);
    });
    ['sort', 'completed'].forEach(name => get(name).addEventListener('change', loadTasks));
    get('search').addEventListener('input', renderTasks);
    get('tag').addEventListener('change', renderTasks);
    get('tag-clear').addEventListener('click', () => {
      get('tag').value = '';
      renderTasks();
      get('tag').focus();
    });
    get('notes-show').addEventListener('click', () => setAllNotes(true));
    get('notes-hide').addEventListener('click', () => setAllNotes(false));

    setBusy(true);
    fetch(config.tokenUrl, {credentials: 'same-origin', cache: 'no-store'})
      .then(response => {
        if (!response.ok) throw new Error('CSRF token');
        return response.text();
      }).then(value => {
        token = value.trim();
        window.mytinytodo = {
          apiUrl: config.apiUrl,
          errorDenied: fail,
          options: {token},
        };
        driver = new window.MytinytodoAjaxApi({useREST: false});
        setBusy(false);
        loadLists();
      }).catch(() => {
        message('BC Todo kunne ikke indlæses. Genindlæs siden.', true);
      });
  }
})(Drupal, once, drupalSettings, jQuery);
