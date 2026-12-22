import { StrictMode } from 'react';
import { createRoot } from 'react-dom/client';
import './index.css';
import App from './App.jsx';

// Prevent accidental mouse-wheel changes on all numeric inputs
document.addEventListener(
  'wheel',
  (e) => {
    if (e.target instanceof HTMLInputElement && e.target.type === 'number') {
      e.preventDefault();
      e.target.blur();
    }
  },
  { passive: false }
);

// Auto-select default zero values on focus so typing replaces them immediately
document.addEventListener('focusin', (e) => {
  if (e.target instanceof HTMLInputElement && e.target.type === 'number') {
    const val = e.target.value.trim();
    if (val === '0' || val === '0.00' || val === '0.000') {
      requestAnimationFrame(() => e.target.select());
    }
  }
});

createRoot(document.getElementById('root')).render(
  <StrictMode>
    <App />
  </StrictMode>
);
