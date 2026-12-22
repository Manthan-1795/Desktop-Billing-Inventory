import { create } from 'zustand';

const TOKEN_KEY = 'dbi-session-token';

function readStoredToken() {
  if (typeof window === 'undefined') return null;
  return window.sessionStorage.getItem(TOKEN_KEY);
}

export const useAuthStore = create((set) => ({
  token: readStoredToken(),
  user: null,
  needsSetup: false,
  checked: false,

  setAuthState: ({ token, user, needsSetup }) => {
    if (typeof window !== 'undefined') {
      if (token) {
        window.sessionStorage.setItem(TOKEN_KEY, token);
      } else {
        window.sessionStorage.removeItem(TOKEN_KEY);
      }
    }
    set({
      token: token ?? null,
      user: user ?? null,
      needsSetup: Boolean(needsSetup),
      checked: true,
    });
  },

  clearAuth: () => {
    if (typeof window !== 'undefined') {
      window.sessionStorage.removeItem(TOKEN_KEY);
    }
    set({ token: null, user: null, checked: true });
  },
}));
