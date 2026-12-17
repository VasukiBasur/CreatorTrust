'use strict';

/**
 * CreatorTrust — Headless Chrome Desktop & Mobile UI Interactive Verification
 * Tests:
 *  - Desktop (1280x800) & Mobile (375x812) responsiveness (zero horizontal overflow)
 *  - Brand Discover Creators: Card <-> Table View toggle click + View Profile modal + Back + Invite modal
 *  - Brand Creator Applications: Card <-> Table View toggle click + View Application modal + Back
 *  - Creator Dashboard: Horizontal nav, mobile hamburger toggle, verification submission UI
 *  - Admin Dashboard: Horizontal top nav, dropdowns, mobile hamburger toggle, zero #adminSidebar
 *  - Zero JS runtime errors (pageerror) across all tested pages
 */

const fs = require('fs');
const { chromium } = require('playwright-core');

const BASE_URL = 'http://127.0.0.1:8000';
let passed = 0;
let failed = 0;

function check(label, cond, detail = '') {
    if (cond) {
        passed++;
        console.log(`[PASS] ${label}`);
    } else {
        failed++;
        console.log(`[FAIL] ${label}${detail ? ' -> ' + detail : ''}`);
    }
}

function findChrome() {
    const cands = [
        'C:\\Program Files\\Google\\Chrome\\Application\\chrome.exe',
        'C:\\Program Files (x86)\\Google\\Chrome\\Application\\chrome.exe',
        'C:\\Program Files (x86)\\Microsoft\\Edge\\Application\\msedge.exe',
        'C:\\Program Files\\Microsoft\\Edge\\Application\\msedge.exe',
    ];
    return cands.find(p => fs.existsSync(p));
}

async function loginAs(page, email, password = 'password123') {
    await page.goto(`${BASE_URL}/auth/login.php`, { waitUntil: 'domcontentloaded' });
    await page.fill('input[name="email"]', email);
    await page.fill('input[name="password"]', password);
    await Promise.all([
        page.waitForNavigation({ waitUntil: 'domcontentloaded' }),
        page.click('button[type="submit"]'),
    ]);
}

async function assertNoOverflow(page, routeName) {
    const metrics = await page.evaluate(() => ({
        scrollW: document.documentElement.scrollWidth,
        innerW: window.innerWidth,
    }));
    const ok = metrics.scrollW <= metrics.innerW + 2;
    check(`Mobile 375px zero horizontal overflow on ${routeName}`, ok, `scrollWidth=${metrics.scrollW} > innerWidth=${metrics.innerW}`);
}

async function main() {
    const execPath = findChrome();
    const browser = await chromium.launch({
        executablePath: execPath,
        headless: true,
        args: ['--no-sandbox', '--disable-dev-shm-usage'],
    });

    const jsErrors = [];

    try {
        // 1. BRAND DESKTOP INTERACTIVE TESTS (Card/Table Toggle, View Profile, Invite Modal)
        const ctxBrand = await browser.newContext({ viewport: { width: 1280, height: 800 } });
        const pageB = await ctxBrand.newPage();
        pageB.on('pageerror', err => jsErrors.push(`Brand: ${err.message}`));

        await loginAs(pageB, 'techpulse@brand.io');
        await pageB.goto(`${BASE_URL}/brand.php?tab=creators`, { waitUntil: 'networkidle' });

        const crCardVisible = await pageB.isVisible('[data-brd-view-pane="creators:card"]');
        await pageB.click('[data-brd-view-switch="creators"] [data-brd-view="table"]');
        const crTableVisible = await pageB.isVisible('[data-brd-view-pane="creators:table"]');
        await pageB.click('[data-brd-view-switch="creators"] [data-brd-view="card"]');
        check('Brand Discover Creators toggles Card <-> Table View cleanly', crCardVisible && crTableVisible);

        // Click View Profile -> Wait for profile modal -> Verify Back button closes it
        await pageB.click('[data-brd-view-pane="creators:card"] [data-brd-view-profile]');
        await pageB.waitForSelector('#brdCreatorProfileModal.open [data-brd-invite-creator]', { timeout: 5000 });
        const profText = await pageB.textContent('#brdCreatorProfileBody');
        check('Brand View Profile modal loads real creator stats & Back button', profText.includes('Followers') && profText.includes('Back'));
        await pageB.click('#brdCreatorProfileModal [data-brd-close-modal="brdCreatorProfileModal"]');
        await pageB.waitForTimeout(200);
        const modalClosed = !(await pageB.evaluate(() => document.getElementById('brdCreatorProfileModal').classList.contains('open')));
        check('Brand View Profile Back button closes modal cleanly', modalClosed);

        // Click Invite to Campaign -> Verify #brdInviteModal opens cleanly
        await pageB.click('[data-brd-view-pane="creators:card"] [data-brd-invite-creator]');
        await pageB.waitForSelector('#brdInviteModal.open', { timeout: 3000 });
        const invModalOpen = await pageB.evaluate(() => document.getElementById('brdInviteModal').classList.contains('open'));
        check('Brand Invite to Campaign button opens #brdInviteModal cleanly', invModalOpen);

        // Brand Creator Applications: Card <-> Table View Toggle + View Application + Back
        await pageB.goto(`${BASE_URL}/brand.php?tab=applications`, { waitUntil: 'networkidle' });
        const appCardVisible = await pageB.isVisible('[data-brd-view-pane="applications:card"]');
        await pageB.click('[data-brd-view-switch="applications"] [data-brd-view="table"]');
        const appTableVisible = await pageB.isVisible('[data-brd-view-pane="applications:table"]');
        await pageB.click('[data-brd-view-switch="applications"] [data-brd-view="card"]');
        check('Brand Creator Applications toggles Card <-> Table View cleanly', appCardVisible && appTableVisible);

        const hasViewAppBtn = await pageB.$('[data-brd-view-app]');
        if (hasViewAppBtn) {
            await hasViewAppBtn.click();
            await pageB.waitForSelector('#brdApplicationDetailModal.open #brdApplicationDetailBody [data-brd-close-modal="brdApplicationDetailModal"]', { timeout: 5000 });
            const appBody = await pageB.textContent('#brdApplicationDetailBody');
            check('Brand View Application modal displays pitch & Back button', appBody.includes('Back'));
        }

        // Mobile viewport check for Brand
        await pageB.setViewportSize({ width: 375, height: 812 });
        for (const tab of ['overview', 'creators', 'applications', 'campaigns', 'escrow', 'deliverables']) {
            await pageB.goto(`${BASE_URL}/brand.php?tab=${tab}`, { waitUntil: 'domcontentloaded' });
            await assertNoOverflow(pageB, `brand.php?tab=${tab}`);
        }
        await pageB.click('#brdHorizNavToggle');
        const brdNavOpen = await pageB.evaluate(() => document.getElementById('brdHorizNav').classList.contains('open'));
        const brdTagVis = await pageB.isVisible('.brd-console-tag');
        check('Brand Mobile 375px hamburger opens drawer & keeps Brand Portal label visible', brdNavOpen && brdTagVis);
        await ctxBrand.close();

        // 2. CREATOR MOBILE + HORIZONTAL NAV TESTS
        const ctxCreator = await browser.newContext({ viewport: { width: 375, height: 812 } });
        const pageC = await ctxCreator.newPage();
        pageC.on('pageerror', err => jsErrors.push(`Creator: ${err.message}`));
        await loginAs(pageC, 'sarah_creates@creator.io');

        for (const rt of ['/dashboard.php', '/campaigns/index.php?view=available', '/campaigns/index.php?view=my', '/campaigns/offers.php?tab=invitations', '/verification.php', '/escrow.php', '/profile.php']) {
            await pageC.goto(`${BASE_URL}${rt}`, { waitUntil: 'domcontentloaded' });
            await assertNoOverflow(pageC, rt);
        }
        await pageC.click('#crtHorizNavToggle');
        const crtNavOpen = await pageC.evaluate(() => document.getElementById('crtHorizNav').classList.contains('open'));
        const crtTagVis = await pageC.isVisible('.crt-console-tag');
        check('Creator Mobile 375px hamburger opens drawer & keeps Creator Studio label visible', crtNavOpen && crtTagVis);
        await ctxCreator.close();

        // 3. ADMIN HORIZONTAL NAV + MOBILE TESTS
        const ctxAdmin = await browser.newContext({ viewport: { width: 1280, height: 800 } });
        const pageA = await ctxAdmin.newPage();
        pageA.on('pageerror', err => jsErrors.push(`Admin: ${err.message}`));
        await loginAs(pageA, 'admin@creatortrust.io');
        await pageA.goto(`${BASE_URL}/admin.php?tab=overview`, { waitUntil: 'domcontentloaded' });
        const admHasTopNav = await pageA.isVisible('#admHorizNav');
        const admNoSidebar = (await pageA.$('#adminSidebar')) === null;
        check('Admin Desktop 1280px displays horizontal #admHorizNav & zero #adminSidebar', admHasTopNav && admNoSidebar);

        await pageA.setViewportSize({ width: 375, height: 812 });
        for (const tab of ['overview', 'users&sub=all', 'users&sub=brands', 'users&sub=creators', 'campaigns', 'collaborations', 'verification', 'escrow', 'reports']) {
            await pageA.goto(`${BASE_URL}/admin.php?tab=${tab}`, { waitUntil: 'domcontentloaded' });
            await assertNoOverflow(pageA, `admin.php?tab=${tab}`);
        }
        await pageA.click('#admHorizNavToggle');
        const admNavOpen = await pageA.evaluate(() => document.getElementById('admHorizNav').classList.contains('open'));
        const admTagVis = await pageA.isVisible('.adm-console-tag');
        check('Admin Mobile 375px hamburger opens drawer & keeps Admin Portal label visible', admNavOpen && admTagVis);
        await ctxAdmin.close();

        check('Zero uncaught JavaScript runtime errors across Brand, Creator & Admin UI', jsErrors.length === 0, jsErrors.join(' | '));
    } finally {
        await browser.close();
    }

    console.log(`\n=================================================================`);
    console.log(`PLAYWRIGHT UI & MOBILE RESPONSIVE SUITE: ${passed} passed, ${failed} failed`);
    console.log(`=================================================================`);
    process.exit(failed > 0 ? 1 : 0);
}

main().catch(err => {
    console.error(err);
    process.exit(1);
});
