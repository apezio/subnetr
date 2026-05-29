// Subnetr small UX helpers. ~120 LOC budget. No build step.
(function () {
    'use strict';

    // --- Light / dark theme toggle (preference persisted in localStorage; the
    //     initial attribute is set by an inline <head> script to avoid a flash) ---
    (function () {
        var btn = document.getElementById('theme-toggle');
        if (!btn) return;
        var root = document.documentElement;
        function isLight() { return root.getAttribute('data-theme') === 'light'; }
        function paint() { btn.textContent = isLight() ? '☾' : '☀'; }
        paint();
        btn.addEventListener('click', function () {
            var next = isLight() ? 'dark' : 'light';
            root.setAttribute('data-theme', next);
            try { localStorage.setItem('subnetr-theme', next); } catch (e) {}
            paint();
        });
    })();

    // --- IPv6 subnet "edit a specific address" box (v6 has no per-IP listing). ---
    (function () {
        var f = document.getElementById('v6-addr-form');
        if (!f) return;
        f.addEventListener('submit', function (e) {
            e.preventDefault();
            var v = (f.addr.value || '').trim();
            if (v) { location.href = '/ips/' + encodeURIComponent(v) + '/edit'; }
        });
    })();

    // --- Confirm dangerous form submissions via data-confirm ---
    document.addEventListener('submit', function (e) {
        var msg = e.target && e.target.getAttribute && e.target.getAttribute('data-confirm');
        if (msg && !window.confirm(msg)) e.preventDefault();
    }, true);

    // --- Attach CSRF token to HTMX requests (token comes from <meta name="csrf">) ---
    document.body.addEventListener('htmx:configRequest', function (evt) {
        var m = document.querySelector('meta[name="csrf"]');
        if (m) evt.detail.headers['X-CSRF-Token'] = m.getAttribute('content');
    });

    // --- Row selection + bulk bar ---
    var bulkbar      = document.getElementById('bulkbar');
    var bulkbarCount = document.getElementById('bulkbar-count');
    var bulkbarClear = document.getElementById('bulkbar-clear');
    var bulkbarUsage = document.getElementById('bulkbar-usage');
    var selected = new Set(); // ids that survive HTMX swaps
    var metaCache = {};       // id -> {size, used} captured as rows render (survives swaps)

    function rowCheckbox(tr) { return tr.querySelector('input[type=checkbox][name="ids[]"]'); }

    function fmtNum(n) { return n.toLocaleString(); }
    function renderUsage(el, used, total) {
        if (!el) return;
        var pct = total > 0 ? Math.round(used / total * 100) : 0;
        el.innerHTML =
            '<span class="ipbar"><span class="ipbar-fill" style="width:' + pct + '%"></span></span>' +
            '<span class="ipusage-text">' + fmtNum(used) + ' / ' + fmtNum(total) + ' used (' + pct + '%)</span>';
    }
    function updateSelectionUsage() {
        if (!bulkbarUsage) return;
        var total = 0, used = 0;
        selected.forEach(function (id) {
            var m = metaCache[id];
            if (m) { total += m.size; if (m.used) used += m.size; }
        });
        renderUsage(bulkbarUsage, used, total);
    }

    // Keep each bucket group header's checkbox + highlight in sync with its children:
    // checked when all are selected, indeterminate when some, unchecked when none.
    function syncBucketHeaders() {
        document.querySelectorAll('tr.bucket-header').forEach(function (h) {
            var b = h.dataset.bucket;
            var kids = document.querySelectorAll('tr.bucket-child[data-parent="' + CSS.escape(b) + '"] input[name="ids[]"]');
            if (!kids.length) return;
            var checked = 0;
            kids.forEach(function (k) { if (k.checked) checked++; });
            var all = checked === kids.length;
            var ck = h.querySelector('.bucket-ck');
            if (ck) { ck.checked = all; ck.indeterminate = checked > 0 && !all; }
            h.classList.toggle('selected', all);
        });
    }

    // Keep the top (thead) + bottom (tfoot) "select all" boxes in sync with the visible
    // rows: checked when all are selected, indeterminate when some, unchecked when none.
    function syncSelectAll() {
        document.querySelectorAll('table.rowselect').forEach(function (table) {
            var boxes = table.querySelectorAll('tbody input[type=checkbox][name="ids[]"]');
            var checked = 0;
            boxes.forEach(function (b) { if (b.checked) checked++; });
            var all = boxes.length > 0 && checked === boxes.length;
            table.querySelectorAll('.js-ck-all').forEach(function (c) {
                c.checked = all;
                c.indeterminate = checked > 0 && !all;
            });
        });
    }

    function syncBulkbar() {
        if (!bulkbar) return;
        bulkbarCount.textContent = String(selected.size);
        bulkbar.hidden = selected.size === 0;
        updateSelectionUsage();
        syncBucketHeaders();
        syncSelectAll();
    }

    function applySelectionToVisibleRows(scope) {
        if (!scope) return;
        scope.querySelectorAll('tbody tr').forEach(function (tr) {
            var cb = rowCheckbox(tr); if (!cb) return;
            var id = cb.value;
            var on = selected.has(id);
            cb.checked = on;
            tr.classList.toggle('selected', on);
        });
    }

    function wireRowSelect(table) {
        if (!table || table.__wired) return;
        table.__wired = true;

        // Click on a row checkbox
        table.addEventListener('change', function (e) {
            var cb = e.target.closest && e.target.closest('input[type=checkbox]');
            if (!cb) return;
            if (cb.classList.contains('js-ck-all')) {
                // "select all on this page" — top (thead) and bottom (tfoot) toggles share
                // this class so either one drives every row checkbox in the table.
                table.querySelectorAll('tbody input[type=checkbox][name="ids[]"]').forEach(function (b) {
                    b.checked = cb.checked;
                    if (cb.checked) selected.add(b.value); else selected.delete(b.value);
                    b.closest('tr').classList.toggle('selected', cb.checked);
                });
            } else if (cb.classList.contains('bucket-ck')) {
                // "select all in this group" — toggle every child in the bucket. Handled
                // here (not a separate listener) so selection completes before syncBulkbar.
                table.querySelectorAll('tr.bucket-child[data-parent="' + CSS.escape(cb.dataset.bucket) + '"] input[name="ids[]"]')
                    .forEach(function (child) {
                        child.checked = cb.checked;
                        if (cb.checked) selected.add(child.value); else selected.delete(child.value);
                        child.closest('tr').classList.toggle('selected', cb.checked);
                    });
            } else if (cb.name === 'ids[]') {
                if (cb.checked) selected.add(cb.value); else selected.delete(cb.value);
                cb.closest('tr').classList.toggle('selected', cb.checked);
            }
            syncBulkbar();
        });

        // Drag-select
        var dragging = false, startIdx = -1, dragSet = false;
        function rows() { return Array.from(table.tBodies[0] ? table.tBodies[0].rows : []); }
        table.addEventListener('mousedown', function (e) {
            if (e.button !== 0) return;
            var tr = e.target.closest('tr'); if (!tr) return;
            // Leave CIDR/description cells alone so their text stays selectable.
            if (e.target.closest('.seltext')) return;
            if (e.target.tagName === 'A' || e.target.tagName === 'BUTTON' ||
                e.target.tagName === 'INPUT' || e.target.tagName === 'SELECT') return;
            startIdx = rows().indexOf(tr);
            if (startIdx < 0) return;
            dragging = true; dragSet = true;
            e.preventDefault(); // suppress text selection
        });
        window.addEventListener('mouseup', function () {
            if (dragging) syncBulkbar();
            dragging = false; startIdx = -1;
        });
        table.addEventListener('mousemove', function (e) {
            if (!dragging) return;
            var tr = e.target.closest('tr'); if (!tr) return;
            var endIdx = rows().indexOf(tr); if (endIdx < 0) return;
            var lo = Math.min(startIdx, endIdx), hi = Math.max(startIdx, endIdx);
            rows().forEach(function (r, i) {
                var cb = rowCheckbox(r); if (!cb) return;
                var on = (i >= lo && i <= hi);
                if (on !== cb.checked) {
                    cb.checked = on;
                    if (on) selected.add(cb.value); else selected.delete(cb.value);
                    r.classList.toggle('selected', on);
                }
            });
        });
    }

    if (bulkbarClear) {
        bulkbarClear.addEventListener('click', function () {
            selected.clear();
            document.querySelectorAll('table.rowselect').forEach(function (t) {
                applySelectionToVisibleRows(t);
            });
            hideAllBulkPanels();
            syncBulkbar();
        });
    }

    // --- Bulk action panels ---
    function hideAllBulkPanels() {
        document.querySelectorAll('.bulk-panel').forEach(function (p) { p.hidden = true; });
    }
    function refreshDeleteExpectedPhrase() {
        var spans = document.querySelectorAll('[data-delete-expected]');
        var n = selected.size;
        var phrase = 'DELETE ' + n + ' ' + (n === 1 ? 'subnet' : 'subnets');
        spans.forEach(function (el) { el.textContent = phrase; });
    }
    document.querySelectorAll('[data-bulk-action]').forEach(function (btn) {
        btn.addEventListener('click', function () {
            if (selected.size === 0) return;
            var action = btn.getAttribute('data-bulk-action');
            hideAllBulkPanels();
            var panel = document.getElementById('bulk-' + action + '-form');
            if (!panel) return;
            if (action === 'delete') refreshDeleteExpectedPhrase();
            panel.hidden = false;
            var first = panel.querySelector('input[type=text], select');
            if (first) first.focus();
        });
    });
    document.querySelectorAll('[data-bulk-cancel]').forEach(function (btn) {
        btn.addEventListener('click', hideAllBulkPanels);
    });

    // In the description/assignment panels, "clear" wipes the field and ignores the text
    // box — grey it out so that's obvious. (Disabled inputs drop out of the POST, which is
    // fine: the backend ignores text for mode=clear.)
    document.querySelectorAll('.bulk-panel select[name="mode"]').forEach(function (sel) {
        var txt = sel.closest('form').querySelector('input[name="text"]');
        if (!txt) return;
        var ph = txt.placeholder;
        function sync() {
            var clearing = sel.value === 'clear';
            txt.disabled = clearing;
            txt.placeholder = clearing ? '(ignored — field will be cleared)' : ph;
        }
        sel.addEventListener('change', sync);
        sync();
    });


    // --- Copy filtered subnet CIDRs to clipboard (all pages, one per line) ---
    function copyTextToClipboard(text) {
        if (navigator.clipboard && navigator.clipboard.writeText) {
            return navigator.clipboard.writeText(text);
        }
        return new Promise(function (resolve, reject) {
            try {
                var ta = document.createElement('textarea');
                ta.value = text;
                ta.style.position = 'fixed';
                ta.style.opacity = '0';
                document.body.appendChild(ta);
                ta.focus(); ta.select();
                var ok = document.execCommand('copy');
                document.body.removeChild(ta);
                ok ? resolve() : reject(new Error('copy command failed'));
            } catch (e) { reject(e); }
        });
    }
    var copyBtn = document.getElementById('copy-cidrs');
    if (copyBtn) {
        copyBtn.addEventListener('click', function () {
            var ids = Array.from(selected);
            if (ids.length === 0) return;
            var orig = copyBtn.textContent;
            copyBtn.disabled = true;
            function done(label) {
                copyBtn.textContent = label;
                setTimeout(function () { copyBtn.textContent = orig; copyBtn.disabled = false; }, 1500);
            }
            var body = new URLSearchParams();
            ids.forEach(function (id) { body.append('ids[]', id); });
            fetch('/subnets/_copy', { method: 'POST', credentials: 'same-origin', body: body })
                .then(function (r) {
                    if (!r.ok) throw new Error('HTTP ' + r.status);
                    return r.text();
                })
                .then(function (text) {
                    var trimmed = text.replace(/\n+$/, '');
                    var count = trimmed === '' ? 0 : trimmed.split('\n').length;
                    if (count === 0) { done('Nothing to copy'); return; }
                    copyTextToClipboard(text)
                        .then(function () { done('Copied ' + count); })
                        .catch(function () { done('Copy failed'); });
                })
                .catch(function () { done('Copy failed'); });
        });
    }

    // --- Copy every usable IP of a subnet (detail page), one per line ---
    var copyIpsBtn = document.getElementById('copy-usable');
    if (copyIpsBtn) {
        var HARD_CAP = 1048576;   // refuse beyond ~1M lines (would freeze the tab)
        var WARN_AT  = 65536;     // confirm beyond a /16's worth
        function intToIp(n) {
            n = n >>> 0;
            return ((n >>> 24) & 255) + '.' + ((n >>> 16) & 255) + '.' +
                   ((n >>> 8) & 255) + '.' + (n & 255);
        }
        copyIpsBtn.addEventListener('click', function () {
            var first = parseInt(copyIpsBtn.dataset.first, 10);
            var last  = parseInt(copyIpsBtn.dataset.last, 10);
            var count = last - first + 1;
            var orig  = copyIpsBtn.textContent;
            function done(label) {
                copyIpsBtn.textContent = label;
                setTimeout(function () { copyIpsBtn.textContent = orig; copyIpsBtn.disabled = false; }, 1500);
            }
            if (count <= 0) { return; }
            if (count > HARD_CAP) {
                window.alert('That is ' + count.toLocaleString() + ' addresses — too many to copy at once.');
                return;
            }
            if (count > WARN_AT &&
                !window.confirm('Copy ' + count.toLocaleString() + ' IP addresses to the clipboard?')) {
                return;
            }
            copyIpsBtn.disabled = true;
            var lines = new Array(count);
            for (var i = 0; i < count; i++) { lines[i] = intToIp(first + i); }
            copyTextToClipboard(lines.join('\n'))
                .then(function () { done('Copied ' + count.toLocaleString()); })
                .catch(function () { done('Copy failed'); });
        });
    }

    // --- Warn before joining a pair that isn't both marked "free" ---
    document.body.addEventListener('htmx:confirm', function (evt) {
        var elt = evt.detail && evt.detail.elt;
        if (!elt || !elt.classList || !elt.classList.contains('join-trigger')) return;
        if (elt.getAttribute('data-both-free') === '1') return;   // both free → no warning
        evt.preventDefault();                                     // hold the request
        var msg = elt.getAttribute('data-warn') || 'These subnets are not both marked "free". Join anyway?';
        if (window.confirm(msg)) evt.detail.issueRequest(true);   // proceed if confirmed
    });

    // --- Join pairing: hovering a ⋈ flag or "Join" link lights up both rows ---
    function joinPair(trigger, on) {
        var selfTr = trigger.closest('tr');
        if (selfTr) selfTr.classList.toggle('join-pair', on);
        var partnerId = trigger.getAttribute('data-partner');
        if (partnerId) {
            var partnerTr = document.querySelector('tr[data-id="' + partnerId + '"]');
            if (partnerTr) partnerTr.classList.toggle('join-pair', on);
        }
    }
    document.addEventListener('mouseover', function (e) {
        var t = e.target.closest && e.target.closest('.join-trigger');
        if (t) joinPair(t, true);
    });
    document.addEventListener('mouseout', function (e) {
        var t = e.target.closest && e.target.closest('.join-trigger');
        if (t) joinPair(t, false);
    });

    // --- Inline edit of description cells (double-click) ---
    function csrfToken() {
        var m = document.querySelector('meta[name="csrf"]');
        return m ? m.getAttribute('content') : '';
    }
    document.addEventListener('dblclick', function (e) {
        var cell = e.target.closest && e.target.closest('td.desc-edit');
        if (!cell || cell.querySelector('input')) return;
        startDescEdit(cell);
    });
    function startDescEdit(cell) {
        var id = cell.getAttribute('data-id');
        var original = cell.getAttribute('data-desc') || '';
        var input = document.createElement('input');
        input.type = 'text';
        input.className = 'desc-input';
        input.maxLength = 100;
        input.value = original;
        cell.textContent = '';
        cell.appendChild(input);
        input.focus();
        input.select();

        var done = false;
        function finish(save) {
            if (done) return;
            done = true;
            var val = input.value.trim();
            if (!save || val === original) { cell.textContent = original; return; }
            cell.textContent = val;                       // optimistic
            var body = new URLSearchParams();
            body.append('description', val);
            fetch('/subnets/' + id + '/description', {
                method: 'POST',
                credentials: 'same-origin',
                headers: { 'X-CSRF-Token': csrfToken() },
                body: body
            }).then(function (r) {
                return r.json().then(function (j) { return { ok: r.ok, j: j }; });
            }).then(function (res) {
                if (!res.ok) {
                    cell.textContent = original;
                    window.alert((res.j && res.j.error) || 'Save failed.');
                } else {
                    cell.setAttribute('data-desc', res.j.description);
                    cell.textContent = res.j.description;
                    cell.classList.add('saved');
                    setTimeout(function () { cell.classList.remove('saved'); }, 900);
                }
            }).catch(function () {
                cell.textContent = original;
                window.alert('Save failed.');
            });
        }
        input.addEventListener('keydown', function (ev) {
            if (ev.key === 'Enter') { ev.preventDefault(); finish(true); }
            else if (ev.key === 'Escape') { ev.preventDefault(); finish(false); }
        });
        input.addEventListener('blur', function () { finish(true); });
    }

    // --- Bucket tree: collapse/expand persisted in localStorage ---
    var BUCKET_KEY = 'subnetr-bucket-collapsed-v1';
    function readBucketState() {
        try { return JSON.parse(localStorage.getItem(BUCKET_KEY) || '{}'); }
        catch (e) { return {}; }
    }
    function writeBucketState(s) {
        try { localStorage.setItem(BUCKET_KEY, JSON.stringify(s)); } catch (e) {}
    }
    function applyBucketState() {
        var state = readBucketState();
        document.querySelectorAll('tr.bucket-header').forEach(function (h) {
            var b = h.dataset.bucket;
            var collapsed = state[b] === true;
            var toggle = h.querySelector('.bucket-toggle');
            if (toggle) {
                toggle.textContent = collapsed ? '▶' : '▼';
                toggle.setAttribute('aria-expanded', collapsed ? 'false' : 'true');
            }
            document.querySelectorAll('tr.bucket-child[data-parent="' + CSS.escape(b) + '"]')
                .forEach(function (c) { c.hidden = collapsed; });
        });
    }
    document.addEventListener('click', function (e) {
        var t = e.target.closest && e.target.closest('.bucket-toggle');
        if (!t) return;
        var b = t.dataset.bucket;
        var state = readBucketState();
        state[b] = !state[b];
        if (!state[b]) delete state[b];      // keep storage small
        writeBucketState(state);
        applyBucketState();
    });
    // Wire any tables present at initial load and after every HTMX swap
    function wireAll() {
        document.querySelectorAll('table.rowselect').forEach(function (t) {
            wireRowSelect(t);
            applySelectionToVisibleRows(t);
        });
        // Cache size/used for every row we've seen, so selection usage stays correct
        // even for ids selected on a page we've since navigated away from.
        document.querySelectorAll('tr[data-id][data-size]').forEach(function (tr) {
            metaCache[tr.dataset.id] = {
                size: parseInt(tr.dataset.size, 10) || 0,
                used: tr.dataset.used === '1',
            };
        });
        applyBucketState();
        syncBulkbar();
    }
    wireAll();

    // Track whether the next swap is the response to a bulk-action submit, so
    // we can clear selection BEFORE re-wiring rows (so we don't re-check the
    // ids we just acted on).
    var bulkInFlight = false;
    document.body.addEventListener('htmx:configRequest', function (evt) {
        var elt = evt.detail && evt.detail.elt;
        if (elt && elt.classList && elt.classList.contains('bulk-panel')) {
            bulkInFlight = true;
            evt.detail.parameters['ids[]'] = Array.from(selected);
            // Carry the current filter/sort/page (read live from the filter form) on
            // the request URL so the re-rendered table keeps the same view instead of
            // reverting to the unfiltered list.
            var form = document.getElementById('filters');
            if (form) {
                var qs = new URLSearchParams(new FormData(form)).toString();
                if (qs) evt.detail.path += (evt.detail.path.indexOf('?') >= 0 ? '&' : '?') + qs;
            }
        }
    });
    document.body.addEventListener('htmx:afterSwap', function (evt) {
        if (bulkInFlight) {
            selected.clear();
            hideAllBulkPanels();
            bulkInFlight = false;
        }
        wireAll();
    });

    // An inline join removes the clicked arrow from the DOM; without this htmx
    // loses the scroll anchor and the page jumps to the bottom. Remember where we
    // were when a join was triggered and restore it once the new table settles.
    var joinScrollY = null;
    document.body.addEventListener('htmx:beforeRequest', function (evt) {
        var elt = evt.detail && evt.detail.elt;
        if (elt && elt.classList && elt.classList.contains('join-trigger')) {
            joinScrollY = window.scrollY;
        }
    });
    document.body.addEventListener('htmx:afterSettle', function () {
        if (joinScrollY !== null) {
            window.scrollTo(0, joinScrollY);
            joinScrollY = null;
        }
    });
})();
