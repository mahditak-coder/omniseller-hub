(function () {
  var STORAGE_KEY = 'oshSel:osh-pricing';
  var form = document.getElementById('osh-bulk-price');
  var counter = document.getElementById('osh-selection-count');
  var boxes = Array.from(document.querySelectorAll('input[name="products[]"][form="osh-bulk-price"]'));
  var selected = new Set();
  try {
    selected = new Set((JSON.parse(sessionStorage.getItem(STORAGE_KEY) || '[]')).map(String));
  } catch (error) {
    selected = new Set();
  }
  function persist() {
    try {
      sessionStorage.setItem(STORAGE_KEY, JSON.stringify(Array.from(selected)));
    } catch (error) {
      /* storage can be unavailable in private mode */
    }
    if (counter) counter.textContent = selected.size + ' مورد انتخاب شده';
  }
  boxes.forEach(function (box) {
    if (selected.has(box.value)) box.checked = true;
    box.addEventListener('change', function () {
      if (box.checked) selected.add(box.value); else selected.delete(box.value);
      persist();
    });
  });
  persist();
  document.querySelectorAll('[data-osh-select-all]').forEach(function (master) {
    master.addEventListener('change', function () {
      boxes.forEach(function (box) {
        box.checked = master.checked;
        if (master.checked) selected.add(box.value); else selected.delete(box.value);
      });
      persist();
    });
  });
  document.querySelectorAll('[data-osh-clear-selection]').forEach(function (button) {
    button.addEventListener('click', function () {
      selected.clear();
      persist();
      document.querySelectorAll('input[name="products[]"]').forEach(function (box) { box.checked = false; });
    });
  });
  // Selections from earlier catalog pages are not in the DOM: inject them on submit.
  window.oshPrepareBulkSelection = function () {
    if (!form) return 0;
    form.querySelectorAll('input[data-osh-injected]').forEach(function (input) { input.remove(); });
    var inDom = new Set(Array.from(document.querySelectorAll('input[name="products[]"]')).map(function (box) { return box.value; }));
    var added = 0;
    selected.forEach(function (value) {
      if (inDom.has(value)) return;
      var input = document.createElement('input');
      input.type = 'hidden';
      input.name = 'products[]';
      input.value = value;
      input.setAttribute('data-osh-injected', '1');
      form.appendChild(input);
      added++;
    });
    return added;
  };
  if (form) form.addEventListener('submit', window.oshPrepareBulkSelection);

  // Searchable product pickers. When the select announces bounded server
  // search, query the AJAX endpoint (never the whole catalog) and keep the
  // already-selected options so an edit does not drop choices.
  document.querySelectorAll('[data-osh-filter-select]').forEach(function (input) {
    var select = document.getElementById(input.getAttribute('data-osh-filter-select'));
    if (!select) return;
    var ajaxReady = select.getAttribute('data-osh-ajax-search') === '1' && window.OSH_AJAX && window.OSH_AJAX.url && window.OSH_AJAX.product_nonce;
    var options = Array.from(select.options).map(function (option) {
      return { option: option, text: (option.textContent || '').toLowerCase() };
    });
    if (!ajaxReady) {
      input.addEventListener('input', function () {
        var query = input.value.trim().toLowerCase();
        var firstVisible = null;
        options.forEach(function (entry) {
          entry.option.hidden = query !== '' && entry.text.indexOf(query) === -1;
          if (!entry.option.hidden && firstVisible === null) firstVisible = entry.option;
        });
        if (select.selectedOptions.length === 0 && firstVisible) firstVisible.selected = true;
      });
      return;
    }
    var multiple = select.multiple;
    var selectedValues = new Map();
    Array.from(select.options).forEach(function (option) {
      if (option.selected) selectedValues.set(option.value, option.textContent || '');
    });
    select.addEventListener('change', function () {
      Array.from(select.options).forEach(function (option) {
        if (option.selected) selectedValues.set(option.value, option.textContent || '');
        else if (!multiple) selectedValues.delete(option.value);
      });
    });
    var timer = null;
    var requestSeq = 0;
    function render(rows) {
      var merged = new Map(selectedValues);
      rows.forEach(function (row) { merged.set(String(row.id), String(row.name)); });
      var current = select.value;
      select.innerHTML = '';
      merged.forEach(function (label, value) {
        var option = document.createElement('option');
        option.value = value;
        option.textContent = label;
        select.appendChild(option);
      });
      Array.from(select.options).forEach(function (option) {
        option.selected = selectedValues.has(option.value) || (!multiple && option.value === current);
      });
      if (!multiple && !select.value && select.options.length) select.options[0].selected = true;
    }
    input.addEventListener('input', function () {
      var query = input.value.trim();
      window.clearTimeout(timer);
      timer = window.setTimeout(function () {
        var seq = ++requestSeq;
        var url = window.OSH_AJAX.url + '?action=osh_product_search&nonce=' + encodeURIComponent(window.OSH_AJAX.product_nonce) + '&status=' + encodeURIComponent(select.getAttribute('data-osh-ajax-status') || 'publish') + '&term=' + encodeURIComponent(query);
        window.fetch(url, { credentials: 'same-origin' })
          .then(function (response) { return response.json(); })
          .then(function (payload) {
            if (seq !== requestSeq || !payload || !payload.success || !payload.data) return;
            render(payload.data.products || []);
          })
          .catch(function () { /* keep current bounded options on network failure */ });
      }, 250);
    });
  });

  // Compact report tabs; without JavaScript every panel stays visible.
  var tabButtons = Array.from(document.querySelectorAll('[data-osh-tabs] [data-osh-tab]'));
  if (tabButtons.length) {
    var main = document.querySelector('.osh-main');
    if (main) main.classList.add('osh-tabs-ready');
    tabButtons.forEach(function (button) {
      button.addEventListener('click', function () {
        tabButtons.forEach(function (other) { other.classList.toggle('is-active', other === button); });
        document.querySelectorAll('[data-osh-panel]').forEach(function (panel) {
          panel.classList.toggle('is-active', panel.getAttribute('data-osh-panel') === button.getAttribute('data-osh-tab'));
        });
      });
    });
  }

  // Three-step campaign form; fieldset navigation keeps the form intact.
  document.querySelectorAll('form.osh-wizard').forEach(function (wizard) {
    var steps = Array.from(wizard.querySelectorAll('.osh-wizard-step'));
    var indicators = Array.from(wizard.querySelectorAll('[data-osh-step]'));
    if (steps.length < 2) return;
    wizard.classList.add('is-ready');
    function show(index) {
      index = Math.max(0, Math.min(steps.length - 1, index));
      steps.forEach(function (step, position) { step.classList.toggle('is-active', position === index); });
      indicators.forEach(function (indicator, position) { indicator.classList.toggle('is-active', position === index); });
      steps.forEach(function (step, position) {
        step.querySelectorAll('[data-osh-req]').forEach(function (field) { field.required = position === index; });
      });
      var current = steps[index].querySelector('input, select, textarea');
      if (current) current.focus({ preventScroll: true });
    }
    wizard.addEventListener('click', function (event) {
      var next = event.target.closest('[data-osh-wizard-next]');
      var back = event.target.closest('[data-osh-wizard-back]');
      var jump = event.target.closest('[data-osh-step]');
      var current = steps.findIndex(function (step) { return step.classList.contains('is-active'); });
      if (next) show(current + 1);
      if (back) show(current - 1);
      if (jump) show(parseInt(jump.getAttribute('data-osh-step'), 10) - 1);
    });
    show(0);
  });

  // Product media picker: chooses a library attachment and fills the hidden id.
  document.querySelectorAll('[data-osh-media-picker]').forEach(function (button) {
    button.addEventListener('click', function (event) {
      event.preventDefault();
      var target = document.getElementById(button.getAttribute('data-osh-media-picker'));
      if (!target) return;
      if (!window.wp || !window.wp.media) {
        var typed = window.prompt('شناسه فایل در کتابخانه رسانه را وارد کن:');
        if (typed && /^\d+$/.test(typed)) target.value = typed;
        return;
      }
      var kind = button.getAttribute('data-osh-kind') === 'video' ? 'video' : 'image';
      var frame = window.wp.media({ title: kind === 'video' ? 'انتخاب ویدیو' : 'انتخاب عکس', library: { type: kind }, multiple: false });
      frame.on('select', function () {
        var attachment = frame.state().get('selection').first().toJSON();
        if (!attachment || !attachment.id) return;
        target.value = String(attachment.id);
        var previewId = button.getAttribute('data-osh-preview');
        var preview = previewId ? document.getElementById(previewId) : null;
        if (preview && (attachment.url || attachment.sizes)) {
          preview.src = (attachment.sizes && attachment.sizes.large && attachment.sizes.large.url) || attachment.url || '';
          preview.hidden = !preview.src;
        }
      });
      frame.open();
    });
  });

  var cfg = window.OSH_AJAX;
  if (!cfg) return;
  var row = document.querySelector('tr[data-batch]');
  if (!row) return;
  async function refresh() {
    try {
      var res = await fetch(cfg.url, {
        method: 'POST',
        credentials: 'same-origin',
        headers: { 'Content-Type': 'application/x-www-form-urlencoded' },
        body: new URLSearchParams({ action: 'osh_batch_status', nonce: cfg.nonce })
      });
      var json = await res.json();
      if (!json.success) return;
      json.data.batches.forEach(function (batch) {
        var target = document.querySelector('tr[data-batch="' + batch.id + '"]');
        if (!target) return;
        var status = target.querySelector('[data-batch-status]');
        if (status) status.textContent = batch.status;
        var bar = target.querySelector('[data-batch-progress] span');
        if (bar) bar.style.width = batch.progress + '%';
        var counts = target.querySelector('[data-batch-counts]');
        if (counts) counts.textContent = batch.success + ' موفق · ' + batch.failed + ' ناموفق · ' + batch.total + ' کل';
      });
      var stamp = document.getElementById('osh-live-stamp');
      if (stamp) stamp.textContent = json.data.time;
    } catch (error) {
      /* silent: the page still works without live updates */
    }
  }
  refresh();
  setInterval(refresh, 5000);
})();

(function () {
  var main = document.querySelector('.osh-main');
  if (!main) return;
  var panels = Array.from(main.querySelectorAll('.osh-panel')).filter(function (panel) {
    return panel.firstElementChild && panel.firstElementChild.tagName === 'H2';
  });
  if (!panels.length) return;
  var page = '';
  try {
    page = new URLSearchParams(window.location.search).get('page') || '';
  } catch (error) {
    page = '';
  }
  var store = {};
  try {
    store = JSON.parse(localStorage.getItem('oshCollapse') || '{}') || {};
  } catch (error) {
    store = {};
  }
  function keyFor(panel) {
    var text = (panel.firstElementChild.textContent || '').replace(/\s+/g, ' ').trim().slice(0, 80);
    return page + '|' + text;
  }
  function save() {
    try {
      localStorage.setItem('oshCollapse', JSON.stringify(store));
    } catch (error) {
    }
  }
  panels.forEach(function (panel) {
    var head = panel.firstElementChild;
    var key = keyFor(panel);
    panel.classList.add('is-collapsible');
    head.setAttribute('role', 'button');
    head.setAttribute('tabindex', '0');
    var collapsed = store[key] === 1;
    panel.classList.toggle('is-collapsed', collapsed);
    head.setAttribute('aria-expanded', collapsed ? 'false' : 'true');
    function toggle() {
      var next = !panel.classList.contains('is-collapsed');
      panel.classList.toggle('is-collapsed', next);
      head.setAttribute('aria-expanded', next ? 'false' : 'true');
      store[key] = next ? 1 : 0;
      save();
    }
    head.addEventListener('click', toggle);
    head.addEventListener('keydown', function (event) {
      if (event.key === 'Enter' || event.key === ' ' || event.key === 'Spacebar') {
        if (event.key === ' ' || event.key === 'Spacebar') event.preventDefault();
        toggle();
      }
    });
  });
  var tools = document.querySelector('[data-osh-collapse-tools]');
  if (tools) tools.hidden = false;
  function setAll(collapsed) {
    panels.forEach(function (panel) {
      var head = panel.firstElementChild;
      panel.classList.toggle('is-collapsed', collapsed);
      head.setAttribute('aria-expanded', collapsed ? 'false' : 'true');
      store[keyFor(panel)] = collapsed ? 1 : 0;
    });
    save();
  }
  document.querySelectorAll('[data-osh-collapse-all]').forEach(function (button) {
    button.addEventListener('click', function () {
      setAll(true);
    });
  });
  document.querySelectorAll('[data-osh-expand-all]').forEach(function (button) {
    button.addEventListener('click', function () {
      setAll(false);
    });
  });
})();

(function () {
  document.querySelectorAll('.osh-table').forEach(function (table) {
    var headers = Array.from(table.querySelectorAll('thead th')).map(function (cell) {
      return (cell.textContent || '').replace(/\s+/g, ' ').trim();
    });
    if (!headers.length) return;
    table.querySelectorAll('tbody tr').forEach(function (row) {
      if (row.querySelector('td[colspan]')) return;
      Array.from(row.children).forEach(function (cell, index) {
        if (cell.tagName !== 'TD') return;
        if (headers[index]) cell.setAttribute('data-label', headers[index]);
        else cell.removeAttribute('data-label');
      });
    });
  });
})();
