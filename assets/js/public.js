/* Kitgenix Document Manager – Public UI */

(function () {
  'use strict';

  // Progressive enhancement for [kitgenix_document_manager_library]: the
  // filter form and pagination work as normal links/GET forms without JS.
  // Here we fetch the same server-rendered page and swap in the results so
  // filtering feels instant and keeps focus in the search box.

  if (!window.fetch || !window.DOMParser || !window.URL) return;

  function initLibrary(root) {
    if (root.getAttribute('data-kitgenix-dm-enhanced') === '1') return;
    root.setAttribute('data-kitgenix-dm-enhanced', '1');
    root.classList.add('is-enhanced');

    var instance = root.getAttribute('data-kitgenix-dm-library') || '';
    var form = root.querySelector('form.kitgenix-document-manager-library__filters');
    var controller = null;
    var debounceTimer = null;

    function urlFromForm() {
      var url = new URL(form.getAttribute('action') || window.location.href, window.location.href);
      url.hash = '';
      url.search = '';

      var data = new FormData(form);
      data.forEach(function (value, key) {
        value = String(value);
        if (value === '') return;
        var field = form.elements[key];
        // Keep URLs tidy: don't write the default sort order.
        if (field && field.getAttribute && field.getAttribute('data-default') === value) return;
        url.searchParams.append(key, value);
      });

      return url.toString();
    }

    function swap(newRoot) {
      // Replace everything except the form so the visitor's focus and
      // caret position in the search field are preserved.
      Array.prototype.slice.call(root.children).forEach(function (child) {
        if (child !== form) root.removeChild(child);
      });
      Array.prototype.slice.call(newRoot.children).forEach(function (child) {
        if (child.tagName === 'FORM') return;
        root.appendChild(document.importNode(child, true));
      });

      if (form) {
        var oldActions = form.querySelector('.kitgenix-document-manager-library__actions');
        var newActions = newRoot.querySelector('.kitgenix-document-manager-library__actions');
        if (oldActions && newActions) {
          oldActions.parentNode.replaceChild(document.importNode(newActions, true), oldActions);
        }
      }
    }

    function load(url, opts) {
      opts = opts || {};
      if (controller) controller.abort();
      controller = window.AbortController ? new AbortController() : null;

      root.setAttribute('aria-busy', 'true');
      root.classList.add('is-loading');

      fetch(url, {
        credentials: 'same-origin',
        headers: { 'X-Requested-With': 'XMLHttpRequest' },
        signal: controller ? controller.signal : undefined
      })
        .then(function (res) {
          if (!res.ok) throw new Error('HTTP ' + res.status);
          return res.text();
        })
        .then(function (html) {
          var doc = new DOMParser().parseFromString(html, 'text/html');
          var newRoot = doc.querySelector('[data-kitgenix-dm-library="' + instance + '"]');
          if (!newRoot) throw new Error('Library not found in response');

          swap(newRoot);

          var clean = new URL(url, window.location.href);
          clean.hash = '';
          if (window.history && window.history.replaceState) {
            window.history.replaceState(window.history.state, '', clean.toString());
          }

          if (opts.scroll) {
            var top = root.getBoundingClientRect().top;
            if (top < 0) root.scrollIntoView({ block: 'start' });
          }
        })
        .catch(function (err) {
          if (err && err.name === 'AbortError') return;
          // Fall back to a normal page load.
          window.location.href = url;
        })
        .then(function () {
          root.removeAttribute('aria-busy');
          root.classList.remove('is-loading');
        });
    }

    if (form) {
      form.addEventListener('submit', function (e) {
        e.preventDefault();
        window.clearTimeout(debounceTimer);
        load(urlFromForm());
      });

      form.addEventListener('change', function (e) {
        if (e.target && e.target.tagName === 'SELECT') {
          load(urlFromForm());
        }
      });

      form.addEventListener('input', function (e) {
        if (!e.target || e.target.type !== 'search') return;
        window.clearTimeout(debounceTimer);
        debounceTimer = window.setTimeout(function () {
          load(urlFromForm());
        }, 300);
      });
    }

    root.addEventListener('click', function (e) {
      var link = e.target && e.target.closest
        ? e.target.closest('.kitgenix-document-manager-library__pagination a, .kitgenix-document-manager-library__reset')
        : null;
      if (!link || e.defaultPrevented || e.button !== 0 || e.metaKey || e.ctrlKey || e.shiftKey || e.altKey) return;

      e.preventDefault();

      if (link.classList.contains('kitgenix-document-manager-library__reset') && form) {
        Array.prototype.slice.call(form.elements).forEach(function (field) {
          if (field.type === 'search') field.value = '';
          if (field.tagName !== 'SELECT') return;
          // The reset link also drops the sort param, so mirror the server default.
          var def = field.getAttribute('data-default');
          if (def !== null) field.value = def;
          else field.selectedIndex = 0;
        });
      }

      load(link.href, { scroll: !link.classList.contains('kitgenix-document-manager-library__reset') });
    });
  }

  function init() {
    Array.prototype.slice
      .call(document.querySelectorAll('[data-kitgenix-dm-library]'))
      .forEach(initLibrary);
  }

  if (document.readyState === 'loading') {
    document.addEventListener('DOMContentLoaded', init);
  } else {
    init();
  }
})();
