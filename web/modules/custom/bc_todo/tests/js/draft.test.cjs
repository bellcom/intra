const assert = require('node:assert/strict');
const fs = require('node:fs');
const path = require('node:path');
const vm = require('node:vm');
const { test } = require('node:test');

test('pencil carries quick draft, cancel preserves it, successful save clears it', async () => {
  const node = () => ({
    events: {}, elements: {}, value: '', hidden: false, textContent: '',
    classList: { toggle() {} },
    setAttribute() {}, querySelectorAll() { return []; }, replaceChildren() {},
    append() {}, add() {}, focus() {},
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
    jQuery: {ajaxPrefilter() {}}, document: {...node(), createElement: node},
    fetch: async () => ({ok:true, text:async () => 'token'}),
    URL, Option: function(text, value) { this.text = text; this.value = value; },
    FormData: function(form) { return Object.entries(form.elements).map(([k,v]) => [k,v.value]); },
    console, location: {href:'https://test.invalid/todo'},
    MytinytodoAjaxApi: class {
      request(action, params, done) {
        calls.push({action, params});
        done(action === 'loadLists' ? {list:[{id:1,name:'Testliste'}]} : {list:[]});
      }
    },
  };
  ctx.window = ctx;
  vm.createContext(ctx);
  vm.runInContext(fs.readFileSync(path.resolve(__dirname,'../../js/board.js'),'utf8'), ctx);
  ctx.Drupal.behaviors.bcTodo.attach(ctx.document);
  await new Promise(resolve => setImmediate(resolve));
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
