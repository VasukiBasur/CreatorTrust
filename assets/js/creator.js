/**
 * CreatorTrust — Creator Dashboard Interactions
 * Handles Card/Table switcher, 15-item pagination + Load More, search/filter,
 * animated counters, header profile menu, modals, and Chart.js visualizations.
 */
(function () {
    'use strict';

    function formatInrShort(val) {
        const n = Number(val) || 0;
        if (n >= 10000000) return '₹' + (n / 10000000).toFixed(2).replace(/\.00$/, '') + ' Cr';
        if (n >= 100000) return '₹' + (n / 100000).toFixed(2).replace(/\.00$/, '') + ' L';
        if (n >= 1000) return '₹' + n.toLocaleString('en-IN', { maximumFractionDigits: 0 });
        return '₹' + n.toFixed(0);
    }

    function initProfileDropdown() {
        const toggle = document.getElementById('crtProfileMenuToggle');
        const menu = document.getElementById('crtProfileDropdown');
        if (!toggle || !menu) return;

        toggle.addEventListener('click', function (e) {
            e.stopPropagation();
            if (window.crtCloseNavDropdowns) window.crtCloseNavDropdowns(null);
            const notifDd = document.getElementById('crtNotifDropdown');
            const notifTog = document.getElementById('crtNotifBellToggle');
            if (notifDd && !notifDd.hidden) {
                notifDd.hidden = true;
                if (notifTog) notifTog.setAttribute('aria-expanded', 'false');
            }
            const isOpen = !menu.hidden;
            menu.hidden = isOpen;
            toggle.setAttribute('aria-expanded', isOpen ? 'false' : 'true');
        });

        document.addEventListener('click', function (e) {
            if (!menu.hidden && !menu.contains(e.target) && e.target !== toggle && !toggle.contains(e.target)) {
                menu.hidden = true;
                toggle.setAttribute('aria-expanded', 'false');
            }
        });

        document.addEventListener('keydown', function (e) {
            if (e.key === 'Escape' && !menu.hidden) {
                menu.hidden = true;
                toggle.setAttribute('aria-expanded', 'false');
            }
        });
    }

    function initAnimatedCounters() {
        document.querySelectorAll('[data-crt-count]').forEach(function (el) {
            const target = parseFloat(el.getAttribute('data-crt-count') || '0');
            const isCurrency = el.getAttribute('data-crt-currency') === '1';
            if (!Number.isFinite(target) || target <= 0) return;

            const duration = 480;
            const startTime = performance.now();
            function tick(now) {
                const progress = Math.min(1, (now - startTime) / duration);
                const eased = 1 - Math.pow(1 - progress, 3);
                const current = target * eased;
                if (isCurrency) {
                    el.textContent = formatInrShort(progress >= 1 ? target : current);
                } else {
                    el.textContent = String(Math.round(progress >= 1 ? target : current));
                }
                if (progress < 1) requestAnimationFrame(tick);
            }
            requestAnimationFrame(tick);
        });
    }

    function initViewControllers() {
        document.querySelectorAll('[data-crt-collection]').forEach(function (root) {
            const key = root.getAttribute('data-crt-collection') || 'default';
            const perPage = parseInt(root.getAttribute('data-crt-per-page') || '15', 10) || 15;
            const totalDb = parseInt(root.getAttribute('data-crt-total-db') || '0', 10);
            const cardPane = root.querySelector('[data-crt-pane="card"]');
            const tablePane = root.querySelector('[data-crt-pane="table"]');
            const viewBtns = root.querySelectorAll('[data-crt-view-btn]');
            const searchInput = root.querySelector('[data-crt-search]');
            const categorySelect = root.querySelector('[data-crt-category-filter]');
            const platformSelect = root.querySelector('[data-crt-platform-filter]');
            const statusSelect = root.querySelector('[data-crt-status-filter]');
            const sortSelect = root.querySelector('[data-crt-sort]');
            const emptyBox = root.querySelector('[data-crt-filtered-empty]');
            const paginationBox = root.querySelector('[data-crt-pagination]');
            const countLabel = root.querySelector('[data-crt-count-label]');

            let cardItems = cardPane ? Array.from(cardPane.querySelectorAll('[data-crt-item]')) : [];
            let tableItems = tablePane ? Array.from(tablePane.querySelectorAll('[data-crt-item]')) : [];

            let activeView = 'card';
            try {
                const saved = localStorage.getItem('crt_view_' + key);
                if (saved === 'card' || saved === 'table') activeView = saved;
            } catch (e) { }

            let currentPage = 1;
            let expandedLimit = 0;

            function setView(mode) {
                activeView = mode === 'table' ? 'table' : 'card';
                try {
                    localStorage.setItem('crt_view_' + key, activeView);
                } catch (e) { }
                if (cardPane) cardPane.hidden = activeView !== 'card';
                if (tablePane) tablePane.hidden = activeView !== 'table';

                viewBtns.forEach(function (btn) {
                    const isActive = btn.getAttribute('data-crt-view-btn') === activeView;
                    btn.classList.toggle('active', isActive);
                    btn.setAttribute('aria-pressed', isActive ? 'true' : 'false');
                });
            }

            function applySorting() {
                if (!sortSelect) return;
                const mode = sortSelect.value || 'newest';
                const indices = cardItems.map(function (_, idx) { return idx; });
                indices.sort(function (a, b) {
                    const ea = cardItems[a];
                    const eb = cardItems[b];
                    if (mode === 'budget_desc') {
                        return (parseFloat(eb.getAttribute('data-sort-budget') || '0') - parseFloat(ea.getAttribute('data-sort-budget') || '0'));
                    }
                    if (mode === 'budget_asc') {
                        return (parseFloat(ea.getAttribute('data-sort-budget') || '0') - parseFloat(eb.getAttribute('data-sort-budget') || '0'));
                    }
                    if (mode === 'deadline_asc') {
                        return (parseInt(ea.getAttribute('data-sort-deadline') || '9999999999', 10) - parseInt(eb.getAttribute('data-sort-deadline') || '9999999999', 10));
                    }
                    if (mode === 'brand_asc') {
                        return (ea.getAttribute('data-sort-brand') || '').localeCompare(eb.getAttribute('data-sort-brand') || '');
                    }
                    return (parseInt(eb.getAttribute('data-sort-id') || '0', 10) - parseInt(ea.getAttribute('data-sort-id') || '0', 10));
                });
                const cardGrid = cardPane ? cardPane.querySelector('.crt-cards-grid') : null;
                const tableBody = tablePane ? tablePane.querySelector('tbody') : null;
                const sortedCards = [];
                const sortedRows = [];
                indices.forEach(function (idx) {
                    if (cardItems[idx]) {
                        sortedCards.push(cardItems[idx]);
                        if (cardGrid) cardGrid.appendChild(cardItems[idx]);
                    }
                    if (tableItems[idx]) {
                        sortedRows.push(tableItems[idx]);
                        if (tableBody) tableBody.appendChild(tableItems[idx]);
                    }
                });
                cardItems = sortedCards;
                tableItems = sortedRows;
            }

            function renderFiltered() {
                applySorting();
                const query = (searchInput ? searchInput.value : '').toLowerCase().trim();
                const category = (categorySelect ? categorySelect.value : 'all').toLowerCase().trim();
                const platform = (platformSelect ? platformSelect.value : 'all').toLowerCase().trim();
                const status = (statusSelect ? statusSelect.value : 'all').toLowerCase().trim();

                const matchingIndices = [];
                cardItems.forEach(function (el, idx) {
                    const hay = (el.getAttribute('data-search') || el.textContent || '').toLowerCase();
                    const rowCat = (el.getAttribute('data-category') || '').toLowerCase();
                    const rowPlat = (el.getAttribute('data-platform') || '').toLowerCase();
                    const rowStatus = (el.getAttribute('data-status') || '').toLowerCase();
                    const rowAppStatus = (el.getAttribute('data-app-status') || '').toLowerCase();

                    const okQuery = !query || hay.indexOf(query) !== -1;
                    const okCat = !category || category === 'all' || rowCat === category;
                    const okPlat = !platform || platform === 'all' || rowPlat === platform;
                    let okStatus = true;
                    if (status && status !== 'all') {
                        const rowTokens = rowStatus.split(/\s+/).filter(Boolean);
                        if (status.indexOf('app:') === 0) {
                            okStatus = rowAppStatus === status.slice(4);
                        } else if (status.indexOf('camp:') === 0) {
                            okStatus = rowStatus === status.slice(5) || rowTokens.indexOf(status.slice(5)) !== -1;
                        } else if (status === 'rejected_expired') {
                            okStatus = ['rejected', 'declined', 'expired'].indexOf(rowStatus) !== -1;
                        } else if (status === 'active_group') {
                            okStatus = ['accepted', 'awaiting-payment', 'funds-held', 'content-submitted', 'verifying', 'review-required', 'ready-for-release'].indexOf(rowStatus) !== -1;
                        } else {
                            okStatus = rowStatus === status || rowTokens.indexOf(status) !== -1 || rowAppStatus === status;
                        }
                    }
                    if (okQuery && okCat && okPlat && okStatus) matchingIndices.push(idx);
                });

                const matchedTotal = matchingIndices.length;
                const dbTotalDisplay = (!query && (!category || category === 'all') && (!platform || platform === 'all') && (!status || status === 'all') && totalDb > 0) ? totalDb : matchedTotal;
                const totalPages = Math.max(1, Math.ceil(matchedTotal / perPage));
                if (currentPage > totalPages) currentPage = totalPages;

                let start = 0;
                let end = 0;
                let visibleSlice = [];
                if (expandedLimit > 0 && currentPage === 1) {
                    start = 0;
                    end = Math.min(matchedTotal, expandedLimit);
                    visibleSlice = matchingIndices.slice(start, end);
                } else {
                    start = (currentPage - 1) * perPage;
                    end = Math.min(matchedTotal, start + perPage);
                    visibleSlice = matchingIndices.slice(start, end);
                }

                const visibleSet = new Set(visibleSlice);
                cardItems.forEach(function (el, idx) {
                    el.style.display = visibleSet.has(idx) ? '' : 'none';
                });
                tableItems.forEach(function (el, idx) {
                    el.style.display = visibleSet.has(idx) ? '' : 'none';
                });

                if (emptyBox) emptyBox.hidden = matchedTotal > 0;
                if (countLabel) {
                    if (matchedTotal === 0) {
                        countLabel.textContent = '0 of ' + dbTotalDisplay + ' total records';
                    } else {
                        countLabel.textContent = 'Showing ' + (start + 1) + '–' + end + ' of ' + dbTotalDisplay + ' records';
                    }
                }

                if (paginationBox) {
                    if (matchedTotal <= perPage) {
                        paginationBox.hidden = true;
                        paginationBox.innerHTML = '';
                    } else {
                        paginationBox.hidden = false;
                        const remaining = Math.max(0, matchedTotal - end);
                        let html = '<span style="font-size:0.8rem;color:#64748B;font-weight:600;">Showing ' + (start + 1) + '–' + end + ' of ' + dbTotalDisplay + ' database records (max ' + perPage + '/page)</span>';
                        html += '<div class="crt-page-buttons">';
                        if (currentPage === 1 && remaining > 0) {
                            html += '<button type="button" class="crt-btn-outline" style="padding:6px 12px;font-size:0.78rem;" data-crt-load-more>Load More (' + remaining + ' older)</button>';
                        }
                        html += '<button type="button" class="crt-page-btn" data-page="' + (currentPage - 1) + '" ' + (currentPage <= 1 ? 'disabled' : '') + '>&lsaquo; Prev</button>';
                        for (let p = 1; p <= totalPages; p++) {
                            html += '<button type="button" class="crt-page-btn ' + (p === currentPage ? 'active' : '') + '" data-page="' + p + '">' + p + '</button>';
                        }
                        html += '<button type="button" class="crt-page-btn" data-page="' + (currentPage + 1) + '" ' + (currentPage >= totalPages ? 'disabled' : '') + '>Next &rsaquo;</button>';
                        html += '</div>';
                        paginationBox.innerHTML = html;

                        const loadMoreBtn = paginationBox.querySelector('[data-crt-load-more]');
                        if (loadMoreBtn) {
                            loadMoreBtn.addEventListener('click', function () {
                                expandedLimit = (expandedLimit > 0 ? expandedLimit : perPage) + perPage;
                                renderFiltered();
                            });
                        }

                        paginationBox.querySelectorAll('[data-page]').forEach(function (pBtn) {
                            pBtn.addEventListener('click', function () {
                                const target = parseInt(pBtn.getAttribute('data-page') || '1', 10);
                                if (target >= 1 && target <= totalPages) {
                                    expandedLimit = 0;
                                    currentPage = target;
                                    renderFiltered();
                                }
                            });
                        });
                    }
                }
            }

            const filterPills = Array.from(root.querySelectorAll('[data-crt-filter-pill]'));
            function syncFilterPills(val) {
                filterPills.forEach(function (p) {
                    const active = (p.getAttribute('data-crt-filter-pill') || 'all') === val;
                    p.classList.toggle('active', active);
                    p.setAttribute('aria-pressed', active ? 'true' : 'false');
                });
            }
            filterPills.forEach(function (pill) {
                pill.addEventListener('click', function () {
                    const val = pill.getAttribute('data-crt-filter-pill') || 'all';
                    syncFilterPills(val);
                    if (statusSelect) {
                        statusSelect.value = val;
                    }
                    currentPage = 1;
                    expandedLimit = 0;
                    renderFiltered();
                });
            });

            viewBtns.forEach(function (btn) {
                btn.addEventListener('click', function () {
                    setView(btn.getAttribute('data-crt-view-btn'));
                });
            });
            if (searchInput) {
                searchInput.addEventListener('input', function () {
                    currentPage = 1;
                    expandedLimit = 0;
                    renderFiltered();
                });
            }
            if (categorySelect) {
                categorySelect.addEventListener('change', function () {
                    currentPage = 1;
                    expandedLimit = 0;
                    renderFiltered();
                });
            }
            if (platformSelect) {
                platformSelect.addEventListener('change', function () {
                    currentPage = 1;
                    expandedLimit = 0;
                    renderFiltered();
                });
            }
            if (sortSelect) {
                sortSelect.addEventListener('change', function () {
                    currentPage = 1;
                    renderFiltered();
                });
            }
            if (statusSelect) {
                statusSelect.addEventListener('change', function () {
                    syncFilterPills(statusSelect.value || 'all');
                    currentPage = 1;
                    expandedLimit = 0;
                    renderFiltered();
                });
            }

            try {
                const urlParams = new URLSearchParams(window.location.search);
                const reqStatus = (urlParams.get('status') || '').toLowerCase().trim();
                const mappedParam = reqStatus === 'active' ? 'active_group' : (reqStatus === 'completed' ? 'settled' : (reqStatus === 'rejected' && root.getAttribute('data-crt-collection') === 'offers_applications' ? 'rejected_expired' : reqStatus));
                if (mappedParam && statusSelect) {
                    const hasOpt = Array.from(statusSelect.options).some(function (o) { return o.value === mappedParam; });
                    if (hasOpt) {
                        statusSelect.value = mappedParam;
                        syncFilterPills(mappedParam);
                    }
                }
            } catch (e) { }

            const topSearch = document.getElementById('dashboardSearchInput');
            if (topSearch && searchInput) {
                topSearch.addEventListener('input', function () {
                    searchInput.value = topSearch.value;
                    currentPage = 1;
                    expandedLimit = 0;
                    renderFiltered();
                });
            }

            setView(activeView);
            renderFiltered();
        });
    }

    function initModals() {
        window.crtOpenModal = function (modalId) {
            const modal = document.getElementById(modalId);
            if (modal) {
                modal.classList.add('open');
                modal.setAttribute('aria-hidden', 'false');
            }
        };

        window.crtCloseModal = function (modalId) {
            const modal = document.getElementById(modalId);
            if (modal) {
                modal.classList.remove('open');
                modal.setAttribute('aria-hidden', 'true');
            }
        };

        document.querySelectorAll('[data-crt-close-modal]').forEach(function (btn) {
            btn.addEventListener('click', function () {
                const backdrop = btn.closest('.crt-modal-backdrop');
                if (backdrop) {
                    backdrop.classList.remove('open');
                    backdrop.setAttribute('aria-hidden', 'true');
                }
            });
        });

        document.querySelectorAll('.crt-modal-backdrop').forEach(function (backdrop) {
            backdrop.addEventListener('click', function (e) {
                if (e.target === backdrop) {
                    backdrop.classList.remove('open');
                    backdrop.setAttribute('aria-hidden', 'true');
                }
            });
        });

        document.addEventListener('keydown', function (e) {
            if (e.key === 'Escape') {
                document.querySelectorAll('.crt-modal-backdrop.open').forEach(function (m) {
                    m.classList.remove('open');
                    m.setAttribute('aria-hidden', 'true');
                });
            }
        });

        let activeDetailPayload = null;
        function openApplyModal(d) {
            if (!d || !d.id) return;
            const idEl = document.getElementById('crtApplyCampId');
            const logoEl = document.getElementById('crtApplyBrandLogo');
            const brandEl = document.getElementById('crtApplyBrandName');
            const titleEl = document.getElementById('crtApplyCampaignTitle');
            const catEl = document.getElementById('crtApplyCategory');
            const deadlineEl = document.getElementById('crtApplyDeadline');
            const platformEl = document.getElementById('crtApplyPlatform');
            const budgetEl = document.getElementById('crtApplyBudgetDisplay');
            const delivEl = document.getElementById('crtApplyDelivText');
            const reqEl = document.getElementById('crtApplyReqText');
            const delivCheck = document.getElementById('crtApplyDelivConfirm');
            const msgEl = document.getElementById('crtApplyMsg');
            if (!idEl) return;

            idEl.value = d.id;
            if (logoEl && d.brand_logo) logoEl.setAttribute('src', d.brand_logo);
            if (brandEl) brandEl.textContent = d.brand || 'Brand Sponsor';
            if (titleEl) titleEl.textContent = d.title || 'Campaign';
            if (catEl) catEl.textContent = d.category || 'General';
            if (deadlineEl) deadlineEl.textContent = d.deadline || 'Flexible';
            if (platformEl) platformEl.textContent = (d.platform || 'Social') + (d.retention ? ' • ' + d.retention + ' retention' : '');
            if (budgetEl) budgetEl.textContent = d.budget || '₹0.00';
            if (delivEl) delivEl.textContent = d.deliverable_type || 'Sponsored Deliverable';
            if (reqEl) reqEl.textContent = d.requirements ? d.requirements : 'Follow campaign guidelines and maintain post live during the retention window.';
            if (delivCheck) delivCheck.checked = false;
            if (msgEl && !msgEl.value.trim()) {
                msgEl.value = '';
            }
            window.crtCloseModal('crtCollabDetailModal');
            window.crtOpenModal('crtApplyModal');
        }

        function appBadgeMeta(raw) {
            const up = String(raw || '').toUpperCase();
            if (up === 'PENDING') return { label: 'Applied – Pending', cls: 'pending' };
            if (up === 'ACCEPTED') return { label: 'Application Approved', cls: 'accepted' };
            if (up === 'REJECTED' || up === 'DECLINED') return { label: 'Application Rejected', cls: 'rejected' };
            return null;
        }

        document.addEventListener('click', function (e) {
            const closeBtn = e.target.closest('[data-crt-close-modal]');
            if (closeBtn) {
                const backdrop = closeBtn.closest('.crt-modal-backdrop');
                if (backdrop) {
                    backdrop.classList.remove('open');
                    backdrop.setAttribute('aria-hidden', 'true');
                }
                return;
            }

            const applyTrigger = e.target.closest('[data-crt-open-apply]');
            if (applyTrigger) {
                try {
                    const d = JSON.parse(applyTrigger.getAttribute('data-crt-open-apply') || '{}');
                    openApplyModal(d);
                } catch (err) { }
                return;
            }

            if (e.target.closest('#crtCmApplyBtn')) {
                if (activeDetailPayload) openApplyModal(activeDetailPayload);
                return;
            }

            const collabBtn = e.target.closest('[data-crt-collab-detail]');
            if (collabBtn) {
                try {
                    const d = JSON.parse(collabBtn.getAttribute('data-crt-collab-detail') || '{}');
                    activeDetailPayload = d;
                    const titleEl = document.getElementById('crtCmTitle');
                    const catEl = document.getElementById('crtCmCategory');
                    const thumbEl = document.getElementById('crtCmThumb');
                    const logoEl = document.getElementById('crtCmBrandLogo');
                    const stEl = document.getElementById('crtCmStatus');
                    const brandEl = document.getElementById('crtCmBrand');
                    const budgetEl = document.getElementById('crtCmBudget');
                    const delivEl = document.getElementById('crtCmDeliverable');
                    const dlEl = document.getElementById('crtCmDeadline');
                    const platEl = document.getElementById('crtCmPlatform');
                    const descEl = document.getElementById('crtCmDesc');
                    const reqWrap = document.getElementById('crtCmReqWrap');
                    const reqEl = document.getElementById('crtCmReq');
                    const urlWrap = document.getElementById('crtCmUrlWrap');
                    const urlLink = document.getElementById('crtCmUrl');
                    const verifyEl = document.getElementById('crtCmVerifyLink');
                    const dispEl = document.getElementById('crtCmDisputeLink');
                    const contractEl = document.getElementById('crtCmContractLink');
                    const detailApplyBtn = document.getElementById('crtCmApplyBtn');
                    const modalRoot = document.getElementById('crtCollabDetailModal');
                    const base = modalRoot ? (modalRoot.getAttribute('data-base-url') || '') : '';

                    if (titleEl) titleEl.textContent = d.title || 'Campaign';
                    if (catEl) catEl.textContent = d.category || 'Sponsorship';
                    if (thumbEl && d.thumb) thumbEl.setAttribute('src', d.thumb);
                    if (logoEl && d.brand_logo) logoEl.setAttribute('src', d.brand_logo);

                    const appMeta = appBadgeMeta(d.app_status);
                    if (stEl) {
                        stEl.textContent = appMeta ? appMeta.label : (d.status || '');
                        stEl.className = 'crt-status-badge ' + (appMeta ? appMeta.cls : (d.statusKey || 'held'));
                    }
                    if (brandEl) brandEl.textContent = d.brand || '-';
                    if (budgetEl) budgetEl.textContent = d.budget || '-';
                    if (delivEl) delivEl.textContent = d.deliverable_type || 'Sponsored Deliverable';
                    if (dlEl) dlEl.textContent = d.deadline || 'Flexible';
                    if (platEl) platEl.textContent = (d.platform || '') + ' • ' + (d.retention || '');
                    if (descEl) descEl.textContent = d.description || 'No description provided.';
                    if (reqWrap && reqEl) {
                        if (d.requirements) { reqWrap.hidden = false; reqEl.textContent = d.requirements; }
                        else { reqWrap.hidden = true; }
                    }
                    if (urlWrap && urlLink) {
                        if (d.content_url) { urlWrap.hidden = false; urlLink.textContent = d.content_url; urlLink.setAttribute('href', d.content_url); }
                        else { urlWrap.hidden = true; }
                    }
                    if (d.is_available) {
                        if (verifyEl) verifyEl.style.display = 'none';
                        if (dispEl) dispEl.style.display = 'none';
                        if (contractEl) contractEl.style.display = 'none';
                        if (detailApplyBtn) detailApplyBtn.hidden = Boolean(d.app_status);
                    } else {
                        if (verifyEl) { verifyEl.style.display = ''; verifyEl.setAttribute('href', base + '/verification.php?campaign_id=' + (d.id || '')); }
                        if (dispEl) { dispEl.style.display = ''; dispEl.setAttribute('href', base + '/campaigns/view.php?id=' + (d.id || '') + '#dispute'); }
                        if (contractEl) { contractEl.style.display = ''; contractEl.setAttribute('href', base + '/contracts.php?id=' + (d.id || '')); }
                        if (detailApplyBtn) detailApplyBtn.hidden = true;
                    }
                    window.crtOpenModal('crtCollabDetailModal');
                } catch (err) { }
                return;
            }

            const offerBtn = e.target.closest('[data-crt-offer-detail]');
            if (offerBtn) {
                try {
                    const d = JSON.parse(offerBtn.getAttribute('data-crt-offer-detail') || '{}');
                    const modalRoot = document.getElementById('crtOfferDetailModal');
                    const base = modalRoot ? (modalRoot.getAttribute('data-base-url') || '') : '';
                    document.getElementById('crtOfferModalTitle').textContent = (d.type || 'Offer') + ' Details';
                    if (d.campaign_thumb) document.getElementById('crtOmThumb').setAttribute('src', d.campaign_thumb);
                    if (d.brand_logo) document.getElementById('crtOmBrandLogo').setAttribute('src', d.brand_logo);
                    document.getElementById('crtOmBrand').textContent = d.brand || '-';
                    document.getElementById('crtOmCampaignTitle').textContent = d.title || 'Campaign';
                    const statusEl = document.getElementById('crtOmStatus');
                    statusEl.textContent = d.status_label || d.status || 'Pending';
                    statusEl.className = 'crt-status-badge ' + String(d.status || 'pending').toLowerCase();
                    document.getElementById('crtOmCategory').textContent = d.category || 'General';
                    document.getElementById('crtOmAmount').textContent = d.amount || '-';
                    document.getElementById('crtOmCreator').textContent = d.creator || '-';
                    document.getElementById('crtOmMeta').textContent = (d.platform || '-') + ' • ' + (d.date || '');
                    const delivEl = document.getElementById('crtOmDeliverable');
                    if (delivEl) delivEl.textContent = d.deliverable_type || 'Sponsored Content';
                    const reachEl = document.getElementById('crtOmReach');
                    if (reachEl) reachEl.textContent = d.follower_reach || 'Any';
                    const retEl = document.getElementById('crtOmRetention');
                    if (retEl) retEl.textContent = (d.retention_period || '24 Hours') + ' • Due ' + (d.deadline || 'Flexible');
                    const escEl = document.getElementById('crtOmEscrowStatus');
                    if (escEl) escEl.textContent = d.escrow_funding_status || '—';
                    const descWrap = document.getElementById('crtOmDescWrap');
                    const descEl = document.getElementById('crtOmDesc');
                    if (descWrap && descEl) {
                        const combinedDesc = [d.description || '', d.requirements ? ('Requirements: ' + d.requirements) : ''].filter(Boolean).join('\n');
                        if (combinedDesc.trim()) {
                            descWrap.hidden = false;
                            descEl.textContent = combinedDesc;
                        } else {
                            descWrap.hidden = true;
                        }
                    }
                    document.getElementById('crtOmMessage').textContent = d.message || 'No additional message provided.';
                    const extraWrap = document.getElementById('crtOmExtraWrap');
                    const extraEl = document.getElementById('crtOmExtra');
                    if (extraWrap && extraEl) {
                        const parts = [];
                        if (d.follower_count) parts.push('Followers: ' + d.follower_count);
                        if (d.engagement_rate) parts.push('Engagement: ' + d.engagement_rate);
                        if (d.instagram_url) parts.push('Instagram: ' + d.instagram_url);
                        if (d.youtube_url) parts.push('YouTube: ' + d.youtube_url);
                        if (d.portfolio_url) parts.push('Portfolio: ' + d.portfolio_url);
                        if (d.experience) parts.push('Experience: ' + d.experience);
                        if (d.additional_message) parts.push('Notes: ' + d.additional_message);
                        if (parts.length > 0) {
                            extraWrap.hidden = false;
                            extraEl.textContent = parts.join(' • ');
                        } else {
                            extraWrap.hidden = true;
                        }
                    }
                    document.getElementById('crtOmContractLink').setAttribute('href', base + '/contracts.php?id=' + (d.campaign_id || ''));
                    window.crtOpenModal('crtOfferDetailModal');
                } catch (err) { }
                return;
            }

            const txBtn = e.target.closest('[data-crt-tx-detail]');
            if (txBtn) {
                try {
                    const d = JSON.parse(txBtn.getAttribute('data-crt-tx-detail') || '{}');
                    const modalRoot = document.getElementById('crtTxDetailModal');
                    const base = modalRoot ? (modalRoot.getAttribute('data-base-url') || '') : '';
                    document.getElementById('crtTxCampaign').textContent = d.campaign || 'Campaign Escrow';
                    const st = document.getElementById('crtTxStatus');
                    st.textContent = d.status || 'HELD';
                    st.className = 'crt-status-badge ' + (d.statusKey || 'held');
                    document.getElementById('crtTxRef').textContent = d.reference || '-';
                    document.getElementById('crtTxAmount').textContent = d.amount || '-';
                    document.getElementById('crtTxBrand').textContent = d.brand || '-';
                    document.getElementById('crtTxType').textContent = d.type || '-';
                    document.getElementById('crtTxDate').textContent = d.date || '-';
                    document.getElementById('crtTxId').textContent = '#' + (d.id || '0');
                    document.getElementById('crtTxNotes').textContent = d.notes || '-';
                    document.getElementById('crtTxContractLink').setAttribute('href', base + '/contracts.php?id=' + (d.campaign_id || ''));
                    window.crtOpenModal('crtTxDetailModal');
                } catch (err) { }
            }
        });
    }

    function showChartEmpty(canvasEl, message) {
        if (!canvasEl || !canvasEl.parentNode) return;
        canvasEl.style.display = 'none';
        let box = canvasEl.parentNode.querySelector('.crt-chart-empty');
        if (!box) {
            box = document.createElement('div');
            box.className = 'crt-chart-empty';
            canvasEl.parentNode.appendChild(box);
        }
        box.textContent = message;
    }

    function hideChartEmpty(canvasEl) {
        if (!canvasEl || !canvasEl.parentNode) return;
        canvasEl.style.display = 'block';
        const box = canvasEl.parentNode.querySelector('.crt-chart-empty');
        if (box) box.remove();
    }

    window.crtRenderOverviewCharts = function (data) {
        const earningsCtx = document.getElementById('crtEarningsChart');
        const appCtx = document.getElementById('crtApplicationsChart');
        const collabCtx = document.getElementById('crtCollaborationChart');

        if (!earningsCtx && !appCtx && !collabCtx) return;

        if (typeof Chart === 'undefined' || !data) {
            if (earningsCtx) showChartEmpty(earningsCtx, 'Chart library unavailable.');
            if (appCtx) showChartEmpty(appCtx, 'Chart library unavailable.');
            if (collabCtx) showChartEmpty(collabCtx, 'Chart library unavailable.');
            return;
        }

        window._crtCharts = window._crtCharts || {};
        ['earnings', 'apps', 'collab'].forEach(function (k) {
            if (window._crtCharts[k]) {
                try { window._crtCharts[k].destroy(); } catch (e) { }
                delete window._crtCharts[k];
            }
        });

        try {
            var pal = window.ctGetChartPalette ? window.ctGetChartPalette() : {
                isDark: false, text: '#0F172A', muted: '#64748B', grid: 'rgba(15, 23, 42, 0.07)', navyBar: '#061A38', borderColor: '#FFFFFF'
            };
            var primaryStroke = pal.isDark ? '#60A5FA' : '#061A38';

            if (earningsCtx && data.earnings) {
                const rel = (data.earnings.released || []).map(Number);
                const pen = (data.earnings.pending || []).map(Number);
                const sumEarnings = rel.reduce(function (a, b) { return a + b; }, 0) + pen.reduce(function (a, b) { return a + b; }, 0);
                const activeBuckets = rel.filter(function (v, idx) { return v > 0 || (pen[idx] || 0) > 0; }).length;

                if (sumEarnings <= 0) {
                    showChartEmpty(earningsCtx, 'No earnings recorded for this period yet.');
                } else if (activeBuckets <= 1) {
                    hideChartEmpty(earningsCtx);
                    const totalRel = Number(data.earnings.total_released || 0);
                    const totalPen = Number(data.earnings.total_pending || 0);
                    window._crtCharts.earnings = new Chart(earningsCtx, {
                        type: 'bar',
                        data: {
                            labels: ['Released Earnings', 'Held / Active Escrow'],
                            datasets: [{
                                label: 'INR Comparison',
                                data: [totalRel, totalPen],
                                backgroundColor: [primaryStroke, '#F2B705'],
                                dataCtFirstNavyBar: true,
                                borderRadius: 10,
                                borderSkipped: false,
                                barThickness: 28
                            }]
                        },
                        options: {
                            indexAxis: 'y',
                            responsive: true,
                            maintainAspectRatio: false,
                            animation: { duration: 520 },
                            plugins: {
                                legend: { display: false },
                                tooltip: {
                                    callbacks: {
                                        label: function (ctx) {
                                            return ' ' + ctx.label + ': ' + formatInrShort(ctx.parsed.x || 0);
                                        }
                                    }
                                }
                            },
                            scales: {
                                x: {
                                    beginAtZero: true,
                                    grid: { color: pal.grid },
                                    ticks: { color: pal.muted, callback: function (v) { return formatInrShort(v); }, font: { size: 11 } }
                                },
                                y: { grid: { display: false }, ticks: { color: pal.text, font: { size: 11.5, weight: '700' } } }
                            }
                        }
                    });
                } else {
                    hideChartEmpty(earningsCtx);
                    const ctx2d = earningsCtx.getContext('2d');
                    const grad = ctx2d ? ctx2d.createLinearGradient(0, 0, 0, 220) : (pal.isDark ? 'rgba(96, 165, 250, 0.22)' : 'rgba(6, 26, 56, 0.14)');
                    if (grad && typeof grad.addColorStop === 'function') {
                        grad.addColorStop(0, pal.isDark ? 'rgba(96, 165, 250, 0.28)' : 'rgba(6, 26, 56, 0.20)');
                        grad.addColorStop(1, pal.isDark ? 'rgba(96, 165, 250, 0.02)' : 'rgba(6, 26, 56, 0.01)');
                    }
                    window._crtCharts.earnings = new Chart(earningsCtx, {
                        type: 'line',
                        data: {
                            labels: data.earnings.labels || [],
                            datasets: [
                                {
                                    label: 'Released Earnings (₹)',
                                    data: rel,
                                    borderColor: primaryStroke,
                                    backgroundColor: grad,
                                    dataCtThemeNavy: true,
                                    borderWidth: 2.8,
                                    tension: 0.34,
                                    fill: true,
                                    pointRadius: 4.5,
                                    pointHoverRadius: 7,
                                    pointBackgroundColor: primaryStroke,
                                    pointBorderColor: pal.borderColor || '#FFFFFF',
                                    pointBorderWidth: 2
                                },
                                {
                                    label: 'Held / Pending (₹)',
                                    data: pen,
                                    borderColor: '#FFB800',
                                    backgroundColor: 'rgba(255, 184, 0, 0.14)',
                                    borderWidth: 2.5,
                                    borderDash: [5, 4],
                                    tension: 0.34,
                                    fill: false,
                                    pointRadius: 4.5,
                                    pointHoverRadius: 7,
                                    pointBackgroundColor: '#FFB800',
                                    pointBorderColor: pal.borderColor || '#FFFFFF',
                                    pointBorderWidth: 2
                                }
                            ]
                        },
                        options: {
                            responsive: true,
                            maintainAspectRatio: false,
                            interaction: { mode: 'index', intersect: false },
                            animation: { duration: 500 },
                            plugins: {
                                legend: { display: true, position: 'bottom', labels: { boxWidth: 12, font: { size: 11, weight: '600' }, color: pal.text } },
                                tooltip: {
                                    callbacks: {
                                        label: function (ctx) {
                                            return ' ' + ctx.dataset.label + ': ' + formatInrShort(ctx.parsed.y);
                                        }
                                    }
                                }
                            },
                            scales: {
                                x: { grid: { display: false }, ticks: { color: pal.muted, font: { size: 11 } } },
                                y: {
                                    beginAtZero: true,
                                    ticks: {
                                        color: pal.muted,
                                        callback: function (v) { return formatInrShort(v); },
                                        font: { size: 11 }
                                    },
                                    grid: { color: pal.grid }
                                }
                            }
                        }
                    });
                }
            }

            if (appCtx && data.applications) {
                const a = data.applications;
                const totalApps = (a.pending || 0) + (a.accepted || 0) + (a.rejected || 0);
                if (totalApps <= 0) {
                    showChartEmpty(appCtx, 'No applications submitted in this period.');
                } else {
                    hideChartEmpty(appCtx);
                    window._crtCharts.apps = new Chart(appCtx, {
                        type: 'doughnut',
                        data: {
                            labels: ['Pending', 'Accepted', 'Rejected'],
                            datasets: [{
                                data: [a.pending || 0, a.accepted || 0, a.rejected || 0],
                                backgroundColor: ['#F2B705', '#15803D', '#DC2626'],
                                borderColor: pal.borderColor || '#FFFFFF',
                                borderWidth: 3,
                                hoverOffset: 6
                            }]
                        },
                        options: {
                            responsive: true,
                            maintainAspectRatio: false,
                            cutout: '64%',
                            animation: { duration: 500 },
                            plugins: {
                                legend: { display: true, position: 'bottom', labels: { boxWidth: 12, font: { size: 11, weight: '600' }, color: pal.text } },
                                tooltip: {
                                    callbacks: {
                                        label: function (ctx) {
                                            return ' ' + ctx.label + ': ' + ctx.parsed + ' application(s)';
                                        }
                                    }
                                }
                            }
                        }
                    });
                }
            }

            if (collabCtx && data.collaborations) {
                const c = data.collaborations;
                const totalC = (c.active || 0) + (c.completed || 0) + (c.pending || 0);
                if (totalC <= 0) {
                    showChartEmpty(collabCtx, 'No collaborations recorded in this period.');
                } else {
                    hideChartEmpty(collabCtx);
                    window._crtCharts.collab = new Chart(collabCtx, {
                        type: 'bar',
                        data: {
                            labels: ['Active', 'Completed', 'Pending'],
                            datasets: [{
                                label: 'Collaborations',
                                data: [c.active || 0, c.completed || 0, c.pending || 0],
                                backgroundColor: [primaryStroke, '#15803D', '#F2B705'],
                                dataCtFirstNavyBar: true,
                                borderRadius: 7,
                                maxBarThickness: 38
                            }]
                        },
                        options: {
                            responsive: true,
                            maintainAspectRatio: false,
                            animation: { duration: 500 },
                            plugins: {
                                legend: { display: false },
                                tooltip: {
                                    callbacks: {
                                        label: function (ctx) {
                                            return ' ' + ctx.label + ': ' + ctx.parsed.y + ' campaign(s)';
                                        }
                                    }
                                }
                            },
                            scales: {
                                x: { grid: { display: false }, ticks: { color: pal.muted, font: { size: 11, weight: '600' } } },
                                y: {
                                    beginAtZero: true,
                                    ticks: { stepSize: 1, precision: 0, color: pal.muted, font: { size: 11 } },
                                    grid: { color: pal.grid }
                                }
                            }
                        }
                    });
                }
            }
        } catch (err) {
            if (window.console && console.error) {
                console.error('[CreatorTrust Charts]', err);
            }
        }
    };

    function closeHeaderUtilityMenus() {
        var notifDd = document.getElementById('crtNotifDropdown');
        var notifTog = document.getElementById('crtNotifBellToggle');
        if (notifDd && !notifDd.hidden) {
            notifDd.hidden = true;
            if (notifTog) notifTog.setAttribute('aria-expanded', 'false');
        }
        var profDd = document.getElementById('crtProfileDropdown');
        var profTog = document.getElementById('crtProfileMenuToggle');
        if (profDd && !profDd.hidden) {
            profDd.hidden = true;
            if (profTog) profTog.setAttribute('aria-expanded', 'false');
        }
    }

    function initHorizontalNav() {
        var toggleBtn = document.getElementById('crtHorizNavToggle');
        var navEl = document.getElementById('crtHorizNav');
        var dropdownItems = Array.prototype.slice.call(document.querySelectorAll('[data-crt-nav-dropdown]'));
        var topLevelLinks = Array.prototype.slice.call(document.querySelectorAll('#crtHorizNav .crt-nav-link'));

        function closeAllNavDropdowns(exceptWrap) {
            dropdownItems.forEach(function (wrap) {
                if (wrap === exceptWrap) return;
                wrap.classList.remove('open');
                var trig = wrap.querySelector('.crt-nav-trigger');
                var menu = wrap.querySelector('.crt-nav-dropdown');
                if (trig) trig.setAttribute('aria-expanded', 'false');
                if (menu) menu.hidden = true;
            });
        }
        window.crtCloseNavDropdowns = closeAllNavDropdowns;

        function setDropdownOpen(wrap, openState) {
            var trig = wrap.querySelector('.crt-nav-trigger');
            var menu = wrap.querySelector('.crt-nav-dropdown');
            if (!trig || !menu) return;
            if (openState) {
                closeHeaderUtilityMenus();
                closeAllNavDropdowns(wrap);
                wrap.classList.add('open');
                trig.setAttribute('aria-expanded', 'true');
                menu.hidden = false;
            } else {
                wrap.classList.remove('open');
                trig.setAttribute('aria-expanded', 'false');
                menu.hidden = true;
            }
        }

        dropdownItems.forEach(function (wrap) {
            var trig = wrap.querySelector('.crt-nav-trigger');
            var menu = wrap.querySelector('.crt-nav-dropdown');
            if (!trig || !menu) return;

            // Enforce clean closed DOM state at startup
            wrap.classList.remove('open');
            trig.setAttribute('aria-expanded', 'false');
            menu.hidden = true;

            trig.addEventListener('click', function (e) {
                e.preventDefault();
                e.stopPropagation();
                var willOpen = !wrap.classList.contains('open');
                setDropdownOpen(wrap, willOpen);
            });

            trig.addEventListener('keydown', function (e) {
                var subLinks = Array.prototype.slice.call(menu.querySelectorAll('.crt-nav-subitem'));
                if (e.key === 'ArrowDown') {
                    e.preventDefault();
                    setDropdownOpen(wrap, true);
                    if (subLinks.length > 0) subLinks[0].focus();
                } else if (e.key === 'ArrowUp') {
                    e.preventDefault();
                    setDropdownOpen(wrap, true);
                    if (subLinks.length > 0) subLinks[subLinks.length - 1].focus();
                } else if (e.key === 'Escape') {
                    e.preventDefault();
                    setDropdownOpen(wrap, false);
                }
            });

            menu.addEventListener('click', function (e) {
                e.stopPropagation();
            });

            var subLinks = Array.prototype.slice.call(menu.querySelectorAll('.crt-nav-subitem'));
            subLinks.forEach(function (subLink, idx) {
                subLink.addEventListener('click', function () {
                    closeAllNavDropdowns(null);
                    if (navEl && navEl.classList.contains('open')) {
                        navEl.classList.remove('open');
                        if (toggleBtn) toggleBtn.setAttribute('aria-expanded', 'false');
                    }
                });
                subLink.addEventListener('keydown', function (e) {
                    if (e.key === 'ArrowDown') {
                        e.preventDefault();
                        subLinks[(idx + 1) % subLinks.length].focus();
                    } else if (e.key === 'ArrowUp') {
                        e.preventDefault();
                        subLinks[(idx - 1 + subLinks.length) % subLinks.length].focus();
                    } else if (e.key === 'Home') {
                        e.preventDefault();
                        subLinks[0].focus();
                    } else if (e.key === 'End') {
                        e.preventDefault();
                        subLinks[subLinks.length - 1].focus();
                    } else if (e.key === 'Escape') {
                        e.preventDefault();
                        setDropdownOpen(wrap, false);
                        trig.focus();
                    } else if (e.key === 'Tab') {
                        // Allow natural tabbing; close if moving past ends
                        if (!e.shiftKey && idx === subLinks.length - 1) {
                            setDropdownOpen(wrap, false);
                        } else if (e.shiftKey && idx === 0) {
                            setDropdownOpen(wrap, false);
                        }
                    }
                });
            });
        });

        topLevelLinks.forEach(function (link, idx) {
            link.addEventListener('keydown', function (e) {
                if (e.key === 'ArrowRight') {
                    e.preventDefault();
                    closeAllNavDropdowns(null);
                    topLevelLinks[(idx + 1) % topLevelLinks.length].focus();
                } else if (e.key === 'ArrowLeft') {
                    e.preventDefault();
                    closeAllNavDropdowns(null);
                    topLevelLinks[(idx - 1 + topLevelLinks.length) % topLevelLinks.length].focus();
                }
            });
        });

        document.addEventListener('pointerdown', function (e) {
            if (!e.target.closest('[data-crt-nav-dropdown]')) {
                closeAllNavDropdowns(null);
            }
            if (navEl && navEl.classList.contains('open') && !e.target.closest('.crt-top-shell')) {
                navEl.classList.remove('open');
                if (toggleBtn) toggleBtn.setAttribute('aria-expanded', 'false');
            }
        });

        document.addEventListener('click', function (e) {
            if (!e.target.closest('[data-crt-nav-dropdown]')) {
                closeAllNavDropdowns(null);
            }
            if (navEl && navEl.classList.contains('open') && !e.target.closest('.crt-top-shell')) {
                navEl.classList.remove('open');
                if (toggleBtn) toggleBtn.setAttribute('aria-expanded', 'false');
            }
        });

        document.addEventListener('keydown', function (e) {
            if (e.key === 'Escape') {
                closeAllNavDropdowns(null);
                if (navEl && navEl.classList.contains('open')) {
                    navEl.classList.remove('open');
                    if (toggleBtn) toggleBtn.setAttribute('aria-expanded', 'false');
                    if (toggleBtn) toggleBtn.focus();
                }
            }
        });

        if (toggleBtn && navEl) {
            toggleBtn.addEventListener('click', function (e) {
                e.stopPropagation();
                closeAllNavDropdowns(null);
                var isOpen = navEl.classList.toggle('open');
                toggleBtn.setAttribute('aria-expanded', isOpen ? 'true' : 'false');
            });
        }
    }

    function initCreatorNotifDropdown() {
        const toggle = document.getElementById('crtNotifBellToggle');
        const dropdown = document.getElementById('crtNotifDropdown');
        if (!toggle || !dropdown) return;

        const csrf = dropdown.getAttribute('data-csrf') || '';
        const endpoint = dropdown.getAttribute('data-endpoint') || 'notifications.php';

        function syncCreatorBadges(cnt) {
            const c = Math.max(0, Number(cnt || 0));
            const b = document.getElementById('crtHeaderNotifBadge');
            if (b) {
                b.style.display = c > 0 ? '' : 'none';
                b.textContent = String(c);
            }
            const dc = document.getElementById('crtDropUnreadCount');
            if (dc) dc.textContent = String(c);
            const ma = document.getElementById('crtDropMarkAllRead');
            if (ma) ma.disabled = c <= 0;
        }

        function postNotif(field, val) {
            const fd = new FormData();
            fd.append('csrf_token', csrf);
            fd.append(field, String(val));
            fd.append('ajax', '1');
            return fetch(endpoint, { method: 'POST', body: fd, credentials: 'same-origin', keepalive: true })
                .then(function (r) { return r.json(); });
        }

        toggle.addEventListener('click', function (e) {
            e.stopPropagation();
            if (window.crtCloseNavDropdowns) window.crtCloseNavDropdowns(null);
            const profDd = document.getElementById('crtProfileDropdown');
            const profTog = document.getElementById('crtProfileMenuToggle');
            if (profDd && !profDd.hidden) {
                profDd.hidden = true;
                if (profTog) profTog.setAttribute('aria-expanded', 'false');
            }
            const isOpen = !dropdown.hidden;
            dropdown.hidden = isOpen;
            toggle.setAttribute('aria-expanded', isOpen ? 'false' : 'true');
        });

        document.addEventListener('click', function (e) {
            if (!dropdown.hidden && !dropdown.contains(e.target) && e.target !== toggle && !toggle.contains(e.target)) {
                dropdown.hidden = true;
                toggle.setAttribute('aria-expanded', 'false');
            }
        });

        document.addEventListener('keydown', function (e) {
            if (e.key === 'Escape' && !dropdown.hidden) {
                dropdown.hidden = true;
                toggle.setAttribute('aria-expanded', 'false');
            }
        });

        dropdown.addEventListener('click', function (e) {
            const readBtn = e.target.closest('[data-crt-drop-read]');
            if (readBtn) {
                e.preventDefault();
                e.stopPropagation();
                const rid = readBtn.getAttribute('data-crt-drop-read');
                postNotif('mark_read_id', rid).then(function (data) {
                    if (data && data.success) {
                        const item = dropdown.querySelector('[data-notif-item="' + rid + '"]');
                        if (item) item.classList.remove('unread');
                        readBtn.remove();
                        syncCreatorBadges(data.unread_count);
                    }
                }).catch(function () {});
                return;
            }
            const disBtn = e.target.closest('[data-crt-drop-dismiss]');
            if (disBtn) {
                e.preventDefault();
                e.stopPropagation();
                const did = disBtn.getAttribute('data-crt-drop-dismiss');
                postNotif('dismiss_notif_id', did).then(function (data) {
                    if (data && data.success) {
                        const item = dropdown.querySelector('[data-notif-item="' + did + '"]');
                        if (item) item.remove();
                        syncCreatorBadges(data.unread_count);
                    }
                }).catch(function () {});
                return;
            }
            const openLink = e.target.closest('[data-notif-open]');
            if (openLink) {
                const oid = openLink.getAttribute('data-notif-open');
                if (oid) postNotif('mark_read_id', oid).catch(function () {});
            }
        });

        const markAll = document.getElementById('crtDropMarkAllRead');
        if (markAll) {
            markAll.addEventListener('click', function (e) {
                e.preventDefault();
                postNotif('mark_all_read', '1').then(function (data) {
                    if (data && data.success) {
                        dropdown.querySelectorAll('.crt-notif-drop-item.unread').forEach(function (el) { el.classList.remove('unread'); });
                        dropdown.querySelectorAll('[data-crt-drop-read]').forEach(function (el) { el.remove(); });
                        syncCreatorBadges(data.unread_count);
                    }
                }).catch(function () {});
            });
        }

        function escapeCrt(s) {
            return String(s == null ? '' : s)
                .replace(/&/g, '&amp;')
                .replace(/</g, '&lt;')
                .replace(/>/g, '&gt;')
                .replace(/"/g, '&quot;')
                .replace(/'/g, '&#39;');
        }
        const pollUrl = endpoint.replace(/notifications\.php.*$/i, 'notifications_poll.php');
        function refreshLiveCreatorNotifs() {
            if (document.visibilityState === 'hidden') return;
            fetch(pollUrl, { credentials: 'same-origin' })
                .then(function (r) { return r.ok ? r.json() : null; })
                .then(function (data) {
                    if (!data || !data.success || data.role !== 'creator') return;
                    syncCreatorBadges(data.unread_count);
                    const listEl = document.getElementById('crtNotifDropList');
                    if (listEl && Array.isArray(data.notifications)) {
                        if (!data.notifications.length) {
                            listEl.innerHTML = '<div class="crt-notif-drop-empty">You\'re all caught up!</div>';
                        } else {
                            listEl.innerHTML = data.notifications.map(function (n) {
                                const unreadCls = n.is_read ? '' : ' unread';
                                const readBtn = n.is_read ? '' : '<button type="button" class="crt-notif-mini-btn" data-crt-drop-read="' + Number(n.id) + '" title="Mark Read">&check;</button>';
                                return '<div class="crt-notif-drop-item' + unreadCls + '" data-notif-item="' + Number(n.id) + '">' +
                                    '<a href="' + escapeCrt(n.link || 'notifications.php') + '" class="crt-notif-drop-link" data-notif-open="' + Number(n.id) + '">' +
                                        '<div class="crt-notif-drop-title">' + escapeCrt(n.title || 'Update') + '</div>' +
                                        '<div class="crt-notif-drop-msg">' + escapeCrt(n.message || '') + '</div>' +
                                        '<div class="crt-notif-drop-time">' + escapeCrt(n.created_at_formatted || 'Recent') + '</div>' +
                                    '</a>' +
                                    '<div class="crt-notif-drop-btns">' + readBtn +
                                        '<button type="button" class="crt-notif-mini-btn" data-crt-drop-dismiss="' + Number(n.id) + '" title="Dismiss">&times;</button>' +
                                    '</div>' +
                                '</div>';
                            }).join('');
                        }
                    }
                }).catch(function () {});
        }
        setInterval(refreshLiveCreatorNotifs, 12000);
        document.addEventListener('visibilitychange', function () {
            if (document.visibilityState === 'visible') refreshLiveCreatorNotifs();
        });
    }

    function boot() {
        initHorizontalNav();
        initProfileDropdown();
        initCreatorNotifDropdown();
        initAnimatedCounters();
        initViewControllers();
        initModals();
        if (window.__CRT_OVERVIEW_CHART_DATA) {
            window.crtRenderOverviewCharts(window.__CRT_OVERVIEW_CHART_DATA);
        }
    }

    if (document.readyState === 'loading') {
        document.addEventListener('DOMContentLoaded', boot);
    } else {
        boot();
    }
})();
