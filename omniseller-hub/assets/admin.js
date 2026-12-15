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
