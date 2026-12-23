const { contextBridge, ipcRenderer } = require('electron');

contextBridge.exposeInMainWorld('desktopApp', {
  isElectron: true,
  platform: process.platform,
  apiBaseUrl: process.env.DBI_API_BASE_URL || null,
  localSecret: process.env.DBI_LOCAL_SECRET || null,
  versions: {
    electron: process.versions.electron,
    chrome: process.versions.chrome,
  },
  printInvoice: (invoiceId, token) => ipcRenderer.invoke('invoice:print', { invoiceId, token }),
  printHtml: (html, options) => ipcRenderer.invoke('html:print', { html, options }),
});
