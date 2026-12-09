<?php
declare(strict_types=1);
/** The public request forms, with their links to copy or open (sidebar: All Pest > Public forms). */
require_once dirname(__DIR__, 2) . '/core/module_bootstrap.php';
require_once dirname(__DIR__, 2) . '/core/allpest/ApDb.php';
require_once dirname(__DIR__, 2) . '/core/allpest/ApAccess.php';
require_once dirname(__DIR__, 2) . '/core/allpest/ApSchema.php';
require_once dirname(__DIR__, 2) . '/core/allpest/ApSettings.php';
$db = NuDatabase::getInstance();
ApSchema::ensure($db);
ApDb::set($db);
$uid = (string)($_SESSION['nu_user_id'] ?? '');
if (!ApAccess::can($uid, 'admin.pages') && !ApAccess::can($uid, 'treatment.record')) {
    http_response_code(403);
    exit('<div style="padding:24px">Access denied.</div>');
}
$base = rtrim((string)ApSettings::get('public_base_url', ''), '/');
$forms = [
    ['Fumigation request', 'public_allpest_request.php', 'For customers asking for a fumigation (methyl bromide) treatment. It lands on the Request Board.'],
    ['Other treatments request', 'public_allpest_service.php', 'For customers asking for spraying, misting or fogging. It lands on Pest control jobs for you to review.'],
];
?>
<link rel="stylesheet" href="assets/css/allpest-studio.css?v=<?php echo (int)filemtime(dirname(__DIR__, 2) . '/assets/css/allpest-studio.css'); ?>">
<style>.ap-scope .pf-row{display:flex;flex-wrap:wrap;gap:12px;align-items:center;justify-content:space-between;padding:14px 0;border-bottom:1px solid #e3e8e4}.ap-scope .pf-row:last-child{border:0}.ap-scope .pf-url{font:13px/1.4 ui-monospace,monospace;word-break:break-all;color:#334}</style>
<div class="ap-scope">
  <h1>Public forms</h1>
  <p class="ap-muted">Share these links with customers. They need no sign-in. Add the one you want to your website or ERPX company profile.</p>
  <p id="pf-msg" class="ap-muted" role="status"></p>
  <div class="ap-card" id="pf-list">
    <?php foreach ($forms as [$name, $file, $about]) { ?>
    <div class="pf-row" data-file="<?php echo htmlspecialchars($file, ENT_QUOTES); ?>">
      <div style="flex:1;min-width:240px"><strong><?php echo htmlspecialchars($name); ?></strong><br><span class="ap-muted"><?php echo htmlspecialchars($about); ?></span><div class="pf-url"></div></div>
      <div><button type="button" class="ap-btn" data-copy>Copy link</button> <a class="ap-btn alt" target="_blank" rel="noopener" style="text-decoration:none" data-open>Open form</a></div>
    </div>
    <?php } ?>
  </div>
</div>
<script>
(function () {
  var base = <?php echo json_encode($base); ?> || (location.origin + location.pathname.replace(/[^\/]*$/, '').replace(/\/$/, ''));
  document.querySelectorAll('#pf-list .pf-row').forEach(function (row) {
    var url = base + '/' + row.getAttribute('data-file');
    row.querySelector('.pf-url').textContent = url; row.querySelector('[data-open]').href = url;
    row.querySelector('[data-copy]').addEventListener('click', function () {
      var done = function () { document.getElementById('pf-msg').textContent = 'Link copied.'; };
      if (navigator.clipboard) { navigator.clipboard.writeText(url).then(done, function () { window.prompt('Copy this link', url); }); } else { window.prompt('Copy this link', url); }
    });
  });
})();
</script>
