/*
 * DutyCalc trader screens: search → suggestions (→ clarify) → confirm → trade details,
 * or search → browse by category → confirm → trade details.
 * Plain JavaScript, no build step. Every calculation happens on the server; this file only
 * moves between screens, calls the JSON endpoints and shows their answers.
 *
 * State lives in sessionStorage for this tab, so the browser's Back button and a language
 * switch (a page reload) keep the trader's place. The screen is in the URL hash.
 */
(function () {
  'use strict';

  var DC = window.DutyCalc;
  var STORE = 'dutycalc.state';
  var SCREENS = ['search', 'suggestions', 'clarify', 'browse', 'confirm', 'details'];
  var MAX_SUGGESTIONS = 5;
  var MAX_SIDE = 1600;

  var csrf = document.querySelector('meta[name="csrf-token"]').getAttribute('content');
  var $ = function (id) { return document.getElementById(id); };

  // ---- strings -----------------------------------------------------------

  function t(key, params) {
    var s = (DC.strings && DC.strings[key]) || key;
    Object.keys(params || {}).forEach(function (k) { s = s.split(':' + k).join(params[k]); });
    return s;
  }

  function unitLabel(unit) {
    return {
      kg: t('kilograms'), l: t('litres'), u: t('units (pieces)'),
      t: t('tonnes'), m3: t('cubic metres'), g: t('grams'), m2: t('square metres'), pair: t('pairs'),
    }[unit] || unit;
  }

  function hs(code) {
    return code && code.length === 8 ? code.slice(0, 4) + '.' + code.slice(4, 6) + '.' + code.slice(6) : (code || '');
  }

  // ---- state -------------------------------------------------------------

  var state = load();

  function blank() {
    return { query: '', outcome: null, answers: [], chosen: null, selection: null, form: {}, direction: DC.defaultDirection };
  }

  function load() {
    try {
      var params = new URLSearchParams(window.location.search);
      if (params.has('new')) {
        sessionStorage.removeItem(STORE);
        history.replaceState(null, '', window.location.pathname);
        return blank();
      }
      var saved = JSON.parse(sessionStorage.getItem(STORE) || 'null');
      return saved && typeof saved === 'object' ? Object.assign(blank(), saved) : blank();
    } catch (e) {
      return blank();
    }
  }

  function save() {
    try { sessionStorage.setItem(STORE, JSON.stringify(state)); } catch (e) { /* private mode: fine */ }
  }

  // ---- talking to the server ----------------------------------------------

  /** Resolves {status, data}. Network failures and expired pages show the notice and reject. */
  function api(url, body, retry) {
    var isForm = body instanceof FormData;
    var headers = { 'Accept': 'application/json', 'X-CSRF-TOKEN': csrf, 'X-Requested-With': 'XMLHttpRequest' };
    if (!isForm) headers['Content-Type'] = 'application/json';

    hideNotice();
    return fetch(url, { method: 'POST', headers: headers, body: isForm ? body : JSON.stringify(body), credentials: 'same-origin' })
      .catch(function () {
        showNotice(t('No internet connection. Check your connection and try again.'), t('Try again'), retry);
        throw new Error('network');
      })
      .then(function (res) {
        return res.json().catch(function () { return {}; }).then(function (data) {
          if (res.status === 419) {
            showNotice(t('This page has expired. Reload the page and try again.'), t('Try again'), function () { window.location.reload(); });
            throw new Error('expired');
          }
          if (res.status >= 500) {
            showNotice(t('Something went wrong. Please try again.'), t('Try again'), retry);
            throw new Error('server');
          }
          return { status: res.status, data: data };
        });
      });
  }

  function firstError(data, field) {
    return data && data.errors && data.errors[field] ? data.errors[field][0] : null;
  }

  // ---- notice and busy buttons ---------------------------------------------

  var noticeAction = null;

  function showNotice(text, actionLabel, action) {
    $('notice-text').textContent = text;
    $('notice-action').textContent = actionLabel;
    $('notice-action').hidden = !action;
    noticeAction = action || null;
    $('notice').hidden = false;
    $('notice').scrollIntoView({ block: 'nearest' });
  }

  function hideNotice() { $('notice').hidden = true; }

  $('notice-action').addEventListener('click', function () {
    hideNotice();
    if (noticeAction) noticeAction();
  });

  function busy(button, label) {
    button.dataset.label = button.dataset.label || button.textContent;
    button.disabled = true;
    button.setAttribute('aria-busy', 'true');
    button.innerHTML = '';
    var spin = document.createElement('span');
    spin.className = 'spinner';
    spin.setAttribute('aria-hidden', 'true');
    button.appendChild(spin);
    button.appendChild(document.createTextNode(label));
  }

  function idle(button) {
    button.disabled = false;
    button.removeAttribute('aria-busy');
    if (button.dataset.label) button.textContent = button.dataset.label;
  }

  // ---- screens -----------------------------------------------------------

  function go(screen) {
    if (window.location.hash === '#' + screen) {
      render(screen);
    } else {
      window.location.hash = screen;   // hashchange renders it, and Back works
    }
  }

  function currentScreen() {
    var name = window.location.hash.replace('#', '');
    return SCREENS.indexOf(name) >= 0 ? name : 'search';
  }

  /** Screens that need earlier answers fall back to the search screen. */
  function usable(screen) {
    if (screen === 'suggestions') return !!state.outcome;
    if (screen === 'clarify') return !!(state.outcome && state.outcome.clarification_questions && state.outcome.clarification_questions.length);
    if (screen === 'confirm') return !!state.chosen;
    if (screen === 'details') return !!state.selection;
    return true;
  }

  function render(screen, initial) {
    if (!usable(screen)) screen = 'search';
    renderDirection();
    document.querySelectorAll('[data-screen]').forEach(function (s) { s.hidden = s.dataset.screen !== screen; });
    ({ search: renderSearch, suggestions: renderSuggestions, clarify: renderClarify, browse: renderBrowse, confirm: renderConfirm, details: renderDetails })[screen]();

    // Move focus to the new screen's heading so screen readers announce it (not on first load).
    var title = document.querySelector('[data-screen="' + screen + '"] h1');
    if (title && !initial) {
      if (!title.hasAttribute('tabindex')) title.setAttribute('tabindex', '-1');
      title.focus({ preventScroll: true });
      window.scrollTo(0, 0);
    }
  }

  window.addEventListener('hashchange', function () { render(currentScreen()); });

  // ---- import / export -----------------------------------------------------
  // Imports into Zambia are the default; the switch on the search and details screens changes it.
  // Each route says which way it goes, and the server works out the charges from the route.

  function direction() {
    return state.direction === 'import' || state.direction === 'export' ? state.direction : DC.defaultDirection;
  }

  function routesFor(dir) {
    return DC.routes.filter(function (r) { return r.direction === dir; });
  }

  /** The country across the border: where imports come from, where exports go. */
  function farSide(route, dir) { return dir === 'import' ? route.origin : route.destination; }

  function homeSide(route, dir) { return dir === 'import' ? route.destination : route.origin; }

  function unique(list) { return list.filter(function (x, i) { return list.indexOf(x) === i; }); }

  function renderDirection() {
    var dir = direction();
    document.querySelectorAll('[data-direction]').forEach(function (b) {
      b.setAttribute('aria-pressed', String(b.dataset.direction === dir));
    });
    $('search-title').textContent = dir === 'import'
      ? t('What are you bringing into Zambia?') : t('What are you taking out of Zambia?');

    var routes = routesFor(dir);
    var chip = $('route-chip');
    chip.hidden = !routes.length;
    if (routes.length) {
      var far = unique(routes.map(function (r) { return farSide(r, dir).name; })).join(', ');
      var home = homeSide(routes[0], dir).name;
      chip.textContent = (dir === 'import' ? far + ' → ' + home : home + ' → ' + far)
        + (routes.length === 1 ? ' · ' + routes[0].border_post : '');
    }
  }

  document.querySelectorAll('[data-direction]').forEach(function (button) {
    button.addEventListener('click', function () {
      if (direction() === button.dataset.direction) return;
      var onDetails = currentScreen() === 'details' && usable('details');
      if (onDetails) collect();   // keep what the trader has typed
      state.direction = button.dataset.direction;
      save();
      renderDirection();
      if (onDetails) renderDetails();
    });
  });

  document.querySelectorAll('[data-go]').forEach(function (el) {
    el.addEventListener('click', function () {
      var screen = el.dataset.go;
      if (screen === 'browse') {
        // Remember where Browse was opened from, for its Back link; open on the group list.
        state.browseFrom = currentScreen() === 'suggestions' ? 'suggestions' : 'search';
        state.browseCategory = null;
        $('browse-filter').value = '';
      }
      // A product chosen from Browse goes back to Browse, not to the search suggestions.
      if (screen === 'suggestions' && state.chosenFrom === 'browse') screen = 'browse';
      save();
      go(screen);
    });
  });

  document.querySelectorAll('[data-new-estimate]').forEach(function (el) {
    el.addEventListener('click', function () {
      try { sessionStorage.removeItem(STORE); } catch (e) { /* ignore */ }
    });
  });

  // ---- 1. search ---------------------------------------------------------

  function renderSearch() {
    $('q').value = state.query || '';
    $('photo-status').hidden = true;
  }

  function setSearchError(text) {
    $('q-error').textContent = text || '';
    $('q-error').hidden = !text;
    $('search-field').classList.toggle('invalid', !!text);
    $('q').setAttribute('aria-invalid', text ? 'true' : 'false');
  }

  $('search-form').addEventListener('submit', function (e) {
    e.preventDefault();
    var q = $('q').value.trim();
    setSearchError(null);
    $('photo-error').hidden = true;
    if (!q) {
      setSearchError(t('Type a word to search.'));
      $('q').focus();
      return;
    }
    search(q);
  });

  function search(q) {
    var button = $('search-btn');
    busy(button, t('Searching…'));
    api(DC.urls.identifyText, { description: q, lang: DC.locale }, function () { search(q); })
      .then(function (res) {
        if (res.status === 422) {
          setSearchError(firstError(res.data, 'description') || t('Type a word to search.'));
          return;
        }
        state.query = q;
        state.answers = [];
        outcome(res.data);
      })
      .catch(function () { /* notice already shown */ })
      .finally(function () { idle(button); });
  }

  /** Where an identification answer leads: a question, the suggestions, or (photo) a message. */
  function outcome(data) {
    state.outcome = data;
    state.chosen = null;
    save();

    var photo = data.input_type === 'image';
    if (data.status === 'needs_clarification' && data.clarification_questions && data.clarification_questions.length) {
      go('clarify');
    } else if (photo && (!data.results || !data.results.length)) {
      // Recognised goods we have no rates for: say what the photo shows, so the trader does not retake it.
      var seen = data.normalised_description ? t('This looks like: :goods.', { goods: data.normalised_description }) + ' ' : '';
      showPhotoError(seen + t(data.message || "We couldn't identify this photo. Try typing the product name."));
      go('search');
    } else {
      go('suggestions');
    }
  }

  // ---- photo -------------------------------------------------------------

  function showPhotoError(text) {
    $('photo-error-text').textContent = text;
    $('photo-error').hidden = false;
  }

  document.querySelectorAll('[data-photo-input]').forEach(function (input) {
    input.addEventListener('change', function () {
      var file = input.files && input.files[0];
      input.value = '';
      if (file) sendPhoto(file);
    });
  });

  function sendPhoto(file) {
    $('photo-error').hidden = true;
    setSearchError(null);

    if (file.type && file.type.indexOf('image/') !== 0) {
      showPhotoError(t('This file is not a photo. Use a JPEG, PNG or WebP image.'));
      return;
    }

    $('photo-status').hidden = false;
    shrink(file).then(function (blob) {
      var upload = blob || file;
      if (upload.size > DC.photoMaxMb * 1024 * 1024) {
        $('photo-status').hidden = true;
        showPhotoError(t('This photo is too large. The limit is :size MB.', { size: DC.photoMaxMb }));
        return;
      }

      var form = new FormData();
      form.append('photo', upload, blob ? 'photo.jpg' : (file.name || 'photo'));
      form.append('lang', DC.locale);

      return api(DC.urls.identifyImage, form, function () { sendPhoto(file); }).then(function (res) {
        if (res.status === 422) {
          showPhotoError(firstError(res.data, 'photo') || t('This file is not a photo. Use a JPEG, PNG or WebP image.'));
          return;
        }
        state.query = '';
        state.answers = [];
        outcome(res.data);
      });
    })
      .catch(function () { /* notice already shown */ })
      .finally(function () { $('photo-status').hidden = true; });
  }

  /**
   * Redraws the photo as a JPEG of at most 1600 px on the long side. This turns iPhone HEIC
   * into JPEG and keeps uploads small on slow connections. Resolves null if the browser
   * cannot read the image (the original is then sent and the server decides).
   */
  function shrink(file) {
    return decode(file).then(function (img) {
      var w = img.width, h = img.height;
      var scale = Math.min(1, MAX_SIDE / Math.max(w, h));
      var canvas = document.createElement('canvas');
      canvas.width = Math.round(w * scale);
      canvas.height = Math.round(h * scale);
      canvas.getContext('2d').drawImage(img, 0, 0, canvas.width, canvas.height);
      return new Promise(function (resolve) { canvas.toBlob(function (b) { resolve(b); }, 'image/jpeg', 0.85); });
    }).catch(function () { return null; });
  }

  function decode(file) {
    if (window.createImageBitmap) {
      return createImageBitmap(file, { imageOrientation: 'from-image' }).catch(function () { return viaImg(file); });
    }
    return viaImg(file);
  }

  function viaImg(file) {
    return new Promise(function (resolve, reject) {
      var url = URL.createObjectURL(file);
      var img = new Image();
      img.onload = function () { URL.revokeObjectURL(url); resolve(img); };
      img.onerror = function () { URL.revokeObjectURL(url); reject(new Error('decode')); };
      img.src = url;
    });
  }

  // ---- in-page camera ----------------------------------------------------
  // "Take a photo" opens a live camera view where the browser allows it (HTTPS or localhost).
  // Elsewhere, or if the camera cannot be opened, the phone's own camera opens as before.
  // Nothing is recorded: one frame is taken when the trader presses the button, then the
  // camera is switched off and the frame goes through sendPhoto() like any other photo.

  var camera = { stream: null, facing: 'environment', opener: null, fallbackInput: null };

  function cameraSupported() {
    return !!(window.isSecureContext && navigator.mediaDevices && navigator.mediaDevices.getUserMedia);
  }

  document.querySelectorAll('[data-camera]').forEach(function (input) {
    input.addEventListener('click', function (e) {
      if (!cameraSupported() || input.dataset.nativeOnce) {
        delete input.dataset.nativeOnce;
        return;   // the phone's own camera
      }
      e.preventDefault();
      camera.fallbackInput = input;
      openCamera(input);
    });
  });

  function openCamera(opener) {
    camera.opener = opener;
    $('photo-error').hidden = true;
    $('camera').hidden = false;
    $('camera-shutter').disabled = true;
    $('camera-hint').textContent = t('Starting the camera…');
    document.body.classList.add('camera-open');
    $('camera-close').focus();
    startStream();
  }

  function startStream() {
    stopStream();
    navigator.mediaDevices.getUserMedia({
      audio: false,
      video: { facingMode: { ideal: camera.facing }, width: { ideal: 1920 }, height: { ideal: 1080 } },
    }).then(function (stream) {
      if ($('camera').hidden) { stream.getTracks().forEach(function (tr) { tr.stop(); }); return; }
      camera.stream = stream;
      var video = $('camera-video');
      video.srcObject = stream;
      return video.play().catch(function () { /* autoplay attribute covers it */ }).then(function () {
        $('camera-shutter').disabled = false;
        $('camera-hint').textContent = t('Fill the frame with the product. Include the label if it has one.');
        return navigator.mediaDevices.enumerateDevices();
      }).then(function (devices) {
        var cams = (devices || []).filter(function (d) { return d.kind === 'videoinput'; });
        $('camera-switch').hidden = cams.length < 2;
      });
    }).catch(function () {
      // Permission refused, no camera, or the camera is in use: use the phone's own camera or file picker.
      closeCamera();
      showPhotoError(t('The camera could not be opened. Choose a photo instead.'));
      var input = camera.fallbackInput;
      if (input) { input.dataset.nativeOnce = '1'; input.click(); }
    });
  }

  function stopStream() {
    if (camera.stream) camera.stream.getTracks().forEach(function (tr) { tr.stop(); });
    camera.stream = null;
    $('camera-video').srcObject = null;
  }

  function closeCamera() {
    stopStream();
    $('camera').hidden = true;
    document.body.classList.remove('camera-open');
    if (camera.opener) camera.opener.focus();
  }

  $('camera-close').addEventListener('click', closeCamera);

  $('camera-switch').addEventListener('click', function () {
    camera.facing = camera.facing === 'environment' ? 'user' : 'environment';
    $('camera-shutter').disabled = true;
    startStream();
  });

  $('camera-shutter').addEventListener('click', function () {
    var video = $('camera-video');
    if (!video.videoWidth) return;
    var canvas = document.createElement('canvas');
    canvas.width = video.videoWidth;
    canvas.height = video.videoHeight;
    canvas.getContext('2d').drawImage(video, 0, 0, canvas.width, canvas.height);
    $('camera-shutter').disabled = true;
    canvas.toBlob(function (blob) {
      closeCamera();
      if (blob) sendPhoto(new File([blob], 'camera.jpg', { type: 'image/jpeg' }));
    }, 'image/jpeg', 0.9);
  });

  document.addEventListener('keydown', function (e) {
    if (e.key === 'Escape' && !$('camera').hidden) closeCamera();
  });

  // Switch the camera off when the tab is hidden; the trader can open it again.
  document.addEventListener('visibilitychange', function () {
    if (document.hidden && !$('camera').hidden) closeCamera();
  });

  // ---- 2. suggestions -----------------------------------------------------

  var MATCH = { High: ['chip-high', 'Good match'], Medium: ['chip-medium', 'Possible match'], Low: ['chip-low', 'Weak match'] };

  function el(tag, cls, text) {
    var node = document.createElement(tag);
    if (cls) node.className = cls;
    if (text !== undefined && text !== null) node.textContent = text;
    return node;
  }

  /** "17.01" / "1701.99" from the digits the server sends. */
  function hsShort(code) {
    if (!code) return '';
    return code.length > 4 ? code.slice(0, 4) + '.' + code.slice(4, 6) : code.slice(0, 2) + '.' + code.slice(2, 4);
  }

  /** Photo results: which HS headings the goods appear to fall under, and how many products each has. */
  function renderHeadings(data) {
    var headings = data.input_type === 'image' ? (data.hs_suggestions || []) : [];
    $('hs-found').hidden = !headings.length;
    if (!headings.length) return;

    $('hs-description').hidden = !data.normalised_description;
    $('hs-description').textContent = data.normalised_description || '';

    var list = $('hs-list');
    list.innerHTML = '';
    headings.forEach(function (h) {
      var li = el('li', 'hs-item');
      var code = el('span', 'hs-code num', t('HS heading :code', { code: hsShort(h.subheading || h.heading) }));
      li.appendChild(code);
      if (MATCH[h.label]) li.appendChild(el('span', 'chip ' + MATCH[h.label][0], t(MATCH[h.label][1])));
      li.appendChild(el('span', 'hint', h.product_count === 1 ? t('1 product') : t(':count products', { count: h.product_count })));
      if (h.reason) li.appendChild(el('span', 'hs-reason', h.reason));
      list.appendChild(li);
    });
  }

  function renderSuggestions() {
    var data = state.outcome || {};
    var results = (data.results || []).slice(0, MAX_SUGGESTIONS);

    $('query-chip').hidden = !state.query;
    $('query-text').textContent = state.query ? '“' + state.query + '”' : '';
    $('fallback-note').hidden = !(data.status === 'fallback' && results.length);
    $('fallback-text').textContent = data.message && data.status === 'fallback'
      ? t(data.message)
      : t('Smart matching is not available right now, so these are plain search results.');
    renderHeadings(data);

    var list = $('suggestion-list');
    list.innerHTML = '';
    results.forEach(function (item, i) {
      var card = el('article', 'card' + (i === 0 && item.label === 'High' ? ' selected' : ''));
      var head = el('div', 'card-head');
      var title = el('h2', 'card-title', item.name);
      head.appendChild(title);
      if (MATCH[item.label]) head.appendChild(el('span', 'chip ' + MATCH[item.label][0], t(MATCH[item.label][1])));
      card.appendChild(head);

      var facts = el('dl', 'facts');
      facts.appendChild(el('dt', null, t('HS code')));
      facts.appendChild(el('dd', 'num strong', hs(item.hs_code)));
      facts.appendChild(el('dt', null, t('Official description')));
      facts.appendChild(el('dd', null, item.official_description));
      card.appendChild(facts);

      var choose = el('button', 'btn ' + (i === 0 ? 'btn-primary' : 'btn-outline') + ' btn-sm', t('Choose'));
      choose.type = 'button';
      choose.setAttribute('aria-label', t('Choose') + ': ' + item.name);
      choose.addEventListener('click', function () {
        state.chosen = item;
        state.chosenFrom = 'suggestions';
        save();
        go('confirm');
      });
      card.appendChild(choose);
      list.appendChild(card);
    });

    var empty = !results.length;
    $('no-match').hidden = !empty;
    $('none-of-these').hidden = empty;
    if (empty) {
      $('no-match-text').textContent = data.ai_used
        ? t("We couldn't find a reliable match. Try describing the product in a different way.")
        : t("We couldn't find a match. Try another word or check the spelling.");
    }
  }

  // ---- 2c. browse by category ------------------------------------------------
  // The whole catalogue is fetched once, when Browse first opens, and kept in memory (not in
  // sessionStorage: it is the same for every trader and can be fetched again).

  var browseData = null;      // {categories: [{key, label, count}], items: [{id, name, hs_code, ..., category}]}
  var browseLoading = null;   // the pending request, so two renders share it

  function loadBrowse() {
    if (browseData) return Promise.resolve(browseData);
    if (!browseLoading) {
      browseLoading = fetch(DC.urls.browse, { headers: { 'Accept': 'application/json' }, credentials: 'same-origin' })
        .then(function (res) { if (!res.ok) throw new Error('http ' + res.status); return res.json(); })
        .then(function (data) { browseData = data; return data; })
        .finally(function () { browseLoading = null; });
    }
    return browseLoading;
  }

  function renderBrowse() {
    $('browse-back').onclick = function () { go(state.browseFrom || 'search'); };
    var ready = !!browseData;
    $('browse-status').hidden = ready;
    $('browse-error').hidden = true;
    if (!ready) {
      $('category-list').hidden = true;
      $('browse-category').hidden = true;
      $('browse-matches').hidden = true;
      loadBrowse()
        .then(function () { if (currentScreen() === 'browse') renderBrowse(); })
        .catch(function () {
          $('browse-status').hidden = true;
          $('browse-error').hidden = false;
        });
      return;
    }
    drawBrowse();
  }

  /** One product as a tappable row: name, HS code, and the arrow. */
  function productRow(item, showCategory) {
    var row = el('button', 'product-row');
    row.type = 'button';
    var text = el('span', 'product-text');
    text.appendChild(el('span', 'product-name', item.name));
    var meta = 'HS ' + hs(item.hs_code);
    if (showCategory) meta += ' · ' + categoryLabel(item.category);
    text.appendChild(el('span', 'product-meta num', meta));
    row.appendChild(text);
    row.appendChild(el('span', 'product-arrow', '›')).setAttribute('aria-hidden', 'true');
    row.setAttribute('aria-label', t('Choose') + ': ' + item.name);
    row.addEventListener('click', function () {
      state.chosen = item;
      state.chosenFrom = 'browse';
      save();
      go('confirm');
    });
    return row;
  }

  function categoryLabel(key) {
    var found = browseData.categories.filter(function (c) { return c.key === key; })[0];
    return found ? found.label : key;
  }

  function drawBrowse() {
    var filter = $('browse-filter').value.trim().toLowerCase();
    var category = state.browseCategory;
    var groups = $('category-list');
    var inCategory = $('browse-category');
    var matches = $('browse-matches');

    groups.hidden = !!(filter || category);
    inCategory.hidden = !(category && !filter);
    matches.hidden = !filter;

    if (filter) {
      // Typing searches every group by name and HS code.
      var words = filter.replace(/\./g, '');
      var found = browseData.items.filter(function (item) {
        return item.name.toLowerCase().indexOf(filter) >= 0 || item.hs_code.indexOf(words) === 0;
      });
      var list = $('match-list');
      list.innerHTML = '';
      found.forEach(function (item) { list.appendChild(productRow(item, true)); });
      $('match-count').textContent = !found.length ? t('No product matches. Try a shorter word.')
        : found.length === 1 ? t('1 product matches') : t(':count products match', { count: found.length });
      return;
    }

    if (category) {
      $('browse-category-title').textContent = categoryLabel(category);
      var products = $('product-list');
      products.innerHTML = '';
      browseData.items.filter(function (item) { return item.category === category; })
        .forEach(function (item) { products.appendChild(productRow(item, false)); });
      return;
    }

    groups.innerHTML = '';
    browseData.categories.forEach(function (c) {
      var card = el('button', 'category-card');
      card.type = 'button';
      card.appendChild(el('span', 'category-name', c.label));
      card.appendChild(el('span', 'category-count', c.count === 1 ? t('1 product') : t(':count products', { count: c.count })));
      card.addEventListener('click', function () {
        state.browseCategory = c.key;
        save();
        drawBrowse();
        $('browse-category-title').focus();
        window.scrollTo(0, 0);
      });
      groups.appendChild(card);
    });
  }

  $('browse-filter').addEventListener('input', function () { if (browseData) drawBrowse(); });

  $('browse-groups').addEventListener('click', function () {
    state.browseCategory = null;
    save();
    drawBrowse();
  });

  $('browse-retry').addEventListener('click', renderBrowse);

  // ---- 2b. clarify ---------------------------------------------------------

  function renderClarify() {
    var box = $('clarify-questions');
    box.innerHTML = '';
    (state.outcome.clarification_questions || []).forEach(function (question, i) {
      var field = el('div', 'field');
      field.appendChild(el('p', 'strong', question));
      var label = el('label', null, t('Your answer'));
      label.htmlFor = 'answer-' + i;
      var input = el('input', 'input');
      input.id = 'answer-' + i;
      input.maxLength = 300;
      input.dataset.question = question;
      input.autocomplete = 'off';
      field.appendChild(label);
      field.appendChild(input);
      box.appendChild(field);
    });
  }

  $('clarify-form').addEventListener('submit', function (e) {
    e.preventDefault();
    var answers = [];
    var missing = null;
    $('clarify-questions').querySelectorAll('input').forEach(function (input) {
      var value = input.value.trim();
      input.classList.toggle('invalid', !value);
      if (!value && !missing) missing = input;
      answers.push({ question: input.dataset.question, answer: value });
    });
    if (missing) { missing.focus(); return; }
    clarify(answers);
  });

  function clarify(answers) {
    var button = $('clarify-btn');
    busy(button, t('Please wait…'));
    api(DC.urls.clarify, { analysis_id: state.outcome.analysis_id, answers: answers }, function () { clarify(answers); })
      .then(function (res) {
        if (res.status === 422) {
          showNotice(t('Something went wrong. Please try again.'), t('Start again'), function () { go('search'); });
          return;
        }
        state.answers = state.answers.concat(answers);
        outcome(res.data);
      })
      .catch(function () { /* notice already shown */ })
      .finally(function () { idle(button); });
  }

  // ---- 3. confirm ----------------------------------------------------------

  function renderConfirm() {
    var item = state.chosen;
    $('confirm-name').textContent = item.name;
    $('confirm-hs').textContent = hs(item.hs_code);
    $('confirm-desc').textContent = item.official_description;

    var list = $('confirm-answer-list');
    list.innerHTML = '';
    state.answers.forEach(function (a) {
      var row = el('div', 'stack');
      row.appendChild(el('span', 'muted', a.question));
      row.appendChild(el('span', 'strong', a.answer));
      list.appendChild(row);
    });
    $('confirm-answers').hidden = !state.answers.length;
  }

  $('confirm-yes').addEventListener('click', confirmProduct);

  function confirmProduct() {
    var button = $('confirm-yes');
    var body = { catalogue_item_id: state.chosen.id };
    if (state.outcome && state.outcome.analysis_id) body.ai_product_analysis_id = state.outcome.analysis_id;

    busy(button, t('Please wait…'));
    api(DC.urls.selection, body, confirmProduct)
      .then(function (res) {
        if (res.status === 422) {
          showNotice(firstError(res.data, 'catalogue_item_id') || firstError(res.data, 'ai_product_analysis_id')
            || t('Something went wrong. Please try again.'), t('Start again'), function () { go('search'); });
          return;
        }
        if (!state.selection || state.selection.selected.id !== res.data.selected.id) {
          state.form.quantity = '';
        }
        state.selection = res.data;
        save();
        go('details');
      })
      .catch(function () { /* notice already shown */ })
      .finally(function () { idle(button); });
  }

  // ---- 4. trade details ----------------------------------------------------

  /** One route per country across the border, for the country list. */
  function farCountries(dir) {
    var seen = {};
    return routesFor(dir).filter(function (r) {
      var iso2 = farSide(r, dir).iso2;
      if (seen[iso2]) return false;
      seen[iso2] = true;
      return true;
    });
  }

  function fillRoutes(country, routeId) {
    var dir = direction();
    var select = $('f-route');
    select.innerHTML = '';
    routesFor(dir).filter(function (r) { return farSide(r, dir).iso2 === country; }).forEach(function (r) {
      var option = el('option', null, r.border_post);
      option.value = r.id;
      select.appendChild(option);
    });
    if (routeId) select.value = String(routeId);
  }

  function renderDetails() {
    var sel = state.selection;
    var form = state.form || {};
    var dir = direction();
    $('details-product').textContent = sel.selected.name + ' · HS ' + hs(sel.selected.hs_code);
    $('details-error').hidden = true;
    clearFieldErrors();

    var routes = routesFor(dir);
    $('route-title').textContent = dir === 'import' ? t('Where are the goods coming from?') : t('Where are the goods going?');
    $('f-country-label').textContent = dir === 'import' ? t('Country the goods come from') : t('Country the goods go to');
    $('from-line').textContent = !routes.length ? ''
      : dir === 'import' ? t('Going to: :country', { country: homeSide(routes[0], dir).name })
        : t('Going from: :country', { country: homeSide(routes[0], dir).name });

    var country = $('f-country');
    country.innerHTML = '';
    farCountries(dir).forEach(function (r) {
      var option = el('option', null, farSide(r, dir).name);
      option.value = farSide(r, dir).iso2;
      country.appendChild(option);
    });
    var chosenRoute = routes.filter(function (r) { return String(r.id) === String(form.trade_route_id); })[0] || routes[0];
    if (chosenRoute) country.value = farSide(chosenRoute, dir).iso2;
    fillRoutes(country.value, chosenRoute && chosenRoute.id);

    $('f-value').value = form.declared_value || '';
    if (form.currency && DC.currencies.indexOf(form.currency) >= 0) $('f-currency').value = form.currency;

    // The inputs this direction's rules need (imports on CIF ask for freight and insurance).
    var inputs = (sel.directions && sel.directions[dir]) || sel;
    var optional = inputs.optional_inputs || [];
    $('freight-field').hidden = optional.indexOf('freight') < 0;
    $('insurance-field').hidden = optional.indexOf('insurance') < 0;
    $('cost-fields').hidden = !optional.length;
    $('f-freight').value = form.freight || '';
    $('f-insurance').value = form.insurance || '';

    var quantity = inputs.required_inputs && inputs.required_inputs.quantity;
    $('quantity-field').hidden = !quantity;
    if (quantity) {
      $('quantity-unit').textContent = t(quantity.unit);
      $('h-quantity').textContent = t('Amount in :unit_label', { unit_label: unitLabel(quantity.unit) });
      $('f-quantity').value = form.quantity || '';
    }
  }

  $('f-country').addEventListener('change', function () { fillRoutes(this.value); });

  function clearFieldErrors() {
    document.querySelectorAll('#details-form [data-field]').forEach(function (f) { f.classList.remove('invalid'); });
    document.querySelectorAll('#details-form .field-error').forEach(function (p) { p.hidden = true; p.textContent = ''; });
    document.querySelectorAll('#details-form [aria-invalid]').forEach(function (i) { i.removeAttribute('aria-invalid'); });
  }

  /** "10,000.50 " → "10000.50": commas are thousands separators in Zambia. */
  function number(value) {
    return String(value || '').replace(/[\s,]/g, '');
  }

  function collect() {
    var sel = state.selection;
    var body = {
      catalogue_item_id: sel.selected.id,
      trade_route_id: $('f-route').value,
      declared_value: number($('f-value').value),
      currency: $('f-currency').value,
    };
    if (!$('freight-field').hidden && number($('f-freight').value) !== '') body.freight = number($('f-freight').value);
    if (!$('insurance-field').hidden && number($('f-insurance').value) !== '') body.insurance = number($('f-insurance').value);
    if (!$('quantity-field').hidden) body.quantity = number($('f-quantity').value);

    state.form = {
      trade_route_id: body.trade_route_id,
      declared_value: $('f-value').value,
      currency: body.currency,
      freight: $('f-freight').value,
      insurance: $('f-insurance').value,
      quantity: $('f-quantity').value,
    };
    save();
    return body;
  }

  $('details-form').addEventListener('submit', function (e) {
    e.preventDefault();
    estimate(collect());
  });

  function estimate(body) {
    var button = $('estimate-btn');
    clearFieldErrors();
    $('details-error').hidden = true;
    busy(button, t('Working out your charges…'));

    api(DC.urls.estimates, body, function () { estimate(body); })
      .then(function (res) {
        if (res.status === 201 && res.data.estimate_id) {
          window.location.href = '/estimates/' + encodeURIComponent(res.data.estimate_id);
          return;
        }
        if (res.status === 422) {
          showFieldErrors(res.data.errors || {});
          return;
        }
        showNotice(t('Something went wrong. Please try again.'), t('Try again'), function () { estimate(body); });
      })
      .catch(function () { /* notice already shown */ })
      .finally(function () { idle(button); });
  }

  function showFieldErrors(errors) {
    if (errors.catalogue_item_id) {
      $('details-error-text').textContent = t('Please choose and confirm a product first.');
      $('details-error').hidden = false;
      $('details-error').scrollIntoView({ block: 'nearest' });
      return;
    }

    var firstInput = null;
    Object.keys(errors).forEach(function (field) {
      var message = $('e-' + field);
      var wrapper = document.querySelector('#details-form [data-field="' + field + '"]');
      if (!message || !wrapper) return;
      message.textContent = errors[field][0];
      message.hidden = false;
      wrapper.classList.add('invalid');
      var input = wrapper.querySelector('input, select');
      if (input) {
        input.setAttribute('aria-invalid', 'true');
        firstInput = firstInput || input;
      }
    });

    $('details-error-text').textContent = t('Some details need fixing. Check the boxes marked in red.');
    $('details-error').hidden = false;
    if (firstInput) firstInput.focus();
  }

  // ---- start ---------------------------------------------------------------

  render(currentScreen(), true);
})();
