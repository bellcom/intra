/*
 * Optional browser smoke test. Run with Node and Playwright installed.
 * Uses synthetic in-memory API data only; never connects to Drupal.
 */
const { chromium } = require('playwright');
const assert = require('node:assert/strict');
const path = require('node:path');
const fs = require('node:fs');
const moduleDir = path.resolve(__dirname, '../..');

(async () => {
  const browser = await chromium.launch({
    ...(process.env.CHROMIUM_PATH ? { executablePath: process.env.CHROMIUM_PATH } : {}),
    args: ['--no-sandbox'],
  });
  try {
    const page = await browser.newPage({ viewport: { width: 1200, height: 720 } });
    const errors = [];
    page.on('pageerror', err => errors.push(String(err)));
    const markup = fs.readFileSync(path.join(moduleDir, 'templates/bc-todo-board.html.twig'), 'utf8');
    await page.route('https://todo.test/**', route =>
      route.fulfill({ contentType: 'text/html', body: '<!doctype html><html lang="da"><meta charset="utf-8"><body style="margin:18px">' + markup + '</body></html>' }));
    await page.goto('https://todo.test/todo');
    await page.addStyleTag({ path: path.join(moduleDir, 'css/board.css') });
    await page.evaluate(() => {
      const key = offset => {
        const d = new Date();
        d.setDate(d.getDate() + offset);
        return [d.getFullYear(), String(d.getMonth() + 1).padStart(2, '0'), String(d.getDate()).padStart(2, '0')].join('-');
      };
      let lists = [
        { id: 1, name: 'Medarbejder A', shared: 1 },
        { id: 2, name: 'Medarbejder B', shared: 1 },
        { id: 3, name: 'Medarbejder C', shared: 1 },
        { id: 4, name: 'Medarbejder D', shared: 1 },
        { id: 5, name: 'Medarbejder E', shared: 1 },
        { id: 6, name: 'Medarbejder F', shared: 1 },
        { id: 7, name: 'Min huskeliste', shared: 0 },
      ];
      let tasks = [
        { id: 11, list_id: 1, title: 'Single Sign-On: https://example.com/project/123 – gennemgå brugermapping (1t)', tags: 'Projekt', prio: 0, duedate: key(-1), note: '', compl: 0 },
        { id: 12, list_id: 1, title: 'Gør den nye server færdig – kontrollér konfiguration og backup', tags: 'Hosting,IDP', prio: 1, duedate: key(0), note: 'Kontrollér konfigurationen på udvikling inden produktion. https://example.org/backup.', compl: 0 },
        { id: 13, list_id: 1, title: 'Videreudvikling af intranet (1t)', tags: '', prio: 2, duedate: key(1), note: 'Gennemgå næste udviklingsopgave.', compl: 0 },
        { id: 14, list_id: 1, title: 'Supportvagt fra 8-12', tags: '', prio: 2, duedate: key(1), note: '', compl: 0 },
        { id: 15, list_id: 1, title: 'Ugentlig kontrol af supportsager og registrering af tidsforbrug', tags: '', prio: 0, duedate: key(1), note: 'Se intern arbejdsgang.', compl: 0 },
        { id: 16, list_id: 1, title: 'Fredag – tilkaldevagt', tags: '', prio: 2, duedate: key(3), note: '', compl: 0 },
      ];
      lists = lists.map(l => ({...l, can_manage:true}));
      lists[0].assigned_uid = 7;
      lists[1].assigned_uid = 8;
      // The assigned user's list should open even when not first.
      [lists[0], lists[1]] = [lists[1], lists[0]];
      let counter = 20;
      window.Drupal = { behaviors: {} };
      window.once = (id, selector, context) => Array.from(context.querySelectorAll(selector));
      window.drupalSettings = { bcTodo: { apiUrl: '/todo/api/', tokenUrl: '/session/token' } };
      window.fetch = async () => ({ ok: true, text: async () => 'test-token' });
      window.testCalls = [];
      let prefilter;
      function respond(method, url, data, callback) {
        const u = new URL(url, location.href);
        const headers = {};
        const xhr = { setRequestHeader(k, v) { headers[k] = v; }, fail() {} };
        prefilter({ url, type: method }, {}, xhr);
        window.testCalls.push({ method, path: u.pathname, data, headers, query: Object.fromEntries(u.searchParams) });
        const list = Number(u.searchParams.get('list'));
        let result;
        if (method === 'GET') {
          result = u.pathname.endsWith('lists') ? { list: lists, users: [{id:7,name:'Mig'}, {id:8,name:'Testmodtager'}, {id:9,name:'Ledig'}], recipients: [{ id: 8, name: 'Testmodtager' }], current_uid:7, default_list:lists.find(l => l.assigned_uid === 7)?.id } : {
            list: tasks.filter(t => t.list_id === list && (u.searchParams.get('compl') === '1' || !t.compl)),
          };
        } else if (u.pathname.endsWith('lists')) {
          const id = counter++;
          lists.push({ id, name: data.name, shared: Number(data.shared), assigned_uid: data.assigned_uid, can_manage:true });
          result = { id };
        } else if (/\/lists\/\d+$/.test(u.pathname)) {
          const id = Number(u.pathname.split('/').pop());
          const l = lists.find(l => l.id === id);
          if (data.action === 'edit') Object.assign(l, {name:data.name, shared:Number(data.shared), assigned_uid:data.assigned_uid});
          if (data.action === 'delete') {
            lists = lists.filter(l => l.id !== id);
            tasks = tasks.filter(t => t.list_id !== id);
          }
          if (data.action === 'clearCompleted') {
            const before = tasks.length;
            tasks = tasks.filter(t => t.list_id !== id || !t.compl);
            result = {id, deleted:before - tasks.length};
          }
          if (data.action === 'order') {
            const task = tasks.find(t => t.id === data.task);
            tasks = tasks.filter(t => t.id !== data.task);
            const target = tasks.findIndex(t => t.id === data.target);
            tasks.splice(target + Number(data.after), 0, task);
          }
          result ||= {id};
        } else if (u.pathname.endsWith('tasks')) {
          const id = counter++;
          tasks.push({ id, list_id: data.list, title: data.title, note: data.note || '', tags: data.tags || '', prio: data.prio || 0, duedate: data.duedate || null, compl: 0 });
          result = { id };
        } else {
          const id = Number(u.pathname.split('/').pop());
          const task = tasks.find(t => t.id === id);
          if (data.action === 'note') task.note = data.note;
          if (data.action === 'priority') task.prio = data.prio;
          if (data.action === 'complete') task.compl = Number(data.compl);
          if (data.action === 'move') task.list_id = Number(data.to);
          if (data.action === 'transfer') task.list_id = 999;
          if (data.action === 'delete') tasks = tasks.filter(t => t.id !== id);
          result = { id };
        }
        queueMicrotask(() => callback(result));
      }
      window.jQuery = {
        ajaxPrefilter(fn) { prefilter = fn; },
        getJSON(url, callback) { respond('GET', url, null, callback); },
        ajax(opts) { respond(opts.method, opts.url, JSON.parse(opts.data), opts.success); },
      };
    });
    await page.addScriptTag({ path: path.join(moduleDir, 'upstream/mytinytodo_api.js') });
    await page.addScriptTag({ path: path.join(moduleDir, 'js/board.js') });
    await page.evaluate(() => Drupal.behaviors.bcTodo.attach(document));
    await page.locator('.bc-todo-tab').first().waitFor();
    await page.getByText('Forfalden', {exact: true}).waitFor();
    assert.equal(await page.locator('[data-todo=count]').innerText(), '6');
    assert.equal(await page.locator('[data-todo=new-list]').isVisible(), false);
    assert.equal(await page.getByRole('button', {name:'Medarbejder A',exact:true}).getAttribute('aria-pressed'), 'true');
    // The real intranet theme uses oversized buttons; mimic it in the test.
    const largeButtons = await page.addStyleTag({content:'button { min-height:54px !important; height:54px !important; min-width:100px !important; font-size:16px !important; padding:18px !important; }'});
    const tabHeight = await page.getByRole('button', {name:'Medarbejder A',exact:true}).evaluate(el => el.getBoundingClientRect().height);
    assert.equal(tabHeight, 28);
    await page.getByRole('button', {name:'Listehandlinger for Medarbejder A',exact:true}).click();
    const menuSizes = await page.locator('.bc-todo-list-actions > .bc-todo-action-panel').evaluate(panel => {
      const buttons = [...panel.querySelectorAll('button')].map(b => b.getBoundingClientRect().height).filter(h => h > 0);
      return {height:panel.getBoundingClientRect().height, largest:Math.max(...buttons)};
    });
    assert.ok(menuSizes.largest <= 32, 'Compact list menu entries under oversized theme buttons');
    assert.ok(menuSizes.height < 400, 'Compact list menu');
    await largeButtons.evaluate(el => el.remove());

    await page.getByRole('button', {name:'Redigér liste',exact:true}).click();
    assert.equal(await page.locator('[data-todo=list-assignee]').inputValue(), '7');
    assert.equal(await page.locator('[data-todo=list-assignee] option[value="8"]').isDisabled(), true);
    await page.locator('[data-todo=new-list] [name=name]').fill('Medarbejder A opdateret');
    await page.getByRole('button', {name:'Gem liste',exact:true}).click();
    await page.getByRole('button', {name:'Medarbejder A opdateret',exact:true}).waitFor();
    await page.getByRole('button', {name:'Listehandlinger for Medarbejder A opdateret',exact:true}).click();
    await page.getByRole('button', {name:'Redigér liste',exact:true}).click();
    await page.locator('[data-todo=new-list] [name=name]').fill('Medarbejder A');
    await page.getByRole('button', {name:'Gem liste',exact:true}).click();
    await page.getByRole('button', {name:'Medarbejder A',exact:true}).waitFor();
    await page.waitForFunction(() => document.querySelector('[data-todo=count]').textContent === '6');

    // Simulate large global theme form controls loaded after BC Todo's CSS.
    const themeStyle = await page.addStyleTag({content: 'input[type=checkbox] { width:54px !important; height:54px !important; min-width:54px !important; min-height:54px !important; padding:10px !important; } select { height:36px !important; min-height:36px !important; width:250px !important; }'});
    const filterSizes = await page.locator('.bc-todo-filters').evaluate(filters => {
      const completed = filters.querySelector('[data-todo=completed]').getBoundingClientRect();
      const sort = filters.querySelector('[data-todo=sort]').getBoundingClientRect();
      const tag = filters.querySelector('[data-todo=tag]').getBoundingClientRect();
      return {checkbox:completed.width, checkboxHeight:completed.height, sort:sort.height, tag:tag.height, sortWidth:sort.width, tagWidth:tag.width, height:filters.getBoundingClientRect().height};
    });
    assert.equal(filterSizes.checkbox, 14);
    assert.equal(filterSizes.checkboxHeight, 14);
    assert.equal(filterSizes.sort, 25);
    assert.equal(filterSizes.tag, 25);
    assert.ok(filterSizes.sortWidth <= 150 && filterSizes.tagWidth <= 150);
    assert.ok(filterSizes.height <= 27, 'Keep the desktop filter toolbar on one compact line');
    await themeStyle.evaluate(el => el.remove());

    const listMenu = page.getByRole('button', {name:'Listehandlinger for Medarbejder A', exact:true});
    const dateGroup = page.getByRole('group', {name:'Datosortering – vælg én'});
    await listMenu.click();
    await page.getByRole('button', {name:'Sortér efter prioritet', exact:true}).click();
    assert.equal(await page.locator('[data-todo=sort-priority]').isChecked(), true);
    assert.equal(await page.locator('[data-todo=sort]').inputValue(), '2');
    await listMenu.click();
    assert.equal(await dateGroup.locator('[aria-current=true]').count(), 1);
    await dateGroup.getByRole('button', {name:'Sortér efter oprettelsesdato', exact:true}).click();
    assert.equal(await page.locator('[data-todo=sort-priority]').isChecked(), true);
    assert.equal(await page.locator('[data-todo=sort]').inputValue(), '3');
    const sortQuery = await page.evaluate(() => window.testCalls.filter(c => c.method === 'GET' && c.path.endsWith('/tasks')).at(-1).query);
    assert.equal(sortQuery.sort, '3');
    assert.equal(sortQuery.priority, '1');
    await listMenu.click();
    assert.equal(await dateGroup.locator('[aria-current=true]').innerText(), 'Sortér efter oprettelsesdato');
    await listMenu.click();
    await page.locator('[data-todo=sort-priority]').uncheck();
    await page.locator('[data-todo=sort]').selectOption('2');


    assert.equal(await page.locator('.bc-todo-title-text a').first().getAttribute('href'), 'https://example.com/project/123');
    assert.equal(await page.locator('.bc-todo-title-text a').first().getAttribute('target'), '_blank');
    const shortRow = page.locator('.bc-todo-task').nth(3);
    const sizes = await shortRow.evaluate(row => {
      const check = row.querySelector('.bc-todo-complete').getBoundingClientRect();
      const body = row.querySelector('.bc-todo-task-body').getBoundingClientRect();
      const due = row.querySelector('.bc-todo-due').getBoundingClientRect();
      const menu = row.querySelector('.bc-todo-menu-toggle').getBoundingClientRect();
      return {row:row.getBoundingClientRect().height, check:check.width, order:check.right <= body.left && body.right <= due.left && due.right <= menu.left};
    });
    assert.ok(sizes.row <= 34, 'Compact one-line task row');
    assert.equal(sizes.check, 14);
    assert.ok(sizes.order, 'Checkbox, body, due date, menu are laid out in order');
    const bg = () => shortRow.evaluate(row => getComputedStyle(row).backgroundColor);
    await page.locator('.bc-todo-heading').hover();
    const resting = await bg();
    await shortRow.hover();
    assert.notEqual(await bg(), resting, 'Task row highlights on hover');
    await page.locator('.bc-todo-heading').hover();
    assert.equal(await bg(), resting, 'Highlight disappears after mouse leaves');
    await shortRow.locator('.bc-todo-due').dblclick();
    assert.equal(await page.locator('[data-todo=dialog-title]').innerText(), 'Redigér opgave');
    assert.equal(await page.locator('[data-todo=edit] input[name=title]').inputValue(), 'Supportvagt fra 8-12');
    await page.locator('[data-todo=dialog]').getByRole('button', {name:'Annuller',exact:true}).click();
    await page.locator('.bc-todo-title-text a').first().dispatchEvent('dblclick', {button:0, bubbles:true});
    assert.equal(await page.locator('[data-todo=dialog]').isVisible(), false, 'Double-click on link does not edit');


    if (process.env.BC_TODO_SCREENSHOT) await page.screenshot({path: process.env.BC_TODO_SCREENSHOT});
    const tag = page.getByRole('button', {name:'Hosting', exact:true});
    const resetTag = page.locator('[data-todo=tag-clear]');
    assert.equal(await resetTag.isVisible(), false);
    await tag.click();
    assert.equal(await page.locator('[data-todo=count]').innerText(), '1');
    assert.equal(await tag.getAttribute('aria-pressed'), 'true');
    assert.equal(await resetTag.isVisible(), true);
    await tag.click();
    assert.equal(await page.locator('[data-todo=count]').innerText(), '6');
    assert.equal(await resetTag.isVisible(), false);
    await page.locator('[data-todo=tag]').selectOption('Hosting');
    await page.locator('[data-todo=search]').fill('does not match');
    assert.equal(await page.locator('[data-todo=count]').innerText(), '0');
    await resetTag.click();
    assert.equal(await page.locator('[data-todo=tag]').inputValue(), '');
    assert.equal(await page.locator('[data-todo=search]').inputValue(), 'does not match');
    await page.locator('[data-todo=search]').fill('');
    assert.equal(await page.locator('[data-todo=count]').innerText(), '6');
    await page.locator('[data-todo=tag]').selectOption('Hosting');
    await page.locator('[data-todo=tag]').selectOption('');
    assert.equal(await page.locator('[data-todo=count]').innerText(), '6');
    assert.equal(await resetTag.isVisible(), false);
    await page.locator('[data-todo=search]').fill('Hosting');
    assert.equal(await page.locator('[data-todo=count]').innerText(), '1');
    await page.locator('[data-todo=search]').fill('');
    await page.getByRole('button', { name: 'Vis', exact: true }).click();
    assert.equal(await page.locator('.bc-todo-note:visible').count(), 3);
    assert.equal(await page.locator('.bc-todo-note a:visible').first().getAttribute('href'), 'https://example.org/backup');
    await page.getByRole('button', { name: 'Skjul', exact: true }).click();
    assert.equal(await page.locator('.bc-todo-note:visible').count(), 0);
    const row = page.locator('.bc-todo-task').nth(1);
    await row.locator('.bc-todo-menu-toggle').click();
    await row.getByRole('button', {name:'Redigér bemærkning'}).click();
    await page.locator('[name=note]').fill('Ændret bemærkning');
    await page.getByRole('button', { name: 'Gem', exact: true }).click();
    await page.locator('[data-todo=dialog]').waitFor({state:'hidden'});
    await page.locator('.bc-todo-task').nth(1).locator('.bc-todo-menu-toggle').click();
    await page.locator('.bc-todo-task').nth(1).getByRole('button', {name:'Prioritet',exact:true}).click();
    await page.locator('.bc-todo-task').nth(1).locator('.bc-todo-action-panel').getByRole('button', {name:'+2',exact:true}).click();
    await page.waitForFunction(() => document.querySelectorAll('.bc-todo-task')[1].querySelector('.bc-todo-prio').textContent === '+2');
    await page.locator('.bc-todo-task').nth(1).locator('.bc-todo-menu-toggle').click();
    if (process.env.BC_TODO_MENU_SCREENSHOT) await page.screenshot({path: process.env.BC_TODO_MENU_SCREENSHOT});
    await page.locator('.bc-todo-task').nth(1).getByRole('button', {name:'Flyt til liste',exact:true}).click();
    await page.locator('.bc-todo-task').nth(1).getByRole('button', {name:'Medarbejder B', exact:true}).click();
    await page.waitForFunction(() => document.querySelector('[data-todo=count]').textContent === '5');
    await page.getByRole('button', {name:'Medarbejder B',exact:true}).click();
    await page.waitForFunction(() => document.querySelector('[data-todo=count]').textContent === '1');
    await page.locator('.bc-todo-task').first().locator('.bc-todo-menu-toggle').click();
    await page.locator('.bc-todo-task').first().getByRole('button', {name:'Overfør til bruger',exact:true}).click();
    page.once('dialog', dialog => dialog.accept());
    await page.locator('.bc-todo-task').first().getByRole('button', {name:'Testmodtager',exact:true}).click();
    await page.waitForFunction(() => document.querySelector('[data-todo=count]').textContent === '0');
    await page.getByText('Opgaven er overført til Testmodtager.').waitFor();

    await page.getByRole('button', {name:'Ny liste +',exact:true}).click();
    await page.locator('[data-todo=new-list] [name=name]').fill('Testliste');
    await page.getByRole('button', {name:'Opret liste',exact:true}).click();
    await page.getByRole('button', {name:'Testliste',exact:true}).waitFor();
    await page.locator('#bc-todo-quick').fill('Testopgave');
    await page.getByRole('button', {name:'Tilføj',exact:true}).click();
    await page.locator('.bc-todo-title-text').filter({hasText:'Testopgave'}).waitFor();
    const quick = page.locator('#bc-todo-quick');
    const fullTitle = page.locator('[data-todo=edit] input[name=title]');
    await quick.fill('Udkast til opgave');
    await page.getByRole('button', {name:'Opret med flere felter',exact:true}).click();
    assert.equal(await fullTitle.inputValue(), 'Udkast til opgave');
    await page.locator('[data-todo=dialog]').getByRole('button', {name:'Annuller',exact:true}).click();
    assert.equal(await quick.inputValue(), 'Udkast til opgave');
    await page.getByRole('button', {name:'Opret med flere felter',exact:true}).click();
    assert.equal(await fullTitle.inputValue(), 'Udkast til opgave');
    await fullTitle.fill('Færdig opgave');
    await page.locator('[data-todo=dialog]').getByRole('button', {name:'Gem',exact:true}).click();
    await page.locator('.bc-todo-title-text').filter({hasText:'Færdig opgave'}).waitFor();
    assert.equal(await quick.inputValue(), '');
    const calls = await page.evaluate(() => window.testCalls);
    assert.ok(calls.filter(c => c.method === 'POST').every(c => c.headers['X-CSRF-Token'] === 'test-token'));
    assert.ok(calls.some(c => c.data?.action === 'note'));
    assert.ok(calls.some(c => c.data?.action === 'priority'));
    assert.ok(calls.some(c => c.data?.action === 'move'));
    assert.ok(calls.some(c => c.data?.action === 'transfer' && c.data.recipient === 8));
    // Verify the narrow layout without horizontal document overflow.
    await page.setViewportSize({width: 390, height: 720});
    await page.getByRole('button', {name:'Medarbejder A',exact:true}).click();
    await page.waitForFunction(() => document.querySelector('[data-todo=count]').textContent === '5');
    assert.ok(await page.evaluate(() => document.documentElement.scrollWidth <= innerWidth));
    if (process.env.BC_TODO_MOBILE_SCREENSHOT) await page.screenshot({path: process.env.BC_TODO_MOBILE_SCREENSHOT});
    assert.deepEqual(errors, []);
    console.log('OK: tabs, create, search, note, priority, move, CSRF header and mobile layout');
  } finally { await browser.close(); }
})().catch(err => { console.error(err); process.exitCode = 1; });
