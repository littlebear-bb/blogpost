(function () {
  'use strict';
  var i18n = window.devnotesI18n || { copy: 'Copy', copied: 'Copied!', failed: 'Failed' };

  // Light/dark toggle
  var toggle = document.getElementById('theme-toggle');
  if (toggle) {
    toggle.addEventListener('click', function () {
      var root = document.documentElement;
      var next = root.getAttribute('data-theme') === 'dark' ? 'light' : 'dark';
      root.setAttribute('data-theme', next);
      toggle.setAttribute('aria-pressed', next === 'dark' ? 'true' : 'false');
      try { localStorage.setItem('devnotes-theme', next); } catch (e) {}
      var g = document.querySelector('iframe.giscus-frame');
      if (g) { g.contentWindow.postMessage({ giscus: { setConfig: { theme: next } } }, 'https://giscus.app'); }
    });
    toggle.setAttribute('aria-pressed', document.documentElement.getAttribute('data-theme') === 'dark' ? 'true' : 'false');
  }

  // Copy buttons on code blocks
  function fallbackCopy(text) {
    var ta = document.createElement('textarea');
    ta.value = text;
    ta.style.position = 'fixed';
    ta.style.opacity = '0';
    document.body.appendChild(ta);
    ta.select();
    var ok = false;
    try { ok = document.execCommand('copy'); } catch (e) {}
    document.body.removeChild(ta);
    return ok ? Promise.resolve() : Promise.reject();
  }

  document.querySelectorAll('.entry-content pre:not(.mermaid)').forEach(function (pre) {
    var btn = document.createElement('button');
    btn.type = 'button';
    btn.className = 'copy-btn';
    btn.textContent = i18n.copy;
    btn.addEventListener('click', function () {
      var code = pre.querySelector('code');
      var text = code ? code.innerText : pre.innerText.replace(new RegExp(i18n.copy + '\\s*$'), '');
      var p = navigator.clipboard && window.isSecureContext
        ? navigator.clipboard.writeText(text) : fallbackCopy(text);
      p.then(function () {
        btn.textContent = i18n.copied;
        btn.classList.add('copied');
      }, function () {
        btn.textContent = i18n.failed;
      }).then(function () {
        setTimeout(function () { btn.textContent = i18n.copy; btn.classList.remove('copied'); }, 1800);
      });
    });
    // Attach to the non-scrolling wrapper so the button stays put when the code scrolls sideways
    var holder = pre.parentElement && pre.parentElement.classList.contains('highlight') ? pre.parentElement : pre;
    holder.appendChild(btn);
  });
})();
