/**
 * CreatorTrust — Brand Sponsor Dashboard Interactions
 * Handles header profile menu, modals, creator/campaign/application detail loaders,
 * client-side table filtering, and Chart.js initialization.
 */
(function () {
    'use strict';

    function initBrandDropdown() {
        var toggle = document.getElementById('brdProfileMenuToggle');
        var menu = document.getElementById('brdProfileDropdown');
        if (!toggle || !menu) return;

        toggle.addEventListener('click', function (e) {
            e.stopPropagation();
            var isOpen = !menu.hidden;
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

    function openModal(id) {
        var el = document.getElementById(id);
        if (!el) return;
        if (el.parentNode !== document.body) {
            document.body.appendChild(el);
        }
        el.classList.add('open');
        document.body.style.overflow = 'hidden';
    }

    function closeModal(id) {
        var el = document.getElementById(id);
        if (!el) return;
        el.classList.remove('open');
        document.body.style.overflow = '';
    }

    function closeAllModals() {
        document.querySelectorAll('.brd-modal-backdrop.open').forEach(function (el) {
            el.classList.remove('open');
        });
        document.body.style.overflow = '';
    }

    function initModals() {
        document.addEventListener('click', function (e) {
            var closeTrigger = e.target.closest('[data-brd-close-modal]');
            if (closeTrigger) {
                closeModal(closeTrigger.getAttribute('data-brd-close-modal'));
                return;
            }
            if (e.target.classList && e.target.classList.contains('brd-modal-backdrop')) {
                closeModal(e.target.id);
            }
        });

        document.addEventListener('keydown', function (e) {
            if (e.key === 'Escape') {
                closeAllModals();
            }
        });
    }

    function initTopSearch() {
        var topInput = document.getElementById('brandSearchInput');
        if (!topInput) return;
        topInput.addEventListener('input', function () {
            var q = topInput.value.trim().toLowerCase();
            var rows = document.querySelectorAll('[data-brd-searchable]');
            rows.forEach(function (row) {
                var hay = (row.getAttribute('data-brd-searchable') || row.textContent || '').toLowerCase();
                row.style.display = (q === '' || hay.indexOf(q) !== -1) ? '' : 'none';
            });
        });
    }

    function initHorizontalNav() {
        var toggleBtn = document.getElementById('brdHorizNavToggle');
        var navEl = document.getElementById('brdHorizNav');
        var dropdownItems = Array.prototype.slice.call(document.querySelectorAll('[data-brd-nav-dropdown]'));

        var closeTimers = new WeakMap();

        function cancelCloseTimer(wrap) {
            var tId = closeTimers.get(wrap);
            if (tId) {
                clearTimeout(tId);
                closeTimers.delete(wrap);
            }
        }

        function setDropdownState(wrap, openState, pinned) {
            cancelCloseTimer(wrap);
            var trig = wrap.querySelector('.brd-nav-trigger');
            var menu = wrap.querySelector('.brd-nav-dropdown');
            wrap.classList.toggle('open', openState);
            wrap.dataset.pinned = (openState && pinned) ? '1' : '0';
            if (trig) trig.setAttribute('aria-expanded', openState ? 'true' : 'false');
            if (menu) menu.hidden = !openState;
        }

        function closeAllNavDropdowns(exceptWrap) {
            dropdownItems.forEach(function (wrap) {
                if (wrap === exceptWrap) return;
                setDropdownState(wrap, false, false);
            });
        }

        dropdownItems.forEach(function (wrap) {
            var trig = wrap.querySelector('.brd-nav-trigger');
            var menu = wrap.querySelector('.brd-nav-dropdown');
            if (!trig || !menu) return;

            trig.addEventListener('click', function (e) {
                e.preventDefault();
                e.stopPropagation();
                var isPinnedOpen = wrap.classList.contains('open') && wrap.dataset.pinned === '1';
                var willOpen = !isPinnedOpen;
                closeAllNavDropdowns(wrap);
                setDropdownState(wrap, willOpen, willOpen);
            });

            wrap.addEventListener('mouseenter', function () {
                if (window.innerWidth > 1024) {
                    cancelCloseTimer(wrap);
                    closeAllNavDropdowns(wrap);
                    setDropdownState(wrap, true, wrap.dataset.pinned === '1');
                }
            });

            menu.addEventListener('mouseenter', function () {
                if (window.innerWidth > 1024) {
                    cancelCloseTimer(wrap);
                }
            });

            wrap.addEventListener('mouseleave', function () {
                if (window.innerWidth > 1024 && wrap.dataset.pinned !== '1') {
                    cancelCloseTimer(wrap);
                    var tid = setTimeout(function () {
                        if (wrap.dataset.pinned !== '1') {
                            setDropdownState(wrap, false, false);
                        }
                    }, 240);
                    closeTimers.set(wrap, tid);
                }
            });

            menu.querySelectorAll('a').forEach(function (subLink) {
                subLink.addEventListener('click', function () {
                    closeAllNavDropdowns(null);
                    if (navEl && navEl.classList.contains('open')) {
                        navEl.classList.remove('open');
                        if (toggleBtn) toggleBtn.setAttribute('aria-expanded', 'false');
                    }
                });
            });
        });

        document.addEventListener('click', function (e) {
            if (!e.target.closest('[data-brd-nav-dropdown]')) {
                closeAllNavDropdowns(null);
            }
            if (navEl && navEl.classList.contains('open') && !e.target.closest('.brd-top-shell')) {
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
                }
            }
        });

        if (toggleBtn && navEl) {
            toggleBtn.addEventListener('click', function (e) {
                e.stopPropagation();
                var isOpen = navEl.classList.toggle('open');
                toggleBtn.setAttribute('aria-expanded', isOpen ? 'true' : 'false');
            });
        }
    }

    function initMobileSidebar() {
        var btn = document.getElementById('mobileMenuToggle');
        var sb = document.getElementById('appSidebar');
        if (!btn || !sb) return;
        btn.addEventListener('click', function () {
            sb.classList.toggle('open');
        });
    }

    function escapeHtml(s) {
        return String(s == null ? '' : s)
            .replace(/&/g, '&amp;')
            .replace(/</g, '&lt;')
            .replace(/>/g, '&gt;')
            .replace(/"/g, '&quot;')
            .replace(/'/g, '&#39;');
    }

    window.brdOpenModal = openModal;
    window.brdCloseModal = closeModal;
    window.brdEscapeHtml = escapeHtml;

    function populateInviteModalState(creatorId, creatorName, creatorHandle, offersList, freshCampaigns) {
        var idField = document.getElementById('brdInviteCreatorId');
        var nameField = document.getElementById('brdInviteCreatorLabel');
        var existingBox = document.getElementById('brdInviteExistingBox');
        var sel = document.getElementById('brdInviteCampaignSelect');
        var emptyBox = document.getElementById('brdInviteEmptyState');
        var invFormEl = document.getElementById('brdInviteForm');
        var errBox = document.getElementById('brdInviteFormErr');
        var msgBox = document.getElementById('brdInviteMessage');
        var submitBtn = document.getElementById('brdInviteSubmitBtn');
        if (errBox) { errBox.hidden = true; errBox.textContent = ''; }
        if (msgBox) msgBox.value = '';
        if (idField) idField.value = String(creatorId || '');
        if (nameField) nameField.textContent = (creatorName || 'Creator') + (creatorHandle ? ' (' + creatorHandle + ')' : '');

        if (sel && Array.isArray(freshCampaigns)) {
            sel.innerHTML = '';
            freshCampaigns.forEach(function (c) {
                var cidNum = Number(c.id || 0);
                if (cidNum <= 0) return;
                var opt = document.createElement('option');
                opt.value = String(cidNum);
                var lbl = c.label || (c.title + ' (' + (c.budget_formatted || '') + ')');
                opt.setAttribute('data-base-label', lbl);
                opt.textContent = lbl;
                sel.appendChild(opt);
            });
        }

        var hasAnyOption = !!(sel && sel.options.length > 0);
        if (emptyBox && invFormEl) {
            emptyBox.hidden = hasAnyOption;
            invFormEl.hidden = !hasAnyOption;
        }

        var activeByCamp = {};
        if (Array.isArray(offersList)) {
            offersList.forEach(function (o) {
                activeByCamp[String(o.campaign_id)] = o;
            });
        }
        if (sel && hasAnyOption) {
            Array.prototype.slice.call(sel.options).forEach(function (opt) {
                var baseLbl = opt.getAttribute('data-base-label') || opt.textContent;
                var o = activeByCamp[String(opt.value)];
                var oSt = o ? String(o.status || '').toUpperCase() : '';
                if (o && (oSt === 'PENDING' || oSt === 'ACCEPTED')) {
                    opt.textContent = baseLbl + ' [' + (o.offer_type || 'INVITATION') + ': ' + oSt + ']';
                    opt.disabled = true;
                } else {
                    opt.textContent = o ? (baseLbl + ' [Previous: ' + oSt + ']') : baseLbl;
                    opt.disabled = false;
                }
            });
            var firstEnabled = Array.prototype.find.call(sel.options, function (opt) { return !opt.disabled; });
            if (firstEnabled) {
                sel.value = firstEnabled.value;
            } else {
                sel.selectedIndex = -1;
                if (errBox) {
                    errBox.hidden = false;
                    errBox.textContent = 'This creator already has an active or pending invitation for all eligible campaigns.';
                }
            }
            if (submitBtn) submitBtn.disabled = !firstEnabled;
        } else if (submitBtn) {
            submitBtn.disabled = true;
        }
        if (existingBox) {
            if (Array.isArray(offersList) && offersList.length) {
                existingBox.hidden = false;
                existingBox.innerHTML = '<div style="font-size:0.76rem;font-weight:700;color:#475569;margin-bottom:6px;">Existing Collaboration History With This Creator:</div>' +
                    '<div style="display:flex;flex-wrap:wrap;gap:6px;">' +
                    offersList.map(function (o) {
                        var st = String(o.status || 'PENDING').toUpperCase();
                        var cls = st === 'ACCEPTED' ? 'accepted' : ((st === 'DECLINED' || st === 'REJECTED') ? 'rejected' : 'pending');
                        return '<span class="brd-badge ' + cls + '" style="font-size:0.72rem;">' + escapeHtml(o.campaign_title || ('Campaign #' + o.campaign_id)) + ' &bull; ' + escapeHtml(st) + '</span>';
                    }).join('') +
                    '</div>';
            } else {
                existingBox.hidden = true;
                existingBox.innerHTML = '';
            }
        }
    }

    function resolveBrandApiBase(baseUrl) {
        if (typeof window !== 'undefined' && window.location && /\/brand\.php/i.test(window.location.pathname || '')) {
            return window.location.pathname.replace(/\/brand\.php.*$/i, '');
        }
        return String(baseUrl || '').replace(/\/+$/, '');
    }

    window.brdOpenInviteModal = function (creatorId, creatorName, creatorHandle, offersList) {
        populateInviteModalState(creatorId, creatorName, creatorHandle, offersList || [], null);
        openModal('brdInviteModal');
        var apiBase = resolveBrandApiBase('');
        var url = (apiBase ? (apiBase + '/brand.php') : 'brand.php') + '?tab=creators&invitable_campaigns_json=1&creator_id=' + encodeURIComponent(String(creatorId || 0));
        fetch(url, { credentials: 'same-origin' })
            .then(function (r) { return r.ok ? r.json() : null; })
            .then(function (data) {
                if (!data || !data.success) return;
                var curCid = document.getElementById('brdInviteCreatorId');
                if (curCid && String(curCid.value) !== String(creatorId || '')) return;
                var mergedHistory = Array.isArray(data.history) ? data.history : (offersList || []);
                populateInviteModalState(creatorId, creatorName, creatorHandle, mergedHistory, data.campaigns || []);
                document.querySelectorAll('[data-brd-invite-creator="' + String(creatorId || '') + '"]').forEach(function (btn) {
                    try { btn.setAttribute('data-brd-invite-offers', JSON.stringify(mergedHistory)); } catch (e) {}
                });
            })
            .catch(function () {});
    };

    window.brdViewCampaignCreators = function (baseUrl, campaignTitle, creators) {
        var body = document.getElementById('brdCreatorProfileBody');
        var heading = document.getElementById('brdProfileModalHeading');
        if (!body) return;
        var list = Array.isArray(creators) ? creators : [];
        if (heading) heading.textContent = campaignTitle ? ('Participating Creators — ' + campaignTitle) : 'Participating Creators';
        if (!list.length) {
            window.brdViewCreatorProfile(baseUrl, 0, campaignTitle);
            return;
        }
        if (list.length === 1) {
            window.brdViewCreatorProfile(baseUrl, list[0].id, campaignTitle);
            return;
        }
        body.innerHTML =
            '<div style="margin-bottom:12px;font-size:0.84rem;color:#475569;">Select a collaborating creator below to inspect their complete verified profile, metrics, and portfolio work.</div>' +
            '<div style="display:flex;flex-direction:column;gap:10px;margin-bottom:14px;">' +
                list.map(function (cr) {
                    return '<div class="brd-creator-pill-card" style="padding:11px 14px;">' +
                        '<div class="brd-creator-pill-left">' +
                            '<img src="' + escapeHtml(cr.avatar || '') + '" alt="" style="width:46px;height:46px;border-radius:10px;object-fit:cover;">' +
                            '<div>' +
                                '<div style="font-weight:800;font-size:0.9rem;color:#061A38;">' + escapeHtml(cr.name || 'Creator') + '</div>' +
                                '<div style="font-size:0.75rem;color:#64748B;font-family:monospace;">' + escapeHtml(cr.handle || '') + ' &bull; ' + escapeHtml(cr.platform || 'Social') + '</div>' +
                            '</div>' +
                        '</div>' +
                        '<div style="display:flex;align-items:center;gap:12px;flex-wrap:wrap;">' +
                            '<div class="brd-creator-stats-mini" style="text-align:right;">' + escapeHtml(cr.followers || '—') + ' Followers<br><span style="color:#15803D;">' + escapeHtml(cr.engagement || '—') + ' ER</span></div>' +
                            '<button type="button" class="brd-btn-navy brd-btn-sm" onclick="brdViewCreatorProfile(' + JSON.stringify(baseUrl || '') + ', ' + Number(cr.id) + ', ' + JSON.stringify(campaignTitle || '') + ');">View Profile &rarr;</button>' +
                        '</div>' +
                    '</div>';
                }).join('') +
            '</div>' +
            '<div style="display:flex;justify-content:flex-start;padding-top:8px;border-top:1px solid #E2E8F0;">' +
                '<button type="button" class="brd-btn-outline" data-brd-close-modal="brdCreatorProfileModal">&larr; Back</button>' +
            '</div>';
        openModal('brdCreatorProfileModal');
    };

    window.brdViewCreatorProfile = function (baseUrl, creatorId, campaignTitle) {
        var body = document.getElementById('brdCreatorProfileBody');
        var heading = document.getElementById('brdProfileModalHeading');
        if (!body) return;
        if (!creatorId || Number(creatorId) <= 0) {
            if (heading) heading.textContent = campaignTitle ? ('Creator Details — ' + campaignTitle) : 'Creator Details';
            body.innerHTML =
                '<div style="padding:26px 20px;text-align:center;background:#F4F8FF;border:1px dashed #B7CCE8;border-radius:12px;color:#475569;margin-bottom:14px;">' +
                    '<div style="font-weight:800;font-size:0.98rem;color:#061A38;margin-bottom:5px;">No creators onboarded yet</div>' +
                    '<div style="font-size:0.83rem;">Once you accept a creator application or an invitation is accepted, their verified creator profile, social handle, followers, and engagement metrics appear here.</div>' +
                '</div>' +
                '<div style="display:flex;justify-content:space-between;gap:8px;flex-wrap:wrap;">' +
                    '<button type="button" class="brd-btn-outline" data-brd-close-modal="brdCreatorProfileModal">&larr; Back</button>' +
                    '<a href="' + escapeHtml(resolveBrandApiBase(baseUrl) + '/brand.php?tab=creators') + '" class="brd-btn-gold brd-btn-sm">Discover &amp; Invite Creators &rarr;</a>' +
                '</div>';
            openModal('brdCreatorProfileModal');
            return;
        }
        if (heading) heading.textContent = 'Verified Creator Profile';
        body.innerHTML = '<p style="color:#64748B;">Loading creator profile...</p>';
        openModal('brdCreatorProfileModal');

        var apiBase = resolveBrandApiBase(baseUrl);
        fetch(apiBase + '/brand.php?tab=campaigns&creator_profile_id=' + encodeURIComponent(creatorId), {
            credentials: 'same-origin'
        })
            .then(function (r) {
                if (!r.ok) throw new Error('HTTP ' + r.status);
                return r.json();
            })
            .then(function (data) {
                if (data.error) {
                    body.innerHTML = '<div class="brd-alert error">' + escapeHtml(data.error) + '</div>' +
                        '<div style="display:flex;justify-content:flex-start;margin-top:10px;"><button type="button" class="brd-btn-outline" data-brd-close-modal="brdCreatorProfileModal">&larr; Back</button></div>';
                    return;
                }
                var pastHtml = '<p style="color:#64748B;font-size:0.83rem;margin:6px 0 0;">No completed collaborations on record yet.</p>';
                if (Array.isArray(data.past_collaborations) && data.past_collaborations.length) {
                    pastHtml = '<ul style="margin:6px 0 0 18px;padding:0;font-size:0.83rem;">' +
                        data.past_collaborations.map(function (c) {
                            return '<li style="margin-bottom:4px;"><strong>' + escapeHtml(c.title) + '</strong> (' + escapeHtml(c.brand_name || 'Brand') + ' &bull; ' + escapeHtml(c.platform || '') + ')</li>';
                        }).join('') +
                        '</ul>';
                }
                var portfolioHtml = '';
                if (Array.isArray(data.portfolio_deliverables) && data.portfolio_deliverables.length) {
                    portfolioHtml = '<div style="margin-bottom:14px;"><strong style="font-size:0.84rem;color:#061A38;">Verified Portfolio &amp; Content Work</strong><div style="display:flex;flex-direction:column;gap:6px;margin-top:6px;">' +
                        data.portfolio_deliverables.map(function (d) {
                            return '<div style="display:flex;justify-content:space-between;align-items:center;gap:8px;flex-wrap:wrap;padding:8px 10px;background:#F8FAFC;border:1px solid #E2E8F0;border-radius:8px;font-size:0.8rem;">' +
                                '<span><strong>' + escapeHtml(d.campaign_title || 'Campaign') + '</strong> (' + escapeHtml((d.platform || '').toUpperCase()) + ')</span>' +
                                '<a href="' + escapeHtml(d.content_url || '#') + '" target="_blank" rel="noopener noreferrer" style="color:#061A38;font-weight:700;text-decoration:underline;">View Work &nearr;</a>' +
                            '</div>';
                        }).join('') +
                    '</div></div>';
                }
                var socials = data.social_links_parsed || {};
                var socialLinksHtml = '';
                var socialButtons = [];
                if (data.website) {
                    socialButtons.push('<a href="' + escapeHtml(data.website) + '" target="_blank" rel="noopener noreferrer" class="brd-btn-outline brd-btn-sm">Portfolio Website &nearr;</a>');
                }
                Object.keys(socials).forEach(function (k) {
                    if (socials[k]) {
                        socialButtons.push('<a href="' + escapeHtml(socials[k]) + '" target="_blank" rel="noopener noreferrer" class="brd-btn-outline brd-btn-sm">' + escapeHtml(k.toUpperCase()) + ' &nearr;</a>');
                    }
                });
                if (socialButtons.length) {
                    socialLinksHtml = '<div style="display:flex;gap:6px;flex-wrap:wrap;margin-bottom:14px;">' + socialButtons.join('') + '</div>';
                }
                var offersJsonAttr = escapeHtml(JSON.stringify(data.brand_offers || []));
                body.innerHTML =
                    '<div style="display:flex;align-items:center;gap:14px;margin-bottom:14px;flex-wrap:wrap;">' +
                        '<img src="' + escapeHtml(data.avatar_resolved || '') + '" alt="" style="width:64px;height:64px;border-radius:14px;object-fit:cover;border:2px solid #F2B705;">' +
                        '<div style="min-width:0;flex:1;">' +
                            '<h4 style="margin:0;font-size:1.1rem;color:#061A38;">' + escapeHtml(data.name) + '</h4>' +
                            '<div style="font-size:0.82rem;color:#64748B;font-family:monospace;">' + escapeHtml(data.handle || '') + ' &bull; ' + escapeHtml((data.platform || 'Multi').toUpperCase()) + '</div>' +
                            '<div style="margin-top:5px;display:flex;gap:6px;flex-wrap:wrap;">' +
                                '<span class="brd-badge approved">' + escapeHtml(data.niche || 'Creator') + '</span>' +
                                '<span class="brd-badge muted">Since ' + escapeHtml(data.member_since || 'Member') + '</span>' +
                            '</div>' +
                        '</div>' +
                    '</div>' +
                    '<p style="font-size:0.85rem;color:#334155;line-height:1.55;margin:0 0 14px;">' + escapeHtml(data.bio || 'Verified content creator on CreatorTrust.') + '</p>' +
                    socialLinksHtml +
                    '<div class="brd-grid-3" style="margin-bottom:14px;">' +
                        '<div class="brd-card" style="padding:10px 12px;"><div class="brd-kpi-label">Followers</div><div style="font-weight:800;font-size:1.02rem;color:#061A38;">' + escapeHtml(data.followers_formatted || '—') + '</div></div>' +
                        '<div class="brd-card" style="padding:10px 12px;"><div class="brd-kpi-label">Engagement</div><div style="font-weight:800;font-size:1.02rem;color:#15803D;">' + escapeHtml(data.engagement_rate ? data.engagement_rate + '%' : '—') + '</div></div>' +
                        '<div class="brd-card" style="padding:10px 12px;"><div class="brd-kpi-label">Completed Deals</div><div style="font-weight:800;font-size:1.02rem;color:#061A38;">' + escapeHtml(data.completed_collabs || 0) + '</div></div>' +
                    '</div>' +
                    portfolioHtml +
                    '<div style="margin-bottom:14px;"><strong style="font-size:0.84rem;color:#061A38;">Recent Completed Collaborations</strong>' + pastHtml + '</div>' +
                    '<div style="display:flex;justify-content:space-between;gap:8px;flex-wrap:wrap;padding-top:10px;border-top:1px solid #E2E8F0;">' +
                        '<button type="button" class="brd-btn-outline" data-brd-close-modal="brdCreatorProfileModal">&larr; Back</button>' +
                        '<button type="button" class="brd-btn-gold" data-brd-invite-creator="' + Number(data.id) + '" data-brd-invite-name="' + escapeHtml(data.name || '') + '" data-brd-invite-handle="' + escapeHtml(data.handle || '') + '" data-brd-invite-offers="' + offersJsonAttr + '" data-brd-close-before-invite="brdCreatorProfileModal">Invite to Campaign &rarr;</button>' +
                    '</div>';
            })
            .catch(function () {
                body.innerHTML = '<div class="brd-alert error">Unable to load creator profile details.</div>' +
                    '<div style="display:flex;justify-content:flex-start;margin-top:10px;"><button type="button" class="brd-btn-outline" data-brd-close-modal="brdCreatorProfileModal">&larr; Back</button></div>';
            });
    };

    window.brdViewApplication = function (baseUrl, offerId) {
        var body = document.getElementById('brdApplicationDetailBody');
        if (!body) return;
        body.innerHTML = '<p style="color:#64748B;">Loading application details...</p>';
        openModal('brdApplicationDetailModal');

        fetch(baseUrl + '/brand.php?tab=applications&offer_detail_id=' + encodeURIComponent(offerId), {
            credentials: 'same-origin'
        })
            .then(function (r) { return r.json(); })
            .then(function (data) {
                if (data.error) {
                    body.innerHTML = '<div class="brd-alert error">' + escapeHtml(data.error) + '</div>';
                    return;
                }
                var meta = data.parsed_meta || {};
                var linksHtml = '';
                if (meta.instagram_url) linksHtml += '<a href="' + escapeHtml(meta.instagram_url) + '" target="_blank" rel="noopener" class="brd-btn-outline brd-btn-sm">Instagram Profile</a> ';
                if (meta.youtube_url) linksHtml += '<a href="' + escapeHtml(meta.youtube_url) + '" target="_blank" rel="noopener" class="brd-btn-outline brd-btn-sm">YouTube Channel</a> ';
                if (meta.portfolio_url) linksHtml += '<a href="' + escapeHtml(meta.portfolio_url) + '" target="_blank" rel="noopener" class="brd-btn-outline brd-btn-sm">Portfolio</a> ';

                body.innerHTML =
                    '<div style="display:flex;align-items:center;justify-content:space-between;gap:12px;margin-bottom:14px;flex-wrap:wrap;">' +
                        '<div style="display:flex;align-items:center;gap:12px;">' +
                            '<img src="' + escapeHtml(data.creator_avatar_resolved || '') + '" alt="" style="width:52px;height:52px;border-radius:12px;object-fit:cover;border:2px solid #F2B705;">' +
                            '<div>' +
                                '<div style="font-weight:800;font-size:1.02rem;color:#061A38;">' + escapeHtml(data.creator_name) + '</div>' +
                                '<div style="font-size:0.8rem;color:#64748B;">' + escapeHtml(data.creator_handle || '') + ' &bull; ' + escapeHtml(data.creator_email || '') + '</div>' +
                            '</div>' +
                        '</div>' +
                        '<span class="brd-badge ' + escapeHtml((data.status || '').toLowerCase()) + '">' + escapeHtml(data.status) + '</span>' +
                    '</div>' +
                    '<div class="brd-card" style="padding:12px 14px;background:#F8FAFC;margin-bottom:12px;">' +
                        '<div style="font-size:0.78rem;color:#64748B;font-weight:700;text-transform:uppercase;">Campaign &amp; Brand-Fixed Budget</div>' +
                        '<div style="font-weight:800;color:#061A38;margin-top:2px;">' + escapeHtml(data.campaign_title) + ' &mdash; ' + escapeHtml(data.budget_formatted) + '</div>' +
                        '<div style="font-size:0.8rem;color:#475569;margin-top:3px;">Deliverable: ' + escapeHtml(meta.deliverables_summary || data.deliverable_type || 'Standard Deliverable') + '</div>' +
                    '</div>' +
                    '<div class="brd-grid-2" style="margin-bottom:12px;">' +
                        '<div class="brd-card" style="padding:10px 12px;"><div class="brd-kpi-label">Followers</div><div style="font-weight:700;">' + escapeHtml(meta.follower_count || data.followers_formatted || 'Not specified') + '</div></div>' +
                        '<div class="brd-card" style="padding:10px 12px;"><div class="brd-kpi-label">Engagement Rate</div><div style="font-weight:700;">' + escapeHtml(meta.engagement_rate || (data.engagement_rate ? data.engagement_rate + '%' : 'Not specified')) + '</div></div>' +
                    '</div>' +
                    '<div style="margin-bottom:12px;"><div class="brd-label">Content Idea / Campaign Pitch</div><div class="brd-card" style="padding:12px;font-size:0.84rem;background:#FAFBFD;">' + escapeHtml(meta.pitch || data.message || 'No pitch message provided.') + '</div></div>' +
                    (meta.experience ? '<div style="margin-bottom:12px;"><div class="brd-label">Relevant Experience</div><div class="brd-card" style="padding:12px;font-size:0.84rem;">' + escapeHtml(meta.experience) + '</div></div>' : '') +
                    (meta.additional_message ? '<div style="margin-bottom:12px;"><div class="brd-label">Additional Message</div><div class="brd-card" style="padding:12px;font-size:0.84rem;">' + escapeHtml(meta.additional_message) + '</div></div>' : '') +
                    (linksHtml ? '<div style="margin-top:10px;display:flex;gap:8px;flex-wrap:wrap;">' + linksHtml + '</div>' : '') +
                    '<div style="display:flex;justify-content:flex-start;margin-top:14px;padding-top:10px;border-top:1px solid #E2E8F0;">' +
                        '<button type="button" class="brd-btn-outline" data-brd-close-modal="brdApplicationDetailModal">&larr; Back</button>' +
                    '</div>';
            })
            .catch(function () {
                body.innerHTML = '<div class="brd-alert error">Unable to load application details.</div>';
            });
    };

    window.brdViewCampaignWork = function (baseUrl, campaignId) {
        var body = document.getElementById('brdViewWorkBody');
        var titleEl = document.getElementById('brdViewWorkTitle');
        if (!body) return;
        if (titleEl) titleEl.textContent = 'Creator Work & Screenshot Evidence';
        body.innerHTML = '<p style="color:#64748B;">Loading creator deliverables, link verification, and 3-stage Playwright screenshots...</p>';
        openModal('brdViewWorkModal');

        var apiBase = resolveBrandApiBase(baseUrl);
        fetch(apiBase + '/brand.php?tab=campaigns&campaign_work_id=' + encodeURIComponent(campaignId), {
            credentials: 'same-origin'
        })
            .then(function (r) {
                if (!r.ok) throw new Error('HTTP ' + r.status);
                return r.json();
            })
            .then(function (data) {
                if (data.error) {
                    body.innerHTML = '<div class="brd-alert error">' + escapeHtml(data.error) + '</div>';
                    return;
                }
                if (titleEl && data.title) {
                    titleEl.textContent = 'Creator Work — ' + data.title;
                }
                var deliv = data.deliverable;
                var cr = data.creator;
                var creatorHtml = cr
                    ? '<div class="brd-creator-pill-card" style="margin-bottom:12px;">' +
                        '<div class="brd-creator-pill-left">' +
                            '<img src="' + escapeHtml(cr.avatar) + '" alt="">' +
                            '<div><div style="font-weight:800;font-size:0.9rem;color:#061A38;">' + escapeHtml(cr.name) + '</div>' +
                            '<div style="font-size:0.75rem;color:#64748B;">' + escapeHtml(cr.handle || '') + ' &bull; ' + escapeHtml(data.platform || 'Social') + '</div></div>' +
                        '</div>' +
                        '<div class="brd-creator-stats-mini">' + escapeHtml(cr.followers) + ' followers<br><span style="color:#15803D;">' + escapeHtml(cr.engagement) + ' ER</span></div>' +
                      '</div>'
                    : '<div style="padding:10px 12px;border-radius:10px;background:#F8FAFC;color:#64748B;font-size:0.83rem;margin-bottom:12px;">No creators onboarded yet.</div>';

                if (!deliv) {
                    body.innerHTML =
                        '<div style="display:flex;justify-content:space-between;align-items:center;gap:8px;margin-bottom:10px;flex-wrap:wrap;">' +
                            '<h4 style="margin:0;color:#061A38;">' + escapeHtml(data.title) + '</h4>' +
                            '<span class="brd-badge muted">' + escapeHtml(data.platform || 'Social') + ' &bull; ' + escapeHtml(data.budget_formatted || '') + '</span>' +
                        '</div>' +
                        creatorHtml +
                        '<div style="padding:26px 20px;text-align:center;background:#F4F8FF;border-radius:12px;border:1px dashed #B7CCE8;color:#475569;">' +
                            '<div style="font-weight:800;font-size:0.95rem;color:#061A38;margin-bottom:4px;">No Work Submitted Yet</div>' +
                            '<div style="font-size:0.82rem;">Waiting for creator submissions. Submitted URLs, link checks, and 3-stage Playwright screenshots (Initial, 12-Hour, 24-Hour) will appear here automatically.</div>' +
                        '</div>' +
                        '<div style="display:flex;justify-content:flex-end;gap:8px;margin-top:14px;">' +
                            '<button type="button" class="brd-btn-navy brd-btn-sm" onclick="brdCloseModal(\'brdViewWorkModal\'); brdOpenManageCampaign(' + JSON.stringify(baseUrl) + ', ' + Number(data.campaign_id) + ');">Manage Campaign &rarr;</button>' +
                        '</div>';
                    return;
                }

                var stages = Array.isArray(deliv.three_stages) ? deliv.three_stages : [];
                if (stages.length && deliv.thumbnail_url) {
                    var firstCap = String(stages[0].capture_status || '').toUpperCase();
                    if (firstCap !== 'CAPTURED' || !stages[0].image_url) {
                        stages[0].image_url = deliv.thumbnail_url;
                        stages[0].capture_status = 'CAPTURED';
                        if (!stages[0].download_url) {
                            stages[0].download_url = deliv.thumbnail_url + (deliv.thumbnail_url.indexOf('?') !== -1 ? '&download=1' : '?download=1');
                        }
                    }
                }
                var stageCardsHtml = stages.length
                    ? '<div class="brd-label" style="margin-bottom:8px;">3-Stage Playwright Screenshots &amp; Retention Timeline</div>' +
                      '<div style="display:grid;grid-template-columns:repeat(auto-fit,minmax(190px,1fr));gap:10px;margin-bottom:14px;">' +
                        stages.map(function (st) {
                            var capSt = String(st.capture_status || 'PENDING').toUpperCase();
                            var badgeCls = capSt === 'CAPTURED' ? 'settled' : (capSt === 'PENDING' ? 'pending' : 'rejected');
                            var previewBox = (capSt === 'CAPTURED' && st.image_url)
                                ? '<a href="' + escapeHtml(st.image_url) + '" target="_blank" rel="noopener noreferrer" style="display:block;border-radius:8px;overflow:hidden;border:1px solid #CBD5E1;margin:8px 0;background:#0F172A;">' +
                                    '<img src="' + escapeHtml(st.image_url) + '" alt="' + escapeHtml(st.stage_title || 'Snapshot') + '" style="width:100%;height:126px;object-fit:cover;display:block;">' +
                                  '</a>'
                                : '<div style="height:126px;margin:8px 0;border-radius:8px;border:1px dashed #CBD5E1;background:#F8FAFC;display:flex;align-items:center;justify-content:center;padding:10px;text-align:center;font-size:0.74rem;color:#64748B;">' +
                                    escapeHtml(st.failure_reason || (capSt === 'PENDING' ? 'Scheduled — not captured yet' : 'Screenshot capture unavailable')) +
                                  '</div>';
                            var actionLinks = (capSt === 'CAPTURED' && st.image_url)
                                ? '<div style="display:flex;gap:6px;margin-top:6px;">' +
                                    '<a href="' + escapeHtml(st.image_url) + '" target="_blank" rel="noopener noreferrer" class="brd-btn-outline brd-btn-sm" style="flex:1;justify-content:center;">View</a>' +
                                    (st.download_url ? '<a href="' + escapeHtml(st.download_url) + '" class="brd-btn-navy brd-btn-sm" style="flex:1;justify-content:center;">Download</a>' : '') +
                                  '</div>'
                                : '';
                            return '<div class="brd-card" style="padding:10px;background:#FAFBFD;">' +
                                '<div style="display:flex;justify-content:space-between;align-items:center;gap:6px;">' +
                                    '<strong style="font-size:0.78rem;color:#061A38;">' + Number(st.checkpoint_number) + '. ' + escapeHtml(st.stage_title || 'Snapshot') + '</strong>' +
                                    '<span class="brd-badge ' + badgeCls + '" style="font-size:0.65rem;">' + escapeHtml(capSt.replace(/_/g, ' ')) + '</span>' +
                                '</div>' +
                                previewBox +
                                '<div style="font-size:0.71rem;color:#64748B;font-family:monospace;">' + escapeHtml(st.captured_at || 'Pending') + '</div>' +
                                actionLinks +
                            '</div>';
                        }).join('') +
                      '</div>'
                    : (deliv.thumbnail_url
                        ? '<div style="margin-bottom:12px;border-radius:12px;overflow:hidden;border:1px solid #D9E4F2;"><img src="' + escapeHtml(deliv.thumbnail_url) + '" alt="Captured Snapshot" style="width:100%;max-height:240px;object-fit:cover;display:block;"></div>'
                        : '');

                var logsHtml = '<p style="font-size:0.8rem;color:#64748B;">No retention probes logged yet.</p>';
                if (Array.isArray(data.verification_logs) && data.verification_logs.length) {
                    logsHtml = '<div class="brd-table-wrap"><table class="brd-table" style="font-size:0.77rem;"><thead><tr><th>Check</th><th>Status</th><th>HTTP</th><th>Executed</th></tr></thead><tbody>' +
                        data.verification_logs.map(function (vl) {
                            var vlSt = String(vl.status || 'PENDING');
                            return '<tr><td>Check #' + Number(vl.check_number) + '</td><td><span class="brd-badge ' + escapeHtml(vlSt.toLowerCase()) + '">' + escapeHtml(vlSt) + '</span></td><td style="font-family:monospace;">' + escapeHtml(vl.http_code || 'Pending') + '</td><td>' + escapeHtml(vl.executed_at || 'Scheduled') + '</td></tr>';
                        }).join('') + '</tbody></table></div>';
                }

                var reviewSt = String(deliv.brand_review_status || 'PENDING');
                body.innerHTML =
                    '<div style="display:flex;justify-content:space-between;align-items:center;gap:8px;margin-bottom:10px;flex-wrap:wrap;">' +
                        '<h4 style="margin:0;color:#061A38;">' + escapeHtml(data.title || 'Campaign') + '</h4>' +
                        '<div style="display:flex;gap:6px;flex-wrap:wrap;">' +
                            '<span class="brd-badge ' + escapeHtml(String(deliv.link_status || 'pending').toLowerCase()) + '">Link: ' + escapeHtml(deliv.link_status_label || deliv.status || 'PENDING') + '</span>' +
                            '<span class="brd-badge ' + escapeHtml(deliv.retention_badge || 'pending') + '">Retention: ' + escapeHtml(deliv.retention_status || 'Pending') + '</span>' +
                        '</div>' +
                    '</div>' +
                    creatorHtml +
                    '<div class="brd-card" style="padding:11px 13px;background:#FAFBFD;margin-bottom:12px;font-size:0.82rem;">' +
                        '<div><strong>Submitted URL (' + escapeHtml(deliv.platform || data.platform || 'Social') + '):</strong> <a href="' + escapeHtml(deliv.content_url || '#') + '" target="_blank" rel="noopener noreferrer" style="color:#1D4ED8;word-break:break-all;">' + escapeHtml(deliv.content_url || '') + ' &nearr;</a></div>' +
                        '<div style="margin-top:4px;color:#475569;">Submitted: <strong>' + escapeHtml(deliv.submitted_at || '—') + '</strong> &bull; Verification: <strong>' + escapeHtml(deliv.status || 'PENDING') + ' (' + Number(deliv.checks_done || 0) + '/' + Number(deliv.checks_required || 3) + ')</strong> &bull; Brand Review: <strong>' + escapeHtml(reviewSt.replace(/_/g, ' ')) + '</strong></div>' +
                    '</div>' +
                    stageCardsHtml +
                    '<div class="brd-label">Verification Probe Telemetry</div>' + logsHtml +
                    '<div style="display:flex;justify-content:flex-end;gap:8px;margin-top:14px;">' +
                        '<button type="button" class="brd-btn-navy brd-btn-sm" onclick="brdCloseModal(\'brdViewWorkModal\'); brdOpenManageCampaign(' + JSON.stringify(baseUrl || '') + ', ' + Number(data.campaign_id) + ');">Manage Campaign &rarr;</button>' +
                    '</div>';
            })
            .catch(function () {
                body.innerHTML = '<div class="brd-alert error">Unable to load submitted creator work details.</div>';
            });
    };

    window.brdOpenManageCampaign = function (baseUrl, campaignId, csrfToken) {
        var body = document.getElementById('brdManageCampBody');
        var titleEl = document.getElementById('brdManageCampTitle');
        if (!body) return;
        if (!csrfToken) {
            var metaCsrf = document.querySelector('input[name="csrf_token"]');
            csrfToken = metaCsrf ? metaCsrf.value : '';
        }
        if (titleEl) titleEl.textContent = 'Manage Campaign #' + Number(campaignId);
        body.innerHTML = '<p style="color:#64748B;">Loading campaign details, associated creators, applications, deliverables, and escrow status...</p>';
        openModal('brdManageCampaignModal');

        var apiBase = resolveBrandApiBase(baseUrl);
        fetch(apiBase + '/brand.php?tab=campaigns&campaign_manage_id=' + encodeURIComponent(campaignId), {
            credentials: 'same-origin'
        })
            .then(function (r) {
                if (!r.ok) throw new Error('HTTP ' + r.status);
                return r.json();
            })
            .then(function (data) {
                if (data.error || !data.campaign) {
                    body.innerHTML = '<div class="brd-alert error">' + escapeHtml(data.error || 'Campaign could not be loaded.') + '</div>';
                    return;
                }
                var c = data.campaign;
                var creators = Array.isArray(data.creators) ? data.creators : [];
                var apps = Array.isArray(data.applications) ? data.applications : [];
                var appCounts = data.application_counts || { total: 0, pending: 0, accepted: 0, rejected: 0 };
                var delivs = Array.isArray(data.deliverables) ? data.deliverables : [];
                var snapshots = Array.isArray(data.snapshots) ? data.snapshots : [];
                var retentionItems = Array.isArray(data.retention_monitoring) ? data.retention_monitoring : [];
                var vlogs = Array.isArray(data.verification_logs) ? data.verification_logs : [];
                var escrow = data.escrow || { status: 'UNFUNDED', reference_code: '', transactions: [] };

                if (titleEl) titleEl.textContent = 'Manage Campaign — ' + c.title;

                var lockActionVal = c.is_locked ? '0' : '1';
                var lockBtnText = c.is_locked ? 'Unlock Campaign' : 'Lock Campaign';
                var lockConfirm = c.is_locked
                    ? 'Unlock this campaign? Editing and application/offer actions will be restored where permitted.'
                    : 'Lock this campaign? While locked, campaign details and application/offer actions cannot be modified.';

                var headerHtml =
                    '<div style="display:flex;justify-content:space-between;align-items:flex-start;gap:12px;flex-wrap:wrap;padding:12px 14px;background:#F4F8FF;border:1px solid #D9E4F2;border-radius:12px;margin-bottom:14px;">' +
                        '<div>' +
                            '<div style="display:flex;gap:6px;align-items:center;flex-wrap:wrap;margin-bottom:6px;">' +
                                '<span class="brd-badge navy">#' + Number(c.id) + '</span>' +
                                '<span class="brd-badge muted">' + escapeHtml(c.platform.toUpperCase()) + ' &bull; ' + escapeHtml(c.category) + '</span>' +
                                '<span class="brd-badge ' + escapeHtml(c.status.toLowerCase().replace(/_/g, '-')) + '">' + escapeHtml(c.status.replace(/_/g, ' ')) + '</span>' +
                                (c.is_locked ? '<span class="brd-badge cancelled">LOCKED</span>' : '') +
                            '</div>' +
                            '<div style="font-size:1rem;font-weight:800;color:#061A38;">' + escapeHtml(c.title) + '</div>' +
                            '<div style="font-size:0.78rem;color:#64748B;margin-top:2px;">Deliverable: ' + escapeHtml(c.deliverable_type) + ' &bull; Retention Window: ' + Number(c.retention_hours) + 'h</div>' +
                        '</div>' +
                        '<div style="display:flex;gap:8px;align-items:center;flex-wrap:wrap;">' +
                            (c.is_editable ? '<button type="button" class="brd-btn-gold brd-btn-sm" onclick="var el=document.getElementById(\'brdManageInlineEditWrap\'); if(el){ el.style.display = el.style.display===\'none\' ? \'block\' : \'none\'; }">Edit Permitted Details</button>' : '') +
                            '<form method="POST" action="' + escapeHtml(baseUrl) + '/brand.php?tab=campaigns" style="display:inline;margin:0;" data-brd-confirm="' + escapeHtml(lockConfirm) + '" data-brd-confirm-title="Campaign Lock">' +
                                '<input type="hidden" name="csrf_token" value="' + escapeHtml(csrfToken) + '">' +
                                '<input type="hidden" name="brand_action" value="toggle_campaign_lock">' +
                                '<input type="hidden" name="campaign_id" value="' + Number(c.id) + '">' +
                                '<input type="hidden" name="lock_state" value="' + lockActionVal + '">' +
                                '<input type="hidden" name="redirect_tab" value="campaigns">' +
                                '<input type="hidden" name="manage_id" value="' + Number(c.id) + '">' +
                                '<button type="submit" class="brd-btn-outline brd-btn-sm">' + escapeHtml(lockBtnText) + '</button>' +
                            '</form>' +
                            '<a href="' + escapeHtml(c.detail_url) + '" class="brd-btn-navy brd-btn-sm">Full Campaign Page &nearr;</a>' +
                        '</div>' +
                    '</div>';

                if (c.is_editable) {
                    var platOpts = ['youtube', 'instagram', 'tiktok', 'x', 'linkedin'].map(function (pl) {
                        var sel = String(c.platform || '').toLowerCase() === pl ? ' selected' : '';
                        return '<option value="' + pl + '"' + sel + '>' + pl.charAt(0).toUpperCase() + pl.slice(1) + '</option>';
                    }).join('');
                    headerHtml +=
                        '<div id="brdManageInlineEditWrap" class="brd-card" style="display:none;padding:14px;margin-bottom:14px;border:1px solid #BFDBFE;background:#FAFBFD;">' +
                            '<div class="brd-label" style="margin-bottom:10px;">Edit Permitted Campaign Details</div>' +
                            '<form method="POST" action="' + escapeHtml(baseUrl) + '/brand.php?tab=campaigns" style="display:flex;flex-direction:column;gap:10px;">' +
                                '<input type="hidden" name="csrf_token" value="' + escapeHtml(csrfToken) + '">' +
                                '<input type="hidden" name="brand_action" value="update_campaign">' +
                                '<input type="hidden" name="campaign_id" value="' + Number(c.id) + '">' +
                                '<input type="hidden" name="redirect_tab" value="campaigns">' +
                                '<input type="hidden" name="manage_id" value="' + Number(c.id) + '">' +
                                '<div class="brd-form-grid-2">' +
                                    '<div><label class="brd-label">Campaign Title *</label><input type="text" name="title" value="' + escapeHtml(c.title || '') + '" required class="brd-input"></div>' +
                                    '<div><label class="brd-label">Product Name</label><input type="text" name="product_name" value="' + escapeHtml(c.product_name || '') + '" class="brd-input"></div>' +
                                '</div>' +
                                '<div><label class="brd-label">Description *</label><textarea name="description" rows="2" required class="brd-textarea">' + escapeHtml(c.description || '') + '</textarea></div>' +
                                '<div class="brd-form-grid-3">' +
                                    '<div><label class="brd-label">Platform *</label><select name="platform" class="brd-select">' + platOpts + '</select></div>' +
                                    '<div><label class="brd-label">Budget (INR) *</label><input type="number" step="100" min="500" name="budget" value="' + Number(c.budget || 500) + '" required class="brd-input"></div>' +
                                    '<div><label class="brd-label">Deadline *</label><input type="date" name="deadline" value="' + escapeHtml(c.deadline || '') + '" required class="brd-input"></div>' +
                                '</div>' +
                                '<div class="brd-form-grid-2">' +
                                    '<div><label class="brd-label">Category</label><input type="text" name="category" value="' + escapeHtml(c.category || 'General') + '" class="brd-input"></div>' +
                                    '<div><label class="brd-label">Deliverable Type *</label><input type="text" name="deliverable_type" value="' + escapeHtml(c.deliverable_type || 'Sponsored Integration') + '" required class="brd-input"></div>' +
                                '</div>' +
                                '<div style="display:flex;justify-content:flex-end;gap:8px;margin-top:4px;">' +
                                    '<button type="button" class="brd-btn-outline brd-btn-sm" onclick="document.getElementById(\'brdManageInlineEditWrap\').style.display=\'none\';">Cancel</button>' +
                                    '<button type="submit" class="brd-btn-gold brd-btn-sm">Save Permitted Changes</button>' +
                                '</div>' +
                            '</form>' +
                        '</div>';
                } else {
                    headerHtml += '<div style="font-size:0.76rem;color:#475569;background:#F8FAFC;border:1px solid #E2E8F0;border-radius:8px;padding:8px 11px;margin-bottom:12px;">Editing core budget/terms is locked once a creator is assigned, escrow is funded, or campaign lock is active.</div>';
                }

                if (c.is_locked) {
                    headerHtml += '<div class="brd-alert" style="background:#FEF2F2;border:1px solid #FECACA;color:#991B1B;margin-bottom:14px;">This campaign is currently <strong>Locked</strong>' + (c.locked_at_formatted ? ' (since ' + escapeHtml(c.locked_at_formatted) + ')' : '') + '. Editing details and accepting/rejecting applications are disabled until unlocked.</div>';
                }

                // Budget, Deadline, Progress & Escrow Summary
                var metricsHtml =
                    '<div style="display:grid;grid-template-columns:repeat(auto-fit,minmax(160px,1fr));gap:10px;margin-bottom:14px;">' +
                        '<div class="brd-card" style="padding:10px 12px;"><div style="font-size:0.7rem;color:#64748B;text-transform:uppercase;">Brand Fixed Budget</div><div style="font-size:1.05rem;font-weight:800;color:#061A38;font-family:monospace;">' + escapeHtml(c.budget_formatted) + '</div></div>' +
                        '<div class="brd-card" style="padding:10px 12px;"><div style="font-size:0.7rem;color:#64748B;text-transform:uppercase;">Deadline</div><div style="font-size:0.95rem;font-weight:800;color:#061A38;">' + escapeHtml(c.deadline_formatted) + '</div></div>' +
                        '<div class="brd-card" style="padding:10px 12px;"><div style="font-size:0.7rem;color:#64748B;text-transform:uppercase;">Collaboration Progress</div><div style="font-size:0.95rem;font-weight:800;color:#061A38;">' + Number(c.progress_percentage) + '%</div><div style="height:6px;background:#E2E8F0;border-radius:999px;margin-top:5px;overflow:hidden;"><div style="height:100%;width:' + Number(c.progress_percentage) + '%;background:#F2B705;"></div></div></div>' +
                        '<div class="brd-card" style="padding:10px 12px;"><div style="font-size:0.7rem;color:#64748B;text-transform:uppercase;">Escrow Status</div><div style="font-size:0.92rem;font-weight:800;color:#061A38;">' + escapeHtml(escrow.status) + '</div>' + (escrow.reference_code ? '<div style="font-size:0.7rem;color:#64748B;font-family:monospace;">' + escapeHtml(escrow.reference_code) + '</div>' : '') + '</div>' +
                    '</div>';

                // Campaign Brief
                var briefHtml =
                    '<div class="brd-card" style="padding:12px 14px;margin-bottom:14px;">' +
                        '<div class="brd-label" style="margin-bottom:6px;">Campaign Brief &amp; Guidelines</div>' +
                        '<p style="margin:0 0 6px;font-size:0.83rem;color:#1E293B;line-height:1.5;">' + escapeHtml(c.description || 'No description provided.') + '</p>' +
                        (c.requirements ? '<div style="font-size:0.79rem;color:#475569;border-top:1px dashed #E2E8F0;padding-top:6px;"><strong>Requirements:</strong> ' + escapeHtml(c.requirements) + '</div>' : '') +
                    '</div>';

                // Associated Creators
                var creatorsHtml = '<div class="brd-card" style="padding:12px 14px;margin-bottom:14px;">' +
                    '<div class="brd-label" style="margin-bottom:8px;">Associated Creators (' + creators.length + ')</div>';
                if (!creators.length) {
                    creatorsHtml += '<div style="font-size:0.82rem;color:#64748B;">No creators onboarded yet.</div>';
                } else {
                    creatorsHtml += '<div style="display:grid;grid-template-columns:repeat(auto-fit,minmax(240px,1fr));gap:10px;">' +
                        creators.map(function (cr) {
                            return '<div class="brd-creator-pill-card" style="margin:0;">' +
                                '<div class="brd-creator-pill-left">' +
                                    '<img src="' + escapeHtml(cr.avatar_resolved || '') + '" alt="">' +
                                    '<div>' +
                                        '<div style="font-weight:800;font-size:0.84rem;color:#061A38;">' + escapeHtml(cr.name) + '</div>' +
                                        '<div style="font-size:0.72rem;color:#64748B;">' + escapeHtml(cr.handle || '') + ' &bull; ' + escapeHtml(cr.role_label || 'Creator') + '</div>' +
                                    '</div>' +
                                '</div>' +
                                '<div class="brd-creator-stats-mini"><div>' + escapeHtml(cr.followers_formatted) + '</div><div style="color:#15803D;">' + escapeHtml(cr.engagement_rate) + ' ER</div></div>' +
                            '</div>';
                        }).join('') +
                    '</div>';
                }
                creatorsHtml += '</div>';

                // Applications (Pending / Accepted / Rejected)
                var appsHtml = '<div class="brd-card" style="padding:12px 14px;margin-bottom:14px;">' +
                    '<div style="display:flex;justify-content:space-between;align-items:center;gap:8px;flex-wrap:wrap;margin-bottom:8px;">' +
                        '<div class="brd-label" style="margin:0;">Creator Applications (' + Number(appCounts.total) + ')</div>' +
                        '<div style="display:flex;gap:6px;font-size:0.74rem;">' +
                            '<span class="brd-badge pending">Pending: ' + Number(appCounts.pending) + '</span>' +
                            '<span class="brd-badge settled">Accepted: ' + Number(appCounts.accepted) + '</span>' +
                            '<span class="brd-badge rejected">Rejected: ' + Number(appCounts.rejected) + '</span>' +
                        '</div>' +
                    '</div>';
                if (!apps.length) {
                    appsHtml += '<div style="font-size:0.82rem;color:#64748B;">No creator applications received yet.</div>';
                } else {
                    appsHtml += '<div style="display:flex;flex-direction:column;gap:8px;">' +
                        apps.map(function (ap) {
                            var stLow = ap.status.toLowerCase();
                            var pitchText = (ap.parsed_meta && (ap.parsed_meta.pitch || ap.parsed_meta.deliverable_plan)) ? (ap.parsed_meta.pitch || ap.parsed_meta.deliverable_plan) : '';
                            var actHtml = '';
                            if (ap.status === 'PENDING') {
                                if (c.is_locked) {
                                    actHtml = '<span style="font-size:0.74rem;color:#991B1B;font-weight:700;">Locked (Unlock campaign to respond)</span>';
                                } else {
                                    actHtml =
                                        '<form method="POST" action="' + escapeHtml(baseUrl) + '/brand.php?tab=campaigns" style="display:inline;margin:0;" data-brd-confirm="Accept this creator application and lock simulated escrow?" data-brd-confirm-title="Accept Application">' +
                                            '<input type="hidden" name="csrf_token" value="' + escapeHtml(csrfToken) + '">' +
                                            '<input type="hidden" name="brand_action" value="accept_application">' +
                                            '<input type="hidden" name="offer_id" value="' + Number(ap.id) + '">' +
                                            '<input type="hidden" name="redirect_tab" value="campaigns">' +
                                            '<input type="hidden" name="manage_id" value="' + Number(c.id) + '">' +
                                            '<button type="submit" class="brd-btn-gold brd-btn-sm">Accept</button>' +
                                        '</form>' +
                                        '<form method="POST" action="' + escapeHtml(baseUrl) + '/brand.php?tab=campaigns" style="display:inline;margin:0 0 0 6px;" data-brd-confirm="Reject this creator application?" data-brd-confirm-title="Reject Application">' +
                                            '<input type="hidden" name="csrf_token" value="' + escapeHtml(csrfToken) + '">' +
                                            '<input type="hidden" name="brand_action" value="reject_application">' +
                                            '<input type="hidden" name="offer_id" value="' + Number(ap.id) + '">' +
                                            '<input type="hidden" name="redirect_tab" value="campaigns">' +
                                            '<input type="hidden" name="manage_id" value="' + Number(c.id) + '">' +
                                            '<button type="submit" class="brd-btn-outline brd-btn-sm">Reject</button>' +
                                        '</form>';
                                }
                            }
                            return '<div style="border:1px solid #E2E8F0;border-radius:10px;padding:10px 12px;background:#FAFBFD;">' +
                                '<div style="display:flex;justify-content:space-between;align-items:center;gap:10px;flex-wrap:wrap;">' +
                                    '<div style="display:flex;align-items:center;gap:10px;">' +
                                        '<img src="' + escapeHtml(ap.creator_avatar_resolved || '') + '" alt="" style="width:36px;height:36px;border-radius:50%;object-fit:cover;">' +
                                        '<div>' +
                                            '<div style="font-weight:800;font-size:0.84rem;color:#061A38;">' + escapeHtml(ap.creator_name) + ' <span style="font-weight:400;color:#64748B;">' + escapeHtml(ap.creator_handle || '') + '</span></div>' +
                                            '<div style="font-size:0.74rem;color:#64748B;">' + escapeHtml(ap.followers_formatted) + ' followers &bull; ' + escapeHtml(ap.engagement_rate) + ' ER &bull; Applied ' + escapeHtml(ap.created_at_formatted) + '</div>' +
                                        '</div>' +
                                    '</div>' +
                                    '<div style="display:flex;align-items:center;gap:8px;flex-wrap:wrap;">' +
                                        '<span class="brd-badge ' + escapeHtml(stLow) + '">' + escapeHtml(ap.status) + '</span>' +
                                        actHtml +
                                    '</div>' +
                                '</div>' +
                                (pitchText ? '<div style="margin-top:6px;font-size:0.78rem;color:#475569;line-height:1.45;">' + escapeHtml(pitchText) + '</div>' : '') +
                            '</div>';
                        }).join('') +
                    '</div>';
                }
                appsHtml += '</div>';

                // Submitted Creator Work & Verification Telemetry
                var workHtml = '<div class="brd-card" style="padding:12px 14px;margin-bottom:14px;">' +
                    '<div class="brd-label" style="margin-bottom:8px;">Submitted Creator Work &amp; Verification Results</div>';
                if (!delivs.length) {
                    workHtml += '<div style="font-size:0.82rem;color:#64748B;">Waiting for creator submissions.</div>';
                } else {
                    workHtml += delivs.map(function (d) {
                        var thumbBox = d.thumbnail_url
                            ? '<img src="' + escapeHtml(d.thumbnail_url) + '" alt="Stored snapshot" style="width:88px;height:54px;object-fit:cover;border-radius:8px;border:1px solid #CBD5E1;">'
                            : '';
                        var reviewSt = String(d.brand_review_status || 'PENDING').toUpperCase();
                        var reviewBtns = (reviewSt === 'PENDING')
                            ? '<form method="POST" action="' + escapeHtml(apiBase) + '/brand.php?tab=campaigns" style="display:inline;margin:0;" data-brd-confirm="Approve this creator deliverable?" data-brd-confirm-title="Approve Deliverable">' +
                                '<input type="hidden" name="csrf_token" value="' + escapeHtml(csrfToken) + '">' +
                                '<input type="hidden" name="brand_action" value="review_deliverable">' +
                                '<input type="hidden" name="deliverable_id" value="' + Number(d.id) + '">' +
                                '<input type="hidden" name="decision" value="APPROVED">' +
                                '<input type="hidden" name="redirect_tab" value="campaigns">' +
                                '<input type="hidden" name="manage_id" value="' + Number(c.id) + '">' +
                                '<button type="submit" class="brd-btn-success brd-btn-sm">Approve Work</button>' +
                              '</form>' +
                              '<form method="POST" action="' + escapeHtml(apiBase) + '/brand.php?tab=campaigns" style="display:inline;margin:0;" data-brd-confirm="Request revisions on this deliverable from the creator?" data-brd-confirm-title="Request Revision">' +
                                '<input type="hidden" name="csrf_token" value="' + escapeHtml(csrfToken) + '">' +
                                '<input type="hidden" name="brand_action" value="review_deliverable">' +
                                '<input type="hidden" name="deliverable_id" value="' + Number(d.id) + '">' +
                                '<input type="hidden" name="decision" value="CHANGES_REQUESTED">' +
                                '<input type="hidden" name="redirect_tab" value="campaigns">' +
                                '<input type="hidden" name="manage_id" value="' + Number(c.id) + '">' +
                                '<button type="submit" class="brd-btn-outline brd-btn-sm">Request Revision</button>' +
                              '</form>'
                            : '';
                        return '<div style="border:1px solid #D9E4F2;border-radius:10px;padding:10px 12px;margin-bottom:8px;display:flex;gap:12px;align-items:center;flex-wrap:wrap;background:#FAFBFD;">' +
                            thumbBox +
                            '<div style="flex:1;min-width:200px;">' +
                                '<div style="font-weight:800;font-size:0.83rem;color:#061A38;">' + escapeHtml(d.creator_name) + ' <span class="brd-badge ' + escapeHtml(String(d.status || 'PENDING').toLowerCase()) + '">' + escapeHtml(d.status) + ' (' + Number(d.checks_done) + '/' + Number(d.checks_required) + ')</span></div>' +
                                '<div style="font-size:0.77rem;margin-top:3px;"><a href="' + escapeHtml(d.content_url) + '" target="_blank" rel="noopener noreferrer" style="color:#1D4ED8;word-break:break-all;">' + escapeHtml(d.content_url) + ' &nearr;</a></div>' +
                                '<div style="font-size:0.72rem;color:#64748B;margin-top:2px;">Submitted ' + escapeHtml(d.submitted_at_formatted) + ' &bull; Brand Review: ' + escapeHtml(reviewSt.replace(/_/g, ' ')) + '</div>' +
                            '</div>' +
                            '<div style="display:flex;gap:6px;flex-wrap:wrap;align-items:center;">' +
                                '<button type="button" class="brd-btn-outline brd-btn-sm" onclick="brdCloseModal(\'brdManageCampaignModal\'); brdViewCampaignWork(' + JSON.stringify(baseUrl || '') + ', ' + Number(c.id) + ');">View Work</button>' +
                                reviewBtns +
                            '</div>' +
                        '</div>';
                    }).join('');
                }
                if (vlogs.length) {
                    workHtml += '<div class="brd-table-wrap" style="margin-top:8px;"><table class="brd-table" style="font-size:0.76rem;"><thead><tr><th>Check</th><th>Status</th><th>HTTP</th><th>Executed</th><th>Details</th></tr></thead><tbody>' +
                        vlogs.map(function (vl) {
                            return '<tr><td>#' + Number(vl.checkpoint) + '</td><td><span class="brd-badge ' + escapeHtml(vl.status.toLowerCase()) + '">' + escapeHtml(vl.status) + '</span></td><td style="font-family:monospace;">' + (vl.http_code ? 'HTTP ' + Number(vl.http_code) : '—') + '</td><td>' + escapeHtml(vl.checked_at_formatted) + '</td><td>' + escapeHtml(vl.details || '') + '</td></tr>';
                        }).join('') +
                        '</tbody></table></div>';
                }
                workHtml += '</div>';

                // Content Snapshots Section (Campaign-Scoped)
                var snapshotsHtml = '<div class="brd-card" style="padding:12px 14px;margin-bottom:14px;">' +
                    '<div class="brd-label" style="margin-bottom:8px;">Content Snapshots</div>';
                var hasAnySnap = false;
                if (snapshots.length) {
                    snapshotsHtml += snapshots.map(function (sn) {
                        var capHist = Array.isArray(sn.capture_history) ? sn.capture_history : [];
                        if (capHist.length) hasAnySnap = true;
                        var evRows = capHist.length
                            ? capHist.map(function (ev) {
                                return '<div style="display:flex;align-items:center;justify-content:space-between;gap:10px;padding:8px 10px;border:1px solid #E2E8F0;border-radius:8px;background:#FAFBFD;margin-top:6px;flex-wrap:wrap;">' +
                                    '<div style="display:flex;align-items:center;gap:10px;">' +
                                        '<img src="' + escapeHtml(ev.image_url) + '" alt="Snapshot" style="width:74px;height:44px;object-fit:cover;border-radius:6px;border:1px solid #CBD5E1;">' +
                                        '<div style="font-size:0.76rem;">' +
                                            '<div style="font-weight:700;color:#061A38;">' + escapeHtml(ev.stage) + ' &bull; Record #' + Number(ev.record_id) + '</div>' +
                                            '<div style="color:#64748B;">Captured: ' + escapeHtml(ev.captured_at_formatted) + (ev.http_code ? ' &bull; HTTP ' + Number(ev.http_code) : '') + '</div>' +
                                        '</div>' +
                                    '</div>' +
                                    '<button type="button" class="brd-btn-outline brd-btn-sm" onclick="brdShowInlineManageSnapshot(' + JSON.stringify(ev.image_url) + ', ' + JSON.stringify(ev.stage + ' (Record #' + ev.record_id + ')') + ');">View Evidence</button>' +
                                '</div>';
                            }).join('')
                            : '<div style="font-size:0.77rem;color:#64748B;margin-top:4px;">No snapshot image captured yet for this deliverable.</div>';
                        return '<div style="margin-bottom:8px;">' +
                            '<div style="font-size:0.79rem;font-weight:700;color:#061A38;">' + escapeHtml(sn.creator_name) + ' &bull; <span class="brd-badge ' + (capHist.length ? 'settled' : 'muted') + '">' + escapeHtml(sn.snapshot_status) + '</span></div>' +
                            evRows +
                        '</div>';
                    }).join('');
                }
                if (!snapshots.length || !hasAnySnap) {
                    if (!snapshots.length) {
                        snapshotsHtml += '<div style="font-size:0.81rem;color:#64748B;">No snapshots captured for this campaign yet.</div>';
                    }
                }
                snapshotsHtml += '<div id="brdManageInlineSnapBox" style="display:none;margin-top:10px;padding:10px;border:1px solid #BFDBFE;border-radius:10px;background:#F4F8FF;">' +
                    '<div style="display:flex;justify-content:space-between;align-items:center;margin-bottom:6px;">' +
                        '<strong id="brdManageInlineSnapLabel" style="font-size:0.78rem;color:#061A38;"></strong>' +
                        '<button type="button" class="brd-btn-outline brd-btn-sm" onclick="document.getElementById(\'brdManageInlineSnapBox\').style.display=\'none\';">Close Preview</button>' +
                    '</div>' +
                    '<img id="brdManageInlineSnapImg" src="" alt="Snapshot evidence" style="width:100%;max-height:320px;object-fit:contain;border-radius:8px;background:#FFFFFF;">' +
                '</div></div>';

                // Retention Monitoring Section (Campaign-Scoped)
                var retentionHtml = '<div class="brd-card" style="padding:12px 14px;margin-bottom:14px;">' +
                    '<div class="brd-label" style="margin-bottom:8px;">Retention Monitoring</div>';
                if (!retentionItems.length) {
                    retentionHtml += '<div style="font-size:0.81rem;color:#64748B;">No retention monitoring records available until content is submitted.</div>';
                } else {
                    retentionHtml += retentionItems.map(function (rt) {
                        var alertBanner = rt.is_alert
                            ? '<div class="brd-alert error" style="margin:8px 0;padding:9px 12px;font-size:0.79rem;">Attention: Content availability status is <strong>' + escapeHtml(rt.availability_label) + '</strong>. Inspect the check history below before releasing payouts.</div>'
                            : '';
                        var histRows = Array.isArray(rt.history) && rt.history.length
                            ? '<div class="brd-table-wrap" style="margin-top:8px;"><table class="brd-table" style="font-size:0.75rem;"><thead><tr><th>Check</th><th>Stage</th><th>Availability</th><th>HTTP</th><th>Checked</th><th>Details</th></tr></thead><tbody>' +
                                rt.history.map(function (h) {
                                    return '<tr><td>#' + Number(h.check_number) + '</td><td>' + escapeHtml(h.stage) + '</td><td><span class="brd-badge ' + escapeHtml(h.badge_class) + '">' + escapeHtml(h.availability_label) + '</span></td><td style="font-family:monospace;">' + (h.http_code ? 'HTTP ' + Number(h.http_code) : '—') + '</td><td>' + escapeHtml(h.executed_at_formatted) + '</td><td>' + escapeHtml(h.summary || '') + '</td></tr>';
                                }).join('') +
                              '</tbody></table></div>'
                            : '';
                        var runCheckBtn = rt.can_run_check
                            ? '<form method="POST" action="' + escapeHtml(baseUrl) + '/brand.php?tab=campaigns" style="display:inline;margin:0;" data-brd-confirm="Run a live HTTP retention check on this deliverable now?" data-brd-confirm-title="Run Retention Check">' +
                                '<input type="hidden" name="csrf_token" value="' + escapeHtml(csrfToken) + '">' +
                                '<input type="hidden" name="brand_action" value="run_retention_check">' +
                                '<input type="hidden" name="deliverable_id" value="' + Number(rt.deliverable_id) + '">' +
                                '<input type="hidden" name="redirect_tab" value="campaigns">' +
                                '<input type="hidden" name="manage_id" value="' + Number(c.id) + '">' +
                                '<button type="submit" class="brd-btn-navy brd-btn-sm">Run Retention Check</button>' +
                              '</form>'
                            : '';
                        return '<div style="display:flex;justify-content:space-between;align-items:center;gap:10px;flex-wrap:wrap;padding:8px 10px;border:1px solid #E2E8F0;border-radius:9px;background:#FAFBFD;">' +
                                '<div style="font-size:0.78rem;">' +
                                    'Latest Status: <span class="brd-badge ' + escapeHtml(rt.badge_class) + '">' + escapeHtml(rt.availability_label) + '</span> ' +
                                    '&bull; Last Check: <strong>' + escapeHtml(rt.latest_check_at) + '</strong> &bull; Checks: <strong>' + Number(rt.checks_performed) + '</strong>' +
                                    '<div style="font-size:0.72rem;color:#64748B;margin-top:3px;">' + escapeHtml(rt.change_summary) + '</div>' +
                                '</div>' +
                                runCheckBtn +
                            '</div>' + alertBanner + histRows;
                    }).join('');
                }
                retentionHtml += '</div>';

                // Retention Tracker + Payment Milestones (3-stage) inside Manage Modal
                var msSummary = data.milestone_summary || null;
                var msHtml = '';
                if (msSummary && Array.isArray(msSummary.milestones) && msSummary.milestones.length) {
                    var rtTrack = msSummary.retention_tracker || null;
                    var trackBanner = rtTrack
                        ? '<div style="padding:10px 12px;border-radius:9px;background:#F4F8FF;border:1px solid #D9E4F2;margin-bottom:10px;display:flex;justify-content:space-between;align-items:center;gap:10px;flex-wrap:wrap;font-size:0.78rem;">' +
                            '<div><strong>Post Retention Tracker:</strong> Published ' + escapeHtml(rtTrack.publication_date_formatted) + ' &bull; ' + Number(rtTrack.days_completed) + ' / ' + Number(rtTrack.required_days) + ' days completed &bull; <strong>' + Number(rtTrack.days_remaining) + ' days left</strong></div>' +
                            '<span class="brd-badge ' + escapeHtml(rtTrack.badge_class || 'pending') + '">' + escapeHtml(rtTrack.status_label || 'Tracking') + '</span>' +
                          '</div>'
                        : '';
                    var msRowsHtml = msSummary.milestones.map(function (ms) {
                        var mSt = String(ms.status || 'PENDING').toUpperCase();
                        var mBadge = mSt === 'RELEASED' ? 'settled' : (mSt === 'ELIGIBLE' ? 'approved' : (mSt === 'CANCELLED' ? 'rejected' : 'pending'));
                        var relBtn = (mSt === 'ELIGIBLE' && escrow.status === 'HELD' && ['SETTLED', 'CANCELLED', 'REJECTED'].indexOf(c.status) === -1)
                            ? '<form method="POST" action="' + escapeHtml(baseUrl) + '/brand.php?tab=campaigns" style="display:inline;margin:0;" data-brd-confirm="Release simulated milestone payout to creator wallet?" data-brd-confirm-title="Confirm Milestone Release">' +
                                '<input type="hidden" name="csrf_token" value="' + escapeHtml(csrfToken) + '">' +
                                '<input type="hidden" name="brand_action" value="release_milestone">' +
                                '<input type="hidden" name="milestone_id" value="' + Number(ms.id) + '">' +
                                '<input type="hidden" name="redirect_tab" value="campaigns">' +
                                '<input type="hidden" name="manage_id" value="' + Number(c.id) + '">' +
                                '<button type="submit" class="brd-btn-success brd-btn-sm">Release</button>' +
                              '</form>'
                            : '';
                        return '<tr>' +
                            '<td><strong>Stage ' + Number(ms.milestone_order) + '</strong>: ' + escapeHtml(ms.title) + '<div style="font-size:0.71rem;color:#64748B;">' + escapeHtml(ms.condition_label || '') + '</div></td>' +
                            '<td style="font-family:monospace;">' + Number(ms.percentage).toFixed(0) + '%</td>' +
                            '<td style="font-family:monospace;font-weight:700;">₹' + Number(ms.amount).toLocaleString('en-IN', {minimumFractionDigits:2, maximumFractionDigits:2}) + '</td>' +
                            '<td><span class="brd-badge ' + mBadge + '">' + escapeHtml(mSt) + '</span></td>' +
                            '<td>' + (ms.released_at_formatted ? escapeHtml(ms.released_at_formatted) : escapeHtml(ms.expected_release_formatted || '—')) + '</td>' +
                            '<td>' + relBtn + '</td>' +
                        '</tr>';
                    }).join('');
                    msHtml = '<div class="brd-card" style="padding:12px 14px;margin-bottom:14px;">' +
                        '<div style="display:flex;justify-content:space-between;align-items:center;flex-wrap:wrap;gap:8px;margin-bottom:8px;">' +
                            '<div class="brd-label" style="margin:0;">Payment Milestones &amp; Escrow Breakdown</div>' +
                            '<div style="font-size:0.77rem;font-family:monospace;">' +
                                'Released: <strong style="color:#15803D;">₹' + Number(msSummary.released_amount || 0).toLocaleString('en-IN', {minimumFractionDigits:2}) + '</strong> &bull; ' +
                                'Remaining Escrow: <strong>₹' + Number(msSummary.remaining_escrow_balance || 0).toLocaleString('en-IN', {minimumFractionDigits:2}) + '</strong>' +
                            '</div>' +
                        '</div>' +
                        trackBanner +
                        '<div class="brd-table-wrap"><table class="brd-table" style="font-size:0.75rem;"><thead><tr><th>Milestone</th><th>Share</th><th>Amount</th><th>Status</th><th>Release / Expected</th><th>Action</th></tr></thead><tbody>' + msRowsHtml + '</tbody></table></div>' +
                    '</div>';
                }

                // Escrow & Payment Controls
                var escrowBtns = '';
                if (c.can_fund_escrow) {
                    escrowBtns +=
                        '<form method="POST" action="' + escapeHtml(baseUrl) + '/brand.php?tab=campaigns" style="display:inline;margin:0;" data-brd-confirm="Fund simulated escrow for this campaign?" data-brd-confirm-title="Fund Simulated Escrow">' +
                            '<input type="hidden" name="csrf_token" value="' + escapeHtml(csrfToken) + '">' +
                            '<input type="hidden" name="brand_action" value="fund_escrow">' +
                            '<input type="hidden" name="campaign_id" value="' + Number(c.id) + '">' +
                            '<input type="hidden" name="redirect_tab" value="campaigns">' +
                            '<input type="hidden" name="manage_id" value="' + Number(c.id) + '">' +
                            '<button type="submit" class="brd-btn-navy brd-btn-sm">Fund Escrow</button>' +
                        '</form>';
                }
                if (c.can_release_escrow) {
                    escrowBtns +=
                        '<form method="POST" action="' + escapeHtml(baseUrl) + '/brand.php?tab=campaigns" style="display:inline;margin:0 0 0 6px;" data-brd-confirm="Release remaining simulated escrow payout to the creator wallet?" data-brd-confirm-title="Release Escrow Payout">' +
                            '<input type="hidden" name="csrf_token" value="' + escapeHtml(csrfToken) + '">' +
                            '<input type="hidden" name="brand_action" value="release_escrow">' +
                            '<input type="hidden" name="campaign_id" value="' + Number(c.id) + '">' +
                            '<input type="hidden" name="redirect_tab" value="campaigns">' +
                            '<input type="hidden" name="manage_id" value="' + Number(c.id) + '">' +
                            '<button type="submit" class="brd-btn-gold brd-btn-sm">Release Escrow Payout</button>' +
                        '</form>';
                }
                if (c.can_refund_escrow) {
                    escrowBtns +=
                        '<form method="POST" action="' + escapeHtml(baseUrl) + '/brand.php?tab=campaigns" style="display:inline;margin:0 0 0 6px;" data-brd-confirm="Initiate eligible simulated refund back to Brand wallet?" data-brd-confirm-title="Initiate Simulated Refund">' +
                            '<input type="hidden" name="csrf_token" value="' + escapeHtml(csrfToken) + '">' +
                            '<input type="hidden" name="brand_action" value="refund_escrow">' +
                            '<input type="hidden" name="campaign_id" value="' + Number(c.id) + '">' +
                            '<input type="hidden" name="redirect_tab" value="campaigns">' +
                            '<input type="hidden" name="manage_id" value="' + Number(c.id) + '">' +
                            '<button type="submit" class="brd-btn-outline brd-btn-sm">Initiate Refund</button>' +
                        '</form>';
                }

                var escrowHtml = '<div class="brd-card" style="padding:12px 14px;">' +
                    '<div style="display:flex;justify-content:space-between;align-items:center;gap:10px;flex-wrap:wrap;margin-bottom:8px;">' +
                        '<div><div class="brd-label" style="margin:0;">Escrow &amp; Payment Status</div>' +
                        '<div style="font-size:0.8rem;color:#475569;margin-top:2px;">Current State: <strong>' + escapeHtml(escrow.status) + '</strong>' + (escrow.reference_code ? ' &bull; Ref: <span style="font-family:monospace;">' + escapeHtml(escrow.reference_code) + '</span>' : '') + '</div></div>' +
                        '<div>' + escrowBtns + '</div>' +
                    '</div>' +
                    (escrow.transactions && escrow.transactions.length
                        ? '<div class="brd-table-wrap"><table class="brd-table" style="font-size:0.76rem;"><thead><tr><th>Type</th><th>Amount</th><th>Status</th><th>Reference</th><th>Date</th></tr></thead><tbody>' +
                            escrow.transactions.map(function (tx) {
                                return '<tr><td>' + escapeHtml(tx.transaction_type) + '</td><td style="font-family:monospace;font-weight:700;">' + escapeHtml(tx.amount_formatted) + '</td><td><span class="brd-badge ' + escapeHtml(tx.status.toLowerCase()) + '">' + escapeHtml(tx.status) + '</span></td><td style="font-family:monospace;">' + escapeHtml(tx.reference_code || '—') + '</td><td>' + escapeHtml(tx.created_at_formatted) + '</td></tr>';
                            }).join('') +
                          '</tbody></table></div>'
                        : '<div style="font-size:0.8rem;color:#64748B;">No escrow ledger transactions recorded yet for this campaign.</div>') +
                '</div>';

                body.innerHTML = headerHtml + metricsHtml + briefHtml + creatorsHtml + appsHtml + workHtml + snapshotsHtml + retentionHtml + msHtml + escrowHtml;
            })
            .catch(function () {
                body.innerHTML = '<div class="brd-alert error">Unable to load campaign management details.</div>';
            });
    };

    window.brdShowInlineManageSnapshot = function (imgUrl, label) {
        var box = document.getElementById('brdManageInlineSnapBox');
        var img = document.getElementById('brdManageInlineSnapImg');
        var lbl = document.getElementById('brdManageInlineSnapLabel');
        if (!box || !img) return;
        img.src = imgUrl;
        if (lbl) lbl.textContent = label || 'Captured Snapshot Evidence';
        box.style.display = 'block';
    };

    window.brdOpenLockEscrowModal = function (campId, campTitle, amount, availBal) {
        var idInput = document.getElementById('brdLockEscCampIdInput');
        var nameEl = document.getElementById('brdLockEscCampName');
        var availEl = document.getElementById('brdLockEscAvailBal');
        var amtEl = document.getElementById('brdLockEscAmt');
        var afterEl = document.getElementById('brdLockEscAfterBal');
        var errEl = document.getElementById('brdLockEscError');
        var btn = document.getElementById('brdLockEscConfirmBtn');
        var amtNum = Number(amount || 0);
        var balNum = Number(availBal || 0);
        var fmt = function (v) { return '₹' + Number(v).toLocaleString('en-IN', { minimumFractionDigits: 2, maximumFractionDigits: 2 }); };

        if (idInput) idInput.value = String(Number(campId || 0));
        if (nameEl) nameEl.textContent = campTitle || ('Campaign #' + campId);
        if (availEl) availEl.textContent = fmt(balNum);
        if (amtEl) amtEl.textContent = fmt(amtNum);
        if (afterEl) {
            afterEl.textContent = balNum >= amtNum ? fmt(balNum - amtNum) : 'Insufficient balance';
            afterEl.style.color = balNum >= amtNum ? '#15803D' : '#B91C1C';
        }
        if (errEl) {
            if (balNum + 0.001 < amtNum) {
                errEl.textContent = 'Insufficient available simulated balance (' + fmt(balNum) + ') to lock ' + fmt(amtNum) + '.';
                errEl.style.display = 'block';
            } else {
                errEl.style.display = 'none';
                errEl.textContent = '';
            }
        }
        if (btn) {
            btn.disabled = false;
            btn.textContent = 'Confirm & Lock Escrow';
        }
        openModal('brdLockEscrowModal');
    };

    window.brdOpenLinkDetails = function (payload) {
        var body = document.getElementById('brdLinkDetBody');
        var hTitle = document.getElementById('brdLinkDetTitle');
        if (!body || !payload) return;
        if (hTitle) hTitle.textContent = 'Link Verification — ' + (payload.campaign_title || 'Campaign');
        var hist = Array.isArray(payload.history) ? payload.history : [];
        body.innerHTML =
            '<div class="brd-esc-modal-summary">' +
                '<div class="brd-esc-modal-row"><span>Creator</span><strong>' + escapeHtml(payload.creator_name || '') + ' (' + escapeHtml(payload.platform || '') + ')</strong></div>' +
                '<div class="brd-esc-modal-row"><span>Latest Link Status</span><strong>' + escapeHtml(payload.link_status_label || 'Pending') + (payload.http_code ? ' (HTTP ' + Number(payload.http_code) + ')' : '') + '</strong></div>' +
                '<div class="brd-esc-modal-row"><span>Resolved IP / Latency</span><strong style="font-family:monospace;">' + escapeHtml(payload.ip_resolved || '—') + (payload.latency_ms ? ' • ' + Number(payload.latency_ms) + 'ms' : '') + '</strong></div>' +
                '<div class="brd-esc-modal-row"><span>Capture Status</span><strong>' + escapeHtml(payload.capture_status || 'PENDING') + '</strong></div>' +
            '</div>' +
            '<div style="font-size:0.78rem;background:#F4F8FF;border:1px solid #D9E4F2;border-radius:10px;padding:10px 12px;margin-bottom:12px;">' +
                '<div><strong>Submitted URL:</strong> <a href="' + escapeHtml(payload.submitted_url || '#') + '" target="_blank" rel="noopener noreferrer" style="color:#1D4ED8;word-break:break-all;">' + escapeHtml(payload.submitted_url || '') + '</a></div>' +
                (payload.final_url && payload.final_url !== payload.submitted_url ? '<div style="margin-top:4px;"><strong>Final Redirect URL:</strong> <span style="word-break:break-all;">' + escapeHtml(payload.final_url) + '</span></div>' : '') +
                (payload.capture_reason ? '<div style="margin-top:4px;color:#475569;"><strong>Capture Note:</strong> ' + escapeHtml(payload.capture_reason) + '</div>' : '') +
            '</div>' +
            (hist.length
                ? '<div class="brd-table-wrap"><table class="brd-table" style="font-size:0.76rem;"><thead><tr><th>Checked At</th><th>Source</th><th>Status</th><th>HTTP</th><th>Latency</th><th>Result</th></tr></thead><tbody>' +
                    hist.map(function (h) {
                        return '<tr><td style="font-family:monospace;">' + escapeHtml(h.checked_at) + '</td><td>' + escapeHtml(h.source) + '</td><td><span class="brd-badge ' + escapeHtml(h.badge) + '">' + escapeHtml(h.status_label) + '</span></td><td style="font-family:monospace;">' + (h.http_code ? 'HTTP ' + Number(h.http_code) : '—') + '</td><td style="font-family:monospace;">' + (h.latency_ms ? Number(h.latency_ms) + 'ms' : '—') + '</td><td>' + escapeHtml(h.summary || '') + '</td></tr>';
                    }).join('') +
                  '</tbody></table></div>'
                : '<p style="color:#64748B;font-size:0.82rem;">No link check attempts recorded yet.</p>');
        openModal('brdLinkDetailModal');
    };

    window.brdOpenSnapshotPreview = function (imgUrl, title, capturedAt, recordId, downloadUrl) {
        var body = document.getElementById('brdSnapPrevBody');
        var hTitle = document.getElementById('brdSnapPrevTitle');
        if (!body) return;
        if (hTitle) hTitle.textContent = title || 'Snapshot Evidence Preview';
        var dlHref = downloadUrl || (imgUrl + (imgUrl.indexOf('?') !== -1 ? '&' : '?') + 'download=1');
        body.innerHTML =
            '<div style="border-radius:10px;overflow:auto;max-height:72vh;border:1px solid #D9E4F2;background:#0F172A;margin-bottom:12px;padding:6px;">' +
                '<img src="' + escapeHtml(imgUrl) + '" alt="Captured Snapshot Evidence" style="max-width:100%;max-height:70vh;width:auto;height:auto;object-fit:contain;display:block;margin:0 auto;">' +
            '</div>' +
            '<div style="display:flex;justify-content:space-between;align-items:center;font-size:0.8rem;color:#475569;flex-wrap:wrap;gap:10px;">' +
                '<div><span>Captured At: <strong>' + escapeHtml(capturedAt || '—') + '</strong></span> &bull; <span style="font-family:monospace;">Snapshot Record #' + Number(recordId || 0) + '</span></div>' +
                '<div style="display:flex;gap:8px;align-items:center;">' +
                    '<a href="' + escapeHtml(dlHref) + '" download class="brd-btn-navy brd-btn-sm">Download</a>' +
                    '<button type="button" class="brd-btn-outline brd-btn-sm" data-brd-close-modal="brdSnapshotPreviewModal">Close</button>' +
                '</div>' +
            '</div>';
        openModal('brdSnapshotPreviewModal');
    };

    window.brdOpenSnapshotHistory = function (payload) {
        var body = document.getElementById('brdSnapHistBody');
        var hTitle = document.getElementById('brdSnapHistTitle');
        if (!body || !payload) return;
        if (hTitle) hTitle.textContent = 'Snapshot History — ' + (payload.campaign_title || 'Campaign');
        var hist = Array.isArray(payload.history) ? payload.history : [];
        if (!hist.length) {
            body.innerHTML = '<div style="padding:20px;text-align:center;color:#64748B;">No capture attempts recorded yet.</div>';
            openModal('brdSnapshotHistoryModal');
            return;
        }
        body.innerHTML =
            '<div style="font-size:0.8rem;color:#475569;margin-bottom:12px;">' +
                'Creator: <strong>' + escapeHtml(payload.creator_name || '') + '</strong> (' + escapeHtml(payload.creator_handle || '') + ') &bull; ' +
                '<a href="' + escapeHtml(payload.content_url || '#') + '" target="_blank" rel="noopener noreferrer" style="color:#1D4ED8;">Open Original Content &nearr;</a>' +
            '</div>' +
            '<div style="display:grid;grid-template-columns:repeat(auto-fit,minmax(220px,1fr));gap:12px;">' +
                hist.map(function (h) {
                    var hasImg = !!h.image_url;
                    var imgBlock = hasImg
                        ? '<img src="' + escapeHtml(h.image_url) + '" alt="Snapshot" style="width:100%;height:140px;object-fit:cover;border-radius:8px;border:1px solid #CBD5E1;cursor:pointer;" onclick="document.getElementById(\'brdSnapshotHistoryModal\').classList.remove(\'open\'); brdOpenSnapshotPreview(' + JSON.stringify(h.image_url) + ', ' + JSON.stringify((payload.campaign_title || '') + ' — ' + h.stage) + ', ' + JSON.stringify(h.captured_at_formatted) + ', ' + Number(h.record_id) + ', ' + JSON.stringify(h.download_url || '') + ');">'
                        : '<div style="width:100%;height:110px;border-radius:8px;border:1px dashed #F59E0B;background:#FFFBEB;display:flex;flex-direction:column;align-items:center;justify-content:center;padding:10px;text-align:center;">' +
                            '<strong style="font-size:0.78rem;color:#B45309;">Capture Unavailable</strong>' +
                            '<span style="font-size:0.7rem;color:#78350F;margin-top:4px;">' + escapeHtml(h.failure_reason || 'Blocked or restricted') + '</span>' +
                          '</div>';
                    var dlBtn = hasImg && h.download_url
                        ? '<div style="margin-top:8px;"><a href="' + escapeHtml(h.download_url) + '" class="brd-btn-outline brd-btn-sm">Download Evidence</a></div>'
                        : '';
                    return '<div class="brd-card" style="padding:10px;">' +
                        imgBlock +
                        '<div style="font-weight:700;font-size:0.8rem;color:#061A38;margin-top:8px;">' + escapeHtml(h.stage || 'Snapshot') + '</div>' +
                        '<div style="font-size:0.74rem;color:#64748B;">Captured: ' + escapeHtml(h.captured_at_formatted) + '</div>' +
                        '<div style="font-size:0.72rem;color:#64748B;font-family:monospace;">Record #' + Number(h.record_id) + ' &bull; ' + escapeHtml(h.capture_status || h.status || '') + '</div>' +
                        dlBtn +
                    '</div>';
                }).join('') +
            '</div>';
        openModal('brdSnapshotHistoryModal');
    };

    window.brdOpenRetentionHistory = function (payload) {
        var body = document.getElementById('brdRetHistBody');
        var hTitle = document.getElementById('brdRetHistTitle');
        if (!body || !payload) return;
        if (hTitle) hTitle.textContent = 'Retention Check History — ' + (payload.campaign_title || 'Campaign');
        var hist = Array.isArray(payload.history) ? payload.history : [];
        body.innerHTML =
            '<div style="display:flex;justify-content:space-between;align-items:center;gap:10px;flex-wrap:wrap;margin-bottom:12px;padding:10px 12px;background:#F4F8FF;border-radius:10px;border:1px solid #D9E4F2;">' +
                '<div style="font-size:0.8rem;color:#1E293B;">' +
                    '<strong>' + escapeHtml(payload.creator_name || '') + '</strong> &bull; ' + escapeHtml(payload.platform || '') +
                    '<div style="font-size:0.74rem;color:#64748B;margin-top:2px;">' + escapeHtml(payload.change_summary || '') + '</div>' +
                '</div>' +
                '<a href="' + escapeHtml(payload.content_url || '#') + '" target="_blank" rel="noopener noreferrer" class="brd-btn-outline brd-btn-sm">Original URL &nearr;</a>' +
            '</div>' +
            (hist.length
                ? '<div class="brd-table-wrap"><table class="brd-table" style="font-size:0.78rem;"><thead><tr><th>Check #</th><th>Stage</th><th>Availability</th><th>HTTP</th><th>Latency</th><th>Checked At</th><th>Summary</th></tr></thead><tbody>' +
                    hist.map(function (h) {
                        return '<tr><td>#' + Number(h.check_number) + '</td><td>' + escapeHtml(h.stage) + '</td><td><span class="brd-badge ' + escapeHtml(h.badge_class) + '">' + escapeHtml(h.availability_label) + '</span></td><td style="font-family:monospace;">' + (h.http_code ? 'HTTP ' + Number(h.http_code) : '—') + '</td><td style="font-family:monospace;">' + (h.response_time_ms ? Number(h.response_time_ms) + 'ms' : '—') + '</td><td>' + escapeHtml(h.executed_at_formatted) + '</td><td>' + escapeHtml(h.summary || '') + '</td></tr>';
                    }).join('') +
                  '</tbody></table></div>'
                : '<p style="color:#64748B;font-size:0.83rem;">No retention checks recorded yet.</p>');
        openModal('brdRetentionHistoryModal');
    };

    window.brdToast = function (message, type) {
        var box = document.getElementById('brdToastContainer');
        if (!box) return;
        var toast = document.createElement('div');
        toast.className = 'brd-toast ' + (type === 'error' ? 'error' : 'success');
        var span = document.createElement('span');
        span.textContent = message || (type === 'error' ? 'Action failed.' : 'Completed.');
        var closeBtn = document.createElement('button');
        closeBtn.type = 'button';
        closeBtn.className = 'brd-toast-close';
        closeBtn.setAttribute('aria-label', 'Dismiss notification');
        closeBtn.innerHTML = '&times;';
        closeBtn.addEventListener('click', function () {
            if (toast.parentNode) toast.parentNode.removeChild(toast);
        });
        toast.appendChild(span);
        toast.appendChild(closeBtn);
        box.appendChild(toast);
        setTimeout(function () {
            if (toast.parentNode) toast.parentNode.removeChild(toast);
        }, 4600);
    };

    var pendingConfirmHandler = null;
    function openConfirmActionModal(title, message, proceedLabel, proceedClass, onProceed) {
        var titleEl = document.getElementById('brdConfirmModalTitle');
        var msgEl = document.getElementById('brdConfirmModalMsg');
        var btnEl = document.getElementById('brdConfirmActionProceed');
        if (!titleEl || !msgEl || !btnEl) return false;
        titleEl.textContent = title || 'Confirm Action';
        msgEl.textContent = message || 'Please confirm this action.';
        btnEl.textContent = proceedLabel || 'Confirm';
        btnEl.className = proceedClass || 'brd-btn-navy';
        btnEl.disabled = false;
        pendingConfirmHandler = onProceed;
        openModal('brdConfirmActionModal');
        return true;
    }

    function initConfirmDelegation() {
        var proceedBtn = document.getElementById('brdConfirmActionProceed');
        if (proceedBtn) {
            proceedBtn.addEventListener('click', function () {
                if (typeof pendingConfirmHandler === 'function') {
                    var fn = pendingConfirmHandler;
                    pendingConfirmHandler = null;
                    fn();
                } else {
                    closeModal('brdConfirmActionModal');
                }
            });
        }

        document.addEventListener('submit', function (e) {
            var form = e.target;
            if (!form || !form.matches || !form.matches('form[data-brd-confirm]')) return;
            if (form.dataset.brdConfirmed === '1') {
                form.dataset.brdConfirmed = '';
                return;
            }
            e.preventDefault();
            var msg = form.getAttribute('data-brd-confirm') || 'Confirm this action?';
            var title = form.getAttribute('data-brd-confirm-title') || 'Confirm Action';
            var ok = openConfirmActionModal(title, msg, 'Confirm', 'brd-btn-navy', function () {
                closeModal('brdConfirmActionModal');
                form.dataset.brdConfirmed = '1';
                form.submit();
            });
            if (!ok) {
                form.dataset.brdConfirmed = '1';
                form.submit();
            }
        });
    }

    function formatInrClient(num) {
        return '₹' + Number(num || 0).toLocaleString('en-IN', { minimumFractionDigits: 2, maximumFractionDigits: 2 });
    }

    function animateKpiValue(el, targetVal, formattedText) {
        if (!el) return;
        var reduced = window.matchMedia && window.matchMedia('(prefers-reduced-motion: reduce)').matches;
        var startVal = Number(el.getAttribute('data-brd-count-inr') || 0);
        el.setAttribute('data-brd-count-inr', String(targetVal));
        if (reduced || !isFinite(targetVal)) {
            el.textContent = formattedText || formatInrClient(targetVal);
            return;
        }
        var duration = 420;
        var t0 = performance.now();
        function tick(now) {
            var p = Math.min(1, (now - t0) / duration);
            var eased = 1 - Math.pow(1 - p, 3);
            var cur = startVal + (targetVal - startVal) * eased;
            el.textContent = p >= 1 && formattedText ? formattedText : formatInrClient(cur);
            if (p < 1) requestAnimationFrame(tick);
        }
        requestAnimationFrame(tick);
    }

    function applyEscrowFiltersAndSort() {
        var grid = document.getElementById('brdEscrowCardsGrid');
        if (!grid) return;
        var q = ((document.getElementById('brdEscSearchInput') || {}).value || '').trim().toLowerCase();
        var campSt = ((document.getElementById('brdEscCampFilter') || {}).value || 'all').toLowerCase();
        var escSt = ((document.getElementById('brdEscStatusFilter') || {}).value || 'all').toLowerCase();
        var verifSt = ((document.getElementById('brdEscVerifFilter') || {}).value || 'all').toLowerCase();
        var sortBy = ((document.getElementById('brdEscSortSelect') || {}).value || 'newest').toLowerCase();

        var cards = Array.prototype.slice.call(grid.querySelectorAll('[data-brd-escrow-card]'));
        cards.sort(function (a, b) {
            if (sortBy === 'oldest') {
                return Number(a.dataset.campId || 0) - Number(b.dataset.campId || 0);
            }
            if (sortBy === 'payment_status') {
                var diff = Number(a.dataset.paymentOrder || 9) - Number(b.dataset.paymentOrder || 9);
                return diff !== 0 ? diff : Number(b.dataset.campId || 0) - Number(a.dataset.campId || 0);
            }
            if (sortBy === 'budget_desc') {
                return Number(b.dataset.budget || 0) - Number(a.dataset.budget || 0);
            }
            return Number(b.dataset.campId || 0) - Number(a.dataset.campId || 0);
        });

        var shown = 0;
        cards.forEach(function (card) {
            grid.appendChild(card);
            var hay = (card.getAttribute('data-brd-searchable') || '').toLowerCase();
            var matchQ = q === '' || hay.indexOf(q) !== -1;
            var matchC = campSt === 'all' || (card.dataset.campaignStatus || '') === campSt;
            var matchE = escSt === 'all' || (card.dataset.escrowStatus || '') === escSt;
            var matchV = verifSt === 'all' || (card.dataset.verifStatus || '') === verifSt;
            var vis = matchQ && matchC && matchE && matchV;
            card.style.display = vis ? '' : 'none';
            if (vis) shown++;
        });

        var countEl = document.getElementById('brdEscResultCount');
        if (countEl) {
            countEl.textContent = 'Showing ' + shown + ' of ' + cards.length + ' campaigns';
        }
        var emptyEl = document.getElementById('brdEscNoMatches');
        if (emptyEl) {
            emptyEl.hidden = shown > 0;
        }
    }

    function applyEscrowAjaxSuccess(data) {
        if (!data) return;
        if (data.kpis) {
            animateKpiValue(document.querySelector('[data-brd-kpi="wallet"]'), Number(data.kpis.wallet), data.kpis.wallet_formatted);
            animateKpiValue(document.querySelector('[data-brd-kpi="held"]'), Number(data.kpis.held), data.kpis.held_formatted);
            animateKpiValue(document.querySelector('[data-brd-kpi="released"]'), Number(data.kpis.released), data.kpis.released_formatted);
            animateKpiValue(document.querySelector('[data-brd-kpi="refunded"]'), Number(data.kpis.refunded), data.kpis.refunded_formatted);
        }
        if (data.campaign_id && data.card_html) {
            var oldCard = document.getElementById('brd-escrow-card-' + Number(data.campaign_id));
            if (oldCard) {
                var tmp = document.createElement('div');
                tmp.innerHTML = data.card_html.trim();
                var fresh = tmp.firstElementChild;
                if (fresh && oldCard.parentNode) {
                    oldCard.parentNode.replaceChild(fresh, oldCard);
                }
            }
        }
        var txBody = document.getElementById('brdEscTxBody');
        if (txBody && typeof data.transactions_html === 'string') {
            txBody.innerHTML = data.transactions_html;
        }
        var crBody = document.getElementById('brdEscCreatorBody');
        if (crBody && typeof data.creator_payments_html === 'string') {
            crBody.innerHTML = data.creator_payments_html;
        }
        applyEscrowFiltersAndSort();
    }

    function postEscrowAjax(formData) {
        formData.set('ajax', '1');
        var relForm = document.getElementById('brdEscrowReleaseForm');
        var actionUrl = (relForm && relForm.getAttribute('action')) || 'brand.php?tab=escrow';
        return fetch(actionUrl, {
            method: 'POST',
            body: formData,
            credentials: 'same-origin'
        }).then(function (res) {
            return res.json().catch(function () { return { success: false, error: 'Unexpected server response.' }; });
        });
    }

    function initEscrowDashboard() {
        var grid = document.getElementById('brdEscrowCardsGrid');
        if (!grid) return;

        // Initial smooth number count-up on load
        var reduced = window.matchMedia && window.matchMedia('(prefers-reduced-motion: reduce)').matches;
        if (!reduced) {
            document.querySelectorAll('[data-brd-count-inr]').forEach(function (el) {
                var target = Number(el.getAttribute('data-brd-count-inr') || 0);
                var finalTxt = el.textContent;
                if (target > 0) {
                    el.setAttribute('data-brd-count-inr', '0');
                    animateKpiValue(el, target, finalTxt);
                }
            });
        }

        // Filter & Sort bindings
        ['brdEscSearchInput', 'brdEscCampFilter', 'brdEscStatusFilter', 'brdEscVerifFilter', 'brdEscSortSelect'].forEach(function (id) {
            var el = document.getElementById(id);
            if (!el) return;
            el.addEventListener(el.tagName === 'INPUT' ? 'input' : 'change', applyEscrowFiltersAndSort);
        });

        var resetBtn = document.getElementById('brdEscResetFilters');
        if (resetBtn) {
            resetBtn.addEventListener('click', function () {
                var s = document.getElementById('brdEscSearchInput'); if (s) s.value = '';
                var c = document.getElementById('brdEscCampFilter'); if (c) c.value = 'all';
                var e = document.getElementById('brdEscStatusFilter'); if (e) e.value = 'all';
                var v = document.getElementById('brdEscVerifFilter'); if (v) v.value = 'all';
                var o = document.getElementById('brdEscSortSelect'); if (o) o.value = 'newest';
                applyEscrowFiltersAndSort();
            });
        }

        // Open Release Confirmation Modal, Refund Modal, or Fund Escrow Confirmation
        grid.addEventListener('click', function (ev) {
            var relTrigger = ev.target.closest('[data-brd-release-payload]');
            if (relTrigger) {
                try {
                    var p = JSON.parse(relTrigger.getAttribute('data-brd-release-payload'));
                    document.getElementById('brdRelCampName').textContent = p.campaign_title || 'Campaign';
                    document.getElementById('brdRelCreatorName').textContent = p.creator_name || 'Creator';
                    document.getElementById('brdRelMilestoneTitle').textContent = p.milestone_title || 'Milestone';
                    document.getElementById('brdRelMilestoneDesc').textContent = p.milestone_desc || '';
                    document.getElementById('brdRelAmount').textContent = p.amount_formatted || '—';
                    var bdWrap = document.getElementById('brdRelBreakdownWrap');
                    var totEl = document.getElementById('brdRelTotalPayout');
                    var paidRemEl = document.getElementById('brdRelPaidRem');
                    var stgEl = document.getElementById('brdRelStageBreakdown');
                    var chkEl = document.getElementById('brdRelCheckpoints');
                    if (bdWrap && (p.total_budget_formatted || (p.stages && p.stages.length))) {
                        bdWrap.style.display = 'block';
                        if (totEl) totEl.textContent = p.total_budget_formatted || '—';
                        if (paidRemEl) paidRemEl.textContent = (p.released_formatted || '₹0.00') + ' released / ' + (p.remaining_formatted || '₹0.00') + ' held';
                        if (stgEl) {
                            stgEl.innerHTML = '';
                            (p.stages || []).forEach(function (st) {
                                var row = document.createElement('div');
                                row.style.display = 'flex';
                                row.style.justifyContent = 'space-between';
                                row.style.marginTop = '2px';
                                row.textContent = 'Stage ' + st.order + ' (' + st.pct + '% — ' + st.title + '): ' + st.amount_formatted + ' [' + st.status + ']';
                                stgEl.appendChild(row);
                            });
                        }
                        if (chkEl) {
                            chkEl.innerHTML = '';
                            if (p.checkpoints && p.checkpoints.length) {
                                var ckHead = document.createElement('div');
                                ckHead.style.fontWeight = '700';
                                ckHead.textContent = 'Retention Checks: ' + p.checkpoints.join(' • ');
                                chkEl.appendChild(ckHead);
                            }
                        }
                    } else if (bdWrap) {
                        bdWrap.style.display = 'none';
                    }
                    var stBadge = document.getElementById('brdRelEscrowStatus');
                    if (stBadge) {
                        var eSt = String(p.escrow_status || 'HELD').toUpperCase();
                        stBadge.textContent = eSt + (p.escrow_ref ? ' • ' + p.escrow_ref : '');
                        stBadge.className = 'brd-badge ' + eSt.toLowerCase();
                    }
                    var cBtn = document.getElementById('brdRelConfirmBtn');
                    if (cBtn) {
                        cBtn.disabled = false;
                        cBtn.textContent = p.is_final ? 'Confirm Final Escrow Release' : 'Confirm Release';
                    }
                    document.getElementById('brdRelActionInput').value = p.type === 'full' ? 'release_escrow' : 'release_milestone';
                    document.getElementById('brdRelCampIdInput').value = Number(p.campaign_id || 0);
                    document.getElementById('brdRelMsIdInput').value = Number(p.milestone_id || 0);
                    var errBox = document.getElementById('brdRelErrorBox');
                    if (errBox) { errBox.style.display = 'none'; errBox.textContent = ''; }
                    openModal('brdEscrowReleaseModal');
                } catch (err) {}
                return;
            }

            var refTrigger = ev.target.closest('[data-brd-refund-payload]');
            if (refTrigger) {
                try {
                    var r = JSON.parse(refTrigger.getAttribute('data-brd-refund-payload'));
                    document.getElementById('brdRefCampName').textContent = r.campaign_title || 'Campaign';
                    document.getElementById('brdRefCreatorName').textContent = r.creator_name || 'Unassigned';
                    document.getElementById('brdRefStatusLabel').textContent = (r.campaign_status || '') + ' • ' + (r.escrow_status || '');
                    document.getElementById('brdRefAmount').textContent = r.refundable_formatted || '—';
                    document.getElementById('brdRefCampIdInput').value = Number(r.campaign_id || 0);
                    var sel = document.getElementById('brdRefReasonSelect'); if (sel) sel.value = '';
                    var txt = document.getElementById('brdRefReasonText'); if (txt) txt.value = '';
                    var rErr = document.getElementById('brdRefErrorBox');
                    if (rErr) { rErr.style.display = 'none'; rErr.textContent = ''; }
                    openModal('brdEscrowRefundModal');
                } catch (err) {}
                return;
            }

            var fundTrigger = ev.target.closest('[data-brd-fund-payload]');
            if (fundTrigger) {
                try {
                    var f = JSON.parse(fundTrigger.getAttribute('data-brd-fund-payload'));
                    openConfirmActionModal(
                        'Fund Simulated Escrow',
                        'Lock simulated escrow of ' + (f.amount_formatted || '') + ' for "' + (f.campaign_title || 'Campaign') + '" (' + (f.escrow_ref || '') + ')?',
                        'Confirm Fund Escrow',
                        'brd-btn-gold',
                        function () {
                            var btn = document.getElementById('brdConfirmActionProceed');
                            if (btn) { btn.disabled = true; btn.textContent = 'Processing...'; }
                            var relForm = document.getElementById('brdEscrowReleaseForm');
                            var csrf = relForm ? relForm.querySelector('[name="csrf_token"]').value : '';
                            var fd = new FormData();
                            fd.append('csrf_token', csrf);
                            fd.append('brand_action', 'fund_escrow');
                            fd.append('campaign_id', String(Number(f.campaign_id || 0)));
                            postEscrowAjax(fd).then(function (res) {
                                closeModal('brdConfirmActionModal');
                                if (res && res.success) {
                                    applyEscrowAjaxSuccess(res);
                                    window.brdToast(res.message || 'Simulated escrow funded cleanly.', 'success');
                                } else {
                                    window.brdToast((res && res.error) || 'Unable to fund escrow.', 'error');
                                }
                            }).catch(function () {
                                closeModal('brdConfirmActionModal');
                                window.brdToast('Network error while funding simulated escrow.', 'error');
                            });
                        }
                    );
                } catch (err) {}
            }
        });

        // Release Modal AJAX Submit (duplicate-click protected)
        var relFormEl = document.getElementById('brdEscrowReleaseForm');
        if (relFormEl) {
            relFormEl.addEventListener('submit', function (ev) {
                ev.preventDefault();
                if (relFormEl.dataset.submitting === '1') return;
                relFormEl.dataset.submitting = '1';
                var btn = document.getElementById('brdRelConfirmBtn');
                var errBox = document.getElementById('brdRelErrorBox');
                if (errBox) { errBox.style.display = 'none'; errBox.textContent = ''; }
                if (btn) { btn.disabled = true; btn.textContent = 'Processing...'; }
                postEscrowAjax(new FormData(relFormEl)).then(function (res) {
                    relFormEl.dataset.submitting = '0';
                    if (res && res.success) {
                        if (btn) { btn.disabled = true; btn.textContent = 'Released'; }
                        closeModal('brdEscrowReleaseModal');
                        applyEscrowAjaxSuccess(res);
                        window.brdToast(res.message || 'Final Payment Released Successfully', 'success');
                    } else {
                        if (btn) { btn.disabled = false; btn.textContent = 'Confirm Release'; }
                        var msg = (res && res.error) || 'Unable to process release.';
                        if (errBox) { errBox.textContent = msg; errBox.style.display = 'flex'; }
                        window.brdToast(msg, 'error');
                    }
                }).catch(function () {
                    relFormEl.dataset.submitting = '0';
                    if (btn) { btn.disabled = false; btn.textContent = 'Confirm Release'; }
                    window.brdToast('Request failed. Please try again.', 'error');
                });
            });
        }

        // Refund Reason Preset Sync & Modal AJAX Submit
        var refSel = document.getElementById('brdRefReasonSelect');
        var refTxt = document.getElementById('brdRefReasonText');
        if (refSel && refTxt) {
            refSel.addEventListener('change', function () {
                if (refSel.value && !refTxt.value.trim()) {
                    refTxt.value = refSel.value;
                } else if (refSel.value) {
                    refTxt.value = refSel.value;
                }
            });
        }

        var refFormEl = document.getElementById('brdEscrowRefundForm');
        if (refFormEl) {
            refFormEl.addEventListener('submit', function (ev) {
                ev.preventDefault();
                var btn = document.getElementById('brdRefConfirmBtn');
                var errBox = document.getElementById('brdRefErrorBox');
                var reasonVal = refTxt ? refTxt.value.trim() : '';
                if (!reasonVal) {
                    if (errBox) { errBox.textContent = 'Please provide a reason for initiating the simulated refund.'; errBox.style.display = 'flex'; }
                    return;
                }
                if (errBox) { errBox.style.display = 'none'; errBox.textContent = ''; }
                if (btn) { btn.disabled = true; btn.textContent = 'Processing...'; }
                postEscrowAjax(new FormData(refFormEl)).then(function (res) {
                    if (btn) { btn.disabled = false; btn.textContent = 'Confirm Refund'; }
                    if (res && res.success) {
                        closeModal('brdEscrowRefundModal');
                        applyEscrowAjaxSuccess(res);
                        window.brdToast(res.message || 'Simulated refund processed cleanly.', 'success');
                    } else {
                        var msg = (res && res.error) || 'Unable to process refund.';
                        if (errBox) { errBox.textContent = msg; errBox.style.display = 'flex'; }
                        window.brdToast(msg, 'error');
                    }
                }).catch(function () {
                    if (btn) { btn.disabled = false; btn.textContent = 'Confirm Refund'; }
                    window.brdToast('Request failed. Please try again.', 'error');
                });
            });
        }
    }

    function syncBrandNotificationBadges(unreadCount) {
        var cnt = Math.max(0, Number(unreadCount || 0));
        ['brdHeaderNotifBadge', 'brdSidebarNotifBadge'].forEach(function (id) {
            var badge = document.getElementById(id);
            if (!badge) return;
            if (cnt <= 0) {
                badge.style.display = 'none';
                badge.textContent = '0';
            } else {
                badge.style.display = '';
                badge.textContent = String(cnt);
            }
        });
        var pill = document.getElementById('brdNotifUnreadPill');
        if (pill) pill.textContent = String(cnt);
        var dropCnt = document.getElementById('brdDropUnreadCount');
        if (dropCnt) dropCnt.textContent = String(cnt);
        var markAllBtn = document.getElementById('brdMarkAllReadBtn');
        if (markAllBtn) markAllBtn.disabled = cnt <= 0;
        var dropMarkAll = document.getElementById('brdDropMarkAllRead');
        if (dropMarkAll) dropMarkAll.disabled = cnt <= 0;
    }

    function initHeaderNotifDropdown() {
        var toggle = document.getElementById('brdNotifBellToggle');
        var dropdown = document.getElementById('brdNotifDropdown');
        if (!toggle || !dropdown) return;

        var csrf = dropdown.getAttribute('data-csrf') || '';
        var endpoint = dropdown.getAttribute('data-endpoint') || 'brand.php?tab=notifications';

        function postNotif(action, notifId) {
            var fd = new FormData();
            fd.append('csrf_token', csrf);
            fd.append('brand_action', action);
            if (notifId) fd.append('notif_id', String(notifId));
            fd.append('ajax', '1');
            return fetch(endpoint, { method: 'POST', body: fd, credentials: 'same-origin' })
                .then(function (r) { return r.json(); });
        }

        toggle.addEventListener('click', function (e) {
            e.stopPropagation();
            var isOpen = !dropdown.hidden;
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
            var readBtn = e.target.closest('[data-brd-drop-read]');
            if (readBtn) {
                e.preventDefault();
                e.stopPropagation();
                var rid = readBtn.getAttribute('data-brd-drop-read');
                postNotif('mark_notification_read', rid).then(function (data) {
                    if (data && data.success) {
                        var item = dropdown.querySelector('[data-notif-item="' + rid + '"]');
                        if (item) item.classList.remove('unread');
                        readBtn.remove();
                        syncBrandNotificationBadges(data.unread_count);
                    }
                }).catch(function () {});
                return;
            }
            var disBtn = e.target.closest('[data-brd-drop-dismiss]');
            if (disBtn) {
                e.preventDefault();
                e.stopPropagation();
                var did = disBtn.getAttribute('data-brd-drop-dismiss');
                postNotif('dismiss_notification', did).then(function (data) {
                    if (data && data.success) {
                        var item = dropdown.querySelector('[data-notif-item="' + did + '"]');
                        if (item) item.remove();
                        syncBrandNotificationBadges(data.unread_count);
                    }
                }).catch(function () {});
                return;
            }
            var openLink = e.target.closest('[data-notif-open]');
            if (openLink) {
                var oid = openLink.getAttribute('data-notif-open');
                if (oid) postNotif('mark_notification_read', oid).catch(function () {});
            }
        });

        var markAll = document.getElementById('brdDropMarkAllRead');
        if (markAll) {
            markAll.addEventListener('click', function (e) {
                e.preventDefault();
                postNotif('mark_all_notifications_read', 0).then(function (data) {
                    if (data && data.success) {
                        dropdown.querySelectorAll('.brd-notif-drop-item.unread').forEach(function (el) { el.classList.remove('unread'); });
                        dropdown.querySelectorAll('[data-brd-drop-read]').forEach(function (el) { el.remove(); });
                        syncBrandNotificationBadges(data.unread_count);
                    }
                }).catch(function () {});
            });
        }

        // Live notification & collaboration polling (synchronized with MySQL)
        var lastUnreadSeen = Number((document.getElementById('brdDropUnreadCount') || {}).textContent || 0);
        var pollUrl = (resolveBrandApiBase(endpoint.replace(/\/brand\.php.*$/i, '')) || '') + '/notifications_poll.php';
        if (!/^https?:|^\//.test(pollUrl)) pollUrl = 'notifications_poll.php';
        function refreshLiveBrandNotifs() {
            if (document.visibilityState === 'hidden') return;
            fetch(pollUrl, { credentials: 'same-origin' })
                .then(function (r) { return r.ok ? r.json() : null; })
                .then(function (data) {
                    if (!data || !data.success || data.role !== 'brand') return;
                    syncBrandNotificationBadges(data.unread_count);
                    var listEl = document.getElementById('brdNotifDropList');
                    if (listEl && Array.isArray(data.notifications)) {
                        if (!data.notifications.length) {
                            listEl.innerHTML = '<div class="brd-notif-drop-empty">You\'re all caught up!</div>';
                        } else {
                            listEl.innerHTML = data.notifications.map(function (n) {
                                var unreadCls = n.is_read ? '' : ' unread';
                                var readBtnHtml = n.is_read ? '' : '<button type="button" class="brd-notif-mini-btn" data-brd-drop-read="' + Number(n.id) + '" title="Mark Read">&check;</button>';
                                return '<div class="brd-notif-drop-item' + unreadCls + '" data-notif-item="' + Number(n.id) + '">' +
                                    '<a href="' + escapeHtml(n.link || 'brand.php?tab=notifications') + '" class="brd-notif-drop-link" data-notif-open="' + Number(n.id) + '">' +
                                        '<div class="brd-notif-drop-title">' + escapeHtml(n.title || 'Update') + '</div>' +
                                        '<div class="brd-notif-drop-msg">' + escapeHtml(n.message || '') + '</div>' +
                                        '<div class="brd-notif-drop-time">' + escapeHtml(n.created_at_formatted || 'Recent') + '</div>' +
                                    '</a>' +
                                    '<div class="brd-notif-drop-btns">' + readBtnHtml +
                                        '<button type="button" class="brd-notif-mini-btn" data-brd-drop-dismiss="' + Number(n.id) + '" title="Dismiss">&times;</button>' +
                                    '</div>' +
                                '</div>';
                            }).join('');
                        }
                    }
                    if (Number(data.unread_count || 0) > lastUnreadSeen && typeof window.brdToast === 'function' && data.notifications && data.notifications[0]) {
                        window.brdToast(data.notifications[0].title || 'New update received', 'info');
                    }
                    lastUnreadSeen = Number(data.unread_count || 0);
                }).catch(function () {});
        }
        setInterval(refreshLiveBrandNotifs, 12000);
        document.addEventListener('visibilitychange', function () {
            if (document.visibilityState === 'visible') refreshLiveBrandNotifs();
        });
    }

    function initBrandNotifications() {
        var listWrap = document.getElementById('brdNotifListWrap');
        var markAllForm = document.getElementById('brdMarkAllReadForm');
        if (!listWrap && !markAllForm) return;

        function markCardAsReadUi(card) {
            if (!card) return;
            card.dataset.unread = '0';
            card.style.borderLeftColor = 'var(--brd-border)';
            card.style.background = 'var(--brd-tint, #F8FAFC)';
            var newTag = card.querySelector('[data-brd-notif-new]');
            if (newTag && newTag.parentNode) newTag.parentNode.removeChild(newTag);
            var form = card.querySelector('.brd-mark-read-form');
            if (form && form.parentNode) {
                var span = document.createElement('span');
                span.style.fontSize = '0.74rem';
                span.style.color = 'var(--brd-muted)';
                span.style.fontWeight = '600';
                span.textContent = 'Read';
                form.parentNode.replaceChild(span, form);
            }
        }

        if (listWrap) {
            listWrap.addEventListener('submit', function (ev) {
                var dismissForm = ev.target.closest('.brd-dismiss-notif-form');
                if (dismissForm) {
                    ev.preventDefault();
                    var fdD = new FormData(dismissForm);
                    fdD.set('ajax', '1');
                    fetch(dismissForm.getAttribute('action') || 'brand.php?tab=notifications', {
                        method: 'POST',
                        body: fdD,
                        credentials: 'same-origin'
                    }).then(function (res) { return res.json(); })
                      .then(function (data) {
                          if (data && data.success) {
                              var cardD = dismissForm.closest('[data-brd-notif-card]');
                              if (cardD && cardD.parentNode) cardD.parentNode.removeChild(cardD);
                              syncBrandNotificationBadges(data.unread_count);
                              window.brdToast(data.message || 'Notification dismissed.', 'success');
                          }
                      }).catch(function () { dismissForm.submit(); });
                    return;
                }

                var form = ev.target.closest('.brd-mark-read-form');
                if (!form) return;
                ev.preventDefault();
                var fd = new FormData(form);
                fd.set('ajax', '1');
                fetch(form.getAttribute('action') || 'brand.php?tab=notifications', {
                    method: 'POST',
                    body: fd,
                    credentials: 'same-origin'
                }).then(function (res) { return res.json(); })
                  .then(function (data) {
                      if (data && data.success) {
                          markCardAsReadUi(form.closest('[data-brd-notif-card]'));
                          syncBrandNotificationBadges(data.unread_count);
                          window.brdToast(data.message || 'Notification marked as read.', 'success');
                      }
                  }).catch(function () { form.submit(); });
            });
        }

        if (markAllForm) {
            markAllForm.addEventListener('submit', function (ev) {
                ev.preventDefault();
                var fd = new FormData(markAllForm);
                fd.set('ajax', '1');
                fetch(markAllForm.getAttribute('action') || 'brand.php?tab=notifications', {
                    method: 'POST',
                    body: fd,
                    credentials: 'same-origin'
                }).then(function (res) { return res.json(); })
                  .then(function (data) {
                      if (data && data.success) {
                          if (listWrap) {
                              listWrap.querySelectorAll('[data-brd-notif-card]').forEach(markCardAsReadUi);
                          }
                          syncBrandNotificationBadges(data.unread_count);
                          window.brdToast(data.message || 'All notifications marked as read.', 'success');
                      }
                  }).catch(function () { markAllForm.submit(); });
            });
        }
    }

    function initViewToggles() {
        document.querySelectorAll('[data-brd-view-switch]').forEach(function (groupEl) {
            var group = groupEl.getAttribute('data-brd-view-switch');
            if (!group) return;
            var storageKey = 'ct_brd_view_' + group;

            function applyView(viewName) {
                var valid = (viewName === 'table') ? 'table' : 'card';
                groupEl.querySelectorAll('[data-brd-view]').forEach(function (btn) {
                    var isAct = btn.getAttribute('data-brd-view') === valid;
                    btn.classList.toggle('active', isAct);
                    btn.setAttribute('aria-pressed', isAct ? 'true' : 'false');
                });
                document.querySelectorAll('[data-brd-view-pane^="' + group + ':"]').forEach(function (pane) {
                    var target = pane.getAttribute('data-brd-view-pane');
                    pane.hidden = (target !== group + ':' + valid);
                });
                try {
                    window.localStorage.setItem(storageKey, valid);
                } catch (e) {}
            }

            var savedView = 'card';
            try {
                savedView = window.localStorage.getItem(storageKey) || 'card';
            } catch (e) {}
            applyView(savedView);

            groupEl.addEventListener('click', function (ev) {
                var btn = ev.target.closest('[data-brd-view]');
                if (!btn) return;
                applyView(btn.getAttribute('data-brd-view'));
            });
        });
    }

    function initCreatorDiscoverActions() {
        document.addEventListener('click', function (ev) {
            var profBtn = ev.target.closest('[data-brd-view-profile]');
            if (profBtn) {
                ev.preventDefault();
                var baseUrl = profBtn.getAttribute('data-brd-base-url') || '';
                var cid = profBtn.getAttribute('data-brd-view-profile');
                if (cid && window.brdViewCreatorProfile) {
                    window.brdViewCreatorProfile(baseUrl, cid);
                }
                return;
            }

            var invBtn = ev.target.closest('[data-brd-invite-creator]');
            if (invBtn) {
                ev.preventDefault();
                var closeModalId = invBtn.getAttribute('data-brd-close-before-invite');
                if (closeModalId) closeModal(closeModalId);
                var cid2 = invBtn.getAttribute('data-brd-invite-creator');
                var cname = invBtn.getAttribute('data-brd-invite-name') || 'Creator';
                var chandle = invBtn.getAttribute('data-brd-invite-handle') || '';
                var offersRaw = invBtn.getAttribute('data-brd-invite-offers') || '[]';
                var offersArr = [];
                try { offersArr = JSON.parse(offersRaw); } catch (e) {}
                if (cid2 && window.brdOpenInviteModal) {
                    window.brdOpenInviteModal(cid2, cname, chandle, offersArr);
                }
                return;
            }

            var appBtn = ev.target.closest('[data-brd-view-app]');
            if (appBtn) {
                ev.preventDefault();
                var appBase = appBtn.getAttribute('data-brd-base-url') || '';
                var oid = appBtn.getAttribute('data-brd-view-app');
                if (oid && window.brdViewApplication) {
                    window.brdViewApplication(appBase, oid);
                }
            }
        });

        var invForm = document.getElementById('brdInviteForm');
        if (invForm) {
            invForm.addEventListener('submit', function (ev) {
                ev.preventDefault();
                var errBox = document.getElementById('brdInviteFormErr');
                var submitBtn = document.getElementById('brdInviteSubmitBtn');
                var origTxt = submitBtn ? submitBtn.textContent : 'Send Invitation →';
                if (errBox) { errBox.hidden = true; errBox.textContent = ''; }
                if (submitBtn) { submitBtn.disabled = true; submitBtn.textContent = 'Sending...'; }

                var fd = new FormData(invForm);
                fd.set('ajax', '1');
                fetch(invForm.getAttribute('action') || 'brand.php?tab=creators', {
                    method: 'POST',
                    body: fd,
                    credentials: 'same-origin'
                })
                    .then(function (r) { return r.json(); })
                    .then(function (data) {
                        if (submitBtn) { submitBtn.disabled = false; submitBtn.textContent = origTxt; }
                        if (!data || !data.success) {
                            if (errBox) {
                                errBox.hidden = false;
                                errBox.textContent = (data && data.error) ? data.error : 'Unable to send invitation.';
                            }
                            if (window.brdToast) window.brdToast((data && data.error) || 'Unable to send invitation.', 'error');
                            return;
                        }
                        var cid = String(data.creator_id || '');
                        var sentCampId = Number(data.campaign_id || 0);
                        document.querySelectorAll('[data-brd-creator-inv-badge="' + cid + '"]').forEach(function (b) {
                            b.hidden = false;
                            b.className = 'brd-badge pending';
                            b.textContent = 'Invite: Pending';
                        });
                        if (sentCampId > 0) {
                            document.querySelectorAll('[data-brd-invite-creator="' + cid + '"]').forEach(function (btn) {
                                var list = [];
                                try { list = JSON.parse(btn.getAttribute('data-brd-invite-offers') || '[]'); } catch (e) {}
                                if (!Array.isArray(list)) list = [];
                                list = list.filter(function (x) { return Number(x.campaign_id) !== sentCampId; });
                                list.unshift({
                                    campaign_id: sentCampId,
                                    campaign_title: data.campaign_title || ('Campaign #' + sentCampId),
                                    offer_type: 'INVITATION',
                                    status: 'PENDING'
                                });
                                try { btn.setAttribute('data-brd-invite-offers', JSON.stringify(list)); } catch (e) {}
                            });
                        }
                        closeModal('brdInviteModal');
                        if (window.brdToast) window.brdToast(data.message || 'Invitation sent to creator!', 'success');
                    })
                    .catch(function () {
                        if (submitBtn) { submitBtn.disabled = false; submitBtn.textContent = origTxt; }
                        invForm.submit();
                    });
            });
        }

        // Deep link auto-open when navigated from /creators.php (?view_profile=ID or ?invite_creator=ID)
        try {
            var params = new URLSearchParams(window.location.search);
            var vp = params.get('view_profile');
            var ic = params.get('invite_creator');
            if (vp) {
                var vpBtn = document.querySelector('[data-brd-view-profile="' + vp + '"]');
                if (vpBtn) vpBtn.click();
            } else if (ic) {
                var icBtn = document.querySelector('[data-brd-invite-creator="' + ic + '"]');
                if (icBtn) icBtn.click();
            }
        } catch (e) {}
    }

    function initPaymentGatewayModal() {
        var modal = document.getElementById('brdPaymentModal');
        if (!modal) return;
        var currentOrder = null;
        var activePayChannel = 'UPI';

        function syncPayMethodTabs(channel) {
            activePayChannel = channel || 'UPI';
            modal.querySelectorAll('[data-brd-pay-channel]').forEach(function (tabBtn) {
                var isMatch = tabBtn.getAttribute('data-brd-pay-channel') === activePayChannel;
                tabBtn.classList.toggle('active', isMatch);
                tabBtn.setAttribute('aria-selected', isMatch ? 'true' : 'false');
            });
            modal.querySelectorAll('[data-brd-pay-panel]').forEach(function (panelEl) {
                panelEl.hidden = panelEl.getAttribute('data-brd-pay-panel') !== activePayChannel;
            });
            var mLbl = document.getElementById('brdPayMethodLabel');
            if (mLbl && currentOrder) {
                if (activePayChannel === 'UPI') {
                    var upiVal = (document.getElementById('brdPayUpiInput') || {}).value || 'demo@upi';
                    mLbl.textContent = 'UPI (Simulated - ' + upiVal.trim() + ')';
                } else if (activePayChannel === 'CARD') {
                    mLbl.textContent = 'Debit / Credit Card (Simulated)';
                } else {
                    var bankSel = document.getElementById('brdPayBankSelect');
                    mLbl.textContent = 'Net Banking (Simulated - ' + (bankSel ? bankSel.value : 'HDFC Bank') + ')';
                }
            }
        }

        modal.querySelectorAll('[data-brd-pay-channel]').forEach(function (tabBtn) {
            tabBtn.addEventListener('click', function () {
                syncPayMethodTabs(tabBtn.getAttribute('data-brd-pay-channel') || 'UPI');
            });
        });
        var upiInpEl = document.getElementById('brdPayUpiInput');
        if (upiInpEl) {
            upiInpEl.addEventListener('input', function () {
                if (activePayChannel === 'UPI') syncPayMethodTabs('UPI');
            });
        }
        var bankSelEl = document.getElementById('brdPayBankSelect');
        if (bankSelEl) {
            bankSelEl.addEventListener('change', function () {
                if (activePayChannel === 'NETBANKING') syncPayMethodTabs('NETBANKING');
            });
        }

        function collectValidatedCheckoutFields() {
            if (activePayChannel === 'UPI') {
                var upiVal = ((document.getElementById('brdPayUpiInput') || {}).value || '').trim();
                if (!/^[a-zA-Z0-9.\-_]{2,40}@[a-zA-Z0-9]{2,20}$/.test(upiVal)) {
                    return { error: 'Please enter a valid UPI ID (example: brand@upi).' };
                }
                return { selected_payment_channel: 'UPI', upi_id: upiVal };
            }
            if (activePayChannel === 'CARD') {
                var holder = ((document.getElementById('brdPayCardHolder') || {}).value || '').trim();
                var digits = (((document.getElementById('brdPayCardNumber') || {}).value || '').replace(/\D/g, ''));
                var exp = ((document.getElementById('brdPayCardExpiry') || {}).value || '').trim();
                var cvv = (((document.getElementById('brdPayCardCvv') || {}).value || '').replace(/\D/g, ''));
                if (holder.length < 2) return { error: 'Please enter the cardholder name.' };
                if (digits.length < 12 || digits.length > 19) return { error: 'Please enter a valid 12-19 digit test card number.' };
                if (!/^(0[1-9]|1[0-2])\/\d{2}$/.test(exp)) return { error: 'Please enter card expiry in MM/YY format.' };
                if (cvv.length < 3 || cvv.length > 4) return { error: 'Please enter a valid 3 or 4 digit CVV.' };
                // Security: send only masked last 4 digits; NEVER send full card number or CVV to backend.
                return { selected_payment_channel: 'CARD', card_last4: digits.slice(-4) };
            }
            var bankName = ((document.getElementById('brdPayBankSelect') || {}).value || 'HDFC Bank').trim();
            return { selected_payment_channel: 'NETBANKING', bank_name: bankName };
        }

        function getCsrfToken() {
            var inp = document.querySelector('#brdEscrowReleaseForm [name="csrf_token"]') || document.querySelector('input[name="csrf_token"]');
            return inp ? inp.value : '';
        }

        function setPayBadge(text, cls) {
            var b = document.getElementById('brdPayStatusBadge');
            if (!b) return;
            b.textContent = text;
            b.className = 'brd-badge ' + cls;
        }

        function resetPayModal() {
            document.getElementById('brdPayLoading').style.display = '';
            document.getElementById('brdPayContent').style.display = 'none';
            var err = document.getElementById('brdPayErrorBox');
            var ok = document.getElementById('brdPaySuccessBox');
            var okTxt = document.getElementById('brdPaySuccessText');
            var invLink = document.getElementById('brdPayInvoiceLink');
            var dlLink = document.getElementById('brdPayDownloadLink');
            if (err) { err.style.display = 'none'; err.textContent = ''; }
            if (ok) { ok.style.display = 'none'; }
            if (okTxt) { okTxt.textContent = ''; }
            if (invLink) { invLink.style.display = 'none'; invLink.setAttribute('href', '#'); }
            if (dlLink) { dlLink.style.display = 'none'; dlLink.setAttribute('href', '#'); }
            var confirmBtn = document.getElementById('brdPayConfirmBtn');
            var failBtn = document.getElementById('brdPaySimFailBtn');
            if (confirmBtn) { confirmBtn.disabled = false; confirmBtn.textContent = 'Fund Escrow'; }
            if (failBtn) { failBtn.disabled = false; }
        }

        function submitVerification(extraFields) {
            if (!currentOrder) return;
            var err = document.getElementById('brdPayErrorBox');
            var ok = document.getElementById('brdPaySuccessBox');
            var okTxt = document.getElementById('brdPaySuccessText');
            var invLink = document.getElementById('brdPayInvoiceLink');
            var dlLink = document.getElementById('brdPayDownloadLink');
            var confirmBtn = document.getElementById('brdPayConfirmBtn');
            var failBtn = document.getElementById('brdPaySimFailBtn');
            if (err) { err.style.display = 'none'; err.textContent = ''; }
            if (ok) { ok.style.display = 'none'; }
            if (okTxt) { okTxt.textContent = ''; }
            if (invLink) { invLink.style.display = 'none'; }
            if (dlLink) { dlLink.style.display = 'none'; }
            if (confirmBtn) confirmBtn.disabled = true;
            if (failBtn) failBtn.disabled = true;

            var fd = new FormData();
            fd.append('csrf_token', getCsrfToken());
            fd.append('brand_action', 'verify_escrow_payment');
            fd.append('campaign_id', String(currentOrder.campaign_id));
            fd.append('order_token', String(currentOrder.order_token || ''));
            if (currentOrder.total_payable_amount !== undefined) {
                fd.append('client_total_payable', String(Number(currentOrder.total_payable_amount).toFixed(2)));
            }
            Object.keys(extraFields || {}).forEach(function (k) {
                fd.append(k, extraFields[k]);
            });

            postEscrowAjax(fd).then(function (res) {
                if (confirmBtn) confirmBtn.disabled = false;
                if (failBtn) failBtn.disabled = false;
                if (res && res.transactions_html) {
                    var txBody = document.getElementById('brdEscTxBody');
                    if (txBody) txBody.innerHTML = res.transactions_html;
                }
                if (typeof res.unread_count !== 'undefined') {
                    syncBrandNotificationBadges(res.unread_count);
                }
                if (res && res.success) {
                    setPayBadge('FUNDED / HELD', 'held');
                    if (okTxt) {
                        okTxt.textContent = res.message || 'Amount Secured! Simulated escrow deposit completed.';
                    }
                    if (invLink && res.invoice_number) {
                        invLink.setAttribute('href', 'invoice.php?campaign_id=' + encodeURIComponent(String(currentOrder.campaign_id)));
                        invLink.style.display = '';
                    }
                    if (dlLink && res.invoice_number) {
                        dlLink.setAttribute('href', 'invoice.php?campaign_id=' + encodeURIComponent(String(currentOrder.campaign_id)) + '&download=1');
                        dlLink.style.display = '';
                    }
                    if (ok) {
                        ok.style.display = 'flex';
                    }
                    if (document.getElementById('brdEscrowCardsGrid')) {
                        applyEscrowAjaxSuccess(res);
                        setTimeout(function () { closeModal('brdPaymentModal'); }, 1800);
                    } else {
                        document.querySelectorAll('[data-brd-pay-open="' + currentOrder.campaign_id + '"]').forEach(function (btnEl) {
                            var badge = document.createElement('span');
                            badge.className = 'brd-badge approved';
                            badge.textContent = '✓ Amount Secured';
                            if (btnEl.parentNode) btnEl.parentNode.replaceChild(badge, btnEl);
                        });
                        setTimeout(function () {
                            closeModal('brdPaymentModal');
                            window.location.reload();
                        }, 1800);
                    }
                    window.brdToast(res.message || 'Payment Successful! Escrow funded.', 'success');
                } else {
                    setPayBadge(res && res.payment_failed ? 'FAILED' : 'PENDING', res && res.payment_failed ? 'rejected' : 'pending');
                    var msg = (res && res.error) || 'Payment verification failed.';
                    if (err) { err.textContent = msg; err.style.display = 'flex'; }
                    window.brdToast(msg, 'error');
                }
            }).catch(function () {
                if (confirmBtn) confirmBtn.disabled = false;
                if (failBtn) failBtn.disabled = false;
                window.brdToast('Network error verifying payment.', 'error');
            });
        }

        function launchRazorpay(order) {
            function openCheckout() {
                if (!window.Razorpay) {
                    submitVerification({});
                    return;
                }
                var rzp = new window.Razorpay({
                    key: order.razorpay_key_id,
                    amount: order.amount_paise,
                    currency: 'INR',
                    name: 'CreatorTrust Escrow',
                    description: order.campaign_title || 'Collaboration Escrow',
                    order_id: order.gateway_order_id,
                    handler: function (rpResp) {
                        submitVerification({
                            razorpay_payment_id: rpResp.razorpay_payment_id || '',
                            razorpay_order_id: rpResp.razorpay_order_id || '',
                            razorpay_signature: rpResp.razorpay_signature || ''
                        });
                    },
                    modal: {
                        ondismiss: function () {
                            submitVerification({
                                simulate_fail: '1',
                                failure_reason: 'Razorpay checkout cancelled before completion.'
                            });
                        }
                    }
                });
                rzp.open();
            }
            if (window.Razorpay) {
                openCheckout();
                return;
            }
            var s = document.createElement('script');
            s.src = 'https://checkout.razorpay.com/v1/checkout.js';
            s.onload = openCheckout;
            s.onerror = function () {
                submitVerification({ simulate_fail: '1', failure_reason: 'Unable to load Razorpay Checkout script.' });
            };
            document.head.appendChild(s);
        }

        document.addEventListener('click', function (ev) {
            var trigger = ev.target.closest('[data-brd-pay-open]');
            if (!trigger) return;
            ev.preventDefault();
            var campId = Number(trigger.getAttribute('data-brd-pay-open') || 0);
            if (!campId) return;

            resetPayModal();
            openModal('brdPaymentModal');

            var fd = new FormData();
            fd.append('csrf_token', getCsrfToken());
            fd.append('brand_action', 'initiate_escrow_payment');
            fd.append('campaign_id', String(campId));

            postEscrowAjax(fd).then(function (res) {
                document.getElementById('brdPayLoading').style.display = 'none';
                if (!res || !res.success || !res.order) {
                    closeModal('brdPaymentModal');
                    window.brdToast((res && res.error) || 'Unable to initialize payment.', 'error');
                    return;
                }
                var o = res.order;
                currentOrder = o;
                document.getElementById('brdPayCollabId').textContent = o.collaboration_id || ('#CT-CMP-' + campId);
                document.getElementById('brdPayCampName').textContent = o.campaign_title || 'Campaign';
                document.getElementById('brdPayCreatorName').textContent = o.creator_name || 'Assigned Creator';
                document.getElementById('brdPayMethodLabel').textContent = o.payment_method_label || 'Demo Payment Mode (Simulated Escrow)';
                document.getElementById('brdPayTxRef').textContent = o.tx_reference || '—';
                var walletEl = document.getElementById('brdPayWalletBal');
                if (walletEl) {
                    walletEl.textContent = o.brand_wallet_formatted || '—';
                    walletEl.style.color = o.insufficient_balance ? '#DC2626' : '#15803D';
                }
                syncPayMethodTabs(activePayChannel || 'UPI');
                var cAmtEl = document.getElementById('brdPayCollabAmount');
                if (cAmtEl) cAmtEl.textContent = o.collaboration_formatted || o.amount_formatted || '—';
                var cBrkEl = document.getElementById('brdPayCollabBreakdown');
                if (cBrkEl) cBrkEl.textContent = o.collaboration_formatted || '—';
                var feePctVal = Number(o.platform_fee_pct !== undefined ? o.platform_fee_pct : 5);
                var gstPctVal = Number(o.gst_rate_pct !== undefined ? o.gst_rate_pct : 18);
                var feePctEl = document.getElementById('brdPayFeePct');
                if (feePctEl) feePctEl.textContent = feePctVal.toFixed(2);
                var feeAmtEl = document.getElementById('brdPayFeeAmount');
                if (feeAmtEl) feeAmtEl.textContent = o.platform_fee_formatted || '₹0.00';
                var gstPctEl = document.getElementById('brdPayGstPct');
                if (gstPctEl) gstPctEl.textContent = gstPctVal.toFixed(2);
                var gstAmtEl = document.getElementById('brdPayGstAmount');
                if (gstAmtEl) gstAmtEl.textContent = o.gst_formatted || '₹0.00';
                var sEsc = document.getElementById('brdPaySplitEscrow');
                if (sEsc) sEsc.textContent = o.collaboration_formatted || '—';
                var sChg = document.getElementById('brdPaySplitCharges');
                if (sChg) sChg.textContent = (o.platform_fee_formatted || '₹0.00') + ' + ' + (o.gst_formatted || '₹0.00') + ' GST';
                var sTot = document.getElementById('brdPaySplitTotal');
                if (sTot) sTot.textContent = o.total_payable_formatted || o.amount_formatted || '—';

                var gPill = document.getElementById('brdPayGstStatusPill');
                if (gPill) gPill.textContent = (o.gst_status_label || 'GST details not configured') + ' ▾';
                var lName = document.getElementById('brdPayLegalName');
                if (lName) lName.textContent = o.platform_legal_name ? o.platform_legal_name : 'GST details not configured';
                var gNum = document.getElementById('brdPayGstin');
                if (gNum) gNum.textContent = o.gstin_number ? o.gstin_number : 'GST details not configured';
                var bAddr = document.getElementById('brdPayBillingAddr');
                if (bAddr) bAddr.textContent = o.platform_billing_address ? o.platform_billing_address : 'GST details not configured';
                var tFeeR = document.getElementById('brdPayTaxFeeRate');
                if (tFeeR) tFeeR.textContent = feePctVal.toFixed(2) + '%';
                var tGstR = document.getElementById('brdPayTaxGstRate');
                if (tGstR) tGstR.textContent = gstPctVal.toFixed(2) + '%';
                var tFeeA = document.getElementById('brdPayTaxableFee');
                if (tFeeA) tFeeA.textContent = o.platform_fee_formatted || '₹0.00';
                var tGstA = document.getElementById('brdPayTaxGstAmt');
                if (tGstA) tGstA.textContent = o.gst_formatted || '₹0.00';
                var discEl = document.getElementById('brdPayTaxDisclaimer');
                if (discEl) {
                    discEl.textContent = o.gst_disclaimer || 'GST details not configured — Simulated prototype receipt only.';
                    discEl.style.display = '';
                }
                var payAmtStr = o.total_payable_formatted || o.amount_formatted || '—';
                document.getElementById('brdPayAmount').textContent = payAmtStr;
                setPayBadge(o.payment_status || 'INITIATED', 'pending');

                var noticeEl = document.getElementById('brdPayNoticeText');
                var confirmBtn = document.getElementById('brdPayConfirmBtn');
                if (o.razorpay_enabled) {
                    if (noticeEl) noticeEl.innerHTML = '<strong>Razorpay Test Mode (Simulated) &mdash;</strong> Complete Razorpay test checkout. Server-side HMAC signature verification is enforced before securing escrow.';
                    if (confirmBtn) confirmBtn.textContent = 'Confirm Deposit – ' + payAmtStr + ' (Razorpay Test)';
                } else {
                    if (noticeEl) noticeEl.innerHTML = '<strong>Simulated Escrow Checkout &mdash;</strong> Reserves creator escrow (' + (o.collaboration_formatted || '') + ') and separates service fee (' + (o.platform_fee_formatted || '') + ') + GST (' + (o.gst_formatted || '') + ') from Brand simulated balance.';
                    if (confirmBtn) confirmBtn.textContent = 'Confirm Deposit – ' + payAmtStr + ' (Simulated)';
                }

                if (res.transactions_html) {
                    var txBody = document.getElementById('brdEscTxBody');
                    if (txBody) txBody.innerHTML = res.transactions_html;
                }
                document.getElementById('brdPayContent').style.display = '';
            }).catch(function () {
                closeModal('brdPaymentModal');
                window.brdToast('Network error initializing payment.', 'error');
            });
        });

        var confirmBtn = document.getElementById('brdPayConfirmBtn');
        if (confirmBtn) {
            confirmBtn.addEventListener('click', function () {
                if (!currentOrder) return;
                if (currentOrder.razorpay_enabled && currentOrder.razorpay_key_id && currentOrder.gateway_order_id) {
                    launchRazorpay(currentOrder);
                } else {
                    var methodFields = collectValidatedCheckoutFields();
                    if (methodFields.error) {
                        var errEl = document.getElementById('brdPayErrorBox');
                        if (errEl) { errEl.textContent = methodFields.error; errEl.style.display = 'flex'; }
                        window.brdToast(methodFields.error, 'error');
                        return;
                    }
                    submitVerification(methodFields);
                }
            });
        }

        var failBtn = document.getElementById('brdPaySimFailBtn');
        if (failBtn) {
            failBtn.addEventListener('click', function () {
                if (!currentOrder) return;
                submitVerification({
                    simulate_fail: '1',
                    failure_reason: 'Simulated payment gateway failure for verification testing.'
                });
            });
        }
    }

    function initVerificationHistory() {
        var section = document.getElementById('brd-section-history');
        if (!section) return;

        var searchEl = document.getElementById('brdVhSearchInput');
        var statusEl = document.getElementById('brdVhStatusFilter');
        var cpEl = document.getElementById('brdVhCheckpointFilter');
        var dateEl = document.getElementById('brdVhDateFilter');
        var resetEl = document.getElementById('brdVhResetFilters');
        var countEl = document.getElementById('brdVhResultCount');
        var emptyEl = document.getElementById('brdVhFilteredEmpty');

        var cards = Array.prototype.slice.call(section.querySelectorAll('[data-brd-vh-card]'));
        var rows = Array.prototype.slice.call(section.querySelectorAll('[data-brd-vh-row]'));
        var totalRecords = cards.length;

        function applyFilters() {
            var q = searchEl ? searchEl.value.trim().toLowerCase() : '';
            var st = statusEl ? statusEl.value : 'all';
            var cp = cpEl ? cpEl.value : 'all';
            var dt = dateEl ? dateEl.value.trim() : '';

            var visibleCount = 0;
            function matches(el) {
                var text = (el.getAttribute('data-search') || '').toLowerCase();
                var elSt = el.getAttribute('data-status') || '';
                var elCp = el.getAttribute('data-checkpoint') || '';
                var elDt = el.getAttribute('data-date') || '';
                if (q && text.indexOf(q) === -1) return false;
                if (st !== 'all' && elSt !== st) return false;
                if (cp !== 'all' && elCp !== cp) return false;
                if (dt && elDt !== dt) return false;
                return true;
            }

            cards.forEach(function (card) {
                var show = matches(card);
                card.style.display = show ? '' : 'none';
                if (show) visibleCount++;
            });

            rows.forEach(function (row) {
                var show = matches(row);
                row.style.display = show ? '' : 'none';
                var btn = row.querySelector('[data-brd-vh-toggle]');
                var detId = btn ? btn.getAttribute('data-brd-vh-toggle') : null;
                var detRow = detId ? document.getElementById(detId) : null;
                if (!show && detRow) {
                    detRow.hidden = true;
                    if (btn) {
                        btn.setAttribute('aria-expanded', 'false');
                        btn.textContent = 'View Details';
                    }
                }
            });

            if (countEl) {
                countEl.textContent = 'Showing ' + visibleCount + ' of ' + totalRecords + ' records';
            }
            if (emptyEl) {
                emptyEl.hidden = visibleCount > 0 || totalRecords === 0;
            }
        }

        [searchEl, statusEl, cpEl, dateEl].forEach(function (el) {
            if (!el) return;
            el.addEventListener(el.tagName === 'INPUT' && el.type === 'search' ? 'input' : 'change', applyFilters);
        });

        if (resetEl) {
            resetEl.addEventListener('click', function () {
                if (searchEl) searchEl.value = '';
                if (statusEl) statusEl.value = 'all';
                if (cpEl) cpEl.value = 'all';
                if (dateEl) dateEl.value = '';
                applyFilters();
            });
        }

        section.addEventListener('click', function (ev) {
            var btn = ev.target.closest('[data-brd-vh-toggle]');
            if (!btn) return;
            var targetId = btn.getAttribute('data-brd-vh-toggle');
            var panel = targetId ? document.getElementById(targetId) : null;
            if (!panel) return;
            var willOpen = panel.hidden;
            panel.hidden = !willOpen;
            btn.setAttribute('aria-expanded', willOpen ? 'true' : 'false');
            btn.textContent = willOpen ? 'Hide Details' : 'View Details';
        });
    }

    function initDisputeDropzone() {
        var zone = document.getElementById('brdDisputeDropzone');
        var input = document.getElementById('brdDisputeEvidenceInput');
        if (!zone || !input) return;

        var emptyState = document.getElementById('brdDisputeDropEmpty');
        var previewState = document.getElementById('brdDisputeDropPreview');
        var thumbEl = document.getElementById('brdDisputeThumb');
        var nameEl = document.getElementById('brdDisputeFileName');
        var sizeEl = document.getElementById('brdDisputeFileSize');
        var errEl = document.getElementById('brdDisputeDropError');
        var browseBtn = document.getElementById('brdDisputeBrowseBtn');
        var replaceBtn = document.getElementById('brdDisputeReplaceBtn');
        var removeBtn = document.getElementById('brdDisputeRemoveBtn');

        var maxBytes = 5 * 1024 * 1024;
        var allowedTypes = ['image/png', 'image/jpeg', 'image/webp'];
        var objectUrl = null;

        function fmtBytes(b) {
            if (b >= 1024 * 1024) return (b / (1024 * 1024)).toFixed(2) + ' MB';
            return Math.max(1, Math.round(b / 1024)) + ' KB';
        }

        function showErr(msg) {
            if (!errEl) return;
            errEl.textContent = msg;
            errEl.hidden = !msg;
        }

        function clearSelection(keepError) {
            if (objectUrl) {
                try { URL.revokeObjectURL(objectUrl); } catch (e) {}
                objectUrl = null;
            }
            input.value = '';
            if (thumbEl) {
                thumbEl.removeAttribute('src');
                thumbEl.hidden = true;
            }
            if (previewState) previewState.hidden = true;
            if (emptyState) emptyState.hidden = false;
            if (!keepError) showErr('');
        }

        function handleFile(file) {
            if (!file) {
                clearSelection(false);
                return;
            }
            var extOk = /\.(png|jpe?g|webp)$/i.test(file.name || '');
            if (allowedTypes.indexOf(file.type) === -1 && !extOk) {
                clearSelection(true);
                showErr('Invalid file format. Please upload a PNG, JPG, or WEBP screenshot.');
                return;
            }
            if (file.size > maxBytes) {
                clearSelection(true);
                showErr('File exceeds 5 MB limit (' + fmtBytes(file.size) + '). Please choose a smaller screenshot.');
                return;
            }
            showErr('');
            if (objectUrl) {
                try { URL.revokeObjectURL(objectUrl); } catch (e) {}
            }
            objectUrl = URL.createObjectURL(file);
            if (thumbEl) {
                thumbEl.hidden = false;
                thumbEl.src = objectUrl;
            }
            if (nameEl) nameEl.textContent = file.name;
            if (sizeEl) sizeEl.textContent = fmtBytes(file.size);
            if (emptyState) emptyState.hidden = true;
            if (previewState) previewState.hidden = false;
        }

        if (browseBtn) {
            browseBtn.addEventListener('click', function (e) {
                e.stopPropagation();
                input.click();
            });
        }
        if (replaceBtn) {
            replaceBtn.addEventListener('click', function (e) {
                e.stopPropagation();
                input.click();
            });
        }
        if (removeBtn) {
            removeBtn.addEventListener('click', function (e) {
                e.stopPropagation();
                clearSelection(false);
            });
        }
        zone.addEventListener('click', function (e) {
            if (e.target.closest('button')) return;
            input.click();
        });
        input.addEventListener('change', function () {
            handleFile(input.files && input.files[0] ? input.files[0] : null);
        });
        ['dragenter', 'dragover'].forEach(function (evName) {
            zone.addEventListener(evName, function (e) {
                e.preventDefault();
                zone.classList.add('is-dragover');
            });
        });
        ['dragleave', 'drop'].forEach(function (evName) {
            zone.addEventListener(evName, function (e) {
                e.preventDefault();
                zone.classList.remove('is-dragover');
            });
        });
        zone.addEventListener('drop', function (e) {
            var files = e.dataTransfer && e.dataTransfer.files;
            if (!files || !files.length) return;
            var file = files[0];
            try {
                var dt = new DataTransfer();
                dt.items.add(file);
                input.files = dt.files;
            } catch (err) {}
            handleFile(file);
        });
    }

    function initLockEscrowForm() {
        var form = document.getElementById('brdLockEscrowForm');
        if (!form) return;
        form.addEventListener('submit', function (e) {
            e.preventDefault();
            var btn = document.getElementById('brdLockEscConfirmBtn');
            var errEl = document.getElementById('brdLockEscError');
            var origTxt = btn ? btn.textContent : 'Confirm & Lock Escrow';
            if (errEl) { errEl.style.display = 'none'; errEl.textContent = ''; }
            if (btn) { btn.disabled = true; btn.textContent = 'Locking Funds...'; }
            var fd = new FormData(form);
            fd.append('ajax', '1');
            fetch(form.getAttribute('action') || 'brand.php?tab=campaigns', {
                method: 'POST',
                credentials: 'same-origin',
                body: fd
            })
                .then(function (r) { return r.json(); })
                .then(function (res) {
                    if (res && res.success) {
                        closeModal('brdLockEscrowModal');
                        if (window.brdToast) window.brdToast(res.message || 'Escrow funds reserved cleanly.', 'success');
                        setTimeout(function () { window.location.reload(); }, 450);
                    } else {
                        if (errEl) {
                            errEl.textContent = (res && res.error) || 'Unable to reserve escrow funds.';
                            errEl.style.display = 'block';
                        }
                        if (btn) { btn.disabled = false; btn.textContent = origTxt; }
                    }
                })
                .catch(function () {
                    if (errEl) {
                        errEl.textContent = 'Network error reserving escrow funds.';
                        errEl.style.display = 'block';
                    }
                    if (btn) { btn.disabled = false; btn.textContent = origTxt; }
                });
        });

        try {
            var sp = new URLSearchParams(window.location.search);
            var mid = parseInt(sp.get('manage_id') || '0', 10);
            if (mid > 0 && typeof window.brdOpenManageCampaign === 'function') {
                var basePath = window.location.pathname.replace(/\/brand\.php.*$/, '');
                window.brdOpenManageCampaign(basePath, mid);
            }
        } catch (err) {}
    }

    document.addEventListener('DOMContentLoaded', function () {
        initBrandDropdown();
        initHeaderNotifDropdown();
        initHorizontalNav();
        initModals();
        initViewToggles();
        initCreatorDiscoverActions();
        initTopSearch();
        initMobileSidebar();
        initConfirmDelegation();
        initEscrowDashboard();
        initPaymentGatewayModal();
        initBrandNotifications();
        initVerificationHistory();
        initDisputeDropzone();
        initLockEscrowForm();
    });
})();
