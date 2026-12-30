#!/usr/bin/env node
/**
 * Serves the pages dumped by tests/Preview/PreviewDumpTest.php on the local
 * network, so they can be opened on a real phone (Google sign-in does not
 * work for private IPs, see docs/PREVIEW.md).
 *
 * - /__preview            index of roles and pages;
 * - /__preview/role/<role> remembers the role in a cookie and opens its first page;
 * - a GET for a dumped path (page or Turbo Frame fragment) returns the saved
 *   HTML of the chosen role;
 * - every other GET (assets, fonts, other pages) is proxied to the dev server
 *   without a session, so it behaves like an anonymous visitor.
 *
 * Usage: node serve.mjs [--port 8081] [--upstream http://localhost:8080]
 */
import { createServer } from 'node:http';
import { readFile } from 'node:fs/promises';
import { networkInterfaces } from 'node:os';
import { dirname, resolve } from 'node:path';
import { fileURLToPath } from 'node:url';

const root = resolve(dirname(fileURLToPath(import.meta.url)), '../..');
const previewDir = resolve(root, 'var/preview');

const args = process.argv.slice(2);
const option = (name, fallback) => {
    const index = args.indexOf(`--${name}`);
    return index >= 0 ? args[index + 1] : fallback;
};
const port = Number(option('port', '8081'));
const upstream = option('upstream', 'http://localhost:8080').replace(/\/$/, '');

const manifest = JSON.parse(await readFile(resolve(previewDir, 'manifest.json'), 'utf8'))
    .filter((page) => page.status === 200);
const roles = [...new Set(manifest.map((page) => page.role))];

const escapeHtml = (text) => text.replace(/[&<>"]/g, (char) => (
    { '&': '&amp;', '<': '&lt;', '>': '&gt;', '"': '&quot;' }[char]
));

const currentRole = (request) => {
    const match = /(?:^|;\s*)preview_role=([a-z_]+)/.exec(request.headers.cookie ?? '');
    return match && roles.includes(match[1]) ? match[1] : 'anonymous';
};

const indexPage = (role) => `<!DOCTYPE html>
<html lang="uk"><head><meta charset="UTF-8">
<meta name="viewport" content="width=device-width, initial-scale=1.0">
<title>Preview</title>
<style>body{font:16px -apple-system,sans-serif;margin:16px}a{display:block;padding:10px 0}h2{margin:20px 0 4px}</style>
</head><body>
<h1>Preview</h1>
<p>Роль зараз: <b>${escapeHtml(role)}</b>. Це знімок фікстурних даних, а не живий сайт.</p>
${roles.map((name) => `<h2>${escapeHtml(name)}</h2>
${manifest.filter((page) => page.role === name && !page.frame).map((page) => `<a href="/__preview/role/${name}?to=${encodeURIComponent(page.path)}">${escapeHtml(page.name)}</a>`).join('\n')}`).join('\n')}
</body></html>`;

const proxy = async (request, response) => {
    const upstreamResponse = await fetch(upstream + request.url, {
        method: request.method,
        redirect: 'manual',
        headers: { accept: request.headers.accept ?? '*/*' },
    });
    const headers = {};
    for (const [name, value] of upstreamResponse.headers) {
        // fetch() already decoded the body; hop-by-hop headers must not be forwarded.
        if (!['content-encoding', 'content-length', 'transfer-encoding', 'connection', 'set-cookie'].includes(name)) {
            headers[name] = value;
        }
    }
    response.writeHead(upstreamResponse.status, headers);
    response.end(request.method === 'HEAD' ? undefined : Buffer.from(await upstreamResponse.arrayBuffer()));
};

const server = createServer(async (request, response) => {
    try {
        if (!['GET', 'HEAD'].includes(request.method)) {
            response.writeHead(405, { allow: 'GET, HEAD' }).end('Preview is read-only');
            return;
        }
        const url = new URL(request.url, 'http://preview');

        if (url.pathname === '/__preview') {
            response.writeHead(200, { 'content-type': 'text/html; charset=utf-8' });
            response.end(indexPage(currentRole(request)));
            return;
        }
        const roleMatch = /^\/__preview\/role\/([a-z_]+)$/.exec(url.pathname);
        if (roleMatch && roles.includes(roleMatch[1])) {
            const target = url.searchParams.get('to')
                ?? manifest.find((page) => page.role === roleMatch[1] && !page.frame).path;
            // Only local paths: no open redirect.
            const location = target.startsWith('/') && !target.startsWith('//') ? target : '/';
            response.writeHead(302, {
                location,
                'set-cookie': `preview_role=${roleMatch[1]}; Path=/; SameSite=Lax`,
            }).end();
            return;
        }

        const role = currentRole(request);
        const page = manifest.find((item) => item.role === role && item.path === url.pathname + url.search);
        if (page) {
            const html = await readFile(resolve(previewDir, page.file));
            response.writeHead(200, { 'content-type': 'text/html; charset=utf-8' });
            response.end(request.method === 'HEAD' ? undefined : html);
            return;
        }
        await proxy(request, response);
    } catch (error) {
        console.error(error);
        response.writeHead(502).end('Preview proxy error');
    }
});

server.listen(port, '0.0.0.0', () => {
    const addresses = Object.values(networkInterfaces()).flat()
        .filter((item) => item && item.family === 'IPv4' && !item.internal)
        .map((item) => item.address);
    console.log(`Preview server: http://localhost:${port}/__preview`);
    for (const address of addresses) {
        console.log(`  from the phone: http://${address}:${port}/__preview`);
    }
});
