<?php
declare(strict_types=1);
/** Public fumigation request form (no sign-in). Submits to api/allpest/request_public.php. */
$nonce = base64_encode(random_bytes(16));
// A customer arriving from the NuvisERPX portal brings a signed link (?erpx=...): show who they are, read-only. Anything wrong with it just shows the normal form.
$portal = null; $portalToken = ''; $portalBad = false;
if (!empty($_GET['erpx']) && is_string($_GET['erpx'])) {
    try {
        require_once __DIR__ . '/config.php';
        require_once __DIR__ . '/core/Database.php';
        foreach (['ApId', 'ApSchema', 'ApDb', 'ApSettings', 'ApPortalLink'] as $c) { require_once __DIR__ . "/core/allpest/$c.php"; }
        $db = NuDatabase::getInstance();
        ApDb::set($db);
        $portal = ApPortalLink::verify($_GET['erpx'], (string)ApSettings::get('erpx.portal_secret', ''), time());
        if ($portal !== null) { $portalToken = $_GET['erpx']; }
    } catch (Throwable $e) { error_log('[allpest portal link] ' . $e->getMessage()); }
    $portalBad = $portal === null;
}
$h = static fn (string $v): string => htmlspecialchars($v, ENT_QUOTES, 'UTF-8');
$ro = $portal !== null ? ' readonly' : '';
header('X-Robots-Tag: noindex, nofollow, noarchive');
header('Referrer-Policy: no-referrer');
header('X-Content-Type-Options: nosniff');
header('Cache-Control: no-store');
header("Content-Security-Policy: default-src 'none'; style-src 'nonce-$nonce'; script-src 'nonce-$nonce'; connect-src 'self'; form-action 'self'; base-uri 'none'; img-src data:");
?><!doctype html>
<html lang="en"><head><meta charset="utf-8"><meta name="viewport" content="width=device-width, initial-scale=1">
<title>Request a fumigation - All Pest</title>
<style nonce="<?= $nonce ?>">
body{font:16px/1.45 system-ui,sans-serif;margin:0;background:#f4f6f4;color:#1c2a22}
main{max-width:760px;margin:0 auto;padding:16px}
h1{font-size:1.4rem;margin:.4rem 0 1rem}
fieldset{border:1px solid #cdd8d0;border-radius:8px;background:#fff;margin:0 0 16px;padding:12px 14px}
legend{font-weight:600;padding:0 6px}
label{display:block;margin:8px 0 2px;font-size:.9rem}
input,textarea,select{width:100%;box-sizing:border-box;padding:10px;border:1px solid #9fb0a5;border-radius:6px;font:inherit}
.row{border:1px dashed #9fb0a5;border-radius:6px;padding:8px;margin:8px 0}
.grid{display:grid;grid-template-columns:1fr 1fr;gap:0 10px}
@media(max-width:560px){.grid{grid-template-columns:1fr}}
button{padding:12px 18px;border:0;border-radius:6px;background:#1f6f43;color:#fff;font:inherit;cursor:pointer}
button.secondary{background:#eef2ee;color:#1c2a22;border:1px solid #9fb0a5}
.hp{position:absolute;left:-9999px;height:0;overflow:hidden}
input[readonly],textarea[readonly]{background:#eef2ee}
.note{padding:10px;border-radius:6px;background:#fde8e8;color:#7a1b1b}
#msg{margin:12px 0;padding:10px;border-radius:6px;display:none}
#msg.err{display:block;background:#fde8e8;color:#7a1b1b}
#msg.ok{display:block;background:#e3f5e8;color:#14532d}
</style></head>
<body><main>
<h1>Request a fumigation</h1>
<p>Tell us about your containers and where they are. We will confirm the schedule by email.</p>
<p>Need spraying, misting or fogging instead? <a href="public_allpest_service.php">Request a pest treatment</a>.</p>
<?php if ($portal !== null): ?><p>Signed in through your customer portal as <strong><?= $h($portal['name']) ?></strong>. Your details below come from your account.</p><?php endif; ?>
<?php if ($portalBad): ?><p class="note">This portal link is not valid or has expired. Please open the request form again from your customer portal, or fill it in below.</p><?php endif; ?>
<form id="f" novalidate>
 <div class="hp" aria-hidden="true"><label>Website <input name="website" tabindex="-1" autocomplete="off"></label></div>
 <input type="hidden" name="erpx" value="<?= $h($portalToken) ?>">
 <fieldset><legend>Your details</legend>
  <label for="customer_name">Name or company *</label><input id="customer_name" name="customer_name" required autocomplete="organization" value="<?= $h($portal['name'] ?? '') ?>"<?= $ro ?>>
  <div class="grid">
   <div><label for="customer_email">Email *</label><input id="customer_email" name="customer_email" type="email" required autocomplete="email" value="<?= $h($portal['email'] ?? '') ?>"<?= $ro ?>></div>
   <div><label for="customer_phone">Phone</label><input id="customer_phone" name="customer_phone" type="tel" autocomplete="tel" value="<?= $h($portal['phone'] ?? '') ?>"<?= $ro ?>></div>
   <div><label for="customer_tin">TIN (optional)</label><input id="customer_tin" name="customer_tin" value="<?= $h($portal['tin'] ?? '') ?>"<?= $ro ?>></div>
   <div><label for="requested_date">Preferred date</label><input id="requested_date" name="requested_date" type="date"></div>
  </div>
  <label for="customer_address">Billing address</label><textarea id="customer_address" name="customer_address" rows="2"<?= $ro ?>><?= $h($portal['address'] ?? '') ?></textarea>
 </fieldset>
 <fieldset><legend>Where will the fumigation take place?</legend>
  <label for="site_town">Town / city</label><select id="site_town" name="site_town"><option value="">Choose</option><option>Ba</option><option>Korovou</option><option>Labasa</option><option>Lami</option><option>Lautoka</option><option>Levuka</option><option>Nadi</option><option>Nausori</option><option>Navua</option><option>Pacific Harbour</option><option>Rakiraki</option><option>Savusavu</option><option>Seaqaqa</option><option>Sigatoka</option><option>Suva</option><option>Taveuni</option><option>Tavua</option><option>Vatukoula</option></select>
  <label for="site_address">Site address *</label><textarea id="site_address" name="site_address" rows="2" required></textarea>
 </fieldset>
 <fieldset><legend>Photos (optional)</legend>
  <label for="photos">Photos or PDFs of the goods or site, up to 10. Photos are sent to us as one small PDF; a PDF is sent as it is (up to 5 MB each).</label><input id="photos" type="file" accept="image/*,application/pdf" multiple>
 </fieldset>
 <fieldset><legend>Containers</legend>
  <datalist id="countries"></datalist>
  <div id="rows"></div>
  <button type="button" class="secondary" id="add">+ Add container</button>
 </fieldset>
 <div id="msg" role="status"></div>
 <div id="prog"></div>
 <button type="submit" id="go">Send request</button>
</form>
</main>
<script nonce="<?= $nonce ?>" src="assets/js/allpest/upload.js?v=<?php echo (int)@filemtime(__DIR__ . '/assets/js/allpest/upload.js'); ?>"></script>
<script nonce="<?= $nonce ?>">
(function(){
 var MAX=50, rows=document.getElementById('rows'), msg=document.getElementById('msg'), f=document.getElementById('f'), go=document.getElementById('go');
 var LISTS={movement:[],purpose:[]};
 function esc(t){return String(t).replace(/[&<>"']/g,function(c){return {'&':'&amp;','<':'&lt;','>':'&gt;','"':'&quot;',"'":'&#39;'}[c];});}
 function opts(a){return '<option value="">Select...</option>'+a.map(function(o){return '<option value="'+esc(o.code)+'">'+esc(o.label)+'</option>';}).join('');}
 var token=(window.crypto&&crypto.randomUUID)?crypto.randomUUID():String(Date.now())+Math.random().toString(16).slice(2);
 function show(t,c){msg.textContent=t;msg.className=c;}
 function addRow(){
  if(rows.children.length>=MAX){show('At most '+MAX+' containers per request.','err');return;}
  var d=document.createElement('div');d.className='row';
  d.innerHTML='<div class="grid">'+
   '<div><label>Container no.</label><input data-k="container_no" maxlength="30"></div>'+
   '<div><label>Seal no.</label><input data-k="seal_no" maxlength="40"></div>'+
   '<div><label>Commodity</label><input data-k="commodity" maxlength="200"></div>'+
   '<div><label>Quantity</label><input data-k="quantity" maxlength="80"></div>'+
   '<div><label>Country of origin</label><input data-k="origin" list="countries" maxlength="100" autocomplete="off"></div>'+
   '<div><label>Destination country</label><input data-k="destination" list="countries" maxlength="100" autocomplete="off"></div>'+
   '<div><label>Import or export *</label><select data-k="movement" required>'+opts(LISTS.movement)+'</select></div>'+
   '<div><label>Commercial or personal *</label><select data-k="purpose" required>'+opts(LISTS.purpose)+'</select></div>'+
   '<div><label>Volume stated on the container (m3)</label><input data-k="stated_volume_m3" type="number" step="any" min="1" max="200" inputmode="decimal"></div></div>'+
   '<label>Bill of lading (photo or PDF)</label><input type="file" data-k="bol" accept="image/*,application/pdf">'+
   '<p><button type="button" class="secondary" data-rm="1">Remove</button></p>';
  d.querySelector('[data-rm]').addEventListener('click',function(){rows.removeChild(d);});
  rows.appendChild(d);
 }
 // Shrink photos in the browser before upload (the server compresses again and strips location data).
 function shrink(file){
  return new Promise(function(res){
   if(!/^image\//.test(file.type)){res(file);return;}
   var img=new Image(),u=URL.createObjectURL(file);
   img.onload=function(){
    var s=Math.min(1,1600/Math.max(img.width,img.height)),c=document.createElement('canvas');
    c.width=Math.round(img.width*s);c.height=Math.round(img.height*s);
    var x=c.getContext('2d');x.fillStyle='#fff';x.fillRect(0,0,c.width,c.height);x.drawImage(img,0,0,c.width,c.height);
    URL.revokeObjectURL(u);
    c.toBlob(function(b){res(b?new File([b],'bol.jpg',{type:'image/jpeg'}):file);},'image/jpeg',0.75);
   };
   img.onerror=function(){URL.revokeObjectURL(u);res(file);};
   img.src=u;
  });
 }
 document.getElementById('add').addEventListener('click',addRow);
 fetch('api/allpest/lookups_public.php').then(function(r){return r.json();}).then(function(j){
  LISTS={movement:j.movement||[],purpose:j.purpose||[]};
  document.getElementById('countries').innerHTML=(j.countries||[]).map(function(n){return '<option value="'+esc(n)+'">';}).join('');
 }).catch(function(){}).then(function(){addRow();});
 f.addEventListener('submit',function(e){
  e.preventDefault();
  var fd=new FormData();
  ['website','erpx','customer_name','customer_email','customer_phone','customer_tin','requested_date','customer_address','site_address','site_town'].forEach(function(n){fd.append(n,f.elements[n].value);});
  fd.append('client_token',token);
  var list=[].slice.call(rows.children),jobs=[],used=0;
  for(var q=0;q<list.length;q++){if(!list[q].querySelector('[data-k=movement]').value||!list[q].querySelector('[data-k=purpose]').value){show('Container '+(q+1)+': choose import or export, and commercial or personal.','err');return;}}
  if(!f.elements.customer_name.value.trim()||!f.elements.customer_email.value.trim()||!f.elements.site_address.value.trim()){show('Please fill in your name, email and the site address.','err');return;}
  list.forEach(function(r,i){
   ['container_no','seal_no','commodity','quantity','origin','destination','movement','purpose','stated_volume_m3'].forEach(function(k){fd.append('consignments['+i+']['+k+']',r.querySelector('[data-k='+k+']').value);});
   var fi=r.querySelector('[data-k=bol]').files[0];
   if(fi){used++;jobs.push(shrink(fi).then(function(b){fd.append('bol_'+i,b,b.name||'bol');}));}
  });
  var ph=[].slice.call(document.getElementById('photos').files);
  if(ph.length>10){show('You can add at most 10 photos.','err');return;}
  for(var pi=0;pi<ph.length;pi++){if(ph[pi].type==='application/pdf'&&ph[pi].size>5*1024*1024){show('"'+ph[pi].name+'" is over 5 MB. Please send a smaller PDF.','err');return;}}
  ph.forEach(function(file){var isPdf=file.type==='application/pdf';jobs.push(shrink(file).then(function(b){fd.append('photos[]',b,isPdf?(file.name||'document.pdf'):'photo.jpg');}));});
  if(used>10){show('You can attach at most 10 bills of lading. Upload one combined file for the rest.','err');return;}
  go.disabled=true;show('Preparing your files...','ok');
  var bar=window.ApUpload?window.ApUpload.bar(document.getElementById('prog')):null;
  Promise.all(jobs).then(function(){show('Sending...','ok');return window.ApUpload?window.ApUpload.send('api/allpest/request_public.php',fd,function(p){if(bar){bar.set(p,'Uploading');if(p>=1){bar.working('Building your photo PDF and saving the request...');}}}):fetch('api/allpest/request_public.php',{method:'POST',body:fd}).then(function(r){return r.json();});})
   .then(function(j){if(bar){bar.done();}return j;},function(e){if(bar){bar.done();}return{success:false,message:e.message};})
   .then(function(j){
    if(j.success){f.style.display='none';show('Thank you. Your request reference is '+j.reference+'. We emailed you a confirmation.','ok');}
    else{go.disabled=false;show(j.message||j.error||'Could not send your request. If you are signed in to the staff system, open this page in a private window.','err');}
   }).catch(function(){go.disabled=false;if(bar){bar.done();}show('Network problem. Please try again.','err');});
 });
})();
</script></body></html>
