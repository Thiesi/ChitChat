// What someone types into a lookup travels in the request body, never in the address, so a
// web server's access log doesn't record it (#514). The five lookups that take typed text
// are therefore called with apiPost and a plain path. The server still answers GET, for
// clients that are already installed; the web client must not go back to it.
import { test } from 'node:test';
import assert from 'node:assert/strict';
import { readdirSync, readFileSync } from 'node:fs';
import { fileURLToPath } from 'node:url';
import path from 'node:path';

const SCRIPTS = path.resolve(path.dirname(fileURLToPath(import.meta.url)), '../../public/assets/js');
const LOOKUPS = [
  '/api/v1/direct-messages/users.php',
  '/api/v1/rooms/mentionable-users.php',
  '/api/v1/admin/users.php',
  '/api/v1/admin/rooms/search-users.php',
  '/api/v1/admin/direct-messages/users.php',
];

const sources = readdirSync(SCRIPTS)
  .filter((name) => name.endsWith('.js'))
  .map((name) => ({ name, text: readFileSync(path.join(SCRIPTS, name), 'utf8') }));

/** Every mention of the endpoint, with the call it sits in and the character that follows it. */
function uses(endpoint) {
  const found = [];
  for (const { name, text } of sources) {
    let at = text.indexOf(endpoint);
    while (at !== -1) {
      const line = text.slice(0, at).split('\n').length;
      found.push({
        where: `${name}:${line}`,
        before: text.slice(Math.max(0, at - 12), at),
        after: text[at + endpoint.length],
      });
      at = text.indexOf(endpoint, at + 1);
    }
  }
  return found;
}

for (const endpoint of LOOKUPS) {
  test(`${endpoint} is asked with a request body`, () => {
    const found = uses(endpoint);
    assert.notEqual(found.length, 0, `nothing calls ${endpoint}; drop it from this list if the lookup is gone`);
    for (const use of found) {
      assert.match(use.before, /apiPost\(['"]$/, `${use.where} must call apiPost with the plain path`);
      assert.match(use.after, /['"]/, `${use.where} must not add a query string`);
    }
  });
}

test('no script builds a search= query string for an API request', () => {
  const offenders = sources
    .filter(({ text }) => /\.php\?[^'"`]*\bsearch=/.test(text) || /URLSearchParams\(\{[^}]*\bsearch\b/.test(text))
    .map(({ name }) => name);
  assert.deepEqual(offenders, []);
});
