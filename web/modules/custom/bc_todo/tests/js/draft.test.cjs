const assert = require('node:assert/strict');
const fs = require('node:fs');
const path = require('node:path');
const vm = require('node:vm');
const { test } = require('node:test');

async function board(tasks = [], listData = {list:[{id:1,name:'Testliste'}]}, savedPreferences = {}) {
  const node = tag => ({
    tagName: typeof tag === 'string' ? tag.toUpperCase() : '', children: [], attributes: {},
    events: {}, elements: {}, value: '', hidden: false, textContent: '',
    classList: { toggle() {}, add() {} },
    setAttribute(name, value) { this.attributes[name] = value; },
    querySelectorAll() { return []; },
    replaceChildren(...children) { this.children = children; this.value = ''; },
    append(...children) { this.children.push(...children); },
    add(child) { this.children.push(child); }, focus() {},
    addEventListener(name, fn) { this.events[name] = fn; },
    reset() { Object.values(this.elements).forEach(field => { field.value = ''; }); },
    showModal() { this.open = true; }, close() { this.open = false; },
  });
  const hooks = new Map();
  const get = name => {
    if (!hooks.has(name)) hooks.set(name, node());
    return hooks.get(name);
  };
  const root = node();
  root.querySelector = selector => get(selector.match(/data-todo="([^"]+)"/)[1]);
  get('new-task').elements.title = node();
  get('new-list').elements.name = node();
  get('new-list').hidden = true;
  for (const name of ['title','note','tags','prio','duedate']) get('edit').elements[name] = node();
  const calls = [];
  const ctx = {
    Drupal: { behaviors: {} }, once: () => [root],
    drupalSettings: {bcTodo: {apiUrl:'/todo/api/', tokenUrl:'/session/token'}},
    jQuery: {ajaxPrefilter() {}}, document: {...node(), createElement: node, createTextNode: text => ({textContent: text, children: []})},
    fetch: async () => ({ok:true, text:async () => 'token'}),
    URL, Option: function(text, value) { this.text = text; this.value = value; },
    FormData: function(form) { return Object.entries(form.elements).map(([k,v]) => [k,v.value]); },
    console, confirm: () => true, location: {href:'https://test.invalid/todo'},
    localStorage: {getItem: key => savedPreferences[key] ?? null, setItem: (key, value) => { savedPreferences[key] = value; }},
    MytinytodoAjaxApi: class {
      request(action, params, done) {
        calls.push({action, params});
        done(action === 'loadLists' ? listData : action === 'editList' ? {id: params.list} : {list:tasks});
      }
    },
  };
  ctx.window = ctx;
  vm.createContext(ctx);
  vm.runInContext(fs.readFileSync(path.resolve(__dirname,'../../js/board.js'),'utf8'), ctx);
  ctx.Drupal.behaviors.bcTodo.attach(ctx.document);
  await new Promise(resolve => setImmediate(resolve));
  return {get, calls};
}
test('pencil carries quick draft, cancel preserves it, successful save clears it', async () => {
  const {get, calls} = await board();
  get('new-task').elements.title.value = 'Todo';
  get('full-add').events.click();
  assert.equal(get('edit').elements.title.value, 'Todo');
  get('cancel').events.click();
  assert.equal(get('new-task').elements.title.value, 'Todo');
  get('full-add').events.click();
  get('edit').elements.title.value = 'Ny titel';
  get('edit').events.submit({preventDefault() {}});
  const save = calls.find(call => call.action === 'fullNewTask');
  assert.equal(save.params.title, 'Ny titel');
  assert.equal(get('new-task').elements.title.value, '');
});

test('tag filter toggles, resets even with zero visible tasks, and preserves search', async () => {
  const tasks = [
    {id: 1, title: 'Server', tags: 'drift,hosting', compl: 0, prio: 0},
    {id: 2, title: 'Projekt', tags: 'projekt', compl: 0, prio: 0},
  ];
  const {get} = await board(tasks);
  const allNodes = node => [node, ...(node.children || []).flatMap(allNodes)];
  const chip = name => allNodes(get('tasks')).find(n => n.className === 'bc-todo-tag' && n.textContent === name);
  const count = () => get('count').textContent;
  const reset = get('tag-clear');
  assert.equal(count(), 2);
  assert.equal(reset.hidden, true);
  chip('drift').events.click();
  assert.equal(count(), 1);
  assert.equal(get('tag').value, 'drift');
  assert.equal(chip('drift').attributes['aria-pressed'], 'true');
  assert.equal(reset.hidden, false);
  chip('drift').events.click();
  assert.equal(count(), 2);
  assert.equal(get('tag').value, '');
  assert.equal(reset.hidden, true);
  get('tag').value = 'hosting';
  get('tag').events.change();
  assert.equal(count(), 1);
  get('search').value = 'Projekt';
  get('search').events.input();
  assert.equal(count(), 0);
  assert.equal(reset.hidden, false);
  reset.events.click();
  assert.equal(count(), 1);
  assert.equal(get('search').value, 'Projekt');
  assert.equal(get('tag').value, '');
  assert.equal(reset.hidden, true);
  get('search').value = '';
  get('search').events.input();
  get('tag').value = 'drift';
  get('tag').events.change();
  get('tag').value = '';
  get('tag').events.change();
  assert.equal(count(), 2);
});

test('task row keeps controls in order and safely linkifies titles and notes', async () => {
  const title = 'Se (https://example.com/a_(b)), http://example.org/?x=1&y=2. <script>alert(1)</script>';
  const note = 'Dokumentation:\nHTTPS://example.net/wiki#test\njavascript:alert(1) ftp://example.com https://?';
  const {get} = await board([{id: 1, title, note, tags: 'drift', compl: 0, prio: 2, duedate: '2027-01-03'}]);
  const row = get('tasks').children[0];
  assert.deepEqual(row.children.map(n => n.className), [
    'bc-todo-note-toggle', 'bc-todo-complete', 'bc-todo-task-body', row.children[3].className, 'bc-todo-actions',
  ]);
  assert.match(row.children[3].className, /^bc-todo-due /);
  const titleLine = row.children[2].children[0];
  assert.deepEqual(titleLine.children.map(n => n.className), ['bc-todo-prio p2', 'bc-todo-tag', 'bc-todo-title-text']);
  const titleText = titleLine.children[2];
  const noteText = row.children[2].children[1];
  const getText = node => node.children.map(n => n.textContent).join('');
  const links = node => node.children.filter(n => n.tagName === 'A');
  assert.equal(getText(titleText), title);
  assert.equal(getText(noteText), note);
  assert.deepEqual(links(titleText).map(n => n.href), ['https://example.com/a_(b)', 'http://example.org/?x=1&y=2']);
  assert.deepEqual(links(noteText).map(n => n.href), ['HTTPS://example.net/wiki#test']);
  for (const link of [...links(titleText), ...links(noteText)]) {
    assert.equal(link.target, '_blank');
    assert.equal(link.rel, 'noopener noreferrer');
  }
  assert.equal(noteText.hidden, true);
  row.children[0].events.click();
  assert.equal(noteText.hidden, false);
});

test('double-click on a task opens full edit, but interactive controls are excluded', async () => {
  const task = {id: 42, title: 'Server', note: 'Kontrol', tags: 'drift', prio: 2, duedate: '2027-01-03', compl: 0};
  const {get, calls} = await board([task]);
  const row = get('tasks').children[0];
  const edit = get('edit');
  const dialog = get('dialog');
  const count = calls.length;
  let prevented = false;
  const event = interactive => ({
    button: 0,
    target: {closest: () => interactive ? {} : null},
    preventDefault: () => { prevented = true; },
  });
  row.events.dblclick(event(true));
  assert.equal(Boolean(dialog.open), false);
  assert.equal(prevented, false);
  row.events.dblclick({...event(false), button: 1});
  assert.equal(Boolean(dialog.open), false);
  row.events.dblclick(event(false));
  assert.equal(dialog.open, true);
  assert.equal(get('dialog-title').textContent, 'Redigér opgave');
  assert.equal(prevented, true);
  for (const field of ['title','note','tags','duedate']) assert.equal(edit.elements[field].value, task[field]);
  assert.equal(edit.elements.prio.value, '2');
  edit.elements.title.value = 'Ugemt ændring';
  row.events.dblclick(event(false));
  assert.equal(edit.elements.title.value, 'Ugemt ændring', 'Do not reset an already-open editor');
  get('cancel').events.click();
  assert.equal(dialog.open, false);
  assert.equal(calls.length, count, 'Double-click does not write to the API');
});

test('assigned shared list opens by default and used users cannot be selected in list editing', async () => {
  const {get, calls} = await board([], {
    list: [
      {id: 1, name: 'Anden', shared: 1, assigned_uid: 8, can_manage: true},
      {id: 2, name: 'Min fælles', shared: 1, assigned_uid: 7, can_manage: true},
    ],
    users: [{id: 7, name: 'Mig'}, {id: 8, name: 'Kollega'}, {id: 9, name:'Ledig'}],
    default_list: 2, current_uid: 7,
  });
  assert.equal(calls.find(c => c.action === 'loadTasks').params.list, 2);
  const allNodes = node => [node, ...(node.children || []).flatMap(allNodes)];
  const menuButton = label => allNodes(get('tabs')).find(n => n.tagName === 'BUTTON' && n.textContent === label);
  assert.equal(menuButton('Min fælles').attributes['aria-pressed'], 'true');
  menuButton('Redigér liste').events.click();
  const field = get('list-assignee');
  assert.equal(get('new-list').elements.name.value, 'Min fælles');
  assert.equal(field.value, '7');
  assert.equal(field.children.find(n => n.value === '8').disabled, true);
  assert.equal(field.children.find(n => n.value === '9').disabled, false);
  assert.equal(get('list-shared').checked, true);
  get('new-list').elements.name.value = 'Rettet';
  field.value = '9';
  get('new-list').events.submit({preventDefault() {}, currentTarget:get('new-list')});
  const edit = calls.find(c => c.action === 'editList');
  assert.equal(edit.params.list, 2);
  assert.equal(edit.params.assigned_uid, 9);
  assert.equal(edit.params.name, 'Rettet');
  menuButton('Manuel rækkefølge').events.click();
  assert.equal(calls.filter(c => c.action === 'loadTasks').at(-1).params.sort, 0);
  menuButton('Vis afsluttede opgaver').events.click();
  assert.equal(calls.filter(c => c.action === 'loadTasks').at(-1).params.compl, 1);
});

test('manual order exposes task move controls only without an active filter', async () => {
  const {get, calls} = await board([
    {id: 1, title: 'Første', tags: 'drift', compl: 0, prio: 0},
    {id: 2, title: 'Anden', tags: '', compl: 0, prio: 0},
  ]);
  get('sort').value = '0';
  get('sort').events.change();
  const allNodes = node => [node, ...(node.children || []).flatMap(allNodes)];
  const find = (node, text) => allNodes(node).find(n => n.textContent === text && n.tagName === 'BUTTON');
  assert.equal(get('tasks').children[0].draggable, true);
  find(get('tasks').children[1], 'Flyt op').events.click();
  const reorder = calls.find(c => c.action === 'reorderTask');
  assert.equal(reorder.params.task, 2);
  assert.equal(reorder.params.target, 1);
  assert.equal(reorder.params.after, false);
  get('tag').value = 'drift';
  get('tag').events.change();
  assert.notEqual(get('tasks').children[0].draggable, true);
  assert.equal(find(get('tasks').children[0], 'Flyt ned'), undefined);
});


test('priority and title combine with one date criterion, persist and reset manually', async () => {
  const saved = {'bc-todo:/todo/api/:7:1': JSON.stringify({sort: 1, completed: true})};
  const {get, calls} = await board([{id:1,title:'Opgave',prio:2,compl:0}], {
    list:[{id:1,name:'Første'},{id:2,name:'Anden'}], current_uid:7, default_list:1,
  }, saved);
  const allNodes = node => [node, ...(node.children || []).flatMap(allNodes)];
  const menu = label => allNodes(get('tabs')).find(n => n.tagName === 'BUTTON' && n.textContent === label);
  const last = () => calls.filter(c => c.action === 'loadTasks').at(-1).params;
  const assertDate = label => {
    const group = allNodes(get('tabs')).find(n => n.className === 'bc-todo-list-date-group');
    assert.deepEqual(group.children.filter(n => n.attributes['aria-current'] === 'true').map(n => n.textContent), [label]);
  };
  assert.equal(last().priority, true, 'Legacy priority sort migrates to priority plus deadline');
  assert.equal(last().sort, 2);
  assert.equal(last().compl, 1);
  assertDate('Sortér efter deadline');
  menu('Sortér efter oprettelsesdato').events.click();
  assert.equal(last().sort, 3);
  assert.equal(last().priority, true);
  assertDate('Sortér efter oprettelsesdato');
  menu('Sortér efter titel').events.click();
  assert.equal(last().title, true);
  assert.equal(last().priority, true);
  assert.equal(last().sort, 3);
  assert.equal(menu('Sortér efter prioritet').attributes['aria-pressed'], 'true');
  assert.equal(menu('Sortér efter titel').attributes['aria-pressed'], 'true');
  menu('Sortér efter ændringsdato').events.click();
  assertDate('Sortér efter ændringsdato');
  assert.equal(last().priority, true);
  assert.equal(last().title, true);
  assert.equal(last().sort, 4);
  menu('Anden').events.click();
  assert.equal(last().sort, 2);
  assert.equal(last().priority, false);
  assert.equal(last().title, false);
  menu('Første').events.click();
  assert.equal(last().sort, 4);
  assert.equal(last().priority, true);
  assert.equal(last().title, true);
  assert.equal(JSON.parse(saved['bc-todo:/todo/api/:7:1']).priority, true);
  menu('Ingen datosortering').events.click();
  assertDate('Ingen datosortering');
  assert.equal(last().priority, true);
  assert.equal(last().title, true);
  assert.notEqual(get('tasks').children[0].draggable, true);
  menu('Manuel rækkefølge').events.click();
  assert.equal(last().sort, 0);
  assert.equal(last().priority, false);
  assert.equal(last().title, false);
  assert.equal(get('tasks').children[0].draggable, true);
  get('sort-priority').checked = true;
  get('sort-priority').events.change();
  assert.equal(last().priority, true);
  assert.equal(menu('Sortér efter prioritet').attributes['aria-pressed'], 'true');
  assert.notEqual(get('tasks').children[0].draggable, true);
});
