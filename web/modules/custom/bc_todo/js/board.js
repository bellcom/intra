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
    let lists = [], recipients = [], users = [], tasks = [], selected = null, editing = null, busy = true;
    let editingList = null, currentUid = 0, loadedLists = false, dragTask = null, dragList = null;
    let tabsLayoutScheduled = false;
    const requestedTask = Number(new URL(window.location.href).searchParams.get('task'));
    let pendingTaskId = Number.isSafeInteger(requestedTask) && requestedTask > 0 ? requestedTask : null;
    let triedCompletedView = false;
    const preferences = new Map();
    const dateSorts = [
      [0, 'Ingen datosortering'], [2, 'Sortér efter deadline'],
      [3, 'Sortér efter oprettelsesdato'], [4, 'Sortér efter ændringsdato'],
    ];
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
    function listPreferenceKey(id) {
      return 'bc-todo:' + config.apiUrl + ':' + currentUid + ':' + id;
    }
    function applyPreferences(id) {
      let value = preferences.get(id);
      if (!value) {
        try { value = JSON.parse(window.localStorage.getItem(listPreferenceKey(id))); }
        catch { /* Browser storage is optional. */ }
      }
      // Preserve the meaning of older, mutually exclusive sort preferences.
      const legacySort = value?.sort === undefined ? 2 : Number(value.sort);
      const date = legacySort === 1 ? 2 : legacySort === 5 ? 0 : legacySort;
      get('sort').value = dateSorts.some(([sort]) => sort === date) ? String(date) : '2';
      get('sort-priority').checked = value?.priority === true || (value?.priority === undefined && legacySort === 1);
      get('sort-title').checked = value?.title === true || (value?.title === undefined && legacySort === 5);
      get('completed').checked = value?.completed === true;
    }
    function savePreferences() {
      if (selected === null) return;
      const value = {
        sort: Number(get('sort').value),
        priority: get('sort-priority').checked,
        title: get('sort-title').checked,
        completed: get('completed').checked,
      };
      preferences.set(selected, value);
      try { window.localStorage.setItem(listPreferenceKey(selected), JSON.stringify(value)); }
      catch { /* Keep in-memory preference if storage is unavailable. */ }
    }
    function changeView() {
      savePreferences();
      renderTabs();
      loadTasks();
    }
    function fillAssignees(list) {
      const field = get('list-assignee');
      const assigned = Number(list?.assigned_uid || 0);
      field.replaceChildren(new Option('Ingen bruger', '0'));
      users.forEach(user => {
        const used = lists.some(other => Number(other.id) !== Number(list?.id) &&
          Number(other.assigned_uid) === Number(user.id));
        const option = new Option(user.name + (used ? ' (allerede tilknyttet)' : ''), String(user.id));
        option.disabled = used;
        field.add(option);
      });
      if (assigned && !users.some(user => Number(user.id) === assigned)) {
        field.add(new Option('Tidligere bruger (#' + assigned + ')', String(assigned)));
      }
      field.value = String(assigned);
    }
    function showNewList(show, focus = false, list = null, sharedOverride = null) {
      const form = get('new-list');
      form.hidden = !show;
      editingList = show ? list : null;
      get('list-toggle').setAttribute('aria-expanded', String(show && !list));
      if (show) {
        form.elements.name.value = list?.name || '';
        get('list-shared').checked = sharedOverride === null ? Boolean(Number(list?.shared)) : sharedOverride;
        fillAssignees(list);
        get('list-assignee-wrap').hidden = !get('list-shared').checked;
        get('list-submit').textContent = list ? 'Gem liste' : 'Opret liste';
        if (focus) form.elements.name.focus();
      }
    }
    function reorderTab(movingId, targetId, after) {
      if (busy || movingId === targetId) return;
      request('reorderListTab', {list: movingId, target: targetId, after}, () => {
        loadLists(selected, 'Fanernes rækkefølge er gemt.');
      });
    }
    function primaryLists() {
      return lists.filter(list => Number(list.shared) || Number(list.owner) === currentUid);
    }
    function selectList(id) {
      if (busy || selected === id) return;
      closeMenus();
      selected = id;
      get('tag').value = '';
      noteOverrides.clear();
      tasks = [];
      applyPreferences(id);
      showNewList(false);
      renderTasks();
      renderTabs();
      loadTasks();
    }
    // Show as many ordinary tabs as fit. The remainder moves into a
    // responsive dropdown without changing saved list order or permissions.
    function layoutTabs() {
      const tabs = get('tabs');
      const more = get('more-lists');
      const groups = Array.from(tabs.children);
      groups.forEach(group => { group.hidden = false; });
      more.hidden = true;
      more.replaceChildren();
      if (!groups.length || tabs.clientWidth <= 0 ||
          tabs.scrollWidth <= tabs.clientWidth + 1) return;

      more.hidden = false;
      const dropdown = el('details', 'bc-todo-other-dropdown bc-todo-more-dropdown');
      const toggle = el('summary', 'bc-todo-other-trigger', 'Flere lister');
      toggle.setAttribute('aria-label', 'Flere lister – vælg opgaveliste');
      const menu = el('div', 'bc-todo-other-panel');
      menu.setAttribute('role', 'group');
      menu.setAttribute('aria-label', 'Lister uden plads i fanebjælken');
      dropdown.append(toggle, menu);
      more.append(dropdown);

      const gap = 3;
      // Reserve space for the active tab's action toggle if it overflows.
      const availableWidth = Math.max(0, tabs.clientWidth - 24);
      let used = 0;
      const overflow = [];
      groups.forEach(group => {
        const width = Math.ceil(group.getBoundingClientRect().width);
        if (used + width + (used ? gap : 0) <= availableWidth) {
          used += width + (used ? gap : 0);
        }
        else {
          group.hidden = true;
          const list = lists.find(item => Number(item.id) === Number(group.dataset.listId));
          if (list) overflow.push(list);
        }
      });
      if (!overflow.length) {
        more.hidden = true;
        more.replaceChildren();
        return;
      }
      const activeList = overflow.find(list => Number(list.id) === selected);
      more.classList.toggle('is-active', Boolean(activeList));
      overflow.forEach(list => {
        const id = Number(list.id);
        const item = button((id === selected ? '✓ ' : '') + list.name, () => {
          dropdown.open = false;
          selectList(id);
        }, 'bc-todo-other-item');
        item.setAttribute('aria-current', String(id === selected));
        menu.append(item);
      });
      // Keep the selected list's management controls reachable when its tab overflows.
      if (activeList) more.append(listMenu(activeList));
    }
    function scheduleTabsLayout() {
      if (tabsLayoutScheduled) return;
      tabsLayoutScheduled = true;
      window.requestAnimationFrame(() => {
        tabsLayoutScheduled = false;
        if (root.isConnected) layoutTabs();
      });
    }
    function renderTabs() {
      const tabs = get('tabs');
      tabs.replaceChildren();
      primaryLists().forEach(list => {
        const id = Number(list.id);
        const group = el('div', 'bc-todo-tab-group');
        group.dataset.listId = String(id);
        group.draggable = true;
        group.classList.add('is-draggable');
        group.addEventListener('dragstart', event => {
          if (busy || event.target.closest('.bc-todo-actions')) {
            event.preventDefault();
            return;
          }
          dragList = id;
          event.dataTransfer.effectAllowed = 'move';
          event.dataTransfer.setData('text/plain', String(id));
        });
        group.addEventListener('dragover', event => {
          if (busy || dragList === null || dragList === id) return;
          event.preventDefault();
          event.dataTransfer.dropEffect = 'move';
          const rect = group.getBoundingClientRect();
          group.classList.toggle('drop-before', event.clientX <= rect.left + rect.width / 2);
          group.classList.toggle('drop-after', event.clientX > rect.left + rect.width / 2);
        });
        group.addEventListener('dragleave', event => {
          if (!group.contains(event.relatedTarget)) group.classList.remove('drop-before', 'drop-after');
        });
        group.addEventListener('dragend', () => {
          dragList = null;
          tabs.querySelectorAll('.drop-before,.drop-after').forEach(node => node.classList.remove('drop-before', 'drop-after'));
        });
        group.addEventListener('drop', event => {
          if (busy || dragList === null || dragList === id) return;
          event.preventDefault();
          const source = dragList;
          const rect = group.getBoundingClientRect();
          dragList = null;
          tabs.querySelectorAll('.drop-before,.drop-after').forEach(node => node.classList.remove('drop-before', 'drop-after'));
          reorderTab(source, id, event.clientX > rect.left + rect.width / 2);
        });
        const b = button(list.name, () => selectList(id), 'bc-todo-tab');
        b.setAttribute('aria-pressed', String(selected === id));
        b.title = (Number(list.shared) ? 'Fælles liste' : 'Privat liste') + ' · Træk for at ændre rækkefølge';
        group.append(b);
        if (selected === id) group.append(listMenu(list));
        tabs.append(group);
      });
      const others = get('other-lists');
      const privateOthers = lists.filter(list => !Number(list.shared) && Number(list.owner) !== currentUid);
      others.replaceChildren();
      others.hidden = privateOthers.length === 0;
      if (privateOthers.length) {
        const container = el('div', 'bc-todo-other-list-group');
        const dropdown = el('details', 'bc-todo-other-dropdown');
        const toggle = el('summary', 'bc-todo-other-trigger', 'Andre lister');
        toggle.setAttribute('aria-label', 'Andre lister – vælg privat liste');
        const menu = el('div', 'bc-todo-other-panel');
        menu.setAttribute('role', 'group');
        menu.setAttribute('aria-label', 'Andre brugeres private lister');
        privateOthers.forEach(list => {
          const id = Number(list.id);
          const item = button((selected === id ? '✓ ' : '') + list.name, () => {
            dropdown.open = false;
            selectList(id);
          }, 'bc-todo-other-item');
          item.setAttribute('aria-current', String(selected === id));
          menu.append(item);
        });
        dropdown.append(toggle, menu);
        container.append(dropdown);
        const activeOther = privateOthers.find(list => Number(list.id) === selected);
        if (activeOther) {
          container.classList.add('is-active');
          container.append(listMenu(activeOther));
        }
        others.append(container);
      }
      page.hidden = selected === null;
      scheduleTabsLayout();
    }
    function loadLists(prefer, notice = '') {
      request('loadLists', {}, data => {
        lists = data.list || [];
        recipients = (data.recipients || []).slice().sort((a, b) => a.name.localeCompare(b.name, 'da'));
        users = (data.users || []).slice().sort((a, b) => a.name.localeCompare(b.name, 'da'));
        currentUid = Number(data.current_uid || 0);
        const deepLink = !loadedLists ? Number(new URL(window.location.href).searchParams.get('list')) : null;
        loadedLists = true;
        const wanted = prefer === undefined ? selected ?? deepLink : Number(prefer);
        const previous = selected;
        const fallback = Number(data.default_list);
        selected = lists.some(l => Number(l.id) === wanted) ? wanted :
          lists.some(l => Number(l.id) === fallback) ? fallback :
          (primaryLists().length ? Number(primaryLists()[0].id) :
            (lists.length ? Number(lists[0].id) : null));
        if (previous !== selected) {
          noteOverrides.clear();
          tasks = [];
          get('tag').value = '';
          if (selected !== null) applyPreferences(selected);
        }
        renderTabs();
        showNewList(selected === null);
        if (selected !== null) loadTasks(notice);
        else message(notice || 'Opret din første opgaveliste.');
      });
    }
    function loadTasks(successMessage = '') {
      if (selected === null) return;
      request('loadTasks', {
        list: selected,
        compl: get('completed').checked ? 1 : 0,
        sort: Number(get('sort').value),
        priority: get('sort-priority').checked,
        title: get('sort-title').checked,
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
        if (pendingTaskId !== null) {
          const linked = tasks.find(task => Number(task.id) === pendingTaskId);
          if (linked) {
            pendingTaskId = null;
            openEditor(linked);
            return;
          }
          // Finished tasks live in the separate completed view.
          if (!get('completed').checked && !triedCompletedView) {
            triedCompletedView = true;
            get('completed').checked = true;
            loadTasks();
            return;
          }
          pendingTaskId = null;
          message('Den valgte opgave findes ikke i listen, eller du har ikke adgang.', true);
          return;
        }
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
    function taskMeta(task, complete) {
      const meta = el('div', 'bc-todo-task-meta');
      const due = deadline(task, complete);
      const minutes = Number(task.duration_minutes || 0);
      if (Number.isInteger(minutes) && minutes > 0 && minutes <= 360) {
        const value = String(Math.floor(minutes / 60)) + '.' + String(minutes % 60).padStart(2, '0');
        const status = due.classList.contains('overdue') ? ' overdue' :
          due.classList.contains('today') ? ' today' :
          due.classList.contains('tomorrow') ? ' tomorrow' : '';
        const chip = el('span', 'bc-todo-duration' + status, value);
        chip.title = 'Anslået tidsforbrug: ' + Math.floor(minutes / 60) + ' t ' + (minutes % 60) + ' min';
        chip.setAttribute('aria-label', chip.title);
        meta.append(chip);
      }
      if (task.duedate) meta.append(due);
      return meta;
    }
    function closeSubmenus(panel) {
      panel.querySelectorAll('.bc-todo-submenu').forEach(menu => { menu.hidden = true; });
      panel.querySelectorAll('.bc-todo-submenu-toggle').forEach(toggle => {
        toggle.setAttribute('aria-expanded', 'false');
      });
    }
    function closeMenus() {
      root.querySelectorAll('.bc-todo-other-dropdown[open]').forEach(dropdown => { dropdown.open = false; });
      root.querySelectorAll('.bc-todo-actions').forEach(actions => {
        const panel = actions.querySelector('.bc-todo-action-panel');
        closeSubmenus(panel);
        panel.hidden = true;
        actions.querySelector('.bc-todo-menu-toggle').setAttribute('aria-expanded', 'false');
      });
    }
    function placeMenu(panel) {
      panel.classList.remove('opens-up', 'opens-left', 'is-fixed');
      panel.style.removeProperty('left');
      panel.style.removeProperty('top');
      panel.style.removeProperty('right');
      panel.style.removeProperty('bottom');
      if (panel.closest('.bc-todo-tabs')) {
        // Fixed placement keeps the menu outside the horizontal scroll clip.
        const toggle = panel.parentElement.querySelector('.bc-todo-menu-toggle');
        const anchor = toggle.getBoundingClientRect();
        const width = panel.offsetWidth;
        const height = panel.offsetHeight;
        const left = Math.max(8, Math.min(anchor.left, window.innerWidth - width - 8));
        const top = anchor.bottom + height + 8 <= window.innerHeight
          ? anchor.bottom + 3 : Math.max(8, anchor.top - height - 3);
        panel.classList.add('is-fixed');
        panel.style.left = left + 'px';
        panel.style.top = top + 'px';
        return;
      }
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
    function menuShell(id, label, extraClass = '') {
      const actions = el('div', 'bc-todo-actions' + (extraClass ? ' ' + extraClass : ''));
      const panel = el('div', 'bc-todo-action-panel');
      panel.hidden = true;
      panel.id = id;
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
      toggle.title = label;
      toggle.setAttribute('aria-label', label);
      toggle.setAttribute('aria-expanded', 'false');
      toggle.setAttribute('aria-controls', panel.id);
      actions.append(toggle, panel);
      return {actions, panel};
    }
    function importList(list) {
      if (busy) return;
      closeMenus();
      const picker = document.createElement('input');
      picker.type = 'file';
      picker.accept = '.csv,text/csv';
      picker.addEventListener('change', async () => {
        const file = picker.files?.[0];
        if (!file) return;
        if (file.size === 0 || file.size > 2 * 1024 * 1024) {
          message('CSV-filen skal være mellem 1 byte og 2 MB.', true);
          return;
        }
        if (!window.confirm('Importér opgaver fra "' + file.name + '" til listen "' +
          list.name + '"? Opgaverne tilføjes. Eksisterende opgaver ændres ikke.')) return;
        const body = new FormData();
        body.append('file', file, file.name);
        setBusy(true);
        message('Importerer CSV …');
        try {
          const response = await fetch(config.apiUrl + 'lists/' + encodeURIComponent(list.id) + '/import', {
            method: 'POST',
            credentials: 'same-origin',
            headers: {'X-CSRF-Token': token, 'Accept': 'application/json'},
            body,
          });
          const payload = await response.json().catch(() => ({}));
          if (!response.ok) {
            throw new Error(payload.message || 'HTTP ' + response.status);
          }
          setBusy(false);
          loadTasks(Number(payload.imported) + ' opgaver importeret til "' + list.name + '".');
        }
        catch (error) {
          setBusy(false);
          message('Import mislykkedes: ' + (error.message || 'Ukendt fejl'), true);
        }
      }, {once: true});
      picker.click();
    }
    function exportList(id, format) {
      closeMenus();
      window.open(config.apiUrl + 'lists/' + encodeURIComponent(id) + '/export/' + format, '_blank', 'noopener,noreferrer');
    }
    function listMenu(list) {
      const id = Number(list.id);
      const {actions, panel} = menuShell('bc-todo-list-actions-' + id, 'Listehandlinger for ' + list.name, 'bc-todo-list-actions');
      const visibleTabs = primaryLists();
      const position = visibleTabs.findIndex(item => Number(item.id) === id);
      const moveLeft = button('Flyt fane til venstre', () => {
        closeMenus();
        if (position > 0) reorderTab(id, Number(visibleTabs[position - 1].id), false);
      });
      moveLeft.disabled = position <= 0;
      const moveRight = button('Flyt fane til højre', () => {
        closeMenus();
        if (position >= 0 && position < lists.length - 1) reorderTab(id, Number(visibleTabs[position + 1].id), true);
      });
      moveRight.disabled = position < 0 || position >= visibleTabs.length - 1;
      if (position >= 0) panel.append(moveLeft, moveRight, el('div', 'bc-todo-menu-separator'));
      if (list.can_manage === true) {
        panel.append(button('Redigér liste', () => {
          closeMenus();
          showNewList(true, true, list);
        }));
        panel.append(button('Slet liste', () => {
          closeMenus();
          if (window.confirm('Slet listen "' + list.name + '" og alle dens opgaver permanent?')) {
            request('deleteList', {list: id}, () => loadLists(undefined, 'Listen er slettet.'));
          }
        }, 'bc-todo-delete'));
        panel.append(button('Ryd afsluttede opgaver', () => {
          closeMenus();
          if (window.confirm('Slet alle afsluttede opgaver på listen "' + list.name + '" permanent?')) {
            request('clearCompleted', {list: id}, response => loadTasks(response.deleted + ' afsluttede opgaver slettet.'));
          }
        }));
      }
      if (config.sogoUrl && ((!Number(list.shared) && Number(list.owner) === currentUid) ||
        (Number(list.shared) && Number(list.assigned_uid) === currentUid))) {
        panel.append(button('SOGo-kalender', () => {
          closeMenus();
          window.location.assign(config.sogoUrl);
        }));
      }
      panel.append(button('Importér CSV', () => importList(list)));
      panel.append(submenu(panel, panel.id + '-export', 'Eksportér', [
        {label: 'CSV', action: () => exportList(id, 'csv')},
        {label: 'iCalendar', action: () => exportList(id, 'ics')},
      ]));
      if (list.can_manage === true) {
        panel.append(button(Number(list.shared) ? 'Gør privat' : 'Gør fælles', () => {
          closeMenus();
          showNewList(true, true, list, !Number(list.shared));
        }));
      }
      if (Number(list.shared)) {
        panel.append(button('RSS-feed (kræver login)', () => exportList(id, 'rss')));
      }
      else {
        panel.append(el('p', 'bc-todo-menu-empty', 'RSS-feed (kun fælles lister)'));
      }
      panel.append(el('div', 'bc-todo-menu-separator'));
      const manual = button('Manuel rækkefølge', () => {
        get('sort').value = '0';
        get('sort-priority').checked = false;
        get('sort-title').checked = false;
        changeView();
      }, 'bc-todo-list-option');
      manual.setAttribute('aria-current', String(noSort()));
      panel.append(manual);
      [['sort-priority', 'Sortér efter prioritet'], ['sort-title', 'Sortér efter titel']].forEach(([name, label]) => {
        const item = button(label, () => {
          get(name).checked = !get(name).checked;
          changeView();
        }, 'bc-todo-list-option');
        item.setAttribute('aria-pressed', String(get(name).checked));
        panel.append(item);
      });
      panel.append(el('div', 'bc-todo-menu-separator'));
      const dates = el('div', 'bc-todo-list-date-group');
      dates.setAttribute('role', 'group');
      dates.setAttribute('aria-label', 'Datosortering – vælg én');
      dates.append(el('div', 'bc-todo-menu-label', 'Datosortering'));
      dateSorts.forEach(([sort, label]) => {
        const item = button(label, () => {
          get('sort').value = String(sort);
          changeView();
        }, 'bc-todo-list-option');
        item.setAttribute('aria-current', String(Number(get('sort').value) === sort));
        dates.append(item);
      });
      dates.addEventListener('pointerenter', event => { if (event.pointerType === 'mouse') closeSubmenus(panel); });
      panel.append(dates);
      panel.append(el('div', 'bc-todo-menu-separator'));
      const completed = button('Vis afsluttede opgaver', () => {
        closeMenus();
        get('completed').checked = !get('completed').checked;
        changeView();
      }, 'bc-todo-list-option');
      completed.setAttribute('aria-pressed', String(get('completed').checked));
      panel.append(completed);
      Array.from(panel.children).filter(item => item.tagName === 'BUTTON').forEach(item => {
        item.addEventListener('pointerenter', event => { if (event.pointerType === 'mouse') closeSubmenus(panel); });
      });
      return actions;
    }
    function noSort() {
      return Number(get('sort').value) === 0 && !get('sort-priority').checked && !get('sort-title').checked;
    }
    function manualMode() {
      return noSort() && !get('tag').value && !get('search').value.trim();
    }
    function reorder(task, target, after) {
      if (!manualMode() || Number(task.id) === Number(target.id) || Number(task.compl) !== Number(target.compl)) return;
      request('reorderTask', {list: selected, task: Number(task.id), target: Number(target.id), after}, loadTasks);
    }
    function actionMenu(task) {
      const {actions, panel} = menuShell('bc-todo-actions-' + task.id, 'Handlinger for ' + task.title);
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
      if (manualMode()) {
        const group = tasks.filter(t => Number(t.compl) === Number(task.compl));
        const index = group.findIndex(t => Number(t.id) === Number(task.id));
        if (index > 0) panel.append(button('Flyt op', () => reorder(task, group[index - 1], false)));
        if (index >= 0 && index < group.length - 1) panel.append(button('Flyt ned', () => reorder(task, group[index + 1], true)));
      }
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
      dragTask = null;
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
        if (manualMode()) {
          row.draggable = true;
          row.classList.add('is-manual');
          row.addEventListener('dragstart', event => {
            if (busy || (event.target !== row && event.target.closest('a,button,input,select,textarea'))) {
              event.preventDefault();
              return;
            }
            closeMenus();
            dragTask = task;
            event.dataTransfer.effectAllowed = 'move';
            event.dataTransfer.setData('text/plain', String(task.id));
          });
          row.addEventListener('dragover', event => {
            if (!dragTask || Number(dragTask.id) === Number(task.id) || Number(dragTask.compl) !== Number(task.compl)) return;
            event.preventDefault();
            event.dataTransfer.dropEffect = 'move';
            const rect = row.getBoundingClientRect();
            const after = event.clientY > rect.top + rect.height / 2;
            row.classList.toggle('drop-before', !after);
            row.classList.toggle('drop-after', after);
          });
          row.addEventListener('dragleave', event => {
            if (event.relatedTarget && row.contains(event.relatedTarget)) return;
            row.classList.remove('drop-before', 'drop-after');
          });
          row.addEventListener('dragend', () => {
            dragTask = null;
            root.querySelectorAll('.drop-before,.drop-after').forEach(item => item.classList.remove('drop-before', 'drop-after'));
          });
          row.addEventListener('drop', event => {
            if (!dragTask || Number(dragTask.id) === Number(task.id) || Number(dragTask.compl) !== Number(task.compl)) return;
            event.preventDefault();
            const source = dragTask;
            const rect = row.getBoundingClientRect();
            dragTask = null;
            row.classList.remove('drop-before', 'drop-after');
            reorder(source, task, event.clientY > rect.top + rect.height / 2);
          });
        }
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
        row.append(body, taskMeta(task, complete), actionMenu(task));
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
      const minutes = Number(task?.duration_minutes || 0);
      edit.elements.duration.value = minutes > 0 ? String(Math.floor(minutes / 60)) + '.' + String(minutes % 60).padStart(2, '0') : '';
      get('dialog-status').textContent = '';
      dialog.showModal();
      (noteOnly ? edit.elements.note : edit.elements.title).focus();
    }
    if (typeof ResizeObserver !== 'undefined') {
      const observer = new ResizeObserver(scheduleTabsLayout);
      observer.observe(root.querySelector('.bc-todo-tabs-bar'));
    }
    else {
      window.addEventListener('resize', scheduleTabsLayout);
    }
    root.addEventListener('click', event => {
      if (!event.target.closest('.bc-todo-actions, .bc-todo-other-dropdown')) closeMenus();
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
    get('list-toggle').addEventListener('click', () => showNewList(get('new-list').hidden || Boolean(editingList), true));
    get('list-cancel').addEventListener('click', () => showNewList(false));
    get('list-shared').addEventListener('change', () => {
      get('list-assignee-wrap').hidden = !get('list-shared').checked;
    });
    get('new-list').addEventListener('submit', event => {
      event.preventDefault();
      const f = event.currentTarget;
      const name = f.elements.name.value.trim();
      if (!name) return;
      const shared = get('list-shared').checked;
      const list = editingList;
      const assigned_uid = shared ? Number(get('list-assignee').value || 0) : 0;
      const data = {name, shared, assigned_uid};
      if (list) {
        data.list = Number(list.id);
        if (!shared && Number(list.shared) && !window.confirm('Gør listen privat? Andre medarbejdere mister adgang, og brugerbindingen fjernes.')) return;
      }
      request(list ? 'editList' : 'addList', data, response => {
        f.reset();
        showNewList(false);
        loadLists(response.id, list ? 'Listen er opdateret.' : 'Listen er oprettet.');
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
    ['sort', 'sort-priority', 'sort-title', 'completed'].forEach(name => get(name).addEventListener('change', changeView));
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
