import fs from 'node:fs';
import path from 'node:path';
import { fileURLToPath } from 'node:url';

const root = path.resolve(path.dirname(fileURLToPath(import.meta.url)), '..');
const distDir = path.join(root, 'frontend', 'dist');
const indexHtml = path.join(distDir, 'index.html');
const assetsDir = path.join(distDir, 'assets');

if (!fs.existsSync(indexHtml)) {
  console.error('ERROR: frontend/dist/index.html is missing. Frontend build did not produce output.');
  process.exit(1);
}
if (!fs.existsSync(assetsDir)) {
  console.error('ERROR: frontend/dist/assets is missing.');
  process.exit(1);
}

const jsFiles = fs.readdirSync(assetsDir).filter((f) => f.endsWith('.js'));
if (jsFiles.length === 0) {
  console.error('ERROR: No JS bundles found in frontend/dist/assets.');
  process.exit(1);
}

const combinedText = jsFiles
  .map((f) => fs.readFileSync(path.join(assetsDir, f), 'utf8'))
  .join('\n');

const requiredMarkers = [
  'Barcode Label Footer Text',
  'Document & Barcode Customization',
  'invoice_header_name',
  'Walk-in Customer',
  'Manthan Kore',
  'koremanthanp@gmail.com',
];

for (const marker of requiredMarkers) {
  if (!combinedText.includes(marker)) {
    console.error(`ERROR: Fresh frontend/dist is missing expected marker "${marker}". Aborting packaging.`);
    process.exit(1);
  }
}

console.log(`Verified fresh frontend/dist (${jsFiles.length} JS bundles, all required markers present).`);
