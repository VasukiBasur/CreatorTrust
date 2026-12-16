'use strict';

/**
 * CreatorTrust — Headless Browser Screenshot Capture Automation (Playwright + Chrome/Chromium)
 * - Normalizes platform URLs (canonical Instagram Reel/Post URLs without tracking query noise).
 * - Performs SSRF-safe public navigation & safe redirect checks.
 * - Handles ordinary cookie consent banners & dismissible public overlays cleanly without bypassing login/CAPTCHA.
 * - Retries transient load failures with bounded timeouts and detailed diagnostics.
 * - Distinguishes CAPTURED, LOGIN_REQUIRED, BOT_PROTECTION, CAPTURE_UNAVAILABLE, and FAILED honestly.
 */

const fs = require('fs');
const path = require('path');
const dns = require('dns').promises;
const net = require('net');
const { chromium } = require('playwright-core');

function parseArgs(argv) {
    const out = {};
    for (const arg of argv.slice(2)) {
        if (arg.startsWith('--url=')) out.url = arg.slice(6);
        else if (arg.startsWith('--out=')) out.out = arg.slice(6);
        else if (arg.startsWith('--timeout=')) out.timeout = parseInt(arg.slice(10), 10) || 18000;
    }
    return out;
}

function normalizeTargetUrl(rawUrl) {
    const trimmed = String(rawUrl || '').trim();
    const u = new URL(trimmed);
    const hostLow = u.hostname.toLowerCase();
    let platform = 'social';
    let wasNormalized = false;

    if (hostLow === 'instagram.com' || hostLow === 'www.instagram.com' || hostLow === 'm.instagram.com') {
        platform = 'instagram';
        if (u.hostname !== 'www.instagram.com') {
            u.hostname = 'www.instagram.com';
            wasNormalized = true;
        }
        const origSearch = u.search;
        const origHash = u.hash;
        u.search = '';
        u.hash = '';
        if (origSearch || origHash) wasNormalized = true;

        const cleanPath = u.pathname.replace(/\/+$/, '');
        let m;
        if ((m = cleanPath.match(/^\/reels\/([A-Za-z0-9_-]+)$/i))) {
            u.pathname = `/reel/${m[1]}/`;
            wasNormalized = true;
        } else if ((m = cleanPath.match(/^\/(reel|p|tv)\/([A-Za-z0-9_-]+)$/i))) {
            const canonPath = `/${m[1].toLowerCase()}/${m[2]}/`;
            if (u.pathname !== canonPath) wasNormalized = true;
            u.pathname = canonPath;
        } else if ((m = cleanPath.match(/^\/([A-Za-z0-9_.]+)\/(reel|p|tv)\/([A-Za-z0-9_-]+)$/i))) {
            u.pathname = `/${m[2].toLowerCase()}/${m[3]}/`;
            wasNormalized = true;
        }
    } else if (hostLow.includes('youtube.com') || hostLow === 'youtu.be') {
        platform = 'youtube';
    }

    return {
        normalizedUrl: u.toString(),
        platform,
        wasNormalized,
    };
}

function isPrivateOrReservedIp(ip) {
    if (!ip || !net.isIP(ip)) return true;
    const low = ip.toLowerCase();
    if (low.startsWith('::ffff:')) {
        return isPrivateOrReservedIp(low.slice(7));
    }
    if (net.isIPv6(low)) {
        return (
            low === '::1' ||
            low === '::' ||
            low.startsWith('fe80:') ||
            low.startsWith('fc') ||
            low.startsWith('fd')
        );
    }
    const parts = low.split('.').map(Number);
    if (parts.length !== 4 || parts.some(n => Number.isNaN(n))) return true;
    const [a, b] = parts;
    if (a === 0 || a === 10 || a === 127) return true;
    if (a === 169 && b === 254) return true;
    if (a === 172 && b >= 16 && b <= 31) return true;
    if (a === 192 && b === 168) return true;
    if (a === 100 && b >= 64 && b <= 127) return true;
    if (a >= 224) return true;
    return false;
}

async function verifyHostnameSafe(hostname) {
    const cleanHost = String(hostname || '').trim().toLowerCase();
    if (!cleanHost || cleanHost === 'localhost') {
        throw new Error(`Blocked unsafe host '${cleanHost}'`);
    }
    if (net.isIP(cleanHost)) {
        if (isPrivateOrReservedIp(cleanHost)) {
            throw new Error(`SSRF blocked private/reserved IP ${cleanHost}`);
        }
        return cleanHost;
    }
    const records = await dns.lookup(cleanHost, { all: true });
    if (!records || records.length === 0) {
        throw new Error(`DNS resolution failed for ${cleanHost}`);
    }
    for (const r of records) {
        if (isPrivateOrReservedIp(r.address)) {
            throw new Error(`SSRF blocked private/reserved IP ${r.address} for ${cleanHost}`);
        }
    }
    return records[0].address;
}

function resolveBrowserExecutable() {
    const candidates = [
        process.env.CREATORTRUST_CHROME_PATH,
        'C:\\Program Files\\Google\\Chrome\\Application\\chrome.exe',
        'C:\\Program Files (x86)\\Google\\Chrome\\Application\\chrome.exe',
        'C:\\Program Files (x86)\\Microsoft\\Edge\\Application\\msedge.exe',
        'C:\\Program Files\\Microsoft\\Edge\\Application\\msedge.exe',
        '/usr/bin/chromium',
        '/usr/bin/chromium-browser',
        '/usr/bin/google-chrome',
    ].filter(Boolean);
    for (const c of candidates) {
        if (fs.existsSync(c)) return c;
    }
    return undefined;
}

async function dismissOrdinaryOverlays(page, isInstagram, logs) {
    let dismissedCookie = false;
    let dismissedPromoModal = false;

    // 1. Ordinary cookie consent banners (never bypasses login or CAPTCHA)
    const cookieTexts = [
        'Decline optional cookies',
        'Only allow essential cookies',
        'Allow all cookies',
        'Accept all',
        'Reject all',
    ];
    for (const txt of cookieTexts) {
        const btn = page.locator(`button:has-text("${txt}"), [role="button"]:has-text("${txt}")`).first();
        if (await btn.isVisible({ timeout: 350 }).catch(() => false)) {
            await btn.click({ timeout: 1500 }).catch(() => {});
            dismissedCookie = true;
            logs.push(`Dismissed cookie consent prompt (${txt}).`);
            await page.waitForTimeout(900);
            break;
        }
    }

    if (isInstagram) {
        // 2. Dismiss ordinary "Never miss a post from ..." overlay ONLY when public Reel/post DOM already exists behind it
        const preDom = await page.evaluate(() => {
            const dlg = document.querySelector('[role="dialog"]');
            const hasPwd = !!document.querySelector('input[type="password"], input[name="username"], input[name="password"]');
            const dlgText = dlg ? String(dlg.innerText || '').toLowerCase() : '';
            const hasCaptcha = dlgText.includes('captcha') || dlgText.includes('verify you are human') || dlgText.includes('security check');
            const hasVideo = !!document.querySelector('video');
            const hasMediaImg = Array.from(document.querySelectorAll('img')).some(i => i.complete && i.naturalWidth >= 160);
            return {
                hasDialog: !!dlg,
                hasPwd,
                hasCaptcha,
                hasPublicBehind: hasVideo || hasMediaImg,
            };
        }).catch(() => ({ hasDialog: false, hasPwd: false, hasCaptcha: false, hasPublicBehind: false }));

        if (preDom.hasDialog && !preDom.hasPwd && !preDom.hasCaptcha && preDom.hasPublicBehind) {
            const closeSelectors = [
                '[role="dialog"] button:has(svg[aria-label="Close"])',
                '[role="dialog"] [role="button"]:has(svg[aria-label="Close"])',
                '[role="dialog"] [aria-label="Close"]',
                '[role="dialog"] button:has(svg)',
                '[role="dialog"] div[role="button"]:has(svg)',
            ];
            for (const sel of closeSelectors) {
                const closeEl = page.locator(sel).first();
                if (await closeEl.isVisible({ timeout: 350 }).catch(() => false)) {
                    await closeEl.click({ timeout: 1500 }).catch(() => {});
                    dismissedPromoModal = true;
                    logs.push('Closed non-blocking Instagram promo popup over public Reel content.');
                    await page.waitForTimeout(1100);
                    break;
                }
            }
        }
    }

    return { dismissedCookie, dismissedPromoModal };
}

async function runSingleCaptureAttempt(context, targetUrl, outPath, timeoutMs, isInstagram, logs) {
    const page = await context.newPage();
    page.setDefaultTimeout(timeoutMs);
    let httpCode = 0;
    let finalUrl = targetUrl;
    let pageTitle = '';

    try {
        logs.push(`Navigating to ${targetUrl} (timeout=${timeoutMs}ms).`);
        const response = await page.goto(targetUrl, { waitUntil: 'domcontentloaded', timeout: timeoutMs });
        await page.waitForLoadState('load', { timeout: isInstagram ? 6000 : 3500 }).catch(() => {});

        if (isInstagram) {
            await page.waitForLoadState('networkidle', { timeout: 6500 }).catch(() => {});
            await page.waitForSelector('video, main img, article, [role="dialog"]', { timeout: 5000 }).catch(() => {});
            await page.waitForTimeout(2200);
        } else {
            await page.waitForTimeout(1100);
        }

        httpCode = response ? response.status() : 0;
        finalUrl = page.url();
        pageTitle = await page.title().catch(() => '');

        const overlays = await dismissOrdinaryOverlays(page, isInstagram, logs);
        if (isInstagram && (overlays.dismissedCookie || overlays.dismissedPromoModal)) {
            await page.waitForTimeout(600);
        }

        // Wait briefly for visible media decoding
        await page.evaluate(async () => {
            const imgs = Array.from(document.querySelectorAll('img')).slice(0, 12);
            await Promise.all(imgs.map(img => {
                if (img.complete) return Promise.resolve();
                return new Promise(res => {
                    const t = setTimeout(res, 2000);
                    img.addEventListener('load', () => { clearTimeout(t); res(); }, { once: true });
                    img.addEventListener('error', () => { clearTimeout(t); res(); }, { once: true });
                });
            }));
        }).catch(() => {});

        const domEval = await page.evaluate(() => {
            const docEl = document.documentElement;
            const body = document.body;
            const text = body ? String(body.innerText || '').slice(0, 4000) : '';
            const h = Math.max(docEl ? docEl.scrollHeight : 0, body ? body.scrollHeight : 0, 800);
            const videos = Array.from(document.querySelectorAll('video')).map(v => ({
                w: v.clientWidth || 0,
                h: v.clientHeight || 0,
                ready: v.readyState || 0,
                hasPoster: !!(v.poster && v.poster.length > 0),
            }));
            const readyVideos = videos.filter(v => v.w >= 120 && v.h >= 120);
            const loadedImgs = Array.from(document.querySelectorAll('img')).filter(i => i.complete && i.naturalWidth >= 140 && i.naturalHeight >= 140);
            const mediaImgsNonAvatar = loadedImgs.filter(i => !String(i.alt || '').toLowerCase().includes('profile picture'));
            const hasPasswordInput = !!document.querySelector('input[type="password"], input[name="password"]');
            const dlg = document.querySelector('[role="dialog"]');
            const dlgText = dlg ? String(dlg.innerText || '').toLowerCase() : '';
            const hasBlockingDialog = !!(dlg && (dlgText.includes('log in') || dlgText.includes('sign up') || hasPasswordInput));
            const visibleLen = text.replace(/\s+/g, ' ').trim().length;
            const ogImage = document.querySelector('meta[property="og:image"]')?.content || '';
            const ogTitle = document.querySelector('meta[property="og:title"]')?.content || '';

            return {
                text,
                scrollHeight: h,
                videoCount: videos.length,
                readyVideoCount: readyVideos.length,
                loadedImgCount: loadedImgs.length,
                mediaImgNonAvatarCount: mediaImgsNonAvatar.length,
                hasPasswordInput,
                hasBlockingDialog,
                visibleLen,
                hasOgMetadata: !!(ogImage || ogTitle),
            };
        });

        const lowText = (domEval.text + ' ' + pageTitle).toLowerCase();
        const lowUrl = finalUrl.toLowerCase();

        // 1. Confirmed content removal check (prioritize explicit 404/unavailable markers)
        const isRemoved =
            httpCode === 404 ||
            httpCode === 410 ||
            lowText.includes("video isn't available anymore") ||
            lowText.includes('this video is unavailable') ||
            lowText.includes("sorry, this page isn't available") ||
            lowText.includes("page isn't available") ||
            lowText.includes('this page is not available') ||
            lowText.includes("post isn't available") ||
            lowText.includes('post isn’t available') ||
            lowText.includes("reel isn't available") ||
            lowText.includes("content isn't available") ||
            lowText.includes('the link you followed may be broken') ||
            lowText.includes('this account doesn’t exist') ||
            lowText.includes("this account doesn't exist") ||
            lowText.includes('hmm...this page doesn’t exist');

        if (isRemoved) {
            logs.push(`Detected removed/missing content marker (HTTP ${httpCode}).`);
            return {
                retryable: false,
                payload: {
                    status: 'CAPTURE_UNAVAILABLE',
                    captureOutcome: 'CAPTURE_UNAVAILABLE',
                    removed: true,
                    httpCode: httpCode || 404,
                    finalUrl,
                    pageTitle,
                    dismissedOverlay: overlays.dismissedCookie || overlays.dismissedPromoModal,
                    reelContentLoaded: false,
                    reason: `Content appears removed or missing on platform (${httpCode || 'unavailable page marker'}).`,
                },
            };
        }

        // 2. CAPTCHA / Anti-Bot Protection check (never bypass!)
        const hasBotGate =
            httpCode === 403 ||
            httpCode === 429 ||
            lowUrl.includes('/challenge/') ||
            lowText.includes('verify you are human') ||
            lowText.includes('confirm you’re not a bot') ||
            lowText.includes("confirm you're not a bot") ||
            lowText.includes('automated behavior') ||
            lowText.includes('suspicious activity') ||
            lowText.includes('g-recaptcha') ||
            lowText.includes('hcaptcha') ||
            lowText.includes('cf-turnstile');

        if (hasBotGate) {
            logs.push(`Detected anti-bot / rate-limit / CAPTCHA gate (HTTP ${httpCode}).`);
            return {
                retryable: false,
                payload: {
                    status: 'CAPTURE_UNAVAILABLE',
                    captureOutcome: 'BOT_PROTECTION',
                    removed: false,
                    httpCode,
                    finalUrl,
                    pageTitle,
                    dismissedOverlay: overlays.dismissedCookie || overlays.dismissedPromoModal,
                    reelContentLoaded: false,
                    reason: httpCode === 429
                        ? 'Platform rate limit (HTTP 429) prevented automated browser screenshot.'
                        : 'CAPTCHA / automated browser protection encountered; stopped safely without bypass.',
                },
            };
        }

        // 3. Login Required check (never bypass authentication!)
        const isLoginRedirect =
            lowUrl.includes('/accounts/login') ||
            lowUrl.includes('accounts.google.com') ||
            lowUrl.includes('/login?') ||
            lowUrl.includes('/checkpoint/');

        const hasReelContentLoaded = isInstagram
            ? ((domEval.readyVideoCount > 0 || domEval.mediaImgNonAvatarCount > 0) && !domEval.hasBlockingDialog && !domEval.hasPasswordInput)
            : (domEval.loadedImgCount > 0 || domEval.videoCount > 0 || domEval.visibleLen > 80);

        // Explicit rate-limit / soft challenge strings Instagram sometimes shows with HTTP 200
        if (lowText.includes('please wait a few minutes before you try again') || lowText.includes('try again later')) {
            logs.push('Detected Instagram temporary rate-limit message.');
            return {
                retryable: false,
                payload: {
                    status: 'CAPTURE_UNAVAILABLE',
                    captureOutcome: 'BOT_PROTECTION',
                    removed: false,
                    httpCode,
                    finalUrl,
                    pageTitle,
                    dismissedOverlay: overlays.dismissedCookie || overlays.dismissedPromoModal,
                    reelContentLoaded: false,
                    reason: 'Instagram rate limit ("please wait a few minutes") blocked automated capture.',
                },
            };
        }

        const hasExplicitLoginCopy =
            lowText.includes('log in to continue') ||
            lowText.includes('log in to see photos and videos') ||
            lowText.includes('sign up to see photos and videos') ||
            lowText.includes('log in to instagram');

        const isLoginWall =
            isLoginRedirect ||
            httpCode === 401 ||
            domEval.hasPasswordInput ||
            (isInstagram && domEval.hasBlockingDialog) ||
            (isInstagram && !hasReelContentLoaded && hasExplicitLoginCopy);

        if (isLoginWall) {
            logs.push(`Detected authentication / login wall (finalUrl=${finalUrl}, blockingDialog=${domEval.hasBlockingDialog}, pwd=${domEval.hasPasswordInput}).`);
            return {
                retryable: false,
                payload: {
                    status: 'CAPTURE_UNAVAILABLE',
                    captureOutcome: 'LOGIN_REQUIRED',
                    removed: false,
                    httpCode,
                    finalUrl,
                    pageTitle,
                    dismissedOverlay: overlays.dismissedCookie || overlays.dismissedPromoModal,
                    reelContentLoaded: false,
                    reason: 'Instagram login wall or authentication gate blocked unauthenticated browser capture.',
                },
            };
        }

        if (httpCode >= 500 || httpCode === 0) {
            logs.push(`Transient HTTP ${httpCode} encountered.`);
            return {
                retryable: true,
                payload: {
                    status: 'CAPTURE_UNAVAILABLE',
                    captureOutcome: 'CAPTURE_UNAVAILABLE',
                    removed: false,
                    httpCode,
                    finalUrl,
                    pageTitle,
                    dismissedOverlay: overlays.dismissedCookie || overlays.dismissedPromoModal,
                    reelContentLoaded: false,
                    reason: `Temporary platform error or unreachable response (HTTP ${httpCode}).`,
                },
            };
        }

        if (isInstagram && !hasReelContentLoaded) {
            logs.push(`Instagram DOM did not confirm loaded Reel media yet (videos=${domEval.readyVideoCount}, mediaImgs=${domEval.mediaImgNonAvatarCount}).`);
            return {
                retryable: true,
                payload: {
                    status: 'CAPTURE_UNAVAILABLE',
                    captureOutcome: 'CAPTURE_UNAVAILABLE',
                    removed: false,
                    httpCode,
                    finalUrl,
                    pageTitle,
                    dismissedOverlay: overlays.dismissedCookie || overlays.dismissedPromoModal,
                    reelContentLoaded: false,
                    reason: 'Public Instagram Reel media did not render within the timeout window.',
                },
            };
        }

        // 4. Genuine public content is visible -> capture real PNG screenshot
        const maxFullPageHeight = isInstagram ? 1600 : 6000;
        const useFullPage = !isInstagram && domEval.scrollHeight <= maxFullPageHeight;
        if (useFullPage) {
            await page.screenshot({ path: outPath, fullPage: true, type: 'png' });
        } else {
            await page.screenshot({
                path: outPath,
                fullPage: false,
                clip: isInstagram
                    ? { x: 0, y: 0, width: 1280, height: 800 }
                    : { x: 0, y: 0, width: 1280, height: Math.min(domEval.scrollHeight, maxFullPageHeight) },
                type: 'png',
            });
        }

        const stat = fs.statSync(outPath);
        if (!stat || stat.size < 100) {
            throw new Error('Captured screenshot file is empty.');
        }

        logs.push(`Screenshot captured cleanly (${stat.size} bytes, videos=${domEval.readyVideoCount}, imgs=${domEval.loadedImgCount}).`);
        return {
            retryable: false,
            payload: {
                status: 'CAPTURED',
                captureOutcome: 'CAPTURED',
                removed: false,
                httpCode,
                finalUrl,
                pageTitle,
                fullPage: useFullPage,
                scrollHeight: domEval.scrollHeight,
                mediaCount: domEval.readyVideoCount + domEval.loadedImgCount,
                visibleTextLength: domEval.visibleLen,
                dismissedOverlay: overlays.dismissedCookie || overlays.dismissedPromoModal,
                reelContentLoaded: hasReelContentLoaded,
                filePath: outPath,
                fileSize: stat.size,
            },
        };
    } catch (err) {
        const msg = err && err.message ? err.message.slice(0, 180) : 'Timeout or network issue';
        logs.push(`Attempt error: ${msg}`);
        return {
            retryable: true,
            payload: {
                status: 'CAPTURE_UNAVAILABLE',
                captureOutcome: 'CAPTURE_UNAVAILABLE',
                removed: false,
                httpCode,
                finalUrl,
                pageTitle,
                reelContentLoaded: false,
                reason: `Headless browser navigation error: ${msg}`,
            },
        };
    } finally {
        await page.close().catch(() => {});
    }
}

async function main() {
    const tStart = Date.now();
    const args = parseArgs(process.argv);
    const rawUrl = String(args.url || '').trim();
    const outPath = String(args.out || '').trim();
    const baseTimeout = args.timeout || 18000;
    const logs = [];

    if (!rawUrl || !outPath) {
        console.log(JSON.stringify({ status: 'FAILED', captureOutcome: 'CAPTURE_UNAVAILABLE', reason: 'Missing --url or --out parameter.' }));
        process.exit(1);
    }

    let norm;
    let parsed;
    try {
        norm = normalizeTargetUrl(rawUrl);
        parsed = new URL(norm.normalizedUrl);
        if (norm.wasNormalized) {
            logs.push(`Normalized URL: ${rawUrl} -> ${norm.normalizedUrl}`);
        }
    } catch {
        console.log(JSON.stringify({ status: 'FAILED', captureOutcome: 'CAPTURE_UNAVAILABLE', reason: 'Malformed URL format.' }));
        process.exit(0);
    }

    if (parsed.protocol !== 'https:') {
        console.log(JSON.stringify({ status: 'FAILED', captureOutcome: 'CAPTURE_UNAVAILABLE', reason: 'Only HTTPS URLs are permitted for capture.' }));
        process.exit(0);
    }

    let resolvedIp = '';
    try {
        resolvedIp = await verifyHostnameSafe(parsed.hostname);
    } catch (err) {
        console.log(JSON.stringify({ status: 'CAPTURE_UNAVAILABLE', captureOutcome: 'CAPTURE_UNAVAILABLE', reason: err.message || 'SSRF/DNS validation failed.' }));
        process.exit(0);
    }

    const outDir = path.dirname(outPath);
    if (!fs.existsSync(outDir)) {
        fs.mkdirSync(outDir, { recursive: true });
    }

    const isInstagram = norm.platform === 'instagram';
    const perAttemptTimeout = isInstagram ? Math.max(baseTimeout, 24000) : baseTimeout;
    const maxAttempts = isInstagram ? 2 : 1;

    let browser = null;
    try {
        const exePath = resolveBrowserExecutable();
        const launchOpts = {
            headless: true,
            args: [
                '--no-sandbox',
                '--disable-setuid-sandbox',
                '--disable-dev-shm-usage',
                '--disable-gpu',
                '--mute-audio',
                '--autoplay-policy=user-gesture-required',
            ],
        };
        if (exePath) {
            launchOpts.executablePath = exePath;
        }
        browser = await chromium.launch(launchOpts);
        const context = await browser.newContext({
            viewport: { width: 1280, height: 800 },
            userAgent: 'Mozilla/5.0 (Windows NT 10.0; Win64; x64) AppleWebKit/537.36 (KHTML, like Gecko) Chrome/126.0.0.0 Safari/537.36',
            locale: 'en-US',
            ignoreHTTPSErrors: false,
        });

        // Guard redirects/subresources against private IPs or unsafe protocols
        await context.route('**/*', async (route) => {
            const req = route.request();
            const rUrl = req.url();
            if (!rUrl.startsWith('https://') && !rUrl.startsWith('http://') && !rUrl.startsWith('data:') && !rUrl.startsWith('blob:')) {
                return route.abort();
            }
            if (req.isNavigationRequest() && (rUrl.startsWith('https://') || rUrl.startsWith('http://'))) {
                try {
                    const uObj = new URL(rUrl);
                    await verifyHostnameSafe(uObj.hostname);
                } catch {
                    return route.abort();
                }
            }
            return route.continue();
        });

        let finalResult = null;
        let attemptsUsed = 0;
        for (let attempt = 1; attempt <= maxAttempts; attempt++) {
            attemptsUsed = attempt;
            logs.push(`Attempt ${attempt}/${maxAttempts} starting.`);
            const res = await runSingleCaptureAttempt(context, norm.normalizedUrl, outPath, perAttemptTimeout, isInstagram, logs);
            finalResult = res.payload;
            if (!res.retryable || attempt >= maxAttempts) {
                break;
            }
            logs.push(`Retrying after transient failure (${finalResult.reason || 'incomplete render'})...`);
            await new Promise(r => setTimeout(r, 1200));
        }

        console.log(JSON.stringify({
            ...finalResult,
            resolvedIp,
            normalizedUrl: norm.normalizedUrl,
            wasNormalized: norm.wasNormalized,
            attempts: attemptsUsed,
            durationMs: Date.now() - tStart,
            logs,
        }));
    } catch (err) {
        console.log(JSON.stringify({
            status: 'CAPTURE_UNAVAILABLE',
            captureOutcome: 'CAPTURE_UNAVAILABLE',
            removed: false,
            httpCode: 0,
            resolvedIp,
            normalizedUrl: norm.normalizedUrl,
            durationMs: Date.now() - tStart,
            logs,
            reason: `Headless browser launch error: ${err && err.message ? err.message.slice(0, 180) : 'Unknown error'}`,
        }));
    } finally {
        if (browser) {
            await browser.close().catch(() => {});
        }
    }
}

main();
