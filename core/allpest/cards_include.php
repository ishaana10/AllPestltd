<?php
/** Loads the script that turns tables into expandable cards on small screens (see assets/js/allpest/cards.js). */
$ver = (int)@filemtime(dirname(__DIR__, 2) . '/assets/js/allpest/cards.js');
?>
<script>(function () { if (window.ApCards) { window.ApCards.scan(); return; } var s = document.createElement('script'); s.src = 'assets/js/allpest/cards.js?v=<?php echo $ver; ?>'; document.head.appendChild(s); })();</script>
