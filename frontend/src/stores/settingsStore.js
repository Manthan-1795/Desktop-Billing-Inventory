import { create } from 'zustand';
import { fetchBusinessProfile } from '../services/settingsService';

const DEFAULT_BUSINESS_PROFILE = {
  company_name: 'SIMRAN COLLECTION',
  tagline: '',
  invoice_header_name: '',
  barcode_footer_text: 'SIMRAN COLLECTION',
  authorized_signatory_label: 'Authorized Signatory',
  show_barcode_footer: true,
  show_invoice_logo: true,
  show_business_address: true,
  show_contact_details: true,
  show_gstin: true,
  show_tagline: true,
  legal_name: '',
  gstin: '',
  pan: '',
  state_name: '',
  state_code: '',
  phone: '',
  email: '',
  website: '',
  address_line1: '',
  address_line2: '',
  city: '',
  pincode: '',
  country: 'India',
  has_logo: false,
  footer_note: '',
};

export function resolveBarcodeFooterText(profile) {
  if (profile && profile.show_barcode_footer === false) {
    return '';
  }
  const custom = profile?.barcode_footer_text?.trim();
  if (custom) return custom;
  const company = profile?.company_name?.trim();
  if (company) return company;
  return 'SIMRAN COLLECTION';
}

export const useSettingsStore = create((set, get) => ({
  businessProfile: DEFAULT_BUSINESS_PROFILE,
  loaded: false,
  loading: false,
  logoVersion: 0,

  loadBusinessProfile: async (force = false) => {
    const state = get();
    if (state.loading || (state.loaded && !force)) {
      return state.businessProfile;
    }
    set({ loading: true });
    try {
      const data = await fetchBusinessProfile();
      const merged = { ...DEFAULT_BUSINESS_PROFILE, ...(data || {}) };
      set({ businessProfile: merged, loaded: true, loading: false });
      return merged;
    } catch {
      set({ loading: false });
      return get().businessProfile;
    }
  },

  setBusinessProfile: (partial) => {
    set((state) => ({
      businessProfile: { ...state.businessProfile, ...(partial || {}) },
      loaded: true,
    }));
  },

  bumpLogoVersion: () => {
    set((state) => ({
      logoVersion: state.logoVersion + 1,
      businessProfile: { ...state.businessProfile, has_logo: true },
    }));
  },

  resetBusinessProfile: () => {
    set({
      businessProfile: DEFAULT_BUSINESS_PROFILE,
      loaded: false,
      loading: false,
      logoVersion: 0,
    });
  },
}));
