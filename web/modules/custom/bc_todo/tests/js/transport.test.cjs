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
  api.request('addList', {name: 'Skifter', shared: true}, data => { answer = data; });
  assert.equal(answer.id, 42);
  api.request('newTask', {title: '+2 Backup', list: 42, tag: ''}, data => { answer = data; });
  assert.equal(answer.id, 42);
  assert.deepEqual(calls, [
    {url: '/todo/api/lists', method: 'GET'},
    {url: '/todo/api/lists', method: 'POST', body: {action: 'new', name: 'Skifter', shared: true}},
    {url: '/todo/api/tasks', method: 'POST', body: {action: 'newSimple', list: 42, title: '+2 Backup', tag: ''}},
  ]);
  assert.equal(vm.runInContext('typeof $', ctx), 'undefined', 'Do not pollute the Drupal global scope.');
});
