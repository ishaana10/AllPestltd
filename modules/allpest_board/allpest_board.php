<?php
declare(strict_types=1);
/**
 * Request status board, loaded inline in the StudioX shell (sidebar: All Pest > Request Board). One column per status.
 * Fumigation requests only: spraying, misting and fogging requests are reviewed under Pest control jobs.
 * Clicking a card opens a panel with the request's containers and the next step: Confirm (new), then Create treatment
 * (confirmed or scheduled), which goes through the engine so the steps and the audit trail stay in order.
 */
require_once dirname(__DIR__, 2) . '/core/module_bootstrap.php';
require_once dirname(__DIR__, 2) . '/core/allpest/ApDb.php';
require_once dirname(__DIR__, 2) . '/core/allpest/ApAccess.php';
require_once dirname(__DIR__, 2) . '/core/allpest/ApSchema.php';

$db = NuDatabase::getInstance();
ApSchema::ensure($db);
ApDb::set($db);
if (!ApAccess::can((string)($_SESSION['nu_user_id'] ?? ''), 'admin.requests')) {
    http_response_code(403);
    exit('<div style="padding:24px">Access denied.</div>');
}
$cols = ['new' => 'New', 'confirmed' => 'Confirmed', 'scheduled' => 'Scheduled', 'in_progress' => 'In progress', 'completed' => 'Completed', 'cancelled' => 'Cancelled'];
$rows = $db->fetchAll('SELECT id, reference, customer_name, status, requested_date, site_town, created_at, photos_pdf_file_id, (SELECT COUNT(*) FROM ap_consignments c WHERE c.request_id = ap_requests.id) AS n_cont FROM ap_requests WHERE job_type = \'fumigation\' ORDER BY created_at DESC LIMIT 500');
$by = array_fill_keys(array_keys($cols), []);
foreach ($rows as $r) { $by[isset($by[$r['status']]) ? $r['status'] : 'new'][] = $r; }
$e = fn ($v) => htmlspecialchars((string)$v, ENT_QUOTES, 'UTF-8');
?>
<link rel="stylesheet" href="assets/css/allpest-studio.css?v=<?php echo (int)filemtime(dirname(__DIR__, 2) . '/assets/css/allpest-studio.css'); ?>">
<style>
.ap-scope .bd-head{display:flex;flex-wrap:wrap;align-items:flex-end;gap:12px;margin:0 0 14px}
.ap-scope .bd-head h1{margin:0}.ap-scope .bd-head .sub{color:#64748b;font-size:14px;margin:2px 0 0}.ap-scope .bd-head .grow{flex:1;min-width:200px}
.ap-scope .bd-search{min-width:240px;padding:9px 12px;border:1px solid #cbd5e1;border-radius:8px;font:inherit;background:#fff}
.ap-scope .bd-stats{display:grid;grid-template-columns:repeat(auto-fit,minmax(150px,1fr));gap:10px;margin:0 0 16px}
.ap-scope .bd-stat{background:#fff;border:1px solid #e2e8f0;border-radius:10px;padding:10px 14px}.ap-scope .bd-stat b{display:block;font-size:1.6rem;line-height:1.1}.ap-scope .bd-stat span{color:#64748b;font-size:13px}
.ap-scope .bd-stat.warn b{color:#b45309}
.ap-scope .bd-board{display:grid;grid-template-columns:repeat(6,minmax(210px,1fr));gap:12px;align-items:start;overflow-x:auto;padding-bottom:8px}
.ap-scope .bd-col{background:#f1f5f9;border-radius:12px;padding:10px;min-width:210px;border-top:4px solid var(--c,#94a3b8)}
.ap-scope .bd-col h2{display:flex;align-items:center;justify-content:space-between;font-size:14px;margin:0 0 10px;text-transform:uppercase;letter-spacing:.04em;color:#334155}
.ap-scope .bd-pill{background:#fff;border-radius:999px;padding:1px 9px;font-size:12px;font-weight:600;color:#334155;border:1px solid #e2e8f0}
.ap-scope .bd-card{display:block;background:#fff;border:1px solid #e2e8f0;border-radius:10px;padding:10px 12px;margin:0 0 8px;text-decoration:none;color:inherit;box-shadow:0 1px 2px rgba(15,23,42,.05);transition:box-shadow .15s,transform .15s}
.ap-scope .bd-card:hover,.ap-scope .bd-card:focus{box-shadow:0 4px 12px rgba(15,23,42,.12);transform:translateY(-1px);outline:none}
.ap-scope .bd-card .ref{font-weight:700;font-size:14px;color:#0f172a}.ap-scope .bd-card .cust{margin:2px 0 6px;color:#334155;font-size:14px}
.ap-scope .bd-meta{display:flex;flex-wrap:wrap;gap:6px}.ap-scope .bd-chip{font-size:12px;background:#f1f5f9;color:#475569;border-radius:6px;padding:2px 7px}
.ap-scope .bd-empty{color:#94a3b8;font-size:13px;text-align:center;padding:14px 0}
.ap-scope .ap-badge.st-closed{background:#dcfce7;color:#166534}.ap-scope .ap-badge.st-failed{background:#fee2e2;color:#991b1b}.ap-scope .ap-badge.st-planned{background:#e2e8f0}.ap-scope .ap-badge.st-exposure,.ap-scope .ap-badge.st-dosed{background:#fff1c9}.ap-scope .ap-badge.bs-new{background:#dbeafe;color:#1e40af}.ap-scope .ap-badge.bs-confirmed{background:#e0e7ff;color:#3730a3}.ap-scope .ap-badge.bs-scheduled{background:#fef3c7;color:#92400e}
.ap-scope .ap-badge.bs-in_progress{background:#ffedd5;color:#9a3412}.ap-scope .ap-badge.bs-completed{background:#dcfce7;color:#166534}.ap-scope .ap-badge.bs-cancelled{background:#e5e7eb;color:#4b5563}
.ap-scope dialog#reqpanel{width:min(820px,96vw);max-height:92vh;overflow:auto;border:0;border-radius:14px;padding:0;box-shadow:0 20px 50px rgba(15,23,42,.35)}
.ap-scope dialog#reqpanel::backdrop{background:rgba(15,23,42,.5)}
.ap-scope .rq-h{display:flex;align-items:center;justify-content:space-between;gap:10px;padding:16px 20px;border-bottom:1px solid #e2e8f0;background:#f8fafc;position:sticky;top:0}
.ap-scope .rq-h h2{margin:0;font-size:1.15rem}.ap-scope .rq-x{border:0;background:transparent;font-size:24px;line-height:1;cursor:pointer;color:#64748b}
.ap-scope .rq-b{padding:16px 20px}.ap-scope .rq-f{padding:12px 20px;border-top:1px solid #e2e8f0;background:#f8fafc;display:flex;gap:10px;flex-wrap:wrap;align-items:center}
.ap-scope .rq-grid{display:grid;grid-template-columns:repeat(auto-fit,minmax(220px,1fr));gap:10px 18px;margin:0 0 14px}
.ap-scope .rq-grid dt{font-size:12px;color:#64748b;margin:0}.ap-scope .rq-grid dd{margin:0;font-weight:500;word-break:break-word}
.ap-scope .rq-sec{font-size:13px;text-transform:uppercase;letter-spacing:.05em;color:#64748b;margin:16px 0 6px}
.ap-scope table.rq-t{width:100%;border-collapse:collapse}.ap-scope table.rq-t th{text-align:left;font-size:12px;color:#64748b;padding:4px 8px;border-bottom:1px solid #e2e8f0}.ap-scope table.rq-t td{padding:6px 8px;border-bottom:1px solid #f1f5f9}
@media(max-width:720px){.ap-scope .bd-board{grid-template-columns:1fr;overflow:visible}.ap-scope .bd-col{min-width:0}.ap-scope .bd-search{width:100%;font-size:16px}.ap-scope dialog#reqpanel{width:100vw;max-width:100vw;max-height:100vh;border-radius:0}.ap-scope .rq-f .ap-btn{flex:1;text-align:center}}
</style>
<?php
$colour = ['new' => '#3b82f6', 'confirmed' => '#6366f1', 'scheduled' => '#f59e0b', 'in_progress' => '#f97316', 'completed' => '#22c55e', 'cancelled' => '#9ca3af'];
$open = count($rows) - count($by['completed']) - count($by['cancelled']);
?>
<div class="ap-scope">
  <div class="bd-head"><div class="grow"><h1>Request board</h1><p class="sub">Fumigation requests from first contact to completion. Select a card to review it and take the next step.</p></div>
    <input id="bd-q" class="bd-search" type="search" placeholder="Search reference, client, town" aria-label="Search requests"></div>
  <div class="bd-stats">
    <div class="bd-stat<?php echo count($by['new']) ? ' warn' : ''; ?>"><b><?php echo count($by['new']); ?></b><span>New, awaiting review</span></div>
    <div class="bd-stat"><b><?php echo count($by['confirmed']) + count($by['scheduled']); ?></b><span>Confirmed or scheduled</span></div>
    <div class="bd-stat"><b><?php echo count($by['in_progress']); ?></b><span>In progress</span></div>
    <div class="bd-stat"><b><?php echo $open; ?></b><span>Open requests</span></div>
    <div class="bd-stat"><b><?php echo count($by['completed']); ?></b><span>Completed</span></div>
  </div>
  <div class="bd-board">
  <?php foreach ($cols as $code => $label): ?>
    <div class="bd-col" style="--c:<?php echo $colour[$code]; ?>" data-col="<?php echo $e($code); ?>"><h2><?php echo $e($label); ?> <span class="bd-pill"><?php echo count($by[$code]); ?></span></h2>
      <?php foreach ($by[$code] as $r): ?>
        <a href="#" class="bd-card ap-open" data-id="<?php echo $e($r['id']); ?>" data-s="<?php echo $e(strtolower($r['reference'] . ' ' . $r['customer_name'] . ' ' . $r['site_town'])); ?>">
          <div class="ref"><?php echo $e($r['reference']); ?></div><div class="cust"><?php echo $e($r['customer_name']); ?></div>
          <div class="bd-meta"><?php if ((int)$r['n_cont']): ?><span class="bd-chip"><?php echo (int)$r['n_cont']; ?> container<?php echo (int)$r['n_cont'] === 1 ? '' : 's'; ?></span><?php endif; ?>
            <?php if ($r['requested_date']): ?><span class="bd-chip"><?php echo $e($r['requested_date']); ?></span><?php endif; ?>
            <?php if ($r['site_town']): ?><span class="bd-chip"><?php echo $e($r['site_town']); ?></span><?php endif; ?>
            <?php if ($r['photos_pdf_file_id']): ?><span class="bd-chip">Photos attached</span><?php endif; ?></div>
        </a>
      <?php endforeach; ?>
      <?php if (!$by[$code]): ?><div class="bd-empty">Nothing here</div><?php endif; ?>
    </div>
  <?php endforeach; ?>
  </div>
  <dialog id="reqpanel"></dialog>
</div>
<script>
(function () {
  var panel = document.getElementById('reqpanel');
  var API = 'api/allpest/requests.php', OPT = 'api/allpest/rof.php?options=1';
  function esc(v) { var d = document.createElement('div'); d.textContent = v == null ? '' : String(v); return d.innerHTML; }
  function get(url) { return fetch(url, {credentials: 'same-origin'}).then(function (r) { return r.json().then(function (j) { if (!r.ok) { throw new Error(j.error || 'Failed'); } return j; }); }); }
  function post(data) { return fetch(API, {method: 'POST', body: new URLSearchParams(data), credentials: 'same-origin'}).then(function (r) { return r.json().then(function (j) { if (!r.ok) { throw new Error(j.error || 'Not saved'); } return j; }); }); }
  function msg(t, bad) { var m = panel.querySelector('.msg'); if (m) { m.textContent = t; m.style.color = bad ? '#b91c1c' : '#166534'; } }
  // Fiji has no daylight saving at present: local time is UTC+12.
  function fijiToUtc(v) { var d = new Date(v + ':00Z'); if (isNaN(d)) { return ''; } d = new Date(d.getTime() - 12 * 3600 * 1000); return d.toISOString().slice(0, 19).replace('T', ' '); }
  function open(id) {
    if (!panel.open) { panel.showModal(); } panel.innerHTML = '<div class="rq-b">Loading…</div>';
    Promise.all([get(API + '?id=' + encodeURIComponent(id)), get(OPT)]).then(function (res) { render(res[0], res[1]); }).catch(function (e) { panel.innerHTML = '<div class="rq-b">' + esc(e.message) + '</div><div class="rq-f"><button class="ap-btn alt" type="button" onclick="this.closest(\'dialog\').close()">Close</button></div>'; });
  }
  function render(r, o) {
    var h = '<div class="rq-h"><h2>' + esc(r.reference) + ' · ' + esc(r.customer_name) + '</h2><span><span class="ap-badge bs-' + esc(r.status) + '">' + esc(String(r.status).replace('_', ' ')) + '</span> <button type="button" class="rq-x" id="ap-x" aria-label="Close">&times;</button></span></div><div class="rq-b">';
    function dd(l, v) { return v ? '<div><dt>' + l + '</dt><dd>' + esc(v) + '</dd></div>' : ''; }
    h += '<dl class="rq-grid">' + dd('Client', r.customer_name) + dd('Email', r.customer_email && !/@invalid\.example$/.test(r.customer_email) ? r.customer_email : '') + dd('Phone', r.customer_phone) + dd('TIN', r.customer_tin) + dd('Billing address', r.customer_address) +
      dd('Site address', r.site_address) + dd('Town', r.site_town) + dd('Preferred date', r.requested_date) + dd('Received', r.created_at ? String(r.created_at).slice(0, 16) + ' UTC' : '') + '</dl>';
    h += '<div class="rq-sec">Containers</div>';
    h += r.consignments.length ? '<table class="rq-t"><tr><th>Container</th><th>Commodity</th><th>Movement</th><th>Record</th></tr>' + r.consignments.map(function (c) { return '<tr><td><strong>' + esc(c.container_no) + '</strong></td><td>' + esc(c.commodity || '') + '</td><td>' + esc(c.movement || '') + '</td><td>' + (c.treatment_id ? '<span class="ap-badge bs-completed">In a treatment</span>' : '<span class="ap-badge">Not yet</span>') + '</td></tr>'; }).join('') + '</table>' : '<p class="ap-muted">None yet (they are imported when you confirm).</p>';
    if (r.photos_pdf_file_id) {
      var extra = []; try { extra = JSON.parse(r.extra_pdf_ids || '[]') || []; } catch (e) { extra = []; }
      h += '<div class="rq-sec">Customer documents</div><p><a class="ap-btn alt" target="_blank" href="api/allpest/file.php?id=' + esc(r.photos_pdf_file_id) + '">Customer photos / PDF</a>' +
        extra.map(function (id, i) { return ' <a class="ap-btn alt" target="_blank" href="api/allpest/file.php?id=' + esc(id) + '">Customer PDF ' + (i + 2) + '</a>'; }).join('') + '</p>';
    }
    if (r.treatments.length) { h += '<div class="rq-sec">Records of fumigation</div><p class="ap-muted" style="margin:0 0 6px">One per container when un-sheeted.</p><table class="rq-t">' + r.treatments.map(function (t) { return '<tr><td><a href="#" class="ap-rof" data-id="' + esc(t.id) + '">' + esc((t.containers || []).join(', ') || t.rof_type) + '</a></td><td><span class="ap-badge st-' + esc(t.status) + '">' + esc(t.status) + '</span></td></tr>'; }).join('') + '</table>'; }
    if (r.status === 'new') {
      h += '<div class="rq-sec">Next step</div><p class="ap-muted">Check the details above, then confirm the request. The containers are imported when you confirm.</p><p><button class="ap-btn" id="ap-confirm" type="button">Confirm request</button></p>';
    } else if (r.status === 'confirmed' || r.status === 'scheduled') {
      var free = r.consignments.filter(function (c) { return !c.treatment_id; });
      if (!free.length) { h += '<p class="ap-muted">Every container is already in a treatment.</p>'; }
      else {
        h += '<div class="rq-sec">Create a treatment (one record of fumigation)</div><div id="tform">';
        h += '<label class="ap-field"><span>Containers</span>' + free.map(function (c) { return '<label style="display:block"><input type="checkbox" class="cid" value="' + esc(c.id) + '" checked> ' + esc(c.container_no) + ' · ' + esc(c.commodity) + '</label>'; }).join('') + '</label>';
        h += '<label class="ap-field"><span>Enclosure</span><select id="t_enc"><option value="container">Un-sheeted container(s) (one ROF per container)</option><option value="container_stack">Stack of containers under sheet</option><option value="sheeted">Sheeted enclosure</option><option value="chamber">Fumigation chamber</option></select></label>';
        h += '<label class="ap-field"><span>Record type</span><select id="t_rof"><option value="general">Non-perishable</option><option value="perishable">Perishable</option></select></label>';
        h += '<label class="ap-field"><span>Fumigation type</span><select id="t_fum"><option value="ambient">Ambient</option><option value="controlled">Controlled</option></select></label>';
        h += '<label class="ap-field"><span>Scheduled start (Fiji time)</span><input id="t_start" type="datetime-local"></label>';
        h += '<label class="ap-field"><span>Technician</span><select id="t_tech">' + o.technicians.map(function (x) { return '<option value="' + esc(x.id) + '">' + esc(x.full_name) + '</option>'; }).join('') + '</select></label>';
        h += '<label class="ap-field"><span>Supervising officer</span><select id="t_off">' + o.officers.map(function (x) { return '<option value="' + esc(x.id) + '">' + esc(x.full_name) + '</option>'; }).join('') + '</select></label>';
        h += '<label class="ap-field"><span>Treatment schedule</span><select id="t_sch"></select></label>';
        h += '<p><button class="ap-btn" id="ap-sched" type="button">Create treatment</button></p></div>';
      }
    }
    h += '<p class="msg"></p></div><div class="rq-f"><a href="#" class="ap-btn alt" id="ap-form" style="text-decoration:none">Open the request form</a><button type="button" class="ap-btn alt" id="ap-close">Close</button></div>';
    panel.innerHTML = h;
    var sch = document.getElementById('t_sch'), rof = document.getElementById('t_rof');
    function fillSchedules() { if (!sch) { return; } sch.innerHTML = o.schedules.filter(function (s) { return s.treatment_type === rof.value; }).map(function (s) { return '<option value="' + esc(s.id) + '">' + esc(s.name) + '</option>'; }).join(''); }
    if (rof) { rof.addEventListener('change', fillSchedules); fillSchedules(); }
    var c = document.getElementById('ap-confirm');
    if (c) { c.onclick = function () { post({action: 'confirm', request_id: r.id}).then(function () { NuApp.loadModule('allpest_board'); }).catch(function (e) { msg(e.message, true); }); }; }
    var b = document.getElementById('ap-sched');
    if (b) {
      b.onclick = function () {
        var ids = Array.prototype.map.call(panel.querySelectorAll('.cid:checked'), function (x) { return x.value; });
        var data = {action: 'schedule', request_id: r.id, rof_type: rof.value, enclosure_type: document.getElementById('t_enc').value, fumigation_type: document.getElementById('t_fum').value, scheduled_start: fijiToUtc(document.getElementById('t_start').value), technician_id: document.getElementById('t_tech').value, officer_id: document.getElementById('t_off').value, schedule_id: sch.value};
        var p = new URLSearchParams(data); ids.forEach(function (i) { p.append('container_ids[]', i); });
        fetch(API, {method: 'POST', body: p, credentials: 'same-origin'}).then(function (x) { return x.json().then(function (j) { if (!x.ok) { throw new Error(j.error || 'Not saved'); } return j; }); })
          .then(function (j) { window.AP_ROF_NEXT = j.treatment_id; NuApp.loadModule('allpest_rof'); }).catch(function (e) { msg(e.message, true); });
      };
    }
    panel.querySelectorAll('.ap-rof').forEach(function (a) { a.addEventListener('click', function (ev) { ev.preventDefault(); window.AP_ROF_NEXT = a.dataset.id; NuApp.loadModule('allpest_rof'); }); });
    document.getElementById('ap-form').onclick = function (ev) { ev.preventDefault(); NuApp.editRecord('ap_requests', r.id, 'Fumigation Requests', 'inline'); };
    document.getElementById('ap-close').onclick = function (ev) { ev.preventDefault(); panel.close(); };
    document.getElementById('ap-x').onclick = function () { panel.close(); };
  }
  document.querySelectorAll('.ap-open').forEach(function (a) { a.addEventListener('click', function (ev) { ev.preventDefault(); open(a.dataset.id); }); });
  document.getElementById('bd-q').addEventListener('input', function () {
    var q = this.value.trim().toLowerCase();
    document.querySelectorAll('.bd-card').forEach(function (c) { c.style.display = !q || c.getAttribute('data-s').indexOf(q) >= 0 ? '' : 'none'; });
  });
})();
</script>
