<?php
declare(strict_types=1);
/** Private page for the supervising officer (link sent by the fumigator). Download each certificate, stamp it in Acrobat, upload it back, then sign the record. */
$nonce = base64_encode(random_bytes(16));
header('X-Robots-Tag: noindex, nofollow, noarchive');
header('Referrer-Policy: no-referrer');
header('X-Content-Type-Options: nosniff');
header('Cache-Control: no-store');
header("Content-Security-Policy: default-src 'none'; style-src 'nonce-$nonce'; script-src 'nonce-$nonce' 'self'; connect-src 'self'; form-action 'self'; base-uri 'none'; img-src data:");
?><!doctype html>
<html lang="en"><head><meta charset="utf-8"><meta name="viewport" content="width=device-width, initial-scale=1">
<title>Officer signing - All Pest</title>
<style nonce="<?= $nonce ?>">
body{font:16px/1.45 system-ui,sans-serif;margin:0;background:#f4f6f4;color:#1c2a22}
main{max-width:720px;margin:0 auto;padding:16px}
.card{background:#fff;border:1px solid #cdd8d0;border-radius:10px;padding:14px;margin:12px 0}
label{display:block;margin:8px 0 2px;font-size:.9rem}
input{width:100%;box-sizing:border-box;padding:12px;border:1px solid #9fb0a5;border-radius:6px;font:inherit}
button,a.btn{display:inline-block;padding:12px 18px;border:0;border-radius:6px;background:#1f6f43;color:#fff;font:inherit;cursor:pointer;text-decoration:none;min-height:44px;box-sizing:border-box}
button.secondary{background:#eef2ee;color:#1c2a22;border:1px solid #9fb0a5}
canvas{width:100%;height:160px;border:1px dashed #6b7d72;border-radius:6px;background:#fff;display:block}
.c{display:flex;flex-wrap:wrap;gap:8px;align-items:center;justify-content:space-between;border-top:1px solid #e3e9e4;padding:10px 0}
.ok{color:#14532d;font-weight:600}
#msg{margin:10px 0;padding:10px;border-radius:6px;display:none}#msg.err{display:block;background:#fde8e8;color:#7a1b1b}#msg.good{display:block;background:#e3f5e8;color:#14532d}
</style></head>
<body><main>
<h1>Officer signing</h1>
<div id="msg" role="status"></div>
<div id="app" class="card">Loading...</div>
</main>
<script nonce="<?= $nonce ?>" src="assets/js/allpest/signpad.js"></script>
<script nonce="<?= $nonce ?>">
(function(){
 var T=new URLSearchParams(location.search).get('t')||'', API='api/allpest/officer_public.php', app=document.getElementById('app'), msg=document.getElementById('msg'), pad=null;
 function say(t,ok){ msg.className=ok?'good':'err'; msg.textContent=t; }
 function el(tag,txt,cls){ var e=document.createElement(tag); if(txt) e.textContent=txt; if(cls) e.className=cls; return e; }
 function load(){
  fetch(API+'?t='+encodeURIComponent(T)).then(function(r){return r.json().then(function(j){return {ok:r.ok,j:j};});}).then(function(x){
   if(!x.ok){ app.textContent=x.j.error||'This link is not valid.'; return; }
   draw(x.j);
  }).catch(function(){ app.textContent='Could not load. Check your connection.'; });
 }
 function draw(d){
  app.textContent=''; app.appendChild(el('h2','Record '+d.reference));
  app.appendChild(el('p','Link valid until '+d.expires_at+' (UTC).'));
  var who=el('div'); who.appendChild(el('label','Your name')); var n=el('input'); n.id='n'; n.autocomplete='name'; who.appendChild(n);
  who.appendChild(el('label','Designation')); var g=el('input'); g.id='g'; g.value='Biosecurity Officer'; who.appendChild(g); app.appendChild(who);
  app.appendChild(el('h3','Certificates'));
  app.appendChild(el('p','Download each one, stamp it in Adobe Acrobat, then upload the stamped PDF.'));
  d.certificates.forEach(function(c){
   var r=el('div',null,'c'); r.appendChild(el('span',c.number+'  '+c.container_no));
   var a=el('a','Download','btn'); a.href=API+'?t='+encodeURIComponent(T)+'&pdf='+encodeURIComponent(c.id); r.appendChild(a);
   if(c.done){ r.appendChild(el('span','Stamped by '+c.officer,'ok')); }
   var f=el('input'); f.type='file'; f.accept='application/pdf'; r.appendChild(f);
   var u=el('button','Upload stamped'); u.type='button'; u.addEventListener('click',function(){
    if(!f.files[0]||!n.value.trim()){ say('Enter your name and choose the stamped PDF.'); return; }
    var fd=new FormData(); fd.append('action','upload'); fd.append('t',T); fd.append('certificate_id',c.id); fd.append('name',n.value); fd.append('designation',g.value); fd.append('file',f.files[0]);
    u.disabled=true; post(fd,'Uploaded '+c.number+'.');
   }); r.appendChild(u); app.appendChild(r);
  });
  app.appendChild(el('h3','Your signature on the record'));
  if(d.rof_signed){ app.appendChild(el('p','Signed.','ok')); return; }
  var cv=el('canvas'); app.appendChild(cv); pad=window.ApSignPad(cv);
  var cl=el('button','Clear','secondary'); cl.type='button'; cl.addEventListener('click',function(){pad.clear();}); app.appendChild(cl);
  var s=el('button','Sign record'); s.type='button'; s.addEventListener('click',function(){
   var png=pad.toPng(); if(!png||!n.value.trim()){ say('Enter your name and draw your signature.'); return; }
   var fd=new FormData(); fd.append('action','sign_rof'); fd.append('t',T); fd.append('name',n.value); fd.append('designation',g.value); fd.append('png',png);
   s.disabled=true; post(fd,'Signature recorded.');
  }); app.appendChild(s);
 }
 function post(fd,okMsg){
  fetch(API,{method:'POST',body:fd}).then(function(r){return r.json().then(function(j){return {ok:r.ok,j:j};});}).then(function(x){
   if(!x.ok){ say(x.j.error||'Failed.'); } else { say(okMsg,true); }
   load();
  }).catch(function(){ say('Network error.'); load(); });
 }
 load();
})();
</script></body></html>
