(function () {
  if (window.__mghFormStorageAttached) return;
  window.__mghFormStorageAttached = true;

  var scriptEl = document.currentScript || document.querySelector('script[data-mgh-form-script="1"]');

  function resolveStorageKey() {
    var basePath = '/';
    try {
      var ref = (scriptEl && scriptEl.src) ? new URL(scriptEl.src, window.location.href) : window.location;
      var pathname = ref.pathname || '/';
      var idx = pathname.lastIndexOf('/');
      basePath = idx >= 0 ? pathname.slice(0, idx + 1) : '/';
    } catch (e) {
      basePath = '/';
    }
    return 'mgh_form_state:' + basePath;
  }

  var STORAGE_KEY = resolveStorageKey();

  function loadAllStates() {
    try {
      var raw = window.sessionStorage.getItem(STORAGE_KEY);
      if (!raw) return {};
      var parsed = JSON.parse(raw);
      return parsed && typeof parsed === 'object' ? parsed : {};
    } catch (e) {
      return {};
    }
  }

  function saveAllStates(states) {
    try {
      window.sessionStorage.setItem(STORAGE_KEY, JSON.stringify(states));
      return true;
    } catch (e) {
      window.alert('フォームの入力データを sessionStorage に保存できませんでした（容量超過またはストレージ無効）。');
      return false;
    }
  }

  function normalizeName(rawName) {
    return String(rawName || '').trim().replace(/\[\]$/, '');
  }

  function parseQueryValues() {
    var map = Object.create(null);
    if (typeof URLSearchParams === 'undefined') return map;
    try {
      var params = new URLSearchParams(window.location.search || '');
      params.forEach(function (val, key) {
        var norm = normalizeName(key);
        if (!norm) return;
        var isArr = /\[\]$/.test(key);
        if (Object.prototype.hasOwnProperty.call(map, norm)) {
          if (!Array.isArray(map[norm])) {
            map[norm] = [map[norm]];
          }
          map[norm].push(val);
        } else {
          map[norm] = isArr ? [val] : val;
        }
      });
    } catch (e) {
    }
    return map;
  }

  function resolveValue(states, queryMap, stateId, normName) {
    if (Object.prototype.hasOwnProperty.call(queryMap, normName)) {
      return queryMap[normName];
    }
    if (states[stateId] && Object.prototype.hasOwnProperty.call(states[stateId], normName)) {
      return states[stateId][normName];
    }
    return undefined;
  }

  function applyControls(states, queryMap) {
    var controls = document.querySelectorAll('[data-mgh-state][name]');
    for (var i = 0; i < controls.length; i++) {
      var el = controls[i];
      var kind = el.getAttribute('data-mgh-kind') || '';
      if (kind === 'input' && (el.type || '').toLowerCase() === 'password') {
        continue;
      }
      var stateId = el.getAttribute('data-mgh-state') || '';
      var normName = normalizeName(el.getAttribute('name'));
      if (!stateId || !normName) continue;

      var stored = resolveValue(states, queryMap, stateId, normName);
      if (stored === undefined) continue;

      if (kind === 'checkbox') {
        if (Array.isArray(stored)) {
          el.checked = stored.indexOf(el.value) !== -1;
        } else {
          el.checked = stored !== '' && stored === el.value;
        }
      } else if (kind === 'radio') {
        if (Array.isArray(stored)) {
          el.checked = stored.indexOf(el.value) !== -1;
        } else {
          el.checked = stored === el.value;
        }
      } else if (kind === 'select' || kind === 'list') {
        var selected = Array.isArray(stored) ? stored : [String(stored)];
        for (var j = 0; j < el.options.length; j++) {
          el.options[j].selected = selected.indexOf(el.options[j].value) !== -1;
        }
      } else if (kind === 'textarea') {
        el.value = Array.isArray(stored) ? stored.join('\n') : String(stored);
      } else {
        el.value = Array.isArray(stored) ? String(stored[0] || '') : String(stored);
      }
    }
  }

  function applyValueOutputs(states, queryMap) {
    var nodes = document.querySelectorAll('[data-mgh-value="1"][data-mgh-state][data-mgh-name]');
    for (var i = 0; i < nodes.length; i++) {
      var el = nodes[i];
      var stateId = el.getAttribute('data-mgh-state') || '';
      var normName = normalizeName(el.getAttribute('data-mgh-name'));
      var sep = el.getAttribute('data-mgh-separator');
      if (sep === null) sep = ', ';
      var defVal = el.getAttribute('data-mgh-default');
      if (defVal === null) defVal = '';

      var stored = resolveValue(states, queryMap, stateId, normName);
      var text = defVal;
      if (stored !== undefined) {
        if (Array.isArray(stored)) {
          var joined = stored.join(sep);
          text = joined !== '' ? joined : defVal;
        } else {
          var str = String(stored);
          text = str !== '' ? str : defVal;
        }
      }
      el.textContent = text;
    }
  }

  function collectFormUpdates(form, states) {
    var controls = form.querySelectorAll('[data-mgh-state][name]');
    if (!controls.length) return false;

    var checkboxCount = {};
    var checkboxChecked = {};
    var radioFound = {};
    var radioValue = {};

    for (var i = 0; i < controls.length; i++) {
      var el = controls[i];
      if (el.disabled) continue;
      var kind = el.getAttribute('data-mgh-kind') || '';
      if (kind === 'input' && (el.type || '').toLowerCase() === 'password') {
        continue;
      }
      var stateId = el.getAttribute('data-mgh-state') || '';
      var rawName = el.getAttribute('name') || '';
      var normName = normalizeName(rawName);
      if (!stateId || !normName) continue;

      if (!states[stateId] || typeof states[stateId] !== 'object') {
        states[stateId] = {};
      }
      var bucketKey = stateId + '\u0000' + normName;

      if (kind === 'checkbox') {
        checkboxCount[bucketKey] = (checkboxCount[bucketKey] || 0) + 1;
        if (!checkboxChecked[bucketKey]) {
          checkboxChecked[bucketKey] = { stateId: stateId, name: normName, isArray: /\[\]$/.test(rawName), values: [] };
        }
        if (el.checked) {
          checkboxChecked[bucketKey].values.push(el.value);
        }
      } else if (kind === 'radio') {
        radioFound[bucketKey] = { stateId: stateId, name: normName };
        if (el.checked) {
          radioValue[bucketKey] = el.value;
        }
      } else if (kind === 'select' || kind === 'list') {
        if (el.multiple || /\[\]$/.test(rawName)) {
          var vals = [];
          for (var j = 0; j < el.options.length; j++) {
            if (el.options[j].selected) {
              vals.push(el.options[j].value);
            }
          }
          states[stateId][normName] = vals;
        } else {
          states[stateId][normName] = el.value;
        }
      } else {
        states[stateId][normName] = el.value;
      }
    }

    Object.keys(checkboxChecked).forEach(function (k) {
      var info = checkboxChecked[k];
      if (info.isArray || checkboxCount[k] > 1) {
        states[info.stateId][info.name] = info.values;
      } else {
        states[info.stateId][info.name] = info.values.length > 0 ? info.values[0] : '';
      }
    });

    Object.keys(radioFound).forEach(function (k) {
      var info = radioFound[k];
      if (Object.prototype.hasOwnProperty.call(radioValue, k)) {
        states[info.stateId][info.name] = radioValue[k];
      }
    });

    return true;
  }

  function resolveFormNavigationTarget(form) {
    var rawAction = (form.getAttribute('action') || '').trim();
    if (!rawAction) return null;
    try {
      var target = new URL(rawAction, window.location.href);
      if (target.protocol !== 'http:' && target.protocol !== 'https:') {
        return null;
      }
      var current = new URL(window.location.href);
      if (target.origin === current.origin && target.pathname === current.pathname
          && (target.search === '' || target.search === current.search)) {
        return null;
      }
      return target.href;
    } catch (e) {
      return null;
    }
  }

  function restoreAll() {
    var states = loadAllStates();
    var queryMap = parseQueryValues();
    applyControls(states, queryMap);
    applyValueOutputs(states, queryMap);
  }

  document.addEventListener('submit', function (ev) {
    var form = ev.target;
    if (!form || !form.querySelectorAll) return;
    var controls = form.querySelectorAll('[data-mgh-state][name]');
    if (!controls.length) return;

    if (typeof form.checkValidity === 'function' && !form.checkValidity()) {
      return;
    }

    ev.preventDefault();
    var states = loadAllStates();
    if (!collectFormUpdates(form, states)) return;
    if (!saveAllStates(states)) return;

    var nextUrl = resolveFormNavigationTarget(form);
    if (nextUrl) {
      window.location.href = nextUrl;
      return;
    }
    applyControls(states, {});
    applyValueOutputs(states, {});
  }, true);

  if (document.readyState === 'loading') {
    document.addEventListener('DOMContentLoaded', restoreAll);
  } else {
    restoreAll();
  }
})();
