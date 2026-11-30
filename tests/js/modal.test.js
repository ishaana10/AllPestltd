'use strict';
// Behaviour test for assets/js/allpest/modal.js. Run: node tests/js/modal.test.js [path-to-jsdom]
const fs = require('fs');
const path = require('path');
const jsdomPath = process.argv[2] || 'jsdom';
const { JSDOM } = require(jsdomPath);
const src = fs.readFileSync(path.join(__dirname, '../../assets/js/allpest/modal.js'), 'utf8');

let failures = 0;
function ok(cond, msg) { if (!cond) { failures++; console.log('FAIL: ' + msg); } }
function fresh() {
  const dom = new JSDOM('<!doctype html><body><div id="host"><p id="before">b</p><div id="mover"><input id="in1"></div><p id="after">a</p></div><button id="opener">open</button></body>', { runScripts: 'outside-only', pretendToBeVisual: true });
  dom.window.eval(src);
  return dom.window;
}
const tick = () => new Promise((r) => setTimeout(r, 0));

(async () => {
  let w = fresh(), d = w.document;
  let m = w.ApModal.open({ title: 'Edit <b>B</b>', body: '<label>Name <input id="f1" value="x"></label><textarea id="f2"></textarea>', onSave: () => Promise.resolve() });
  const dlg = d.querySelector('[role=dialog]');
  ok(dlg && dlg.getAttribute('aria-modal') === 'true', 'dialog with aria-modal');
  ok(dlg.querySelector('h2').textContent === 'Edit <b>B</b>' && !dlg.querySelector('h2 b'), 'title is text, never markup');
  ok(d.querySelector('.ap-modal-save'), 'save button present when editable');
  ok(d.activeElement && dlg.contains(d.activeElement), 'focus moves into the dialog');
  ok(d.body.style.overflow === 'hidden', 'page scroll locked');
  d.querySelector('.ap-modal-save').click(); await tick(); await tick();
  ok(!d.querySelector('[role=dialog]'), 'a successful save closes the modal');
  ok(d.body.style.overflow !== 'hidden', 'scroll lock released');

  w = fresh(); d = w.document;
  m = w.ApModal.open({ title: 'Readings', body: '<input id="f1" value="12"><select id="s"><option>a</option></select><textarea></textarea>', readOnly: true, onSave: () => { throw new Error('must not save'); } });
  ok(!d.querySelector('.ap-modal-save'), 'read-only modal has no save button');
  ok([...d.querySelectorAll('.ap-modal-body input, .ap-modal-body select, .ap-modal-body textarea')].every((e) => e.disabled), 'read-only modal disables every field');
  ok(d.querySelector('.ap-modal-cancel').textContent === 'Close', 'read-only modal offers Close');
  m.close();

  w = fresh(); d = w.document;
  m = w.ApModal.open({ title: 'T', body: '<input id="f1">', onSave: () => Promise.reject(new Error('Volume is required')) });
  d.querySelector('.ap-modal-save').click(); await tick(); await tick();
  ok(d.querySelector('[role=dialog]'), 'a failed save keeps the modal open');
  ok(d.querySelector('.ap-modal-err').textContent === 'Volume is required', 'the error is shown in the modal');
  ok(!d.querySelector('.ap-modal-save').disabled, 'save can be retried');
  m.close();

  w = fresh(); d = w.document;
  let closed = 0;
  d.getElementById('opener').focus();
  m = w.ApModal.open({ title: 'T', body: 'hello', onClose: () => { closed++; } });
  d.dispatchEvent(new w.KeyboardEvent('keydown', { key: 'Escape', bubbles: true }));
  ok(!d.querySelector('[role=dialog]') && closed === 1, 'Escape closes and calls onClose once');
  m.close(); ok(closed === 1, 'closing twice is harmless');
  ok(d.activeElement && d.activeElement.id === 'opener', 'focus returns to the opener');

  w = fresh(); d = w.document;
  const node = d.getElementById('mover');
  m = w.ApModal.open({ title: 'Move', body: node });
  ok(d.querySelector('.ap-modal-body #in1'), 'a node body is moved into the modal and keeps working');
  ok(d.getElementById('in1') !== null, 'getElementById still finds fields while open');
  m.close();
  ok(d.getElementById('host').children[1] === node && d.getElementById('host').children[2].id === 'after', 'the node goes back to its original place');

  w = fresh(); d = w.document;
  m = w.ApModal.open({ title: 'Trap', body: '<input id="a"><input id="b">', onSave: () => {} });
  const f = [...d.querySelectorAll('[role=dialog] button, [role=dialog] input')];
  f[f.length - 1].focus();
  d.dispatchEvent(new w.KeyboardEvent('keydown', { key: 'Tab', bubbles: true, cancelable: true }));
  ok(d.querySelector('[role=dialog]').contains(d.activeElement), 'Tab from the last control stays inside the dialog');
  m.close();

  w = fresh(); d = w.document;
  w.ApModal.open({ title: 'one', body: 'a' });
  const m2 = w.ApModal.open({ title: 'two', body: 'b' });
  d.dispatchEvent(new w.KeyboardEvent('keydown', { key: 'Escape', bubbles: true }));
  ok(d.querySelectorAll('[role=dialog]').length === 1, 'Escape closes only the top modal');
  m2.close();

  console.log(failures ? failures + ' failed' : 'OK');
  process.exit(failures ? 1 : 0);
})();
