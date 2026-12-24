const { BrowserWindow, net } = require('electron');

const origin = 'https://web.whatsapp.com';
let chatWindow;

function createChatWindow() {
  // WhatsApp is remote content. Never share the billing preload, session or permissions.
  const win = new BrowserWindow({
    title: 'WhatsApp Web',
    width: 1120,
    height: 800,
    autoHideMenuBar: true,
    show: false,
    webPreferences: {
      partition: 'persist:whatsapp-web',
      nodeIntegration: false,
      contextIsolation: true,
      sandbox: true,
      webSecurity: true,
    },
  });
  const contents = win.webContents;
  contents.session.setPermissionRequestHandler((_wc, _permission, done) => done(false));
  contents.session.setPermissionCheckHandler(() => false);
  contents.setWindowOpenHandler(() => ({ action: 'deny' }));
  const checkOrigin = (event, url) => {
    if (!url.startsWith(origin + '/')) event.preventDefault();
  };
  contents.on('will-navigate', checkOrigin);
  contents.on('will-redirect', checkOrigin);
  win.on('closed', () => { if (chatWindow === win) chatWindow = null; });
  return win;
}

async function openChat(phone, message) {
  if (typeof phone !== 'string' || !/^[1-9]\d{7,14}$/.test(phone) ||
      typeof message !== 'string' || message.length > 1600) {
    throw new Error('Invalid WhatsApp request.');
  }
  if (!net.isOnline()) return { offline: true };
  if (!chatWindow || chatWindow.isDestroyed()) chatWindow = createChatWindow();
  const win = chatWindow;
  const url = origin + '/send?phone=' + phone + '&text=' + encodeURIComponent(message);
  try {
    if (win.isMinimized()) win.restore();
    win.hide();
    await win.loadURL(url);
    win.show();
    win.focus();
    return { offline: false };
  } catch (err) {
    if (!win.isDestroyed()) win.destroy();
    if (!net.isOnline() || ['ERR_INTERNET_DISCONNECTED', 'ERR_NAME_NOT_RESOLVED', 'ERR_TIMED_OUT'].includes(err.code)) {
      return { offline: true };
    }
    throw err;
  }
}

function closeChat() {
  if (chatWindow && !chatWindow.isDestroyed()) chatWindow.destroy();
}

module.exports = { openChat, closeChat };
