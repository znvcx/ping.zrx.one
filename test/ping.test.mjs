// node --test   (PHP 8.1 ou plus dans le PATH)
import test, { before, after } from 'node:test';
import assert from 'node:assert/strict';
import { spawn } from 'node:child_process';
import crypto from 'node:crypto';
import fs from 'node:fs';
import net from 'node:net';
import os from 'node:os';
import path from 'node:path';

const www = path.resolve(import.meta.dirname, '../www');
const dir = fs.mkdtempSync(path.join(os.tmpdir(), 'ping-'));
const file = path.join(dir, 'ping.php');
const GUARD = '<?php exit; ?>\n';
let php;
let url;

const post = async (body) => {
  const r = await fetch(url, { method: 'POST', body: typeof body === 'string' ? body : JSON.stringify(body) });
  return { status: r.status, data: await r.json() };
};
const ping = (over = {}) => ({ instance: crypto.randomUUID(), app: 'moviefinder', version: '0.2.25', comptes: 4, actifs_30j: 2, ...over });
const stats = async () => (await fetch(`${url}?format=json`)).json();
const read = () => JSON.parse(fs.readFileSync(file, 'utf8').slice(GUARD.length));
const write = (d) => fs.writeFileSync(file, GUARD + JSON.stringify(d));

before(async () => {
  const port = await new Promise((resolve) => {
    const s = net.createServer().listen(0, '127.0.0.1', () => {
      const { port: p } = s.address();
      s.close(() => resolve(p));
    });
  });
  url = `http://127.0.0.1:${port}/`;
  php = spawn('php', ['-d', 'display_errors=1', '-S', `127.0.0.1:${port}`, '-t', www], { env: { ...process.env, PING_DATA_DIR: dir }, stdio: 'ignore' });
  for (let i = 0; i < 100 && !(await fetch(url).then((r) => r.ok, () => false)); i++) await new Promise((r) => setTimeout(r, 50));
});
after(async () => {
  const gone = new Promise((r) => php.once('exit', r));
  php.kill();
  await gone;
  fs.rmSync(dir, { recursive: true, force: true });
});

test('page vide, puis compte, mise à jour sans doublon et retrait', async () => {
  assert.match(await (await fetch(url)).text(), /Aucune instance/);
  const a = ping();
  assert.equal((await post(a)).status, 200);
  assert.equal((await post({ ...a, comptes: 5 })).status, 200);
  await post(ping({ app: 'solocial', version: '0.5.23', comptes: 1, actifs_30j: 1 }));
  let s = await stats();
  assert.deepEqual(s.total, { instances: 2, comptes: 6, actifs: 3 });
  assert.deepEqual(s.versions.moviefinder, { '0.2.25': 1 });
  assert.equal(Object.keys(s.jours).length, 1);
  const html = await (await fetch(url)).text();
  assert.match(html, /2 instances, 3 comptes actifs/);
  assert.doesNotMatch(html, /Warning|Notice|Deprecated/);
  assert.equal((await post({ instance: a.instance, retirer: true })).status, 200);
  s = await stats();
  assert.deepEqual(s.total, { instances: 1, comptes: 1, actifs: 1 });
});

test('logiciels PC à part, et aucun nombre de comptes gardé pour eux ni pour ICOD', async () => {
  const before = (await stats()).total;
  const pc = { instance: crypto.randomUUID(), app: 'hodag', version: '1.10.0' };
  const icod = { instance: crypto.randomUUID(), app: 'icod', version: '0.1.6' };
  assert.equal((await post(pc)).status, 200);
  assert.equal((await post({ ...icod, comptes: 7, actifs_30j: 7 })).status, 200);
  const s = await stats();
  assert.equal(s.installations_pc, 1);
  assert.deepEqual(s.total, { ...before, instances: before.instances + 1 });
  assert.deepEqual(s.applications.icod, { instances: 1, comptes: 0, actifs: 0 });
  const html = await (await fetch(url)).text();
  assert.match(html, /<h2>1 installation active sur PC<\/h2>/);
  assert.match(html, /ICOD<small>0\.1\.6 \(1\)<\/small><\/th><td>1<\/td><td colspan="2">non demandés/);
  assert.doesNotMatch(html, /Warning|Notice|Deprecated/);
  for (const { instance } of [pc, icod]) await post({ instance, retirer: true });
  assert.deepEqual((await stats()).total, before);
});

test('ni adresse IP ni numéro en clair dans le fichier ou les pages', async () => {
  const a = ping();
  await post(a);
  for (const text of [fs.readFileSync(file, 'utf8'), await (await fetch(url)).text(), JSON.stringify(await stats())]) {
    assert.ok(!text.includes(a.instance));
    assert.ok(!text.includes('127.0.0.1'));
  }
});

test('refuse ce qui n’est pas conforme, sans rien écrire', async () => {
  const before = fs.readFileSync(file, 'utf8');
  for (const bad of ['', 'pas du json', '[]', '"x"', ping({ instance: '../../etc' }), ping({ instance: [] }), ping({ app: '<script>' }), ping({ app: ['x'] }), ping({ version: '1.0' }), ping({ version: '1.0.0\n' }), ping({ comptes: -1 }), ping({ comptes: '4' }), ping({ comptes: 1.5 }), ping({ comptes: 1e9 }), ping({ actifs_30j: 5 })])
    assert.equal((await post(bad)).status, 400, JSON.stringify(bad));
  assert.equal((await post('x'.repeat(2000))).status, 413);
  assert.equal((await fetch(url, { method: 'DELETE' })).status, 405);
  assert.equal(fs.readFileSync(file, 'utf8'), before);
});

test('envois simultanés : aucun perdu', async () => {
  const n = (await stats()).total.instances;
  await Promise.all(Array.from({ length: 30 }, () => post(ping())));
  assert.equal((await stats()).total.instances, n + 30);
});

test('une instance silencieuse depuis plus de 30 jours disparaît', async () => {
  const d = read();
  const n = Object.keys(d.instances).length;
  Object.values(d.instances)[0].vu = '2020-01-01';
  write(d);
  assert.equal((await stats()).total.instances, n - 1);
  await post(ping());
  assert.ok(!Object.values(read().instances).some((i) => i.vu === '2020-01-01'));
});

test('limite les nouvelles instances, pas celles déjà connues', async () => {
  const known = ping();
  await post(known);
  const d = read();
  d.nouvelles.nombre = 200;
  write(d);
  assert.equal((await post(ping())).status, 429);
  assert.equal((await post(known)).status, 200);
});

test('fichier abîmé : erreur claire, rien n’est écrasé', async () => {
  const good = fs.readFileSync(file, 'utf8');
  fs.writeFileSync(file, `${GUARD}{cassé`);
  assert.equal((await post(ping())).status, 500);
  assert.equal(fs.readFileSync(file, 'utf8'), `${GUARD}{cassé`);
  fs.writeFileSync(file, good);
});
