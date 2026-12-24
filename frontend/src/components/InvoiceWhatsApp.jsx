import { useEffect, useRef, useState } from 'react';
import { Copy, Download, FolderOpen, WifiOff } from 'lucide-react';
import { Button, Input, LoadingSpinner, Modal, Textarea } from './ui';
import {
  copyInvoicePdf, downloadInvoicePdf, fetchWhatsAppOptions, prepareInvoiceShare,
} from '../services/invoiceService';
import { formatCurrency } from '../utils/formatters';
import { invoiceMessage, reserveChatTab, whatsappNumber } from '../utils/whatsapp';
import logo from './whatsapp.svg';

export function useWhatsAppOptions() {
  const [options, setOptions] = useState(null);
  useEffect(() => {
    let active = true;
    fetchWhatsAppOptions().then((o) => { if (active) setOptions(o); })
      .catch(() => { if (active) setOptions({ enabled: false }); });
    return () => { active = false; };
  }, []);
  return options;
}

export function WhatsAppButton({ label = 'Send on WhatsApp', stacked, className = '', ...props }) {
  return (
    <button
      type="button"
      aria-label={label}
      title={label}
      style={{ backgroundColor: 'rgb(37, 211, 102)' }}
      className={'inline-flex shrink-0 cursor-pointer items-center justify-center rounded-lg text-[13px] font-semibold text-[#062d1a] transition hover:brightness-95 focus-visible:outline-2 focus-visible:outline-offset-2 focus-visible:outline-emerald-700 disabled:cursor-not-allowed disabled:opacity-50 ' +
        (stacked ? 'w-full flex-col gap-0.5 py-1.5' : 'min-h-9 gap-2 px-3') + ' ' + className}
      {...props}
    >
      <img src={logo} alt="" aria-hidden="true" className={stacked ? 'h-6 w-6' : 'h-5 w-5'} />
      <span>{label}</span>
    </button>
  );
}

export function InvoiceWhatsApp({ invoiceId, onClose }) {
  const [data, setData] = useState(null);
  const [number, setNumber] = useState('');
  const [message, setMessage] = useState('');
  const [busy, setBusy] = useState(false);
  const [notice, setNotice] = useState('');
  const [problem, setProblem] = useState('');
  const [copyFailed, setCopyFailed] = useState(false);
  const [offline, setOffline] = useState(!navigator.onLine);
  const [reload, setReload] = useState(0);
  const lock = useRef(false);
  const desktop = window.desktopApp;
  const phone = whatsappNumber(number, data?.options.country_code);

  useEffect(() => {
    let active = true;
    const sync = () => setOffline(!navigator.onLine);
    window.addEventListener('online', sync);
    window.addEventListener('offline', sync);
    prepareInvoiceShare(invoiceId).then((res) => {
      if (!active) return;
      const saved = res.invoice.customer_phone || '';
      const formatted = whatsappNumber(saved, res.options.country_code);
      setNumber(formatted ? '+' + formatted : saved);
      setMessage(invoiceMessage(res));
      setData(res);
    }).catch((err) => {
      if (active) setProblem(err.normalized?.message || 'Unable to prepare the saved invoice PDF.');
    });
    return () => {
      active = false;
      window.removeEventListener('online', sync);
      window.removeEventListener('offline', sync);
    };
  }, [invoiceId, reload]);

  async function run(task) {
    if (lock.current) return;
    lock.current = true;
    setBusy(true);
    setProblem('');
    setNotice('');
    try {
      await task();
    } catch (err) {
      setProblem(err.normalized?.message || 'Could not complete the action. Please retry.');
    } finally {
      lock.current = false;
      setBusy(false);
    }
  }

  async function copyPdf() {
    const { copied } = await copyInvoicePdf(invoiceId);
    setCopyFailed(!copied);
    if (copied) setNotice('PDF copied. Press Ctrl+V in the customer’s WhatsApp chat.');
    else setProblem('Clipboard unavailable. Download the PDF and attach it manually.');
    return copied;
  }

  async function openChat(manual = false) {
    if (!navigator.onLine) return;
    const tab = desktop ? null : reserveChatTab();
    if (!desktop && !tab) {
      setProblem('Allow pop-ups to open WhatsApp Web.');
      return;
    }
    if (!manual) {
      try {
        if (!await copyPdf()) {
          tab?.cancel();
          return;
        }
      } catch (err) {
        tab?.cancel();
        throw err;
      }
    }
    try {
      if (desktop) {
        const result = await desktop.openWhatsApp(phone, message);
        if (result.offline) {
          setProblem('Connect to the internet to open WhatsApp Web.');
          return;
        }
      } else {
        tab.open(phone, message);
      }
      setNotice(manual ? 'Attach the downloaded PDF in WhatsApp.' : 'PDF copied. Press Ctrl+V in WhatsApp Web.');
    } catch {
      tab?.cancel();
      setProblem('WhatsApp could not open. Check your connection and try again.');
    }
  }

  return (
    <Modal open size="md" title="Send invoice on WhatsApp" onClose={() => { if (!lock.current) onClose(); }}>
      <div className="space-y-4">
        {!data && !problem && <LoadingSpinner label="Preparing invoice PDF…" />}
        {problem && <div role="alert" className="text-rose-600 dark:text-rose-400">{problem}</div>}
        {!data && problem && (
          <Button variant="outline" onClick={() => { setProblem(''); setReload((n) => n + 1); }}>Retry preparing PDF</Button>
        )}
        {data && (
          <>
            <div className="flex items-center justify-between gap-3 rounded-lg bg-[var(--bg-subtle)] p-3">
              <div className="min-w-0">
                <p className="truncate font-semibold text-[var(--text-primary)]">{data.invoice.customer_name_snapshot}</p>
                <p className="text-xs">Invoice {data.invoice.invoice_number}</p>
              </div>
              <strong className="text-base text-[var(--text-primary)]">{formatCurrency(data.invoice.total_amount)}</strong>
            </div>
            <Input type="tel" label="WhatsApp number" placeholder={'+' + data.options.country_code + ' …'}
              value={number} maxLength={32} disabled={busy} onChange={(e) => setNumber(e.target.value)}
              error={number && !phone ? 'Enter a valid number, including + and the country code for international numbers.' : ''}
              hint={phone ? 'Chat with +' + phone + ' · The saved customer record stays unchanged.' : 'Enter a number for this invoice only.'} />
            <Textarea label="Message" value={message} rows={4} maxLength={1600} disabled={busy}
              onChange={(e) => setMessage(e.target.value)} />
            <div className="flex flex-wrap items-center gap-2 text-xs">
              <span className="min-w-0 flex-1 truncate" title={data.filename}>{data.filename}</span>
              <Button variant="outline" size="sm" disabled={busy} onClick={() => run(copyPdf)}>
                <Copy size={15} /> Copy PDF
              </Button>
              {desktop && (
                <Button variant="outline" size="sm" disabled={busy} onClick={() => run(() => desktop.showInvoicePdf(data.filename))}>
                  <FolderOpen size={15} /> Show PDF
                </Button>
              )}
              <Button variant="outline" size="sm" disabled={busy} onClick={() => run(() => downloadInvoicePdf(invoiceId, data.filename))}>
                <Download size={15} /> Download PDF
              </Button>
            </div>
            {offline && <p className="flex gap-2 text-amber-700 dark:text-amber-400"><WifiOff size={16} /> Connect to the internet to open WhatsApp Web.</p>}
            <WhatsAppButton className="w-full" label="Open WhatsApp"
              disabled={busy || offline || !phone || !message.trim() || message.length > 1600} onClick={() => run(openChat)} />
            {copyFailed && !offline && (
              <Button variant="outline" disabled={busy || !phone || !message.trim()} onClick={() => run(() => openChat(true))}>
                Open WhatsApp without copying
              </Button>
            )}
            <p className="text-xs text-[var(--text-muted)]">
              Opening WhatsApp Web copies the PDF to your clipboard. Press Ctrl+V in the chat, check the file and press Send.
              If paste is unavailable, attach the PDF manually.
            </p>
            {notice && <p role="status" className="font-medium text-[var(--text-primary)]">{notice}</p>}
          </>
        )}
      </div>
    </Modal>
  );
}
