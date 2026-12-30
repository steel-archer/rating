#!/usr/bin/env node
/**
 * Opens pages dumped by tests/Preview/PreviewDumpTest.php in system Chrome
 * at several viewport widths, takes screenshots and runs simple mobile checks.
 *
 * The dumped HTML is served by request interception at its original URL on the
 * dev server origin, so CSS, JS (importmap) and fonts come from the live dev
 * stack and no temporary files are put into public/.
 *
 * Usage: node preview.mjs [--base URL] [--widths 360,390,768,1280]
 *                         [--only substring] [--strict] [--menu]
 *
 * --menu additionally taps the burger button and the first dropdown of the
 * header and saves a viewport screenshot of that state (<page>__menu.png).
 */
import { chromium } from 'playwright-core';
import { mkdir, readFile, rm, writeFile } from 'node:fs/promises';
import { dirname, resolve } from 'node:path';
import { fileURLToPath } from 'node:url';

const root = resolve(dirname(fileURLToPath(import.meta.url)), '../..');
const previewDir = resolve(root, 'var/preview');
const shotsDir = resolve(previewDir, 'shots');

const args = process.argv.slice(2);
const option = (name, fallback) => {
    const index = args.indexOf(`--${name}`);
    return index >= 0 ? args[index + 1] : fallback;
};
const base = option('base', 'http://localhost:8080').replace(/\/$/, '');
const widths = option('widths', '360,390,768,1280').split(',').map(Number);
const only = option('only', '');
const strict = args.includes('--strict');
const menu = args.includes('--menu');

const dumped = JSON.parse(await readFile(resolve(previewDir, 'manifest.json'), 'utf8'))
    .filter((page) => page.status === 200);
// Turbo Frame fragments are not pages: they are only served to the frames.
const manifest = dumped
    .filter((page) => !page.frame)
    .filter((page) => `${page.role}__${page.name}`.includes(only));

if (manifest.length === 0) {
    console.error('No pages to check. Run ./bin/preview.sh dump first.');
    process.exit(1);
}

/** Collects problems that are easy to detect without a human eye. */
const inspect = () => {
    const visible = (element) => {
        const rect = element.getBoundingClientRect();
        const style = getComputedStyle(element);
        return rect.width > 0 && rect.height > 0 && style.visibility !== 'hidden' && style.display !== 'none';
    };
    const label = (element) => {
        const classes = typeof element.className === 'string' && element.className.trim()
            ? '.' + element.className.trim().split(/\s+/).join('.')
            : '';
        return element.tagName.toLowerCase() + classes;
    };
    const viewport = document.documentElement.clientWidth;
    const overflowing = [];
    for (const element of document.body.querySelectorAll('*')) {
        if (!visible(element)) {
            continue;
        }
        // Elements inside a horizontal scroller are allowed to be wider.
        if (element.closest('.table-scroll')) {
            continue;
        }
        const rect = element.getBoundingClientRect();
        if (rect.right > viewport + 1) {
            overflowing.push(`${label(element)} (+${Math.round(rect.right - viewport)}px)`);
        }
    }
    const smallFontFields = [...document.querySelectorAll('input:not([type=hidden]):not([type=checkbox]):not([type=radio]):not([type=file]), select, textarea')]
        .filter(visible)
        .filter((element) => parseFloat(getComputedStyle(element).fontSize) < 16)
        .map(label);
    // A text-like button may keep its size and get a 44px hit area from ::before.
    const hitHeight = (element) => {
        const before = getComputedStyle(element, '::before');
        const extra = before.position === 'absolute' ? parseFloat(before.height) || 0 : 0;
        return Math.max(element.getBoundingClientRect().height, extra);
    };
    const targets = 'button, input[type=submit], select, header nav a, .dropdown-toggle, .btn, '
        + 'input[type=text], input[type=search], input[type=email], input[type=tel], input[type=url], '
        + 'input[type=number], input[type=password], input[type=date]';
    const smallTargets = [...document.querySelectorAll(targets)]
        .filter(visible)
        .filter((element) => hitHeight(element) < 44)
        .map(label);
    return {
        pageOverflow: document.documentElement.scrollWidth > viewport + 1,
        overflowing: [...new Set(overflowing)].slice(0, 6),
        smallFontFields: [...new Set(smallFontFields)],
        smallTargets: [...new Set(smallTargets)],
    };
};

/** A stale asset digest makes the page render without styles: warn early. */
const checkAssets = async () => {
    const html = await readFile(resolve(previewDir, manifest[0].file), 'utf8');
    const urls = [...html.matchAll(/<link[^>]+rel="stylesheet"[^>]+href="([^"]+)"/g)].map((match) => match[1]);
    for (const url of urls) {
        const response = await fetch(new URL(url, base));
        if (!response.ok) {
            console.warn(`WARNING: ${url} -> HTTP ${response.status}. Run "php bin/console cache:clear"`
                + ' (dev and APP_ENV=test) and dump again.');
        }
    }
};

/** Opens the burger (when visible) and the first dropdown, then takes a viewport shot. */
const shootMenu = async (tab, path, touch) => {
    const press = (locator) => (touch ? locator.tap() : locator.click());
    const burger = tab.locator('[data-nav-toggle]');
    if (await burger.isVisible()) {
        await press(burger);
    }
    const dropdown = tab.locator('.dropdown-toggle').first();
    if (await dropdown.count() > 0 && await dropdown.isVisible()) {
        await press(dropdown);
    }
    // Let the open/close animations finish before the shot.
    await tab.waitForTimeout(400);
    await tab.screenshot({ path });
};

await checkAssets();
await rm(shotsDir, { recursive: true, force: true });

const browser = await chromium.launch({ channel: 'chrome' });
const report = [];

for (const width of widths) {
    const mobile = width <= 768;
    await mkdir(resolve(shotsDir, String(width)), { recursive: true });
    const byRole = Map.groupBy(manifest, (page) => page.role);

    for (const [role, pages] of byRole) {
        const context = await browser.newContext({
            viewport: { width, height: mobile ? 800 : 900 },
            deviceScaleFactor: mobile ? 2 : 1,
            isMobile: mobile,
            hasTouch: mobile,
            locale: 'uk-UA',
        });
        const bodies = new Map();
        for (const page of dumped.filter((item) => item.role === role)) {
            bodies.set(page.path, await readFile(resolve(previewDir, page.file), 'utf8'));
        }
        await context.route(`${base}/**`, async (route) => {
            const url = new URL(route.request().url());
            const body = bodies.get(url.pathname + url.search);
            // Pages are documents, frames are fetched by Turbo.
            if (body !== undefined && ['document', 'fetch', 'xhr'].includes(route.request().resourceType())) {
                await route.fulfill({ status: 200, contentType: 'text/html; charset=utf-8', body });
            } else {
                await route.continue();
            }
        });

        for (const page of pages) {
            const tab = await context.newPage();
            await tab.goto(base + page.path, { waitUntil: 'networkidle' });
            const checks = await tab.evaluate(inspect);
            const shot = `${role}__${page.name}.png`;
            await tab.screenshot({ path: resolve(shotsDir, String(width), shot), fullPage: true });
            report.push({ width, role, name: page.name, shot: `${width}/${shot}`, ...checks });
            if (menu) {
                await shootMenu(tab, resolve(shotsDir, String(width), `${role}__${page.name}__menu.png`), mobile);
            }
            await tab.close();
        }
        await context.close();
    }
}
await browser.close();

await writeFile(resolve(previewDir, 'report.json'), JSON.stringify(report, null, 4));

let failed = false;
for (const width of widths.filter((value) => value <= 768)) {
    console.log(`\n=== ${width}px ===`);
    for (const row of report.filter((item) => item.width === width)) {
        const problems = [];
        if (row.pageOverflow) {
            problems.push(`horizontal scroll; wide: ${row.overflowing.join(', ') || '?'}`);
            failed = true;
        }
        if (row.smallFontFields.length > 0) {
            problems.push(`font <16px (iOS zoom): ${row.smallFontFields.join(', ')}`);
        }
        if (row.smallTargets.length > 0) {
            problems.push(`touch target <44px: ${row.smallTargets.join(', ')}`);
        }
        console.log(`${problems.length === 0 ? 'ok  ' : 'WARN'} ${row.role}/${row.name}`);
        for (const problem of problems) {
            console.log(`       - ${problem}`);
        }
    }
}
console.log(`\nScreenshots: ${shotsDir}\nReport: ${resolve(previewDir, 'report.json')}`);
process.exit(strict && failed ? 1 : 0);
