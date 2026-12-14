import { createApp, h } from 'vue';
import { createInertiaApp, router } from '@inertiajs/vue3';
import { resolvePageComponent } from 'laravel-vite-plugin/inertia-helpers';
import axios from 'axios';
import { normalizeAxiosError } from './Support/errorMessages';
import { installAlertToast } from './Support/toast';
import { installGoodsConfirm } from './Support/confirmGoods';
import { installStockHelp } from './Support/stockHelp';
import watchTables from './Support/mobileTables';
import { revokeOfflineAccess } from './Support/offlineAccess';

import Header from '@/Components/Common/Header.vue';
import Portlet from '@/Components/Common/Portlet.vue';
import Content from '@/Components/Common/Content.vue';
import SubHeader from '@/Components/Common/SubHeader.vue';
import Modal from '@/Components/Common/Modal.vue';
import Loading from '@/Components/Common/Loading.vue';
import DateShow from '@/Components/Common/DateShow.vue';
import TimeShow from '@/Components/Common/TimeShow.vue';
import TableCont  from '@/Components/Common/TableCont.vue';
import Pagination from '@/Components/Common/Pagination.vue';
import InputField from '@/Components/Common/InputField.vue';
import InputText from '@/Components/Common/InputText.vue';
import Button2 from '@/Components/Common/Button2.vue';
import SelectField from '@/Components/Common/SelectField.vue';
import Editor from '@/Components/Common/Editor.vue';
import FileUpload from '@/Components/Common/FileUpload.vue';
import Link from '@/Components/Common/Link.vue';
import FileLink from '@/Components/Common/FileLink.vue';
import CheckBox from '@/Components/Common/CheckBox.vue';
import CheckBoxes from '@/Components/Common/CheckBoxes.vue';
import ViewHtml from '@/Components/Common/ViewHtml.vue';
import FormInput from '@/Components/Form/FormInput.vue';
import FormSelect from '@/Components/Form/FormSelect.vue';
import FormText from '@/Components/Form/FormText.vue';
import FormButton from '@/Components/Form/FormButton.vue';
import Money from '@/Components/Common/Money.vue';
import RadioButtons from '@/Components/Common/RadioButtons.vue';
import SectionToggle from '@/Components/NewComponents/SectionToggle.vue';
import LengthZero from '@/Components/NewComponents/LengthZero.vue';
import PhotoUpload from '@/Components/Common/PhotoUpload.vue';
import VideoUpload from '@/Components/Common/VideoUpload.vue';
import MediaDisplay from '@/Components/Common/MediaDisplay.vue';

installAlertToast();
watchTables();

const posWorker = document.querySelector('meta[name="pos-service-worker"]')?.content;
const disabledPosWorker = document.querySelector('meta[name="pos-service-worker-disabled"]')?.content;
if (window.isSecureContext && 'serviceWorker' in navigator) {
  if (posWorker) {
    navigator.serviceWorker.register(posWorker).catch((error) => {
      console.warn('Bill IQ offline shell could not be installed.', error);
    });
  } else if (disabledPosWorker) {
    revokeOfflineAccess(new URL(disabledPosWorker).pathname.replace(/\/pos-service-worker\.js$/, '') || '/', null, false);
    navigator.serviceWorker.getRegistration(disabledPosWorker).then((registration) => {
      const script = (registration?.active || registration?.waiting || registration?.installing)?.scriptURL;
      if (script && new URL(script).pathname === new URL(disabledPosWorker).pathname) return registration.unregister();
    }).catch(() => {});
  }
}

const appBasePath = window.location.pathname.split('/app')[0] || '';
axios.defaults.baseURL = `${window.location.origin}${appBasePath}`;

// Send this app's own session token instead of relying only on the XSRF-TOKEN cookie:
// other Laravel apps on the same host (e.g. MAMP localhost:8888) overwrite that shared
// cookie at path "/", which made requests fail with "CSRF token mismatch."
let csrfToken = document.querySelector('meta[name="csrf-token"]')?.getAttribute('content') || '';
router.on('navigate', (event) => {
  csrfToken = event.detail.page.props?.csrf_token || csrfToken;
  revokeOfflineAccess(event.detail.page.props?.app?.base_url || '/', event.detail.page.props?.auth?.user?.id, false);
});
axios.interceptors.request.use((config) => {
  // Addresses made by the server already contain the app's folder, which baseURL adds again.
  if (appBasePath && config.url?.startsWith(`${appBasePath}/`)) config.url = config.url.slice(appBasePath.length);
  if (csrfToken) config.headers['X-CSRF-TOKEN'] = csrfToken;
  return config;
});
// "CSRF token mismatch" (419): the page was opened before the session changed (another tab logged in,
// or the tab sat open for hours). Fetch the current token once and repeat the request, so the person
// does not lose what they typed. If the session is really gone, the original error is shown as before.
axios.interceptors.response.use(
  (response) => response,
  async (error) => {
    const config = error?.config;
    if (error?.response?.status !== 419 || !config || config.__csrfRetried) return Promise.reject(error);
    try {
      const fresh = await axios.get('/app/csrf-token', {
        headers: { Accept: 'application/json', 'Cache-Control': 'no-cache' },
        __csrfRetried: true,
      });
      if (!fresh?.data?.token) return Promise.reject(error);
      const owner = config.productOwner;
      if (owner && (Number(owner.user) !== Number(fresh.data.user_id)
        || Number(owner.business) !== Number(fresh.data.business_id))) {
        return Promise.reject(error);
      }
      csrfToken = fresh.data.token;
      config.__csrfRetried = true;
      config.headers = { ...(config.headers || {}), 'X-CSRF-TOKEN': csrfToken };
      return axios.request(config);
    } catch {
      return Promise.reject(error);
    }
  }
);
installGoodsConfirm(axios);
// Before the message is rewritten below.
installStockHelp(axios);
axios.interceptors.response.use(
  (response) => response,
  normalizeAxiosError
);

createInertiaApp({
  title: (title) => (title ? `${title} - Bill IQ` : 'Bill IQ'),
  progress: {
    color: '#2457d6',
    showSpinner: false,
  },
resolve: (name) => resolvePageComponent(`./Pages/${name}.vue`,import.meta.glob('./Pages/**/*.vue')),
  setup({ el, App, props, plugin }) {
    revokeOfflineAccess(props.initialPage.props?.app?.base_url || '/', props.initialPage.props?.auth?.user?.id, false);
    const app = createApp({ render: () => h(App, props) });

    app
      .use(plugin)
      .component('Header', Header)
      .component('Portlet', Portlet)
      .component('Content', Content)
      .component('SubHeader', SubHeader)
      .component('Modal', Modal)
      .component('Loading', Loading)
      .component('TableCont', TableCont)
      .component('Pagination', Pagination)
      .component('InputField', InputField)
      .component('InputText', InputText)
      .component('FormButton', FormButton)
      .component('Button2', Button2)
      .component('SelectField', SelectField)
      .component('Editor', Editor)
      .component('DateShow', DateShow)
      .component('TimeShow', TimeShow)
      .component('FileUpload', FileUpload)
      .component('Link', Link)
      .component('FileLink', FileLink)
      .component('CheckBox', CheckBox)
      .component('CheckBoxes', CheckBoxes)
      .component('ViewHtml', ViewHtml)
      .component('FormInput', FormInput)
      .component('FormSelect', FormSelect)
      .component('FormText', FormText)
      .component('Money', Money)
      .component('RadioButtons', RadioButtons)
      .component('SectionToggle', SectionToggle)
      .component('LengthZero', LengthZero)
      .component('PhotoUpload', PhotoUpload)
      .component('VideoUpload', VideoUpload)
      .component('MediaDisplay', MediaDisplay);

    app.mount(el);
  },
});
