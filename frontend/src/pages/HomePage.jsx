import { useCallback, useEffect, useState } from 'react';
import {
  CheckCircle2,
  Database,
  Loader2,
  Monitor,
  RefreshCw,
  Server,
  XCircle,
} from 'lucide-react';
import {
  API_BASE_URL,
  fetchApiHealth,
  fetchDatabaseHealth,
} from '../services/api';

const INITIAL_STATUS = {
  state: 'loading',
  message: 'Checking connection...',
  meta: null,
};

function StatusBadge({ state }) {
  if (state === 'loading') {
    return (
      <span className="inline-flex items-center gap-1.5 rounded-full bg-amber-500/15 px-3 py-1 text-xs font-medium text-amber-300 ring-1 ring-amber-500/30">
        <Loader2 className="h-3.5 w-3.5 animate-spin" />
        Loading
      </span>
    );
  }

  if (state === 'success') {
    return (
      <span className="inline-flex items-center gap-1.5 rounded-full bg-emerald-500/15 px-3 py-1 text-xs font-medium text-emerald-300 ring-1 ring-emerald-500/30">
        <CheckCircle2 className="h-3.5 w-3.5" />
        Connected
      </span>
    );
  }

  return (
    <span className="inline-flex items-center gap-1.5 rounded-full bg-rose-500/15 px-3 py-1 text-xs font-medium text-rose-300 ring-1 ring-rose-500/30">
      <XCircle className="h-3.5 w-3.5" />
      Failed
    </span>
  );
}

export default function HomePage() {
  const [apiStatus, setApiStatus] = useState(INITIAL_STATUS);
  const [dbStatus, setDbStatus] = useState(INITIAL_STATUS);
  const [isRefreshing, setIsRefreshing] = useState(false);

  const isElectron =
    typeof window !== 'undefined' && Boolean(window.desktopApp?.isElectron);

  const runHealthChecks = useCallback(async () => {
    setIsRefreshing(true);
    setApiStatus({
      state: 'loading',
      message: 'Contacting PHP API...',
      meta: null,
    });
    setDbStatus({
      state: 'loading',
      message: 'Testing MySQL PDO connectivity...',
      meta: null,
    });

    const [apiResult, dbResult] = await Promise.allSettled([
      fetchApiHealth(),
      fetchDatabaseHealth(),
    ]);

    if (apiResult.status === 'fulfilled') {
      const payload = apiResult.value;
      setApiStatus({
        state: 'success',
        message: payload?.message || 'PHP API is reachable.',
        meta: payload?.data || null,
      });
    } else {
      const err = apiResult.reason;
      setApiStatus({
        state: 'error',
        message:
          err?.response?.data?.message ||
          err?.message ||
          'Unable to reach PHP API.',
        meta: null,
      });
    }

    if (dbResult.status === 'fulfilled') {
      const payload = dbResult.value;
      setDbStatus({
        state: 'success',
        message: payload?.message || 'MySQL connection succeeded.',
        meta: payload?.data || null,
      });
    } else {
      const err = dbResult.reason;
      setDbStatus({
        state: 'error',
        message:
          err?.response?.data?.message ||
          err?.message ||
          'Unable to connect to MySQL database.',
        meta: null,
      });
    }

    setIsRefreshing(false);
  }, []);

  useEffect(() => {
    runHealthChecks();
  }, [runHealthChecks]);

  return (
    <main className="min-h-screen bg-slate-950 px-6 py-12 text-slate-100">
      <div className="mx-auto max-w-3xl space-y-8">
        <header className="flex flex-col gap-4 border-b border-slate-800 pb-6 sm:flex-row sm:items-center sm:justify-between">
          <div>
            <p className="text-xs font-semibold tracking-wider text-sky-400 uppercase">
              Phase 2 Integration Verification
            </p>
            <h1 className="mt-1 text-2xl font-bold tracking-tight text-white">
              Desktop Billing &amp; Inventory
            </h1>
            <p className="mt-1 text-sm text-slate-400">
              Offline-first desktop shell &amp; local service connectivity
              check
            </p>
          </div>

          <button
            type="button"
            onClick={runHealthChecks}
            disabled={isRefreshing}
            className="inline-flex items-center justify-center gap-2 rounded-lg bg-sky-500 px-4 py-2 text-sm font-medium text-slate-950 transition hover:bg-sky-400 disabled:cursor-not-allowed disabled:opacity-60"
          >
            <RefreshCw
              className={`h-4 w-4 ${isRefreshing ? 'animate-spin' : ''}`}
            />
            Re-check Connections
          </button>
        </header>

        <section className="grid gap-4">
          <div className="rounded-xl border border-slate-800 bg-slate-900/70 p-5">
            <div className="flex items-center justify-between gap-4">
              <div className="flex items-center gap-3">
                <div className="rounded-lg bg-sky-500/15 p-2.5 text-sky-400">
                  <Monitor className="h-5 w-5" />
                </div>
                <div>
                  <h2 className="text-base font-semibold text-white">
                    Frontend Status
                  </h2>
                  <p className="text-sm text-slate-400">
                    React 19 + Vite + Tailwind CSS 4{' '}
                    {isElectron ? '(Electron Desktop)' : '(Browser Preview)'}
                  </p>
                </div>
              </div>
              <StatusBadge state="success" />
            </div>
          </div>

          <div className="rounded-xl border border-slate-800 bg-slate-900/70 p-5">
            <div className="flex items-center justify-between gap-4">
              <div className="flex items-center gap-3">
                <div className="rounded-lg bg-indigo-500/15 p-2.5 text-indigo-400">
                  <Server className="h-5 w-5" />
                </div>
                <div>
                  <h2 className="text-base font-semibold text-white">
                    PHP API Connection Status
                  </h2>
                  <p className="text-sm text-slate-400">{apiStatus.message}</p>
                </div>
              </div>
              <StatusBadge state={apiStatus.state} />
            </div>
            <div className="mt-3 text-xs text-slate-500">
              Endpoint: <code>{API_BASE_URL}/health</code>
              {apiStatus.meta?.php_version && (
                <span className="ml-3">
                  PHP {apiStatus.meta.php_version}
                </span>
              )}
            </div>
          </div>

          <div className="rounded-xl border border-slate-800 bg-slate-900/70 p-5">
            <div className="flex items-center justify-between gap-4">
              <div className="flex items-center gap-3">
                <div className="rounded-lg bg-emerald-500/15 p-2.5 text-emerald-400">
                  <Database className="h-5 w-5" />
                </div>
                <div>
                  <h2 className="text-base font-semibold text-white">
                    MySQL Database Connection Status
                  </h2>
                  <p className="text-sm text-slate-400">{dbStatus.message}</p>
                </div>
              </div>
              <StatusBadge state={dbStatus.state} />
            </div>
            <div className="mt-3 text-xs text-slate-500">
              Endpoint: <code>{API_BASE_URL}/health/database</code>
              {dbStatus.meta?.mysql_version && (
                <span className="ml-3">
                  MySQL {dbStatus.meta.mysql_version}
                </span>
              )}
            </div>
          </div>
        </section>
      </div>
    </main>
  );
}
