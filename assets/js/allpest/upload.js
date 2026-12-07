/* Photo uploads with a progress bar. ApUpload.send(url, formData, onFraction) posts with XHR so the browser reports bytes sent;
   ApUpload.bar(parent) makes a bar with set(fraction, label) and done(). A fraction of 1 means "all sent, the server is now building the PDF". */
window.ApUpload = (function () {
  'use strict';
  function send(url, fd, onFraction) {
    return new Promise(function (resolve, reject) {
      var x = new XMLHttpRequest();
      x.open('POST', url, true);
      x.withCredentials = true;
      if (x.upload && onFraction) { x.upload.onprogress = function (e) { if (e.lengthComputable && e.total > 0) { onFraction(e.loaded / e.total); } }; }
      x.onload = function () {
        var j = null; try { j = JSON.parse(x.responseText); } catch (e) { j = null; }
        if (x.status >= 200 && x.status < 300 && j) { resolve(j); } else { reject(new Error((j && (j.error || j.message)) || 'Upload failed (' + x.status + ')')); }
      };
      x.onerror = function () { reject(new Error('The upload was interrupted. Check the connection and try again.')); };
      x.send(fd);
    });
  }
  function bar(parent) {
    var wrap = document.createElement('div'), track = document.createElement('div'), fill = document.createElement('div'), text = document.createElement('div');
    wrap.setAttribute('role', 'progressbar'); wrap.setAttribute('aria-valuemin', '0'); wrap.setAttribute('aria-valuemax', '100'); wrap.hidden = true;
    wrap.style.cssText = 'margin:8px 0;max-width:520px';
    track.style.cssText = 'height:14px;background:#e2e8f0;border-radius:7px;overflow:hidden';
    fill.style.cssText = 'height:100%;width:0;background:#1d4ed8;transition:width .15s';
    text.style.cssText = 'font-size:14px;margin-top:4px;color:#475569';
    track.appendChild(fill); wrap.appendChild(track); wrap.appendChild(text); parent.appendChild(wrap);
    return {
      set: function (f, label) {
        var pct = Math.max(0, Math.min(100, Math.round(f * 100)));
        wrap.hidden = false; fill.style.width = pct + '%'; wrap.setAttribute('aria-valuenow', String(pct));
        text.textContent = (label || 'Uploading') + ' ' + pct + '%';
      },
      working: function (label) { wrap.hidden = false; fill.style.width = '100%'; text.textContent = label; },
      done: function () { wrap.hidden = true; fill.style.width = '0'; }
    };
  }
  /* Progress across several files: file i of n, with its own fraction. */
  function overall(i, n, f) { return (i + Math.max(0, Math.min(1, f))) / n; }
  return {send: send, bar: bar, overall: overall};
})();
