/* Small screens: every table in an All Pest screen becomes a list of cards. The first cell is the card's title and
 * toggles the rest open; Status and Total stay visible. Tables inside dialogs or marked .ap-nocards are left alone. */
(function () {
  'use strict';
  if (window.ApCards) { return; }
  var KEEP = /^(status|total)$/i;
  function labelled(table) {
    var head = table.querySelector('tr th') ? Array.prototype.map.call(table.querySelector('tr').children, function (th) { return (th.textContent || '').trim(); }) : [];
    Array.prototype.forEach.call(table.querySelectorAll('tr'), function (tr) {
      var cells = Array.prototype.filter.call(tr.children, function (c) { return c.tagName === 'TD'; });
      if (!cells.length) { return; }
      tr.classList.add('ap-cardrow');
      cells.forEach(function (td, i) {
        var l = head[i] || '';
        td.setAttribute('data-label', l);
        if (i === 0) { td.classList.add('ap-cardhead'); td.setAttribute('role', 'button'); td.setAttribute('tabindex', '0'); td.setAttribute('aria-expanded', tr.classList.contains('open') ? 'true' : 'false'); }
        else if (KEEP.test(l)) { td.classList.add('ap-cardkeep'); }
        else if (!l) { td.classList.add('ap-cardact'); }
      });
    });
    table.setAttribute('data-cards', '1');
  }
  function scan() {
    Array.prototype.forEach.call(document.querySelectorAll('.ap-scope table.ap-table'), function (t) {
      if (t.getAttribute('data-cards') === '1' || t.closest('dialog') || t.classList.contains('ap-nocards')) { return; }
      labelled(t);
    });
  }
  function toggle(head) {
    var tr = head.closest('tr'); if (!tr) { return; }
    var on = !tr.classList.contains('open');
    tr.classList.toggle('open', on); head.setAttribute('aria-expanded', on ? 'true' : 'false');
  }
  document.addEventListener('click', function (ev) {
    var head = ev.target.closest && ev.target.closest('td.ap-cardhead');
    if (!head || (ev.target.closest('a,button,input,select,textarea,label') && ev.target.closest('a,button,input,select,textarea,label') !== head)) { return; }
    toggle(head);
  });
  document.addEventListener('keydown', function (ev) {
    if ((ev.key === 'Enter' || ev.key === ' ') && ev.target.classList && ev.target.classList.contains('ap-cardhead')) { ev.preventDefault(); toggle(ev.target); }
  });
  var queued = false;
  new MutationObserver(function () { if (queued) { return; } queued = true; requestAnimationFrame(function () { queued = false; scan(); }); }).observe(document.body, {childList: true, subtree: true});
  window.ApCards = {scan: scan};
  scan();
})();
