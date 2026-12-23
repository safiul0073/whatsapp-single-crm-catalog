'use strict';

import Alpine from 'alpinejs';

// Meta Business Asset Manager: tabbed view, live search across all 5 asset types + permissions,
// bulk select/clear helpers, and real-time selected counts for the sticky save bar.
Alpine.data('metaAssetsHub', (config = {}) => ({
  tab: 'all',
  query: '',
  counts: {
    whatsapp: Number(config.whatsappSelected || 0),
    messenger: Number(config.messengerSelected || 0),
    instagram: Number(config.instagramSelected || 0),
    ad_accounts: Number(config.adAccountsSelected || 0),
    catalogs: Number(config.catalogsSelected || 0),
  },

  init() {
    this.$nextTick(() => this.recount());
  },

  showSection(type) {
    return this.tab === 'all' || this.tab === type;
  },

  matches(searchable) {
    const q = this.query.trim().toLowerCase();

    return !q || String(searchable || '').toLowerCase().includes(q);
  },

  recount() {
    const form = this.$refs.assetsForm;
    if (!form) {
      return;
    }

    const whatsappRadio = form.querySelector('input[name="whatsapp"]:checked');
    this.counts.whatsapp = whatsappRadio && whatsappRadio.value ? 1 : 0;

    ['messenger', 'instagram', 'ad_accounts', 'catalogs'].forEach((type) => {
      this.counts[type] = form.querySelectorAll(`input[name="${type}[]"]:checked`).length;
    });
  },

  toggleAll(type, checked) {
    const form = this.$refs.assetsForm;
    if (!form) {
      return;
    }

    form.querySelectorAll(`input[name="${type}[]"]:not(:disabled)`).forEach((input) => {
      input.checked = Boolean(checked);
    });
    this.recount();
  },

  get totalSelected() {
    return this.counts.whatsapp
      + this.counts.messenger
      + this.counts.instagram
      + this.counts.ad_accounts
      + this.counts.catalogs;
  },
}));

// Page & Instagram Posts hub filter
Alpine.data('metaPostsList', () => ({
  statusFilter: 'all',
  query: '',

  matches(status, searchable) {
    const statusOk = this.statusFilter === 'all' || this.statusFilter === status;
    const q = this.query.trim().toLowerCase();

    return statusOk && (!q || String(searchable || '').toLowerCase().includes(q));
  },
}));

// Messenger Offers live preview & subscriber search
Alpine.data('metaOfferManager', (config = {}) => ({
  title: config.title || '',
  autoRequest: Boolean(config.autoRequest),
  statusFilter: 'all',
  query: '',

  matches(status, searchable) {
    const statusOk = this.statusFilter === 'all' || this.statusFilter === status;
    const q = this.query.trim().toLowerCase();

    return statusOk && (!q || String(searchable || '').toLowerCase().includes(q));
  },
}));
