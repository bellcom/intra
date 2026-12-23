const assert = require('node:assert/strict');
const fs = require('node:fs');
const path = require('node:path');
const vm = require('node:vm');
const { test } = require('node:test');

async function board(tasks = []) {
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
  for (const name of ['title','note','tags','prio','duedate']) get('edit').elements[name] = node();
  const calls = [];
  const ctx = {
    Drupal: { behaviors: {} }, once: () => [root],
    drupalSettings: {bcTodo: {apiUrl:'/todo/api/', tokenUrl:'/session/token'}},
    jQuery: {ajaxPrefilter() {}}, document: {...node(), createElement: node, createTextNode: text => ({textContent: text, children: []})},
    fetch: async () => ({ok:true, text:async () => 'token'}),
    URL, Option: function(text, value) { this.text = text; this.value = value; },
    FormData: function(form) { return Object.entries(form.elements).map(([k,v]) => [k,v.value]); },
    console, location: {href:'https://test.invalid/todo'},
    MytinytodoAjaxApi: class {
      request(action, params, done) {
        calls.push({action, params});
        done(action === 'loadLists' ? {list:[{id:1,name:'Testliste'}]} : {list:tasks});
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
