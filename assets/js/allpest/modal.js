/* A small accessible modal for the All Pest screens.
 * ApModal.open({title, body, readOnly, saveLabel, onSave, onClose}) -> {close, el, setError}
 *   body     HTML string, or an existing DOM node. A node is moved into the modal and put back where it was on close.
 *   readOnly the fields in an HTML body are disabled and there is no Save button (saved readings are shown this way).
 *   onSave   called on Save; return a promise. Resolve = the modal closes, reject = the message is shown and the modal stays open.
 * Escape closes the top modal; Tab stays inside it; focus goes back to what opened it. */
(function (root) {
  'use strict';
  var stack = [];

  function focusables(el) {
    return [].filter.call(el.querySelectorAll('a[href],button,input,select,textarea,[tabindex]'), function (n) { return !n.disabled && n.getAttribute('tabindex') !== '-1' && n.type !== 'hidden'; });
  }

  function onKey(e) {
    var top = stack[stack.length - 1];
    if (!top) { return; }
    if (e.key === 'Escape') { e.preventDefault(); top.close(); return; }
    if (e.key !== 'Tab') { return; }
    var f = focusables(top.dialog);
    if (!f.length) { e.preventDefault(); return; }
    var doc = top.dialog.ownerDocument, first = f[0], last = f[f.length - 1], active = doc.activeElement;
    if (!top.dialog.contains(active)) { e.preventDefault(); first.focus(); }
    else if (e.shiftKey && active === first) { e.preventDefault(); last.focus(); }
    else if (!e.shiftKey && active === last) { e.preventDefault(); first.focus(); }
  }

  function open(opts) {
    opts = opts || {};
    var doc = root.document, opener = doc.activeElement, scrollWas = doc.body.style.overflow;
    var wrap = doc.createElement('div'); wrap.className = 'ap-scope';
    var back = doc.createElement('div'); back.className = 'ap-modal-back';
    var dlg = doc.createElement('div'); dlg.className = 'ap-modal'; dlg.setAttribute('role', 'dialog'); dlg.setAttribute('aria-modal', 'true');
    var id = 'apm' + Math.random().toString(36).slice(2, 8); dlg.setAttribute('aria-labelledby', id);
    var head = doc.createElement('div'); head.className = 'ap-modal-head';
    var h = doc.createElement('h2'); h.id = id; h.textContent = opts.title || '';
    var x = doc.createElement('button'); x.type = 'button'; x.className = 'ap-modal-x'; x.setAttribute('aria-label', 'Close'); x.textContent = '×';
    head.appendChild(h); head.appendChild(x);
    var body = doc.createElement('div'); body.className = 'ap-modal-body';
    var foot = doc.createElement('div'); foot.className = 'ap-modal-foot';
    var err = doc.createElement('p'); err.className = 'ap-modal-err'; err.setAttribute('role', 'alert');
    var cancel = doc.createElement('button'); cancel.type = 'button'; cancel.className = 'ap-btn alt ap-modal-cancel'; cancel.textContent = opts.readOnly ? 'Close' : 'Cancel';
    foot.appendChild(err); foot.appendChild(cancel);
    var save = null;
    if (!opts.readOnly && typeof opts.onSave === 'function') {
      save = doc.createElement('button'); save.type = 'button'; save.className = 'ap-btn ap-modal-save'; save.textContent = opts.saveLabel || 'Save';
      foot.appendChild(save);
    }
    dlg.appendChild(head); dlg.appendChild(body); dlg.appendChild(foot); back.appendChild(dlg); wrap.appendChild(back);

    var node = null, parent = null, next = null;
    if (opts.body && typeof opts.body === 'object' && opts.body.nodeType === 1) {
      node = opts.body; parent = node.parentNode; next = node.nextSibling; body.appendChild(node);
    } else {
      body.innerHTML = opts.body == null ? '' : String(opts.body);
      if (opts.readOnly) { [].forEach.call(body.querySelectorAll('input,select,textarea,button'), function (n) { n.disabled = true; }); body.className += ' ap-modal-ro'; }
    }

    var closed = false;
    var api = {
      el: dlg, dialog: dlg,
      setError: function (m) { err.textContent = m || ''; },
      close: function () {
        if (closed) { return; }
        closed = true;
        var i = stack.indexOf(api); if (i >= 0) { stack.splice(i, 1); }
        if (node && parent) { parent.insertBefore(node, next && next.parentNode === parent ? next : null); }
        if (wrap.parentNode) { wrap.parentNode.removeChild(wrap); }
        if (!stack.length) { doc.body.style.overflow = scrollWas === 'hidden' ? '' : scrollWas; doc.removeEventListener('keydown', onKey, true); }
        if (opener && opener.focus && doc.contains(opener)) { opener.focus(); }
        if (typeof opts.onClose === 'function') { opts.onClose(); }
      }
    };
    x.addEventListener('click', api.close); cancel.addEventListener('click', api.close);
    if (save) {
      save.addEventListener('click', function () {
        api.setError(''); save.disabled = true;
        var r; try { r = opts.onSave(api); } catch (e) { r = Promise.reject(e); }
        Promise.resolve(r).then(function () { api.close(); }, function (e) { save.disabled = false; api.setError(e && e.message ? e.message : 'Not saved.'); });
      });
    }
    doc.body.appendChild(wrap);
    if (!stack.length) { doc.body.style.overflow = 'hidden'; doc.addEventListener('keydown', onKey, true); }
    stack.push(api);
    var f = focusables(body); (f[0] || save || cancel).focus();
    return api;
  }

  root.ApModal = { open: open };
})(typeof window !== 'undefined' ? window : this);
