/**
 * CreatorTrust — Global Theme Manager & Chart Theme Sync
 * Immediately applies Light / Dark theme without page reload and persists to MySQL.
 */
(function () {
    'use strict';

    window.ctGetChartPalette = function () {
        var isDark = document.documentElement.getAttribute('data-theme') === 'dark'
            || document.body.getAttribute('data-theme') === 'dark';
        return isDark ? {
            isDark: true,
            text: '#E2E8F0',
            muted: '#94A3B8',
            grid: 'rgba(148, 163, 184, 0.16)',
            navyBar: '#60A5FA',
            goldBar: '#F2B705',
            greenBar: '#4ADE80',
            redBar: '#F87171',
            borderColor: '#111D33'
        } : {
            isDark: false,
            text: '#142B49',
            muted: '#64748B',
            grid: 'rgba(148, 163, 184, 0.22)',
            navyBar: '#061A38',
            goldBar: '#F2B705',
            greenBar: '#15803D',
            redBar: '#B91C1C',
            borderColor: '#FFFFFF'
        };
    };

    function refreshAllChartInstances() {
        if (typeof Chart === 'undefined' || !Chart.instances) return;
        var pal = window.ctGetChartPalette();
        Chart.defaults.color = pal.muted;
        Object.keys(Chart.instances).forEach(function (key) {
            var ch = Chart.instances[key];
            if (!ch || !ch.options) return;
            var chartType = ch.config && ch.config.type ? ch.config.type : '';
            if (ch.data && Array.isArray(ch.data.datasets)) {
                ch.data.datasets.forEach(function (ds) {
                    if (!ds) return;
                    if (chartType === 'doughnut' || chartType === 'pie') {
                        ds.borderColor = pal.borderColor;
                    }
                    if (ds.dataCtThemeNavy) {
                        ds.borderColor = pal.isDark ? '#60A5FA' : '#061A38';
                        if (chartType === 'line') {
                            ds.pointBackgroundColor = ds.borderColor;
                            ds.pointBorderColor = pal.borderColor;
                        }
                    }
                    if (ds.dataCtThemeNavyBar) {
                        ds.backgroundColor = pal.navyBar;
                    }
                    if (ds.dataCtFirstNavyBar && Array.isArray(ds.backgroundColor) && ds.backgroundColor.length > 0) {
                        ds.backgroundColor[0] = pal.navyBar;
                    }
                });
            }
            if (ch.options.plugins && ch.options.plugins.legend && ch.options.plugins.legend.labels) {
                ch.options.plugins.legend.labels.color = pal.text;
            }
            if (ch.options.scales) {
                Object.keys(ch.options.scales).forEach(function (axisKey) {
                    var ax = ch.options.scales[axisKey];
                    if (!ax) return;
                    if (ax.ticks) ax.ticks.color = pal.muted;
                    if (ax.grid) ax.grid.color = pal.grid;
                });
            }
            if (typeof ch.$ctRefreshTheme === 'function') {
                try { ch.$ctRefreshTheme(pal); } catch (e) {}
            }
            try { ch.update('none'); } catch (e) {}
        });
    }

    function getUserStorageKey() {
        var uid = document.documentElement.getAttribute('data-ct-user-id') || '0';
        return uid && uid !== '0' ? ('ct_theme_user_' + uid) : '';
    }

    function getStoredTheme() {
        try {
            var g = window.localStorage.getItem('ct_global_theme');
            if (g === 'dark' || g === 'light') return g;
        } catch (e) {}
        var m = document.cookie.match(/(?:^|;\s*)ct_theme=(light|dark)/);
        if (m) return m[1];
        return null;
    }

    function persistThemeClient(clean) {
        try { window.localStorage.setItem('ct_global_theme', clean); } catch (e) {}
        var sk = getUserStorageKey();
        if (sk) {
            try { window.localStorage.setItem(sk, clean); } catch (e) {}
        }
        try {
            document.cookie = 'ct_theme=' + clean + '; path=/; max-age=31536000; SameSite=Lax';
        } catch (e) {}
    }

    function applyThemeLocally(theme) {
        var clean = theme === 'dark' ? 'dark' : 'light';
        document.documentElement.setAttribute('data-theme', clean);
        if (document.body) {
            document.body.setAttribute('data-theme', clean);
        }
        document.querySelectorAll('[data-ct-theme-picker]').forEach(function (picker) {
            picker.querySelectorAll('[data-theme-choice]').forEach(function (btn) {
                var active = btn.getAttribute('data-theme-choice') === clean;
                btn.classList.toggle('active', active);
                btn.setAttribute('aria-pressed', active ? 'true' : 'false');
            });
        });
        refreshAllChartInstances();
    }

    window.ctSetTheme = function (chosen, endpoint, csrf, statusEl) {
        var clean = chosen === 'dark' ? 'dark' : 'light';
        persistThemeClient(clean);
        applyThemeLocally(clean);
        if (statusEl) {
            statusEl.textContent = 'Saving ' + clean + ' theme...';
        }
        var targetEndpoint = endpoint || 'theme_preference.php';
        var fd = new FormData();
        fd.append('csrf_token', csrf || '');
        fd.append('theme', clean);

        fetch(targetEndpoint, {
            method: 'POST',
            body: fd,
            credentials: 'same-origin',
            keepalive: true
        })
            .then(function (r) { return r.json(); })
            .then(function (data) {
                if (statusEl) {
                    statusEl.textContent = (data && data.message) ? data.message : ('Saved ' + clean + ' mode.');
                }
                if (window.brdToast && data && data.success) {
                    window.brdToast(data.message || ('Switched to ' + (clean === 'dark' ? 'Dark' : 'Light') + ' Mode.'), 'success');
                } else if (window.ctShowToast && data && data.success) {
                    window.ctShowToast(data.message || ('Switched to ' + (clean === 'dark' ? 'Dark' : 'Light') + ' Mode.'), 'success');
                }
            })
            .catch(function () {
                if (statusEl) {
                    statusEl.textContent = 'Saved locally (unable to sync network).';
                }
            });
    };

    document.addEventListener('DOMContentLoaded', function () {
        var stored = getStoredTheme();
        var ssrTheme = document.documentElement.getAttribute('data-theme') || 'light';
        var initialTheme = (stored === 'dark' || stored === 'light') ? stored : ssrTheme;
        persistThemeClient(initialTheme);
        applyThemeLocally(initialTheme);

        document.addEventListener('click', function (ev) {
            var btn = ev.target.closest('[data-ct-theme-picker] [data-theme-choice]');
            if (!btn) return;
            var picker = btn.closest('[data-ct-theme-picker]');
            var chosen = btn.getAttribute('data-theme-choice') === 'dark' ? 'dark' : 'light';
            var endpoint = (picker && picker.getAttribute('data-endpoint')) || 'theme_preference.php';
            var csrf = (picker && picker.getAttribute('data-csrf')) || '';
            var statusId = (picker && picker.getAttribute('data-status-target')) || '';
            var statusEl = statusId ? document.getElementById(statusId) : null;
            window.ctSetTheme(chosen, endpoint, csrf, statusEl);
        });
    });

    window.addEventListener('pageshow', function () {
        var saved = getStoredTheme();
        if (saved === 'dark' || saved === 'light') {
            applyThemeLocally(saved);
        }
    });

    window.ctShowToast = function (msg, type) {
        var c = document.getElementById('ctGlobalToastContainer');
        if (!c) return;
        var t = document.createElement('div');
        t.className = 'ct-global-toast ' + (type === 'error' ? 'error' : 'success');
        t.textContent = String(msg || '');
        c.appendChild(t);
        setTimeout(function () { if (t.parentNode) t.remove(); }, 4500);
    };

    window.ctOpenConfirmModal = function (opts) {
        var bd = document.getElementById('ctGlobalConfirmBackdrop');
        var titleEl = document.getElementById('ctConfirmTitle');
        var metaBox = document.getElementById('ctConfirmMetaBox');
        var msgEl = document.getElementById('ctConfirmMessage');
        var cancelBtn = document.getElementById('ctConfirmCancelBtn');
        var procBtn = document.getElementById('ctConfirmProceedBtn');
        var xBtn = document.getElementById('ctConfirmCloseX');
        if (!bd || !titleEl || !msgEl || !procBtn) return false;

        titleEl.textContent = (opts && opts.title) || 'Confirm Action';
        msgEl.textContent = (opts && opts.message) || 'Please confirm this action.';

        if (metaBox) {
            metaBox.innerHTML = '';
            if (opts && (opts.campaignName || opts.amountFormatted)) {
                if (opts.campaignName) {
                    var cm = document.createElement('div');
                    cm.className = 'ct-confirm-meta-camp';
                    cm.textContent = 'Campaign: ' + opts.campaignName;
                    metaBox.appendChild(cm);
                }
                if (opts.amountFormatted) {
                    var am = document.createElement('div');
                    am.className = 'ct-confirm-meta-amt';
                    am.textContent = 'Amount: ' + opts.amountFormatted;
                    metaBox.appendChild(am);
                }
                metaBox.hidden = false;
            } else {
                metaBox.hidden = true;
            }
        }

        procBtn.disabled = false;
        if (cancelBtn) cancelBtn.disabled = false;
        procBtn.textContent = (opts && opts.confirmLabel) || 'Confirm';
        procBtn.className = 'ct-confirm-btn-proceed ' + ((opts && opts.danger) ? 'danger' : '');

        function closeM() {
            bd.hidden = true;
            bd.classList.remove('is-open');
        }
        if (cancelBtn) cancelBtn.onclick = closeM;
        if (xBtn) xBtn.onclick = closeM;
        bd.onclick = function (e) { if (e.target === bd) closeM(); };

        procBtn.onclick = function () {
            procBtn.disabled = true;
            if (cancelBtn) cancelBtn.disabled = true;
            procBtn.textContent = 'Processing...';
            if (opts && opts.formId) {
                var f = document.getElementById(opts.formId);
                if (f) { f.submit(); return; }
            }
            if (opts && typeof opts.onConfirm === 'function') {
                opts.onConfirm();
            }
            closeM();
        };

        bd.hidden = false;
        bd.classList.add('is-open');
        return false;
    };
})();
