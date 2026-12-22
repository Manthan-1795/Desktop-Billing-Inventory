import { useEffect, useId, useRef, useState } from 'react';
import { Calendar, Search, X } from 'lucide-react';
import {
  formatIsoToDisplayDate,
  isValidDateStr,
  parseDisplayDateToIso,
} from '../../utils/validators';

const CONTROL_BASE =
  'w-full rounded-lg border bg-[var(--bg-surface)] text-sm text-[var(--text-primary)] placeholder:text-[var(--text-muted)] transition-colors duration-150 focus:outline-none focus:ring-2 focus:ring-[var(--accent)]/30 focus:border-[var(--accent)] disabled:cursor-not-allowed disabled:opacity-60';

function FieldWrapper({ id, label, hint, error, required, children, className = '' }) {
  return (
    <div className={`space-y-1.5 ${className}`}>
      {label && (
        <label
          htmlFor={id}
          className="block text-[13px] font-semibold text-[var(--text-primary)]/90"
        >
          {label}
          {required && <span className="ml-0.5 text-rose-500">*</span>}
        </label>
      )}
      {children}
      {error ? (
        <p id={`${id}-error`} className="text-xs text-rose-600 dark:text-rose-400">
          {error}
        </p>
      ) : hint ? (
        <p id={`${id}-hint`} className="text-xs text-[var(--text-muted)]">
          {hint}
        </p>
      ) : null}
    </div>
  );
}

export function Input({
  label,
  hint,
  error,
  required,
  id: providedId,
  className = '',
  wrapperClassName = '',
  type,
  value,
  onChange,
  onBlur,
  placeholder,
  min,
  max,
  disabled,
  ...props
}) {
  const autoId = useId();
  const id = providedId || autoId;

  if (type === 'date') {
    return (
      <DateInputField
        id={id}
        label={label}
        hint={hint}
        error={error}
        required={required}
        className={className}
        wrapperClassName={wrapperClassName}
        value={value}
        onChange={onChange}
        onBlur={onBlur}
        placeholder={placeholder}
        min={min}
        max={max}
        disabled={disabled}
        {...props}
      />
    );
  }

  const borderClass = error
    ? 'border-rose-500 focus:border-rose-500 focus:ring-rose-500/25'
    : 'border-[var(--border-strong)]';

  return (
    <FieldWrapper
      id={id}
      label={label}
      hint={hint}
      error={error}
      required={required}
      className={wrapperClassName}
    >
      <input
        id={id}
        type={type}
        value={value}
        onChange={onChange}
        onBlur={onBlur}
        placeholder={placeholder}
        min={min}
        max={max}
        disabled={disabled}
        aria-invalid={Boolean(error)}
        aria-describedby={error ? `${id}-error` : hint ? `${id}-hint` : undefined}
        className={`${CONTROL_BASE} ${borderClass} h-9 px-3 ${className}`}
        {...props}
      />
    </FieldWrapper>
  );
}

function DateInputField({
  id,
  label,
  hint,
  error,
  required,
  className = '',
  wrapperClassName = '',
  value = '',
  onChange,
  onBlur,
  placeholder = 'DD/MM/YYYY',
  min,
  max,
  disabled,
  ...props
}) {
  const pickerRef = useRef(null);
  const prevValueRef = useRef(value);
  const [displayText, setDisplayText] = useState(() => formatIsoToDisplayDate(String(value || '')));
  const [localError, setLocalError] = useState('');

  useEffect(() => {
    if (prevValueRef.current === value) return;
    prevValueRef.current = value;
    const strVal = String(value || '');
    if (!strVal) {
      setDisplayText('');
      setLocalError('');
      return;
    }
    if (isValidDateStr(strVal)) {
      setDisplayText(formatIsoToDisplayDate(strVal));
      setLocalError('');
    }
  }, [value]);

  const emitChange = (nextVal) => {
    if (typeof onChange === 'function') {
      onChange({ target: { value: nextVal, name: props.name || '' } });
    }
  };

  const handleTextChange = (e) => {
    const raw = e.target.value;
    setDisplayText(raw);
    const trimmed = raw.trim();

    if (!trimmed) {
      setLocalError('');
      emitChange('');
      return;
    }

    const iso = parseDisplayDateToIso(trimmed);
    if (iso) {
      setLocalError('');
      emitChange(iso);
    } else if (trimmed.length >= 10) {
      setLocalError('Invalid date. Use DD/MM/YYYY (e.g. 22/12/2026).');
      emitChange(trimmed);
    } else {
      setLocalError('');
    }
  };

  const handleTextBlur = (e) => {
    const trimmed = displayText.trim();
    if (trimmed && !parseDisplayDateToIso(trimmed)) {
      setLocalError('Invalid date. Use DD/MM/YYYY (e.g. 22/12/2026).');
      emitChange(trimmed);
    } else {
      setLocalError('');
    }
    if (typeof onBlur === 'function') {
      onBlur(e);
    }
  };

  const handlePickerChange = (e) => {
    const iso = e.target.value;
    if (!iso) {
      setDisplayText('');
      setLocalError('');
      emitChange('');
      return;
    }
    if (isValidDateStr(iso)) {
      setDisplayText(formatIsoToDisplayDate(iso));
      setLocalError('');
      emitChange(iso);
    }
  };

  const openPicker = () => {
    if (disabled || !pickerRef.current) return;
    try {
      if (typeof pickerRef.current.showPicker === 'function') {
        pickerRef.current.showPicker();
      } else {
        pickerRef.current.focus();
        pickerRef.current.click();
      }
    } catch {
      pickerRef.current.focus();
    }
  };

  const mergedError = error || localError;
  const borderClass = mergedError
    ? 'border-rose-500 focus:border-rose-500 focus:ring-rose-500/25'
    : 'border-[var(--border-strong)]';
  const pickerIsoValue = isValidDateStr(String(value || '')) ? String(value) : '';

  return (
    <FieldWrapper
      id={id}
      label={label}
      hint={hint}
      error={mergedError}
      required={required}
      className={wrapperClassName}
    >
      <div className="relative">
        <input
          id={id}
          type="text"
          inputMode="numeric"
          maxLength={10}
          value={displayText}
          onChange={handleTextChange}
          onBlur={handleTextBlur}
          placeholder={placeholder}
          disabled={disabled}
          aria-invalid={Boolean(mergedError)}
          aria-describedby={mergedError ? `${id}-error` : hint ? `${id}-hint` : undefined}
          className={`${CONTROL_BASE} ${borderClass} h-9 pl-3 pr-9 ${className}`}
          {...props}
        />
        <button
          type="button"
          tabIndex={-1}
          disabled={disabled}
          onClick={openPicker}
          aria-label="Open calendar"
          className="absolute right-2 top-1/2 -translate-y-1/2 rounded p-1 text-[var(--text-muted)] hover:text-[var(--text-primary)] disabled:pointer-events-none disabled:opacity-40"
        >
          <Calendar className="h-4 w-4" />
        </button>
        <input
          ref={pickerRef}
          type="date"
          tabIndex={-1}
          aria-hidden="true"
          value={pickerIsoValue}
          min={isValidDateStr(String(min || '')) ? min : undefined}
          max={isValidDateStr(String(max || '')) ? max : undefined}
          disabled={disabled}
          onChange={handlePickerChange}
          className="pointer-events-none absolute right-0 bottom-0 h-0 w-0 opacity-0"
        />
      </div>
    </FieldWrapper>
  );
}

export function SearchInput({
  value = '',
  onChange,
  onClear,
  placeholder = 'Search...',
  label,
  id: providedId,
  className = '',
  ...props
}) {
  const autoId = useId();
  const id = providedId || autoId;

  return (
    <div className={className}>
      {label && (
        <label htmlFor={id} className="sr-only">
          {label}
        </label>
      )}
      <div className="relative">
        <Search className="pointer-events-none absolute left-3 top-1/2 h-4 w-4 -translate-y-1/2 text-[var(--text-muted)]" />
        <input
          id={id}
          type="search"
          value={value}
          onChange={onChange}
          placeholder={placeholder}
          className={`${CONTROL_BASE} border-[var(--border-color)] bg-[var(--bg-subtle)] focus:bg-[var(--bg-surface)] h-9 pl-9 pr-8`}
          {...props}
        />
        {value && onClear && (
          <button
            type="button"
            onClick={onClear}
            aria-label="Clear search"
            className="absolute right-2 top-1/2 -translate-y-1/2 rounded p-0.5 text-[var(--text-muted)] hover:text-[var(--text-primary)]"
          >
            <X className="h-3.5 w-3.5" />
          </button>
        )}
      </div>
    </div>
  );
}

export function Select({
  label,
  hint,
  error,
  required,
  options = [],
  placeholder,
  id: providedId,
  className = '',
  wrapperClassName = '',
  children,
  ...props
}) {
  const autoId = useId();
  const id = providedId || autoId;
  const borderClass = error
    ? 'border-rose-500 focus:border-rose-500 focus:ring-rose-500/25'
    : 'border-[var(--border-strong)]';

  return (
    <FieldWrapper
      id={id}
      label={label}
      hint={hint}
      error={error}
      required={required}
      className={wrapperClassName}
    >
      <select
        id={id}
        aria-invalid={Boolean(error)}
        className={`${CONTROL_BASE} ${borderClass} h-9 px-3 ${className}`}
        {...props}
      >
        {placeholder && <option value="">{placeholder}</option>}
        {options.map((opt) => (
          <option key={opt.value} value={opt.value}>
            {opt.label}
          </option>
        ))}
        {children}
      </select>
    </FieldWrapper>
  );
}

export function Textarea({
  label,
  hint,
  error,
  required,
  rows = 3,
  id: providedId,
  className = '',
  wrapperClassName = '',
  ...props
}) {
  const autoId = useId();
  const id = providedId || autoId;
  const borderClass = error
    ? 'border-rose-500 focus:border-rose-500 focus:ring-rose-500/25'
    : 'border-[var(--border-strong)]';

  return (
    <FieldWrapper
      id={id}
      label={label}
      hint={hint}
      error={error}
      required={required}
      className={wrapperClassName}
    >
      <textarea
        id={id}
        rows={rows}
        aria-invalid={Boolean(error)}
        className={`${CONTROL_BASE} ${borderClass} px-3 py-2 ${className}`}
        {...props}
      />
    </FieldWrapper>
  );
}

export function Checkbox({
  label,
  description,
  id: providedId,
  className = '',
  ...props
}) {
  const autoId = useId();
  const id = providedId || autoId;

  return (
    <label
      htmlFor={id}
      className={`inline-flex items-start gap-2.5 cursor-pointer select-none ${className}`}
    >
      <input
        id={id}
        type="checkbox"
        className="mt-0.5 h-4 w-4 rounded border-[var(--border-strong)] text-[var(--accent)] focus:ring-2 focus:ring-[var(--accent)]/40"
        {...props}
      />
      <span className="text-sm leading-tight">
        <span className="font-medium text-[var(--text-primary)]">{label}</span>
        {description && (
          <span className="mt-0.5 block text-xs text-[var(--text-muted)]">
            {description}
          </span>
        )}
      </span>
    </label>
  );
}

export function RadioGroup({
  name,
  label,
  options = [],
  value,
  onChange,
  className = '',
}) {
  return (
    <fieldset className={`space-y-2 ${className}`}>
      {label && (
        <legend className="text-[13px] font-medium text-[var(--text-secondary)]">
          {label}
        </legend>
      )}
      <div className="flex flex-wrap gap-4">
        {options.map((opt) => (
          <label
            key={opt.value}
            className="inline-flex items-center gap-2 text-sm text-[var(--text-primary)] cursor-pointer select-none"
          >
            <input
              type="radio"
              name={name}
              value={opt.value}
              checked={value === opt.value}
              onChange={() => onChange?.(opt.value)}
              className="h-4 w-4 border-[var(--border-strong)] text-[var(--accent)] focus:ring-2 focus:ring-[var(--accent)]/40"
            />
            <span>{opt.label}</span>
          </label>
        ))}
      </div>
    </fieldset>
  );
}
