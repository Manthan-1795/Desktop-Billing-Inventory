const { app, BrowserWindow, dialog, ipcMain, shell } = require('electron');
const { openChat, closeChat } = require('./whatsapp');
const fs = require('node:fs');
const path = require('node:path');
const { ProductionRuntimeManager } = require('./runtimeManager');

const DEV_SERVER_URL = process.env.VITE_DEV_SERVER_URL || 'http://127.0.0.1:5173';
const isDev = !app.isPackaged;
let apiOrigin = 'http://127.0.0.1:8080';
let localSecret = null;

let mainWindow = null;
let splashWindow = null;
let runtimeManager = null;

const gotInstanceLock = app.requestSingleInstanceLock();
if (!gotInstanceLock) {
  app.exit(0);
} else {
  app.on('second-instance', () => {
    if (mainWindow) {
      if (mainWindow.isMinimized()) mainWindow.restore();
      mainWindow.focus();
    }
  });
}

function createSplashWindow() {
  splashWindow = new BrowserWindow({
    width: 420,
    height: 240,
    frame: false,
    resizable: false,
    alwaysOnTop: true,
    webPreferences: {
      contextIsolation: true,
      nodeIntegration: false,
      sandbox: true,
    },
  });
  splashWindow.loadFile(path.join(__dirname, 'splash.html'));
}

function createMainWindow() {
  mainWindow = new BrowserWindow({
    width: 1200,
    height: 800,
    minWidth: 960,
    minHeight: 640,
    title: 'Desktop Billing & Inventory',
    show: false,
    webPreferences: {
      preload: path.join(__dirname, 'preload.js'),
      contextIsolation: true,
      nodeIntegration: false,
      sandbox: true,
      webSecurity: true,
    },
  });

  mainWindow.once('ready-to-show', () => {
    mainWindow?.show();
  });

  // Prevent navigation to external origins (offline-first security boundary)
  mainWindow.webContents.setWindowOpenHandler(() => ({ action: 'deny' }));
  mainWindow.webContents.on('will-navigate', (event, targetUrl) => {
    if (isDev && targetUrl.startsWith(DEV_SERVER_URL)) {
      return;
    }
    event.preventDefault();
  });

  if (isDev) {
    mainWindow.loadURL(DEV_SERVER_URL);
  } else {
    mainWindow.loadFile(path.join(__dirname, '..', 'frontend', 'dist', 'index.html'));
  }

  mainWindow.on('closed', () => {
    mainWindow = null;
    closeChat();
  });
}

if (gotInstanceLock) {
  app.whenReady().then(() => {
  // Only the billing window may open a fixed WhatsApp chat URL or reveal a saved PDF.
  ipcMain.handle('invoice:show-pdf', (event, filename) => {
    if (event.senderFrame !== mainWindow?.webContents.mainFrame ||
        typeof filename !== 'string' || !/^[a-zA-Z0-9_-]{1,100}\.pdf$/.test(filename)) {
      throw new Error('Invalid invoice PDF.');
    }
    const folder = path.join(runtimeManager?.userDataRoot || path.join(app.getPath('appData'), 'DesktopBillingInventory'), 'invoices');
    const file = path.join(folder, filename);
    if (!fs.lstatSync(file).isFile() || path.dirname(fs.realpathSync(file)) !== fs.realpathSync(folder)) {
      throw new Error('Invoice file unavailable.');
    }
    shell.showItemInFolder(file);
  });
  ipcMain.handle('invoice:whatsapp', async (event, phone, message) => {
    if (event.senderFrame !== mainWindow?.webContents.mainFrame) {
      throw new Error('Invalid WhatsApp request.');
    }
    return openChat(phone, message);
  });
  ipcMain.handle('invoice:print', async (_event, payload) => {
    const rawId = typeof payload === 'object' && payload !== null ? payload.invoiceId : payload;
    const rawToken = typeof payload === 'object' && payload !== null ? payload.token : null;
    const id = Number(rawId);
    if (!Number.isInteger(id) || id <= 0) {
      return { success: false, error: 'Invalid invoice ID.' };
    }
    const token =
      typeof rawToken === 'string' && /^[a-f0-9]{64}$/i.test(rawToken.trim())
        ? rawToken.trim().toLowerCase()
        : null;

    const printWin = new BrowserWindow({
      show: false,
      webPreferences: {
        contextIsolation: true,
        nodeIntegration: false,
        sandbox: true,
        webSecurity: true,
      },
    });

    try {
      const headerLines = [];
      if (localSecret) headerLines.push(`X-DBI-Client: ${localSecret}`);
      if (token) headerLines.push(`Authorization: Bearer ${token}`);
      const loadOpts =
        headerLines.length > 0 ? { extraHeaders: `${headerLines.join('\r\n')}\r\n` } : undefined;
      await printWin.loadURL(`${apiOrigin}/api/v1/invoices/${id}/print`, loadOpts);
      return await new Promise((resolve) => {
        printWin.webContents.print(
          { silent: false, printBackground: true, pageSize: 'A5' },
          (success, failureReason) => {
            if (!printWin.isDestroyed()) {
              printWin.close();
            }
            resolve(
              success
                ? { success: true }
                : { success: false, error: failureReason || 'Print cancelled or printer unavailable.' }
            );
          }
        );
      });
    } catch (err) {
      if (!printWin.isDestroyed()) {
        printWin.close();
      }
      return { success: false, error: err?.message || 'Unable to load invoice for printing.' };
    }
  });

  ipcMain.handle('html:print', async (_event, payload) => {
    const html = typeof payload?.html === 'string' ? payload.html : '';
    if (!html.trim()) {
      return { success: false, error: 'Nothing to print.' };
    }
    const opts = payload?.options && typeof payload.options === 'object' ? payload.options : {};

    const printWin = new BrowserWindow({
      show: false,
      webPreferences: {
        contextIsolation: true,
        nodeIntegration: false,
        sandbox: true,
        webSecurity: true,
      },
    });

    try {
      await printWin.loadURL(`data:text/html;charset=utf-8,${encodeURIComponent(html)}`);
      return await new Promise((resolve) => {
        printWin.webContents.print(
          {
            silent: false,
            printBackground: true,
            pageSize: opts.pageSize || 'A4',
            landscape: Boolean(opts.landscape),
            scaleFactor: Number.isFinite(Number(opts.scaleFactor)) ? Number(opts.scaleFactor) : 100,
            margins: opts.margins || { marginType: 'none' },
          },
          (success, failureReason) => {
            if (!printWin.isDestroyed()) {
              printWin.close();
            }
            resolve(
              success
                ? { success: true }
                : { success: false, error: failureReason || 'Print cancelled or printer unavailable.' }
            );
          }
        );
      });
    } catch (err) {
      if (!printWin.isDestroyed()) {
        printWin.close();
      }
      return { success: false, error: err?.message || 'Unable to print document.' };
    }
  });

  if (isDev) {
    createMainWindow();
  } else {
    createSplashWindow();
    // An explicitly isolated Electron profile must not migrate the normal user's database.
    const dataRoot = process.argv.some((arg) => arg.startsWith('--user-data-dir='))
      ? app.getPath('userData')
      : app.getPath('appData');
    runtimeManager = new ProductionRuntimeManager(dataRoot, process.resourcesPath);
    runtimeManager
      .start((errMsg) => {
        dialog.showErrorBox('Service Error', errMsg);
        app.quit();
      })
      .then((info) => {
        apiOrigin = info.apiOrigin;
        localSecret = info.localSecret;
        process.env.DBI_API_BASE_URL = info.apiBaseUrl;
        process.env.DBI_LOCAL_SECRET = info.localSecret;
        createMainWindow();
        if (splashWindow && !splashWindow.isDestroyed()) {
          splashWindow.close();
          splashWindow = null;
        }
      })
      .catch((err) => {
        if (splashWindow && !splashWindow.isDestroyed()) {
          splashWindow.close();
        }
        dialog.showErrorBox(
          'Startup Failed',
          `${err.message}\n\nCheck logs in %APPDATA%\\DesktopBillingInventory\\logs`
        );
        app.quit();
      });
  }

  app.on('activate', () => {
    if (BrowserWindow.getAllWindows().length === 0) {
      createMainWindow();
    }
  });
});

app.on('before-quit', async (event) => {
  if (runtimeManager && !runtimeManager.shuttingDown) {
    event.preventDefault();
    await runtimeManager.stop();
    app.exit(0);
  }
});

app.on('window-all-closed', () => {
  if (process.platform !== 'darwin') {
    app.quit();
  }
});
}
