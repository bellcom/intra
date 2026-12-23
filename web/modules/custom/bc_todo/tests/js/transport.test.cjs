const assert = require('node:assert/strict');
const fs = require('node:fs');
const path = require('node:path');
const vm = require('node:vm');
const { test } = require('node:test');

const source = fs.readFileSync(path.resolve(__dirname, '../../upstream/mytinytodo_api.js'), 'utf8');

test('upstream driver loads and posts with Drupal noConflict (no global $)', () => {
  const calls = [];
  const jquery = {
    ajax(options) {
      calls.push({url: options.url, method: options.method, body: JSON.parse(options.data)});
      options.success({id: 42});
    },
    getJSON(url, callback) {
      calls.push({url, method: 'GET'});
      callback({list: []});
    },
  };
  const ctx = {
    jQuery: jquery,
    mytinytodo: {apiUrl: '/todo/api/', errorDenied() { throw new Error('denied'); }},
  };
  ctx.window = ctx;
  vm.createContext(ctx);
  assert.equal(vm.runInContext('typeof $', ctx), 'undefined');
  vm.runInContext(source, ctx);
  const api = new ctx.MytinytodoAjaxApi({useREST: false});
  let answer;
  api.request('loadLists', {}, data => { answer = data; });
  assert.equal(answer.list.length, 0);
  api.request('loadTasks', {list:42, compl:0, sort:2, priority:true, title:false}, data => { answer = data; });
  api.request('addList', {name: 'Skifter', shared: true, assigned_uid: 8}, data => { answer = data; });
  assert.equal(answer.id, 42);
  api.request('newTask', {title: '+2 Backup', list: 42, tag: ''}, data => { answer = data; });
  assert.equal(answer.id, 42);
  api.request('editNote', {id: 42, note: 'Ny note'}, data => { answer = data; });
  api.request('setTaskPriority', {id: 42, priority: 2}, data => { answer = data; });
  api.request('moveTask', {id: 42, from: 1, to: 2}, data => { answer = data; });
  api.request('transferTask', {id: 42, from: 1, recipient: 8}, data => { answer = data; });
  api.request('editList', {list: 42, name: 'Ny titel', shared: true, assigned_uid: 8}, data => { answer = data; });
  api.request('clearCompleted', {list: 42}, data => { answer = data; });
  api.request('reorderTask', {list: 42, task: 1, target: 2, after: true}, data => { answer = data; });
  api.request('deleteList', {list: 42}, data => { answer = data; });
  assert.deepEqual(calls, [
    {url: '/todo/api/lists', method: 'GET'},
    {url: '/todo/api/tasks?list=42&compl=0&sort=2&priority=1&title=0', method: 'GET'},
    {url: '/todo/api/lists', method: 'POST', body: {action: 'new', name: 'Skifter', shared: true, assigned_uid: 8}},
    {url: '/todo/api/tasks', method: 'POST', body: {action: 'newSimple', list: 42, title: '+2 Backup', tag: ''}},
    {url: '/todo/api/tasks/42', method: 'POST', body: {action: 'note', note: 'Ny note'}},
    {url: '/todo/api/tasks/42', method: 'POST', body: {action: 'priority', prio: 2}},
    {url: '/todo/api/tasks/42', method: 'POST', body: {action: 'move', from: 1, to: 2}},
    {url: '/todo/api/tasks/42', method: 'POST', body: {action: 'transfer', from: 1, recipient: 8}},
    {url: '/todo/api/lists/42', method: 'POST', body: {action: 'edit', name: 'Ny titel', shared: true, assigned_uid: 8}},
    {url: '/todo/api/lists/42', method: 'POST', body: {action: 'clearCompleted'}},
    {url: '/todo/api/lists/42', method: 'POST', body: {action: 'order', task: 1, target: 2, after: true}},
    {url: '/todo/api/lists/42', method: 'POST', body: {action: 'delete'}},

  ]);
  assert.equal(vm.runInContext('typeof $', ctx), 'undefined', 'Do not pollute the Drupal global scope.');
});
