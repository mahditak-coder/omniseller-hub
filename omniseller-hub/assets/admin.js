(function () {
  document.querySelectorAll('[data-osh-select-all]').forEach(function (master) {
    master.addEventListener('change', function () {
      document.querySelectorAll('input[name="products[]"][form="' + master.dataset.oshSelectAll + '"]').forEach(function (box) {
        box.checked = master.checked;
      });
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
