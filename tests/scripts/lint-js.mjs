#!/usr/bin/env node
import fs from 'node:fs';
import path from 'node:path';
import { fileURLToPath } from 'node:url';
import { execFileSync } from 'node:child_process';

const __dirname = path.dirname(fileURLToPath(import.meta.url));
const rootDir = path.resolve(__dirname, '../..');
const jsDir = path.join(rootDir, 'assets', 'js');
const start = Date.now();

const files = fs
  .readdirSync(jsDir)
  .filter((name) => name.endsWith('.js'))
  .sort()
  .map((name) => path.join(jsDir, name));

let failed = 0;

for (const file of files) {
  try {
    execFileSync(process.execPath, ['--check', file], { stdio: 'pipe' });
  } catch (err) {
    failed += 1;
    process.stderr.write(`SYNTAX ERROR in ${path.relative(rootDir, file)}:\n${err.stderr}\n`);
  }
}

const duration = ((Date.now() - start) / 1000).toFixed(2);
console.log(
  `L1 JS syntax check: node=${process.version} checked=${files.length} failed=${failed} duration=${duration}s`
);

if (failed > 0) {
  process.exit(1);
}
