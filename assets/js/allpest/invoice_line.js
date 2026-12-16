/** The invoice line of a fumigation request: raised (and where it is), or not raised yet with the reason and a Raise invoice button when it can be. Used by the workspace, the record and the request board. */
window.apInvoiceLine = function (box, requestId) {
  var STAGE = {draft: 'Finance will check it next.', verified: 'It is ready to send to ERPX.', posting: 'It is being sent to ERPX.', sending: 'It is being sent to ERPX.', posted: 'It is posted in ERPX.', in_erpx: 'It is in ERPX as a draft. Finance checks, posts and emails it there.'};
  function esc(v) { var d = document.createElement('div'); d.textContent = v == null ? '' : String(v); return d.innerHTML; }
  function draw(j) {
    if (j.invoice_id) { box.innerHTML = '<p><span class="ap-badge bs-completed">&#10003; Invoice raised</span> <span class="ap-muted">' + esc(STAGE[j.status] || '') + '</span></p>'; return; }
    box.innerHTML = '<div class="ap-steps-off" style="background:#fffbeb;color:#92400e">Invoice not raised yet. ' + esc(j.reason || 'Everything is closed, so it is ready to raise.') + '</div>' +
      (j.can_raise ? '<p><button type="button" class="ap-btn" id="inv-raise">Raise invoice</button> <span class="ap-muted" id="inv-msg" role="status"></span></p>' : '');
    var b = box.querySelector('#inv-raise');
    if (!b) { return; }
    b.onclick = function () {
      b.disabled = true; box.querySelector('#inv-msg').textContent = 'Raising…';
      fetch('api/allpest/invoices.php', {method: 'POST', body: new URLSearchParams({action: 'raise_now', request_id: requestId}), credentials: 'same-origin'})
        .then(function (r) { return r.json().then(function (x) { if (!r.ok) { throw new Error(x.error || 'Could not raise the invoice'); } return x; }); })
        .then(draw)
        .catch(function (e) { b.disabled = false; var m = box.querySelector('#inv-msg'); m.textContent = e.message; m.style.color = '#b91c1c'; });
    };
  }
  fetch('api/allpest/invoices.php?readiness=' + encodeURIComponent(requestId), {credentials: 'same-origin'}).then(function (r) { return r.ok ? r.json() : null; }).then(function (j) { if (j) { draw(j); } }).catch(function () {});
};
