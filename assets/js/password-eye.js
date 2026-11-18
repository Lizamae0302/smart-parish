//password-eye.js
// Inline password visibility controls; styling is installed with the script to avoid stale CSS caches.
(function () {
  'use strict';
  // Prevent duplicate controls when the script is included more than once.
  if (window.__smartParishPasswordEyeLoaded) return;
  window.__smartParishPasswordEyeLoaded = true;
  var css = '.password-eye-wrap{display:block!important;position:relative!important;width:100%!important;min-width:0!important;box-sizing:border-box!important}' +
    '.password-eye-wrap>input{display:block!important;width:100%!important;box-sizing:border-box!important;padding-right:52px!important}' +
    '.password-eye-wrap>.password-eye-button{appearance:none!important;-webkit-appearance:none!important;position:absolute!important;top:50%!important;right:7px!important;left:auto!important;bottom:auto!important;transform:translateY(-50%)!important;display:flex!important;align-items:center!important;justify-content:center!important;width:38px!important;height:38px!important;min-width:38px!important;min-height:38px!important;margin:0!important;padding:0!important;border:0!important;border-radius:8px!important;background:transparent!important;box-shadow:none!important;color:#626872!important;cursor:pointer!important;z-index:2!important;line-height:1!important}' +
    '.password-eye-wrap>.password-eye-button:hover,.password-eye-wrap>.password-eye-button:focus-visible{background:#eee8dd!important;color:#172132!important}' +
    '.password-eye-wrap>.password-eye-button:focus-visible{outline:2px solid #172132!important;outline-offset:1px!important}' +
    '.password-eye-button svg{display:block;width:21px;height:21px;pointer-events:none}' +
    /* Edge/IE add a native reveal icon to password inputs. Hide it so only our toggle appears. */
    '.password-eye-wrap input::-ms-reveal,.password-eye-wrap input::-ms-clear{display:none!important;width:0!important;height:0!important}' +
    '.password-eye-wrap input::-webkit-credentials-auto-fill-button{visibility:hidden!important;pointer-events:none!important}';
  var style = document.createElement('style');
  style.id = 'password-eye-inline-styles';
  style.textContent = css;
  document.head.appendChild(style);

  function icon(visible) {
    return '<svg viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="1.8" stroke-linecap="round" stroke-linejoin="round" aria-hidden="true"><path d="M2 12s3.6-7 10-7 10 7 10 7-3.6 7-10 7S2 12 2 12Z"/><circle cx="12" cy="12" r="3"/>' + (visible ? '<path d="M3 3 21 21" stroke-width="2.1"/>' : '') + '</svg>';
  }
  function initialize() {
    document.querySelectorAll('input[type="password"]:not([data-password-eye-ready])').forEach(function (input) {
      input.dataset.passwordEyeReady = '1';
      // Reuse an existing wrapper rather than nesting another one.
      var wrapper = input.parentElement && input.parentElement.classList.contains('password-eye-wrap') ? input.parentElement : null;
      if (!wrapper) {
        wrapper = document.createElement('span');
      wrapper.className = 'password-eye-wrap';
      input.parentNode.insertBefore(wrapper, input);
        wrapper.appendChild(input);
      }
      if (wrapper.querySelector('.password-eye-button')) return;
      var button = document.createElement('button');
      button.type = 'button';
      button.className = 'password-eye-button';
      button.setAttribute('aria-label', 'Show password');
      button.setAttribute('aria-pressed', 'false');
      button.title = 'Show password';
      button.innerHTML = icon(false);
      button.addEventListener('click', function () {
        var visible = input.type === 'password';
        input.type = visible ? 'text' : 'password';
        button.setAttribute('aria-label', visible ? 'Hide password' : 'Show password');
        button.setAttribute('aria-pressed', String(visible));
        button.title = visible ? 'Hide password' : 'Show password';
        button.innerHTML = icon(visible);
      });
      wrapper.appendChild(button);
    });
  }
  if (document.readyState === 'loading') document.addEventListener('DOMContentLoaded', initialize);
  else initialize();
  new MutationObserver(initialize).observe(document.documentElement, {childList:true, subtree:true});
})();
