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
    let lists = [], tasks = [], selected = null, editing = null, busy = true;
    let token = '', driver, timer;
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
      const code = xhr && Number.isInteger(xhr.status) && xhr.status > 0
        ? ' (HTTP ' + xhr.status + ')' : '';
      message('Handlingen mislykkedes' + code + '. Forsøg igen, eller genindlæs siden.', true);
      if (code) console.error('BC Todo: anmodningen mislykkedes' + code);
    }
    // The pinned myTinyTodo transport uses jQuery. Scope the header and error
    // handler to its own same-origin URLs; never change global AJAX defaults.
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
    function button(label, fn, cls = 'bc-todo-secondary') {
      const b = el('button', cls, label);
      b.type = 'button';
      b.addEventListener('click', fn);
      return b;
    }
    function renderTabs() {
      const tabs = get('tabs');
      tabs.replaceChildren();
      lists.forEach(list => {
        const id = Number(list.id);
        const b = button(list.name + (Number(list.shared) ? ' · Fælles' : ''), () => {
          if (busy) return;
          selected = id;
          get('tag').value = '';
          renderTabs();
          loadTasks();
        }, 'bc-todo-tab');
        b.setAttribute('aria-pressed', String(selected === id));
        tabs.append(b);
      });
      page.hidden = selected === null;
    }
    function loadLists(prefer) {
      request('loadLists', {}, data => {
        lists = data.list || [];
        const wanted = prefer === undefined ? selected : Number(prefer);
        selected = lists.some(l => Number(l.id) === wanted) ? wanted :
          (lists.length ? Number(lists[0].id) : null);
        renderTabs();
        if (selected !== null) loadTasks();
        else message('Opret din første opgaveliste.');
      });
    }
    function loadTasks() {
      if (selected === null) return;
      request('loadTasks', {
        list: selected,
        compl: get('completed').checked ? 1 : 0,
        sort: Number(get('sort').value),
        search: get('search').value,
      }, data => {
        tasks = data.list || [];
        const tag = get('tag');
        const prev = tag.value;
        const values = [...new Set(tasks.flatMap(tagsOf))].sort((a, b) => a.localeCompare(b, 'da'));
        tag.replaceChildren(new Option('Alle tags', ''));
        values.forEach(value => tag.add(new Option(value, value)));
        if (values.includes(prev)) tag.value = prev;
        renderTasks();
      });
    }
    function tagsOf(task) {
      return (task.tags || '').split(',').map(t => t.trim()).filter(Boolean);
    }
    // Only http(s) links, represented as DOM text and anchors, never raw HTML.
    function linkedText(parent, value) {
      String(value || '').split(/(https?:\/\/[^\s<>"']+)/gi).forEach((part, i) => {
        if (i % 2) {
          const a = el('a', '', part);
          a.href = part;
          a.target = '_blank';
          a.rel = 'noopener noreferrer';
          parent.append(a);
        }
        else parent.append(document.createTextNode(part));
      });
    }
    function localDate() {
      const d = new Date();
      return [d.getFullYear(), String(d.getMonth() + 1).padStart(2, '0'), String(d.getDate()).padStart(2, '0')].join('-');
    }
    function renderTasks() {
      const container = get('tasks');
      const filter = get('tag').value;
      const visible = tasks.filter(task => !filter || tagsOf(task).includes(filter));
      container.replaceChildren();
      message(visible.length + ' opgaver');
      if (!visible.length) {
        container.append(el('p', 'bc-todo-empty', 'Ingen opgaver i denne visning.'));
        return;
      }
      visible.forEach(task => {
        const row = el('div', 'bc-todo-task');
        const complete = Number(task.compl) === 1;
        if (complete) row.classList.add('is-complete');
        const tick = document.createElement('input');
        tick.type = 'checkbox';
        tick.checked = complete;
        tick.setAttribute('aria-label', (complete ? 'Genåbn: ' : 'Afslut: ') + task.title);
        tick.addEventListener('change', () => {
          request('completeTask', {id: task.id, compl: tick.checked ? 1 : 0}, loadTasks);
        });
        row.append(tick);
        const prio = Number(task.prio);
        row.append(el('span', 'bc-todo-prio p' + prio, prio > 0 ? '+' + prio : prio < 0 ? '-1' : ''));
        const body = el('div', 'bc-todo-task-body');
        const title = el('div', 'bc-todo-task-title');
        tagsOf(task).forEach(tag => {
          const chip = button(tag, () => {
            get('tag').value = tag;
            renderTasks();
          }, 'bc-todo-tag');
          title.append(chip);
        });
        const text = el('span', '');
        linkedText(text, task.title);
        title.append(text);
        body.append(title);
        if (task.note) {
          const details = el('details', 'bc-todo-note');
          details.open = get('notes').checked;
          details.append(el('summary', '', 'Bemærkning'));
          const note = el('div', '');
          linkedText(note, task.note);
          details.append(note);
          body.append(details);
        }
        row.append(body);
        if (task.duedate) {
          const shown = task.duedate.split('-').reverse().join('.');
          const cls = !complete && task.duedate < localDate() ? 'overdue' :
            !complete && task.duedate === localDate() ? 'today' : '';
          row.append(el('span', 'bc-todo-due ' + cls, shown));
        }
        else row.append(el('span', ''));
        const actions = el('div', 'bc-todo-actions');
        actions.append(button('Redigér', () => openEditor(task)));
        actions.append(button('Slet', () => {
          if (window.confirm('Vil du slette opgaven?')) {
            request('deleteTask', {id: task.id}, loadTasks);
          }
        }));
        row.append(actions);
        container.append(row);
      });
    }
    function openEditor(task = null) {
      if (busy) return;
      editing = task;
      edit.elements.title.value = task ? task.title : '';
      edit.elements.note.value = task ? task.note || '' : '';
      edit.elements.tags.value = task ? task.tags || '' : '';
      edit.elements.prio.value = task ? String(task.prio) : '0';
      edit.elements.duedate.value = task ? task.duedate || '' : '';
      dialog.showModal();
      edit.elements.title.focus();
    }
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
      values.prio = Number(values.prio);
      values.list = selected;
      if (editing) values.id = editing.id;
      request(editing ? 'editTask' : 'fullNewTask', values, () => {
        dialog.close();
        loadTasks();
      });
    });
    ['sort', 'completed'].forEach(name => get(name).addEventListener('change', loadTasks));
    get('search').addEventListener('input', () => {
      window.clearTimeout(timer);
      timer = window.setTimeout(loadTasks, 250);
    });
    ['tag', 'notes'].forEach(name => get(name).addEventListener('change', renderTasks));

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
