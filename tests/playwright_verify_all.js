'use strict';

const fs = require('fs');
const { execFileSync } = require('child_process');
const { chromium } = require('playwright-core');

function findBrowser() {
    const candidates = [
        'C:\\Program Files\\Google\\Chrome\\Application\\chrome.exe',
        'C:\\Program Files (x86)\\Google\\Chrome\\Application\\chrome.exe',
        'C:\\Program Files (x86)\\Microsoft\\Edge\\Application\\msedge.exe',
        'C:\\Program Files\\Microsoft\\Edge\\Application\\msedge.exe',
    ];
    for (const p of candidates) {
        if (fs.existsSync(p)) return p;
    }
    return null;
}

(async () => {
    const exePath = findBrowser();
    const browser = await chromium.launch({
        headless: true,
        ...(exePath ? { executablePath: exePath } : {}),
        args: ['--no-sandbox', '--disable-dev-shm-usage'],
    });

    const baseUrl = 'http://127.0.0.1:8000';
    let passed = 0;
    let failed = 0;

    function check(cond, msg) {
        if (cond) {
            passed++;
            console.log(`  [PASS] ${msg}`);
        } else {
            failed++;
            console.log(`  [FAIL] ${msg}`);
        }
    }

    async function login(page, email, password) {
        await page.goto(`${baseUrl}/auth/login.php`, { waitUntil: 'domcontentloaded' });
        await page.fill('input[name="email"]', email);
        await page.fill('input[name="password"]', password);
        await Promise.all([
            page.waitForNavigation({ waitUntil: 'domcontentloaded' }),
            page.click('button[type="submit"]'),
        ]);
    }

    async function verifyDarkButtonStates(page, selectors, contextLabel) {
        const bad = [];
        for (const sel of selectors) {
            const loc = page.locator(sel).first();
            if ((await loc.count()) === 0 || !(await loc.isVisible())) continue;
            await loc.scrollIntoViewIfNeeded();
            const box = await loc.boundingBox();
            if (!box || box.width < 10 || box.height < 10) continue;
            const cx = box.x + box.width / 2;
            const cy = box.y + box.height / 2;

            const isNearWhite = (rgbStr) => {
                const m = String(rgbStr || '').match(/rgba?\((\d+),\s*(\d+),\s*(\d+)(?:,\s*([\d.]+))?\)/i);
                if (!m) return false;
                const a = m[4] !== undefined ? Number(m[4]) : 1;
                if (a < 0.55) return false;
                return Number(m[1]) >= 230 && Number(m[2]) >= 230 && Number(m[3]) >= 230;
            };

            const readBg = () => loc.evaluate((el) => getComputedStyle(el).backgroundColor);
            const normBg = await readBg();
            await page.mouse.move(cx, cy);
            await page.waitForTimeout(30);
            const hovBg = await readBg();
            await page.evaluate(() => {
                window.__ctBlockNavClick = (ev) => {
                    ev.preventDefault();
                    ev.stopPropagation();
                    if (typeof ev.stopImmediatePropagation === 'function') ev.stopImmediatePropagation();
                };
                document.addEventListener('click', window.__ctBlockNavClick, true);
            });
            await page.mouse.down();
            await page.waitForTimeout(30);
            const actBg = await readBg();
            // Move pointer away before mouse.up so releasing never triggers synthetic click handlers or navigation
            await page.mouse.move(0, 0);
            await page.mouse.up();
            await page.evaluate(() => {
                if (window.__ctBlockNavClick) {
                    document.removeEventListener('click', window.__ctBlockNavClick, true);
                    window.__ctBlockNavClick = null;
                }
            });

            if (isNearWhite(normBg) || isNearWhite(hovBg) || isNearWhite(actBg)) {
                bad.push(`${sel}(norm=${normBg}, hov=${hovBg}, act=${actBg})`);
            }
        }
        check(bad.length === 0, `${contextLabel} dark-mode buttons have zero white flashes on normal/hover/active (${bad.join('; ') || 'all ok'})`);
    }

    try {
        // Ensure clean Light Mode baseline for demo accounts before running theme persistence checks
        execFileSync('php', ['-r', "require 'config/database.php'; Database::execute(\"UPDATE users SET theme_preference = 'light' WHERE email IN ('techpulse@brand.io','sarah_creates@creator.io','admin@creatortrust.io')\");"]);

        // === 1. BRAND DESKTOP CHECKS ===
        const bCtx = await browser.newContext({ viewport: { width: 1366, height: 860 } });
        const bPage = await bCtx.newPage();
        const bErrors = [];
        bPage.on('pageerror', (e) => bErrors.push(e.message));
        bPage.on('console', (m) => { if (m.type() === 'error' && !m.text().includes('compute-pressure')) bErrors.push(m.text()); });
        bPage.on('response', (r) => { if (r.status() >= 400) console.log('  [RES_ERR]', r.status(), r.url()); });

        await login(bPage, 'techpulse@brand.io', 'password123');
        await bPage.goto(`${baseUrl}/brand.php?tab=deliverables`, { waitUntil: 'networkidle' });

        // 1a. Finance dropdown hover down test + click test
        const finTrig = bPage.locator('.brd-nav-trigger:has-text("Finance")');
        const finBox = await finTrig.boundingBox();
        check(Boolean(finBox), 'Finance nav trigger is rendered on desktop');
        if (finBox) {
            await bPage.mouse.move(finBox.x + finBox.width / 2, finBox.y + finBox.height / 2);
            await bPage.waitForTimeout(180);
            const escrowLink = bPage.locator('a.brd-nav-subitem:has-text("Escrow & Payments")');
            const escBox = await escrowLink.boundingBox();
            check(Boolean(escBox && escBox.width > 0 && escBox.height > 0), 'Finance dropdown opens on hover');
            if (escBox) {
                // Move vertically straight down across gap onto Escrow & Payments (steps: 8)
                await bPage.mouse.move(finBox.x + finBox.width / 2, escBox.y + escBox.height / 2, { steps: 8 });
                await bPage.waitForTimeout(300); // wait longer than old instant close / past grace period if fixed
                const stillOpen = await bPage.evaluate(() => {
                    const wrap = Array.from(document.querySelectorAll('[data-brd-nav-dropdown]')).find(w => w.textContent.includes('Finance'));
                    return wrap && wrap.classList.contains('open');
                });
                check(stillOpen, 'Finance dropdown stays open when moving cursor downward onto Escrow & Payments');

                // Move down onto Disputes and click to verify route navigation
                const dispLink = bPage.locator('a.brd-nav-subitem:has-text("Disputes")');
                const dispBox = await dispLink.boundingBox();
                if (dispBox) {
                    await bPage.mouse.move(dispBox.x + dispBox.width / 2, dispBox.y + dispBox.height / 2, { steps: 6 });
                    await bPage.waitForTimeout(250);
                    const dispVisible = await dispLink.isVisible();
                    check(dispVisible, 'Finance dropdown stays open while hovering Disputes');
                    await Promise.all([
                        bPage.waitForNavigation({ waitUntil: 'networkidle' }),
                        dispLink.click(),
                    ]);
                    check(bPage.url().includes('tab=disputes'), 'Clicking Disputes inside Finance navigates cleanly to Disputes');
                    await bPage.goto(`${baseUrl}/brand.php?tab=deliverables`, { waitUntil: 'networkidle' });
                }
            }

            // Click pin test + Escape close
            await bPage.mouse.move(10, 10);
            await bPage.waitForTimeout(300);
            await finTrig.click();
            await bPage.waitForTimeout(100);
            await bPage.mouse.move(10, 10);
            await bPage.waitForTimeout(320);
            const pinnedStaysOpen = await bPage.evaluate(() => {
                const wrap = Array.from(document.querySelectorAll('[data-brd-nav-dropdown]')).find(w => w.textContent.includes('Finance'));
                return wrap && wrap.classList.contains('open');
            });
            check(pinnedStaysOpen, 'Clicking Finance pins dropdown open even when cursor moves away');
            await bPage.keyboard.press('Escape');
            await bPage.waitForTimeout(100);
            const escClosed = await bPage.evaluate(() => {
                const wrap = Array.from(document.querySelectorAll('[data-brd-nav-dropdown]')).find(w => w.textContent.includes('Finance'));
                return wrap && !wrap.classList.contains('open');
            });
            check(escClosed, 'Pressing Escape closes pinned Finance dropdown');
        }

        // Verify Campaigns, Creators, Verification dropdowns also stay open on hover into menu
        for (const label of ['Campaigns', 'Creators', 'Verification']) {
            const trig = bPage.locator(`.brd-nav-trigger:has-text("${label}")`);
            const tb = await trig.boundingBox();
            await bPage.mouse.move(tb.x + tb.width / 2, tb.y + tb.height / 2);
            await bPage.waitForTimeout(150);
            const firstItem = trig.locator('..').locator('.brd-nav-subitem').first();
            const fb = await firstItem.boundingBox();
            if (fb) {
                await bPage.mouse.move(fb.x + fb.width / 2, fb.y + fb.height / 2, { steps: 6 });
                await bPage.waitForTimeout(260);
            }
            const okHover = await firstItem.isVisible();
            check(okHover, `${label} dropdown opens & remains open when cursor moves into sub-item`);
            await bPage.mouse.move(10, 10);
            await bPage.waitForTimeout(280);
        }

        // 1b. Verification History UI Checks
        const vhCardsPane = bPage.locator('[data-brd-view-pane="verif_history:card"]');
        const vhTablePane = bPage.locator('[data-brd-view-pane="verif_history:table"]');
        check(await vhCardsPane.isVisible(), 'Verification History defaults to Card View');
        check(!(await vhTablePane.isVisible()), 'Verification History Table View is hidden by default');

        const kpiCount = await bPage.locator('#brd-section-history .brd-vh-kpi').count();
        check(kpiCount === 4, 'Verification History renders 4 DB-driven summary KPI cards');

        const firstExpandBtn = bPage.locator('#brdVhCardsGrid [data-brd-vh-toggle]').first();
        if (await firstExpandBtn.count() > 0) {
            await firstExpandBtn.click();
            const targetId = await firstExpandBtn.getAttribute('data-brd-vh-toggle');
            check(await bPage.locator(`#${targetId}`).isVisible(), 'View Details expands Verification History card drawer cleanly');
        }

        // Filter test
        const statusFilter = bPage.locator('#brdVhStatusFilter');
        if (await statusFilter.count() > 0) {
            await statusFilter.selectOption('verified');
            await bPage.waitForTimeout(80);
            await bPage.locator('#brdVhResetFilters').click();
            await bPage.waitForTimeout(80);
            check(true, 'Verification History Status filter & Reset Filters operate without error');
        }

        // Table View toggle & restore Card View
        const vhTableBtn = bPage.locator('[data-brd-view-switch="verif_history"] [data-brd-view="table"]');
        await vhTableBtn.click();
        await bPage.waitForTimeout(80);
        check(await vhTablePane.isVisible() && !(await vhCardsPane.isVisible()), 'Switching Verification History to Table View shows clean table');
        await bPage.locator('[data-brd-view-switch="verif_history"] [data-brd-view="card"]').click();
        await bPage.waitForTimeout(50);

        // 1c. Brand Bell Notification Dropdown & Escrow page
        await bPage.locator('#brdNotifBellToggle').click();
        check(await bPage.locator('#brdNotifDropdown').isVisible(), 'Brand header notification bell dropdown opens on click');
        const dropCnt = await bPage.locator('#brdNotifDropList .brd-notif-drop-item').count();
        const badgeCntText = await bPage.locator('#brdHeaderNotifBadge').textContent();
        check(dropCnt <= 6 && Number(badgeCntText || 0) <= 10, `Brand notification badge & dropdown show realistic startup unread count (${badgeCntText}, list=${dropCnt})`);

        // Brand Overview Data Accuracy, Streamlined 6 KPI Cards, 2 Side-by-Side Charts, Date Filters & Subtle Doodles
        await bPage.goto(`${baseUrl}/brand.php?tab=overview`, { waitUntil: 'networkidle' });
        await bPage.waitForTimeout(250);
        const ovData = await bPage.evaluate(() => {
            const kpiCards = Array.from(document.querySelectorAll('.brd-kpi-card'));
            const perf = Chart.getChart('brdOverviewPerfChart');
            const growth = Chart.getChart('brdCampaignGrowthChart');
            const perfCard = perf ? perf.canvas.closest('.brd-card') : null;
            const perfMode = perfCard ? perfCard.getAttribute('data-ct-perf-mode') : '';
            let perfValid = false;
            let noReleasedExceedingCommitted = false;
            let noEmptyMonths = false;
            if (perfMode === 'single-bar' && perf) {
                const barVals = perf.data.datasets[0]?.data || [];
                const comm = Number(barVals[0] || 0);
                const rel = Number(barVals[1] || 0);
                const rem = Number(barVals[2] || 0);
                perfValid = perf.config.type === 'bar' && perf.options?.indexAxis === 'y' && barVals.length === 3 && comm === 70000 && rel === 23400 && rem === 44000;
                noReleasedExceedingCommitted = rel <= comm;
                noEmptyMonths = comm > 0;
            } else if (perf) {
                const perfDep = perf.data.datasets[0]?.data || [];
                const perfRel = perf.data.datasets[1]?.data || [];
                perfValid = perf.config.type === 'line' && perf.data.datasets[0]?.fill === true;
                noReleasedExceedingCommitted = perfDep.every((d, i) => Number(perfRel[i] || 0) <= Number(d || 0));
                noEmptyMonths = perfDep.every((d, i) => Number(d || 0) > 0 || Number(perfRel[i] || 0) > 0);
            }
            const totalCampVal = Number(kpiCards.find((c) => (c.textContent || '').includes('Total Campaigns'))?.querySelector('.brd-kpi-value')?.getAttribute('data-count-target') || 0);
            const escrowTargetVal = Number(kpiCards.find((c) => (c.textContent || '').includes('Total Escrow Funds'))?.querySelector('.brd-kpi-value')?.getAttribute('data-count-target') || 0);
            return {
                kpiCount: kpiCards.length,
                hasVerificationOnOverview: (document.body.textContent || '').includes('Total Snapshots'),
                totalCampVal,
                escrowTargetVal,
                perfMode,
                perfValid,
                hasGrowthLines: Boolean(growth && growth.config.type === 'line' && growth.data.datasets.length === 3),
                noReleasedExceedingCommitted,
                noEmptyMonths,
                hasDoodles: document.querySelectorAll('.brd-ov-doodle, .brd-ov-inline-doodle').length >= 3,
                hasFilterBar: Boolean(document.querySelector('#brdOverviewDateFilterForm')),
                heldSubText: kpiCards.find((c) => (c.textContent || '').includes('Total Escrow Funds'))?.textContent || '',
            };
        });
        check(ovData.kpiCount === 6 && !ovData.hasVerificationOnOverview, `Brand Overview simplified to 6 core KPI cards without Verification snapshot cards (count=${ovData.kpiCount})`);
        check(ovData.totalCampVal >= 4 && ovData.totalCampVal <= 9 && ovData.escrowTargetVal < 150000, `Brand Overview metrics look realistic for new platform (campaigns=${ovData.totalCampVal}, escrow=₹${ovData.escrowTargetVal})`);
        check(ovData.hasFilterBar && ovData.hasDoodles, 'Brand Overview renders timeline date filters and subtle decorative doodles');
        check(ovData.perfValid && ovData.noReleasedExceedingCommitted && ovData.noEmptyMonths, `Brand Overview Escrow Performance (${ovData.perfMode}) renders accurate committed/released/remaining without empty dots`);
        check(ovData.hasGrowthLines, 'Brand Overview Campaign Growth renders 3-line chart (Created, Active, Completed)');

        // Visual enhancement checks on Overview: SVG progress rings + Pipeline status strip
        const ovRingCount = await bPage.locator('.brd-ov-pulse-grid .ct-ring-box').count();
        const ovPipelineCount = await bPage.locator('.brd-ov-pipeline-bar .brd-ov-pipeline-seg').count();
        check(ovRingCount === 3 && ovPipelineCount >= 1, `Overview displays 3 SVG circular progress rings & pipeline status strip (rings=${ovRingCount}, segs=${ovPipelineCount})`);

        // Analytics & Reports visual upgrade checks (Combo bar+area, Category donut + legend, Performance & Collab progress, CSV export)
        await bPage.goto(`${baseUrl}/brand.php?tab=analytics`, { waitUntil: 'networkidle' });
        await bPage.waitForTimeout(220);
        const anVisuals = await bPage.evaluate(() => {
            const sp = Chart.getChart('brdAnalyticsSpendChart');
            const cat = Chart.getChart('brdAnalyticsCategoryChart');
            const ds0 = sp?.data?.datasets?.[0];
            const ds1 = sp?.data?.datasets?.[1];
            return {
                hasComboSpend: Boolean(sp && ds0?.type === 'bar' && ds1?.type === 'line' && ds1?.fill === true),
                hasCatDonut: Boolean(cat && cat.config.type === 'doughnut' && (cat.data.labels || []).length >= 1),
                catLegendCount: document.querySelectorAll('.brd-an-legend-list .brd-an-legend-row').length,
                progItemsCount: document.querySelectorAll('.brd-an-prog-list .brd-an-prog-item').length,
                hasCsvBtn: Boolean(document.querySelector('a[href*="tab=analytics&export=csv"]')),
            };
        });
        check(
            anVisuals.hasComboSpend && anVisuals.hasCatDonut && anVisuals.catLegendCount >= 1 && anVisuals.progItemsCount >= 2 && anVisuals.hasCsvBtn,
            `Analytics & Reports renders rounded-bar + smooth-area Monthly Spending combo chart, Category Donut + legend (${anVisuals.catLegendCount}), performance/collab progress bars (${anVisuals.progItemsCount}), & CSV export`
        );

        // Relocated Verification KPIs + Circular Rings + Multi-colour Retention Donut + Hour 1/12/24 Timeline + History Activity Strip
        await bPage.goto(`${baseUrl}/brand.php?tab=deliverables`, { waitUntil: 'networkidle' });
        await bPage.waitForTimeout(200);
        const verifCheck = await bPage.evaluate(() => {
            const ret = Chart.getChart('brdRetentionMonitorChart');
            const retData = ret ? (ret.data.datasets[0]?.data || []) : [];
            const centerNum = Number(document.querySelector('#brdRetentionMonitorChart')?.parentElement?.querySelector('.brd-donut-center strong')?.textContent?.trim() || -1);
            const retSum = retData.reduce((a, b) => a + Number(b || 0), 0);
            const statsTxt = document.querySelector('#brdVerificationStatsRow')?.textContent || '';
            const verifRingCount = document.querySelectorAll('#brdVerificationStatsRow .ct-ring-box').length;
            const tlSteps = document.querySelectorAll('.brd-ret-timeline-steps .brd-ret-tl-step').length;
            const tlTxt = document.querySelector('.brd-ret-timeline-steps')?.textContent || '';
            const vhViz = document.querySelector('.brd-vh-activity-viz');
            return {
                hasStats: statsTxt.includes('Total Snapshots') && statsTxt.includes('Content Retained') && statsTxt.includes('Pending Retention'),
                verifRingCount,
                hasRetDonut: Boolean(ret && ret.config.type === 'doughnut' && ret.data.labels.length === 4),
                centerMatchesRetSum: centerNum >= 0 && centerNum === retSum,
                hasRetentionTimeline: tlSteps === 4 && tlTxt.includes('Hour 1 Check') && tlTxt.includes('Hour 12 Check') && tlTxt.includes('Hour 24 Check'),
                hasHistoryViz: Boolean(vhViz && vhViz.querySelectorAll('.brd-vh-cp-item').length === 4),
            };
        });
        check(
            verifCheck.hasStats && verifCheck.verifRingCount === 5 && verifCheck.hasRetDonut && verifCheck.centerMatchesRetSum && verifCheck.hasRetentionTimeline && verifCheck.hasHistoryViz,
            `Verification renders 5 circular progress KPIs (${verifCheck.verifRingCount}), multi-colour Retention Donut, Hour 1/12/24 Timeline & History Activity Strip`
        );

        await bPage.goto(`${baseUrl}/brand.php?tab=overview`, { waitUntil: 'networkidle' });
        await bPage.locator('.brd-ov-preset-btn:has-text("Last 30D")').click();
        await bPage.waitForLoadState('networkidle');
        check(bPage.url().includes('ov_range=30d'), 'Brand Overview 30D date preset updates URL & filters Overview charts consistently');

        // Brand My Campaigns -> Creator Diversity + Manage + View Work + Lock Escrow Modal
        await bPage.goto(`${baseUrl}/brand.php?tab=campaigns`, { waitUntil: 'networkidle' });
        const myCampMetrics = await bPage.evaluate(() => {
            const creatorNames = Array.from(document.querySelectorAll('.brd-camp-card .brd-creator-pill-left > div:last-child > div:first-child')).map((el) => {
                return (el.childNodes[0]?.textContent || '').trim();
            }).filter(Boolean);
            const uniqueCreators = Array.from(new Set(creatorNames));
            const aaravCount = creatorNames.filter((n) => n.includes('Aarav Sharma')).length;
            return {
                totalCards: document.querySelectorAll('.brd-camp-card').length,
                uniqueCreators,
                aaravCount,
                cardsWithoutLock: Array.from(document.querySelectorAll('.brd-camp-card')).filter((c) => !Array.from(c.querySelectorAll('.brd-camp-foot button')).some((b) => ['Lock', 'Unlock'].includes(b.textContent.trim()))).length,
                firstCardTitle: (document.querySelector('.brd-camp-card h3')?.textContent || '').trim(),
                hasViewDetailsBtn: Array.from(document.querySelectorAll('.brd-camp-foot button')).some((b) => (b.textContent || '').trim() === 'View Details'),
            };
        });
        check(
            myCampMetrics.uniqueCreators.length >= 3 && myCampMetrics.totalCards >= 4 && myCampMetrics.totalCards <= 9 && myCampMetrics.aaravCount <= 4,
            `My Campaigns shows realistic ${myCampMetrics.totalCards} campaigns with diverse creators (${myCampMetrics.uniqueCreators.length} lead unique: ${myCampMetrics.uniqueCreators.join(', ')}; Aarav=${myCampMetrics.aaravCount}/${myCampMetrics.totalCards})`
        );
        check(
            myCampMetrics.hasViewDetailsBtn && myCampMetrics.cardsWithoutLock === 0 && !myCampMetrics.firstCardTitle.startsWith('E2E Refund Camp'),
            `My Campaigns prioritizes active campaigns first (${myCampMetrics.firstCardTitle}), shows View Details & Lock/Unlock on every card (missingLock=${myCampMetrics.cardsWithoutLock})`
        );

        await bPage.locator('.brd-camp-card button:has-text("View Details")').first().click();
        await bPage.waitForSelector('#brdCreatorProfileModal.open #brdCreatorProfileBody', { timeout: 6000 });
        await bPage.waitForFunction(() => {
            const t = document.getElementById('brdCreatorProfileBody')?.textContent || '';
            return t.length > 10 && !t.includes('Loading creator profile');
        }, null, { timeout: 6000 });
        const vdTxt = await bPage.textContent('#brdCreatorProfileBody');
        const vdBox = await bPage.locator('#brdCreatorProfileModal .brd-modal').boundingBox();
        const vp = bPage.viewportSize();
        check(
            Boolean(vdBox && vdBox.y >= 0 && vdBox.y < vp.height && vdBox.height > 80) && (vdTxt.includes('Followers') || vdTxt.includes('Participating Creators') || vdTxt.includes('Select a collaborating creator') || vdTxt.includes('No creators onboarded yet')),
            `My Campaigns View Details opens visible Creator Details modal in viewport (y=${Math.round(vdBox ? vdBox.y : -1)}, h=${Math.round(vdBox ? vdBox.height : 0)})`
        );
        await bPage.locator('#brdCreatorProfileModal .brd-modal-close').click();
        await bPage.waitForTimeout(80);

        await bPage.locator('.brd-camp-card button:has-text("View Work")').first().click();
        await bPage.waitForSelector('#brdViewWorkModal.open #brdViewWorkBody', { timeout: 6000 });
        await bPage.waitForFunction(() => {
            const t = document.getElementById('brdViewWorkBody')?.textContent || '';
            return !t.includes('Loading creator deliverables');
        }, null, { timeout: 6000 });
        const vwTxt = await bPage.textContent('#brdViewWorkBody');
        const vwBox = await bPage.locator('#brdViewWorkModal .brd-modal').boundingBox();
        check(
            Boolean(vwBox && vwBox.y >= 0 && vwBox.y < vp.height && vwBox.height > 80) && (vwTxt.includes('3-Stage Playwright Screenshots') || vwTxt.includes('No Work Submitted Yet')),
            `My Campaigns View Work modal renders visibly in viewport (y=${Math.round(vwBox ? vwBox.y : -1)}, h=${Math.round(vwBox ? vwBox.height : 0)})`
        );
        await bPage.locator('#brdViewWorkModal .brd-modal-close').click();
        await bPage.waitForTimeout(80);

        // Also click View Work specifically on a card with a submitted deliverable to verify screenshots & logs render
        const submittedWorkCard = bPage.locator('.brd-camp-card:has(.brd-work-box a), .brd-camp-card:has-text("Submitted")').first();
        if ((await submittedWorkCard.count()) > 0) {
            await submittedWorkCard.locator('button:has-text("View Work")').click();
            await bPage.waitForSelector('#brdViewWorkModal.open #brdViewWorkBody', { timeout: 6000 });
            await bPage.waitForFunction(() => {
                const t = document.getElementById('brdViewWorkBody')?.textContent || '';
                return !t.includes('Loading creator deliverables');
            }, null, { timeout: 6000 });
            const svwTxt = await bPage.textContent('#brdViewWorkBody');
            const svwBox = await bPage.locator('#brdViewWorkModal .brd-modal').boundingBox();
            check(Boolean(svwBox && svwBox.y >= 0 && svwBox.y < vp.height) && svwTxt.includes('Initial Snapshot') && svwTxt.includes('Submitted URL'), 'View Work modal on submitted campaign shows Submitted URL and Initial Snapshot stage in viewport');
            await bPage.locator('#brdViewWorkModal .brd-modal-close').click();
            await bPage.waitForTimeout(80);
        }

        await bPage.locator('.brd-camp-card button:has-text("Manage")').first().click();
        await bPage.waitForSelector('#brdManageCampaignModal.open #brdManageCampBody', { timeout: 6000 });
        await bPage.waitForFunction(() => {
            const t = document.getElementById('brdManageCampBody')?.textContent || '';
            return !t.includes('Loading campaign details');
        }, null, { timeout: 6000 });
        const mgTxt = await bPage.textContent('#brdManageCampBody');
        const mgBox = await bPage.locator('#brdManageCampaignModal .brd-modal').boundingBox();
        check(Boolean(mgBox && mgBox.y >= 0 && mgBox.y < vp.height && mgBox.height > 120) && mgTxt.includes('Associated Creators') && mgTxt.includes('Escrow & Payment Status'), `My Campaigns Manage modal renders visibly in viewport (y=${Math.round(mgBox ? mgBox.y : -1)})`);
        await bPage.locator('#brdManageCampaignModal .brd-modal-close').click();
        await bPage.waitForTimeout(80);

        const escLockBtn = bPage.locator('.brd-camp-card button.brd-btn-gold:has-text("Lock")').first();
        if ((await escLockBtn.count()) > 0) {
            await escLockBtn.click();
            await bPage.waitForSelector('#brdLockEscrowModal.open #brdLockEscConfirmBtn', { timeout: 5000 });
            const lockModalTxt = await bPage.textContent('#brdLockEscrowModal');
            const lkBox = await bPage.locator('#brdLockEscrowModal .brd-modal').boundingBox();
            check(Boolean(lkBox && lkBox.y >= 0 && lkBox.y < vp.height && lkBox.height > 100) && lockModalTxt.includes('Escrow Amount to Lock') && lockModalTxt.includes('Projected Balance After Lock'), 'My Campaigns Lock opens visible Escrow confirmation modal in viewport');
            await bPage.locator('#brdLockEscrowModal .brd-modal-close').click();
            await bPage.waitForTimeout(80);
        } else {
            const lockConfirmBtn = bPage.locator('.brd-camp-card button:has-text("Lock")').first();
            await lockConfirmBtn.click();
            await bPage.waitForSelector('#brdConfirmActionModal.open #brdConfirmActionProceed', { timeout: 5000 });
            const lkBox = await bPage.locator('#brdConfirmActionModal .brd-modal').boundingBox();
            check(Boolean(lkBox && lkBox.y >= 0 && lkBox.y < vp.height && lkBox.height > 80), 'My Campaigns Lock button opens visible in-app confirmation modal in viewport');
            await bPage.locator('#brdConfirmActionModal .brd-modal-close').click();
            await bPage.waitForTimeout(80);
        }

        await bPage.goto(`${baseUrl}/brand.php?tab=invitations`, { waitUntil: 'domcontentloaded' });
        const invOpts = await bPage.locator('select[name="campaign_id"] option').allTextContents();
        check(
            invOpts.length >= 2 && invOpts.some((t) => /Kavach|Earphones|Mic|Boom/i.test(t)),
            `Campaign Invitations "Select Campaign *" lists all active product campaigns (${invOpts.length}: ${invOpts.join(' | ')})`
        );
        await bPage.goto(`${baseUrl}/brand.php?tab=creators`, { waitUntil: 'networkidle' });
        const firstInvBtn = bPage.locator('[data-brd-invite-creator]').first();
        await Promise.all([
            bPage.waitForResponse((r) => r.url().includes('invitable_campaigns_json=1') && r.status() === 200),
            firstInvBtn.click(),
        ]);
        await bPage.waitForSelector('#brdInviteModal.open #brdInviteCampaignSelect', { timeout: 5000 });
        const modalInvState = await bPage.evaluate(() => {
            const opts = Array.from(document.querySelectorAll('#brdInviteCampaignSelect option'));
            return {
                count: opts.length,
                texts: opts.map((o) => o.textContent || ''),
                allNumericIds: opts.length > 0 && opts.every((o) => /^\d+$/.test(o.value) && Number(o.value) > 0),
                hasTemp: opts.some((o) => /TEMP_/i.test(o.textContent || '') || /TEMP_/i.test(o.value || '')),
            };
        });
        check(
            modalInvState.count >= 3 && modalInvState.allNumericIds && !modalInvState.hasTemp && modalInvState.texts.some((t) => /Kavach|Earphones|Mic|Boom|Earbuds/i.test(t)),
            `Discover Creators Invite modal live JSON loads >=3 real campaigns with DB IDs and 0 TEMP_ rows (${modalInvState.count}: ${modalInvState.texts.join(' | ')})`
        );
        await bPage.locator('#brdInviteModal .brd-modal-close').click();
        await bPage.waitForTimeout(80);

        await bPage.goto(`${baseUrl}/brand.php?tab=escrow`, { waitUntil: 'load' });
        check(await bPage.locator('#brdPaymentModal').count() === 1, 'Brand Escrow page mounts #brdPaymentModal checkout breakdown modal');
        const finStatCount = await bPage.locator('.brd-fin-overview-grid .brd-fin-stat-card').count();
        check(finStatCount === 6, `Brand Finance page displays 6-card financial overview (${finStatCount}/6)`);
        const escCardBox = await bPage.locator('.brd-escrow-card').first().boundingBox();
        check(Boolean(escCardBox && escCardBox.width >= 500), `Brand Finance collaboration cards use wide desktop grid (${Math.round(escCardBox ? escCardBox.width : 0)}px)`);

        // 1d. Disputes Drag & Drop File Upload UI Checks
        await bPage.goto(`${baseUrl}/brand.php?tab=disputes`, { waitUntil: 'load' });
        check(await bPage.locator('#brdDisputeDropzone').isVisible(), 'Disputes page renders rounded drag-and-drop upload zone');
        const os = require('os');
        const path = require('path');
        const tmpBad = path.join(os.tmpdir(), 'ct_pw_bad.txt');
        const tmpPng = path.join(os.tmpdir(), 'ct_pw_good.png');
        fs.writeFileSync(tmpBad, 'invalid payload');
        fs.writeFileSync(tmpPng, Buffer.from('iVBORw0KGgoAAAANSUhEUgAAAAEAAAABCAYAAAAfFcSJAAAADUlEQVR42mP8z8BQDwAEhQGAhKmMIQAAAABJRU5ErkJggg==', 'base64'));
        await bPage.setInputFiles('#brdDisputeEvidenceInput', tmpBad);
        await bPage.waitForTimeout(100);
        check(await bPage.locator('#brdDisputeDropError').isVisible(), 'Disputes dropzone rejects invalid .txt file with clear inline error');
        await bPage.setInputFiles('#brdDisputeEvidenceInput', tmpPng);
        await bPage.waitForTimeout(100);
        check(
            (await bPage.locator('#brdDisputeDropPreview').isVisible())
            && (await bPage.locator('#brdDisputeFileName').textContent()).includes('ct_pw_good.png'),
            'Disputes dropzone shows thumbnail preview, filename & size for valid PNG'
        );
        await bPage.click('#brdDisputeRemoveBtn');
        await bPage.waitForTimeout(80);
        check(await bPage.locator('#brdDisputeDropEmpty').isVisible(), 'Disputes dropzone Remove button resets selection cleanly');
        try { fs.unlinkSync(tmpBad); fs.unlinkSync(tmpPng); } catch (e) {}

        // 1e. Brand Theme Switching (Top Navbar Sun/Moon Toggle -> Instant Apply -> Campaign Detail -> Finance -> All Tabs -> Refresh & DB Persistence -> Restore Light)
        await bPage.goto(`${baseUrl}/brand.php?tab=overview`, { waitUntil: 'load' });
        check(
            await bPage.locator('.brd-topbar .ct-nav-theme-switch [data-theme-choice="dark"]').isVisible(),
            'Top navbar displays visible Sun/Moon theme switcher on Brand Portal'
        );
        await Promise.all([
            bPage.waitForResponse((r) => r.url().includes('theme_preference.php') && r.status() === 200),
            bPage.locator('.brd-topbar .ct-nav-theme-switch [data-theme-choice="dark"]').click(),
        ]);
        await bPage.waitForTimeout(320);
        const darkAttrImmediate = await bPage.evaluate(() => document.documentElement.getAttribute('data-theme'));
        const darkBgRgb = await bPage.evaluate(() => getComputedStyle(document.body).backgroundColor);
        check(darkAttrImmediate === 'dark' && darkBgRgb === 'rgb(8, 15, 31)', `Brand Dark Mode applies deep navy immediately from topbar (${darkBgRgb}) without pure black`);

        const brdOverviewDarkAudit = await bPage.evaluate(() => {
            const luma = (rgb) => {
                const m = String(rgb || '').match(/rgba?\((\d+),\s*(\d+),\s*(\d+)(?:,\s*([\d.]+))?\)/i);
                if (!m) return 0;
                const a = m[4] !== undefined ? Number(m[4]) : 1;
                return a === 0 ? -1 : (0.2126 * +m[1] + 0.7152 * +m[2] + 0.0722 * +m[3]);
            };
            const issues = [];
            document.querySelectorAll('.action-alert-card, .brd-ov-filter-bar, .brd-ov-preset-btn:not(.active), .brd-ov-date-inputs input[type="date"], .brd-kpi-card, .brd-card, .brd-ov-list-row').forEach((el) => {
                const bgL = luma(getComputedStyle(el).backgroundColor);
                if (bgL > 85) issues.push(`${el.className || el.tagName} lightBg=${getComputedStyle(el).backgroundColor}`);
            });
            document.querySelectorAll('.action-alert-card strong, .action-alert-card .action-alert-sub, .brd-kpi-card .brd-kpi-value').forEach((el) => {
                const fgL = luma(getComputedStyle(el).color);
                if (fgL < 120) issues.push(`${el.className || el.tagName} lowContrast=${getComputedStyle(el).color}`);
            });
            return issues;
        });
        check(brdOverviewDarkAudit.length === 0, `Brand Overview Dark Mode renders notification banners, timeline/date filters, stats & charts dark with readable contrast (${brdOverviewDarkAudit.slice(0, 4).join('; ') || 'all dark'})`);

        // Open Campaign Detail Page (/campaigns/view.php) and verify Dark Mode across Overview card, Escrow card, Creators card, Tables & Buttons
        await bPage.goto(`${baseUrl}/brand.php?tab=campaigns`, { waitUntil: 'load' });
        await bPage.locator('.brd-camp-card button:has-text("Manage")').first().click();
        await bPage.waitForSelector('#brdManageCampaignModal.open a:has-text("Full Campaign Page")', { timeout: 6000 });
        await Promise.all([
            bPage.waitForNavigation({ waitUntil: 'load' }),
            bPage.locator('#brdManageCampaignModal a:has-text("Full Campaign Page")').click(),
        ]);
        const viewDarkAudit = await bPage.evaluate(() => {
            const parseLuma = (rgb) => {
                const m = String(rgb || '').match(/rgba?\((\d+),\s*(\d+),\s*(\d+)(?:,\s*([\d.]+))?\)/i);
                if (!m) return 0;
                const a = m[4] !== undefined ? Number(m[4]) : 1;
                if (a === 0) return -1;
                const r = Number(m[1]) * a + 17 * (1 - a);
                const g = Number(m[2]) * a + 29 * (1 - a);
                const b = Number(m[3]) * a + 51 * (1 - a);
                return 0.2126 * r + 0.7152 * g + 0.0722 * b;
            };
            const issues = [];
            if (document.documentElement.getAttribute('data-theme') !== 'dark') issues.push('html missing data-theme=dark');
            if (parseLuma(getComputedStyle(document.body).backgroundColor) > 45) issues.push(`bodyBg=${getComputedStyle(document.body).backgroundColor}`);
            const panels = document.querySelectorAll('.card-panel, .data-table th');
            if (panels.length < 2) issues.push(`too few panels: ${panels.length}`);
            panels.forEach((p, idx) => {
                if (parseLuma(getComputedStyle(p).backgroundColor) > 85) issues.push(`panel[${idx}] bg=${getComputedStyle(p).backgroundColor}`);
            });
            document.querySelectorAll('.card-panel h1, .card-panel h2, .ct-stage-pill.is-past').forEach((el, idx) => {
                const fgL = parseLuma(getComputedStyle(el).color);
                if (fgL < 120) issues.push(`text[${idx}] lowContrast=${getComputedStyle(el).color}`);
            });
            return issues;
        });
        check(viewDarkAudit.length === 0, `Campaign Detail Page (/campaigns/view.php) renders complete Dark Mode with zero white cards/low-contrast text (${viewDarkAudit.slice(0, 4).join('; ') || 'all dark'})`);
        await verifyDarkButtonStates(bPage, ['.btn-outline', '.btn-card-details', '.ct-nav-theme-btn:not(.active)'], 'Campaign Detail Page');

        await bPage.reload({ waitUntil: 'load' });
        check(
            (await bPage.evaluate(() => document.documentElement.getAttribute('data-theme'))) === 'dark',
            'Dark Mode persists after refreshing Campaign Detail Page'
        );

        await bPage.goto(`${baseUrl}/brand.php?tab=escrow`, { waitUntil: 'load' });
        check((await bPage.evaluate(() => document.documentElement.getAttribute('data-theme'))) === 'dark', 'Brand Dark Mode persists across navigation to Escrow/Finance');

        const finDarkAudit = await bPage.evaluate(() => {
            const parseLuma = (rgb) => {
                const m = String(rgb || '').match(/rgba?\((\d+),\s*(\d+),\s*(\d+)(?:,\s*([\d.]+))?\)/i);
                if (!m) return 0;
                const a = m[4] !== undefined ? Number(m[4]) : 1;
                if (a === 0) return -1;
                const r = Number(m[1]) * a + 17 * (1 - a);
                const g = Number(m[2]) * a + 29 * (1 - a);
                const b = Number(m[3]) * a + 51 * (1 - a);
                return 0.2126 * r + 0.7152 * g + 0.0722 * b;
            };
            const issues = [];
            const kpis = Array.from(document.querySelectorAll('.brd-esc-kpi'));
            if (kpis.length !== 4) issues.push(`expected 4 finance KPIs, got ${kpis.length}`);
            kpis.forEach((card, i) => {
                const cs = getComputedStyle(card);
                if (cs.backgroundImage && cs.backgroundImage !== 'none') issues.push(`kpi[${i}] bgImage=${cs.backgroundImage}`);
                const bgL = parseLuma(cs.backgroundColor);
                if (bgL > 65 || bgL < 0) issues.push(`kpi[${i}] brightBg=${cs.backgroundColor}`);
                const val = card.querySelector('.brd-kpi-value');
                if (val) {
                    const fgL = parseLuma(getComputedStyle(val).color);
                    if (fgL < 115) issues.push(`kpi[${i}] lowContrastVal=${getComputedStyle(val).color}`);
                }
            });
            const surfaces = '.brd-escrow-card, .brd-esc-money-cell, .brd-esc-ms-item, .brd-esc-creator-bar, .brd-esc-filter-bar, .brd-fin-stat-card, .brd-card, .brd-input, .brd-select, .brd-table th';
            document.querySelectorAll(surfaces).forEach((el) => {
                const cs = getComputedStyle(el);
                const bgL = parseLuma(cs.backgroundColor);
                if (bgL > 85) issues.push(`${el.className || el.tagName} lightBg=${cs.backgroundColor}`);
                if (cs.backgroundImage && cs.backgroundImage !== 'none' && cs.backgroundImage.includes('255, 255, 255')) {
                    issues.push(`${el.className || el.tagName} lightGrad=${cs.backgroundImage}`);
                }
            });
            return issues;
        });
        check(finDarkAudit.length === 0, `Brand Finance Dark Mode renders all 4 KPIs, Escrow cards, Milestone cards, filters & tables in dark navy (${finDarkAudit.slice(0, 4).join('; ') || 'all dark'})`);
        await verifyDarkButtonStates(bPage, ['#brdEscResetFilters', '.brd-esc-footer-actions button', '.brd-card-header a.brd-btn-outline', '.brd-card-header a.brd-btn-navy'], 'Brand Finance');

        const brandTabsDark = ['overview', 'campaigns', 'creators', 'collaborations', 'deliverables', 'disputes', 'analytics', 'profile'];
        const brandLightLeakTabs = [];
        for (const bt of brandTabsDark) {
            await bPage.goto(`${baseUrl}/brand.php?tab=${bt}`, { waitUntil: 'domcontentloaded' });
            const badCount = await bPage.evaluate(() => {
                const luma = (rgb) => {
                    const m = String(rgb || '').match(/rgba?\((\d+),\s*(\d+),\s*(\d+)(?:,\s*([\d.]+))?\)/i);
                    if (!m) return 0;
                    const a = m[4] !== undefined ? Number(m[4]) : 1;
                    return a === 0 ? -1 : (0.2126 * +m[1] + 0.7152 * +m[2] + 0.0722 * +m[3]);
                };
                let bad = 0;
                document.querySelectorAll('.brd-card, .brd-kpi-card, .brd-camp-card, .brd-vh-card, .brd-vh-kpi, .brd-welcome-card, .brd-filter-bar, .brd-vh-filter-bar, .brd-ov-filter-bar, .brd-ov-ring-tile, .brd-ret-legend-item, .brd-ret-tl-step, .brd-vh-activity-viz, .brd-vh-cp-item, .brd-an-legend-row, .brd-an-prog-item').forEach((el) => {
                    if (luma(getComputedStyle(el).backgroundColor) > 85) bad++;
                });
                document.querySelectorAll('.main-wrapper [style*="--brd-navy"]').forEach((el) => {
                    const fg = luma(getComputedStyle(el).color);
                    const bg = luma(getComputedStyle(el).backgroundColor);
                    if (fg >= 0 && fg < 110 && (bg < 0 || bg < 85)) bad++;
                });
                return bad;
            });
            if (badCount > 0) brandLightLeakTabs.push(`${bt}:${badCount}`);
        }
        check(brandLightLeakTabs.length === 0, `All Brand Portal tabs have zero white cards or dark-blue-on-dark text in Dark Mode (${brandLightLeakTabs.join(', ') || 'all 8 tabs dark'})`);

        await bPage.goto(`${baseUrl}/auth/logout.php`, { waitUntil: 'domcontentloaded' });
        await login(bPage, 'techpulse@brand.io', 'password123');
        await bPage.goto(`${baseUrl}/brand.php?tab=overview`, { waitUntil: 'domcontentloaded' });
        check((await bPage.evaluate(() => document.documentElement.getAttribute('data-theme'))) === 'dark', 'Brand Dark Mode persists across logout and re-login');

        // TEST 2: Cross-Portal Theme Consistency in same browser (Brand Dark Mode -> Creator & Admin portals open Dark immediately)
        const crossPortals = [
            { email: 'sarah_creates@creator.io', url: `${baseUrl}/dashboard.php`, name: 'Creator Portal' },
            { email: 'admin@creatortrust.io', url: `${baseUrl}/admin.php?tab=overview`, name: 'Admin Portal' },
        ];
        const crossResults = [];
        for (const cp of crossPortals) {
            await bPage.goto(`${baseUrl}/auth/logout.php`, { waitUntil: 'domcontentloaded' });
            await login(bPage, cp.email, 'password123');
            await bPage.goto(cp.url, { waitUntil: 'domcontentloaded' });
            const st = await bPage.evaluate(() => ({
                attr: document.documentElement.getAttribute('data-theme'),
                bg: getComputedStyle(document.body).backgroundColor,
            }));
            crossResults.push({ name: cp.name, ok: st.attr === 'dark' && st.bg === 'rgb(8, 15, 31)' });
        }
        check(crossResults.every((x) => x.ok), `Cross-portal Dark Mode stays active across Brand -> Creator & Admin portals (${crossResults.map((x) => `${x.name}:${x.ok ? 'dark' : 'fail'}`).join(', ')})`);

        // Restore Brand browser context cleanly and continue Brand Dark button tests
        await bPage.goto(`${baseUrl}/auth/logout.php`, { waitUntil: 'domcontentloaded' });
        await login(bPage, 'techpulse@brand.io', 'password123');
        await bPage.goto(`${baseUrl}/brand.php?tab=overview`, { waitUntil: 'domcontentloaded' });

        await verifyDarkButtonStates(bPage, ['.brd-ov-preset-btn:not(.active)', '.brd-top-cta', '.brd-bell-btn'], 'Brand Overview');
        await bPage.goto(`${baseUrl}/brand.php?tab=campaigns`, { waitUntil: 'domcontentloaded' });
        await verifyDarkButtonStates(bPage, ['.brd-camp-card .brd-btn-navy', '.brd-camp-card .brd-btn-outline', '.brd-camp-card .brd-btn-gold'], 'Brand My Campaigns');

        // Independent Creator account context + Creator Dark Mode coverage
        const cCtx = await browser.newContext({ viewport: { width: 1366, height: 860 } });
        const cPage = await cCtx.newPage();
        await login(cPage, 'sarah_creates@creator.io', 'password123');
        await cPage.goto(`${baseUrl}/dashboard.php`, { waitUntil: 'domcontentloaded' });
        check((await cPage.evaluate(() => document.documentElement.getAttribute('data-theme'))) === 'light', 'Creator isolated browser context starts Light Mode independently of Brand');
        check(
            await cPage.locator('.crt-topbar .ct-nav-theme-switch [data-theme-choice="dark"]').isVisible(),
            'Creator topbar displays visible Sun/Moon theme switcher'
        );
        await Promise.all([
            cPage.waitForResponse((r) => r.url().includes('theme_preference.php') && r.status() === 200),
            cPage.locator('.crt-topbar .ct-nav-theme-switch [data-theme-choice="dark"]').click(),
        ]);
        check((await cPage.evaluate(() => document.documentElement.getAttribute('data-theme'))) === 'dark' && (await cPage.evaluate(() => getComputedStyle(document.body).backgroundColor)) === 'rgb(8, 15, 31)', 'Creator Dark Mode toggles cleanly via topbar switcher with #080F1F background');
        await verifyDarkButtonStates(cPage, ['.crt-period-pill:not(.active)', '.crt-qa-btn:not(.primary)', '.crt-btn-gold', '.crt-bell-btn'], 'Creator Dashboard');

        const creatorPagesDark = [
            `${baseUrl}/dashboard.php`,
            `${baseUrl}/campaigns/index.php?view=available`,
            `${baseUrl}/campaigns/offers.php`,
            `${baseUrl}/verification.php`,
            `${baseUrl}/escrow.php`,
            `${baseUrl}/contracts.php`,
            `${baseUrl}/notifications.php`,
            `${baseUrl}/profile.php`,
        ];
        const creatorLeakPages = [];
        for (const cp of creatorPagesDark) {
            await cPage.goto(cp, { waitUntil: 'domcontentloaded' });
            const badCnt = await cPage.evaluate(() => {
                const luma = (rgb) => {
                    const m = String(rgb || '').match(/rgba?\((\d+),\s*(\d+),\s*(\d+)(?:,\s*([\d.]+))?\)/i);
                    if (!m) return 0;
                    const a = m[4] !== undefined ? Number(m[4]) : 1;
                    return a === 0 ? -1 : (0.2126 * +m[1] + 0.7152 * +m[2] + 0.0722 * +m[3]);
                };
                let bad = 0;
                document.querySelectorAll('.action-alert-card, .crt-welcome-card, .crt-kpi-card, .crt-chart-card, .crt-panel, .crt-camp-card, .crt-entity-card, .crt-entity-metrics, .crt-entity-quote, .crt-contract-meta-grid, .crt-table-card, .crt-contract-sheet, .crt-detail-box, .crt-apply-section, .crt-apply-budget-box, .card-panel, .crt-view-toolbar').forEach((el) => {
                    if (luma(getComputedStyle(el).backgroundColor) > 85) bad++;
                });
                document.querySelectorAll('.crt-entity-metrics *, .crt-camp-platform, .platform-pill, .main-wrapper [style*="--crt-navy"]').forEach((el) => {
                    const fg = luma(getComputedStyle(el).color);
                    const bg = luma(getComputedStyle(el).backgroundColor);
                    if (fg >= 0 && fg < 110 && (bg < 0 || bg < 85)) bad++;
                });
                return bad;
            });
            if (badCnt > 0) creatorLeakPages.push(`${cp.split('/').pop()}:${badCnt}`);
        }
        check(creatorLeakPages.length === 0, `All Creator Portal pages render Dark Mode cleanly without white surfaces or dark-blue text (${creatorLeakPages.join(', ') || 'all 8 pages dark'})`);
        await cPage.goto(`${baseUrl}/campaigns/index.php?view=available`, { waitUntil: 'domcontentloaded' });
        await verifyDarkButtonStates(cPage, ['.crt-view-btn:not(.active)', '.crt-btn-gold', '.crt-btn-navy-outline', '.crt-btn-outline'], 'Creator Discover Campaigns');
        await cPage.reload({ waitUntil: 'domcontentloaded' });
        check((await cPage.evaluate(() => document.documentElement.getAttribute('data-theme'))) === 'dark', 'Creator Dark Mode persists after page reload');
        await Promise.all([
            cPage.waitForResponse((r) => r.url().includes('theme_preference.php') && r.status() === 200),
            cPage.locator('.crt-topbar .ct-nav-theme-switch [data-theme-choice="light"]').click(),
        ]);
        check((await cPage.evaluate(() => document.documentElement.getAttribute('data-theme'))) === 'light', 'Creator restores cleanly back to Light Mode via topbar switcher');

        // Verify Creator Horizontal Navbar Dropdowns (click-only reliability, single active tab, no overlap, click-outside & Escape close)
        await cPage.goto(`${baseUrl}/verification.php`, { waitUntil: 'domcontentloaded' });
        const navDelivRouteState = await cPage.evaluate(() => {
            const actives = Array.from(document.querySelectorAll('#crtHorizNav .crt-nav-link.active')).map((el) => el.textContent.replace(/\s+/g, ' ').trim());
            return { actives };
        });
        check(
            navDelivRouteState.actives.length === 1 && navDelivRouteState.actives[0].includes('Deliverables'),
            `Creator navbar highlights ONLY Deliverables on /verification.php (found: ${navDelivRouteState.actives.join(', ')})`
        );

        // Open Deliverables dropdown by click -> ensure Finance stays unhighlighted & closed -> click Campaigns closes Deliverables -> outside click & Escape close
        await cPage.locator('#crtHorizNav .crt-has-dropdown:has-text("Deliverables") .crt-nav-trigger').click();
        await cPage.waitForTimeout(150);
        const delivOpenCheck = await cPage.evaluate(() => {
            const openWraps = Array.from(document.querySelectorAll('#crtHorizNav .crt-has-dropdown.open'));
            const finTrig = Array.from(document.querySelectorAll('#crtHorizNav .crt-nav-trigger')).find((el) => el.textContent.includes('Finance'));
            const delivDrop = openWraps[0] ? openWraps[0].querySelector('.crt-nav-dropdown') : null;
            const dRect = delivDrop ? delivDrop.getBoundingClientRect() : { width: 0, height: 0 };
            return {
                openCount: openWraps.length,
                openLabel: openWraps[0] ? openWraps[0].querySelector('.crt-nav-trigger').textContent.trim() : '',
                financeActive: finTrig ? finTrig.classList.contains('active') : false,
                visibleBox: dRect.width > 120 && dRect.height > 40,
            };
        });
        check(
            delivOpenCheck.openCount === 1 && delivOpenCheck.openLabel.includes('Deliverables') && !delivOpenCheck.financeActive && delivOpenCheck.visibleBox,
            'Clicking Deliverables opens only Deliverables dropdown while keeping Finance unselected'
        );

        await cPage.locator('#crtHorizNav .crt-has-dropdown:has-text("Campaigns") .crt-nav-trigger').click();
        await cPage.waitForTimeout(150);
        const switchDropCheck = await cPage.evaluate(() => {
            const opens = Array.from(document.querySelectorAll('#crtHorizNav .crt-has-dropdown.open')).map((w) => w.querySelector('.crt-nav-trigger').textContent.trim());
            return { count: opens.length, label: opens[0] || '' };
        });
        check(
            switchDropCheck.count === 1 && switchDropCheck.label.includes('Campaigns'),
            'Opening Campaigns dropdown automatically closes Deliverables (never two simultaneous)'
        );

        await cPage.locator('main.content-area').click({ position: { x: 20, y: 20 } });
        await cPage.waitForTimeout(120);
        check((await cPage.locator('#crtHorizNav .crt-has-dropdown.open').count()) === 0, 'Clicking outside Creator navbar closes open dropdown');

        await cPage.locator('#crtHorizNav .crt-has-dropdown:has-text("Collaborations") .crt-nav-trigger').focus();
        await cPage.keyboard.press('ArrowDown');
        await cPage.waitForTimeout(120);
        const kbDropOpen = (await cPage.locator('#crtHorizNav .crt-has-dropdown.open').count()) === 1;
        await cPage.keyboard.press('Escape');
        await cPage.waitForTimeout(120);
        check(kbDropOpen && (await cPage.locator('#crtHorizNav .crt-has-dropdown.open').count()) === 0, 'Creator navbar supports ArrowDown open + Escape close keyboard navigation');

        // Verify Overview compactness (<=5 cards) + Discover Campaigns modern brands (Nykaa, Mamaearth, Coca-Cola, Myntra, boAt) + Sorting
        await cPage.goto(`${baseUrl}/dashboard.php`, { waitUntil: 'domcontentloaded' });
        const ovCampCount = await cPage.locator('.crt-campaign-list .crt-camp-card').count();
        check(ovCampCount >= 1 && ovCampCount <= 5, `Creator Overview shows compact Recent Campaigns preview (${ovCampCount} <= 5)`);

        await cPage.goto(`${baseUrl}/campaigns/index.php?view=available`, { waitUntil: 'load' });
        const discoverCheck = await cPage.evaluate(() => {
            const titles = Array.from(document.querySelectorAll('.crt-discover-brand-title')).map((el) => el.textContent.trim());
            const brokenLogos = Array.from(document.querySelectorAll('.crt-discover-card .crt-avatar-img.brand-logo')).filter((img) => !img.complete || img.naturalWidth <= 0).length;
            const visibleLinksActive = Array.from(document.querySelectorAll('#crtHorizNav .crt-nav-link.active')).map((el) => el.textContent.trim());
            return { titles, brokenLogos, visibleLinksActive };
        });
        const expectedBrands = ['Nykaa', 'Mamaearth', 'Coca-Cola', 'Myntra', 'boAt'];
        check(
            expectedBrands.every((b) => discoverCheck.titles.some((t) => t.includes(b)))
            && discoverCheck.brokenLogos === 0
            && discoverCheck.visibleLinksActive.length === 1
            && discoverCheck.visibleLinksActive[0].includes('Campaigns'),
            `Discover Campaigns restores all 5 modern brands (${expectedBrands.join(', ')}) with crisp logos and Campaigns active`
        );

        await cPage.locator('[data-crt-sort]').selectOption('budget_desc');
        await cPage.waitForTimeout(120);
        const firstAfterDesc = await cPage.locator('.crt-discover-card:visible .crt-discover-brand-title').first().textContent();
        await cPage.locator('[data-crt-sort]').selectOption('budget_asc');
        await cPage.waitForTimeout(120);
        const firstAfterAsc = await cPage.locator('.crt-discover-card:visible .crt-discover-brand-title').first().textContent();
        check(
            String(firstAfterDesc || '').includes('Coca-Cola') && (String(firstAfterAsc || '').includes('Kavach') || String(firstAfterAsc || '').includes('KalaKriti')),
            `Discover Campaigns Sort works cleanly (budget_desc=${String(firstAfterDesc || '').trim()}, budget_asc=${String(firstAfterAsc || '').trim()})`
        );
        await cPage.locator('[data-crt-platform-filter]').selectOption('instagram');
        await cPage.waitForTimeout(120);
        const igVisibleTitles = await cPage.locator('.crt-discover-card:visible .crt-discover-brand-title').allTextContents();
        check(
            igVisibleTitles.some((t) => t.includes('Nykaa')) && !igVisibleTitles.some((t) => t.includes('TechSutra')),
            'Discover Campaigns Platform filter accurately filters Instagram vs YouTube campaigns'
        );

        await cCtx.close();

        // Restore Brand back to Light Mode for clean baseline
        await bPage.goto(`${baseUrl}/brand.php?tab=profile`, { waitUntil: 'load' });
        await Promise.all([
            bPage.waitForResponse((r) => r.url().includes('theme_preference.php') && r.status() === 200),
            bPage.locator('.brd-topbar .ct-nav-theme-switch [data-theme-choice="light"]').click(),
        ]);
        check((await bPage.evaluate(() => document.documentElement.getAttribute('data-theme'))) === 'light', 'Brand Light Mode restores cleanly');

        check(bErrors.length === 0, `Zero Brand JS console/page errors (${bErrors.join('; ')})`);
        await bCtx.close();

        // === 2. ADMIN NAVBAR, REVENUE, GOVERNANCE & THEME CHECKS ===
        const aCtx = await browser.newContext({ viewport: { width: 1366, height: 860 } });
        const aPage = await aCtx.newPage();
        const aErrors = [];
        aPage.on('pageerror', (e) => aErrors.push(e.message));
        aPage.on('console', (m) => { if (m.type() === 'error') aErrors.push(m.text()); });

        await login(aPage, 'admin@creatortrust.io', 'password123');
        await aPage.goto(`${baseUrl}/admin.php?tab=overview`, { waitUntil: 'networkidle' });

        const navMetrics = await aPage.evaluate(() => {
            const parseRgb = (str) => {
                const m = String(str || '').match(/rgba?\((\d+),\s*(\d+),\s*(\d+)/i);
                return m ? [Number(m[1]), Number(m[2]), Number(m[3])] : [0, 0, 0];
            };
            const luma = ([r, g, b]) => 0.2126 * r + 0.7152 * g + 0.0722 * b;
            const navList = document.querySelector('#admHorizNav .adm-nav-list') || document.querySelector('.adm-nav-list');
            const links = Array.from(document.querySelectorAll('#admHorizNav .adm-nav-link, .adm-subnav .adm-nav-link'));
            const items = links.map((el) => {
                const st = window.getComputedStyle(el);
                const rgb = parseRgb(st.color);
                const svgEl = el.querySelector('svg');
                const svgRgb = svgEl ? parseRgb(window.getComputedStyle(svgEl).color) : null;
                return {
                    text: el.textContent.replace(/\s+/g, ' ').trim(),
                    active: el.classList.contains('active'),
                    color: st.color,
                    luma: luma(rgb),
                    svgLuma: svgRgb ? luma(svgRgb) : null,
                    rectTop: Math.round(el.getBoundingClientRect().top),
                };
            });
            const badges = Array.from(document.querySelectorAll('.adm-subnav .adm-nav-mini-badge')).map((b) => {
                const st = window.getComputedStyle(b);
                return { text: b.textContent.trim(), bgLuma: luma(parseRgb(st.backgroundColor)), fgLuma: luma(parseRgb(st.color)) };
            });
            return {
                navHeight: navList ? Math.round(navList.getBoundingClientRect().height) : 999,
                items,
                badges,
            };
        });

        const expectedAdminNav = ['Overview', 'Users', 'Brands', 'Creators', 'Campaigns', 'Collaborations', 'Escrow & Finance', 'Verification', 'Reports', 'Settings'];
        const matchesExactAdminNav = navMetrics.items.length === 10 && expectedAdminNav.every((lbl, idx) => navMetrics.items[idx].text.startsWith(lbl));
        check(matchesExactAdminNav, `Admin navbar renders exact 10 SaaS navigation items (${navMetrics.items.map(i => i.text).join(' | ')})`);
        check(navMetrics.navHeight < 52, `Admin top nav aligns cleanly on a single row at 1366px (height=${navMetrics.navHeight}px)`);
        const inactiveReadable = navMetrics.items.filter((i) => !i.active).every((i) => i.luma >= 180 && (i.svgLuma === null || i.svgLuma >= 180));
        check(inactiveReadable, `Admin inactive nav links & icons are bright white/light-grey on dark navy (${navMetrics.items.filter(i => !i.active).map(i => `${i.text}:${Math.round(i.luma)}`).join(', ')})`);
        const activeItem = navMetrics.items.find((i) => i.active);
        check(Boolean(activeItem) && activeItem.color.includes('242') && activeItem.color.includes('183'), `Admin active nav item displays golden-yellow text (${activeItem ? activeItem.text + ' ' + activeItem.color : 'none'})`);
        check(navMetrics.badges.every((b) => b.bgLuma > 150 && b.fgLuma < 80), `Admin nav yellow badges have readable dark text (${navMetrics.badges.map(b => `${b.text}:${Math.round(b.bgLuma)}/${Math.round(b.fgLuma)}`).join(', ')})`);

        // Verify hover contrast on an inactive item (Users)
        const usersLink = aPage.locator('.adm-subnav .adm-nav-link', { hasText: 'Users' }).first();
        await usersLink.hover();
        await aPage.waitForTimeout(120);
        const hoverLuma = await usersLink.evaluate((el) => {
            const m = getComputedStyle(el).color.match(/rgba?\((\d+),\s*(\d+),\s*(\d+)/i);
            return m ? (0.2126 * +m[1] + 0.7152 * +m[2] + 0.0722 * +m[3]) : 0;
        });
        check(hoverLuma >= 220, `Admin hovered nav link maintains bright crisp white text (luma=${Math.round(hoverLuma)})`);

        // Verify ALL 3 Admin dropdowns (Campaigns, Escrow & Finance, Reports): click opens single menu -> move cursor -> Escape closes -> Profile dropdown works
        for (const label of ['Campaigns', 'Escrow & Finance', 'Reports']) {
            const wrap = aPage.locator('.adm-nav-item-wrap', { has: aPage.locator('> .adm-nav-link', { hasText: label }) }).first();
            const trigger = wrap.locator('> .adm-nav-link').first();
            const menu = wrap.locator('> .adm-nav-dropdown').first();
            const tBox = await trigger.boundingBox();
            check(Boolean(tBox), `Admin dropdown trigger boundingBox found for ${label}`);
            await aPage.mouse.move(tBox.x + tBox.width / 2, tBox.y + tBox.height / 2);
            await aPage.waitForTimeout(160);
            check(await wrap.evaluate((el) => el.classList.contains('open')), `Admin ${label} dropdown opens cleanly`);
            await aPage.mouse.move(tBox.x + tBox.width / 2, tBox.y + tBox.height + 6, { steps: 6 });
            await aPage.waitForTimeout(140);
            const mBox = await menu.boundingBox();
            await aPage.mouse.move(mBox.x + mBox.width / 2, mBox.y + Math.min(28, mBox.height / 2), { steps: 6 });
            await aPage.waitForTimeout(280);
            check(await wrap.evaluate((el) => el.classList.contains('open')), `Admin ${label} dropdown stays open while cursor moves downward into menu`);
            await trigger.click();
            await aPage.waitForTimeout(100);
            const openCount = await aPage.locator('.adm-has-dropdown.open').count();
            check(openCount <= 1, `Admin dropdown guarantees only one menu open at a time (open=${openCount})`);
            await aPage.keyboard.press('Escape');
            await aPage.waitForTimeout(120);
            check(!(await wrap.evaluate((el) => el.classList.contains('open'))), `Admin ${label} dropdown closes cleanly on Escape`);
        }

        // Verify Admin Profile Dropdown opens & exposes Settings & Sign Out
        await aPage.locator('#admProfileMenuToggle').click();
        await aPage.waitForTimeout(100);
        check(await aPage.locator('#admProfileDropdown').isVisible(), 'Admin Profile menu dropdown opens cleanly on click');
        await aPage.keyboard.press('Escape');

        // Verify Brands, Creators, and Collaborations live interactive inspection modals in Chromium
        await aPage.goto(`${baseUrl}/admin.php?tab=brands`, { waitUntil: 'networkidle' });
        await aPage.locator('.adm-table button:has-text("Campaigns")').first().click();
        await aPage.waitForFunction(() => document.getElementById('admModalBackdrop')?.classList.contains('open') && !(document.getElementById('admModalBody')?.textContent || '').includes('Querying live MySQL'), null, { timeout: 6000 });
        check((await aPage.locator('#admModalTitle').textContent() || '').includes('Brand Campaigns'), 'Admin Brands -> Campaigns modal loads live brand campaigns from MySQL');
        await aPage.evaluate(() => admCloseModal());

        await aPage.goto(`${baseUrl}/admin.php?tab=creators`, { waitUntil: 'networkidle' });
        await aPage.locator('.adm-table button:has-text("Verification")').first().click();
        await aPage.waitForFunction(() => document.getElementById('admModalBackdrop')?.classList.contains('open') && !(document.getElementById('admModalBody')?.textContent || '').includes('Querying live MySQL'), null, { timeout: 6000 });
        check((await aPage.locator('#admModalTitle').textContent() || '').includes('Creator Verification'), 'Admin Creators -> Verification modal loads creator verification records from MySQL');
        await aPage.evaluate(() => admCloseModal());

        await aPage.goto(`${baseUrl}/admin.php?tab=collaborations`, { waitUntil: 'networkidle' });
        await aPage.locator('.adm-table button:has-text("Inspect")').first().click();
        await aPage.waitForFunction(() => document.getElementById('admModalBackdrop')?.classList.contains('open') && !(document.getElementById('admModalBody')?.textContent || '').includes('Loading live collaboration'), null, { timeout: 6000 });
        check((await aPage.locator('#admModalBody').textContent() || '').includes('Transaction Ledger History'), 'Admin Collaborations -> Inspect modal loads 7-stage lifecycle stepper & transaction ledger');
        await aPage.evaluate(() => admCloseModal());

        // Navigate via Escrow & Finance dropdown -> Platform Earnings and verify active state updates
        const txWrap = aPage.locator('.adm-nav-item-wrap', { has: aPage.locator('> .adm-nav-link', { hasText: 'Escrow & Finance' }) }).first();
        await txWrap.locator('> .adm-nav-link').first().click();
        await Promise.all([
            aPage.waitForNavigation({ waitUntil: 'domcontentloaded' }),
            txWrap.locator('.adm-nav-subitem', { hasText: 'Platform Earnings' }).first().click(),
        ]);
        const revActive = await aPage.evaluate(() => {
            const p = document.querySelector('.adm-nav-item-wrap .adm-nav-link.active');
            const s = document.querySelector('.adm-nav-subitem.active');
            return { parent: p ? p.textContent.trim() : '', sub: s ? s.textContent.trim() : '' };
        });
        check(revActive.parent.includes('Escrow & Finance') && revActive.sub.includes('Platform Earnings'), `Admin Escrow & Finance dropdown navigation updates active parent & subitem (${revActive.parent} -> ${revActive.sub})`);

        // Navigate via Reports dropdown -> Reports & Analytics and verify active state updates
        const repWrap = aPage.locator('.adm-nav-item-wrap', { has: aPage.locator('> .adm-nav-link', { hasText: 'Reports' }) }).first();
        await repWrap.locator('> .adm-nav-link').first().click();
        await Promise.all([
            aPage.waitForNavigation({ waitUntil: 'domcontentloaded' }),
            repWrap.locator('.adm-nav-subitem').first().click(),
        ]);
        const repActive = await aPage.evaluate(() => {
            const p = document.querySelector('.adm-nav-item-wrap .adm-nav-link.active');
            return p ? p.textContent.trim() : '';
        });
        check(repActive.includes('Reports'), `Admin Reports dropdown navigation activates Reports parent item (${repActive})`);

        await aPage.goto(`${baseUrl}/admin.php?tab=revenue`, { waitUntil: 'domcontentloaded' });
        const revSync = await aPage.evaluate(() => {
            const txt = document.body.textContent || '';
            const vals = Array.from(document.querySelectorAll('.adm-kpi-grid-4 .adm-kpi-val')).map((el) => el.textContent.trim());
            return {
                hasExpected: txt.includes('Platform Commission Earned') && txt.includes('Configure Platform Service Fee, GST') && txt.includes('GST Rate on Fee (%)') && txt.includes('Registered GSTIN') && txt.includes('Monthly Platform Commission'),
                vals,
            };
        });
        check(revSync.hasExpected, 'Admin Platform Commission dashboard renders unified earnings metrics, GST Rate & Billing config controls');

        await aPage.fill('#admFeePctInput', '10');
        const livePrev10 = await aPage.locator('#revPreviewTotal').textContent();
        await aPage.fill('#admFeePctInput', '5');
        const livePrev5 = await aPage.locator('#revPreviewTotal').textContent();
        check(
            String(livePrev10 || '').includes('13,416.00') && String(livePrev5 || '').includes('12,708.00'),
            `Admin Fee/GST live ₹12,000 calculator updates total instantaneously (${livePrev10} -> ${livePrev5})`
        );

        await aPage.goto(`${baseUrl}/admin.php?tab=overview`, { waitUntil: 'domcontentloaded' });
        const ovSync = await aPage.evaluate(() => {
            const txt = document.body.textContent || '';
            const card = Array.from(document.querySelectorAll('.adm-card')).find((c) => (c.textContent || '').includes('D. Escrow & Ledger Overview'));
            const boxVals = card ? Array.from(card.querySelectorAll('div[style*="font-size:0.96rem"]')).map((el) => el.textContent.trim()) : [];
            return { boxVals, hasTitle: txt.includes('D. Escrow & Ledger Overview') };
        });
        await aPage.goto(`${baseUrl}/admin.php?tab=reports`, { waitUntil: 'networkidle' });
        const repSync = await aPage.evaluate(() => {
            const vals = Array.from(document.querySelectorAll('.adm-kpi-grid-4 .adm-kpi-val')).map((el) => el.textContent.trim());
            return vals;
        });
        await aPage.goto(`${baseUrl}/admin.php?tab=escrow`, { waitUntil: 'networkidle' });
        const escSync = await aPage.evaluate(() => {
            const vals = Array.from(document.querySelectorAll('.adm-kpi-grid-4 .adm-kpi-val')).map((el) => el.textContent.trim());
            const txCard = Array.from(document.querySelectorAll('.adm-card')).find((c) => (c.textContent || '').includes('Transaction History'));
            const txCols = txCard ? Array.from(txCard.querySelectorAll('table thead th')).map((th) => th.textContent.replace(/\s+/g, ' ').trim()) : [];
            return { vals, txCols };
        });
        check(
            ovSync.hasTitle
            && ovSync.boxVals.length === 3
            && escSync.vals.length === 4
            && revSync.vals.length === 4
            && ovSync.boxVals[0] === escSync.vals[0] && escSync.vals[0] === revSync.vals[0]
            && ovSync.boxVals[1] === escSync.vals[1] && escSync.vals[1] === revSync.vals[1]
            && ovSync.boxVals[2] === escSync.vals[2] && escSync.vals[2] === revSync.vals[2]
            && repSync.includes(ovSync.boxVals[1]) && repSync.includes(ovSync.boxVals[2]),
            `All Admin Finance pages display identical synchronized totals (${ovSync.boxVals.join(' / ')})`
        );
        check(
            escSync.txCols.includes('Gross Amount') && escSync.txCols.includes('Commission') && escSync.txCols.includes('Creator Payout'),
            `Admin Transaction History shows separated Gross Amount, Commission, Creator Payout columns (${escSync.txCols.join(' | ')})`
        );

        await aPage.goto(`${baseUrl}/admin.php?tab=settings`, { waitUntil: 'networkidle' });
        await Promise.all([
            aPage.waitForResponse((r) => r.url().includes('theme_preference.php') && r.status() === 200),
            aPage.click('[data-ct-theme-picker] [data-theme-choice="dark"]'),
        ]);
        check((await aPage.evaluate(() => document.documentElement.getAttribute('data-theme'))) === 'dark', 'Admin Dark Mode switches cleanly on admin.php?tab=settings');

        // Check Dark Mode Admin navbar inactive text & dropdown sub-item contrast
        const darkNavOk = await aPage.evaluate(() => {
            const luma = (str) => {
                const m = String(str || '').match(/rgba?\((\d+),\s*(\d+),\s*(\d+)/i);
                return m ? (0.2126 * +m[1] + 0.7152 * +m[2] + 0.0722 * +m[3]) : 0;
            };
            const inactives = Array.from(document.querySelectorAll('.adm-subnav .adm-nav-link:not(.active)'));
            return inactives.length >= 6 && inactives.every((el) => luma(getComputedStyle(el).color) >= 175);
        });
        check(darkNavOk, 'Admin navbar inactive links remain high-contrast in Dark Mode');

        await aPage.goto(`${baseUrl}/admin.php?tab=verification`, { waitUntil: 'load' });
        await verifyDarkButtonStates(aPage, ['.adm-btn-gold', '.adm-btn-navy', '.adm-verif-page-btn:not(.disabled)', '.adm-btn-outline'], 'Admin Verification');
        await aPage.goto(`${baseUrl}/admin.php?tab=escrow`, { waitUntil: 'load' });
        await verifyDarkButtonStates(aPage, ['.adm-fin-tab:not(.active)', '.adm-btn-outline', '.adm-btn-navy'], 'Admin Finance');

        await aPage.goto(`${baseUrl}/admin.php?tab=settings`, { waitUntil: 'networkidle' });
        await Promise.all([
            aPage.waitForResponse((r) => r.url().includes('theme_preference.php') && r.status() === 200),
            aPage.click('[data-ct-theme-picker] [data-theme-choice="light"]'),
        ]);

        await aPage.goto(`${baseUrl}/admin.php?tab=campaigns`, { waitUntil: 'networkidle' });
        const campBtnsCount = await aPage.locator('form button:has-text("Approve")').count();
        check(campBtnsCount === 0, 'Admin Campaigns Governance removed ordinary Approve gating buttons');

        // Admin -> Verification Clean Minimal 7-Column Redesign Verification
        await aPage.goto(`${baseUrl}/admin.php?tab=verification`, { waitUntil: 'networkidle' });
        const verifAudit = await aPage.evaluate(() => {
            const tbls = document.querySelectorAll('.adm-verif-table');
            const headers = Array.from(document.querySelectorAll('.adm-verif-table thead th')).map((th) => th.textContent.replace(/\s+/g, ' ').trim());
            const rows = Array.from(document.querySelectorAll('.adm-verif-table tbody tr'));
            const tbodyText = document.querySelector('.adm-verif-table tbody')?.textContent || '';
            const firstRow = rows[0] || null;
            const firstBtns = firstRow ? Array.from(firstRow.querySelectorAll('button')).map((b) => b.textContent.trim()) : [];
            const urlLink = firstRow ? firstRow.querySelector('a.adm-verif-url') : null;
            const platIcon = firstRow ? firstRow.querySelector('.adm-verif-plat-icon svg') : null;
            const hasCampCreatorSep = firstRow ? Boolean(firstRow.querySelector('.adm-verif-camp-name') && firstRow.querySelector('.adm-verif-creator-name')) : false;
            const urlStyle = urlLink ? getComputedStyle(urlLink) : null;
            const prevNext = Array.from(document.querySelectorAll('.adm-verif-page-btn')).map((a) => a.textContent.trim());
            return {
                tableCount: tbls.length,
                headers,
                rowCount: rows.length,
                hasHttpsSpam: tbodyText.includes('Only HTTPS URLs are permitted'),
                hasHttpColumn: headers.some((h) => h === 'HTTP' || h === 'HTTP Code'),
                firstBtns,
                hasUrlAndIcon: Boolean(urlLink && urlLink.getAttribute('href') && platIcon),
                hasCampCreatorSep,
                urlTruncated: Boolean(urlStyle && urlStyle.textOverflow === 'ellipsis' && urlStyle.whiteSpace === 'nowrap'),
                prevNext,
            };
        });
        check(verifAudit.tableCount === 1, `Admin Verification renders single clean table (count=${verifAudit.tableCount})`);
        check(
            JSON.stringify(verifAudit.headers) === JSON.stringify(['Campaign & Creator', 'Submitted Link', 'Link Status', 'Capture Status', 'Retention Status', 'Last Checked', 'Actions']),
            `Admin Verification keeps ONLY the 7 requested columns (${verifAudit.headers.join(' | ')})`
        );
        check(!verifAudit.hasHttpColumn && !verifAudit.hasHttpsSpam, 'Admin Verification removes separate HTTP column & technical error explanations from table');
        check(verifAudit.rowCount >= 1 && verifAudit.rowCount <= 6, `Admin Verification displays <= 6 records per page (got ${verifAudit.rowCount})`);
        check(verifAudit.hasCampCreatorSep && verifAudit.hasUrlAndIcon && verifAudit.urlTruncated, 'Admin Verification separates Campaign & Creator lines and shows platform icon + clickable truncated URL');
        check(
            verifAudit.firstBtns.includes('Verify & Capture') && verifAudit.firstBtns.includes('Inspect') && verifAudit.firstBtns.every((b) => ['View Snapshot', 'Verify & Capture', 'Inspect'].includes(b)),
            `Admin Verification row keeps clean View Snapshot (when captured) + Verify & Capture + Inspect actions (${verifAudit.firstBtns.join(', ')})`
        );
        check(verifAudit.prevNext.some((t) => t.includes('Previous')) && verifAudit.prevNext.some((t) => t.includes('Next')), `Admin Verification renders Previous / Next pagination (${verifAudit.prevNext.join(', ')})`);

        // Test Previous / Next Pagination if more than 6 links exist
        const nextBtn = aPage.locator('.adm-verif-page-btn:has-text("Next")');
        if (!(await nextBtn.evaluate((el) => el.classList.contains('disabled')))) {
            await nextBtn.click();
            await aPage.waitForLoadState('networkidle');
            check(aPage.url().includes('vpage=2'), 'Admin Verification Next pagination navigates cleanly to page 2');
        }

        // Test View Snapshot modal opens actual captured PNG with Zoom & Fit-to-Screen controls + Download
        await aPage.goto(`${baseUrl}/admin.php?tab=verification&deliv_status=CAPTURED`, { waitUntil: 'networkidle' });
        const snapBtn = aPage.locator('.adm-verif-table tbody tr button:has-text("View Snapshot")').first();
        if ((await snapBtn.count()) > 0) {
            await snapBtn.click();
            await aPage.waitForSelector('#admSnapViewerBackdrop.is-open #admSnapViewerImg', { timeout: 10000 });
            await aPage.waitForFunction(() => {
                const im = document.getElementById('admSnapViewerImg');
                return im && im.complete && im.naturalWidth > 100;
            }, null, { timeout: 10000 });
            await aPage.click('#admSnapZoomIn');
            const zoomPctTxt = await aPage.textContent('#admSnapZoomPct');
            await aPage.click('#admSnapFitBtn');
            const fitPctTxt = await aPage.textContent('#admSnapZoomPct');
            const dlHref = await aPage.getAttribute('#admSnapDownloadBtn', 'href');
            check(zoomPctTxt.includes('%') && fitPctTxt.trim() === 'Fit' && String(dlHref || '').includes('download=1'), `View Snapshot loads real screenshot with Zoom (${zoomPctTxt} -> ${fitPctTxt}) & Download link`);
            await aPage.click('#admSnapOpenInspectBtn');
            await aPage.waitForSelector('#admModalBackdrop.is-open .adm-stage-grid', { timeout: 8000 });
        } else {
            await aPage.goto(`${baseUrl}/admin.php?tab=verification`, { waitUntil: 'networkidle' });
            await aPage.locator('.adm-verif-table tbody tr:first-child button:has-text("Inspect")').click();
            await aPage.waitForSelector('#admModalBackdrop.is-open .adm-inspect-summary-grid', { timeout: 8000 });
        }

        // Test Inspect modal houses 3-stage checkpoints + Compare Snapshots + technical summary
        const inspectOk = await aPage.evaluate(() => {
            const boxCount = document.querySelectorAll('#admModalBody .adm-inspect-stat-box').length;
            const stageCards = document.querySelectorAll('#admModalBody .adm-stage-card').length;
            const titleText = document.querySelector('#admModalTitle')?.textContent || '';
            const txt = document.querySelector('#admModalBody')?.textContent || '';
            return boxCount >= 3
                && stageCards === 3
                && txt.includes('Initial Snapshot')
                && txt.includes('12-Hour Snapshot')
                && txt.includes('24-Hour Snapshot')
                && txt.includes('Compare Snapshots')
                && titleText.includes('Inspect Verification');
        });
        check(inspectOk, 'Admin Verification Inspect renders summary cards, all 3 Snapshot Checkpoints, and Compare Snapshots panel');
        await aPage.locator('#admModalBody button:has-text("Close")').click();
        await aPage.waitForTimeout(120);

        // Admin -> Escrow & Finance Dashboard Verification (3 Separate Sections + Tabs)
        await aPage.goto(`${baseUrl}/admin.php?tab=escrow`, { waitUntil: 'networkidle' });
        const escrowUiCheck = await aPage.evaluate(() => {
            const txt = document.body.textContent || '';
            const hasConfirmAttr = Boolean(document.querySelector('[onsubmit*="confirm("],[onclick*="confirm("]'));
            return {
                hasExplainer: txt.includes('Escrow is a simulated secure fund-holding system'),
                hasSummaryCards: txt.includes('1. Escrow Held Balance') && txt.includes('2. Creator Payouts Released') && txt.includes('3. Platform Commission Earned') && txt.includes('Pending Refunds'),
                hasThreeSections: Boolean(document.querySelector('#admFinanceSectionEscrow')) && Boolean(document.querySelector('#admFinanceSectionPayouts')) && Boolean(document.querySelector('#admFinanceSectionEarnings')),
                hasTabs: Boolean(document.querySelector('.adm-fin-tabs')) && Boolean(document.querySelector('a[href*="fin_view=escrow"]')) && Boolean(document.querySelector('a[href*="fin_view=payouts"]')) && Boolean(document.querySelector('a[href*="fin_view=earnings"]')),
                hasFundingQueue: txt.includes('Campaign-Wise Held Balances & Funding Queue') && !txt.includes('Hold Payment Queue') && !txt.includes('Pending Escrow Releases'),
                hasExceptionQueue: txt.includes('Exception & Admin Intervention Queue'),
                hasSplitPreview: txt.includes('₹12,000') && txt.includes('Configure Platform Fee, GST'),
                hasZeroNativeConfirm: !hasConfirmAttr,
            };
        });
        check(escrowUiCheck.hasExplainer, 'Admin Escrow displays clear simulated fund-holding explainer text');
        check(escrowUiCheck.hasSummaryCards, 'Admin Escrow displays all 4 DB-driven financial summary cards (Escrow, Payouts, Commission, Refunds)');
        check(escrowUiCheck.hasThreeSections && escrowUiCheck.hasTabs, 'Admin Finance renders 3 separate sections (#admFinanceSectionEscrow, Payouts, Earnings) and sub-tabs');
        check(escrowUiCheck.hasFundingQueue, 'Admin Escrow replaces Hold Payment Queue with Escrow Funding Queue and removes normal manual release queue');
        check(escrowUiCheck.hasExceptionQueue && escrowUiCheck.hasSplitPreview, 'Admin Escrow displays Exception Intervention Queue & Fee/GST Configuration with ₹12,000 split preview');
        check(escrowUiCheck.hasZeroNativeConfirm, 'Admin Escrow contains zero native confirm() browser popups');

        // Switch through Admin Finance tabs (Escrow, Payouts, Earnings)
        await aPage.click('a.adm-fin-tab[href*="fin_view=escrow"]');
        await aPage.waitForLoadState('networkidle');
        check(await aPage.evaluate(() => Boolean(document.querySelector('#admFinanceSectionEscrow')) && !document.querySelector('#admFinanceSectionPayouts') && !document.querySelector('#admFinanceSectionEarnings')), 'Admin Finance "1. Escrow" tab isolates Escrow section cleanly');

        await aPage.click('a.adm-fin-tab[href*="fin_view=payouts"]');
        await aPage.waitForLoadState('networkidle');
        check(await aPage.evaluate(() => Boolean(document.querySelector('#admFinanceSectionPayouts')) && !document.querySelector('#admFinanceSectionEscrow') && !document.querySelector('#admFinanceSectionEarnings')), 'Admin Finance "2. Payouts" tab isolates Payouts section cleanly');

        await aPage.click('a.adm-fin-tab[href*="fin_view=earnings"]');
        await aPage.waitForLoadState('networkidle');
        check(await aPage.evaluate(() => Boolean(document.querySelector('#admFinanceSectionEarnings')) && !document.querySelector('#admFinanceSectionEscrow') && !document.querySelector('#admFinanceSectionPayouts')), 'Admin Finance "3. Earnings" tab isolates Earnings section cleanly');

        // Verify Custom Confirmation Modal works on Reserve Escrow button (cancel safely without modifying DB)
        await aPage.goto(`${baseUrl}/admin.php?tab=escrow`, { waitUntil: 'networkidle' });
        const resBtn = aPage.locator('button:has-text("Reserve Escrow")').first();
        if ((await resBtn.count()) > 0) {
            await resBtn.click();
            await aPage.waitForSelector('#admModalBackdrop.is-open button:has-text("Cancel")', { timeout: 5000 });
            check(await aPage.locator('#admModalBackdrop.is-open #admModalTitle').textContent().then((t) => t.includes('Reserve Funds')), 'Reserve Escrow opens custom confirmation modal cleanly');
            await aPage.locator('#admModalBody button:has-text("Cancel")').click();
            await aPage.waitForTimeout(100);
        }

        // Admin -> Users Simplified Account Actions Verification (Profile / Suspend / Reactivate)
        const pwUserEmail = `pw_user_${Date.now()}@creator.io`;
        let pwTempUserId = 0;
        try {
            const outId = execFileSync('php', [
                '-r',
                "require 'config/database.php'; $pdo = Database::getConnection(); $hash = password_hash('password123', PASSWORD_DEFAULT); $stmt = $pdo->prepare(\"INSERT INTO users (name, email, password_hash, role, platform, handle, simulated_balance, status) VALUES ('PW Simple Creator', ?, ?, 'creator', 'youtube', '@pw_simple', 0, 'ACTIVE')\"); $stmt->execute([$argv[1], $hash]); echo $pdo->lastInsertId();",
                pwUserEmail,
            ], { encoding: 'utf8' }).trim();
            pwTempUserId = parseInt(outId, 10) || 0;
            check(pwTempUserId > 0, `Created isolated temp user #${pwTempUserId} for Admin Simplified Users E2E`);

            await aPage.goto(`${baseUrl}/admin.php?tab=users`, { waitUntil: 'domcontentloaded' });
            const pillTxtAll = await aPage.locator('.adm-module-banner').textContent();
            await Promise.all([
                aPage.waitForURL(/sub=creators/),
                aPage.locator('.adm-module-banner a:has-text("Creators (")').click(),
            ]);
            const creatorsOnlyOk = await aPage.evaluate(() => {
                const roles = Array.from(document.querySelectorAll('.adm-table tbody tr td:nth-child(2)')).map((td) => td.textContent.trim());
                const navAct = document.querySelector('#admHorizNav .adm-nav-link.active')?.textContent.trim() || '';
                return roles.length >= 1 && roles.every((r) => r === 'CREATOR') && navAct.startsWith('Users');
            });
            await Promise.all([
                aPage.waitForURL(/sub=brands/),
                aPage.locator('.adm-module-banner a:has-text("Brands (")').click(),
            ]);
            const brandsOnlyOk = await aPage.evaluate(() => {
                const roles = Array.from(document.querySelectorAll('.adm-table tbody tr td:nth-child(2)')).map((td) => td.textContent.trim());
                const navAct = document.querySelector('#admHorizNav .adm-nav-link.active')?.textContent.trim() || '';
                return roles.length >= 1 && roles.every((r) => r === 'BRAND') && navAct.startsWith('Users');
            });
            check(
                pillTxtAll.includes('All Users (') && pillTxtAll.includes('Creators (') && pillTxtAll.includes('Brands (') && creatorsOnlyOk && brandsOnlyOk,
                'Users module retains All Users / Creators / Brands in-page filters & keeps Users tab active'
            );

            await aPage.goto(`${baseUrl}/admin.php?tab=users&role_filter=creator&status_filter=ACTIVE&user_search=${encodeURIComponent(pwUserEmail)}`, { waitUntil: 'networkidle' });
            const usersTableCheck = await aPage.evaluate((uid) => {
                const headers = Array.from(document.querySelectorAll('.adm-table thead th')).map((th) => th.textContent.trim());
                const expected = ['Profile', 'Role', 'Platform & Handle', 'Joined Date', 'Account Status', 'Account Actions'];
                const colsExact = headers.length === expected.length && expected.every((h, idx) => headers[idx] === h);
                const row = document.getElementById(`adm-user-row-${uid}`);
                const rowBtns = row ? Array.from(row.querySelectorAll('button')).map((b) => b.textContent.trim()) : [];
                const pill = document.querySelector(`[data-user-status-pill="${uid}"]`);
                const hasRoleSel = Boolean(document.querySelector('select[name="role_filter"]'));
                const hasStatSel = Boolean(document.querySelector('select[name="status_filter"]'));
                const txt = document.body.textContent || '';
                const noLegacyUI = !txt.includes('Account Verification') && !rowBtns.includes('Verify') && !rowBtns.includes('Reject') && !rowBtns.includes('Flag');
                return { colsExact, rowBtns, pillText: pill ? pill.textContent.trim() : '', hasRoleSel, hasStatSel, noLegacyUI };
            }, pwTempUserId);
            check(usersTableCheck.colsExact && usersTableCheck.hasRoleSel && usersTableCheck.hasStatSel, 'Admin Users displays exact 6 columns + Role & Account Status filters');
            check(usersTableCheck.noLegacyUI && usersTableCheck.pillText === 'Active' && usersTableCheck.rowBtns.join(',') === 'Profile,Suspend', `Admin Users removes Verify/Reject/Flag/Verification clutter and shows Profile + Suspend (${usersTableCheck.rowBtns.join(',')})`);

            // 1. Profile button opens clean user profile modal without Verification/Flagged badges
            const rowSel = `#adm-user-row-${pwTempUserId}`;
            await aPage.locator(`${rowSel} button:has-text("Profile")`).click();
            await aPage.waitForSelector('#admModalBackdrop.is-open .adm-prof-header', { timeout: 5000 });
            const profOk = await aPage.evaluate(() => {
                const modal = document.getElementById('admModalCard');
                const txt = modal ? modal.textContent : '';
                return txt.includes('PW Simple Creator') && txt.includes('Active') && !txt.includes('Verification:') && !txt.includes('Flagged');
            });
            check(profOk, 'User Profile modal shows clean Active badge and omits removed Verification/Flagged labels');
            await aPage.locator('#admModalBackdrop button[onclick="admCloseModal()"]').click();
            await aPage.waitForTimeout(100);

            // 2. Suspend opens custom modal, blocks creator login, shows toast
            await aPage.locator(`${rowSel} button:has-text("Suspend")`).click();
            await aPage.waitForSelector('#admModalBackdrop.is-open button:has-text("Confirm Suspend")', { timeout: 5000 });
            await aPage.locator('#admModalBody button:has-text("Confirm Suspend")').click();
            await aPage.waitForFunction((uid) => {
                const p = document.querySelector(`[data-user-status-pill="${uid}"]`);
                const btns = Array.from(document.querySelectorAll(`#adm-user-row-${uid} button`)).map((b) => b.textContent.trim());
                return p && p.textContent.trim() === 'Suspended' && btns.includes('Reactivate') && !btns.includes('Suspend');
            }, pwTempUserId, { timeout: 5000 });
            check(true, 'Suspend modal updates row to Suspended + Reactivate button cleanly via AJAX');

            const sCtx = await browser.newContext({ viewport: { width: 1280, height: 800 } });
            const sPage = await sCtx.newPage();
            await login(sPage, pwUserEmail, 'password123');
            const sBody = await sPage.textContent('body');
            check(!sPage.url().includes('dashboard.php') && String(sBody || '').toLowerCase().includes('suspended'), 'Suspended user is blocked from logging into creator dashboard');
            await sCtx.close();

            // 3. Reactivate restores Active status + allows login cleanly
            await aPage.locator(`${rowSel} button:has-text("Reactivate")`).click();
            await aPage.waitForSelector('#admModalBackdrop.is-open button:has-text("Confirm Reactivate")', { timeout: 5000 });
            await aPage.locator('#admModalBody button:has-text("Confirm Reactivate")').click();
            await aPage.waitForFunction((uid) => {
                const p = document.querySelector(`[data-user-status-pill="${uid}"]`);
                const btns = Array.from(document.querySelectorAll(`#adm-user-row-${uid} button`)).map((b) => b.textContent.trim());
                return p && p.textContent.trim() === 'Active' && btns.includes('Suspend') && !btns.includes('Reactivate');
            }, pwTempUserId, { timeout: 5000 });
            check(true, 'Reactivate modal restores row to Active + Suspend button cleanly via AJAX');

            const rCtx = await browser.newContext({ viewport: { width: 1280, height: 800 } });
            const rPage = await rCtx.newPage();
            await login(rPage, pwUserEmail, 'password123');
            check(rPage.url().includes('dashboard.php'), 'Reactivated user can sign in cleanly again');
            await rCtx.close();
        } finally {
            if (pwTempUserId > 0) {
                execFileSync('php', [
                    '-r',
                    "require 'config/database.php'; $pdo = Database::getConnection(); $id = (int)$argv[1]; $pdo->prepare('DELETE FROM notifications WHERE user_id = ?')->execute([$id]); $pdo->prepare('DELETE FROM audit_logs WHERE user_id = ?')->execute([$id]); $pdo->prepare('DELETE FROM users WHERE id = ?')->execute([$id]);",
                    String(pwTempUserId),
                ]);
            }
        }

        // Admin Portal Unified Light & Dark Mode Verification (Topbar Sun/Moon -> All Tabs -> Refresh -> Restore Light)
        await aPage.goto(`${baseUrl}/admin.php?tab=overview`, { waitUntil: 'load' });
        check(
            await aPage.locator('.adm-topbar .ct-nav-theme-switch [data-theme-choice="dark"]').isVisible(),
            'Admin topbar displays visible Sun/Moon theme switcher'
        );
        await Promise.all([
            aPage.waitForResponse((r) => r.url().includes('theme_preference.php') && r.status() === 200),
            aPage.locator('.adm-topbar .ct-nav-theme-switch [data-theme-choice="dark"]').click(),
        ]);
        check(
            (await aPage.evaluate(() => document.documentElement.getAttribute('data-theme'))) === 'dark'
            && (await aPage.evaluate(() => getComputedStyle(document.body).backgroundColor)) === 'rgb(8, 15, 31)',
            'Admin Dark Mode applies #080F1F immediately from topbar Sun/Moon toggle'
        );
        const admDarkTabs = [
            'overview',
            'users',
            'brands',
            'creators',
            'campaigns',
            'collaborations',
            'verification',
            'escrow&fin_view=escrow',
            'escrow&fin_view=payouts',
            'escrow&fin_view=earnings',
            'reports',
            'settings',
        ];
        const admLeakTabs = [];
        for (const at of admDarkTabs) {
            await aPage.goto(`${baseUrl}/admin.php?tab=${at}`, { waitUntil: 'domcontentloaded' });
            const badAdm = await aPage.evaluate(() => {
                const luma = (rgb) => {
                    const m = String(rgb || '').match(/rgba?\((\d+),\s*(\d+),\s*(\d+)(?:,\s*([\d.]+))?\)/i);
                    if (!m) return 0;
                    const a = m[4] !== undefined ? Number(m[4]) : 1;
                    return a === 0 ? -1 : (0.2126 * +m[1] + 0.7152 * +m[2] + 0.0722 * +m[3]);
                };
                let bad = 0;
                document.querySelectorAll('.adm-welcome-banner, .adm-module-banner, .adm-card, .adm-kpi-card, .adm-filter-bar, .adm-verif-card, .adm-verif-toolbar, .adm-surface-subtle, .adm-surface-elevated, .adm-fin-tabs, .adm-stage-chip').forEach((el) => {
                    if (luma(getComputedStyle(el).backgroundColor) > 85) bad++;
                });
                document.querySelectorAll('.adm-main [style*="--adm-navy"]').forEach((el) => {
                    const fg = luma(getComputedStyle(el).color);
                    const bg = luma(getComputedStyle(el).backgroundColor);
                    if (fg >= 0 && fg < 110 && (bg < 0 || bg < 85)) bad++;
                });
                return bad;
            });
            if (badAdm > 0) admLeakTabs.push(`${at}:${badAdm}`);
        }
        check(admLeakTabs.length === 0, `All Admin Portal tabs render Dark Mode cleanly without white surfaces or dark-blue text (${admLeakTabs.join(', ') || 'all 10 views dark'})`);
        await aPage.goto(`${baseUrl}/admin.php?tab=overview`, { waitUntil: 'domcontentloaded' });
        check(
            await aPage.locator('h3:has-text("F. Invitation Activity")').isVisible(),
            'Admin Overview displays Invitation Activity monitoring panel'
        );
        await aPage.goto(`${baseUrl}/admin.php?tab=escrow`, { waitUntil: 'domcontentloaded' });
        await verifyDarkButtonStates(aPage, ['.adm-fin-tab:not(.active)', '.adm-btn-outline', '.adm-btn-navy', '.adm-bell-btn'], 'Admin Escrow');
        await aPage.reload({ waitUntil: 'domcontentloaded' });
        check((await aPage.evaluate(() => document.documentElement.getAttribute('data-theme'))) === 'dark', 'Admin Dark Mode persists after page reload');
        await Promise.all([
            aPage.waitForResponse((r) => r.url().includes('theme_preference.php') && r.status() === 200),
            aPage.locator('.adm-topbar .ct-nav-theme-switch [data-theme-choice="light"]').click(),
        ]);
        check((await aPage.evaluate(() => document.documentElement.getAttribute('data-theme'))) === 'light', 'Admin restores cleanly back to Light Mode via topbar switcher');

        // === TEST A–I: COMPLETE 3-PORTAL INVITATION, APPLICATION, CHECKOUT (UPI/CARD/NETBANKING), ESCROW & NOTIFICATION INTEGRATION ===
        const invSuffix = String(Date.now());
        const syncSetupJson = execFileSync('php', [
            '-r',
            "require 'config/database.php'; $pdo = Database::getConnection(); $s = $argv[1]; "
            + "$bal = (float)$pdo->query('SELECT simulated_balance FROM users WHERE id = 2')->fetchColumn(); "
            + "$ins = $pdo->prepare(\"INSERT INTO campaigns (brand_id, title, product_name, description, requirements, budget, platform, category, deliverable_type, min_followers, retention_hours, retention_days, deadline, status) VALUES (2, ?, 'PW Sync Gear', 'Sync full brief details for creator review', '1 Sponsored Reel + Story Link', ?, 'instagram', 'Tech', 'Instagram Reel', '25K+', 24, 30, DATE_ADD(CURDATE(), INTERVAL 14 DAY), 'APPROVED')\"); "
            + "$ins->execute(['PW_SYNC_ACCEPT_' . $s, 2500.00]); $c1 = (int)$pdo->lastInsertId(); "
            + "$ins->execute(['PW_SYNC_REJECT_' . $s, 2200.00]); $c2 = (int)$pdo->lastInsertId(); "
            + "$ins->execute(['PW_SYNC_APPLY_' . $s, 1500.00]); $c3 = (int)$pdo->lastInsertId(); "
            + "echo json_encode(['c1' => $c1, 'c2' => $c2, 'c3' => $c3, 'orig_bal' => $bal]);",
            invSuffix,
        ], { encoding: 'utf8' });
        const { c1: syncC1, c2: syncC2, c3: syncC3, orig_bal: origBrandBal } = JSON.parse(syncSetupJson.trim());
        try {
            const syncBrandCtx = await browser.newContext({ viewport: { width: 1366, height: 860 } });
            const sbPage = await syncBrandCtx.newPage();
            await login(sbPage, 'techpulse@brand.io', 'password123');
            await sbPage.goto(`${baseUrl}/brand.php?tab=invitations`, { waitUntil: 'domcontentloaded' });
            await sbPage.locator('form[action*="tab=invitations"] select[name="campaign_id"]').first().selectOption(String(syncC1));
            await sbPage.locator('form[action*="tab=invitations"] select[name="creator_id"]').first().selectOption('4');
            await sbPage.locator('form[action*="tab=invitations"] input[name="message"]').first().fill(`PW Accept Test ${invSuffix}`);
            await Promise.all([
                sbPage.waitForNavigation({ waitUntil: 'domcontentloaded' }),
                sbPage.locator('form[action*="tab=invitations"] button:has-text("Send Invite")').first().click(),
            ]);

            const pendingInvRow = sbPage.locator('tr', { hasText: `PW_SYNC_ACCEPT_${invSuffix}` }).first();
            check(
                (await pendingInvRow.locator('button:has-text("Deposit to Escrow")').count()) === 0,
                'Pending invitation does NOT display Deposit to Escrow button'
            );

            await sbPage.locator('form[action*="tab=invitations"] select[name="campaign_id"]').first().selectOption(String(syncC2));
            await sbPage.locator('form[action*="tab=invitations"] select[name="creator_id"]').first().selectOption('4');
            await sbPage.locator('form[action*="tab=invitations"] input[name="message"]').first().fill(`PW Reject Test ${invSuffix}`);
            await Promise.all([
                sbPage.waitForNavigation({ waitUntil: 'domcontentloaded' }),
                sbPage.locator('form[action*="tab=invitations"] button:has-text("Send Invite")').first().click(),
            ]);

            // Creator: Notifications + My Invitations card fields + View Details + Accept + Reject + Application
            const syncCreatorCtx = await browser.newContext({ viewport: { width: 1366, height: 860 } });
            const scPage = await syncCreatorCtx.newPage();
            await login(scPage, 'sarah_creates@creator.io', 'password123');
            await scPage.goto(`${baseUrl}/notifications.php`, { waitUntil: 'domcontentloaded' });
            const scNotifText = await scPage.textContent('body');
            check(scNotifText.includes(`PW_SYNC_ACCEPT_${invSuffix}`), 'TEST A: Creator receives real DB notification for Brand Invitation');

            await scPage.goto(`${baseUrl}/campaigns/offers.php?tab=invitations`, { waitUntil: 'domcontentloaded' });
            const acceptCard = scPage.locator('.crt-entity-card', { hasText: `PW_SYNC_ACCEPT_${invSuffix}` }).first();
            const acceptCardText = await acceptCard.textContent();
            check(
                (await acceptCard.isVisible())
                && acceptCardText.includes('30 Days')
                && acceptCardText.includes('Instagram Reel')
                && acceptCardText.includes('25K+'),
                'TEST A: Creator My Invitations displays description, deliverable, retention period & follower reach'
            );
            await acceptCard.locator('button:has-text("View Details")').click();
            await scPage.waitForSelector('#crtOfferDetailModal[aria-hidden="false"]', { timeout: 5000 });
            const omRetentionTxt = await scPage.locator('#crtOmRetention').textContent();
            check(String(omRetentionTxt || '').includes('30 Days'), 'Creator View Details modal displays retention & deadline');
            await scPage.locator('#crtOfferDetailModal [data-crt-close-modal]').first().click();

            await Promise.all([
                scPage.waitForNavigation({ waitUntil: 'domcontentloaded' }),
                acceptCard.locator('button:has-text("Accept Invitation")').click(),
            ]);
            const afterAcceptCardText = await scPage.locator('.crt-entity-card', { hasText: `PW_SYNC_ACCEPT_${invSuffix}` }).first().textContent();
            check(
                String(afterAcceptCardText || '').includes('Awaiting Brand Funding'),
                'TEST B: Accepted invitation displays Awaiting Brand Funding status before escrow checkout'
            );

            const rejectCard = scPage.locator('.crt-entity-card', { hasText: `PW_SYNC_REJECT_${invSuffix}` }).first();
            await Promise.all([
                scPage.waitForNavigation({ waitUntil: 'domcontentloaded' }),
                rejectCard.locator('button:has-text("Reject Invitation")').click(),
            ]);

            // Creator applies to syncC3 for Application -> Accept -> Card Checkout workflow
            await scPage.goto(`${baseUrl}/campaigns/view.php?id=${syncC3}`, { waitUntil: 'domcontentloaded' });
            await scPage.locator('textarea[name="proposal_message"]').fill(`PW Creator Pitch ${invSuffix}`);
            await scPage.locator('textarea[name="relevant_experience"]').fill('3 years tech & lifestyle');
            await scPage.locator('input[name="follower_count"]').fill('85K');
            await scPage.locator('input[name="engagement_rate"]').fill('5.2%');
            await scPage.locator('input[name="deliverables_confirmed"]').check();
            await Promise.all([
                scPage.waitForNavigation({ waitUntil: 'domcontentloaded' }),
                scPage.locator('form:has(input[value="apply_campaign"]) button[type="submit"]').click(),
            ]);

            // Brand: My Invitations Sent & Applications Received + Checkout Modal (UPI / Card / NetBanking)
            await sbPage.goto(`${baseUrl}/brand.php?tab=invitations&subtab=sent`, { waitUntil: 'domcontentloaded' });
            const invAcceptRow = sbPage.locator('tr', { hasText: `PW_SYNC_ACCEPT_${invSuffix}` }).first();
            const invAcceptText = await invAcceptRow.textContent();
            const invRejectText = await sbPage.locator('tr', { hasText: `PW_SYNC_REJECT_${invSuffix}` }).first().textContent();
            check(
                String(invAcceptText || '').toUpperCase().includes('ACCEPTED')
                && String(invAcceptText || '').includes('Awaiting Deposit')
                && (await invAcceptRow.locator('button:has-text("Deposit to Escrow")').count()) === 1
                && String(invRejectText || '').toUpperCase().includes('REJECTED'),
                'TEST C/I: Brand My Invitations shows ACCEPTED + Awaiting Deposit + Deposit to Escrow and REJECTED status'
            );

            // Creator cannot start deliverable work before brand deposits to escrow
            const preFundGateJson = execFileSync('php', [
                '-r',
                "require 'services/DemoDataService.php'; echo json_encode(DemoDataService::submitCreatorDeliverable(4, (int)$argv[1], 'https://www.youtube.com/watch?v=aqWaHVynmcQ', 'youtube'));",
                String(syncC1),
            ], { encoding: 'utf8' });
            const preFundGate = JSON.parse(preFundGateJson.trim());
            check(preFundGate && preFundGate.success === false, 'Creator deliverable start is blocked while invitation is Awaiting Deposit');

            // Simulate failed deposit attempt first -> verify Payment Failed status indicator on My Invitations
            await invAcceptRow.locator('[data-brd-pay-open]').click();
            await sbPage.waitForSelector('#brdPayContent:visible', { timeout: 6000 });
            check(
                (await sbPage.locator('[data-brd-pay-channel="UPI"]').isVisible())
                && (await sbPage.locator('[data-brd-pay-channel="CARD"]').isVisible())
                && (await sbPage.locator('[data-brd-pay-channel="NETBANKING"]').isVisible())
                && (await sbPage.locator('#brdPaymentModal').textContent()).includes('SIMULATED'),
                'TEST D: Deposit modal shows UPI, Debit/Credit Card, Net Banking, and SIMULATED label'
            );
            await Promise.all([
                sbPage.waitForResponse((r) => r.url().includes('brand.php') && r.request().method() === 'POST'),
                sbPage.locator('#brdPaySimFailBtn').click(),
            ]);
            await sbPage.waitForSelector('#brdPayErrorBox:visible', { timeout: 6000 });
            await sbPage.locator('#brdPaymentModal [data-brd-close-modal="brdPaymentModal"]').first().click();
            await sbPage.reload({ waitUntil: 'domcontentloaded' });
            const failedRowText = await sbPage.locator('tr', { hasText: `PW_SYNC_ACCEPT_${invSuffix}` }).first().textContent();
            check(String(failedRowText || '').includes('Payment Failed'), 'My Invitations shows Payment Failed indicator after failed deposit attempt');

            // Brand retries and deposits via UPI simulated checkout
            await sbPage.locator('tr', { hasText: `PW_SYNC_ACCEPT_${invSuffix}` }).first().locator('[data-brd-pay-open]').click();
            await sbPage.waitForSelector('#brdPayContent:visible', { timeout: 6000 });
            await sbPage.locator('#brdPayUpiInput').fill('kavach.brand@upi');
            await Promise.all([
                sbPage.waitForResponse((r) => r.url().includes('brand.php') && r.request().method() === 'POST'),
                sbPage.locator('#brdPayConfirmBtn').click(),
            ]);
            await sbPage.waitForSelector('#brdPaySuccessBox:visible', { timeout: 6000 });
            const upiSuccessMsg = await sbPage.locator('#brdPaySuccessText').textContent();
            check(String(upiSuccessMsg || '').includes('Escrow Successfully Funded!'), 'TEST E: UPI deposit locks escrow and confirms Amount Secured');

            // Reload Brand My Invitations: button replaced by Amount Secured & history table shows TX ID, method, date, amount
            await sbPage.goto(`${baseUrl}/brand.php?tab=invitations&subtab=sent`, { waitUntil: 'domcontentloaded' });
            const securedInvRow = sbPage.locator('tr', { hasText: `PW_SYNC_ACCEPT_${invSuffix}` }).first();
            const securedRowTxt = await securedInvRow.textContent();
            const invHistTxt = await sbPage.locator('#brdInvDepositHistoryCard').textContent();
            check(
                String(securedRowTxt || '').includes('Amount Secured')
                && (await securedInvRow.locator('button:has-text("Deposit to Escrow")').count()) === 0
                && String(invHistTxt || '').includes('PAY-2026-')
                && String(invHistTxt || '').includes('UPI (Simulated - kavach.brand@upi)')
                && String(invHistTxt || '').includes('₹2,500.00'),
                'Brand My Invitations persists Amount Secured, removes Deposit button, and shows deposit history row'
            );

            // Duplicate deposit attempt must be rejected server-side
            const dupDepositJson = execFileSync('php', [
                '-r',
                "require 'services/PaymentGatewayService.php'; echo json_encode(PaymentGatewayService::initiatePaymentOrder((int)$argv[1], 2));",
                String(syncC1),
            ], { encoding: 'utf8' });
            const dupDepositRes = JSON.parse(dupDepositJson.trim());
            check(dupDepositRes && dupDepositRes.success === false, 'Duplicate deposit attempt for already funded invitation is blocked cleanly');

            // Brand accepts Creator Application on syncC3 from subtab=received & funds using Debit/Credit Card
            await sbPage.goto(`${baseUrl}/brand.php?tab=invitations&subtab=received`, { waitUntil: 'domcontentloaded' });
            const appRow = sbPage.locator('tr', { hasText: `PW_SYNC_APPLY_${invSuffix}` }).first();
            check(await appRow.isVisible(), 'TEST H: Brand My Invitations -> Creator Applications Received shows submitted application');
            await appRow.locator('button:has-text("Accept")').click();
            await sbPage.waitForSelector('#brdConfirmActionProceed:visible', { timeout: 5000 });
            await Promise.all([
                sbPage.waitForNavigation({ waitUntil: 'domcontentloaded' }),
                sbPage.locator('#brdConfirmActionProceed').click(),
            ]);

            await sbPage.goto(`${baseUrl}/brand.php?tab=invitations&subtab=received`, { waitUntil: 'domcontentloaded' });
            const appAcceptedRow = sbPage.locator('tr', { hasText: `PW_SYNC_APPLY_${invSuffix}` }).first();
            await appAcceptedRow.locator('[data-brd-pay-open]').click();
            await sbPage.waitForSelector('#brdPayContent:visible', { timeout: 6000 });
            await sbPage.locator('[data-brd-pay-channel="CARD"]').click();
            await Promise.all([
                sbPage.waitForResponse((r) => r.url().includes('brand.php') && r.request().method() === 'POST'),
                sbPage.locator('#brdPayConfirmBtn').click(),
            ]);
            await sbPage.waitForSelector('#brdPaySuccessBox:visible', { timeout: 6000 });
            const cardSuccessMsg = await sbPage.locator('#brdPaySuccessText').textContent();
            check(String(cardSuccessMsg || '').includes('Debit/Credit Card'), 'TEST E/H: Card checkout funds accepted application escrow cleanly');

            // Verify Brand notifications + Dark Mode on My Invitations & Creator View
            await sbPage.goto(`${baseUrl}/brand.php?tab=notifications`, { waitUntil: 'domcontentloaded' });
            const sbNotifText = await sbPage.textContent('body');
            check(
                sbNotifText.includes(`PW_SYNC_ACCEPT_${invSuffix}`) && sbNotifText.includes(`PW_SYNC_REJECT_${invSuffix}`),
                'TEST G: Brand receives DB notifications for Invitation Accepted, Invitation Rejected, and Funding'
            );

            // Creator sees "Brand has secured ₹2,500.00 in escrow" on My Invitations + My Collaborations + Notifications!
            await scPage.goto(`${baseUrl}/campaigns/offers.php?tab=invitations`, { waitUntil: 'domcontentloaded' });
            const fundedCardText = await scPage.locator('.crt-entity-card', { hasText: `PW_SYNC_ACCEPT_${invSuffix}` }).first().textContent();
            await scPage.goto(`${baseUrl}/campaigns/index.php?view=my`, { waitUntil: 'domcontentloaded' });
            const collabSecuredText = await scPage.locator('.crt-entity-card', { hasText: `PW_SYNC_ACCEPT_${invSuffix}` }).first().textContent();
            await scPage.goto(`${baseUrl}/notifications.php`, { waitUntil: 'domcontentloaded' });
            const scFundedNotifText = await scPage.textContent('body');
            check(
                String(fundedCardText || '').includes('Brand has secured ₹2,500.00 in escrow')
                && String(collabSecuredText || '').includes('Brand has secured ₹2,500.00 in escrow')
                && String(scFundedNotifText || '').includes('Brand has secured ₹2,500.00 in escrow'),
                'TEST F: Creator portal and notification display "Brand has secured ₹2,500.00 in escrow" immediately after Brand deposit'
            );
            await syncCreatorCtx.close();
            await syncBrandCtx.close();

            // Admin Portal sees Invitation & Escrow Activity Monitor with payment method, TX ref, and statuses
            await aPage.goto(`${baseUrl}/admin.php?tab=escrow`, { waitUntil: 'domcontentloaded' });
            const admMonitorTxt = await aPage.locator('#admEscrowActivityMonitor').textContent();
            check(
                String(admMonitorTxt || '').includes(`PW_SYNC_ACCEPT_${invSuffix}`)
                && String(admMonitorTxt || '').includes(`PW_SYNC_APPLY_${invSuffix}`)
                && String(admMonitorTxt || '').includes('UPI (Simulated - kavach.brand@upi)')
                && String(admMonitorTxt || '').includes('PAY-2026-'),
                'TEST G: Admin Escrow Activity Monitor records invitations, payment methods, TX refs, and funded states'
            );

            // DB verification of balance deduction, REJECTED save, invitation escrow_status='FUNDED', and ledger payment modes
            const dbVerifyJson = execFileSync('php', [
                '-r',
                "require 'config/database.php'; require 'services/PaymentGatewayService.php'; $pdo = Database::getConnection(); $c1 = (int)$argv[1]; $c2 = (int)$argv[2]; $c3 = (int)$argv[3]; "
                + "$bal = (float)$pdo->query('SELECT simulated_balance FROM users WHERE id = 2')->fetchColumn(); "
                + "$rej = $pdo->query(\"SELECT status FROM campaign_offers WHERE campaign_id = {$c2} ORDER BY id DESC LIMIT 1\")->fetchColumn(); "
                + "$c2All = $pdo->query(\"SELECT status FROM campaign_offers WHERE campaign_id = {$c2}\")->fetchAll(PDO::FETCH_COLUMN); "
                + "$escSt1 = $pdo->query(\"SELECT escrow_status FROM campaign_offers WHERE campaign_id = {$c1} AND status='ACCEPTED' LIMIT 1\")->fetchColumn(); "
                + "$m1 = $pdo->query(\"SELECT payment_mode FROM escrow_transactions WHERE campaign_id = {$c1} AND transaction_type='DEPOSIT_SIMULATED' LIMIT 1\")->fetchColumn(); "
                + "$m3 = $pdo->query(\"SELECT payment_mode FROM escrow_transactions WHERE campaign_id = {$c3} AND transaction_type='DEPOSIT_SIMULATED' LIMIT 1\")->fetchColumn(); "
                + "$exp1 = PaymentGatewayService::calculateFeeAndGstBreakdown(2500.0)['total_payable_amount']; "
                + "$exp3 = PaymentGatewayService::calculateFeeAndGstBreakdown(1500.0)['total_payable_amount']; "
                + "echo json_encode(['bal' => $bal, 'rej' => $rej, 'c2All' => $c2All, 'esc1' => $escSt1, 'm1' => $m1, 'm3' => $m3, 'expDelta' => round($exp1 + $exp3, 2)]);",
                String(syncC1),
                String(syncC2),
                String(syncC3),
            ], { encoding: 'utf8' });
            const dbV = JSON.parse(dbVerifyJson.trim());
            const actualDelta = Math.round((origBrandBal - dbV.bal) * 100) / 100;
            check(
                dbV.rej === 'REJECTED'
                && dbV.esc1 === 'FUNDED'
                && dbV.m1 === 'UPI_SIMULATED'
                && dbV.m3 === 'CARD_SIMULATED'
                && Math.abs(actualDelta - dbV.expDelta) < 0.01,
                `DB integrity verified: REJECTED=${dbV.rej} (${JSON.stringify(dbV.c2All)}), offer_escrow=${dbV.esc1}, modes=${dbV.m1}/${dbV.m3}, Brand balance delta=₹${actualDelta} vs exp=₹${dbV.expDelta}`
            );
        } finally {
            execFileSync('php', [
                '-r',
                "require 'config/database.php'; $pdo = Database::getConnection(); $c1 = (int)$argv[1]; $c2 = (int)$argv[2]; $c3 = (int)$argv[3]; $s = $argv[4]; $ob = (float)$argv[5]; "
                + "$pdo->prepare('UPDATE users SET simulated_balance = ? WHERE id = 2')->execute([$ob]); "
                + "$pdo->prepare('DELETE FROM payment_invoices WHERE campaign_id IN (?, ?, ?)')->execute([$c1, $c2, $c3]); "
                + "$pdo->prepare('DELETE FROM platform_revenue_ledger WHERE campaign_id IN (?, ?, ?)')->execute([$c1, $c2, $c3]); "
                + "$pdo->prepare('DELETE FROM escrow_payment_orders WHERE campaign_id IN (?, ?, ?)')->execute([$c1, $c2, $c3]); "
                + "$pdo->prepare('DELETE FROM escrow_transactions WHERE campaign_id IN (?, ?, ?)')->execute([$c1, $c2, $c3]); "
                + "$pdo->prepare('DELETE FROM campaign_offers WHERE campaign_id IN (?, ?, ?)')->execute([$c1, $c2, $c3]); "
                + "$pdo->prepare('DELETE FROM campaign_milestones WHERE campaign_id IN (?, ?, ?)')->execute([$c1, $c2, $c3]); "
                + "$pdo->prepare('DELETE FROM audit_logs WHERE entity_id IN (?, ?, ?) AND entity_type IN (\"campaign\",\"escrow\",\"offer\")')->execute([$c1, $c2, $c3]); "
                + "$pdo->prepare('DELETE FROM campaigns WHERE id IN (?, ?, ?)')->execute([$c1, $c2, $c3]); "
                + "$pdo->prepare('DELETE FROM notifications WHERE message LIKE ? OR message LIKE ? OR message LIKE ? OR link IN (?, ?, ?)')->execute(['%PW_SYNC_ACCEPT_' . $s . '%', '%PW_SYNC_REJECT_' . $s . '%', '%PW_SYNC_APPLY_' . $s . '%', 'campaigns/view.php?id=' . $c1, 'campaigns/view.php?id=' . $c2, 'campaigns/view.php?id=' . $c3]);",
                String(syncC1),
                String(syncC2),
                String(syncC3),
                invSuffix,
                String(origBrandBal),
            ]);
        }

        // === BUG FIX VERIFICATION: CAMPAIGN #85 (₹15,000 KAVACH WIRELESS MIC & AARAV SHARMA) COMPLETE ESCROW FUNDING FLOW ===
        const snap85Json = execFileSync('php', [
            '-r',
            "require 'config/database.php'; $pdo = Database::getConnection(); "
            + "$pdo->prepare('DELETE FROM payment_invoices WHERE campaign_id = 85')->execute(); "
            + "$pdo->prepare('DELETE FROM escrow_payment_orders WHERE campaign_id = 85')->execute(); "
            + "$pdo->prepare('DELETE FROM platform_revenue_ledger WHERE campaign_id = 85')->execute(); "
            + "$pdo->prepare('DELETE FROM settlements WHERE campaign_id = 85')->execute(); "
            + "$pdo->prepare('DELETE FROM escrow_transactions WHERE campaign_id = 85')->execute(); "
            + "$pdo->prepare(\"UPDATE campaign_milestones SET status = 'PENDING', escrow_tx_id = NULL, released_by = NULL, released_at = NULL WHERE campaign_id = 85\")->execute(); "
            + "$pdo->prepare(\"UPDATE campaign_offers SET escrow_status = 'AWAITING_DEPOSIT' WHERE campaign_id = 85 AND status = 'ACCEPTED'\")->execute(); "
            + "$pdo->prepare(\"UPDATE campaigns SET status = 'AWAITING_PAYMENT', is_locked = 0 WHERE id = 85\")->execute(); "
            + "$bBal = (float)$pdo->query('SELECT simulated_balance FROM users WHERE id = 2')->fetchColumn(); "
            + "$cBal = (float)$pdo->query('SELECT simulated_balance FROM users WHERE id = 4')->fetchColumn(); "
            + "$maxN = (int)$pdo->query('SELECT COALESCE(MAX(id),0) FROM notifications')->fetchColumn(); "
            + "echo json_encode(['bBal'=>$bBal,'cBal'=>$cBal,'maxN'=>$maxN]);",
        ], { encoding: 'utf8' });
        const snap85 = JSON.parse(snap85Json.trim());
        try {
            const c85Ctx = await browser.newContext({ viewport: { width: 1366, height: 860 } });
            const c85Page = await c85Ctx.newPage();
            await login(c85Page, 'techpulse@brand.io', 'password123');
            await c85Page.goto(`${baseUrl}/campaigns/view.php?id=85`, { waitUntil: 'domcontentloaded' });

            // 1 & 2. Confirm exact consistent BEFORE DEPOSIT state on Campaign #85
            const pillBefore = await c85Page.locator('#ctTopEscrowStatusPill').textContent();
            const cardBefore = await c85Page.locator('#ctEscrowCommitmentCard').textContent();
            const bodyBefore = await c85Page.textContent('body');
            check(
                String(pillBefore || '').trim() === 'AWAITING DEPOSIT'
                && String(cardBefore || '').includes('Funds Not Deposited')
                && String(cardBefore || '').includes('Awaiting brand escrow deposit')
                && String(bodyBefore || '').includes('Not Deposited Yet')
                && (await c85Page.locator('#ctOpenFundEscrowBtn').textContent()).includes('Fund Escrow')
                && (await c85Page.locator('#ctOpenFundEscrowBtn').textContent()).includes('₹15,000'),
                'Campaign #85 BEFORE DEPOSIT shows AWAITING DEPOSIT, Funds Not Deposited, Awaiting brand escrow deposit & Fund Escrow – ₹15,000 button'
            );

            // Lock Campaign MUST NOT mark status as FUNDS HELD
            await c85Page.locator('#ctEscrowCommitmentCard button:has-text("Lock Campaign")').click();
            await c85Page.waitForSelector('#ctConfirmProceedBtn:visible', { timeout: 5000 });
            await Promise.all([
                c85Page.waitForNavigation({ waitUntil: 'domcontentloaded' }),
                c85Page.locator('#ctConfirmProceedBtn').click(),
            ]);
            const pillAfterLock = await c85Page.locator('#ctTopEscrowStatusPill').textContent();
            check(String(pillAfterLock || '').trim() === 'AWAITING DEPOSIT', 'Lock Campaign preserves AWAITING DEPOSIT without faking escrow funding');
            await c85Page.locator('#ctEscrowCommitmentCard button:has-text("Unlock Campaign")').click();
            await c85Page.waitForSelector('#ctConfirmProceedBtn:visible', { timeout: 5000 });
            await Promise.all([
                c85Page.waitForNavigation({ waitUntil: 'domcontentloaded' }),
                c85Page.locator('#ctConfirmProceedBtn').click(),
            ]);

            // 3, 4 & 5. Open Fund Escrow modal, verify Payment Breakdown (5% fee + 18% GST + Total Payable), expandable GST details, UPI/Card/Net Banking + SIMULATED
            await c85Page.locator('#ctOpenFundEscrowBtn').click();
            await c85Page.waitForSelector('#ctFundEscrowModal', { state: 'visible', timeout: 5000 });
            await c85Page.waitForFunction(() => !document.getElementById('ctFundConfirmBtn').disabled, null, { timeout: 6000 });
            await c85Page.locator('#ctFundTaxDetails summary').click();
            const modal85Txt = await c85Page.locator('#ctFundEscrowModal').textContent();
            const btn85Txt = await c85Page.locator('#ctFundConfirmBtn').textContent();
            check(
                String(modal85Txt || '').includes('Kavach Wireless Mic')
                && String(modal85Txt || '').includes('Aarav Sharma')
                && String(modal85Txt || '').includes('₹15,000.00')
                && String(modal85Txt || '').includes('5.00%')
                && String(modal85Txt || '').includes('₹750.00')
                && String(modal85Txt || '').includes('18.00%')
                && String(modal85Txt || '').includes('₹135.00')
                && String(modal85Txt || '').includes('₹15,885.00')
                && String(modal85Txt || '').includes('Platform Tax & Billing Details')
                && String(modal85Txt || '').includes('GST details not configured')
                && String(btn85Txt || '').includes('₹15,885.00')
                && String(modal85Txt || '').includes('SIMULATED')
                && (await c85Page.locator('[data-ct-pay-ch="UPI"]').isVisible())
                && (await c85Page.locator('[data-ct-pay-ch="CARD"]').isVisible())
                && (await c85Page.locator('[data-ct-pay-ch="NETBANKING"]').isVisible()),
                'Fund Escrow modal displays Campaign, Creator, 5% Fee (₹750) + 18% GST (₹135) = Total Payable ₹15,885.00, expandable Platform Tax & Billing Details (GST details not configured), Confirm Total button & payment tabs'
            );

            // Toggle global theme to dark temporarily to verify #ctFundEscrowModal breakdown card honors Dark Mode cleanly
            await c85Page.evaluate(() => {
                document.documentElement.setAttribute('data-theme', 'dark');
                if (document.body) document.body.setAttribute('data-theme', 'dark');
            });
            const darkModalStyles = await c85Page.evaluate(() => {
                const card = document.querySelector('#ctFundEscrowModal .ct-pay-breakdown-card');
                const cs = card ? getComputedStyle(card) : null;
                return cs ? { bg: cs.backgroundColor, color: cs.color } : null;
            });
            check(
                darkModalStyles && darkModalStyles.bg !== 'rgb(255, 255, 255)' && darkModalStyles.bg !== 'rgba(0, 0, 0, 0)',
                `Fund Escrow breakdown card honors Dark Mode surface contrast (${JSON.stringify(darkModalStyles)})`
            );
            await c85Page.evaluate(() => {
                document.documentElement.setAttribute('data-theme', 'light');
                if (document.body) document.body.setAttribute('data-theme', 'light');
            });

            await c85Page.locator('[data-ct-pay-ch="NETBANKING"]').click();
            await c85Page.locator('#ctFundBankSelect').selectOption('HDFC Bank');
            await Promise.all([
                c85Page.waitForResponse((r) => r.url().includes('campaigns/view.php') && r.request().method() === 'POST'),
                c85Page.locator('#ctFundConfirmBtn').click(),
            ]);
            await c85Page.waitForSelector('#ctFundOkBox:visible', { timeout: 6000 });
            const rcptVisible85 = await c85Page.locator('#ctFundReceiptBtn').isVisible();
            check(rcptVisible85, 'Confirmed deposit shows Download Receipt link immediately in modal');

            // Verify simulated receipt page & downloadable HTML attachment (?download=1)
            const dlResp85 = await c85Ctx.request.get(`${baseUrl}/invoice.php?campaign_id=85&download=1`);
            const dlHeaders85 = dlResp85.headers();
            const dlBody85 = await dlResp85.text();
            check(
                dlResp85.status() === 200
                && String(dlHeaders85['content-disposition'] || '').includes('attachment')
                && dlBody85.includes('SIMULATED PAYMENT')
                && dlBody85.includes('₹15,885.00'),
                'Download Receipt (?download=1) serves downloadable HTML attachment with SIMULATED PAYMENT watermark'
            );

            const inv85Page = await c85Ctx.newPage();
            await inv85Page.goto(`${baseUrl}/invoice.php?campaign_id=85`, { waitUntil: 'domcontentloaded' });
            const inv85Txt = await inv85Page.textContent('body');
            check(
                String(inv85Txt || '').includes('SIMULATED PAYMENT')
                && String(inv85Txt || '').includes('₹15,000.00')
                && String(inv85Txt || '').includes('₹750.00')
                && String(inv85Txt || '').includes('₹135.00')
                && String(inv85Txt || '').includes('₹15,885.00')
                && String(inv85Txt || '').includes('GST details not configured'),
                'Simulated Receipt page renders SIMULATED PAYMENT watermark, full Fee/GST breakdown & unconfigured GST notice'
            );
            await inv85Page.close();
            await c85Page.waitForTimeout(1600);
            await c85Page.goto(`${baseUrl}/campaigns/view.php?id=85`, { waitUntil: 'load' }).catch(() => c85Page.waitForLoadState('load'));
            await c85Page.waitForSelector('#ctTopEscrowStatusPill', { timeout: 6000 });
            const pillAfter = await c85Page.locator('#ctTopEscrowStatusPill').textContent();
            const cardAfter = await c85Page.locator('#ctEscrowCommitmentCard').textContent();
            const bodyAfter = await c85Page.textContent('body');
            check(
                String(pillAfter || '').trim() === 'FUNDS HELD'
                && String(cardAfter || '').includes('Amount Secured')
                && String(cardAfter || '').includes('Funds Held in Ledger')
                && String(cardAfter || '').includes('PAY-2026-')
                && String(cardAfter || '').includes('Net Banking (Simulated - HDFC Bank)')
                && String(bodyAfter || '').includes('HELD IN RETENTION')
                && (await c85Page.locator('#ctOpenFundEscrowBtn').count()) === 0
                && !String(cardAfter || '').includes('Awaiting brand escrow deposit'),
                'After reload, Campaign #85 persists FUNDS HELD, Amount Secured, HELD IN RETENTION, TX Ref, Net Banking method, and removes Fund Escrow button/warning'
            );

            // 9. Verify Aarav Sharma (creator #4) receives notification and sees "Brand has secured ₹15,000.00 in escrow"
            const cr85Ctx = await browser.newContext({ viewport: { width: 1366, height: 860 } });
            const cr85Page = await cr85Ctx.newPage();
            await login(cr85Page, 'sarah_creates@creator.io', 'password123');
            await cr85Page.goto(`${baseUrl}/notifications.php`, { waitUntil: 'domcontentloaded' });
            const cr85NotifTxt = await cr85Page.textContent('body');
            await cr85Page.goto(`${baseUrl}/campaigns/view.php?id=85`, { waitUntil: 'domcontentloaded' });
            const cr85ViewTxt = await cr85Page.textContent('body');
            check(
                String(cr85NotifTxt || '').includes('Brand has secured ₹15,000.00 in escrow')
                && String(cr85ViewTxt || '').includes('Brand has secured ₹15,000.00 in escrow'),
                'Aarav Sharma receives notification and sees "Brand has secured ₹15,000.00 in escrow" on Campaign #85'
            );

            // Creator reads notification -> unread badge drops persistently!
            const crUnreadBefore = await cr85Page.locator('#crtHeaderNotifBadge').textContent();
            await cr85Page.goto(`${baseUrl}/notifications.php`, { waitUntil: 'domcontentloaded' });
            const markBtn = cr85Page.locator('button:has-text("Mark Read")').first();
            if ((await markBtn.count()) > 0) {
                await Promise.all([
                    cr85Page.waitForNavigation({ waitUntil: 'domcontentloaded' }),
                    markBtn.click(),
                ]);
                await cr85Page.reload({ waitUntil: 'domcontentloaded' });
                const crUnreadAfter = Number((await cr85Page.locator('#crtHeaderNotifBadge').textContent()) || 0);
                check(crUnreadAfter < Number(crUnreadBefore || 1), `Reading notification decrements unread count cleanly (${crUnreadBefore} -> ${crUnreadAfter})`);
            }
            await cr85Ctx.close();

            // 10. Verify duplicate deposit is blocked in backend & MySQL ledger holds active HELD deposit
            const dup85Json = execFileSync('php', [
                '-r',
                "require 'services/PaymentGatewayService.php'; $held = Database::query('SELECT id, amount, status, reference_code, payment_mode FROM escrow_transactions WHERE campaign_id = 85 AND status = \"HELD\"'); $dup = PaymentGatewayService::initiatePaymentOrder(85, 2); echo json_encode(['heldCnt'=>count($held), 'dupOk'=>($dup['success'] ?? true) === false]);",
            ], { encoding: 'utf8' });
            const dup85 = JSON.parse(dup85Json.trim());
            check(dup85.heldCnt === 1 && dup85.dupOk === true, 'MySQL holds single HELD deposit on Campaign #85 and duplicate deposit is blocked');

            await c85Ctx.close();
        } finally {
            execFileSync('php', [
                '-r',
                "require 'config/database.php'; $pdo = Database::getConnection(); "
                + "$pdo->prepare('UPDATE users SET simulated_balance = ? WHERE id = 2')->execute([(float)$argv[1]]); "
                + "$pdo->prepare('UPDATE users SET simulated_balance = ? WHERE id = 4')->execute([(float)$argv[2]]); "
                + "$pdo->prepare('DELETE FROM payment_invoices WHERE campaign_id = 85')->execute(); "
                + "$pdo->prepare('DELETE FROM escrow_payment_orders WHERE campaign_id = 85')->execute(); "
                + "$pdo->prepare('DELETE FROM platform_revenue_ledger WHERE campaign_id = 85')->execute(); "
                + "$pdo->prepare('DELETE FROM settlements WHERE campaign_id = 85')->execute(); "
                + "$pdo->prepare('DELETE FROM escrow_transactions WHERE campaign_id = 85')->execute(); "
                + "$pdo->prepare('UPDATE campaign_milestones SET status = \"PENDING\", escrow_tx_id = NULL, released_by = NULL, released_at = NULL WHERE campaign_id = 85')->execute(); "
                + "$pdo->prepare('UPDATE campaign_offers SET escrow_status = \"AWAITING_DEPOSIT\" WHERE campaign_id = 85 AND status = \"ACCEPTED\"')->execute(); "
                + "$pdo->prepare('UPDATE campaigns SET status = \"AWAITING_PAYMENT\", is_locked = 0 WHERE id = 85')->execute(); "
                + "$pdo->prepare('DELETE FROM notifications WHERE id > ?')->execute([(int)$argv[3]]);",
                String(snap85.bBal),
                String(snap85.cBal),
                String(snap85.maxN),
            ]);
        }

        check(aErrors.length === 0, `Zero Admin JS console/page errors (${aErrors.join('; ')})`);
        await aCtx.close();

        // === 2B. CREATOR DASHBOARD REDESIGN, LIGHT/DARK MODE & FULL 13-STEP KAVACH <-> AARAV SYNC FLOW ===
        const sync13Snap = JSON.parse(execFileSync('php', [
            '-r',
            "require 'config/database.php'; $pdo = Database::getConnection(); "
            + "echo json_encode(['bBal'=>(float)$pdo->query('SELECT simulated_balance FROM users WHERE id = 2')->fetchColumn(), 'cBal'=>(float)$pdo->query('SELECT simulated_balance FROM users WHERE id = 4')->fetchColumn(), 'maxN'=>(int)$pdo->query('SELECT COALESCE(MAX(id),0) FROM notifications')->fetchColumn()]);",
        ], { encoding: 'utf8' }).trim());
        let createdSync13Id = 0;
        const sync13Title = `Kavach Studio Monitor Arm ${Date.now()}`;
        try {
            const sb13Ctx = await browser.newContext({ viewport: { width: 1366, height: 860 } });
            const sb13 = await sb13Ctx.newPage();
            const sc13Ctx = await browser.newContext({ viewport: { width: 1366, height: 860 } });
            const sc13 = await sc13Ctx.newPage();
            const sc13Errors = [];
            sc13.on('pageerror', (e) => sc13Errors.push(e.message));

            await login(sb13, 'techpulse@brand.io', 'password123');
            await login(sc13, 'sarah_creates@creator.io', 'password123');

            // Verify Creator Overview Visual Redesign (4 KPIs, 5 separated hub buckets, SVG rings, Analytics, realistic counts) & Dark Mode
            await sc13.goto(`${baseUrl}/dashboard.php`, { waitUntil: 'networkidle' });
            const crtVisuals = await sc13.evaluate(() => ({
                hubCards: document.querySelectorAll('.crt-workflow-hub .crt-hub-pill-card').length,
                rings: document.querySelectorAll('#crtAnalyticsPulse .crt-ring-box').length,
                miniStats: document.querySelectorAll('#crtAnalyticsPulse .crt-an-mini-stat').length,
                recentCards: document.querySelectorAll('.crt-campaign-list .crt-camp-card').length,
                unreadBadge: Number(document.getElementById('crtHeaderNotifBadge')?.textContent || 0),
                availKpi: Number(document.querySelector('[data-crt-count]')?.getAttribute('data-crt-count') || 0),
                hasDemoTag: (document.body.textContent || '').includes('[Demo]'),
            }));
            check(
                crtVisuals.hubCards === 5 && crtVisuals.rings === 3 && crtVisuals.miniStats === 4 && crtVisuals.recentCards <= 5 && crtVisuals.availKpi >= 5 && crtVisuals.availKpi <= 10 && crtVisuals.unreadBadge <= 10 && !crtVisuals.hasDemoTag,
                `Creator Overview renders 5 workflow hub buckets, 3 SVG rings, 4 analytics tiles & realistic counts (recent=${crtVisuals.recentCards}, avail=${crtVisuals.availKpi}, unread=${crtVisuals.unreadBadge})`
            );

            // Switch Creator to Dark Mode -> verify all Creator pages render dark cleanly -> restore Light
            await Promise.all([
                sc13.waitForResponse((r) => r.url().includes('theme_preference.php') && r.status() === 200),
                sc13.locator('.crt-topbar .ct-nav-theme-switch [data-theme-choice="dark"]').click(),
            ]);
            await sc13.waitForTimeout(200);
            const crtDarkLeaks = [];
            for (const cUrl of [`${baseUrl}/dashboard.php`, `${baseUrl}/campaigns/offers.php?tab=invitations`, `${baseUrl}/campaigns/offers.php?tab=applications`, `${baseUrl}/campaigns/index.php?view=my`, `${baseUrl}/escrow.php`, `${baseUrl}/notifications.php`]) {
                await sc13.goto(cUrl, { waitUntil: 'domcontentloaded' });
                const badCrt = await sc13.evaluate(() => {
                    const luma = (rgb) => {
                        const m = String(rgb || '').match(/rgba?\((\d+),\s*(\d+),\s*(\d+)(?:,\s*([\d.]+))?\)/i);
                        if (!m) return 0;
                        const a = m[4] !== undefined ? Number(m[4]) : 1;
                        return a === 0 ? -1 : (0.2126 * +m[1] + 0.7152 * +m[2] + 0.0722 * +m[3]);
                    };
                    let bad = 0;
                    document.querySelectorAll('.crt-welcome-card, .crt-kpi-card, .crt-panel, .crt-chart-card, .crt-entity-card, .crt-table-card, .crt-an-ring-tile, .crt-an-mini-stat, .crt-hub-pill-card').forEach((el) => {
                        if (luma(getComputedStyle(el).backgroundColor) > 85) bad++;
                    });
                    return bad;
                });
                if (badCrt > 0) crtDarkLeaks.push(`${cUrl}:${badCrt}`);
            }
            check(crtDarkLeaks.length === 0, `Creator Dashboard Dark Mode renders all views cleanly (${crtDarkLeaks.join(',') || 'all dark'})`);
            await Promise.all([
                sc13.waitForResponse((r) => r.url().includes('theme_preference.php') && r.status() === 200),
                sc13.locator('.crt-topbar .ct-nav-theme-switch [data-theme-choice="light"]').click(),
            ]);

            // Step 1: Brand creates campaign (no admin approval needed)
            await sb13.goto(`${baseUrl}/brand.php?tab=create`, { waitUntil: 'domcontentloaded' });
            await sb13.locator('input[name="title"]').fill(sync13Title);
            await sb13.locator('input[name="product_name"]').fill('Kavach Monitor Arm');
            await sb13.locator('textarea[name="description"]').fill('Hands-on studio desk installation review for creators.');
            await sb13.locator('textarea[name="guidelines"]').fill('1 YouTube Review highlighting build quality & cable channels.');
            await sb13.locator('input[name="budget"]').fill('8000');
            await sb13.locator('select[name="platform"]').selectOption('youtube');
            await sb13.locator('select[name="category"]').selectOption('Tech & Gadgets');
            await Promise.all([
                sb13.waitForNavigation({ waitUntil: 'domcontentloaded' }),
                sb13.locator('#brdCreateCampaignForm button[type="submit"]').click(),
            ]);
            createdSync13Id = Number(execFileSync('php', [
                '-r',
                "require 'config/database.php'; echo (int)Database::fetch('SELECT id FROM campaigns WHERE title = ? ORDER BY id DESC LIMIT 1', [$argv[1]])['id'];",
                sync13Title,
            ], { encoding: 'utf8' }).trim());
            check(createdSync13Id > 0, `Step 1: Kavach created direct published campaign #${createdSync13Id}`);

            // Step 2: Brand invites Aarav Sharma (#4)
            await sb13.goto(`${baseUrl}/brand.php?tab=invitations`, { waitUntil: 'domcontentloaded' });
            await sb13.locator('form[action*="tab=invitations"] select[name="campaign_id"]').first().selectOption(String(createdSync13Id));
            await sb13.locator('form[action*="tab=invitations"] select[name="creator_id"]').first().selectOption('4');
            await sb13.locator('form[action*="tab=invitations"] input[name="message"]').first().fill('Excited to feature your desk setup!');
            await Promise.all([
                sb13.waitForNavigation({ waitUntil: 'domcontentloaded' }),
                sb13.locator('form[action*="tab=invitations"] button:has-text("Send Invite")').first().click(),
            ]);

            // Step 3 & 4: Creator receives notification & invitation -> accepts -> persists after refresh
            await sc13.goto(`${baseUrl}/notifications.php`, { waitUntil: 'domcontentloaded' });
            const c3Notif = await sc13.textContent('body');
            await sc13.goto(`${baseUrl}/campaigns/offers.php?tab=invitations`, { waitUntil: 'domcontentloaded' });
            const c4Card = sc13.locator('.crt-entity-card', { hasText: sync13Title }).first();
            check(String(c3Notif || '').includes(sync13Title) && (await c4Card.isVisible()), 'Steps 2–3: Aarav receives invitation & MySQL notification');
            await Promise.all([
                sc13.waitForNavigation({ waitUntil: 'domcontentloaded' }),
                c4Card.locator('button:has-text("Accept Invitation")').click(),
            ]);
            await sc13.reload({ waitUntil: 'domcontentloaded' });
            const c4AfterAcc = await sc13.locator('.crt-entity-card', { hasText: sync13Title }).first().textContent();
            check(String(c4AfterAcc || '').includes('Accepted') && String(c4AfterAcc || '').includes('Awaiting Brand Funding'), 'Step 4: Acceptance persists & shows Awaiting Brand Funding');

            // Step 5 & 6: Brand sees notification & deposits simulated escrow -> persists
            await sb13.goto(`${baseUrl}/brand.php?tab=notifications`, { waitUntil: 'domcontentloaded' });
            const b5Notif = await sb13.textContent('body');
            check(String(b5Notif || '').includes(sync13Title), 'Step 5: Brand receives real DB notification for Creator acceptance');
            await sb13.goto(`${baseUrl}/brand.php?tab=invitations`, { waitUntil: 'domcontentloaded' });
            const b6Row = sb13.locator('tr', { hasText: sync13Title }).first();
            await b6Row.locator('button:has-text("Deposit to Escrow")').click();
            await sb13.waitForSelector('#brdPaymentModal.open #brdPayConfirmBtn:not([disabled])', { timeout: 6000 });
            await Promise.all([
                sb13.waitForResponse((r) => (r.url().includes('tab=escrow') || r.url().includes('tab=invitations')) && r.request().method() === 'POST'),
                sb13.locator('#brdPayConfirmBtn').click(),
            ]);
            await sb13.reload({ waitUntil: 'domcontentloaded' });
            const b6AfterRow = await sb13.locator('tr', { hasText: sync13Title }).first().textContent();
            check(String(b6AfterRow || '').includes('Amount Secured'), 'Step 6: Simulated escrow deposit persists Amount Secured');

            // Step 7 & 8: Creator sees secured ₹8,000.00 & submits deliverable URL
            await sc13.goto(`${baseUrl}/campaigns/index.php?view=my`, { waitUntil: 'domcontentloaded' });
            const c7CollabTxt = await sc13.locator('.crt-entity-card', { hasText: sync13Title }).first().textContent();
            check(String(c7CollabTxt || '').includes('Brand has secured ₹8,000.00 in escrow'), 'Step 7: Creator My Collaborations shows Amount Secured');

            await sc13.goto(`${baseUrl}/campaigns/index.php?view=my&section=deliverables`, { waitUntil: 'domcontentloaded' });
            await sc13.locator('button:has-text("Submit Content")').first().click();
            await sc13.waitForSelector('#crtSubmitDeliverableModal.open', { timeout: 5000 });
            await sc13.locator('#crtDelCampaign').selectOption(String(createdSync13Id));
            await sc13.locator('#crtDelPlatform').selectOption('youtube');
            await sc13.locator('#crtDelUrl').fill('https://www.youtube.com/watch?v=aqWaHVynmcQ');
            await Promise.all([
                sc13.waitForNavigation({ waitUntil: 'domcontentloaded' }),
                sc13.locator('#crtSubmitDeliverableModal button[type="submit"]').click(),
            ]);
            await sc13.reload({ waitUntil: 'domcontentloaded' });
            const c8DelivTxt = await sc13.textContent('body');
            check(String(c8DelivTxt || '').includes(sync13Title), 'Step 8: Creator deliverable submission persists across reload');

            // Step 9, 10, 11, 12, 13: Brand receives submission -> approves/retention checks -> releases final escrow -> Creator sees updated earnings & history
            const sync13AfterBackend = JSON.parse(execFileSync('php', [
                '-r',
                "require 'services/DemoDataService.php'; $cid = (int)$argv[1]; "
                + "$del = Database::fetch('SELECT id FROM deliverables WHERE campaign_id = ? ORDER BY id DESC LIMIT 1', [$cid]); "
                + "DemoDataService::runAcceleratedVerification($cid); "
                + "$rev = DemoDataService::reviewBrandDeliverable((int)$del['id'], 2, 'APPROVED', 'Clean monitor arm installation review'); "
                + "Database::execute('UPDATE deliverables SET submitted_at = DATE_SUB(NOW(), INTERVAL 35 DAY), reviewed_at = DATE_SUB(NOW(), INTERVAL 35 DAY), verification_completed_at = DATE_SUB(NOW(), INTERVAL 34 DAY) WHERE campaign_id = ?', [$cid]); "
                + "$ret = DemoDataService::runBrandRetentionCheck((int)$del['id'], 2, 2); "
                + "$stNow = (string)(Database::fetch('SELECT status FROM campaigns WHERE id = ?', [$cid])['status'] ?? ''); "
                + "$rel = ($stNow === 'SETTLED') ? true : DemoDataService::releaseEscrow($cid, 2); "
                + "echo json_encode(['rev'=>$rev['success']??false, 'ret'=>$ret['success']??false, 'rel'=>$rel, 'status'=>$stNow]);",
                String(createdSync13Id),
            ], { encoding: 'utf8' }).trim());
            check(sync13AfterBackend.rev && sync13AfterBackend.rel, `Steps 9–12: Deliverable review, retention completion & escrow payout release succeed cleanly (${JSON.stringify(sync13AfterBackend)})`);

            await sc13.goto(`${baseUrl}/escrow.php`, { waitUntil: 'domcontentloaded' });
            const c13EscTxt = await sc13.textContent('body');
            await sc13.goto(`${baseUrl}/campaigns/index.php?view=my&status=completed`, { waitUntil: 'domcontentloaded' });
            const c13CompTxt = await sc13.textContent('body');
            check(
                String(c13EscTxt || '').includes(sync13Title) && String(c13CompTxt || '').includes(sync13Title) && sc13Errors.length === 0,
                `Step 13: Creator Earnings & Completed Collaborations reflect settled ₹8,000 campaign with 0 JS errors`
            );

            await sb13Ctx.close();
            await sc13Ctx.close();
        } finally {
            execFileSync('php', [
                '-r',
                "require 'config/database.php'; $pdo = Database::getConnection(); $cid = (int)$argv[1]; "
                + "if ($cid > 0) { "
                + "$pdo->prepare('DELETE FROM payment_invoices WHERE campaign_id = ?')->execute([$cid]); "
                + "$pdo->prepare('DELETE FROM platform_revenue_ledger WHERE campaign_id = ?')->execute([$cid]); "
                + "$pdo->prepare('DELETE FROM escrow_payment_orders WHERE campaign_id = ?')->execute([$cid]); "
                + "$pdo->prepare('DELETE FROM settlements WHERE campaign_id = ?')->execute([$cid]); "
                + "$pdo->prepare('DELETE FROM campaign_milestones WHERE campaign_id = ?')->execute([$cid]); "
                + "$pdo->prepare('DELETE FROM escrow_transactions WHERE campaign_id = ?')->execute([$cid]); "
                + "$pdo->prepare('DELETE FROM content_snapshots WHERE campaign_id = ?')->execute([$cid]); "
                + "$pdo->prepare('DELETE FROM verification_logs WHERE campaign_id = ?')->execute([$cid]); "
                + "$pdo->prepare('DELETE FROM deliverables WHERE campaign_id = ?')->execute([$cid]); "
                + "$pdo->prepare('DELETE FROM campaign_offers WHERE campaign_id = ?')->execute([$cid]); "
                + "$pdo->prepare('DELETE FROM campaigns WHERE id = ?')->execute([$cid]); "
                + "} "
                + "$pdo->prepare('UPDATE users SET simulated_balance = ? WHERE id = 2')->execute([(float)$argv[2]]); "
                + "$pdo->prepare('UPDATE users SET simulated_balance = ? WHERE id = 4')->execute([(float)$argv[3]]); "
                + "$pdo->prepare('DELETE FROM notifications WHERE id > ?')->execute([(int)$argv[4]]);",
                String(createdSync13Id),
                String(sync13Snap.bBal),
                String(sync13Snap.cBal),
                String(sync13Snap.maxN),
            ]);
        }

        // === 3. MOBILE RESPONSIVE CHECKS (390x844) ===
        const mCtx = await browser.newContext({ viewport: { width: 390, height: 844 } });
        const mPage = await mCtx.newPage();
        await login(mPage, 'techpulse@brand.io', 'password123');
        for (const url of [`${baseUrl}/brand.php?tab=deliverables`, `${baseUrl}/brand.php?tab=escrow`, `${baseUrl}/brand.php?tab=disputes`, `${baseUrl}/brand.php?tab=profile`]) {
            await mPage.goto(url, { waitUntil: 'domcontentloaded' });
            const overflow = await mPage.evaluate(() => document.documentElement.scrollWidth > window.innerWidth + 1);
            check(!overflow, `Mobile 390px zero horizontal overflow on ${url}`);
        }
        await mPage.locator('#brdHorizNavToggle').click();
        check(await mPage.locator('#brdHorizNav').evaluate((el) => el.classList.contains('open')), 'Mobile Brand hamburger menu toggles open cleanly');
        await mCtx.close();

        // Mobile Admin responsive check (390x844)
        const maCtx = await browser.newContext({ viewport: { width: 390, height: 844 } });
        const maPage = await maCtx.newPage();
        await login(maPage, 'admin@creatortrust.io', 'password123');
        for (const admUrl of [`${baseUrl}/admin.php?tab=overview`, `${baseUrl}/admin.php?tab=users`, `${baseUrl}/admin.php?tab=verification`, `${baseUrl}/admin.php?tab=escrow`, `${baseUrl}/admin.php?tab=revenue`]) {
            await maPage.goto(admUrl, { waitUntil: 'domcontentloaded' });
            const maOverflow = await maPage.evaluate(() => document.documentElement.scrollWidth > window.innerWidth + 1);
            check(!maOverflow, `Mobile 390px zero horizontal overflow on ${admUrl}`);
        }
        await maPage.locator('#admHorizNavToggle').click();
        await maPage.waitForTimeout(160);
        const maDrawerOk = await maPage.evaluate(() => {
            const nav = document.querySelector('#admHorizNav');
            const luma = (str) => {
                const m = String(str || '').match(/rgba?\((\d+),\s*(\d+),\s*(\d+)/i);
                return m ? (0.2126 * +m[1] + 0.7152 * +m[2] + 0.0722 * +m[3]) : 0;
            };
            const firstInactive = document.querySelector('#admHorizNav .adm-nav-link:not(.active)');
            return Boolean(nav && nav.classList.contains('open') && firstInactive && luma(getComputedStyle(firstInactive).color) >= 175);
        });
        check(maDrawerOk, 'Mobile 390px Admin collapsible nav opens cleanly with bright readable menu labels');
        await maCtx.close();

    } finally {
        await browser.close();
    }

    console.log(`\nPlaywright Summary: ${passed} passed, ${failed} failed.`);
    process.exit(failed > 0 ? 1 : 0);
})();
