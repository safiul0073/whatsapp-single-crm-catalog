'use strict';

import Alpine from 'alpinejs';

const POPULAR_COUNTRIES = [
  { code: 'BD', name: 'Bangladesh' },
  { code: 'US', name: 'United States' },
  { code: 'GB', name: 'United Kingdom' },
  { code: 'CA', name: 'Canada' },
  { code: 'AE', name: 'UAE' },
  { code: 'IN', name: 'India' },
  { code: 'AU', name: 'Australia' },
];

// "Create ad" studio: reactive multi-step input showcase, live Facebook/Instagram feed preview,
// country tag builder, budget estimator, and on-demand Page post / creator partnership loaders.
Alpine.data('metaAdBuilder', (config) => ({
  kind: config.kind || 'product',
  name: config.name || '',
  adAccountId: config.adAccountId || '',
  pageId: config.pageId || '',
  instagramId: config.instagramId || '',
  productId: String(config.productId || ''),
  destination: config.destination || 'website',
  postId: config.postId || '',
  contentId: config.contentId || '',
  adCode: config.adCode || '',
  platform: config.platform || 'INSTAGRAM',
  message: config.message || '',
  dailyBudget: config.dailyBudget || '5',
  startsAt: config.startsAt || '',
  endsAt: config.endsAt || '',
  countriesText: config.countries || 'BD',
  customCountry: '',
  ageMin: Number(config.ageMin || 18),
  ageMax: Number(config.ageMax || 65),
  gender: config.gender || 'all',
  previewNetwork: 'facebook',
  search: '',
  creatorUsername: '',
  posts: [],
  content: [],
  postsLoaded: false,
  contentLoaded: false,
  loading: false,
  error: '',
  notice: '',

  adAccounts: Array.isArray(config.adAccounts) ? config.adAccounts : [],
  pages: Array.isArray(config.pages) ? config.pages : [],
  instagramAccounts: Array.isArray(config.instagramAccounts) ? config.instagramAccounts : [],
  products: Array.isArray(config.products) ? config.products : [],
  popularCountries: POPULAR_COUNTRIES,
  budgetPresets: [5, 10, 25, 50, 100],

  init() {
    if (!this.adAccountId && this.adAccounts.length) {
      this.adAccountId = String(this.adAccounts[0].id);
    }
    if (!this.pageId && this.pages.length) {
      this.pageId = String(this.pages[0].id);
    }
    if (!this.productId && this.products.length) {
      this.productId = String(this.products[0].id);
    }
  },

  get selectedAccount() {
    return this.adAccounts.find((item) => String(item.id) === String(this.adAccountId)) || this.adAccounts[0] || null;
  },

  get currency() {
    return (this.selectedAccount && this.selectedAccount.currency) ? this.selectedAccount.currency : 'USD';
  },

  get selectedPage() {
    return this.pages.find((item) => String(item.id) === String(this.pageId)) || this.pages[0] || null;
  },

  get selectedInstagram() {
    if (!this.instagramId) {
      return null;
    }

    return this.instagramAccounts.find((item) => String(item.id) === String(this.instagramId)) || null;
  },

  get selectedProduct() {
    return this.products.find((item) => String(item.id) === String(this.productId)) || null;
  },

  get selectedPost() {
    return this.posts.find((item) => String(item.id) === String(this.postId)) || null;
  },

  get selectedContent() {
    return this.content.find((item) => String(item.content_id) === String(this.contentId)) || null;
  },

  get countryList() {
    const raw = String(this.countriesText || '')
      .split(',')
      .map((code) => code.trim().toUpperCase())
      .filter((code) => /^[A-Z]{2}$/.test(code));

    return [...new Set(raw)];
  },

  get objectiveMeta() {
    if (this.kind === 'product' && this.destination === 'website') {
      return { code: 'OUTCOME_TRAFFIC', label: config.labels?.objectiveTraffic || 'Website Traffic' };
    }
    if (this.kind === 'partnership') {
      return { code: 'OUTCOME_AWARENESS', label: config.labels?.objectiveAwareness || 'Brand Awareness' };
    }
    if (this.kind === 'boost_post') {
      return { code: 'OUTCOME_ENGAGEMENT', label: config.labels?.objectiveEngagement || 'Post Engagement' };
    }

    return { code: 'OUTCOME_ENGAGEMENT', label: config.labels?.objectiveChats || 'Messaging Conversations' };
  },

  get ctaLabel() {
    if (this.kind === 'boost_post') {
      return config.labels?.ctaLearnMore || 'Learn More';
    }
    if (this.kind === 'partnership') {
      return config.labels?.ctaLearnMore || 'Learn More';
    }
    if (this.destination === 'messenger') {
      return config.labels?.ctaMessenger || 'Send Message';
    }
    if (this.destination === 'whatsapp') {
      return config.labels?.ctaWhatsapp || 'Send WhatsApp Message';
    }

    return config.labels?.ctaShopNow || 'Shop Now';
  },

  get numericBudget() {
    const value = Number.parseFloat(String(this.dailyBudget || '0'));

    return Number.isFinite(value) && value > 0 ? value : 0;
  },

  get weeklyBudgetLabel() {
    return `${this.currency} ${(this.numericBudget * 7).toFixed(2)}`;
  },

  get scheduleInfo() {
    if (!this.startsAt && !this.endsAt) {
      return {
        summary: config.labels?.runsContinuously || 'Starts when you press Start · Runs continuously',
        total: null,
      };
    }

    if (this.startsAt && this.endsAt) {
      const start = new Date(`${this.startsAt}T00:00:00`);
      const end = new Date(`${this.endsAt}T00:00:00`);
      const days = Math.round((end.getTime() - start.getTime()) / 86400000);

      if (days > 0) {
        return {
          summary: `${this.startsAt} → ${this.endsAt} (${days}d)`,
          total: `${this.currency} ${(this.numericBudget * days).toFixed(2)}`,
        };
      }
    }

    return {
      summary: this.startsAt ? `${this.startsAt} → ${this.endsAt || '∞'}` : `→ ${this.endsAt}`,
      total: null,
    };
  },

  get genderLabel() {
    if (this.gender === 'women') {
      return config.labels?.women || 'Women';
    }
    if (this.gender === 'men') {
      return config.labels?.men || 'Men';
    }

    return config.labels?.everyone || 'Everyone';
  },

  get previewBrandName() {
    if (this.previewNetwork === 'instagram' && this.selectedInstagram) {
      return this.selectedInstagram.username ? `@${this.selectedInstagram.username}` : this.selectedInstagram.name;
    }

    return this.selectedPage?.name || 'Your Page';
  },

  get previewSubtitle() {
    if (this.kind === 'partnership') {
      const creator = this.selectedContent?.creator || '@creator';

      return `${config.labels?.paidPartnership || 'Paid partnership with'} ${creator}`;
    }

    return config.labels?.sponsored || 'Sponsored';
  },

  get previewText() {
    if (this.kind === 'boost_post') {
      return this.selectedPost?.message || config.labels?.pickPostPreview || 'Load and choose a Facebook Page post to preview it here.';
    }
    if (this.kind === 'partnership') {
      return this.message || this.selectedContent?.caption || config.labels?.pickCreatorPreview || 'Select a creator post or paste a partnership ad code to preview.';
    }

    return this.message || (this.selectedProduct ? this.selectedProduct.name : (config.labels?.writeCopyPreview || 'Your ad copy will appear here as you type.'));
  },

  get previewImage() {
    if (this.kind === 'boost_post') {
      return this.selectedPost?.picture || null;
    }
    if (this.kind === 'product') {
      return this.selectedProduct?.image_url || null;
    }

    return null;
  },

  get previewHeadline() {
    if (this.kind === 'product') {
      return this.selectedProduct?.name || this.name || 'Product title';
    }
    if (this.kind === 'partnership') {
      return this.selectedContent?.creator || this.name || 'Partnership Ad';
    }

    return this.selectedPage?.name || this.name || 'Facebook Page Post';
  },

  get previewSubline() {
    if (this.kind === 'product') {
      if (this.destination === 'messenger') {
        return config.labels?.chatMessengerSub || 'Chat directly on Messenger';
      }
      if (this.destination === 'whatsapp') {
        return config.labels?.chatWhatsappSub || 'Chat directly on WhatsApp';
      }

      return this.selectedProduct?.price || config.labels?.storeLinkSub || 'Shop online';
    }

    return this.selectedPage?.name || '';
  },

  toggleCountry(code) {
    const normalized = String(code || '').trim().toUpperCase();
    if (!/^[A-Z]{2}$/.test(normalized)) {
      return;
    }

    const list = this.countryList;
    const next = list.includes(normalized)
      ? list.filter((item) => item !== normalized)
      : [...list, normalized];

    this.countriesText = next.join(', ');
  },

  addCustomCountry() {
    const codes = String(this.customCountry || '')
      .split(/[\s,]+/)
      .map((code) => code.trim().toUpperCase())
      .filter((code) => /^[A-Z]{2}$/.test(code));

    if (!codes.length) {
      return;
    }

    const next = [...new Set([...this.countryList, ...codes])];
    this.countriesText = next.join(', ');
    this.customCountry = '';
  },

  removeCountry(code) {
    const next = this.countryList.filter((item) => item !== code);
    this.countriesText = next.join(', ');
  },

  setBudget(amount) {
    this.dailyBudget = String(amount);
  },

  setAgeRange(min, max) {
    this.ageMin = min;
    this.ageMax = max;
  },

  applyCopyPreset(text) {
    const productName = this.selectedProduct?.name || 'our latest collection';
    this.message = text.replace('{product}', productName);
  },

  async loadPosts() {
    if (!this.pageId) {
      this.error = config.choosePageLabel;
      return;
    }

    await this.fetchList(config.postsUrl, { page_id: this.pageId }, (data) => {
      this.posts = data.posts || [];
      this.postsLoaded = true;
    });
  },

  async loadContent() {
    if (!this.pageId) {
      this.error = config.choosePageLabel;
      return;
    }

    await this.fetchList(config.contentUrl, {
      page_id: this.pageId,
      instagram_account_id: this.instagramId,
      search: this.search,
    }, (data) => {
      this.content = data.content || [];
      this.contentLoaded = true;
    });
  },

  pickContent(item) {
    this.contentId = item.content_id;
    this.adCode = item.ad_code || '';
    this.platform = item.platform || 'INSTAGRAM';
  },

  async askCreator() {
    this.error = '';
    this.notice = '';

    if (!this.instagramId || !this.creatorUsername) {
      this.error = config.creatorLabel;
      return;
    }

    try {
      const response = await window.axios.post(config.permissionUrl, {
        instagram_account_id: this.instagramId,
        creator_username: this.creatorUsername,
      }, { headers: { Accept: 'application/json' } });
      this.notice = response.data.message || '';
      this.creatorUsername = '';
    } catch (error) {
      this.error = this.messageFrom(error);
    }
  },

  async fetchList(url, params, apply) {
    this.loading = true;
    this.error = '';

    try {
      const response = await window.axios.get(url, { params, headers: { Accept: 'application/json' } });
      apply(response.data);
    } catch (error) {
      this.error = this.messageFrom(error);
    } finally {
      this.loading = false;
    }
  },

  messageFrom(error) {
    const data = error?.response?.data || {};
    const first = data.errors ? Object.values(data.errors)[0] : null;

    return (Array.isArray(first) ? first[0] : first) || data.message || config.failedLabel;
  },
}));

// "My ads" list filter (status pills + live keyword search)
Alpine.data('metaAdsList', () => ({
  statusFilter: 'all',
  query: '',

  matches(status, searchable) {
    const statusOk = this.statusFilter === 'all' || this.statusFilter === status;
    const q = this.query.trim().toLowerCase();
    const queryOk = !q || String(searchable || '').toLowerCase().includes(q);

    return statusOk && queryOk;
  },
}));
