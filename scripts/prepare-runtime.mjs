import { execFileSync } from 'node:child_process';
import fs from 'node:fs';
import path from 'node:path';
import zlib from 'node:zlib';

const rootDir = path.resolve(import.meta.dirname, '..');
const outDir = path.join(rootDir, 'build-resources');

function resolvePhpSource() {
  if (process.env.PHP_SOURCE_DIR && fs.existsSync(process.env.PHP_SOURCE_DIR)) {
    return process.env.PHP_SOURCE_DIR;
  }
  const wingetPhp =
    'C:\\Users\\manth\\AppData\\Local\\Microsoft\\WinGet\\Packages\\PHP.PHP.8.4_Microsoft.Winget.Source_8wekyb3d8bbwe';
  if (fs.existsSync(path.join(wingetPhp, 'php.exe'))) {
    return wingetPhp;
  }
  try {
    const found = execFileSync('where.exe', ['php'], { encoding: 'utf8' })
      .split(/\r?\n/)
      .map((s) => s.trim())
      .find(Boolean);
    if (found) return path.dirname(found);
  } catch {
    // ignore
  }
  return null;
}

function resolveMysqlSource() {
  if (process.env.MYSQL_SOURCE_DIR && fs.existsSync(process.env.MYSQL_SOURCE_DIR)) {
    return process.env.MYSQL_SOURCE_DIR;
  }
  const defaultMysql = 'C:\\Program Files\\MySQL\\MySQL Server 8.4';
  if (fs.existsSync(path.join(defaultMysql, 'bin', 'mysqld.exe'))) {
    return defaultMysql;
  }
  return null;
}

function crc32(buf) {
  let crc = 0xffffffff;
  for (let i = 0; i < buf.length; i++) {
    crc ^= buf[i];
    for (let j = 0; j < 8; j++) {
      crc = (crc >>> 1) ^ (crc & 1 ? 0xedb88320 : 0);
    }
  }
  return (crc ^ 0xffffffff) >>> 0;
}

function pngChunk(type, data) {
  const len = Buffer.alloc(4);
  len.writeUInt32BE(data.length, 0);
  const typeBuf = Buffer.from(type, 'ascii');
  const crcBuf = Buffer.alloc(4);
  crcBuf.writeUInt32BE(crc32(Buffer.concat([typeBuf, data])), 0);
  return Buffer.concat([len, typeBuf, data, crcBuf]);
}

function createSolidPng(size = 256) {
  const signature = Buffer.from([137, 80, 78, 71, 13, 10, 26, 10]);
  const ihdr = Buffer.alloc(13);
  ihdr.writeUInt32BE(size, 0);
  ihdr.writeUInt32BE(size, 4);
  ihdr[8] = 8; // bit depth
  ihdr[9] = 6; // RGBA
  ihdr[10] = 0;
  ihdr[11] = 0;
  ihdr[12] = 0;

  const rowStride = 1 + size * 4;
  const raw = Buffer.alloc(rowStride * size);
  for (let y = 0; y < size; y++) {
    const rowOff = y * rowStride;
    raw[rowOff] = 0; // filter none
    for (let x = 0; x < size; x++) {
      const px = rowOff + 1 + x * 4;
      const inBorder = x < 16 || y < 16 || x >= size - 16 || y >= size - 16;
      const inInnerBar =
        x >= 56 && x < size - 56 && ((y >= 64 && y < 92) || (y >= 114 && y < 142) || (y >= 164 && y < 192));
      if (inBorder) {
        raw[px] = 15;
        raw[px + 1] = 23;
        raw[px + 2] = 42;
        raw[px + 3] = 255;
      } else if (inInnerBar) {
        raw[px] = 255;
        raw[px + 1] = 255;
        raw[px + 2] = 255;
        raw[px + 3] = 255;
      } else {
        raw[px] = 37;
        raw[px + 1] = 99;
        raw[px + 2] = 235;
        raw[px + 3] = 255;
      }
    }
  }
  const idat = zlib.deflateSync(raw);
  return Buffer.concat([signature, pngChunk('IHDR', ihdr), pngChunk('IDAT', idat), pngChunk('IEND', Buffer.alloc(0))]);
}

function writeIcoFromPng(pngBuf, destPath) {
  const header = Buffer.alloc(6);
  header.writeUInt16LE(0, 0); // reserved
  header.writeUInt16LE(1, 2); // type = ICO
  header.writeUInt16LE(1, 4); // count = 1

  const entry = Buffer.alloc(16);
  entry[0] = 0; // 256px
  entry[1] = 0; // 256px
  entry[2] = 0;
  entry[3] = 0;
  entry.writeUInt16LE(1, 4); // planes
  entry.writeUInt16LE(32, 6); // bpp
  entry.writeUInt32LE(pngBuf.length, 8);
  entry.writeUInt32LE(22, 12); // offset = 6 + 16

  fs.writeFileSync(destPath, Buffer.concat([header, entry, pngBuf]));
}

function stagePhp(phpSrc, destPhp) {
  fs.mkdirSync(destPhp, { recursive: true });
  fs.copyFileSync(path.join(phpSrc, 'php.exe'), path.join(destPhp, 'php.exe'));

  for (const entry of fs.readdirSync(phpSrc, { withFileTypes: true })) {
    if (entry.isFile() && entry.name.toLowerCase().endsWith('.dll')) {
      if (entry.name.toLowerCase().includes('apache') || entry.name.toLowerCase().includes('phpdbg')) continue;
      fs.copyFileSync(path.join(phpSrc, entry.name), path.join(destPhp, entry.name));
    }
  }

  const extSrc = path.join(phpSrc, 'ext');
  const extDest = path.join(destPhp, 'ext');
  fs.mkdirSync(extDest, { recursive: true });
  const requiredExts = [
    'php_curl.dll',
    'php_fileinfo.dll',
    'php_gd.dll',
    'php_intl.dll',
    'php_mbstring.dll',
    'php_openssl.dll',
    'php_pdo_mysql.dll',
    'php_zip.dll',
  ];
  for (const extFile of requiredExts) {
    const srcFile = path.join(extSrc, extFile);
    if (!fs.existsSync(srcFile)) {
      throw new Error(`Required PHP extension missing: ${srcFile}`);
    }
    fs.copyFileSync(srcFile, path.join(extDest, extFile));
  }

  const phpIni = [
    '[PHP]',
    'engine = On',
    'expose_php = Off',
    'max_execution_time = 60',
    'memory_limit = 256M',
    'error_reporting = E_ALL & ~E_DEPRECATED & ~E_STRICT',
    'display_errors = Off',
    'log_errors = On',
    'post_max_size = 110M',
    'upload_max_filesize = 100M',
    'extension_dir = "ext"',
    'extension=curl',
    'extension=fileinfo',
    'extension=gd',
    'extension=intl',
    'extension=mbstring',
    'extension=openssl',
    'extension=pdo_mysql',
    'extension=zip',
    'date.timezone = Asia/Kolkata',
    '',
  ].join('\r\n');
  fs.writeFileSync(path.join(destPhp, 'php.ini'), phpIni, 'utf8');
}

function stageMysql(mysqlSrc, destMysql) {
  const binSrc = path.join(mysqlSrc, 'bin');
  const binDest = path.join(destMysql, 'bin');
  fs.mkdirSync(binDest, { recursive: true });

  for (const exe of ['mysqld.exe', 'mysqladmin.exe']) {
    fs.copyFileSync(path.join(binSrc, exe), path.join(binDest, exe));
  }

  for (const entry of fs.readdirSync(binSrc, { withFileTypes: true })) {
    const lower = entry.name.toLowerCase();
    if (
      entry.isFile() &&
      lower.endsWith('.dll') &&
      !lower.includes('-debug') &&
      !lower.startsWith('mysqlrouter') &&
      !lower.startsWith('mysqlharness')
    ) {
      fs.copyFileSync(path.join(binSrc, entry.name), path.join(binDest, entry.name));
    }
  }

  const saslSrc = path.join(binSrc, 'sasl2');
  if (fs.existsSync(saslSrc)) {
    fs.cpSync(saslSrc, path.join(binDest, 'sasl2'), { recursive: true });
  }

  fs.cpSync(path.join(mysqlSrc, 'share'), path.join(destMysql, 'share'), { recursive: true });
}

function stageBackend(destBackend) {
  const backendSrc = path.join(rootDir, 'backend');
  fs.mkdirSync(destBackend, { recursive: true });
  fs.cpSync(path.join(backendSrc, 'public'), path.join(destBackend, 'public'), { recursive: true });
  fs.cpSync(path.join(backendSrc, 'src'), path.join(destBackend, 'src'), { recursive: true });
  fs.copyFileSync(path.join(backendSrc, 'composer.json'), path.join(destBackend, 'composer.json'));
  fs.copyFileSync(path.join(backendSrc, '.env.example'), path.join(destBackend, '.env.example'));
  if (fs.existsSync(path.join(backendSrc, 'composer.lock'))) {
    fs.copyFileSync(path.join(backendSrc, 'composer.lock'), path.join(destBackend, 'composer.lock'));
  }
  fs.copyFileSync(path.join(backendSrc, 'phinx.php'), path.join(destBackend, 'phinx.php'));
  fs.cpSync(path.join(backendSrc, 'vendor'), path.join(destBackend, 'vendor'), { recursive: true });
}

console.log('Preparing production runtime staging directory...');
fs.mkdirSync(outDir, { recursive: true });

const destPhp = path.join(outDir, 'runtime', 'php');
const destMysql = path.join(outDir, 'runtime', 'mysql');
const destBackend = path.join(outDir, 'backend');

const phpSource = resolvePhpSource();
if (phpSource) {
  console.log(`Staging PHP from ${phpSource}`);
  fs.rmSync(destPhp, { recursive: true, force: true });
  stagePhp(phpSource, destPhp);
} else if (fs.existsSync(path.join(destPhp, 'php.exe'))) {
  console.log('Using existing staged PHP runtime in build-resources/runtime/php');
} else {
  throw new Error('Could not locate PHP 8.4 source directory or existing staged runtime. Set PHP_SOURCE_DIR.');
}

const mysqlSource = resolveMysqlSource();
if (mysqlSource) {
  console.log(`Staging MySQL from ${mysqlSource}`);
  fs.rmSync(destMysql, { recursive: true, force: true });
  stageMysql(mysqlSource, destMysql);
} else if (fs.existsSync(path.join(destMysql, 'bin', 'mysqld.exe'))) {
  console.log('Using existing staged MySQL runtime in build-resources/runtime/mysql');
} else {
  throw new Error('Could not locate MySQL 8.4 source directory or existing staged runtime. Set MYSQL_SOURCE_DIR.');
}

console.log('Staging fresh PHP backend (production dependencies only)...');
fs.rmSync(destBackend, { recursive: true, force: true });
stageBackend(destBackend);

const iconPath = path.join(outDir, 'icon.ico');
if (!fs.existsSync(iconPath)) {
  console.log('Generating application icon...');
  writeIcoFromPng(createSolidPng(256), iconPath);
}

console.log('Runtime staging complete.');
