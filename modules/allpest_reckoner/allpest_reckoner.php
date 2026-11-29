<?php
declare(strict_types=1);
/** Ready reckoner (Table 6 of the methyl bromide methodology v3.0), loaded inline in the StudioX shell (sidebar: All Pest > Ready Reckoner). */
require_once dirname(__DIR__, 2) . '/core/module_bootstrap.php';
require_once dirname(__DIR__, 2) . '/core/allpest/ApDb.php';
require_once dirname(__DIR__, 2) . '/core/allpest/ApAccess.php';
require_once dirname(__DIR__, 2) . '/core/allpest/ApSchema.php';
require_once dirname(__DIR__, 2) . '/core/allpest/ApStandards.php';
require_once dirname(__DIR__, 2) . '/core/allpest/ApReckoner.php';
$db = NuDatabase::getInstance();
ApSchema::ensure($db);
ApDb::set($db);
$uid = (string)($_SESSION['nu_user_id'] ?? '');
if (!ApAccess::can($uid, 'admin.pages') && !ApAccess::can($uid, 'treatment.record')) {
    http_response_code(403);
    exit('<div style="padding:24px">Access denied.</div>');
}
$dose = isset($_GET['dose']) && is_numeric($_GET['dose']) ? (float)$_GET['dose'] : null;
?>
<link rel="stylesheet" href="assets/css/allpest-studio.css?v=<?php echo (int)filemtime(dirname(__DIR__, 2) . '/assets/css/allpest-studio.css'); ?>">
<div class="ap-scope">
  <h1>Ready reckoner</h1>
  <p class="ap-muted">Quick reference for monitoring readings. Pick the initial dose to highlight its column.</p>
  <label class="ap-field"><span>Initial dose (g/m3)</span>
    <select id="rrdose"><option value="">Show all</option><?php foreach (array_merge(ApReckoner::table()['doses'], ApReckoner::table()['extended']) as $d) { echo '<option value="' . $d . '"' . ($dose !== null && abs($dose - $d) < 0.0001 ? ' selected' : '') . '>' . $d . '</option>'; } ?></select></label>
  <div class="ap-card" id="rrbox"><?php echo ApReckoner::html($dose); ?></div>
  <button class="ap-btn alt" id="rrprint" type="button">Print</button>
</div>
<script>
(function () {
  var sel = document.getElementById('rrdose'), box = document.getElementById('rrbox');
  sel.addEventListener('change', function () {
    fetch('api/allpest/reckoner.php?dose=' + encodeURIComponent(sel.value), {credentials: 'same-origin'}).then(function (r) { return r.json(); })
      .then(function (j) { if (j.html) { box.innerHTML = j.html; } });
  });
  document.getElementById('rrprint').addEventListener('click', function () { window.print(); });
})();
</script>
