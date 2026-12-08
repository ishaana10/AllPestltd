<?php
declare(strict_types=1);
/** Public certificate check opened from the QR code on a fumigation, spraying, misting or fogging certificate. Shows only the live status, never customer details. */
$nonce = base64_encode(random_bytes(16));
header('X-Robots-Tag: noindex, nofollow, noarchive');
header('Referrer-Policy: no-referrer');
header('X-Content-Type-Options: nosniff');
header('Cache-Control: no-store');
header("Content-Security-Policy: default-src 'none'; style-src 'nonce-$nonce'; script-src 'nonce-$nonce'; connect-src 'self'; base-uri 'none'");
?><!doctype html>
<html lang="en"><head><meta charset="utf-8"><meta name="viewport" content="width=device-width, initial-scale=1">
<title>Verify certificate - All Pest</title>
<style nonce="<?= $nonce ?>">
body{font:16px/1.45 system-ui,sans-serif;margin:0;background:#f4f6f4;color:#1c2a22}
main{max-width:560px;margin:0 auto;padding:16px}
.card{background:#fff;border:1px solid #cdd8d0;border-radius:10px;padding:18px;margin-top:12px}
.badge{display:inline-block;padding:8px 16px;border-radius:999px;font-weight:700;font-size:1.1rem}
.valid{background:#e3f5e8;color:#14532d}.awaiting{background:#fff4d6;color:#7a5200}.bad{background:#fde8e8;color:#7a1b1b}
dl{margin:14px 0 0}dt{font-size:.8rem;color:#5b6b61;margin-top:8px}dd{margin:0;font-weight:600}
small{color:#5b6b61}
</style></head>
<body><main>
<h1>Certificate check</h1>
<div class="card" id="out">Checking...</div>
<p><small>This page confirms a certificate was issued by All Pest and shows whether it is still in force. If the status is not "Valid", do not accept the certificate.</small></p>
</main>
<script nonce="<?= $nonce ?>">
(function(){
 var out=document.getElementById('out'), q=location.search;
 var L={valid:['Valid','valid'],awaiting_officer:['Awaiting officer stamp','awaiting'],superseded:['Superseded - not the current version','bad'],revoked:['Withdrawn','bad'],not_found:['Not found','bad'],error:['Could not check, try again','bad']};
 function row(dl,k,v){ if(!v) return; var a=document.createElement('dt'); a.textContent=k; var b=document.createElement('dd'); b.textContent=v; dl.appendChild(a); dl.appendChild(b); }
 fetch('api/allpest/verify_public.php'+q,{headers:{Accept:'application/json'}}).then(function(r){return r.json();}).catch(function(){return {status:'error'};}).then(function(d){
  var m=L[d.status]||L.error; out.textContent='';
  var s=document.createElement('span'); s.className='badge '+m[1]; s.textContent=m[0]; out.appendChild(s);
  var dl=document.createElement('dl');
  Object.keys(d).forEach(function(k){ if(['status','found'].indexOf(k)<0 && typeof d[k]!=='object') row(dl,k.replace(/_/g,' '),String(d[k])); });
  out.appendChild(dl);
 });
})();
</script></body></html>
