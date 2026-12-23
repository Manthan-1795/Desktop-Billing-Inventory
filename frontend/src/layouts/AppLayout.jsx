import { useEffect } from 'react';
import { Outlet } from 'react-router-dom';
import { Sidebar } from '../components/Sidebar';
import { Header } from '../components/Header';
import { AuthScreen } from '../components/AuthScreen';
import { PageLoader, ToastContainer } from '../components/ui';
import { fetchAuthStatus } from '../services/settingsService';
import { useAuthStore } from '../stores/authStore';
import { useSettingsStore } from '../stores/settingsStore';

export function AppLayout() {
  const token = useAuthStore((s) => s.token);
  const user = useAuthStore((s) => s.user);
  const checked = useAuthStore((s) => s.checked);
  const setAuthState = useAuthStore((s) => s.setAuthState);
  const loadBusinessProfile = useSettingsStore((s) => s.loadBusinessProfile);

  useEffect(() => {
    if (user) {
      loadBusinessProfile(true);
    }
  }, [user, loadBusinessProfile]);

  useEffect(() => {
    let active = true;
    fetchAuthStatus()
      .then((status) => {
        if (!active) return;
        setAuthState({
          token: status.authenticated ? token : null,
          user: status.authenticated ? status.user : null,
          needsSetup: Boolean(status.needs_setup),
        });
      })
      .catch(() => {
        if (!active) return;
        setAuthState({ token: null, user: null, needsSetup: false });
      });
    return () => {
      active = false;
    };
  }, []);

  if (!checked) {
    return (
      <div className="flex h-screen w-screen items-center justify-center bg-[var(--bg-canvas)]">
        <PageLoader />
      </div>
    );
  }

  if (!user) {
    return (
      <>
        <AuthScreen />
        <ToastContainer />
      </>
    );
  }

  return (
    <div className="flex h-screen w-screen overflow-hidden bg-[var(--bg-canvas)] text-[var(--text-primary)]">
      <Sidebar />
      <div className="flex min-w-0 flex-1 flex-col overflow-hidden">
        <Header />
        <main className="flex-1 overflow-y-auto p-6">
          <div className="mx-auto max-w-7xl">
            <Outlet />
          </div>
        </main>
      </div>
      <ToastContainer />
    </div>
  );
}
