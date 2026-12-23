const { spawn, execFile } = require('node:child_process');
const crypto = require('node:crypto');
const fs = require('node:fs');
const http = require('node:http');
const net = require('node:net');
const path = require('node:path');

function getFreePort() {
  return new Promise((resolve, reject) => {
    const srv = net.createServer();
    srv.unref();
    srv.on('error', reject);
    srv.listen(0, '127.0.0.1', () => {
      const addr = srv.address();
      srv.close((err) => {
        if (err) return reject(err);
        if (!addr || typeof addr === 'string' || !addr.port) {
          return reject(new Error('Could not allocate a local service port.'));
        }
        resolve(addr.port);
      });
    });
  });
}

function waitForPort(port, timeoutMs = 30000) {
  const start = Date.now();
  return new Promise((resolve, reject) => {
    const attempt = () => {
      const socket = net.createConnection({ host: '127.0.0.1', port });
      socket.once('connect', () => {
        socket.destroy();
        resolve();
      });
      socket.once('error', () => {
        socket.destroy();
        if (Date.now() - start >= timeoutMs) {
          reject(new Error(`Timed out waiting for local port ${port}`));
          return;
        }
        setTimeout(attempt, 250);
      });
    };
    attempt();
  });
}

function waitForHttp(url, timeoutMs = 20000) {
  const start = Date.now();
  return new Promise((resolve, reject) => {
    const attempt = () => {
      const req = http.get(url, (res) => {
        res.resume();
        if (res.statusCode && res.statusCode >= 200 && res.statusCode < 500) {
          resolve();
        } else if (Date.now() - start >= timeoutMs) {
          reject(new Error(`HTTP health check failed at ${url} (${res.statusCode})`));
        } else {
          setTimeout(attempt, 250);
        }
      });
      req.on('error', () => {
        if (Date.now() - start >= timeoutMs) {
          reject(new Error(`Timed out waiting for ${url}`));
          return;
        }
        setTimeout(attempt, 250);
      });
      req.setTimeout(1500, () => req.destroy());
    };
    attempt();
  });
}

function runCommand(exe, args, opts = {}) {
  return new Promise((resolve, reject) => {
    execFile(exe, args, { windowsHide: true, ...opts }, (err, stdout, stderr) => {
      if (err) {
        reject(new Error(`${path.basename(exe)} failed: ${stderr || stdout || err.message}`));
        return;
      }
      resolve({ stdout, stderr });
    });
  });
}

function parseEnvFile(filePath) {
  const map = {};
  if (!fs.existsSync(filePath)) return map;
  const lines = fs.readFileSync(filePath, 'utf8').split(/\r?\n/);
  for (const line of lines) {
    const trimmed = line.trim();
    if (!trimmed || trimmed.startsWith('#')) continue;
    const eq = trimmed.indexOf('=');
    if (eq === -1) continue;
    map[trimmed.slice(0, eq).trim()] = trimmed.slice(eq + 1).trim();
  }
  return map;
}

class ProductionRuntimeManager {
  constructor(appDataPath, resourcesPath) {
    this.userDataRoot = path.join(appDataPath, 'DesktopBillingInventory');
    this.resourcesPath = resourcesPath;
    this.mysqlProc = null;
    this.phpProc = null;
    this.mysqlPort = null;
    this.phpPort = null;
    this.shuttingDown = false;
  }

  ensureUserDirectories() {
    const dirs = [
      this.userDataRoot,
      path.join(this.userDataRoot, 'mysql-data'),
      path.join(this.userDataRoot, 'config'),
      path.join(this.userDataRoot, 'logs'),
      path.join(this.userDataRoot, 'invoices'),
      path.join(this.userDataRoot, 'backups'),
      path.join(this.userDataRoot, 'assets'),
      path.join(this.userDataRoot, 'sessions'),
    ];
    for (const d of dirs) {
      fs.mkdirSync(d, { recursive: true });
    }
  }

  log(msg) {
    const logFile = path.join(this.userDataRoot, 'logs', 'runtime.log');
    const line = `[${new Date().toISOString()}] ${msg}\n`;
    try {
      fs.appendFileSync(logFile, line);
    } catch {
      // Ignore log write failure
    }
  }

  async start(onUnexpectedExit) {
    this.ensureUserDirectories();
    this.log('Starting production runtime...');

    const phpDir = path.join(this.resourcesPath, 'runtime', 'php');
    const mysqlDir = path.join(this.resourcesPath, 'runtime', 'mysql');
    const backendDir = path.join(this.resourcesPath, 'backend');
    const databaseDir = path.join(this.resourcesPath, 'database');

    const phpExe = path.join(phpDir, 'php.exe');
    const phpIni = path.join(phpDir, 'php.ini');
    const mysqldExe = path.join(mysqlDir, 'bin', 'mysqld.exe');
    const mysqlAdminExe = path.join(mysqlDir, 'bin', 'mysqladmin.exe');

    if (!fs.existsSync(phpExe)) {
      throw new Error(`Bundled PHP runtime not found at ${phpExe}`);
    }
    if (!fs.existsSync(mysqldExe)) {
      throw new Error(`Bundled MySQL runtime not found at ${mysqldExe}`);
    }

    const mysqlDataDir = path.join(this.userDataRoot, 'mysql-data');
    const dbEnvPath = path.join(this.userDataRoot, 'config', 'db.env');
    const mysqlAdminCnfPath = path.join(this.userDataRoot, 'config', 'mysql-admin.cnf');
    this.mysqlAdminExe = mysqlAdminExe;
    this.mysqlAdminCnfPath = mysqlAdminCnfPath;

    const isFirstMysqlInit = !fs.existsSync(path.join(mysqlDataDir, 'mysql'));

    // Self-heal: terminate any orphaned DesktopBillingInventory mysqld holding this datadir lock
    if (process.platform === 'win32') {
      const escapedDir = mysqlDataDir.replace(/'/g, "''");
      await runCommand('powershell', [
        '-NoProfile',
        '-NonInteractive',
        '-Command',
        `Get-CimInstance Win32_Process -Filter "Name='mysqld.exe'" | Where-Object { $_.CommandLine -like '*${escapedDir}*' } | ForEach-Object { Stop-Process -Id $_.ProcessId -Force -ErrorAction SilentlyContinue }`,
      ]).catch(() => { });
    }

    if (isFirstMysqlInit) {
      if (fs.existsSync(mysqlDataDir)) {
        // Clean up any partial/incomplete mysql-data directory before --initialize-insecure
        fs.rmSync(mysqlDataDir, { recursive: true, force: true });
      }
      this.log('Initializing MySQL data directory...');
      await runCommand(mysqldExe, [
        '--no-defaults',
        '--initialize-insecure',
        `--basedir=${mysqlDir}`,
        `--datadir=${mysqlDataDir}`,
      ]);
    }

    this.mysqlPort = await getFreePort();
    this.phpPort = await getFreePort();

    this.log(`Starting MySQL on 127.0.0.1:${this.mysqlPort}...`);
    const mysqlStderrChunks = [];
    this.mysqlProc = spawn(
      mysqldExe,
      [
        '--no-defaults',
        `--basedir=${mysqlDir}`,
        `--datadir=${mysqlDataDir}`,
        `--port=${this.mysqlPort}`,
        '--bind-address=127.0.0.1',
        '--mysqlx=OFF',
        '--console',
      ],
      { windowsHide: true, stdio: ['ignore', 'ignore', 'pipe'] }
    );

    this.mysqlProc.stderr?.on('data', (chunk) => {
      mysqlStderrChunks.push(chunk.toString('utf8'));
      if (mysqlStderrChunks.length > 20) mysqlStderrChunks.shift();
    });

    this.mysqlProc.on('exit', (code) => {
      this.log(`MySQL exited with code ${code}`);
      const errTail = mysqlStderrChunks.join('').trim();
      if (code !== 0 && errTail) {
        this.log(`MySQL stderr:\n${errTail}`);
      }
      if (!this.shuttingDown) {
        onUnexpectedExit?.(`Local MySQL server stopped unexpectedly (exit code ${code}).`);
      }
    });

    await waitForPort(this.mysqlPort, 30000);
    this.log('MySQL port is ready.');

    // Provision database and dedicated billing_app user if db.env is not present
    let dbEnv = parseEnvFile(dbEnvPath);
    if (!dbEnv.DB_PASS) {
      let existingRootPass = '';
      if (fs.existsSync(mysqlAdminCnfPath)) {
        const cnf = parseEnvFile(mysqlAdminCnfPath);
        existingRootPass = cnf.password || '';
      }
      const appPass = crypto.randomBytes(16).toString('hex');
      const rootPass = existingRootPass || crypto.randomBytes(16).toString('hex');
      const connectPassLiteral = JSON.stringify(existingRootPass);
      const provisionScript = `
        $pdo = new PDO('mysql:host=127.0.0.1;port=${this.mysqlPort};charset=utf8mb4', 'root', ${connectPassLiteral}, [PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION]);
        $pdo->exec("CREATE DATABASE IF NOT EXISTS inventory_billing_db CHARACTER SET utf8mb4 COLLATE utf8mb4_unicode_ci");
        $q = $pdo->quote('${appPass}');
        $rq = $pdo->quote('${rootPass}');
        foreach (['127.0.0.1', 'localhost'] as $h) {
          $pdo->exec("CREATE USER IF NOT EXISTS 'billing_app'@'{$h}' IDENTIFIED BY {$q}");
          $pdo->exec("ALTER USER 'billing_app'@'{$h}' IDENTIFIED BY {$q}");
          $pdo->exec("GRANT SELECT, INSERT, UPDATE, DELETE, CREATE, ALTER, INDEX, DROP, REFERENCES ON inventory_billing_db.* TO 'billing_app'@'{$h}'");
        }
        $pdo->exec("DELETE FROM mysql.user WHERE User = ''");
        $pdo->exec("ALTER USER 'root'@'localhost' IDENTIFIED BY {$rq}");
        $pdo->exec("CREATE USER IF NOT EXISTS 'root'@'127.0.0.1' IDENTIFIED BY {$rq}");
        $pdo->exec("ALTER USER 'root'@'127.0.0.1' IDENTIFIED BY {$rq}");
        $pdo->exec("GRANT ALL PRIVILEGES ON *.* TO 'root'@'127.0.0.1' WITH GRANT OPTION");
        $pdo->exec("FLUSH PRIVILEGES");
      `;
      try {
        await runCommand(phpExe, ['-c', phpIni, '-r', provisionScript]);
      } catch (err) {
        if (!isFirstMysqlInit && !existingRootPass && String(err.message).includes('1045')) {
          throw new Error(
            'Existing mysql-data was found without config/db.env or mysql-admin.cnf. Close the app, delete the entire DesktopBillingInventory folder in %APPDATA%, and relaunch for a clean setup.'
          );
        }
        throw err;
      }
      dbEnv = {
        DB_HOST: '127.0.0.1',
        DB_PORT: String(this.mysqlPort),
        DB_NAME: 'inventory_billing_db',
        DB_USER: 'billing_app',
        DB_PASS: appPass,
        DB_CHARSET: 'utf8mb4',
      };
      fs.writeFileSync(
        dbEnvPath,
        Object.entries(dbEnv).map(([k, v]) => `${k}=${v}`).join('\n') + '\n',
        { encoding: 'utf8', mode: 0o600 }
      );
      fs.writeFileSync(
        mysqlAdminCnfPath,
        `[client]\nuser=root\npassword=${rootPass}\n`,
        { encoding: 'utf8', mode: 0o600 }
      );
      this.log('Provisioned inventory_billing_db, billing_app user, and secured root.');
    }

    const localSecret = crypto.randomBytes(24).toString('hex');
    const runtimeEnv = {
      ...process.env,
      APP_ENV: 'production',
      APP_HOST: '127.0.0.1',
      APP_PORT: String(this.phpPort),
      DBI_LOCAL_SECRET: localSecret,
      DB_HOST: '127.0.0.1',
      DB_PORT: String(this.mysqlPort),
      DB_NAME: dbEnv.DB_NAME || 'inventory_billing_db',
      DB_USER: dbEnv.DB_USER || 'billing_app',
      DB_PASS: dbEnv.DB_PASS,
      DB_CHARSET: 'utf8mb4',
      APP_LOG_DIR: path.join(this.userDataRoot, 'logs'),
      APP_PDF_DIR: path.join(this.userDataRoot, 'invoices'),
      APP_BACKUP_DIR: path.join(this.userDataRoot, 'backups'),
      APP_ASSETS_DIR: path.join(this.userDataRoot, 'assets'),
      APP_SESSION_DIR: path.join(this.userDataRoot, 'sessions'),
      APP_CONFIG_DIR: path.join(this.userDataRoot, 'config'),
      PHINX_MIGRATIONS_DIR: path.join(databaseDir, 'migrations'),
      PHINX_SEEDS_DIR: path.join(databaseDir, 'seeds'),
    };

    // Run Phinx migrations and idempotent reference seeders safely
    const phinxBin = path.join(backendDir, 'vendor', 'robmorgan', 'phinx', 'bin', 'phinx');
    const phinxCfg = path.join(backendDir, 'phinx.php');
    this.log('Running database migrations...');
    await runCommand(phpExe, ['-c', phpIni, phinxBin, 'migrate', '-c', phinxCfg], {
      cwd: backendDir,
      env: runtimeEnv,
    });
    this.log('Running idempotent reference seeders...');
    await runCommand(
      phpExe,
      ['-c', phpIni, phinxBin, 'seed:run', '-c', phinxCfg, '-s', 'ReferenceDataSeeder'],
      { cwd: backendDir, env: runtimeEnv }
    );

    this.log(`Starting PHP API on 127.0.0.1:${this.phpPort}...`);
    this.phpProc = spawn(
      phpExe,
      ['-c', phpIni, '-S', `127.0.0.1:${this.phpPort}`, '-t', path.join(backendDir, 'public')],
      { cwd: backendDir, env: runtimeEnv, windowsHide: true, stdio: 'ignore' }
    );

    this.phpProc.on('exit', (code) => {
      this.log(`PHP API exited with code ${code}`);
      if (!this.shuttingDown) {
        onUnexpectedExit?.(`Local PHP API stopped unexpectedly (exit code ${code}).`);
      }
    });

    await waitForHttp(`http://127.0.0.1:${this.phpPort}/api/health/database`, 20000);
    this.log('Production runtime ready.');

    return {
      apiOrigin: `http://127.0.0.1:${this.phpPort}`,
      apiBaseUrl: `http://127.0.0.1:${this.phpPort}/api`,
      localSecret,
    };
  }

  async stop() {
    this.shuttingDown = true;
    this.log('Stopping production runtime...');

    if (this.phpProc && !this.phpProc.killed) {
      try {
        this.phpProc.kill('SIGTERM');
      } catch {
        // Ignore
      }
    }

    if (this.mysqlProc && !this.mysqlProc.killed) {
      try {
        if (this.mysqlAdminExe && fs.existsSync(this.mysqlAdminExe) && this.mysqlPort) {
          const exitPromise = new Promise((resolve) => {
            if (this.mysqlProc.exitCode !== null) {
              resolve();
              return;
            }
            const timer = setTimeout(resolve, 5000);
            this.mysqlProc.once('exit', () => {
              clearTimeout(timer);
              resolve();
            });
          });
          const adminArgs =
            this.mysqlAdminCnfPath && fs.existsSync(this.mysqlAdminCnfPath)
              ? [
                `--defaults-extra-file=${this.mysqlAdminCnfPath}`,
                '-h',
                '127.0.0.1',
                '-P',
                String(this.mysqlPort),
                'shutdown',
              ]
              : ['-h', '127.0.0.1', '-P', String(this.mysqlPort), '-u', 'root', 'shutdown'];
          await runCommand(this.mysqlAdminExe, adminArgs).catch(() => { });
          await exitPromise;
        }
        if (this.mysqlProc.exitCode === null && !this.mysqlProc.killed) {
          this.mysqlProc.kill('SIGTERM');
          if (process.platform === 'win32' && this.mysqlProc.pid) {
            await runCommand('taskkill', ['/PID', String(this.mysqlProc.pid), '/T', '/F']).catch(() => { });
          }
        }
      } catch {
        // Ignore
      }
    }
  }
}

module.exports = { ProductionRuntimeManager };
