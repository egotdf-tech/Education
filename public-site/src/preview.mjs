import { createServer } from 'node:http';
import { readFile } from 'node:fs/promises';
import { extname, join, resolve, sep } from 'node:path';
import { fileURLToPath } from 'node:url';

const root = fileURLToPath(new URL('../', import.meta.url));
const output = resolve(process.env.BRIDGE_DIST ?? join(root, 'dist'));
const content = JSON.parse(await readFile(process.env.BRIDGE_CONTENT ?? join(root, 'content/site.json')));
const accepted = new Map();
const types = {
  '.html': 'text/html; charset=utf-8', '.js': 'text/javascript; charset=utf-8',
  '.css': 'text/css; charset=utf-8', '.pdf': 'application/pdf', '.png': 'image/png', '.webp': 'image/webp'
};

function reply(response, code, payload) {
  response.writeHead(code, { 'Content-Type': 'application/json', 'Cache-Control': 'no-store' });
  response.end(JSON.stringify(payload));
}

async function application(request, response) {
  if (request.method !== 'POST') return reply(response, 405, { error: 'method' });
  const key = request.headers['idempotency-key'];
  if (typeof key !== 'string' || !/^[a-f0-9-]{36}$/i.test(key)) return reply(response, 400, { error: 'key' });
  if (request.headers['content-type'] !== 'application/json') return reply(response, 415, { error: 'format' });
  let body = '';
  for await (const chunk of request) {
    body += chunk;
    if (Buffer.byteLength(body) > 4096) return reply(response, 413, { error: 'size' });
  }
  let payload;
  try { payload = JSON.parse(body); } catch { return reply(response, 400, { error: 'json' }); }
  if (!payload || !content.courses.some(course => course.id === payload.course) ||
      typeof payload.name !== 'string' || !payload.name.trim() || payload.name.length > 100 ||
      typeof payload.email !== 'string' || payload.email.length > 254 || !/^[^\s@]+@[^\s@]+\.[^\s@]+$/.test(payload.email)) {
    return reply(response, 422, { error: 'fields' });
  }
  if (accepted.has(key)) return reply(response, 200, { test: true, duplicate: true });
  if (process.env.BRIDGE_SIMULATE_ERROR === '1') return reply(response, 502, { error: 'test-upstream' });
  if (accepted.size >= 10000) accepted.delete(accepted.keys().next().value);
  accepted.set(key, true);
  return reply(response, 201, { test: true, duplicate: false });
}

createServer(async (request, response) => {
  try {
    const url = new URL(request.url, 'http://localhost');
    if (url.pathname === '/api/applications') return await application(request, response);
    if (!['GET', 'HEAD'].includes(request.method)) return reply(response, 405, { error: 'method' });
    const path = resolve(output, '.' + decodeURIComponent(url.pathname), url.pathname.endsWith('/') ? 'index.html' : '');
    if (!path.startsWith(output + sep)) return reply(response, 404, { error: 'not-found' });
    const data = await readFile(path);
    response.writeHead(200, {
      'Content-Type': types[extname(path)] ?? 'application/octet-stream',
      'X-Robots-Tag': 'noindex, nofollow', 'X-Content-Type-Options': 'nosniff'
    });
    response.end(request.method === 'HEAD' ? undefined : data);
  } catch (error) {
    reply(response, ['ENOENT', 'EISDIR'].includes(error.code) ? 404 : 400, { error: 'request' });
  }
}).listen(Number(process.env.PORT ?? 3000), process.env.BRIDGE_HOST ?? '127.0.0.1');
