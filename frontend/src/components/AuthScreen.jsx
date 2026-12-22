import { useState } from 'react';
import { Lock, ShieldCheck } from 'lucide-react';
import { Button, Input } from './ui';
import { loginUser, setupInitialAdmin } from '../services/settingsService';
import { useAuthStore } from '../stores/authStore';

export function AuthScreen() {
  const needsSetup = useAuthStore((s) => s.needsSetup);
  const setAuthState = useAuthStore((s) => s.setAuthState);

  const [fullName, setFullName] = useState('');
  const [username, setUsername] = useState('');
  const [email, setEmail] = useState('');
  const [password, setPassword] = useState('');
  const [submitting, setSubmitting] = useState(false);
  const [error, setError] = useState('');

  const handleSubmit = async (e) => {
    e.preventDefault();
    setError('');
    setSubmitting(true);

    try {
      const session = needsSetup
        ? await setupInitialAdmin({
            full_name: fullName.trim(),
            username: username.trim(),
            email: email.trim() || null,
            password,
          })
        : await loginUser({
            username: username.trim(),
            password,
          });

      setAuthState({
        token: session.token,
        user: session.user,
        needsSetup: false,
      });
    } catch (err) {
      const fieldErrors = err?.normalized?.errors;
      const firstFieldMsg =
        fieldErrors && typeof fieldErrors === 'object'
          ? Object.values(fieldErrors).flat()[0]
          : null;
      setError(firstFieldMsg || err?.normalized?.message || 'Authentication failed.');
    } finally {
      setSubmitting(false);
    }
  };

  return (
    <div className="flex min-h-screen w-screen items-center justify-center bg-[var(--bg-canvas)] p-4 text-[var(--text-primary)]">
      <div className="w-full max-w-md rounded-2xl border border-[var(--border-color)] bg-[var(--bg-surface)] p-6 shadow-lg">
        <div className="mb-6 flex flex-col items-center text-center">
          <div className="mb-3 flex h-12 w-12 items-center justify-center rounded-xl bg-[var(--accent)] text-white shadow-sm">
            {needsSetup ? <ShieldCheck className="h-6 w-6" /> : <Lock className="h-6 w-6" />}
          </div>
          <h1 className="text-2xl font-semibold text-[var(--text-primary)]">
            {needsSetup ? 'Create Administrator Account' : 'Sign In to BillStack'}
          </h1>
          <p className="mt-1 text-sm text-[var(--text-muted)]">
            {needsSetup
              ? 'First-run setup: create your local administrator account to get started.'
              : 'Enter your local credentials to access Desktop Billing & Inventory.'}
          </p>
        </div>

        {error && (
          <div className="mb-4 rounded-lg border border-rose-200 bg-rose-50 px-3 py-2 text-xs text-rose-700 dark:border-rose-900 dark:bg-rose-950/40 dark:text-rose-300">
            {error}
          </div>
        )}

        <form onSubmit={handleSubmit} className="space-y-4">
          {needsSetup && (
            <Input
              label="Full Name"
              required
              value={fullName}
              onChange={(e) => setFullName(e.target.value)}
              placeholder="e.g., Rajesh Sharma"
              autoFocus
            />
          )}

          <Input
            label={needsSetup ? 'Username' : 'Username or Email'}
            required
            value={username}
            onChange={(e) => setUsername(e.target.value)}
            placeholder={needsSetup ? 'e.g., admin' : 'Enter username or email'}
            autoFocus={!needsSetup}
          />

          {needsSetup && (
            <Input
              label="Email (Optional)"
              type="email"
              value={email}
              onChange={(e) => setEmail(e.target.value)}
              placeholder="admin@company.local"
            />
          )}

          <Input
            label="Password"
            type="password"
            required
            value={password}
            onChange={(e) => setPassword(e.target.value)}
            placeholder={needsSetup ? 'Minimum 8 characters' : 'Enter your password'}
          />

          <Button type="submit" className="w-full" loading={submitting}>
            {needsSetup ? 'Create Administrator & Continue' : 'Sign In'}
          </Button>
        </form>
      </div>
    </div>
  );
}
