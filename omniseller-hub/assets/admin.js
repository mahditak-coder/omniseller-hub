/* Theme preference (light/dark), with system default when nothing is saved. */
(function () {
  var root = document.documentElement;
  var KEY = 'oshTheme';
  var buttons = Array.from(document.querySelectorAll('[data-osh-theme-toggle]'));
  if (!buttons.length) return;
  var media = window.matchMedia ? window.matchMedia('(prefers-color-scheme: dark)') : null;
  function saved() {
    try {
      var value = localStorage.getItem(KEY);
      return value === 'dark' || value === 'light' ? value : '';
    } catch (error) {
      return '';
    }
  }
  function resolved() {
    var explicit = saved();
    if (explicit) return explicit;
    return media && media.matches ? 'dark' : 'light';
  }
  function apply(theme) {
    if (theme === 'dark' || theme === 'light') root.setAttribute('data-osh-theme', theme);
    var isDark = theme === 'dark';
    buttons.forEach(function (button) {
      button.setAttribute('aria-pressed', isDark ? 'true' : 'false');
      var l10n = window.OSH_L10N || {};
      button.textContent = isDark ? (l10n.light || 'Light') : (l10n.dark || 'Dark');
    });
  }
  apply(resolved());
  buttons.forEach(function (button) {
    button.addEventListener('click', function () {
      var next = resolved() === 'dark' ? 'light' : 'dark';
      try {
        localStorage.setItem(KEY, next);
      } catch (error) {
        /* storage can be unavailable in private mode */
      }
      apply(next);
    });
  });
})();

/* Confirmation prompts without inline event handlers. */
(function () {
  document.querySelectorAll('[data-osh-confirm]').forEach(function (element) {
    var l10n = window.OSH_L10N || {};
    var message = element.getAttribute('data-osh-confirm') || l10n.confirmDefault || 'Continue?';
    function ask(event) {
      if (window.confirm(message)) return;
      event.preventDefault();
      event.stopImmediatePropagation();
    }
    if (element.tagName === 'FORM') element.addEventListener('submit', ask);
    else element.addEventListener('click', ask);
  });
})();

/* Loading feedback for every admin form (the clicked submit button stays enabled so its name/value is sent). */
(function () {
  document.querySelectorAll('.osh-main form').forEach(function (form) {
    form.addEventListener('submit', function (event) {
      if (form.getAttribute('data-osh-submitting') === '1') {
        event.preventDefault();
        return;
      }
      form.setAttribute('data-osh-submitting', '1');
      form.setAttribute('aria-busy', 'true');
      var submitter = event.submitter || form.querySelector('button:not([type="button"])');
      form.querySelectorAll('button[type="submit"]').forEach(function (button) {
        if (submitter && button !== submitter) button.disabled = true;
      });
      if (submitter) {
        submitter.classList.add('is-loading');
        var spinner = document.createElement('span');
        spinner.className = 'osh-spinner';
        spinner.setAttribute('aria-hidden', 'true');
        submitter.appendChild(spinner);
      }
    });
  });
})();

/* Guide search (moved out of inline template script). */
(function () {
  var input = document.querySelector('[data-osh-guide-search]');
  if (!input) return;
  var items = Array.from(document.querySelectorAll('.osh-guide-item'));
  var empty = document.getElementById('osh-empty');
  function filter() {
    var query = input.value.trim().toLowerCase();
    var shown = 0;
    items.forEach(function (item) {
      var haystack = (item.getAttribute('data-tags') || '').toLowerCase();
      var match = !query || haystack.indexOf(query) !== -1;
      item.hidden = !match;
      if (match) shown++;
    });
    if (empty) empty.hidden = shown > 0;
    input.setAttribute('aria-expanded', shown > 0 ? 'true' : 'false');
  }
  input.addEventListener('input', filter);
  filter();
})();

(function () {
  var STORAGE_KEY = 'oshSel:osh-pricing';
  var form = document.getElementById('osh-bulk-price');
  var counter = document.getElementById('osh-selection-count');
  var boxes = Array.from(document.querySelectorAll('input[name="products[]"][form="osh-bulk-price"]'));
  var selected = new Set();
  try {
    if (new URLSearchParams(window.location.search).get('selection_cleared') === '1') {
      sessionStorage.removeItem(STORAGE_KEY);
    }
    selected = new Set((JSON.parse(sessionStorage.getItem(STORAGE_KEY) || '[]')).map(String));
  } catch (error) {
    selected = new Set();
  }
  // Server-rendered preview state wins for the initial selection on this page.
  boxes.forEach(function (box) {
    if (box.checked) selected.add(box.value);
  });
  function persist() {
    try {
      sessionStorage.setItem(STORAGE_KEY, JSON.stringify(Array.from(selected)));
    } catch (error) {
      /* storage can be unavailable in private mode */
    }
    var l10n = window.OSH_L10N || {};
    if (counter) counter.textContent = (l10n.selected || '%d selected').replace('%d', String(selected.size));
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
      document.querySelectorAll('input[name="products[]"][form="osh-bulk-price"]').forEach(function (box) { box.checked = false; });
    });
  });
  // Selections from earlier catalog pages are not in the DOM: inject them on submit.
  window.oshPrepareBulkSelection = function () {
    if (!form) return 0;
    form.querySelectorAll('input[data-osh-injected]').forEach(function (input) { input.remove(); });
    var inDom = new Set(Array.from(document.querySelectorAll('input[name="products[]"][form="osh-bulk-price"]')).map(function (box) { return box.value; }));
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

  // Step 2 preview: every eligible row is selected by default and can be
  // narrowed per product. Step 3 applies only the checked keys.
  var preview = document.querySelector('[data-osh-price-preview]');
  var previewBoxes = Array.from(document.querySelectorAll('[data-osh-preview-key]'));
  var previewCount = document.querySelector('[data-osh-preview-count]');
  var previewMaster = document.querySelector('[data-osh-preview-select-all]');
  var applyButton = document.querySelector('[data-osh-price-apply]');
  function updatePreviewCount() {
    var enabled = previewBoxes.filter(function (box) { return !box.disabled; });
    var checked = enabled.filter(function (box) { return box.checked; }).length;
    if (previewCount) {
      var label = previewCount.getAttribute('data-osh-label') || '%d selected';
      previewCount.textContent = label.replace('%d', String(checked));
    }
    if (previewMaster) {
      previewMaster.checked = enabled.length > 0 && checked === enabled.length;
      previewMaster.indeterminate = checked > 0 && checked < enabled.length;
    }
  }
  previewBoxes.forEach(function (box) {
    box.addEventListener('change', updatePreviewCount);
  });
  if (previewMaster) {
    previewMaster.addEventListener('change', function () {
      previewBoxes.forEach(function (box) {
        if (!box.disabled) box.checked = previewMaster.checked;
      });
      updatePreviewCount();
    });
  }
  updatePreviewCount();
  function invalidatePreview() {
    if (!preview) return;
    preview.classList.add('is-stale');
    preview.setAttribute('data-osh-stale', '1');
    var warning = preview.querySelector('[data-osh-price-stale]');
    if (warning) warning.hidden = false;
    if (applyButton) applyButton.disabled = true;
  }
  if (form) {
    form.querySelectorAll('select, input:not([type="hidden"]):not([type="submit"]):not([type="button"])').forEach(function (field) {
      field.addEventListener('change', invalidatePreview);
      if (field.tagName === 'SELECT' || field.type === 'number' || field.type === 'text' || field.type === 'search') {
        field.addEventListener('input', invalidatePreview);
      }
    });
  }
  boxes.forEach(function (box) {
    box.addEventListener('change', invalidatePreview);
  });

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
    var variationSelect = select.id === 'osh-campaign-products' ? document.querySelector('[data-osh-variations-for="osh-campaign-products"]') : null;
    var selectedVariations = new Map();
    if (variationSelect) {
      Array.from(variationSelect.options).forEach(function (option) {
        if (option.selected) selectedVariations.set(option.value, option.textContent || '');
      });
    }
    select.addEventListener('change', function () {
      Array.from(select.options).forEach(function (option) {
        if (option.selected) selectedValues.set(option.value, option.textContent || '');
        else if (!multiple) selectedValues.delete(option.value);
      });
    });
    var status = document.createElement('span');
    status.className = 'osh-picker-status';
    status.setAttribute('role', 'status');
    status.setAttribute('aria-live', 'polite');
    input.insertAdjacentElement('afterend', status);
    function setStatus(kind, message) {
      status.className = 'osh-picker-status' + (kind ? ' is-' + kind : '');
      status.textContent = '';
      if (kind === 'loading') {
        status.setAttribute('aria-busy', 'true');
        var skeleton = document.createElement('span');
        skeleton.className = 'osh-skeleton osh-picker-skeleton';
        skeleton.setAttribute('aria-hidden', 'true');
        status.appendChild(skeleton);
        var label = document.createElement('span');
        var l10n = window.OSH_L10N || {};
        label.textContent = l10n.searching || 'Searching…';
        status.appendChild(label);
      } else {
        status.removeAttribute('aria-busy');
        if (message) status.textContent = message;
      }
    }
    var timer = null;
    var requestSeq = 0;
    function render(rows) {
      if (!rows.length) {
        // Keep the current option list visible when a search has no match.
        return;
      }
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
      if (variationSelect) {
        var variationMap = new Map(selectedVariations);
        rows.forEach(function (row) {
          (row.variations || []).forEach(function (variation) {
            variationMap.set(String(variation.pair || (row.id + ':' + variation.id)), String(variation.label || ''));
          });
        });
        variationSelect.innerHTML = '';
        variationMap.forEach(function (label, value) {
          var option = document.createElement('option');
          option.value = value;
          option.textContent = label;
          if (selectedVariations.has(value)) option.selected = true;
          variationSelect.appendChild(option);
        });
      }
    }
    input.addEventListener('input', function () {
      var query = input.value.trim();
      window.clearTimeout(timer);
      if (query === '') {
        requestSeq++;
        select.removeAttribute('aria-busy');
        setStatus('', '');
        return;
      }
      setStatus('loading');
      select.setAttribute('aria-busy', 'true');
      timer = window.setTimeout(function () {
        var seq = ++requestSeq;
        var url = window.OSH_AJAX.url + '?action=osh_product_search&nonce=' + encodeURIComponent(window.OSH_AJAX.product_nonce) + '&status=' + encodeURIComponent(select.getAttribute('data-osh-ajax-status') || 'publish') + '&term=' + encodeURIComponent(query);
        window.fetch(url, { credentials: 'same-origin' })
          .then(function (response) {
            if (!response.ok) throw new Error('http');
            return response.json();
          })
          .then(function (payload) {
            if (seq !== requestSeq) return;
            if (!payload || !payload.success || !payload.data) throw new Error('payload');
            var rows = payload.data.products || [];
            render(rows);
            var l10n = window.OSH_L10N || {};
            setStatus('success', rows.length ? (l10n.searchFound || '%d products found.').replace('%d', String(rows.length)) : (l10n.searchEmpty || 'No products found; current options were kept.'));
          })
          .catch(function () {
            if (seq !== requestSeq) return;
            var l10n = window.OSH_L10N || {};
            setStatus('error', l10n.searchError || 'Search failed; current options were kept.');
          })
          .then(function () {
            if (seq === requestSeq) select.removeAttribute('aria-busy');
          });
      }, 250);
    });
  });

  // Compact report tabs with ARIA tab semantics; without JavaScript every panel stays visible.
  var tabButtons = Array.from(document.querySelectorAll('[data-osh-tabs] [data-osh-tab]'));
  if (tabButtons.length) {
    var main = document.querySelector('.osh-main');
    if (main) main.classList.add('osh-tabs-ready');
    var activateTab = function (button, focus) {
      tabButtons.forEach(function (other) {
        var isActive = other === button;
        other.classList.toggle('is-active', isActive);
        other.setAttribute('aria-selected', isActive ? 'true' : 'false');
        other.setAttribute('tabindex', isActive ? '0' : '-1');
      });
      document.querySelectorAll('[data-osh-panel]').forEach(function (panel) {
        panel.classList.toggle('is-active', panel.getAttribute('data-osh-panel') === button.getAttribute('data-osh-tab'));
      });
      if (focus) button.focus();
    };
    tabButtons.forEach(function (button, index) {
      button.addEventListener('click', function () { activateTab(button, false); });
      button.addEventListener('keydown', function (event) {
        var nextIndex = null;
        if (event.key === 'ArrowRight' || event.key === 'ArrowLeft') {
          var step = event.key === 'ArrowRight' ? 1 : -1;
          nextIndex = (index + step + tabButtons.length) % tabButtons.length;
        } else if (event.key === 'Home') {
          nextIndex = 0;
        } else if (event.key === 'End') {
          nextIndex = tabButtons.length - 1;
        }
        if (nextIndex !== null) {
          event.preventDefault();
          activateTab(tabButtons[nextIndex], true);
        }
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
      if (next) {
        var step = steps[current];
        var invalid = step ? Array.from(step.querySelectorAll('input, select, textarea')).find(function (field) {
          return field.required && !field.checkValidity();
        }) : null;
        if (invalid) {
          if (typeof invalid.reportValidity === 'function') invalid.reportValidity();
          invalid.focus();
          return;
        }
        show(current + 1);
      }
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
        var l10n = window.OSH_L10N || {};
        var typed = window.prompt(l10n.mediaPrompt || 'Enter the media library file ID:');
        if (typed && /^\d+$/.test(typed)) target.value = typed;
        return;
      }
      var kind = button.getAttribute('data-osh-kind') === 'video' ? 'video' : 'image';
      var l10n = window.OSH_L10N || {};
      var frame = window.wp.media({ title: kind === 'video' ? (l10n.chooseVideo || 'Choose video') : (l10n.choosePhoto || 'Choose photo'), library: { type: kind }, multiple: false });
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
        var progress = target.querySelector('[data-batch-progress]');
        if (progress) {
          if (progress.tagName === 'PROGRESS') {
            progress.value = batch.progress;
          } else {
            var fill = progress.querySelector('span');
            if (fill) fill.style.width = batch.progress + '%';
          }
        }
        var counts = target.querySelector('[data-batch-counts]');
        if (counts) counts.textContent = (window.OSH_L10N && window.OSH_L10N.batchSummary ? window.OSH_L10N.batchSummary : '%1$d succeeded · %2$d failed · %3$d total').replace('%1$d', String(batch.success)).replace('%2$d', String(batch.failed)).replace('%3$d', String(batch.total));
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
  panels.forEach(function (panel, index) {
    var head = panel.firstElementChild;
    var key = keyFor(panel);
    panel.classList.add('is-collapsible');
    if (!panel.id) panel.id = 'osh-panel-' + (page || 'page') + '-' + (index + 1);
    var collapsed = store[key] === 1;
    panel.classList.toggle('is-collapsed', collapsed);
    var toggle = document.createElement('button');
    toggle.type = 'button';
    toggle.className = 'osh-collapse-toggle';
    toggle.setAttribute('aria-expanded', collapsed ? 'false' : 'true');
    toggle.setAttribute('aria-controls', panel.id);
    while (head.firstChild) toggle.appendChild(head.firstChild);
    head.appendChild(toggle);
    function togglePanel() {
      var next = !panel.classList.contains('is-collapsed');
      panel.classList.toggle('is-collapsed', next);
      toggle.setAttribute('aria-expanded', next ? 'false' : 'true');
      store[key] = next ? 1 : 0;
      save();
    }
    toggle.addEventListener('click', togglePanel);
  });
  var tools = document.querySelector('[data-osh-collapse-tools]');
  if (tools) tools.hidden = false;
  function setAll(collapsed) {
    panels.forEach(function (panel) {
      var head = panel.firstElementChild;
      var button = head ? head.querySelector('.osh-collapse-toggle') : null;
      panel.classList.toggle('is-collapsed', collapsed);
      if (button) button.setAttribute('aria-expanded', collapsed ? 'false' : 'true');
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

/* Shared Jalali calendar picker for date fields marked data-osh-jalali. */
(function () {
  var inputs = Array.from(document.querySelectorAll('input[data-osh-jalali]'));
  if (!inputs.length) return;
  var l10n = window.OSH_L10N || {};
  var months = Array.isArray(l10n.jalaliMonths) && l10n.jalaliMonths.length === 12
    ? l10n.jalaliMonths
    : ['Farvardin', 'Ordibehesht', 'Khordad', 'Tir', 'Mordad', 'Shahrivar', 'Mehr', 'Aban', 'Azar', 'Dey', 'Bahman', 'Esfand'];
  var weekdays = Array.isArray(l10n.jalaliWeekdays) && l10n.jalaliWeekdays.length === 7
    ? l10n.jalaliWeekdays
    : ['Sa', 'Su', 'Mo', 'Tu', 'We', 'Th', 'Fr'];

  function toLatin(value) {
    return String(value == null ? '' : value).replace(/[\u06F0-\u06F9]/g, function (ch) {
      return String(ch.charCodeAt(0) - 0x06F0);
    }).replace(/[\u0660-\u0669]/g, function (ch) {
      return String(ch.charCodeAt(0) - 0x0660);
    });
  }
  function toPersian(value) {
    return String(value == null ? '' : value).replace(/[0-9]/g, function (ch) {
      return String.fromCharCode(0x06F0 + parseInt(ch, 10));
    });
  }
  function pad(value) {
    return value < 10 ? '0' + value : String(value);
  }
  function trunc(value) {
    return value < 0 ? Math.ceil(value) : Math.floor(value);
  }
  function toGregorian(jy, jm, jd) {
    var year = jy + 1595;
    var days = -355668 + (365 * year) + (trunc(year / 33) * 8) + trunc(((year % 33) + 3) / 4) + jd
      + (jm < 7 ? (jm - 1) * 31 : ((jm - 7) * 30) + 186);
    var gy = 400 * trunc(days / 146097);
    days %= 146097;
    if (days > 36524) {
      days--;
      gy += 100 * trunc(days / 36524);
      days %= 36524;
      if (days >= 365) days++;
    }
    gy += 4 * trunc(days / 1461);
    days %= 1461;
    if (days > 365) {
      gy += trunc((days - 1) / 365);
      days = (days - 1) % 365;
    }
    var gd = days + 1;
    var leap = (gy % 4 === 0 && gy % 100 !== 0) || gy % 400 === 0;
    var monthLengths = [0, 31, leap ? 29 : 28, 31, 30, 31, 30, 31, 31, 30, 31, 30, 31];
    var gm = 1;
    while (gm < 13 && gd > monthLengths[gm]) {
      gd -= monthLengths[gm];
      gm++;
    }
    return [gy, gm, gd];
  }
  function isLeap(jy) {
    var a = toGregorian(jy, 1, 1);
    var b = toGregorian(jy + 1, 1, 1);
    var ta = Date.UTC(a[0], a[1] - 1, a[2]);
    var tb = Date.UTC(b[0], b[1] - 1, b[2]);
    return Math.round((tb - ta) / 86400000) === 366;
  }
  function monthLength(jy, jm) {
    if (jm <= 6) return 31;
    if (jm <= 11) return 30;
    return isLeap(jy) ? 30 : 29;
  }
  function parseDate(raw) {
    var text = toLatin(raw).trim().replace(/[\/.\-]/g, '-');
    var match = /^(\d{4})-(\d{1,2})-(\d{1,2})$/.exec(text);
    if (!match) return null;
    var jy = parseInt(match[1], 10);
    var jm = parseInt(match[2], 10);
    var jd = parseInt(match[3], 10);
    if (jy < 1 || jy > 9999 || jm < 1 || jm > 12 || jd < 1) return null;
    if (jd > monthLength(jy, jm)) return null;
    return { jy: jy, jm: jm, jd: jd };
  }
  function format(date) {
    return String(date.jy).padStart(4, '0') + '/' + pad(date.jm) + '/' + pad(date.jd);
  }
  function dayOfWeek(jy, jm, jd) {
    var g = toGregorian(jy, jm, jd);
    return new Date(Date.UTC(g[0], g[1] - 1, g[2])).getUTCDay();
  }

  function errorFor(input) {
    var wrap = input.closest('.osh-jalali');
    if (!wrap) return null;
    var error = wrap.querySelector('.osh-jalali-error');
    if (!error) {
      error = document.createElement('span');
      error.className = 'osh-jalali-error';
      error.setAttribute('role', 'alert');
      error.hidden = true;
      wrap.appendChild(error);
    }
    return error;
  }
  function setInvalid(input) {
    input.setAttribute('aria-invalid', 'true');
    var error = errorFor(input);
    if (error) {
      error.textContent = l10n.jalaliInvalid || 'Invalid date';
      error.hidden = false;
    }
  }
  function clearInvalid(input) {
    input.removeAttribute('aria-invalid');
    var error = errorFor(input);
    if (error) {
      error.textContent = '';
      error.hidden = true;
    }
  }
  function validateInput(input) {
    var raw = (input.value || '').trim();
    if (!raw) {
      clearInvalid(input);
      return true;
    }
    var parsed = parseDate(raw);
    if (!parsed) {
      setInvalid(input);
      return false;
    }
    input.value = format(parsed);
    clearInvalid(input);
    return true;
  }

  inputs.forEach(function (input) {
    var button = document.querySelector('[data-osh-jalali-open="' + input.id + '"]');
    var wrap = input.closest('.osh-jalali');
    if (!wrap) return;
    var pop = document.createElement('div');
    pop.className = 'osh-jalali-pop';
    pop.hidden = true;
    pop.setAttribute('role', 'dialog');
    pop.setAttribute('aria-label', l10n.jalaliChoose || 'Choose date');
    wrap.appendChild(pop);
    var today = parseDate(l10n.jalaliToday) || { jy: 1405, jm: 1, jd: 1 };
    var view = { jy: today.jy, jm: today.jm };

    function close() {
      if (pop.hidden) return;
      pop.hidden = true;
      if (button) {
        button.setAttribute('aria-expanded', 'false');
        button.focus();
      }
    }
    function choose(date) {
      input.value = format(date);
      clearInvalid(input);
      input.dispatchEvent(new Event('change', { bubbles: true }));
      close();
      input.focus();
    }
    function makeButton(label, className, ariaLabel, handler) {
      var btn = document.createElement('button');
      btn.type = 'button';
      btn.className = className;
      btn.textContent = label;
      if (ariaLabel) btn.setAttribute('aria-label', ariaLabel);
      btn.addEventListener('click', handler);
      return btn;
    }
    function render() {
      pop.innerHTML = '';
      var head = document.createElement('div');
      head.className = 'osh-jalali-head';
      head.appendChild(makeButton('\u00ab', 'osh-jalali-nav', l10n.jalaliPrevYear || 'Previous year', function () {
        view.jy -= 1;
        render();
      }));
      head.appendChild(makeButton('\u2039', 'osh-jalali-nav', l10n.jalaliPrevMonth || 'Previous month', function () {
        view.jm -= 1;
        if (view.jm < 1) { view.jm = 12; view.jy -= 1; }
        render();
      }));
      var title = document.createElement('strong');
      title.className = 'osh-jalali-title';
      title.textContent = months[view.jm - 1] + ' ' + toPersian(view.jy);
      title.id = 'osh-jalali-title-' + input.id;
      pop.setAttribute('aria-labelledby', title.id);
      head.appendChild(title);
      head.appendChild(makeButton('\u203a', 'osh-jalali-nav', l10n.jalaliNextMonth || 'Next month', function () {
        view.jm += 1;
        if (view.jm > 12) { view.jm = 1; view.jy += 1; }
        render();
      }));
      head.appendChild(makeButton('\u00bb', 'osh-jalali-nav', l10n.jalaliNextYear || 'Next year', function () {
        view.jy += 1;
        render();
      }));
      head.appendChild(makeButton('×', 'osh-jalali-close', l10n.jalaliClose || 'Close calendar', close));
      pop.appendChild(head);

      var grid = document.createElement('div');
      grid.className = 'osh-jalali-grid';
      weekdays.forEach(function (name) {
        var cell = document.createElement('span');
        cell.className = 'osh-jalali-weekday';
        cell.textContent = name;
        cell.setAttribute('aria-hidden', 'true');
        grid.appendChild(cell);
      });
      var firstDow = dayOfWeek(view.jy, view.jm, 1);
      var blanks = (firstDow + 1) % 7;
      for (var i = 0; i < blanks; i++) {
        var empty = document.createElement('span');
        empty.className = 'osh-jalali-empty';
        grid.appendChild(empty);
      }
      var selected = parseDate(input.value);
      var length = monthLength(view.jy, view.jm);
      for (var day = 1; day <= length; day++) {
        var isSelected = selected && selected.jy === view.jy && selected.jm === view.jm && selected.jd === day;
        var isToday = view.jy === today.jy && view.jm === today.jm && day === today.jd;
        var classes = 'osh-jalali-day' + (isSelected ? ' is-selected' : '') + (isToday ? ' is-today' : '');
        (function (dayNumber) {
          var cell = makeButton(toPersian(dayNumber), classes, null, function () {
            choose({ jy: view.jy, jm: view.jm, jd: dayNumber });
          });
          if (isSelected) cell.setAttribute('aria-current', 'date');
          grid.appendChild(cell);
        })(day);
      }
      pop.appendChild(grid);
    }
    function open() {
      var parsed = parseDate(input.value);
      if (parsed) {
        view.jy = parsed.jy;
        view.jm = parsed.jm;
      } else if (l10n.jalaliToday && parseDate(l10n.jalaliToday)) {
        var base = parseDate(l10n.jalaliToday);
        view.jy = base.jy;
        view.jm = base.jm;
      }
      render();
      pop.hidden = false;
      if (button) button.setAttribute('aria-expanded', 'true');
      var first = pop.querySelector('button');
      if (first) first.focus();
    }
    if (button) {
      button.addEventListener('click', function (event) {
        event.preventDefault();
        if (pop.hidden) open(); else close();
      });
    }
    input.addEventListener('blur', function () { validateInput(input); });
    input.addEventListener('change', function () { validateInput(input); });
    input.addEventListener('input', function () {
      if (input.getAttribute('aria-invalid') === 'true') validateInput(input);
    });
    document.addEventListener('keydown', function (event) {
      if (!pop.hidden && event.key === 'Escape') {
        close();
      }
    });
    document.addEventListener('click', function (event) {
      if (pop.hidden) return;
      if (wrap.contains(event.target)) return;
      close();
    });
  });

  document.addEventListener('submit', function (event) {
    var form = event.target;
    if (!form || form.tagName !== 'FORM') return;
    var firstInvalid = null;
    form.querySelectorAll('input[data-osh-jalali]').forEach(function (input) {
      if (!validateInput(input) && !firstInvalid) firstInvalid = input;
    });
    if (firstInvalid) {
      event.preventDefault();
      event.stopPropagation();
      firstInvalid.focus();
    }
  }, true);
})();

// Generic select-all for server-rendered checkbox groups (publication tables).
document.addEventListener('change', function (event) {
  var master = event.target && event.target.closest ? event.target.closest('[data-osh-check-all]') : null;
  if (!master) return;
  var group = master.getAttribute('data-osh-check-all');
  document.querySelectorAll('[data-osh-check-group="' + group + '"]').forEach(function (box) {
    box.checked = master.checked;
  });
});
