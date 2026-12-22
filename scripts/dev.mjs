import { spawn } from 'node:child_process';
import http from 'node:http';
import path from 'node:path';
import { fileURLToPath } from 'node:url';

const __dirname = path.dirname(fileURLToPath(import.meta.url));
const rootDir = path.resolve(__dirname, '..');

const VITE_URL = 'http://127.0.0.1:5173';
const PHP_URL = 'http://127.0.0.1:8080/api/health';

const children = [];
let shuttingDown = false;

function spawnService(name, command, args, cwd = rootDir) {
  const child = spawn(command, args, {
    cwd,
    stdio: 'inherit',
    shell: process.platform === 'win32',
    windowsHide: false,
  });

  child.on('exit', (code) => {
    if (!shuttingDown && code !== 0 && code !== null) {
      console.error(`[dev] ${name} exited with code ${code}`);
      shutdown(code);
    }
  });

  children.push(child);
  return child;
}

function waitForUrl(url, label, timeoutMs = 30000) {
  const start = Date.now();
  return new Promise((resolve, reject) => {
    const check = () => {
      const req = http.get(url, (res) => {
        res.resume();
        resolve();
      });
      req.on('error', () => {
        if (Date.now() - start >= timeoutMs) {
          reject(new Error(`Timed out waiting for ${label} at ${url}`));
          return;
        }
        setTimeout(check, 300);
      });
      req.setTimeout(1500, () => {
        req.destroy();
      });
    };
    check();
  });
}

function shutdown(exitCode = 0) {
  if (shuttingDown) return;
  shuttingDown = true;

  for (const child of children) {
    if (!child.killed && child.pid) {
      try {
        if (process.platform === 'win32') {
          spawn('taskkill', ['/pid', String(child.pid), '/T', '/F'], {
            stdio: 'ignore',
            windowsHide: true,
          });
        } else {
          child.kill('SIGTERM');
        }
      } catch {
        // Ignore cleanup errors
      }
    }
  }

  setTimeout(() => process.exit(exitCode), 300);
}

process.on('SIGINT', () => shutdown(0));
process.on('SIGTERM', () => shutdown(0));

async function main() {
  console.log('[dev] Starting PHP backend on 127.0.0.1:8080...');
  spawnService('php-backend', 'php', ['-S', '127.0.0.1:8080', '-t', 'backend/public']);

  console.log('[dev] Starting Vite frontend on 127.0.0.1:5173...');
  spawnService('vite-frontend', 'npm', ['--prefix', 'frontend', 'run', 'dev']);

  await Promise.all([
    waitForUrl(PHP_URL, 'PHP API'),
    waitForUrl(VITE_URL, 'Vite Dev Server'),
  ]);

  console.log('[dev] Backend and Frontend are ready. Launching Electron...');
  const electronProc = spawnService('electron', 'npx', ['electron', '.']);
  electronProc.on('exit', (code) => {
    console.log('[dev] Electron closed. Stopping background servers...');
    shutdown(code ?? 0);
  });
}

main().catch((err) => {
  console.error('[dev] Startup failed:', err.message);
  shutdown(1);
});
