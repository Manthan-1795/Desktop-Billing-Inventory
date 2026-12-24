import fs from 'node:fs';
import path from 'node:path';
import { fileURLToPath } from 'node:url';

const root = path.resolve(path.dirname(fileURLToPath(import.meta.url)), '..');
const targets = [
  path.join(root, 'frontend', 'dist'),
  path.join(root, 'dist'),
  path.join(root, 'build-resources', 'backend'),
];

for (const dir of targets) {
  if (fs.existsSync(dir)) {
    console.log(`Cleaning generated build directory: ${path.relative(root, dir)}`);
    fs.rmSync(dir, { recursive: true, force: true });
  }
}
console.log('Clean build directories complete.');
