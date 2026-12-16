/**
 * CreatorTrust — Core Frontend Interactions & Chart.js Visualizations
 * Palette: Burgundy (#590907), Sage (#A5A79B), Cream (#E8D2B5), Main Text (#292521)
 */

/**
 * Indian Rupee (INR) Formatter for JavaScript
 */
function formatINR(amount, showDecimals = true, withSymbol = true) {
    const val = Number(amount) || 0;
    const isNegative = val < 0;
    const absVal = Math.abs(val);
    const fixed = absVal.toFixed(showDecimals ? 2 : 0);
    const parts = fixed.split('.');
    let intPart = parts[0];
    const decPart = showDecimals && parts[1] ? '.' + parts[1] : '';

    if (intPart.length > 3) {
        const lastThree = intPart.substring(intPart.length - 3);
        const rest = intPart.substring(0, intPart.length - 3);
        const reversed = rest.split('').reverse().join('');
        const chunks = reversed.match(/.{1,2}/g) || [];
        const groupedRest = chunks.join(',').split('').reverse().join('');
        intPart = groupedRest + ',' + lastThree;
    }
    return (isNegative ? '-' : '') + (withSymbol ? '₹' : '') + intPart + decPart;
}

function formatINRCompact(amount) {
    const val = Number(amount) || 0;
    if (val >= 10000000) return '₹' + (val / 10000000).toFixed(1) + ' Cr';
    if (val >= 100000) return '₹' + (val / 100000).toFixed(1) + ' L';
    if (val >= 1000) return '₹' + (val / 1000).toFixed(0) + ' K';
    return '₹' + val;
}

document.addEventListener('DOMContentLoaded', () => {
    initSidebarToggle();
    initCampaignSearch();
    initCharts();
    initLandingMobileNav();
    initSimulationWidget();
    initScrollReveal();
});

/**
 * Mobile and Desktop Sidebar Toggle
 */
function initSidebarToggle() {
    const mobileMenuToggle = document.getElementById('mobileMenuToggle');
    const sidebar = document.getElementById('appSidebar');
    const sidebarCloseBtn = document.getElementById('sidebarCloseBtn');

    if (mobileMenuToggle && sidebar) {
        mobileMenuToggle.addEventListener('click', (e) => {
            e.stopPropagation();
            sidebar.classList.toggle('mobile-open');
        });
    }

    if (sidebarCloseBtn && sidebar) {
        sidebarCloseBtn.addEventListener('click', () => {
            sidebar.classList.remove('mobile-open');
        });
    }

    // Close when clicking outside on mobile
    document.addEventListener('click', (e) => {
        if (sidebar && sidebar.classList.contains('mobile-open') && !sidebar.contains(e.target) && e.target !== mobileMenuToggle) {
            sidebar.classList.remove('mobile-open');
        }
    });
}

/**
 * Live Client-Side Filter for Campaign Cards and Table Rows
 */
function initCampaignSearch() {
    const searchInput = document.getElementById('dashboardSearchInput');
    const campaignCards = document.querySelectorAll('.campaign-card');
    const tableRows = document.querySelectorAll('.data-table tbody tr');

    if (searchInput) {
        searchInput.addEventListener('input', (e) => {
            const query = e.target.value.toLowerCase().trim();

            // Filter campaign cards if present
            if (campaignCards.length > 0) {
                campaignCards.forEach(card => {
                    const text = card.textContent.toLowerCase();
                    if (text.includes(query)) {
                        card.style.display = 'flex';
                    } else {
                        card.style.display = 'none';
                    }
                });
            }

            // Filter table rows if present
            if (tableRows.length > 0) {
                tableRows.forEach(row => {
                    const text = row.textContent.toLowerCase();
                    if (text.includes(query)) {
                        row.style.display = '';
                    } else {
                        row.style.display = 'none';
                    }
                });
            }
        });
    }
}

/**
 * Chart.js Visualizations (Sponsorship Activity & Status Distribution)
 * Using the Curated Editorial & Warm Fintech Palette
 */
function initCharts() {
    if (typeof Chart === 'undefined') return;

    // Chart.js Global Editorial Styling
    Chart.defaults.color = '#77736C';
    Chart.defaults.font.family = "'Plus Jakarta Sans', sans-serif";
    Chart.defaults.font.size = 11;
    if (Chart.defaults.scale && Chart.defaults.scale.grid) {
        Chart.defaults.scale.grid.color = '#EFE9DB';
    }

    // 1. Sponsorship Activity Line Chart (Deep Burgundy & Cream)
    const activityCanvas = document.getElementById('sponsorshipActivityChart');
    if (activityCanvas) {
        const ctx = activityCanvas.getContext('2d');
        const gradient = ctx.createLinearGradient(0, 0, 0, 240);
        gradient.addColorStop(0, 'rgba(89, 9, 7, 0.18)');
        gradient.addColorStop(1, 'rgba(89, 9, 7, 0.00)');

        new Chart(activityCanvas, {
            type: 'line',
            data: {
                labels: ['Jun', 'Jul', 'Aug', 'Sep', 'Oct', 'Nov'],
                datasets: [
                    {
                        label: 'Simulated Escrow Volume (₹)',
                        data: [45000, 85000, 60000, 115000, 150000, 200500],
                        borderColor: '#590907',
                        borderWidth: 2.5,
                        backgroundColor: gradient,
                        fill: true,
                        tension: 0.35,
                        pointBackgroundColor: '#590907',
                        pointBorderColor: '#FFFFFF',
                        pointBorderWidth: 2,
                        pointRadius: 4,
                        pointHoverRadius: 6
                    },
                    {
                        label: 'Settled to Creators (₹)',
                        data: [30000, 60000, 50000, 85000, 120000, 160000],
                        borderColor: '#A5A79B',
                        borderWidth: 2,
                        borderDash: [5, 4],
                        backgroundColor: 'transparent',
                        pointBackgroundColor: '#A5A79B',
                        pointBorderColor: '#FFFFFF',
                        pointBorderWidth: 1.5,
                        pointRadius: 3,
                        pointHoverRadius: 5
                    }
                ]
            },
            options: {
                responsive: true,
                maintainAspectRatio: false,
                plugins: {
                    legend: {
                        display: true,
                        position: 'top',
                        align: 'end',
                        labels: {
                            boxWidth: 12,
                            font: { size: 11, weight: '600' },
                            color: '#292521'
                        }
                    },
                    tooltip: {
                        backgroundColor: '#FFFFFF',
                        titleColor: '#292521',
                        bodyColor: '#590907',
                        borderColor: '#E3DDD0',
                        borderWidth: 1,
                        padding: 10,
                        displayColors: false,
                        callbacks: {
                            label: (context) => ` ${context.dataset.label}: ${formatINR(context.parsed.y)}`
                        }
                    }
                },
                scales: {
                    y: {
                        beginAtZero: true,
                        ticks: {
                            callback: (v) => formatINRCompact(v)
                        }
                    }
                }
            }
        });
    }

    // 2. Campaign Lifecycle Doughnut Chart (Burgundy, Cream, Sage, Gold)
    const statusCanvas = document.getElementById('campaignStatusChart');
    if (statusCanvas) {
        new Chart(statusCanvas, {
            type: 'doughnut',
            data: {
                labels: ['Verifying', 'Ready for Release', 'Funds Held', 'Settled'],
                datasets: [{
                    data: [2, 1, 1, 1],
                    backgroundColor: [
                        '#A5A79B', // Sage
                        '#286C38', // Success Green
                        '#590907', // Burgundy
                        '#E8D2B5'  // Cream
                    ],
                    borderColor: '#FFFFFF',
                    borderWidth: 3,
                    hoverOffset: 4
                }]
            },
            options: {
                responsive: true,
                maintainAspectRatio: false,
                cutout: '72%',
                plugins: {
                    legend: {
                        position: 'bottom',
                        labels: {
                            boxWidth: 10,
                            padding: 12,
                            font: { size: 11, weight: '500' },
                            color: '#292521'
                        }
                    },
                    tooltip: {
                        backgroundColor: '#FFFFFF',
                        titleColor: '#292521',
                        bodyColor: '#292521',
                        borderColor: '#E3DDD0',
                        borderWidth: 1,
                        padding: 10
                    }
                }
            }
        });
    }
}

/**
 * Landing Page Mobile Navigation Toggle
 */
function initLandingMobileNav() {
    const toggleBtn = document.getElementById('landingMobileToggle');
    const drawer = document.getElementById('landingMobileDrawer');
    if (!toggleBtn || !drawer) return;

    toggleBtn.addEventListener('click', (e) => {
        e.stopPropagation();
        drawer.classList.toggle('is-open');
    });

    // Close when clicking any link inside drawer
    drawer.querySelectorAll('a').forEach(link => {
        link.addEventListener('click', () => {
            drawer.classList.remove('is-open');
        });
    });

    // Close when clicking outside drawer
    document.addEventListener('click', (e) => {
        if (drawer.classList.contains('is-open') && !drawer.contains(e.target) && e.target !== toggleBtn) {
            drawer.classList.remove('is-open');
        }
    });
}

/**
 * Interactive Simulation Widget on Landing Page
 */
function initSimulationWidget() {
    const tabs = document.querySelectorAll('.sim-tab-btn');
    if (!tabs.length) return;

    const data = {
        '1': {
            title: '1. Upfront Escrow Deposit Locked',
            desc: 'When Kavach Audio Gear proposes the sponsorship to Aarav Sharma, ₹45,000 is immediately reserved and locked in the simulated double-entry escrow ledger. Aarav knows the funds are guaranteed before filming starts.',
            items: [
                'Simulated Ledger Ref: ESC-2026-001092',
                'Status: HELD_IN_RESERVE',
                'Brand cannot arbitrarily revoke funds during active contract',
                'Bilateral terms locked in MySQL with foreign key integrity'
            ],
            terminal: `[ESCROW_LEDGER] Status: HELD\nRef Code: ESC-2026-001092\nAmount: ₹45,000.00 INR (Simulated)\nDeposit Timestamp: ${new Date().toISOString().slice(0, 19).replace('T', ' ')}\nBrand: Kavach Audio Gear (ID: #2)\nCreator: Aarav Sharma (ID: #4)\nDeliverable: YouTube 60s Tech Integration\nContract State: FUNDS_HELD`
        },
        '2': {
            title: '2. Automated 24h Crawler Verification',
            desc: 'Aarav publishes the video and submits the URL. The CreatorTrust verification engine probes the public HTTPS endpoint at Hour 1, Hour 12, and Hour 24 to confirm HTTP 200 OK, SSL validity, and canonical link integrity.',
            items: [
                'Target URL: https://www.youtube.com/watch?v=dQw4w9WgXcQ',
                'SSRF Prevention: Strict social domain allowlist confirmed',
                'Hour 1 & Hour 12 Probes: HTTP 200 OK (Latency: 195ms)',
                'Retention Monitor: Scheduled Hour 24 final release check'
            ],
            terminal: `[VERIFIER_ENGINE] Target: https://www.youtube.com/watch?v=dQw4w9WgXcQ\nIP Resolved: 142.250.190.46 (Safe Public)\nHTTP Probe: 200 OK | Response: 195ms\nSSRF Check: Host allowed (youtube.com)\nCheck #1 (Hour 1): PASSED [VERIFIED]\nCheck #2 (Hour 12): PASSED [VERIFIED]\nCheck #3 (Hour 24): SCHEDULED [PENDING]`
        },
        '3': {
            title: '3. Retention Satisfied & Escrow Released',
            desc: 'Once the 24-hour retention check passes, the simulated escrow funds are automatically released to Aarav Sharma’s wallet balance. Both parties receive confirmation and an immutable audit log is recorded.',
            items: [
                'Retention Requirement: 24/24 Hours Satisfied',
                'Settlement Reference: REL-2026-000542',
                'Simulated ₹45,000 credited to Creator Wallet',
                'Zero manual disputes, zero late invoice chasing'
            ],
            terminal: `[SETTLEMENT_SUCCESS] Status: SETTLED\nRelease Ref: REL-2026-000542\nPayout Released: ₹45,000.00 INR\nRecipient: Aarav Sharma (@aarav_tech)\nAudit Action: ESCROW_RELEASED\nDeliverable Compliance: 100% Verified\nLedger Updated: Balance credited successfully`
        }
    };

    tabs.forEach(tab => {
        tab.addEventListener('click', () => {
            tabs.forEach(t => t.classList.remove('active'));
            tab.classList.add('active');

            const step = tab.getAttribute('data-step') || '1';
            const item = data[step];
            if (!item) return;

            const titleEl = document.getElementById('simTitle');
            const descEl = document.getElementById('simDesc');
            const listEl = document.getElementById('simList');
            const termEl = document.getElementById('simTerminal');

            if (titleEl) titleEl.textContent = item.title;
            if (descEl) descEl.textContent = item.desc;
            if (listEl) {
                listEl.innerHTML = item.items.map(it => `
                    <li>
                        <svg width="18" height="18" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2.5"><polyline points="20 6 9 17 4 12"/></svg>
                        <span>${it}</span>
                    </li>
                `).join('');
            }
            if (termEl) termEl.textContent = item.terminal;
        });
    });
}

/**
 * Scroll Reveal Animations
 */
function initScrollReveal() {
    const reveals = document.querySelectorAll('.reveal-on-scroll');
    if (!reveals.length) return;

    if ('IntersectionObserver' in window) {
        const observer = new IntersectionObserver((entries) => {
            entries.forEach(entry => {
                if (entry.isIntersecting) {
                    entry.target.classList.add('is-visible');
                    observer.unobserve(entry.target);
                }
            });
        }, {
            threshold: 0.12,
            rootMargin: '0px 0px -40px 0px'
        });

        reveals.forEach(el => observer.observe(el));
    } else {
        // Fallback for older browsers
        reveals.forEach(el => el.classList.add('is-visible'));
    }
}
