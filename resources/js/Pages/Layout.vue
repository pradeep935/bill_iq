<template>
  <div class="bill-app" :class="{ 'menu-open': menuOpen }" :data-section="currentPageSection.key">
    <button class="bill-menu-backdrop" type="button" aria-label="Close menu" @click="menuOpen = false"></button>

    <aside class="bill-sidebar">
      <div class="bill-brand">
        <span class="bill-logo">Rs.</span>
        <div>
          <strong>Bill IQ</strong>
          <small>Billing + Accounting</small>
        </div>
      </div>

      <div class="bill-company">
        <strong>{{ roleId === 1 ? 'Bill IQ Platform' : currentBusiness.name }}</strong>
        <span>{{ roleId === 1 ? 'Super Admin console' : `${currentBranch.name} - FY ${currentFinancialYear.name}` }}</span>
        <div class="bill-module-picker">
          <button type="button" title="Switch module" @click="moduleOpen = !moduleOpen">
            {{ activeSection.label }}
            <span>v</span>
          </button>
          <div v-if="moduleOpen" class="bill-module-menu">
            <button
              v-for="section in visibleSections"
              :key="section.key"
              type="button"
              :class="{ active: section.key === activeSection.key }"
              :title="`Open ${section.label}`"
              @click="selectSection(section.key)"
            >
              <span class="bill-module-icon" v-html="iconSvg(section.icon)"></span>
              {{ section.label }}
            </button>
          </div>
        </div>
      </div>

      <nav ref="navRef" class="bill-nav">
        <div class="bill-nav-section" :key="activeSection.key">
          <span class="bill-nav-heading">{{ activeSection.label }}</span>
          <template v-for="(item, index) in activeNavItems" :key="item.href">
            <span v-if="item.group && item.group !== activeNavItems[index - 1]?.group" class="bill-nav-group">{{ item.group }}</span>
            <a :class="{ active: navPage === item.page }" :href="normalizeUrl(item.href)" :title="item.label">
              <span class="bill-nav-icon" v-html="iconSvg(item.icon)"></span>
              {{ item.label }}
            </a>
          </template>
        </div>
      </nav>

      <div class="bill-sidebar-footer">
        <button class="bill-logout" type="button" title="Logout" @click="logout">
          <span class="bill-nav-icon" v-html="iconSvg('log-out')"></span>
          Logout
        </button>
      </div>
    </aside>

    <main class="bill-main">
      <header class="bill-topbar">
        <div class="bill-topbar-left">
          <button class="bill-menu" type="button" aria-label="Open menu" title="Open menu" @click="menuOpen = true">
            <span class="bill-nav-icon" v-html="iconSvg('menu')"></span>
          </button>
          <button v-if="page !== 'dashboard'" class="bill-back" type="button" aria-label="Back" title="Back" @click="goBack">
            <span class="bill-nav-icon" v-html="iconSvg('arrow-left')"></span>
          </button>
          <slot name="topbar-title" />
        </div>
        <button v-if="roleId !== 1" class="bill-mobile-search-toggle" type="button" aria-label="Search invoices, customers and products" aria-controls="bill-global-search" :aria-expanded="mobileSearchOpen" @click="toggleMobileSearch">
          <span class="bill-nav-icon" v-html="iconSvg('search')"></span>
        </button>

        <div v-if="roleId !== 1" class="bill-saas-context" aria-label="Current tenant context">
          <label title="Switch business">
            <span>Business</span>
            <select v-model="selectedBusinessId" aria-label="Current business" @change="switchContext">
              <option v-for="business in businesses" :key="business.id" :value="business.id">{{ business.name }}</option>
            </select>
          </label>
          <label title="Switch branch">
            <span>Branch</span>
            <select v-model="selectedBranchId" aria-label="Current branch" @change="switchContext">
              <option v-for="branch in branches" :key="branch.id" :value="branch.id">{{ branch.name }}</option>
            </select>
          </label>
          <label title="Switch financial year">
            <span>FY</span>
            <select v-model="selectedFinancialYearValue" aria-label="Current financial year" @change="switchContext">
              <option v-for="year in financialYears" :key="year.id || year.name" :value="year.id || year.name">{{ year.name }}</option>
            </select>
          </label>
        </div>

        <div v-if="roleId !== 1" id="bill-global-search" class="bill-global-search" :class="{ 'is-mobile-open': mobileSearchOpen }">
          <span class="bill-nav-icon" v-html="iconSvg('search')"></span>
          <input ref="globalSearchInput" v-model="globalSearch" type="search" aria-label="Search invoices, customers and products" placeholder="Search invoices, customers, products" autocomplete="off" @input="onSearchInput" @keyup.enter="runGlobalSearch" @keyup.esc="searchOpen = false" @blur="closeSearchSoon" @focus="searchOpen = searchGroups.length > 0" />
          <div v-if="searchOpen" class="bill-search-pop">
            <div v-for="group in searchGroups" :key="group.label" class="bill-search-group">
              <span>{{ group.label }}</span>
              <a v-for="item in group.items" :key="item.href + item.title" :href="normalizeUrl(item.href)" @mousedown.prevent>
                <strong>{{ item.title }}</strong><small>{{ item.sub }}</small>
              </a>
            </div>
          </div>
        </div>

        <span id="pos-net-slot" class="pos-net-slot"></span>

        <div class="bill-top-actions" v-if="isSalesInvoicePage">
          <a v-if="canBill && permissions['sales.create'] !== false" :href="routeUrl('app.sales.pos', '/app/sales/pos')" title="Create a new sales invoice">
            <span class="bill-nav-icon" v-html="iconSvg('receipt')"></span>
            <span class="top-label">New Invoice</span>
          </a>
        </div>

        <div class="bill-top-actions" v-else>
          <a v-if="canBill && permissions['sales.create'] !== false" :href="routeUrl('app.sales.pos', '/app/sales/pos')" title="Create a new bill">
            <span class="bill-nav-icon" v-html="iconSvg('receipt')"></span>
            <span class="top-label">New Bill</span>
          </a>
          <a v-if="canVoucher" :href="routeUrl('app.accounting.vouchers', '/app/accounting/vouchers')" title="Open accounting vouchers">
            <span class="bill-nav-icon" v-html="iconSvg('file-plus')"></span>
            <span class="top-label">Voucher</span>
          </a>
          <a v-if="canReports" :href="routeUrl('app.reports.business', '/app/reports/business')" title="Open reports">
            <span class="bill-nav-icon" v-html="iconSvg('bar-chart')"></span>
            <span class="top-label">Reports</span>
          </a>
          <button type="button" class="icon-only" title="Notifications" aria-label="Notifications" @click="showNotice('No unread notifications.')">
            <span class="bill-nav-icon" v-html="iconSvg('bell')"></span>
          </button>
          <button type="button" class="icon-only" title="Help center" aria-label="Help" @click="pageHelpRef?.show() || showNotice('BillIQ help is available from Settings > Support.')">
            <span class="bill-nav-icon" v-html="iconSvg('circle-help')"></span>
          </button>
        </div>

        <a class="bill-user" :href="routeUrl('profile.edit', '/profile')" title="Open user profile">
          <span>{{ userInitials }}</span>
          <div>
            <strong>{{ userName }}</strong>
            <small>{{ roleLabel }}</small>
          </div>
        </a>
      </header>
      <PageHelp ref="pageHelpRef" :key="page + title" :page="page" :title="title" />
      <GovtNotices v-if="roleId !== 1 && activeSection.key === 'accounting'" />
      <slot />
    </main>
    <!-- Phone only (see app.css): the main places one thumb away, like an app. -->
    <nav v-if="tabs.length" class="app-tabbar" aria-label="Main">
      <a v-for="tab in tabs" :key="tab.page" :href="tab.href" :class="{ active: tabActive(tab), main: tab.main }">
        <span class="bill-nav-icon" v-html="iconSvg(tab.icon)"></span>
        <span class="app-tab-label">{{ tab.label }}</span>
      </a>
      <button type="button" :class="{ active: menuOpen }" @click="menuOpen = true">
        <span class="bill-nav-icon" v-html="iconSvg('ellipsis')"></span>
        <span class="app-tab-label">More</span>
      </button>
    </nav>
    <AssistantChat v-if="!departmentPages" :page="page" />
  </div>
</template>

<script setup>
import { computed, nextTick, onMounted, ref, watchEffect } from 'vue';
import { router, usePage } from '@inertiajs/vue3';
import { revokeOfflineAccess } from '../Support/offlineAccess.js';
import AssistantChat from '../Components/Assistant/AssistantChat.vue';
import PageHelp from '../Components/Help/PageHelp.vue';
import GovtNotices from '../Components/Common/GovtNotices.vue';

const props = defineProps({
  page: { type: String, required: true },
  title: { type: String, required: true },
});

const pageHelpRef = ref(null);
const navRef = ref(null);
// Long sections scroll: keep the open screen visible in the menu.
onMounted(() => nextTick(() => navRef.value?.querySelector('a.active')?.scrollIntoView({ block: 'nearest' })));
const menuOpen = ref(false);
const mobileSearchOpen = ref(false);
const globalSearchInput = ref(null);

// The installed app has no browser toolbar, so the header carries its own Back button.
function goBack() {
    if (window.history.length > 1) window.history.back();
    else router.visit(routeUrl('business.dashboard', '/business-dashboard'));
}

function toggleMobileSearch() {
    mobileSearchOpen.value = !mobileSearchOpen.value;
    if (mobileSearchOpen.value) nextTick(() => globalSearchInput.value?.focus());
}
const moduleOpen = ref(false);
const selectedSectionKey = ref('');
const globalSearch = ref('');
const inertiaPage = usePage();
const roleId = computed(() => Number(inertiaPage.props.auth?.user?.role_id || inertiaPage.props.role_id || 2));
const userName = computed(() => inertiaPage.props.auth?.user?.name || 'BillIQ User');
const userInitials = computed(() => userName.value.split(' ').map((part) => part[0]).join('').slice(0, 2).toUpperCase());
const baseUrl = computed(() => String(inertiaPage.props.app?.base_url || '').replace(/\/$/, ''));
const dashboardRoutes = computed(() => inertiaPage.props.routes || {});
const permissions = computed(() => inertiaPage.props.permissions || {});
const context = computed(() => inertiaPage.props.context || {});
const currentBusiness = computed(() => context.value.business || { id: '', name: 'BillIQ' });
const currentBranch = computed(() => context.value.branch || { id: '', name: 'Primary Branch' });
const currentFinancialYear = computed(() => {
  const year = context.value.financial_year;
  // The staff page sends the year as plain text.
  if (typeof year === 'string') return { id: '', name: year };
  return year || { id: '', name: inertiaPage.props.app?.financial_year || 'Current' };
});
const businesses = computed(() => context.value.businesses?.length ? context.value.businesses : [currentBusiness.value]);
const branches = computed(() => context.value.branches?.length ? context.value.branches : [currentBranch.value]);
const financialYears = computed(() => context.value.financial_years?.length ? context.value.financial_years : [currentFinancialYear.value]);
const selectedBusinessId = ref(currentBusiness.value.id || '');
const selectedBranchId = ref(currentBranch.value.id || '');
const selectedFinancialYearValue = ref(currentFinancialYear.value.id || currentFinancialYear.value.name || '');
const isSalesInvoicePage = computed(() => props.page === 'sales');
// Screens that are not menu items keep their parent menu item highlighted.
const pageParents = { 'gst-imports': 'gst', 'company-onboarding': 'onboarding' };
// Sales Orders shares the "sales" page key with the invoice list but has its own menu entry.
const navPage = computed(() => (props.page === 'platform' && props.title === 'CRM' ? 'platform-crm' : props.page === 'sales' && props.title === 'Sales Orders' ? 'sales-orders' : (pageParents[props.page] || props.page)));
// Staff (role 3) only gets New Bill in the top bar; Voucher and Reports are not open to them.
const departmentPages = computed(() => inertiaPage.props.auth?.user?.pages || null);
const canVoucher = computed(() => roleId.value !== 1 && !departmentPages.value && roleId.value !== 3 && permissions.value['accounting.create'] !== false);
const canBill = computed(() => roleId.value !== 1 && (!departmentPages.value || departmentPages.value.includes('pos')));
const canReports = computed(() => roleId.value !== 1 && !departmentPages.value && roleId.value !== 3 && permissions.value['reports.view'] !== false);

const platformTabs = [
  { page: 'platform', label: 'Companies', icon: 'building-2', href: '/app/platform' },
  { page: 'platform-crm', label: 'CRM', icon: 'users', href: '/app/platform?view=crm' },
  { page: 'platform-plans', label: 'Plans', icon: 'cloud-cog', href: '/app/platform/plans' },
  { page: 'platform-notices', label: 'Notices', icon: 'bell', href: '/app/platform/notices' },
];
const tabs = computed(() => roleId.value === 1 ? platformTabs : [
  !departmentPages.value && { page: 'dashboard', label: 'Home', icon: 'layout-dashboard', href: routeUrl('business.dashboard', '/business-dashboard') },
  canBill.value && { page: 'sales', label: 'Invoices', icon: 'receipt', href: routeUrl('app.sales.invoices', '/app/sales/invoices') },
  canBill.value && { page: 'pos', label: 'New Bill', icon: 'scan-barcode', href: routeUrl('app.sales.pos', '/app/sales/pos'), main: true },
  canBill.value && !departmentPages.value && { page: 'customers', label: 'Customers', icon: 'users', href: routeUrl('app.sales.customers', '/app/sales/customers') },
].filter(Boolean));
const tabActive = (tab) => navPage.value === tab.page;

const roleLabel = computed(() => {
  if (roleId.value === 1) return 'Super Admin';
  if (roleId.value === 3) return 'Staff';
  if (roleId.value === 4) return 'Sales';
  if (roleId.value === 5) return 'Purchase';
  return 'Business Owner';
});

const appUrl = (path) => `${baseUrl.value}/${String(path || '').replace(/^\/+/, '')}`;
const normalizeUrl = (url) => {
  if (!url || String(url).startsWith('http')) return url || '#';
  if (baseUrl.value && String(url).startsWith(`${baseUrl.value}/`)) return url;
  return appUrl(url);
};
const routeUrl = (name, fallback) => normalizeUrl(dashboardRoutes.value?.[name]?.url || fallback);

// Each section is one entry of the module picker; "group" is a sub-heading inside it. Daily work comes first.
const sections = [
  {
    key: 'dashboard',
    label: 'HOME',
    icon: 'layout-dashboard',
    items: [
      { label: 'Business Dashboard', page: 'dashboard', href: routeUrl('business.dashboard', '/business-dashboard'), icon: 'layout-dashboard' },
      { label: 'Platform (All Companies)', page: 'platform', href: routeUrl('app.platform', '/app/platform'), icon: 'building-2', superAdminOnly: true },
      { label: 'Admin Workspace', page: 'admin-workspace', href: routeUrl('app.admin.workspace', '/app/admin/workspace'), icon: 'shield-check' },
      { label: 'Staff Workspace', page: 'staff-workspace', href: routeUrl('app.staff.workspace', '/app/staff/workspace'), icon: 'users' },
      { label: 'Onboarding', page: 'onboarding', href: routeUrl('app.onboarding', '/app/onboarding'), icon: 'clipboard-check' },
    ],
  },
  {
    key: 'sales',
    label: 'SALES',
    icon: 'receipt',
    items: [
      { group: 'Billing', label: 'POS Billing', page: 'pos', href: routeUrl('app.sales.pos', '/app/sales/pos'), icon: 'scan-barcode' },
      { group: 'Billing', label: 'Sales Invoices', page: 'sales', href: routeUrl('app.sales.invoices', '/app/sales/invoices'), icon: 'receipt' },
      { group: 'Billing', label: 'Proforma Invoices', page: 'proforma', access: 'sales', href: routeUrl('app.sales.proforma', '/app/sales/proforma'), icon: 'file-text' },
      { group: 'Billing', label: 'Sales Returns', page: 'sales-returns', href: routeUrl('app.sales.returns', '/app/sales/returns'), icon: 'rotate-cw' },
      { group: 'Billing', label: 'Credit / Debit Notes', page: 'sales-notes', access: 'sales-returns', href: routeUrl('app.sales.notes', '/app/sales/notes'), icon: 'file-text' },
      { group: 'Orders', label: 'Sales Orders & Challans', page: 'sales-orders', access: 'sales', hideForStaff: true, href: routeUrl('app.sales.orders', '/app/sales/orders'), icon: 'clipboard-list' },
      { group: 'Customers', label: 'Customers', page: 'customers', href: routeUrl('app.sales.customers', '/app/sales/customers'), icon: 'users' },
      { group: 'Customers', label: 'Payment Reminders', page: 'payment-reminders', href: routeUrl('app.sales.payment-reminders', '/app/sales/payment-reminders'), icon: 'bell' },
      { group: 'Goods Out', label: 'Stock Outward', page: 'inventory-outward', href: routeUrl('app.sales.stock-outward', '/app/sales/stock-outward'), icon: 'package-minus' },
      { group: 'Goods Out', label: 'Reserved Stock', page: 'inventory-reserved', href: routeUrl('app.sales.reserved-stock', '/app/sales/reserved-stock'), icon: 'bookmark-check' },
    ],
  },
  // A module of its own, only for companies the Super Admin gave the online store to.
  ...(inertiaPage.props.features?.online_store ? [{
    key: 'online-store',
    label: 'ONLINE STORE',
    icon: 'shopping-bag',
    items: [
      { group: 'Online Store', label: 'Orders', page: 'online-store', access: 'online-store', href: '/app/online-store?tab=orders', icon: 'clipboard-list' },
      { group: 'Online Store', label: 'Products', page: 'online-store-products', access: 'online-store', href: '/app/online-store?tab=products', icon: 'package' },
      { group: 'Online Store', label: 'Store Settings', page: 'online-store-settings', access: 'online-store', href: '/app/online-store?tab=settings', icon: 'settings' },
    ],
  }] : []),
  {
    key: 'purchase',
    label: 'PURCHASE',
    icon: 'shopping-bag',
    items: [
      { group: 'Buying', label: 'Purchases', page: 'purchases', href: routeUrl('app.purchase.bills', '/app/purchase/bills'), icon: 'shopping-bag' },
      { group: 'Buying', label: 'Supplier Bills', page: 'supplier-bills', href: routeUrl('app.purchase.network', '/app/purchase/network'), icon: 'clipboard-list' },
      { group: 'Buying', label: 'Purchase Returns', page: 'purchase-returns', href: routeUrl('app.purchase.returns', '/app/purchase/returns'), icon: 'rotate-cw' },
      { group: 'Buying', label: 'Suppliers', page: 'suppliers', href: routeUrl('app.purchase.suppliers', '/app/purchase/suppliers'), icon: 'truck' },
      { group: 'Orders', label: 'Reorder Suggestions', page: 'inventory-reorder', href: routeUrl('app.purchase.reorder', '/app/purchase/reorder'), icon: 'rotate-cw' },
      { group: 'Orders', label: 'Inventory Orders', page: 'inventory-orders', href: routeUrl('app.purchase.orders', '/app/purchase/orders'), icon: 'clipboard-list' },
      { group: 'Orders', label: 'Stock Inward / GRN', page: 'inventory-inward', href: routeUrl('app.purchase.grn', '/app/purchase/grn'), icon: 'package-plus' },
    ],
  },
  {
    key: 'stock',
    label: 'INVENTORY',
    icon: 'boxes',
    items: [
      ...([1, 2].includes(roleId.value) ? [{ group: 'Items', label: 'Packing Management', page: 'packing-management', href: routeUrl('app.inventory.packing', '/app/inventory/packing'), icon: 'package' }] : []),
      { group: 'Items', label: 'Product Master', page: 'products', href: routeUrl('app.inventory.products', '/app/inventory/products'), icon: 'tag' },
      { group: 'Items', label: 'HSN/SAC Master', page: 'business-hsn-master', href: routeUrl('app.inventory.hsn-master', '/app/inventory/hsn-master'), icon: 'file-text' },
      { group: 'Items', label: 'Barcode Center', page: 'inventory-barcode-center', href: routeUrl('app.inventory.barcode-center', '/app/inventory/barcode-center'), icon: 'barcode' },
      { group: 'Stock', label: 'Current Stock', page: 'inventory-current-stock', href: routeUrl('app.inventory.current-stock', '/app/inventory/current-stock'), icon: 'warehouse' },
      { group: 'Stock', label: 'Inventory Dashboard', page: 'inventory', href: routeUrl('app.inventory.dashboard', '/app/inventory'), icon: 'boxes' },
      { group: 'Stock', label: 'Opening Stock', page: 'opening-stock', href: routeUrl('app.inventory.opening-stock', '/app/inventory/add'), icon: 'package-plus' },
      { group: 'Stock', label: 'Stock Adjustment', page: 'inventory-adjustment', href: routeUrl('app.warehouse.adjustment', '/app/warehouse/adjustment'), icon: 'sliders' },
      { group: 'Stock', label: 'Physical Audit', page: 'inventory-audit', href: routeUrl('app.warehouse.audit', '/app/warehouse/audit'), icon: 'search-check' },
      { group: 'Stock', label: 'Inventory Vouchers', page: 'inventory-vouchers', href: routeUrl('app.inventory.vouchers', '/app/inventory/vouchers'), icon: 'file-stack' },
      { group: 'Warehouse', label: 'Warehouses / Bins', page: 'inventory-warehouses', href: routeUrl('app.warehouse.warehouses', '/app/warehouse/warehouses'), icon: 'warehouse' },
      { group: 'Warehouse', label: 'Stock Transfer', page: 'inventory-transfer', href: routeUrl('app.warehouse.transfer', '/app/warehouse/transfer'), icon: 'arrow-left-right' },
      { group: 'Warehouse', label: 'Transfer Requests', page: 'inventory-transfer-requests', href: routeUrl('app.warehouse.transfer-requests', '/app/warehouse/transfer-requests'), icon: 'repeat' },
      { group: 'Warehouse', label: 'Godown Balances', page: 'inventory-godown-balance', href: routeUrl('app.warehouse.godown-balances', '/app/warehouse/godown-balances'), icon: 'scale' },
      { group: 'Warehouse', label: 'Bins / Racks', page: 'inventory-bins', href: routeUrl('app.warehouse.bins', '/app/warehouse/bins'), icon: 'layers' },
      { group: 'Advanced', label: 'Batch & Expiry', page: 'inventory-batches', href: routeUrl('app.inventory.batches', '/app/inventory/batches'), icon: 'calendar-clock' },
      { group: 'Advanced', label: 'Serial Numbers', page: 'inventory-serials', href: routeUrl('app.inventory.serials', '/app/inventory/serials'), icon: 'list-ordered' },
      { group: 'Advanced', label: 'Batch / Serial Allocation', page: 'inventory-allocation', href: routeUrl('app.warehouse.allocation', '/app/warehouse/allocation'), icon: 'git-branch' },
      { group: 'Advanced', label: 'Manufacturing / BOM', page: 'inventory-manufacturing', href: routeUrl('app.inventory.manufacturing', '/app/inventory/manufacturing'), icon: 'factory' },
    ],
  },
  {
    key: 'accounting',
    label: 'ACCOUNTING',
    icon: 'landmark',
    items: [
      { group: 'Daily', label: 'Vouchers', page: 'vouchers', href: routeUrl('app.accounting.vouchers', '/app/accounting/vouchers'), icon: 'file-plus' },
      { group: 'Daily', label: 'Expenses', page: 'expenses', href: routeUrl('app.accounting.expenses', '/app/accounting/expenses'), icon: 'wallet' },
      { group: 'Daily', label: 'Ledgers', page: 'ledgers', href: routeUrl('app.accounting.ledgers', '/app/accounting/ledgers'), icon: 'book-open' },
      { group: 'GST', label: 'GST', page: 'gst', href: routeUrl('app.accounting.gst', '/app/accounting/gst'), icon: 'percent' },
      { group: 'GST', label: 'GST Returns', page: 'inventory-gst-returns', href: routeUrl('app.accounting.gst-returns', '/app/accounting/gst-returns'), icon: 'file-check' },
      { group: 'Advanced', label: 'Chart of Accounts', page: 'accounts', href: routeUrl('app.accounting.chart-of-accounts', '/app/accounting/chart-of-accounts'), icon: 'landmark' },
      { group: 'Advanced', label: 'Fixed Assets', page: 'fixed-assets', href: routeUrl('app.fixed-assets.index', '/app/fixed-assets'), icon: 'boxes' },
      { group: 'Advanced', label: 'Tally Integration', page: 'tally-integration', href: routeUrl('app.accounting.tally.index', '/app/accounting/tally'), icon: 'rotate-cw' },
    ],
  },
  {
    key: 'reports',
    label: 'REPORTS',
    icon: 'bar-chart',
    items: [
      { label: 'Business Reports', page: 'reports', href: routeUrl('app.reports.business', '/app/reports/business'), icon: 'bar-chart' },
      { label: 'Inventory Reports', page: 'inventory-reports', href: routeUrl('app.reports.inventory', '/app/reports/inventory'), icon: 'pie-chart' },
      { label: 'Stock Ledger', page: 'stock-ledger', href: routeUrl('app.reports.stock-ledger', '/app/reports/stock-ledger'), icon: 'file-text' },
      { label: 'Stock Valuation', page: 'inventory-valuation', href: routeUrl('app.reports.stock-valuation', '/app/reports/stock-valuation'), icon: 'indian-rupee' },
      { label: 'Voucher Audit Trail', page: 'inventory-audit-trail', href: routeUrl('app.reports.audit-trail', '/app/reports/audit-trail'), icon: 'history' },
    ],
  },
  {
    key: 'crm',
    label: 'CRM',
    icon: 'users',
    items: [
      { label: 'Leads & Pipeline', page: 'crm', href: routeUrl('app.crm.index', '/app/crm'), icon: 'users' },
    ],
  },
  {
    key: 'admin',
    label: 'SETUP',
    icon: 'settings',
    items: [
      { group: 'Business', label: 'Settings', page: 'settings', href: routeUrl('app.setup.settings', '/app/setup/settings'), icon: 'settings' },
      { group: 'Business', label: 'Branches', page: 'branches', href: routeUrl('app.setup.branches', '/app/setup/branches'), icon: 'building-2' },
      { group: 'Business', label: 'Masters', page: 'masters', href: routeUrl('app.setup.masters', '/app/setup/masters'), icon: 'settings' },
      { group: 'Team', label: 'Users & Roles', page: 'users', href: routeUrl('app.setup.users', '/app/setup/users'), icon: 'user-cog' },
      { group: 'Team', label: 'Employees', page: 'employees', href: routeUrl('app.setup.employees', '/app/setup/employees'), icon: 'id-card' },
      { group: 'Team', label: 'Payroll', page: 'payroll', href: routeUrl('app.payroll.index', '/app/payroll'), icon: 'id-card' },
      { group: 'System', label: 'SaaS Admin', page: 'saas', href: routeUrl('app.setup.saas', '/app/setup/saas'), icon: 'cloud-cog', superAdminOnly: true },
      { group: 'System', label: 'Acceptance Matrix', page: 'setup-acceptance', href: routeUrl('app.setup.acceptance', '/app/setup/acceptance'), icon: 'badge-check', superAdminOnly: true },
    ],
  },
];

const iconPaths = {
    menu: '<path d="M4 6h16M4 12h16M4 18h16"/>',
  'arrow-left': '<path d="M19 12H5"/><path d="m11 18-6-6 6-6"/>',
  ellipsis: '<circle cx="5" cy="12" r="1.6"/><circle cx="12" cy="12" r="1.6"/><circle cx="19" cy="12" r="1.6"/>',
  'layout-dashboard': '<rect x="3" y="3" width="7" height="8" rx="1.5"/><rect x="14" y="3" width="7" height="5" rx="1.5"/><rect x="14" y="12" width="7" height="9" rx="1.5"/><rect x="3" y="15" width="7" height="6" rx="1.5"/>',
  'shield-check': '<path d="M12 22s8-4 8-10V5l-8-3-8 3v7c0 6 8 10 8 10Z"/><path d="m9 12 2 2 4-4"/>',
  users: '<path d="M16 21v-2a4 4 0 0 0-4-4H6a4 4 0 0 0-4 4v2"/><circle cx="9" cy="7" r="4"/><path d="M22 21v-2a4 4 0 0 0-3-3.87"/><path d="M16 3.13a4 4 0 0 1 0 7.75"/>',
  'clipboard-check': '<rect x="8" y="2" width="8" height="4" rx="1"/><path d="M16 4h2a2 2 0 0 1 2 2v14a2 2 0 0 1-2 2H6a2 2 0 0 1-2-2V6a2 2 0 0 1 2-2h2"/><path d="m9 14 2 2 4-5"/>',
  receipt: '<path d="M4 2v20l3-2 3 2 3-2 3 2 4-2V2l-3 2-3-2-3 2-3-2-3 2Z"/><path d="M8 8h8"/><path d="M8 12h8"/><path d="M8 16h5"/>',
  'scan-barcode': '<path d="M3 7V5a2 2 0 0 1 2-2h2"/><path d="M17 3h2a2 2 0 0 1 2 2v2"/><path d="M21 17v2a2 2 0 0 1-2 2h-2"/><path d="M7 21H5a2 2 0 0 1-2-2v-2"/><path d="M8 7v10"/><path d="M12 7v10"/><path d="M17 7v10"/>',
  'package-minus': '<path d="m7.5 4.27 9 5.15"/><path d="M21 8a2 2 0 0 0-1-1.73l-7-4a2 2 0 0 0-2 0l-7 4A2 2 0 0 0 3 8v8a2 2 0 0 0 1 1.73l7 4a2 2 0 0 0 2 0l7-4A2 2 0 0 0 21 16Z"/><path d="M3.3 7 12 12l8.7-5"/><path d="M12 22V12"/><path d="M9 16h6"/>',
  'bookmark-check': '<path d="m19 21-7-4-7 4V5a2 2 0 0 1 2-2h10a2 2 0 0 1 2 2Z"/><path d="m9 10 2 2 4-4"/>',
  'shopping-bag': '<path d="M6 2 3 6v14a2 2 0 0 0 2 2h14a2 2 0 0 0 2-2V6l-3-4Z"/><path d="M3 6h18"/><path d="M16 10a4 4 0 0 1-8 0"/>',
  truck: '<path d="M10 17h4V5H2v12h3"/><path d="M14 8h4l4 4v5h-3"/><circle cx="7" cy="17" r="2"/><circle cx="17" cy="17" r="2"/>',
  'package-plus': '<path d="m7.5 4.27 9 5.15"/><path d="M21 8a2 2 0 0 0-1-1.73l-7-4a2 2 0 0 0-2 0l-7 4A2 2 0 0 0 3 8v8a2 2 0 0 0 1 1.73l7 4a2 2 0 0 0 2 0l7-4A2 2 0 0 0 21 16Z"/><path d="M3.3 7 12 12l8.7-5"/><path d="M12 22V12"/><path d="M12 13v6"/><path d="M9 16h6"/>',
  'clipboard-list': '<rect x="8" y="2" width="8" height="4" rx="1"/><path d="M16 4h2a2 2 0 0 1 2 2v14a2 2 0 0 1-2 2H6a2 2 0 0 1-2-2V6a2 2 0 0 1 2-2h2"/><path d="M8 11h8"/><path d="M8 15h8"/><path d="M8 19h5"/>',
  'rotate-cw': '<path d="M21 12a9 9 0 1 1-2.64-6.36"/><path d="M21 3v6h-6"/>',
  boxes: '<path d="M2 7.5 12 2l10 5.5-10 5.5Z"/><path d="M2 12.5 12 18l10-5.5"/><path d="M2 17.5 12 23l10-5.5"/><path d="M12 13v5"/>',
  tag: '<path d="M20.6 13.4 13.4 20.6a2 2 0 0 1-2.8 0L3 13V3h10l7.6 7.6a2 2 0 0 1 0 2.8Z"/><circle cx="7.5" cy="7.5" r="1.5"/>',
  warehouse: '<path d="M3 21h18"/><path d="M5 21V8l7-5 7 5v13"/><path d="M9 21v-7h6v7"/><path d="M8 10h8"/>',
  'file-stack': '<path d="M16 2H8a2 2 0 0 0-2 2v16"/><path d="M18 6H10a2 2 0 0 0-2 2v14"/><path d="M20 10H12a2 2 0 0 0-2 2v10h10Z"/>',
  'calendar-clock': '<path d="M8 2v4"/><path d="M16 2v4"/><rect x="3" y="4" width="18" height="18" rx="2"/><path d="M3 10h18"/><path d="M12 14v3l2 1"/>',
  'list-ordered': '<path d="M10 6h10"/><path d="M10 12h10"/><path d="M10 18h10"/><path d="M4 6h1v4"/><path d="M4 10h2"/><path d="M6 18H4c0-1 2-2 2-3s-1-1-2-1"/>',
  barcode: '<path d="M4 7v10"/><path d="M8 7v10"/><path d="M12 7v10"/><path d="M16 7v10"/><path d="M20 7v10"/>',
  factory: '<path d="M2 20h20"/><path d="M4 20V10l5 3V8l5 3V6l6 4v10"/><path d="M8 17h1"/><path d="M12 17h1"/><path d="M16 17h1"/>',
  layers: '<path d="m12 2 10 6-10 6L2 8Z"/><path d="m2 13 10 6 10-6"/><path d="m2 18 10 6 10-6"/>',
  scale: '<path d="m16 16 3-8 3 8c-.87.65-1.87 1-3 1s-2.13-.35-3-1Z"/><path d="m2 16 3-8 3 8c-.87.65-1.87 1-3 1s-2.13-.35-3-1Z"/><path d="M7 21h10"/><path d="M12 3v18"/><path d="M3 8h18"/>',
  'arrow-left-right': '<path d="M8 3 4 7l4 4"/><path d="M4 7h16"/><path d="m16 21 4-4-4-4"/><path d="M20 17H4"/>',
  repeat: '<path d="m17 2 4 4-4 4"/><path d="M3 11V9a3 3 0 0 1 3-3h15"/><path d="m7 22-4-4 4-4"/><path d="M21 13v2a3 3 0 0 1-3 3H3"/>',
  sliders: '<path d="M4 21v-7"/><path d="M4 10V3"/><path d="M12 21v-9"/><path d="M12 8V3"/><path d="M20 21v-5"/><path d="M20 12V3"/><path d="M2 14h4"/><path d="M10 8h4"/><path d="M18 16h4"/>',
  'search-check': '<circle cx="11" cy="11" r="8"/><path d="m21 21-4.3-4.3"/><path d="m8 11 2 2 4-4"/>',
  'git-branch': '<line x1="6" y1="3" x2="6" y2="15"/><circle cx="18" cy="6" r="3"/><circle cx="6" cy="18" r="3"/><path d="M18 9a9 9 0 0 1-9 9"/>',
  landmark: '<path d="M3 21h18"/><path d="M5 21V10"/><path d="M19 21V10"/><path d="M9 21V10"/><path d="M15 21V10"/><path d="M2 10h20"/><path d="m12 3 9 7H3Z"/>',
  'file-plus': '<path d="M14 2H6a2 2 0 0 0-2 2v16a2 2 0 0 0 2 2h12a2 2 0 0 0 2-2V8Z"/><path d="M14 2v6h6"/><path d="M12 18v-6"/><path d="M9 15h6"/>',
  'book-open': '<path d="M2 4h7a4 4 0 0 1 4 4v12a3 3 0 0 0-3-3H2Z"/><path d="M22 4h-7a4 4 0 0 0-4 4v12a3 3 0 0 1 3-3h8Z"/>',
  wallet: '<path d="M20 12V8H5a2 2 0 0 1 0-4h13v4"/><path d="M5 8h16v12H5a3 3 0 0 1-3-3V6"/><path d="M16 14h2"/>',
  percent: '<line x1="19" y1="5" x2="5" y2="19"/><circle cx="6.5" cy="6.5" r="2.5"/><circle cx="17.5" cy="17.5" r="2.5"/>',
  'bar-chart': '<path d="M3 3v18h18"/><path d="M8 17V9"/><path d="M13 17V5"/><path d="M18 17v-3"/>',
  'pie-chart': '<path d="M21 12a9 9 0 1 1-9-9v9Z"/><path d="M12 3a9 9 0 0 1 9 9h-9Z"/>',
  'file-text': '<path d="M14 2H6a2 2 0 0 0-2 2v16a2 2 0 0 0 2 2h12a2 2 0 0 0 2-2V8Z"/><path d="M14 2v6h6"/><path d="M8 13h8"/><path d="M8 17h6"/>',
  'indian-rupee': '<path d="M6 3h12"/><path d="M6 8h12"/><path d="M6 13l8 8"/><path d="M6 13h3a4 4 0 0 0 0-8H6"/>',
  history: '<path d="M3 3v5h5"/><path d="M3.05 13A9 9 0 1 0 6 5.3L3 8"/><path d="M12 7v5l4 2"/>',
  'badge-check': '<path d="M3.85 8.62a4 4 0 0 1 4.78-4.77 4 4 0 0 1 6.74 0 4 4 0 0 1 4.78 4.78 4 4 0 0 1 0 6.74 4 4 0 0 1-4.78 4.78 4 4 0 0 1-6.74 0 4 4 0 0 1-4.78-4.78 4 4 0 0 1 0-6.75Z"/><path d="m9 12 2 2 4-4"/>',
  settings: '<path d="M12 15a3 3 0 1 0 0-6 3 3 0 0 0 0 6Z"/><path d="M19.4 15a1.7 1.7 0 0 0 .34 1.88l.06.06a2 2 0 1 1-2.83 2.83l-.06-.06a1.7 1.7 0 0 0-1.88-.34 1.7 1.7 0 0 0-1 1.55V21a2 2 0 1 1-4 0v-.09a1.7 1.7 0 0 0-1-1.55 1.7 1.7 0 0 0-1.88.34l-.06.06a2 2 0 1 1-2.83-2.83l.06-.06A1.7 1.7 0 0 0 4.6 15a1.7 1.7 0 0 0-1.55-1H3a2 2 0 1 1 0-4h.09a1.7 1.7 0 0 0 1.55-1 1.7 1.7 0 0 0-.34-1.88l-.06-.06a2 2 0 1 1 2.83-2.83l.06.06A1.7 1.7 0 0 0 9 4.6a1.7 1.7 0 0 0 1-1.55V3a2 2 0 1 1 4 0v.09a1.7 1.7 0 0 0 1 1.55 1.7 1.7 0 0 0 1.88-.34l.06-.06a2 2 0 1 1 2.83 2.83l-.06.06A1.7 1.7 0 0 0 19.4 9c.37.61 1 .97 1.68 1H21a2 2 0 1 1 0 4h-.09a1.7 1.7 0 0 0-1.51 1Z"/>',
  'building-2': '<path d="M6 22V4a2 2 0 0 1 2-2h8a2 2 0 0 1 2 2v18"/><path d="M6 12H4a2 2 0 0 0-2 2v8h20v-8a2 2 0 0 0-2-2h-2"/><path d="M10 6h4"/><path d="M10 10h4"/><path d="M10 14h4"/><path d="M10 18h4"/>',
  'user-cog': '<circle cx="9" cy="7" r="4"/><path d="M2 21v-2a4 4 0 0 1 4-4h5"/><path d="M19 15a2 2 0 1 0 0 4 2 2 0 0 0 0-4Z"/><path d="M19 13v2"/><path d="M19 19v2"/><path d="M17.3 14 16 15.3"/><path d="M22 15.3 20.7 14"/><path d="M16 18.7l1.3 1.3"/><path d="M20.7 20 22 18.7"/>',
  'id-card': '<rect x="3" y="4" width="18" height="16" rx="2"/><circle cx="9" cy="10" r="2"/><path d="M15 8h3"/><path d="M15 12h3"/><path d="M7 16h4"/>',
  'cloud-cog': '<path d="M17.5 19H9a7 7 0 1 1 6.71-9h1.79a4.5 4.5 0 1 1 0 9Z"/><circle cx="12" cy="14" r="2"/><path d="M12 10v2"/><path d="M12 16v2"/><path d="M9.5 11.5 11 13"/><path d="m13 15 1.5 1.5"/>',
  'file-check': '<path d="M14 2H6a2 2 0 0 0-2 2v16a2 2 0 0 0 2 2h12a2 2 0 0 0 2-2V8Z"/><path d="M14 2v6h6"/><path d="m9 15 2 2 4-4"/>',
  'log-out': '<path d="M9 21H5a2 2 0 0 1-2-2V5a2 2 0 0 1 2-2h4"/><path d="M16 17l5-5-5-5"/><path d="M21 12H9"/>',
  search: '<circle cx="11" cy="11" r="8"/><path d="m21 21-4.3-4.3"/>',
  bell: '<path d="M10.3 21a1.94 1.94 0 0 0 3.4 0"/><path d="M18 8a6 6 0 0 0-12 0c0 7-3 8-3 8h18s-3-1-3-8"/>',
  'circle-help': '<circle cx="12" cy="12" r="10"/><path d="M9.1 9a3 3 0 1 1 5.8 1c0 2-3 2-3 4"/><path d="M12 17h.01"/>',
};

const iconSvg = (name) => `<svg viewBox="0 0 24 24" aria-hidden="true">${iconPaths[name] || iconPaths['layout-dashboard']}</svg>`;

// The Super Admin runs the platform, not a business: only companies, CRM and plans.
const platformSections = [
  {
    key: 'platform',
    label: 'PLATFORM',
    icon: 'building-2',
    items: [
      { group: 'Platform', label: 'Companies & Users', page: 'platform', href: '/app/platform', icon: 'building-2' },
      { group: 'Platform', label: 'CRM & Follow-ups', page: 'platform-crm', href: '/app/platform?view=crm', icon: 'users' },
      { group: 'Platform', label: 'Plans & Subscriptions', page: 'platform-plans', href: '/app/platform/plans', icon: 'cloud-cog' },
      { group: 'Platform', label: 'Government Notices', page: 'platform-notices', href: '/app/platform/notices', icon: 'bell' },
    ],
  },
];
const visibleSections = computed(() => {
  if (roleId.value === 1) return platformSections;
  if (roleId.value === 2) {
    return sections.map((section) => ({
      ...section,
      items: section.items.filter((item) => !item.superAdminOnly),
    }));
  }

  const allowedPages = departmentPages.value || ['staff-workspace', 'pos', 'sales', 'customers', 'inventory-current-stock', 'inventory-reserved', 'stock-ledger'];
  return sections
    .map((section) => ({
      ...section,
      label: section.key === 'dashboard' ? 'WORKSPACE' : section.label,
      items: section.items.filter((item) => allowedPages.includes(item.access || item.page) && !(item.hideForStaff && !departmentPages.value)),
    }))
    .filter((section) => section.items.length);
});

const currentPageSection = computed(() => (
  visibleSections.value.find((section) => section.items.some((item) => item.page === navPage.value)) || visibleSections.value[0] || sections[0]
));
const activeSection = computed(() => (
  visibleSections.value.find((section) => section.key === selectedSectionKey.value) || currentPageSection.value
));
const activeNavItems = computed(() => {
  return activeSection.value.items;
});

const selectSection = (key) => {
  moduleOpen.value = false;
  const section = visibleSections.value.find((item) => item.key === key);
  if (section?.items?.[0]?.href) window.location.href = normalizeUrl(section.items[0].href);
};

const switchContext = () => {
  router.post(routeUrl('app.context.switch', '/app/context'), {
    business_id: selectedBusinessId.value || null,
    branch_id: selectedBranchId.value || null,
    financial_year_id: financialYears.value.find((year) => String(year.id) === String(selectedFinancialYearValue.value))?.id || null,
    financial_year: financialYears.value.find((year) => String(year.id || year.name) === String(selectedFinancialYearValue.value))?.name || currentFinancialYear.value.name || null,
  }, { preserveScroll: false });
};

const searchGroups = ref([]);
const searchOpen = ref(false);
let searchTimer = null;
const onSearchInput = () => {
  clearTimeout(searchTimer);
  const q = globalSearch.value.trim();
  if (q.length < 2) { searchGroups.value = []; searchOpen.value = false; return; }
  searchTimer = setTimeout(async () => {
    try {
      const res = await fetch(`${appUrl('/app/search')}?q=${encodeURIComponent(q)}`, { headers: { Accept: 'application/json', 'X-Requested-With': 'XMLHttpRequest' }, credentials: 'same-origin' });
      if (!res.ok) return;
      searchGroups.value = (await res.json()).groups || [];
      searchOpen.value = searchGroups.value.length > 0;
    } catch (e) { /* ignore */ }
  }, 250);
};
const closeSearchSoon = () => setTimeout(() => { searchOpen.value = false; }, 150);

const runGlobalSearch = () => {
  const q = globalSearch.value.trim();
  if (!q) return;
  window.location.href = normalizeUrl(`/app/sales/invoices?search=${encodeURIComponent(q)}`);
};

const showNotice = (text) => window.alert(text);
const logout = () => {
  const url = routeUrl('logout', '/logout');
  const base = new URL(url, window.location.origin).pathname.replace(/\/logout$/, '') || '/';
  revokeOfflineAccess(base, inertiaPage.props.auth?.user?.id);
  if ('BroadcastChannel' in window && inertiaPage.props.auth?.user?.id) {
    const channel = new BroadcastChannel(`billiq-pos-session:${base}`);
    channel.postMessage(Number(inertiaPage.props.auth.user.id));
    channel.close();
  }
  // The session may already be gone (or this tab's token is old): the server answers "Page Expired".
  // The person wanted to leave anyway, so go to the login page instead of showing an error.
  const leave = router.on('invalid', (event) => {
    if ([401, 419].includes(event.detail.response?.status)) {
      event.preventDefault();
      window.location.href = new URL(base === '/' ? '/' : `${base}/`, window.location.origin).href;
    }
  });
  return router.post(url, {}, { onFinish: () => leave() });
};

watchEffect(() => {
  selectedSectionKey.value = currentPageSection.value.key;
  selectedBusinessId.value = currentBusiness.value.id || '';
  selectedBranchId.value = currentBranch.value.id || '';
  selectedFinancialYearValue.value = currentFinancialYear.value.id || currentFinancialYear.value.name || '';
});
</script>
