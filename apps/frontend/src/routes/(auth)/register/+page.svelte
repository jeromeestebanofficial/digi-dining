<script lang="ts">
  import { Spinner, Checkbox } from 'flowbite-svelte';
  import { fly, fade, scale } from 'svelte/transition';
  import { cubicOut, backOut } from 'svelte/easing';
  import { ChevronLeftOutline, CloseOutline, CheckOutline } from 'flowbite-svelte-icons';
  import { goto } from '$app/navigation';
  import { onMount, tick } from 'svelte';
  import { loadStripe, type Stripe, type StripeElements, type StripePaymentElement } from '@stripe/stripe-js';
  import { APP_CONFIG } from '$lib/config/app.config';
  import AppBrandLogo from '$lib/components/brand/AppBrandLogo.svelte';
  import CurrencySelect from '$lib/components/ui/CurrencySelect.svelte';
  import CountrySelect from '$lib/components/ui/CountrySelect.svelte';
  import TimezoneSelect from '$lib/components/ui/TimezoneSelect.svelte';
  import BranchLocationPicker from '$lib/components/features/branch/BranchLocationPicker.svelte';
  import { getCountryLocaleDefaults } from '$lib/services/locale-defaults.service';
  import { getCityOptions, getStateOptions, type GeodataOption } from '$lib/services/geodata-list.service';
  import { getCountryOptionsCached } from '$lib/services/country-list.service';

  const API = APP_CONFIG.apiBaseUrl.replace(/\/$/, '');

  /** Shown under the email field when the server reports this address is already registered. */
  const MSG_EMAIL_EXISTS = 'An account with this email already exists.';

  function isEmailExistsApiMessage(msg: unknown): boolean {
    const s = String(msg ?? '').toLowerCase();
    return s === MSG_EMAIL_EXISTS.toLowerCase()
      || (s.includes('already') && s.includes('email') && s.includes('account'));
  }

  function clearEmailFieldError() {
    if (!errors.email) return;
    const { email: _drop, ...rest } = errors;
    errors = rest;
  }

  function applyCountryDefaults(code: string) {
    const d = getCountryLocaleDefaults(code);
    if (d) {
      formData.hq_timezone = d.timezone;
      formData.base_currency = d.currency;
    }
  }

  // ── Step state ───────────────────────────────────────────────
  let currentStep = 1;
  let isSubmitting = false;
  let submitError = '';
  let errors: Record<string, string> = {};

  // ── Email OTP state ──────────────────────────────────────────
  let isEmailVerified      = false;
  let showCodeInput        = false;
  let otpDigits: string[]  = ['', '', '', '', '', ''];
  let isSendingCode        = false;
  let isVerifyingCode      = false;
  let otpError             = '';
  let otpSuccess           = '';
  let verifiedToken        = '';
  let otpCountdown         = 0;
  let otpTimer: ReturnType<typeof setInterval>;
  let otpAttemptsRemaining = 5;
  let otpLocked            = false;
  let otpShake             = false;

  // ── Subdomain state ──────────────────────────────────────────
  let subdomainStatus: 'idle' | 'checking' | 'available' | 'taken' | 'invalid' | 'error' = 'idle';
  let subdomainTimer: ReturnType<typeof setTimeout>;

  // ── Registration config (billing flag) ───────────────────────
  // Frontend env flag acts as a hard override for registration billing UX.
  let billingEnabled = APP_CONFIG.features.subscriptionBilling;
  let defaultPlanId = 0;
  let registrationWhitelistEnabled = false;
  let whitelistGatePhase: 'loading' | 'request' | 'confirmation' | 'invite_invalid' | 'wizard' = 'loading';
  let whitelistInviteToken = '';
  let inviteValidationError = '';
  let emailLockedByInvite = false;
  /** Canonical invited email from the server (must match registration email when whitelist invite is used). */
  let inviteCanonicalEmail = '';

  type WlPain =
    | 'manual_inventory'
    | 'slow_pos'
    | 'high_waste'
    | 'staffing'
    | 'reporting'
    | 'other';

  let wlEmail = '';
  let wlJobTitle = '';
  let wlBranchBand: '1' | '2_5' | '5_plus' = '1';
  let wlPainPoint: WlPain = 'manual_inventory';
  let wlSubmitting = false;
  let wlFormError = '';

  const WL_BRANCH_OPTIONS: { value: '1' | '2_5' | '5_plus'; label: string }[] = [
    { value: '1', label: '1 branch' },
    { value: '2_5', label: '2–5 branches' },
    { value: '5_plus', label: '5+ branches' },
  ];
  const WL_PAIN_OPTIONS: { value: WlPain; label: string }[] = [
    { value: 'manual_inventory', label: 'Manual inventory tracking' },
    { value: 'slow_pos', label: 'Slow or clunky POS' },
    { value: 'high_waste', label: 'High food waste / cost control' },
    { value: 'staffing', label: 'Staff scheduling / labour' },
    { value: 'reporting', label: 'Lack of reporting visibility' },
    { value: 'other', label: 'Other' },
  ];

  // ── Plans & Payment ──────────────────────────────────────────
  let agreeToTerms = false;
  type BillingCycle = 'monthly' | 'yearly';
  type PlanView = {
    id: number;
    name: string;
    slug: string;
    price_monthly: string;
    price_yearly: string;
    currency: string;
    trial_days: number;
    features: string[];
    max_branches: number;
    max_users: number;
  };
  let billingCycle: BillingCycle = 'monthly';
  let plans: PlanView[] = [];
  let plansLoading = false;
  let plansError = '';
  let isCreatingCheckout = false;
  let isVerifyingPayment = false;
  let paymentError = '';
  let paymentSuccess = '';
  let isPaymentVerified = false;
  let paymentToken = '';
  let stripe: Stripe | null = null;
  let stripeElements: StripeElements | null = null;
  let stripePaymentElement: StripePaymentElement | null = null;
  let stripeMounted = false;
  let paymentIntentId = '';
  let paymentClientSecret = '';
  let isPreparingPayment = false;
  let selectedPlan: PlanView | undefined;

  // ── Form data ─────────────────────────────────────────────────
  let formData = {
    full_name:             '',
    email:                 '',
    password:              '',
    password_confirmation: '',
    business_name:         '',
    branch_name:           '',
    hq_address:            '',
    hq_city:               '',
    hq_state:              '',
    hq_country:            '',
    hq_latitude:           null as number | null,
    hq_longitude:          null as number | null,
    hq_location_notes:     '',
    hq_timezone:           getCountryLocaleDefaults('SG')?.timezone ?? 'Asia/Singapore',
    base_currency:         getCountryLocaleDefaults('SG')?.currency ?? 'SGD',
    branch_same_as_business: true,
    branch_address:        '',
    branch_city:           '',
    branch_state:          '',
    branch_country:        '',
    branch_latitude:       null as number | null,
    branch_longitude:      null as number | null,
    branch_location_notes: '',
    branch_timezone:       getCountryLocaleDefaults('SG')?.timezone ?? 'Asia/Singapore',
    subdomain:             '',
    plan_id:               0,
    billing_cycle:         'monthly' as BillingCycle,
    phone:                 '',
    branch_phone:          '',
    branch_email:          '',
  };

  let hqStateOptions: GeodataOption[] = [];
  let hqCityOptions: GeodataOption[] = [];
  let branchStateOptions: GeodataOption[] = [];
  let branchCityOptions: GeodataOption[] = [];
  let isLoadingHqStates = false;
  let isLoadingHqCities = false;
  let isLoadingBranchStates = false;
  let isLoadingBranchCities = false;
  let hqGeodataError = '';
  let branchGeodataError = '';
  let isGeocodingHq = false;
  let isGeocodingBranch = false;
  let hqGeoTimer: ReturnType<typeof setTimeout> | null = null;
  let branchGeoTimer: ReturnType<typeof setTimeout> | null = null;
  let lastHqGeoKey = '';
  let lastBranchGeoKey = '';
  $: hasHqCountry = formData.hq_country.trim().length === 2;
  $: hasHqState = formData.hq_state.trim().length > 0;
  $: hasBranchCountry = formData.branch_country.trim().length === 2;
  $: hasBranchState = formData.branch_state.trim().length > 0;

  // ── Reactive guards ───────────────────────────────────────────
  $: canStep2 = formData.full_name.trim().split(' ').filter(Boolean).length >= 2;
  $: isValidEmailFormat = /^\S+@\S+\.\S+$/.test(formData.email);
  $: isStrongPassword = formData.password.length >= 8
    && /[A-Z]/.test(formData.password)
    && /[0-9]/.test(formData.password);
  $: passwordsMatch = formData.password === formData.password_confirmation;
  $: canStep3 = isEmailVerified && isStrongPassword && passwordsMatch;
  $: canStep4 = formData.business_name.trim().length >= 2
    && formData.hq_address.trim().length >= 3
    && formData.hq_city.trim().length >= 2
    && formData.hq_country.length === 2
    && formData.hq_latitude != null
    && formData.hq_longitude != null
    && formData.hq_timezone.trim().length > 0
    && formData.base_currency.trim().length === 3;
  $: canStep5 = formData.branch_name.trim().length >= 2
    && subdomainStatus === 'available'
    && (
      formData.branch_same_as_business
      || (
        formData.branch_address.trim().length >= 3
        && formData.branch_city.trim().length >= 2
        && formData.branch_country.length === 2
        && formData.branch_latitude != null
        && formData.branch_longitude != null
        && formData.branch_timezone.trim().length > 0
      )
    );
  $: canStep6 = formData.plan_id !== 0;
  $: canStep7 = canStep6 && (isPaymentVerified || !billingEnabled);
  $: canSubmit = canStep7 && agreeToTerms && !isSubmitting;
  $: if (formData.branch_same_as_business) {
    formData.branch_country = formData.hq_country;
    formData.branch_state = formData.hq_state;
    formData.branch_city = formData.hq_city;
    formData.branch_address = formData.hq_address;
    formData.branch_latitude = formData.hq_latitude;
    formData.branch_longitude = formData.hq_longitude;
    formData.branch_location_notes = formData.hq_location_notes;
    formData.branch_timezone = formData.hq_timezone;
  }
  $: if (!formData.branch_same_as_business && !formData.branch_timezone.trim()) {
    formData.branch_timezone = formData.hq_timezone;
  }
  $: if (!formData.branch_same_as_business && formData.branch_country === formData.hq_country && !formData.branch_state.trim() && !formData.branch_city.trim()) {
    formData.branch_state = formData.hq_state;
    formData.branch_city = formData.hq_city;
  }
  $: selectedPlan = (Array.isArray(plans) ? plans : []).find((p) => p.id === formData.plan_id);
  $: formData.billing_cycle = billingCycle;
  $: verificationCode = otpDigits.join('');
  /** Step 2 (Secure access): main CTA verifies 6-digit code against the server, then password step unlocks. */
  $: step2PrimaryDisabled = isEmailVerified
    ? !canStep3
    : !showCodeInput || otpLocked || verificationCode.length !== 6 || isVerifyingCode;
  $: step2PrimaryLabel = isEmailVerified
    ? 'Continue'
    : !showCodeInput
      ? 'Verify email first'
      : otpLocked
        ? 'Request a new code above'
        : verificationCode.length < 6
          ? 'Enter the 6-digit code'
          : isVerifyingCode
            ? 'Verifying…'
            : 'Verify code';
  $: selectedPlanPrice = selectedPlan
    ? billingCycle === 'yearly'
      ? Number(selectedPlan.price_yearly)
      : Number(selectedPlan.price_monthly)
    : 0;
  $: selectedPlanMonthlyEquivalent = selectedPlan && billingCycle === 'yearly'
    ? Number(selectedPlan.price_yearly) / 12
    : selectedPlanPrice;

  async function submitWhitelistRequest() {
    wlFormError = '';
    wlSubmitting = true;
    try {
      const res = await fetch(`${API}/v1/auth/whitelist-request`, {
        method: 'POST',
        headers: { 'Content-Type': 'application/json', Accept: 'application/json' },
        body: JSON.stringify({
          email: wlEmail.trim(),
          job_title: wlJobTitle.trim(),
          branch_band: wlBranchBand,
          pain_point: wlPainPoint,
        }),
      });
      const json = await res.json().catch(() => ({}));
      if (!res.ok) {
        if (res.status === 422 && json.errors) {
          const first = Object.values(json.errors as Record<string, string[]>).flat()[0];
          wlFormError = first ?? json.message ?? 'Please check your inputs.';
        } else {
          wlFormError = json.message ?? 'Something went wrong. Please try again.';
        }
        return;
      }
      whitelistGatePhase = 'confirmation';
    } catch {
      wlFormError = 'Network error. Please try again.';
    } finally {
      wlSubmitting = false;
    }
  }

  onMount(async () => {
    await loadRegistrationConfig();

    if (!registrationWhitelistEnabled) {
      whitelistGatePhase = 'wizard';
    } else {
      const params = typeof window !== 'undefined' ? new URLSearchParams(window.location.search) : null;
      const invite = params?.get('invite')?.trim() ?? '';
      if (invite) {
        whitelistInviteToken = invite;
        try {
          const res = await fetch(
            `${API}/v1/auth/whitelist-invite?token=${encodeURIComponent(invite)}`,
            { headers: { Accept: 'application/json' } },
          );
          const json = await res.json().catch(() => ({}));
          if (!res.ok) {
            inviteValidationError = (json as { message?: string }).message ?? 'This invitation is invalid or has expired.';
            whitelistGatePhase = 'invite_invalid';
          } else {
            const em = (json as { data?: { email?: string } }).data?.email;
            if (em) {
              inviteCanonicalEmail = em.trim().toLowerCase();
              formData.email = em;
              emailLockedByInvite = true;
              whitelistGatePhase = 'wizard';
            } else {
              inviteValidationError = 'Invalid invitation response.';
              whitelistGatePhase = 'invite_invalid';
            }
          }
        } catch {
          inviteValidationError = 'Could not validate your invitation. Check your connection and try again.';
          whitelistGatePhase = 'invite_invalid';
        }
      } else {
        whitelistGatePhase = 'request';
      }
    }

    if (whitelistGatePhase === 'wizard' && billingEnabled) {
      await loadPlans();
      await loadStripeClient();
    }
  });

  $: if (emailLockedByInvite && inviteCanonicalEmail && formData.email.trim().toLowerCase() !== inviteCanonicalEmail) {
    formData.email = inviteCanonicalEmail;
  }

  async function loadHqStates() {
    if (!formData.hq_country) {
      hqStateOptions = [];
      hqCityOptions = [];
      formData.hq_state = '';
      formData.hq_city = '';
      return;
    }
    isLoadingHqStates = true;
    hqGeodataError = '';
    try {
      hqStateOptions = await getStateOptions(formData.hq_country, fetch);
      if (formData.hq_state && !hqStateOptions.some((opt) => opt.value === formData.hq_state)) {
        formData.hq_state = '';
      }
      await loadHqCities();
    } catch {
      hqStateOptions = [];
      hqCityOptions = [];
      hqGeodataError = 'Unable to load states or cities right now. You can retry.';
    } finally {
      isLoadingHqStates = false;
    }
  }

  async function loadHqCities() {
    if (!formData.hq_country || !formData.hq_state) {
      hqCityOptions = [];
      return;
    }
    isLoadingHqCities = true;
    hqGeodataError = '';
    try {
      hqCityOptions = await getCityOptions(formData.hq_country, formData.hq_state, fetch);
      if (formData.hq_city && !hqCityOptions.some((opt) => opt.value === formData.hq_city)) {
        formData.hq_city = '';
      }
    } catch {
      hqCityOptions = [];
      hqGeodataError = 'Unable to load city options right now. You can retry.';
    } finally {
      isLoadingHqCities = false;
    }
  }

  async function geocodeLocationSelection(kind: 'hq' | 'branch') {
    const countryCode = kind === 'hq' ? formData.hq_country : formData.branch_country;
    const state = kind === 'hq' ? formData.hq_state : formData.branch_state;
    const city = kind === 'hq' ? formData.hq_city : formData.branch_city;
    if (!countryCode) return;

    const countries = await getCountryOptionsCached(fetch);
    const countryName = countries.find((c) => c.code === countryCode)?.name ?? countryCode;
    const query = [city, state, countryName].filter((v) => v && v.trim()).join(', ');
    const key = `${countryCode}|${state}|${city}`.toLowerCase();
    if (kind === 'hq' && key === lastHqGeoKey) return;
    if (kind === 'branch' && key === lastBranchGeoKey) return;

    if (kind === 'hq') isGeocodingHq = true;
    if (kind === 'branch') isGeocodingBranch = true;
    try {
      const res = await fetch(
        `https://nominatim.openstreetmap.org/search?format=jsonv2&limit=1&q=${encodeURIComponent(query)}`,
        { headers: { Accept: 'application/json' } },
      );
      if (!res.ok) return;
      const rows = (await res.json()) as Array<{ lat?: string; lon?: string; display_name?: string }>;
      const hit = rows[0];
      if (!hit?.lat || !hit?.lon) return;
      const latitude = Number.parseFloat(hit.lat);
      const longitude = Number.parseFloat(hit.lon);
      if (!Number.isFinite(latitude) || !Number.isFinite(longitude)) return;

      if (kind === 'hq') {
        lastHqGeoKey = key;
        formData.hq_latitude = Number(latitude.toFixed(7));
        formData.hq_longitude = Number(longitude.toFixed(7));
        if (!formData.hq_address.trim() && hit.display_name) formData.hq_address = hit.display_name;
      } else {
        lastBranchGeoKey = key;
        formData.branch_latitude = Number(latitude.toFixed(7));
        formData.branch_longitude = Number(longitude.toFixed(7));
        if (!formData.branch_address.trim() && hit.display_name) formData.branch_address = hit.display_name;
      }
    } finally {
      if (kind === 'hq') isGeocodingHq = false;
      if (kind === 'branch') isGeocodingBranch = false;
    }
  }

  function queueAutoGeocode(kind: 'hq' | 'branch') {
    if (kind === 'hq') {
      if (hqGeoTimer) clearTimeout(hqGeoTimer);
      hqGeoTimer = setTimeout(() => {
        void geocodeLocationSelection('hq');
      }, 350);
      return;
    }
    if (branchGeoTimer) clearTimeout(branchGeoTimer);
    branchGeoTimer = setTimeout(() => {
      void geocodeLocationSelection('branch');
    }, 350);
  }

  $: if (formData.hq_country) {
    queueAutoGeocode('hq');
  }
  $: if (!formData.branch_same_as_business && formData.branch_country) {
    queueAutoGeocode('branch');
  }

  async function loadBranchStates() {
    if (!formData.branch_country) {
      branchStateOptions = [];
      branchCityOptions = [];
      formData.branch_state = '';
      formData.branch_city = '';
      return;
    }
    isLoadingBranchStates = true;
    branchGeodataError = '';
    try {
      branchStateOptions = await getStateOptions(formData.branch_country, fetch);
      if (formData.branch_state && !branchStateOptions.some((opt) => opt.value === formData.branch_state)) {
        formData.branch_state = '';
      }
      await loadBranchCities();
    } catch {
      branchStateOptions = [];
      branchCityOptions = [];
      branchGeodataError = 'Unable to load states or cities right now. You can retry.';
    } finally {
      isLoadingBranchStates = false;
    }
  }

  async function loadBranchCities() {
    if (!formData.branch_country || !formData.branch_state) {
      branchCityOptions = [];
      return;
    }
    isLoadingBranchCities = true;
    branchGeodataError = '';
    try {
      branchCityOptions = await getCityOptions(formData.branch_country, formData.branch_state, fetch);
      if (formData.branch_city && !branchCityOptions.some((opt) => opt.value === formData.branch_city)) {
        formData.branch_city = '';
      }
    } catch {
      branchCityOptions = [];
      branchGeodataError = 'Unable to load city options right now. You can retry.';
    } finally {
      isLoadingBranchCities = false;
    }
  }

  async function loadRegistrationConfig() {
    try {
      const res = await fetch(`${API}/v1/auth/registration-config`, { headers: { Accept: 'application/json' } });
      const json = await res.json().catch(() => ({}));
      const serverBillingEnabled = json.subscription_billing_enabled ?? true;
      // Respect local env override: if VITE_SUBSCRIPTION_BILLING_ENABLED=false,
      // never show plan/payment steps even when backend config is enabled.
      billingEnabled = APP_CONFIG.features.subscriptionBilling && serverBillingEnabled;
      defaultPlanId = json.default_plan_id ?? 0;
      registrationWhitelistEnabled = !!json.registration_whitelist_enabled;
      if (!billingEnabled && defaultPlanId) {
        formData.plan_id = defaultPlanId;
      }
    } catch {
      // Keep env-derived default when config endpoint is unavailable.
    }
  }

  async function loadStripeClient() {
    try {
      const res = await fetch(`${API}/v1/auth/stripe-config`, { headers: { Accept: 'application/json' } });
      const json = await res.json().catch(() => ({}));
      const key = json.publishable_key;
      if (!key) return;
      stripe = await loadStripe(key);
    } catch {
      // no-op
    }
  }

  async function loadPlans() {
    plansLoading = true;
    plansError = '';
    try {
      const res = await fetch(`${API}/v1/auth/plans`, { headers: { Accept: 'application/json' } });
      const json = await res.json().catch(() => ({}));
      if (!res.ok) throw new Error(json.message ?? 'Failed to load plans.');
      plans = json.plans ?? [];
    } catch (e: any) {
      plansError = e?.message ?? 'Failed to load plans.';
    } finally {
      plansLoading = false;
    }
  }

  async function initializePaymentElement() {
    if (!stripe) throw new Error('Stripe is not ready. Please refresh the page.');
    if (!formData.plan_id || !isValidEmailFormat || !formData.full_name) {
      throw new Error('Please complete required details before payment.');
    }
    if (stripeMounted && stripeElements && paymentIntentId) return;

    isPreparingPayment = true;
    try {
      const intentRes = await fetch(`${API}/v1/auth/create-payment-intent`, {
        method: 'POST',
        headers: { 'Content-Type': 'application/json', Accept: 'application/json' },
        body: JSON.stringify({ plan_id: formData.plan_id, billing_cycle: billingCycle, email: formData.email, full_name: formData.full_name })
      });
      const intentJson = await intentRes.json().catch(() => ({}));
      if (!intentRes.ok || !intentJson.client_secret || !intentJson.payment_intent_id) {
        throw new Error(intentJson.message ?? 'Unable to initialize payment.');
      }

      paymentClientSecret = intentJson.client_secret;
      paymentIntentId = intentJson.payment_intent_id;

      const mountEl = document.getElementById('stripe-payment-element');
      if (!mountEl) throw new Error('Payment component mount point not found.');

      stripeElements = stripe.elements({ clientSecret: paymentClientSecret, appearance: { theme: 'stripe' } });
      stripePaymentElement = stripeElements.create('payment', {
        layout: 'tabs',
        defaultValues: { billingDetails: { name: formData.full_name, email: formData.email } }
      });
      stripePaymentElement.mount(mountEl);
      stripeMounted = true;
    } finally {
      isPreparingPayment = false;
    }
  }

  function resetPaymentPreparationState() {
    if (stripePaymentElement) stripePaymentElement.unmount();
    stripeElements = null;
    stripePaymentElement = null;
    stripeMounted = false;
    paymentIntentId = '';
    paymentClientSecret = '';
    paymentError = '';
    paymentSuccess = '';
    isPaymentVerified = false;
    paymentToken = '';
  }

  async function processPayment() {
    if (!formData.plan_id || !isValidEmailFormat || !formData.full_name || isCreatingCheckout) return;
    isCreatingCheckout = true;
    paymentError = '';
    paymentSuccess = '';
    try {
      if (!stripe || !stripeElements || !paymentIntentId) await initializePaymentElement();
      if (!stripe || !stripeElements || !paymentIntentId) throw new Error('Payment form is not ready.');

      const confirm = await stripe.confirmPayment({ elements: stripeElements, redirect: 'if_required' });
      if (confirm.error) throw new Error(confirm.error.message ?? 'Payment failed.');
      if (confirm.paymentIntent?.status !== 'succeeded' && confirm.paymentIntent?.status !== 'processing') {
        throw new Error('Payment was not completed.');
      }
      await verifyPaymentIntent(confirm.paymentIntent?.id ?? paymentIntentId);
    } catch (e: any) {
      paymentError = e?.message ?? 'Unable to start payment.';
    } finally {
      isCreatingCheckout = false;
    }
  }

  async function verifyPaymentIntent(paymentIntentId: string) {
    if (!formData.plan_id || isVerifyingPayment) return;
    isVerifyingPayment = true;
    paymentError = '';
    try {
      const res = await fetch(`${API}/v1/auth/verify-payment-intent`, {
        method: 'POST',
        headers: { 'Content-Type': 'application/json', Accept: 'application/json' },
        body: JSON.stringify({ payment_intent_id: paymentIntentId, plan_id: formData.plan_id, billing_cycle: billingCycle })
      });
      const json = await res.json().catch(() => ({}));
      if (!res.ok) throw new Error(json.message ?? 'Payment verification failed.');
      isPaymentVerified = true;
      paymentToken = json.payment_token;
      paymentSuccess = 'Payment verified successfully.';
      currentStep = Math.max(currentStep, 7);
    } catch (e: any) {
      paymentError = e?.message ?? 'Payment verification failed.';
    } finally {
      isVerifyingPayment = false;
    }
  }

  // ── OTP ──────────────────────────────────────────────────────
  async function handleSendCode() {
    if (!isValidEmailFormat || isSendingCode) return;
    isSendingCode = true;
    otpError = '';
    otpSuccess = '';
    clearEmailFieldError();
    const ctrl = new AbortController();
    const timeout = setTimeout(() => ctrl.abort(), 15000);
    try {
      const otpBody: Record<string, string> = { email: formData.email };
      if (registrationWhitelistEnabled && whitelistInviteToken) {
        otpBody.invite_token = whitelistInviteToken;
      }
      const res = await fetch(`${API}/v1/auth/send-otp`, {
        method: 'POST',
        headers: { 'Content-Type': 'application/json', Accept: 'application/json' },
        body: JSON.stringify(otpBody),
        signal: ctrl.signal,
      });
      const json = await res.json().catch(() => ({}));
      if (res.status === 429) {
        otpError = json.message;
        if (typeof json.retry_after === 'number' && json.retry_after > 0) startCountdown(json.retry_after);
      } else if (!res.ok) {
        const msg = json.message ?? 'Failed to send code. Try again.';
        if (isEmailExistsApiMessage(msg)) {
          errors = { ...errors, email: MSG_EMAIL_EXISTS };
        } else {
          otpError = msg;
        }
      } else {
        otpError = '';
        showCodeInput = true;
        otpSuccess = 'Code sent! Check your inbox.';
        otpDigits = ['', '', '', '', '', ''];
        otpAttemptsRemaining = 5;
        otpLocked = false;
        startCountdown(60);
        await tick();
        document.getElementById('otp-digit-0')?.focus();
      }
    } catch (e: any) {
      otpError = e?.name === 'AbortError' ? 'Request timed out.' : 'Network error.';
    } finally {
      clearTimeout(timeout);
      isSendingCode = false;
    }
  }

  async function handleVerifyCode() {
    if (verificationCode.length !== 6 || isVerifyingCode || otpLocked) return;
    isVerifyingCode = true;
    otpError = '';
    otpSuccess = '';
    clearEmailFieldError();
    const ctrl = new AbortController();
    const timeout = setTimeout(() => ctrl.abort(), 15000);
    try {
      const verifyBody: Record<string, string> = { email: formData.email, code: verificationCode };
      if (registrationWhitelistEnabled && whitelistInviteToken) {
        verifyBody.invite_token = whitelistInviteToken;
      }
      const res = await fetch(`${API}/v1/auth/verify-otp`, {
        method: 'POST',
        headers: { 'Content-Type': 'application/json', Accept: 'application/json' },
        body: JSON.stringify(verifyBody),
        signal: ctrl.signal,
      });
      const json = await res.json().catch(() => ({}));
      if (!res.ok) {
        if (res.status === 429) {
          otpLocked = true;
          otpAttemptsRemaining = 0;
          otpError = json.message ?? 'Too many attempts. Request a new code.';
        } else {
          const msg = json.message ?? 'Invalid code.';
          if (isEmailExistsApiMessage(msg)) {
            errors = { ...errors, email: MSG_EMAIL_EXISTS };
          } else {
            otpError = msg;
            if (typeof json.attempts_remaining === 'number') {
              otpAttemptsRemaining = json.attempts_remaining;
              if (otpAttemptsRemaining <= 0) otpLocked = true;
            }
            otpDigits = ['', '', '', '', '', ''];
            otpShake = true;
            setTimeout(() => { otpShake = false; }, 500);
            await tick();
            document.getElementById('otp-digit-0')?.focus();
          }
        }
      } else {
        isEmailVerified = true;
        verifiedToken = json.verified_token;
        showCodeInput = false;
        otpError = '';
        otpSuccess = '';
        clearInterval(otpTimer);
      }
    } catch (e: any) {
      otpError = e?.name === 'AbortError' ? 'Request timed out.' : 'Network error.';
    } finally {
      clearTimeout(timeout);
      isVerifyingCode = false;
    }
  }

  function handleDigitInput(e: Event, index: number) {
    const input = e.target as HTMLInputElement;
    const raw = input.value.replace(/\D/g, '');
    if (raw.length > 1) {
      const chars = raw.slice(0, 6 - index).split('');
      chars.forEach((ch, offset) => {
        if (index + offset < 6) otpDigits[index + offset] = ch;
      });
      otpDigits = [...otpDigits];
      const nextFocus = Math.min(index + chars.length, 5);
      tick().then(() => document.getElementById(`otp-digit-${nextFocus}`)?.focus());
    } else {
      otpDigits[index] = raw.slice(-1);
      otpDigits = [...otpDigits];
      if (raw && index < 5) {
        tick().then(() => document.getElementById(`otp-digit-${index + 1}`)?.focus());
      }
    }
    if (otpDigits.every(d => d !== '') && !isVerifyingCode) {
      tick().then(() => handleVerifyCode());
    }
  }

  function handleDigitKeydown(e: KeyboardEvent, index: number) {
    if (e.key === 'Backspace') {
      e.preventDefault();
      if (otpDigits[index]) {
        otpDigits[index] = '';
        otpDigits = [...otpDigits];
      } else if (index > 0) {
        otpDigits[index - 1] = '';
        otpDigits = [...otpDigits];
        document.getElementById(`otp-digit-${index - 1}`)?.focus();
      }
    } else if (e.key === 'ArrowLeft' && index > 0) {
      document.getElementById(`otp-digit-${index - 1}`)?.focus();
    } else if (e.key === 'ArrowRight' && index < 5) {
      document.getElementById(`otp-digit-${index + 1}`)?.focus();
    }
  }

  function handleOtpPaste(e: ClipboardEvent) {
    e.preventDefault();
    const text = e.clipboardData?.getData('text') ?? '';
    const digits = text.replace(/\D/g, '').slice(0, 6).split('');
    otpDigits = [...digits, ...Array(6).fill('')].slice(0, 6) as string[];
    const nextEmpty = otpDigits.findIndex(d => !d);
    const focusIdx = nextEmpty === -1 ? 5 : nextEmpty;
    tick().then(() => document.getElementById(`otp-digit-${focusIdx}`)?.focus());
    if (otpDigits.every(d => d !== '') && !isVerifyingCode) {
      tick().then(() => handleVerifyCode());
    }
  }

  function startCountdown(seconds: number) {
    otpCountdown = seconds;
    clearInterval(otpTimer);
    otpTimer = setInterval(() => {
      otpCountdown--;
      if (otpCountdown <= 0) { clearInterval(otpTimer); otpCountdown = 0; }
    }, 1000);
  }

  // ── Subdomain ─────────────────────────────────────────────────
  function generateSubdomain() {
    if (formData.branch_name.trim()) {
      formData.subdomain = formData.branch_name.trim().toLowerCase().replace(/\s+/g, '-').replace(/[^a-z0-9\-]/g, '');
    }
    triggerSubdomainCheck();
  }

  function onSubdomainInput() {
    formData.subdomain = formData.subdomain.toLowerCase().replace(/[^a-z0-9\-]/g, '');
    triggerSubdomainCheck();
  }

  function triggerSubdomainCheck() {
    clearTimeout(subdomainTimer);
    const slug = formData.subdomain;
    if (!slug || slug.length < 3) { subdomainStatus = 'idle'; return; }
    if (!/^[a-z0-9\-]{3,50}$/.test(slug)) { subdomainStatus = 'invalid'; return; }
    subdomainStatus = 'checking';
    subdomainTimer = setTimeout(() => checkSubdomain(slug), 500);
  }

  async function checkSubdomain(slug: string) {
    try {
      const ctrl = new AbortController();
      const timeout = setTimeout(() => ctrl.abort(), 6000);
      const res = await fetch(`${API}/v1/auth/check-subdomain?slug=${slug}`, { headers: { Accept: 'application/json' }, signal: ctrl.signal });
      clearTimeout(timeout);
      if (!res.ok) { subdomainStatus = 'error'; return; }
      const json = await res.json();
      subdomainStatus = json.available ? 'available' : 'taken';
    } catch {
      subdomainStatus = 'error';
    }
  }

  // ── Navigation ────────────────────────────────────────────────
  async function handleStep2PrimaryAction() {
    if (currentStep !== 2) return;
    if (isEmailVerified) {
      if (canStep3) nextStep();
      return;
    }
    if (showCodeInput && verificationCode.length === 6 && !otpLocked && !isVerifyingCode) {
      await handleVerifyCode();
    }
  }

  function nextStep() {
    errors = {};
    if (currentStep === 1 && canStep2) { currentStep = 2; return; }
    if (currentStep === 2 && canStep3) { currentStep = 3; return; }
    if (currentStep === 3 && canStep4) {
      currentStep = 4;
      return;
    }
    if (currentStep === 4 && canStep5) {
      if (!billingEnabled) { currentStep = 7; return; }
      currentStep = 5;
      return;
    }
    if (currentStep === 5 && canStep6) { currentStep = 6; void triggerAutoStripeInitialization(); return; }
    if (currentStep === 6 && canStep7) { currentStep = 7; return; }
  }

  function prevStep() {
    if (currentStep > 1) {
      if (currentStep === 7 && !billingEnabled) {
        currentStep = 4;
      } else {
        currentStep -= 1;
        if (currentStep === 6) void triggerAutoStripeInitialization();
      }
    } else {
      goto('/login');
    }
  }

  async function triggerAutoStripeInitialization() {
    if (currentStep !== 6 || isPaymentVerified || stripeMounted || isPreparingPayment) return;
    if (!formData.plan_id || !isValidEmailFormat || !formData.full_name) return;
    await tick();
    if (!stripe) await loadStripeClient();
    if (!stripe) return;
    try {
      await initializePaymentElement();
    } catch (e: any) {
      paymentError = e?.message ?? 'Unable to initialize payment.';
    }
  }

  // ── Submit ────────────────────────────────────────────────────
  async function handleSubmit() {
    if (!canSubmit) return;
    isSubmitting = true;
    submitError = '';
    errors = {};
    try {
      const ctrl = new AbortController();
      const timeout = setTimeout(() => ctrl.abort(), 15000);
      const regBody: Record<string, unknown> = {
        ...formData,
        verified_token: verifiedToken,
        ...(billingEnabled ? { payment_token: paymentToken } : {}),
        agree_terms: true,
      };
      if (registrationWhitelistEnabled && whitelistInviteToken) {
        regBody.invite_token = whitelistInviteToken;
      }
      const res = await fetch(`${API}/v1/auth/register`, {
        method: 'POST',
        headers: { 'Content-Type': 'application/json', Accept: 'application/json' },
        body: JSON.stringify(regBody),
        signal: ctrl.signal,
      });
      clearTimeout(timeout);
      const json = await res.json();
      if (!res.ok) {
        if (res.status === 422 && json.errors) {
          errors = Object.fromEntries(Object.entries(json.errors as Record<string, string[]>).map(([k, v]) => [k, v[0]]));
          if (errors.email) {
            const em = String(errors.email);
            if (
              /already|taken|unique|has been registered|account with this email/i.test(em) ||
              em === MSG_EMAIL_EXISTS
            ) {
              errors = { ...errors, email: MSG_EMAIL_EXISTS };
            }
          }
          if (errors.email || errors.password || errors.verified_token) currentStep = Math.min(currentStep, 2);
          if (
            errors.subdomain
            || errors.business_name
            || errors.branch_name
            || errors.hq_address
            || errors.hq_city
            || errors.hq_state
            || errors.hq_country
            || errors.hq_latitude
            || errors.hq_longitude
            || errors.hq_timezone
            || errors.base_currency
          ) {
            currentStep = Math.min(currentStep, 3);
          }
          if (
            errors.branch_address
            || errors.branch_city
            || errors.branch_state
            || errors.branch_country
            || errors.branch_latitude
            || errors.branch_longitude
            || errors.branch_location_notes
            || errors.branch_timezone
            || errors.branch_phone
            || errors.branch_email
          ) {
            currentStep = Math.min(currentStep, 4);
          }
        } else {
          submitError = json.message ?? 'Registration failed. Please try again.';
        }
        return;
      }
      localStorage.setItem('dd_token', json.token);
      currentStep = 8;
    } catch (e: any) {
      submitError = e?.name === 'AbortError' ? 'Request timed out. Please try again.' : 'Network error. Please check your connection.';
    } finally {
      isSubmitting = false;
    }
  }

  // Plan helpers
  function planAccent(index: number): string {
    return ['#64748b', '#2563eb', '#E34234', '#92400e'][index] ?? '#E34234';
  }
  function planBg(index: number, selected: boolean): string {
    if (selected && index === 2) return '#1a1a1a';
    if (index === 2) return '#1a1a1a';
    return '#ffffff';
  }
  function isPopular(index: number, total: number): boolean {
    return total >= 3 && index === Math.floor(total / 2);
  }
  function annualSaving(plan: PlanView): number {
    return Math.round((1 - (Number(plan.price_yearly) / (Number(plan.price_monthly) * 12))) * 100);
  }
</script>

<svelte:head><title>Get Started | DigiDining</title></svelte:head>

<div class="shell">
  {#if whitelistGatePhase === 'loading'}
  <main class="main">
    <div class="register-brand">
      <AppBrandLogo variant="horizontal" class="register-brand-logo" alt="DigiDining" />
    </div>
    <p class="display-sub" style="text-align:center;margin-top:2rem">Loading…</p>
  </main>
  {:else if whitelistGatePhase === 'request'}
  <main class="main">
    <div class="register-brand">
      <AppBrandLogo variant="horizontal" class="register-brand-logo" alt="DigiDining" />
    </div>
    <div class="form-shell" in:fly={{ y: 24, duration: 400 }}>
      <header class="form-header">
        <span class="eyebrow">Beta access</span>
        <h1 class="display-title">Request an invite.</h1>
        <p class="display-sub">Enter your work email and a few details. If you’re selected, we’ll email you a link to register.</p>
      </header>
      <div class="fields">
        {#if wlFormError}<p class="field-err">{wlFormError}</p>{/if}
        <div class="field-line">
          <input id="wl-email" type="email" bind:value={wlEmail} class="line-input" placeholder=" " autocomplete="email" />
          <label class="line-label" for="wl-email">Work email</label>
        </div>
        <div class="field-line">
          <input id="wl-job" type="text" bind:value={wlJobTitle} class="line-input" placeholder=" " autocomplete="organization-title" />
          <label class="line-label" for="wl-job">Role / job title</label>
        </div>
        <div class="field-line wl-select-block">
          <span class="wl-select-label">Number of branches</span>
          <select id="wl-branch" bind:value={wlBranchBand} class="wl-select">
            {#each WL_BRANCH_OPTIONS as o}
              <option value={o.value}>{o.label}</option>
            {/each}
          </select>
        </div>
        <div class="field-line wl-select-block">
          <span class="wl-select-label">Current pain point</span>
          <select id="wl-pain" bind:value={wlPainPoint} class="wl-select">
            {#each WL_PAIN_OPTIONS as o}
              <option value={o.value}>{o.label}</option>
            {/each}
          </select>
        </div>
        <button
          type="button"
          class="btn-primary"
          class:btn-ready={wlEmail.trim().length > 0 && wlJobTitle.trim().length > 0}
          disabled={wlSubmitting || !wlEmail.trim() || !wlJobTitle.trim()}
          on:click={submitWhitelistRequest}
        >
          {#if wlSubmitting}<Spinner size="5" color="primary" class="text-white" />{:else}Submit application{/if}
        </button>
        <p class="form-foot">Already invited? Use the personal link from your email (it opens this page with your invite).</p>
        <p class="form-foot">Already have an account? <a href="/login" class="form-link">Sign in</a></p>
      </div>
    </div>
  </main>
  {:else if whitelistGatePhase === 'confirmation'}
  <main class="main">
    <div class="register-brand">
      <AppBrandLogo variant="horizontal" class="register-brand-logo" alt="DigiDining" />
    </div>
    <div class="form-shell" in:fade={{ duration: 400 }}>
      <header class="form-header">
        <span class="eyebrow">Thank you</span>
        <h1 class="display-title">Application received.</h1>
        <p class="display-sub">If you’re selected for the beta, we’ll email you at <strong>{wlEmail}</strong> with a personal link to continue registration.</p>
      </header>
      <p class="form-foot"><a href="/login" class="form-link">Back to sign in</a></p>
    </div>
  </main>
  {:else if whitelistGatePhase === 'invite_invalid'}
  <main class="main">
    <div class="register-brand">
      <AppBrandLogo variant="horizontal" class="register-brand-logo" alt="DigiDining" />
    </div>
    <div class="form-shell" in:fade={{ duration: 400 }}>
      <header class="form-header">
        <span class="eyebrow">Invitation</span>
        <h1 class="display-title">Link not valid.</h1>
        <p class="display-sub">{inviteValidationError}</p>
      </header>
      <button type="button" class="btn-primary btn-ready" on:click={() => { void goto('/register', { replaceState: true }); whitelistGatePhase = 'request'; inviteValidationError = ''; }}>Request beta access</button>
      <p class="form-foot"><a href="/login" class="form-link">Sign in</a></p>
    </div>
  </main>
  {:else}
  <!-- ── Back / Exit ──────────────────────────────────────────── -->
  {#if currentStep < 8}
    <div class="nav-corner" in:fly={{ x: -20, duration: 400, easing: cubicOut }}>
      <button class="back-btn" on:click={prevStep}>
        <span class="back-icon">
          {#if currentStep === 1}
            <svg width="16" height="16" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2.5"><line x1="18" y1="6" x2="6" y2="18"/><line x1="6" y1="6" x2="18" y2="18"/></svg>
          {:else}
            <svg width="16" height="16" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2.5"><path d="M19 12H5M12 19l-7-7 7-7"/></svg>
          {/if}
        </span>
        <span class="back-label">{currentStep === 1 ? 'Exit' : 'Back'}</span>
      </button>
    </div>
  {/if}

  <!-- ── Progress ────────────────────────────────────────────── -->
  {#if currentStep < 8}
    <div class="progress-rail">
      {#each (billingEnabled ? [1,2,3,4,5,6,7] : [1,2,3,4,7]) as s}
        <div class="progress-seg" class:done={currentStep > s} class:active={currentStep === s}></div>
      {/each}
    </div>
    <div class="step-label">
      {#if billingEnabled}
        Step {currentStep} of 7
      {:else}
        Step {[1,2,3,4,7].indexOf(currentStep) + 1} of 5
      {/if}
    </div>
  {/if}

  <!-- ── Main content ─────────────────────────────────────────── -->
  <main class="main" class:main-wide={currentStep === 5}>
    {#if currentStep <= 8}
      <div class="register-brand">
        <AppBrandLogo variant="horizontal" class="register-brand-logo" alt="DigiDining" />
      </div>
    {/if}

    <!-- ─────────────── STEP 1: Full Name ──────────────────── -->
    {#if currentStep === 1}
      <div class="form-shell" in:fly={{ y: 32, duration: 700, easing: cubicOut }}>
        <header class="form-header">
          <span class="eyebrow">Getting Started</span>
          <h1 class="display-title">Create your<br>account.</h1>
          <p class="display-sub">Start with your full name.</p>
        </header>
        <div class="fields">
          <div class="field-line">
            <input id="reg-full-name" type="text" bind:value={formData.full_name} class="line-input" placeholder=" " />
            <label class="line-label" for="reg-full-name">Full Name</label>
            {#if errors.full_name}<p class="field-err">{errors.full_name}</p>{/if}
          </div>
          <button disabled={!canStep2} on:click={nextStep} class="btn-primary" class:btn-ready={canStep2}>
            Continue {#if canStep2}<span class="btn-arrow" in:scale={{ duration: 200 }}>→</span>{/if}
          </button>
          <p class="form-foot">Already have an account? <a href="/login" class="form-link">Sign in</a></p>
        </div>
      </div>

    <!-- ─────────────── STEP 2: Email + Password ─────────────── -->
    {:else if currentStep === 2}
      <div class="form-shell" in:fly={{ x: 40, duration: 500, easing: cubicOut }}>
        <header class="form-header">
          <span class="eyebrow">Identity</span>
          <h1 class="display-title">Secure access.</h1>
          <p class="display-sub">Verify your email, then set a password.</p>
        </header>
        <div class="fields">
          <!-- Email -->
          <div class="field-line">
            <input
              id="reg-email"
              type="email"
              bind:value={formData.email}
              readonly={isEmailVerified || emailLockedByInvite}
              autocomplete="email"
              class="line-input"
              class:line-verified={isEmailVerified}
              class:line-invite-locked={emailLockedByInvite && !isEmailVerified}
              placeholder=" "
              on:input={() => {
                if (emailLockedByInvite && inviteCanonicalEmail) {
                  formData.email = inviteCanonicalEmail;
                  return;
                }
                if (!isEmailVerified) clearEmailFieldError();
              }}
              on:paste={(e) => {
                if (emailLockedByInvite && inviteCanonicalEmail) {
                  e.preventDefault();
                  formData.email = inviteCanonicalEmail;
                }
              }}
            />
            <label class="line-label" class:label-verified={isEmailVerified} for="reg-email">Email Address</label>

            {#if emailLockedByInvite && !isEmailVerified}
              <p class="field-hint field-hint--invite">This invite is only for <strong>{inviteCanonicalEmail}</strong>. You cannot register with a different email.</p>
            {/if}

            {#if isValidEmailFormat && !isEmailVerified && !showCodeInput}
              <button class="inline-action" on:click={handleSendCode} disabled={isSendingCode || otpCountdown > 0}>
                {#if isSendingCode}<Spinner size="4" color="primary" class="text-white" />{:else}Verify{/if}
              </button>
            {/if}
            {#if isEmailVerified}
              <div class="verified-badge" in:scale={{ duration: 250 }}>
                <svg width="12" height="12" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="3"><polyline points="20 6 9 17 4 12"/></svg>
                Verified
              </div>
            {/if}
            {#if errors.email}<p class="field-err">{errors.email}</p>{/if}
          </div>

          <!-- OTP input -->
          {#if showCodeInput && !isEmailVerified}
            <div class="otp-block" in:fly={{ y: 12, duration: 350 }}>
              <div class="otp-header">
                <p class="otp-hint">Enter the 6-digit code sent to <strong>{formData.email}</strong></p>
                {#if otpAttemptsRemaining < 5 && !otpLocked}
                  <div class="otp-attempts-bar" in:fly={{ y: 4, duration: 200 }}>
                    <span class="otp-attempts-label">Attempts left:</span>
                    {#each Array(5) as _, i}
                      <div class="otp-attempt-dot" class:used={i >= otpAttemptsRemaining}></div>
                    {/each}
                  </div>
                {/if}
              </div>

              {#if otpLocked}
                <div class="otp-locked" in:scale={{ duration: 250 }}>
                  <svg width="22" height="22" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round"><rect x="3" y="11" width="18" height="11" rx="2"/><path d="M7 11V7a5 5 0 0110 0v4"/></svg>
                  <p class="otp-locked-title">Too many incorrect attempts</p>
                  <p class="otp-locked-sub">Request a new code to try again</p>
                </div>
              {:else}
                <div class="otp-digits" class:otp-digits-shake={otpShake} class:otp-digits-loading={isVerifyingCode}>
                  {#each otpDigits as digit, i}
                    <input
                      type="text"
                      inputmode="numeric"
                      maxlength="2"
                      class="otp-digit"
                      class:otp-digit-filled={digit !== ''}
                      value={digit}
                      id="otp-digit-{i}"
                      disabled={isVerifyingCode || otpLocked}
                      autocomplete={i === 0 ? 'one-time-code' : 'off'}
                      on:input={(e) => handleDigitInput(e, i)}
                      on:keydown={(e) => handleDigitKeydown(e, i)}
                      on:paste={(e) => handleOtpPaste(e)}
                      on:focus={(e) => (e.target as HTMLInputElement).select()}
                    />
                  {/each}
                </div>
                {#if isVerifyingCode}
                  <div class="otp-verifying">
                    <Spinner size="4" color="primary" />
                    <span>Verifying…</span>
                  </div>
                {/if}
              {/if}

              {#if otpError}
                <p class="field-err otp-error-msg" in:fly={{ y: 4 }}>{otpError}</p>
              {/if}

              <div class="otp-meta">
                {#if otpSuccess && !otpError}<span class="text-ok">{otpSuccess}</span>{/if}
                <div class="otp-meta-right">
                  {#if otpCountdown > 0}
                    <span class="text-muted">Resend in {otpCountdown}s</span>
                  {:else}
                    <button class="text-link" on:click={handleSendCode} disabled={isSendingCode}>
                      {#if isSendingCode}<Spinner size="4" color="primary" />{:else}Resend code{/if}
                    </button>
                  {/if}
                </div>
              </div>
            </div>
          {/if}

          <!-- Password fields (after email verified) -->
          {#if isEmailVerified}
            <div in:fly={{ y: 20, duration: 450 }} class="fields">
              <div class="field-line">
                <input id="reg-password" type="password" bind:value={formData.password} class="line-input" placeholder=" " />
                <label class="line-label" for="reg-password">Password</label>
                {#if formData.password && !isStrongPassword}
                  <p class="field-hint">Min 8 characters · one uppercase · one number</p>
                {/if}
              </div>
              <div class="field-line">
                <input id="reg-password-confirm" type="password" bind:value={formData.password_confirmation}
                  class="line-input" class:line-error={formData.password_confirmation && !passwordsMatch}
                  placeholder=" " />
                <label class="line-label" for="reg-password-confirm">Confirm Password</label>
                {#if formData.password_confirmation && !passwordsMatch}
                  <p class="field-err">Passwords do not match.</p>
                {/if}
              </div>
              <div class="field-line">
                <input id="reg-phone" type="tel" bind:value={formData.phone} autocomplete="tel" class="line-input" placeholder=" " />
                <label class="line-label" for="reg-phone">Mobile (optional)</label>
                <p class="field-hint">Saved on your business profile (optional).</p>
                {#if errors.phone}<p class="field-err">{errors.phone}</p>{/if}
              </div>
            </div>
          {/if}

          <button
            type="button"
            disabled={step2PrimaryDisabled}
            on:click={handleStep2PrimaryAction}
            class="btn-primary"
            class:btn-ready={!step2PrimaryDisabled}
          >
            {step2PrimaryLabel}
          </button>
        </div>
      </div>

    <!-- ─────────────── STEP 3: Business Profile ─────────────── -->
    {:else if currentStep === 3}
      <div class="form-shell" in:fly={{ x: 40, duration: 500, easing: cubicOut }}>
        <header class="form-header">
          <span class="eyebrow">Business Profile</span>
          <h1 class="display-title">Business Profile.</h1>
          <p class="display-sub">Set up your business and headquarters details.</p>
        </header>
        <div class="fields">
          <div class="field-line">
            <input id="reg-business-name" type="text" bind:value={formData.business_name} class="line-input" placeholder=" " />
            <label class="line-label" for="reg-business-name">Business Name</label>
            {#if errors.business_name}<p class="field-err">{errors.business_name}</p>{/if}
          </div>
          <div class="field-line field-line-select">
            <label class="select-label" for="reg-hq-country">Headquarters Country</label>
            <CountrySelect
              id="reg-hq-country"
              bind:value={formData.hq_country}
              class="line-input line-select"
              required={false}
              onValueChange={(code) => {
                applyCountryDefaults(code);
                formData.hq_state = '';
                formData.hq_city = '';
                lastHqGeoKey = '';
                queueAutoGeocode('hq');
                void loadHqStates();
              }}
            />
            {#if errors.hq_country}<p class="field-err">{errors.hq_country}</p>{/if}
          </div>
          <div class="field-line field-line-select" class:field-loading={isLoadingHqStates}>
            <label class="select-label" for="reg-hq-state">Headquarters State / Province</label>
            {#if hqStateOptions.length === 0 && !isLoadingHqStates}
              <span class="field-mode-badge">Manual mode</span>
            {/if}
            {#if hqStateOptions.length > 0}
              <select
                id="reg-hq-state"
                class="line-input line-select"
                bind:value={formData.hq_state}
                disabled={isLoadingHqStates || !hasHqCountry}
                on:change={() => {
                  formData.hq_city = '';
                  lastHqGeoKey = '';
                  queueAutoGeocode('hq');
                  void loadHqCities();
                }}
              >
                <option value="">Select state / province</option>
                {#each hqStateOptions as option}
                  <option value={option.value}>{option.label}</option>
                {/each}
              </select>
            {:else}
              <input
                id="reg-hq-state"
                type="text"
                class="line-input"
                bind:value={formData.hq_state}
                placeholder={hasHqCountry ? "Type state / province" : "Select country first"}
                disabled={isLoadingHqStates || !hasHqCountry}
                on:blur={() => { void loadHqCities(); }}
              />
            {/if}
            {#if errors.hq_state}<p class="field-err">{errors.hq_state}</p>{/if}
          </div>
          <div class="field-line field-line-select" class:field-loading={isLoadingHqCities || isGeocodingHq}>
            <label class="select-label" for="reg-hq-city">Headquarters City</label>
            {#if hqCityOptions.length === 0 && !isLoadingHqCities}
              <span class="field-mode-badge">Manual mode</span>
            {/if}
            {#if hqCityOptions.length > 0}
              <select
                id="reg-hq-city"
                class="line-input line-select"
                bind:value={formData.hq_city}
                disabled={isLoadingHqCities || !hasHqState}
                on:change={() => { void geocodeLocationSelection('hq'); }}
              >
                <option value="">Select city</option>
                {#each hqCityOptions as option}
                  <option value={option.value}>{option.label}</option>
                {/each}
              </select>
            {:else}
              <input
                id="reg-hq-city"
                type="text"
                class="line-input"
                bind:value={formData.hq_city}
                placeholder={hasHqState ? "Type city" : "Select state first"}
                disabled={isLoadingHqCities || !hasHqState}
                on:blur={() => { void geocodeLocationSelection('hq'); }}
              />
            {/if}
            {#if errors.hq_city}<p class="field-err">{errors.hq_city}</p>{/if}
            {#if hqGeodataError}
              <p class="field-hint">{hqGeodataError} <button type="button" class="text-link" on:click={loadHqStates}>Retry</button></p>
            {/if}
          </div>
          <div class="field-line field-line-map">
            <BranchLocationPicker
              id="reg-hq-location"
              bind:latitude={formData.hq_latitude}
              bind:longitude={formData.hq_longitude}
              bind:address={formData.hq_address}
              bind:city={formData.hq_city}
              bind:country={formData.hq_country}
              bind:locationNotes={formData.hq_location_notes}
              fieldError={errors.hq_latitude || errors.hq_longitude || errors.hq_address || ''}
            />
          </div>
          <div class="field-line field-line-select">
            <label class="select-label" for="reg-hq-timezone">Timezone</label>
            <TimezoneSelect
              id="reg-hq-timezone"
              bind:value={formData.hq_timezone}
              class="line-input line-select"
              required
            />
            {#if errors.hq_timezone}<p class="field-err">{errors.hq_timezone}</p>{/if}
          </div>
          <div class="field-line field-line-select">
            <label class="select-label" for="reg-base-currency">Base Currency</label>
            <CurrencySelect
              id="reg-base-currency"
              bind:value={formData.base_currency}
              class="line-input line-select"
              required
            />
            {#if errors.base_currency}<p class="field-err">{errors.base_currency}</p>{/if}
          </div>

          <button disabled={!canStep4} on:click={nextStep} class="btn-primary" class:btn-ready={canStep4}>
            Continue
          </button>
        </div>
      </div>

    <!-- ─────────────── STEP 4: Branch Profile ─────────────── -->
    {:else if currentStep === 4}
      <div class="form-shell" in:fly={{ x: 40, duration: 500, easing: cubicOut }}>
        <header class="form-header">
          <span class="eyebrow">Branch Profile</span>
          <h1 class="display-title">Branch Profile.</h1>
          <p class="display-sub">Set up your first branch and your portal URL.</p>
        </header>
        <div class="fields">
          <div class="field-line">
            <input id="reg-branch-name" type="text" bind:value={formData.branch_name} on:input={generateSubdomain} class="line-input" placeholder=" " />
            <label class="line-label" for="reg-branch-name">First Branch Name</label>
            {#if errors.branch_name}<p class="field-err">{errors.branch_name}</p>{/if}
          </div>
          <div class="field-line">
            <input id="reg-branch-phone" type="tel" bind:value={formData.branch_phone} class="line-input" placeholder=" " />
            <label class="line-label" for="reg-branch-phone">Branch phone (optional)</label>
            {#if errors.branch_phone}<p class="field-err">{errors.branch_phone}</p>{/if}
          </div>
          <div class="field-line">
            <input id="reg-branch-email" type="email" bind:value={formData.branch_email} class="line-input" placeholder=" " />
            <label class="line-label" for="reg-branch-email">Branch email (optional)</label>
            {#if errors.branch_email}<p class="field-err">{errors.branch_email}</p>{/if}
          </div>
          <label class="inline-check">
            <Checkbox bind:checked={formData.branch_same_as_business} />
            <span>My first branch is in the same location as my business.</span>
          </label>
          {#if !formData.branch_same_as_business}
            <div class="field-line field-line-select">
              <label class="select-label" for="reg-branch-country">Branch Country</label>
              <CountrySelect
                id="reg-branch-country"
                bind:value={formData.branch_country}
                class="line-input line-select"
                required={false}
                onValueChange={(code) => {
                  formData.branch_country = code;
                  formData.branch_state = '';
                  formData.branch_city = '';
                  lastBranchGeoKey = '';
                  queueAutoGeocode('branch');
                  void loadBranchStates();
                }}
              />
              {#if errors.branch_country}<p class="field-err">{errors.branch_country}</p>{/if}
            </div>
            <div class="field-line field-line-select" class:field-loading={isLoadingBranchStates}>
              <label class="select-label" for="reg-branch-state">Branch State / Province</label>
              {#if branchStateOptions.length === 0 && !isLoadingBranchStates}
                <span class="field-mode-badge">Manual mode</span>
              {/if}
              {#if branchStateOptions.length > 0}
                <select
                  id="reg-branch-state"
                  class="line-input line-select"
                  bind:value={formData.branch_state}
                  disabled={isLoadingBranchStates || !hasBranchCountry}
                  on:change={() => {
                    formData.branch_city = '';
                    lastBranchGeoKey = '';
                    queueAutoGeocode('branch');
                    void loadBranchCities();
                  }}
                >
                  <option value="">Select state / province</option>
                  {#each branchStateOptions as option}
                    <option value={option.value}>{option.label}</option>
                  {/each}
                </select>
              {:else}
                <input
                  id="reg-branch-state"
                  type="text"
                  class="line-input"
                  bind:value={formData.branch_state}
                  placeholder={hasBranchCountry ? "Type state / province" : "Select country first"}
                  disabled={isLoadingBranchStates || !hasBranchCountry}
                  on:blur={() => { void loadBranchCities(); }}
                />
              {/if}
              {#if errors.branch_state}<p class="field-err">{errors.branch_state}</p>{/if}
            </div>
            <div class="field-line field-line-select" class:field-loading={isLoadingBranchCities || isGeocodingBranch}>
              <label class="select-label" for="reg-branch-city">Branch City</label>
              {#if branchCityOptions.length === 0 && !isLoadingBranchCities}
                <span class="field-mode-badge">Manual mode</span>
              {/if}
              {#if branchCityOptions.length > 0}
                <select
                  id="reg-branch-city"
                  class="line-input line-select"
                  bind:value={formData.branch_city}
                  disabled={isLoadingBranchCities || !hasBranchState}
                  on:change={() => { void geocodeLocationSelection('branch'); }}
                >
                  <option value="">Select city</option>
                  {#each branchCityOptions as option}
                    <option value={option.value}>{option.label}</option>
                  {/each}
                </select>
              {:else}
                <input
                  id="reg-branch-city"
                  type="text"
                  class="line-input"
                  bind:value={formData.branch_city}
                  placeholder={hasBranchState ? "Type city" : "Select state first"}
                  disabled={isLoadingBranchCities || !hasBranchState}
                  on:blur={() => { void geocodeLocationSelection('branch'); }}
                />
              {/if}
              {#if errors.branch_city}<p class="field-err">{errors.branch_city}</p>{/if}
              {#if branchGeodataError}
                <p class="field-hint">{branchGeodataError} <button type="button" class="text-link" on:click={loadBranchStates}>Retry</button></p>
              {/if}
            </div>
            <div class="field-line field-line-map">
              <BranchLocationPicker
                id="reg-branch-location"
                bind:latitude={formData.branch_latitude}
                bind:longitude={formData.branch_longitude}
                bind:address={formData.branch_address}
                bind:city={formData.branch_city}
                bind:country={formData.branch_country}
                bind:locationNotes={formData.branch_location_notes}
                fieldError={errors.branch_latitude || errors.branch_longitude || errors.branch_address || ''}
              />
            </div>
            <div class="field-line field-line-select">
              <label class="select-label" for="reg-branch-timezone">Branch Timezone</label>
              <TimezoneSelect
                id="reg-branch-timezone"
                bind:value={formData.branch_timezone}
                class="line-input line-select"
                required
              />
              {#if errors.branch_timezone}<p class="field-err">{errors.branch_timezone}</p>{/if}
            </div>
          {/if}

          <!-- Subdomain picker -->
          <div class="subdomain-card">
            <p class="subdomain-eyebrow">Your Portal URL</p>
            <div class="subdomain-row">
              <input type="text" bind:value={formData.subdomain} on:input={onSubdomainInput}
                class="subdomain-input" placeholder="my-brand" />
              <span class="subdomain-suffix">.digidining.com</span>
            </div>
            <div class="subdomain-status">
              {#if subdomainStatus === 'checking'}
                <span class="status-checking">
                  <svg class="spin-icon" width="12" height="12" viewBox="0 0 24 24"><circle cx="12" cy="12" r="10" fill="none" stroke="currentColor" stroke-width="3" stroke-dasharray="31.4 31.4" stroke-linecap="round"/></svg>
                  Checking…
                </span>
              {:else if subdomainStatus === 'available'}
                <span class="status-ok" in:fly={{ y: 4, duration: 200 }}>
                  <svg width="12" height="12" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="3"><polyline points="20 6 9 17 4 12"/></svg>
                  Available
                </span>
              {:else if subdomainStatus === 'taken'}
                <span class="status-err">Already taken — try another</span>
              {:else if subdomainStatus === 'invalid'}
                <span class="status-err">Lowercase letters, numbers and hyphens only</span>
              {:else if subdomainStatus === 'error'}
                <span class="status-warn">⚠ Server unavailable</span>
              {/if}
              {#if errors.subdomain}<span class="status-err">{errors.subdomain}</span>{/if}
            </div>
          </div>

          <button disabled={!canStep5} on:click={nextStep} class="btn-primary" class:btn-ready={canStep5}>
            Continue
          </button>
        </div>
      </div>

    <!-- ─────────────── STEP 5: Plan Selection ───────────────── -->
    {:else if currentStep === 5}
      <div class="plan-shell" in:fly={{ y: 40, duration: 600, easing: cubicOut }}>

        <!-- Header -->
        <div class="plan-header">
          <span class="eyebrow">Pricing</span>
          <h1 class="display-title">Choose your plan.</h1>
          <p class="display-sub">All plans include a free trial. Upgrade or cancel anytime.</p>

          <!-- Billing toggle -->
          <div class="billing-toggle">
            <button class="toggle-opt" class:toggle-active={billingCycle === 'monthly'}
              on:click={() => { billingCycle = 'monthly'; resetPaymentPreparationState(); }}>
              Monthly
            </button>
            <button class="toggle-opt" class:toggle-active={billingCycle === 'yearly'}
              on:click={() => { billingCycle = 'yearly'; resetPaymentPreparationState(); }}>
              Yearly
              <span class="toggle-save">Save 20%</span>
            </button>
          </div>
        </div>

        <!-- Plan cards -->
        {#if plansLoading}
          <div class="plans-loading">
            {#each {length: 4} as _}
              <div class="plan-card-sk"></div>
            {/each}
          </div>
        {:else if plansError}
          <div class="plans-error">{plansError} <button class="text-link" on:click={loadPlans}>Retry</button></div>
        {:else}
          <div class="plans-grid">
            {#each plans as plan, i}
              {@const featured = isPopular(i, plans.length)}
              {@const selected = formData.plan_id === plan.id}
              {@const saving = annualSaving(plan)}
              <button class="plan-card"
                class:plan-featured={featured}
                class:plan-selected={selected}
                on:click={() => { formData.plan_id = plan.id; resetPaymentPreparationState(); }}>

                {#if featured}
                  <div class="plan-badge">Most Popular</div>
                {/if}

                <div class="plan-top">
                  <div class="plan-name-row">
                    <span class="plan-name">{plan.name}</span>
                    {#if selected}
                      <div class="plan-check" in:scale={{ duration: 200 }}>
                        <svg width="12" height="12" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="3"><polyline points="20 6 9 17 4 12"/></svg>
                      </div>
                    {/if}
                  </div>

                  <div class="plan-price-row">
                    <span class="plan-currency">$</span>
                    <span class="plan-amount">
                      {billingCycle === 'yearly' ? Number(plan.price_yearly).toFixed(0) : Number(plan.price_monthly).toFixed(0)}
                    </span>
                    <span class="plan-period">/{billingCycle === 'yearly' ? 'yr' : 'mo'}</span>
                  </div>

                  {#if billingCycle === 'yearly' && saving > 0}
                    <div class="plan-saving" in:fly={{ y: 4, duration: 200 }}>
                      ~${(Number(plan.price_yearly) / 12).toFixed(0)}/mo · <strong>Save {saving}%</strong>
                    </div>
                  {/if}

                  <div class="plan-trial">
                    <svg width="12" height="12" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2.5"><circle cx="12" cy="12" r="10"/><polyline points="12 6 12 12 16 14"/></svg>
                    {plan.trial_days}-day free trial
                  </div>
                </div>

                <div class="plan-divider"></div>

                <ul class="plan-features">
                  <li class="plan-feat">
                    <span class="feat-check">✓</span>
                    {plan.max_branches === 999 ? 'Unlimited branches' : `${plan.max_branches} branch${plan.max_branches > 1 ? 'es' : ''}`}
                  </li>
                  <li class="plan-feat">
                    <span class="feat-check">✓</span>
                    {plan.max_users === 9999 ? 'Unlimited users' : `${plan.max_users} team members`}
                  </li>
                  {#each (plan.features ?? []).slice(0, 4) as feat}
                    <li class="plan-feat"><span class="feat-check">✓</span>{feat}</li>
                  {/each}
                </ul>

                <div class="plan-select-btn" class:plan-select-active={selected}>
                  {selected ? '✓ Selected' : 'Select Plan'}
                </div>
              </button>
            {/each}
          </div>
        {/if}

        <div class="plan-footer">
          <p class="plan-footer-note">
            <svg width="13" height="13" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2"><path d="M12 22s8-4 8-10V5l-8-3-8 3v7c0 6 8 10 8 10z"/></svg>
            Payments are secured by Stripe. Cancel anytime before trial ends.
          </p>
          <button disabled={!canStep6} on:click={nextStep} class="btn-primary btn-wide" class:btn-ready={canStep6}>
            Continue to Payment →
          </button>
        </div>
      </div>

    <!-- ─────────────── STEP 6: Payment ──────────────────────── -->
    {:else if currentStep === 6}
      <div class="form-shell" in:fly={{ x: 40, duration: 500, easing: cubicOut }}>
        <header class="form-header">
          <span class="eyebrow">Billing</span>
          <h1 class="display-title">Payment.</h1>
          <p class="display-sub">Secure checkout powered by Stripe.</p>
        </header>

        <!-- Order summary pill -->
        {#if selectedPlan}
          <div class="order-summary">
            <div class="order-plan">
              <div class="order-plan-icon">
                <svg width="14" height="14" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2"><path d="M12 2l3.09 6.26L22 9.27l-5 4.87 1.18 6.88L12 17.77l-6.18 3.25L7 14.14 2 9.27l6.91-1.01L12 2z"/></svg>
              </div>
              <div>
                <span class="order-plan-name">{selectedPlan.name}</span>
                <span class="order-plan-cycle">{billingCycle === 'yearly' ? 'Yearly billing' : 'Monthly billing'}</span>
              </div>
            </div>
            <div class="order-price">
              <span class="order-amount">${selectedPlanPrice.toFixed(2)}</span>
              <span class="order-period">/{billingCycle === 'yearly' ? 'yr' : 'mo'}</span>
            </div>
          </div>
        {/if}

        {#if !isPaymentVerified}
          <div class="stripe-wrap">
            {#if isPreparingPayment}
              <div class="stripe-loading">
                <Spinner size="6" color="gray" />
                <span>Preparing payment form…</span>
              </div>
            {/if}
            <div id="stripe-payment-element" style="min-height:40px"></div>
          </div>
        {:else}
          <div class="payment-done" in:fly={{ y: -8, duration: 400 }}>
            <div class="payment-done-icon">
              <svg width="20" height="20" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2.5"><polyline points="20 6 9 17 4 12"/></svg>
            </div>
            <div>
              <p class="payment-done-title">Payment Verified</p>
              <p class="payment-done-sub">Your payment was processed successfully.</p>
            </div>
          </div>
        {/if}

        {#if paymentError}
          <div class="alert-error" in:fly={{ y: 4, duration: 200 }}>{paymentError}</div>
        {/if}

        {#if !isPaymentVerified}
          <button class="btn-primary btn-dark" class:btn-ready={true}
            on:click={processPayment}
            disabled={isPreparingPayment || isCreatingCheckout || isVerifyingPayment}>
            {#if isPreparingPayment || isCreatingCheckout || isVerifyingPayment}
              <Spinner size="5" color="primary" class="text-white" /> Processing…
            {:else}
              <svg width="16" height="16" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2.5"><rect x="1" y="4" width="22" height="16" rx="2"/><line x1="1" y1="10" x2="23" y2="10"/></svg>
              Pay with Stripe
            {/if}
          </button>
        {:else}
          <button on:click={nextStep} class="btn-primary btn-ready">
            Continue to Review →
          </button>
        {/if}
      </div>

    <!-- ─────────────── STEP 7: Review & Submit ───────────────── -->
    {:else if currentStep === 7}
      <div class="form-shell" in:fly={{ x: 40, duration: 500, easing: cubicOut }}>
        <header class="form-header">
          <span class="eyebrow">Almost There</span>
          <h1 class="display-title">Review & launch.</h1>
          <p class="display-sub">Confirm everything looks right before we set up your account.</p>
        </header>

        <div class="review-sections">
          <!-- Account section -->
          <div class="review-section">
            <div class="review-section-head">
              <svg width="14" height="14" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2"><path d="M20 21v-2a4 4 0 00-4-4H8a4 4 0 00-4 4v2"/><circle cx="12" cy="7" r="4"/></svg>
              Account
            </div>
            <div class="review-rows">
              <div class="review-row"><span class="review-key">Name</span><span class="review-val">{formData.full_name}</span></div>
              <div class="review-row"><span class="review-key">Email</span><span class="review-val">{formData.email}</span></div>
              {#if formData.phone.trim()}
                <div class="review-row"><span class="review-key">Phone</span><span class="review-val">{formData.phone}</span></div>
              {/if}
            </div>
          </div>

          <!-- Business section -->
          <div class="review-section">
            <div class="review-section-head">
              <svg width="14" height="14" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2"><path d="M3 9l9-7 9 7v11a2 2 0 01-2 2H5a2 2 0 01-2-2z"/><polyline points="9 22 9 12 15 12 15 22"/></svg>
              Business Profile
            </div>
            <div class="review-rows">
              <div class="review-row"><span class="review-key">Business</span><span class="review-val">{formData.business_name}</span></div>
              <div class="review-row"><span class="review-key">HQ Address</span><span class="review-val">{formData.hq_address}</span></div>
              <div class="review-row"><span class="review-key">HQ State</span><span class="review-val">{formData.hq_state || '—'}</span></div>
              <div class="review-row"><span class="review-key">HQ City</span><span class="review-val">{formData.hq_city}</span></div>
              <div class="review-row"><span class="review-key">HQ Country</span><span class="review-val">{formData.hq_country}</span></div>
              <div class="review-row"><span class="review-key">HQ Map pin</span><span class="review-val">{formData.hq_latitude?.toFixed(7)}, {formData.hq_longitude?.toFixed(7)}</span></div>
              <div class="review-row"><span class="review-key">Timezone</span><span class="review-val">{formData.hq_timezone}</span></div>
              <div class="review-row"><span class="review-key">Base Currency</span><span class="review-val">{formData.base_currency}</span></div>
            </div>
          </div>
          <div class="review-section">
            <div class="review-section-head">
              <svg width="14" height="14" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2"><path d="M20 10c0 4.418-3.582 8-8 8s-8-3.582-8-8 3.582-8 8-8 8 3.582 8 8z"/><path d="M12 18v4"/><path d="M8 22h8"/></svg>
              Branch Profile
            </div>
            <div class="review-rows">
              <div class="review-row"><span class="review-key">Branch</span><span class="review-val">{formData.branch_name}</span></div>
              <div class="review-row"><span class="review-key">Same as business</span><span class="review-val">{formData.branch_same_as_business ? 'Yes' : 'No'}</span></div>
              <div class="review-row"><span class="review-key">Address</span><span class="review-val">{formData.branch_address}</span></div>
              <div class="review-row"><span class="review-key">State</span><span class="review-val">{formData.branch_state || '—'}</span></div>
              <div class="review-row"><span class="review-key">City</span><span class="review-val">{formData.branch_city}</span></div>
              <div class="review-row"><span class="review-key">Country</span><span class="review-val">{formData.branch_country}</span></div>
              <div class="review-row"><span class="review-key">Map pin</span><span class="review-val">{formData.branch_latitude?.toFixed(7)}, {formData.branch_longitude?.toFixed(7)}</span></div>
              <div class="review-row"><span class="review-key">Timezone</span><span class="review-val">{formData.branch_timezone}</span></div>
              {#if formData.branch_phone.trim()}
                <div class="review-row"><span class="review-key">Branch phone</span><span class="review-val">{formData.branch_phone}</span></div>
              {/if}
              {#if formData.branch_email.trim()}
                <div class="review-row"><span class="review-key">Branch email</span><span class="review-val">{formData.branch_email}</span></div>
              {/if}
              <div class="review-row">
                <span class="review-key">Portal URL</span>
                <span class="review-val review-url">{formData.subdomain}.digidining.com</span>
              </div>
            </div>
          </div>

          <!-- Plan section -->
          <div class="review-section review-section-plan">
            <div class="review-section-head">
              <svg width="14" height="14" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2"><path d="M12 2l3.09 6.26L22 9.27l-5 4.87 1.18 6.88L12 17.77l-6.18 3.25L7 14.14 2 9.27l6.91-1.01L12 2z"/></svg>
              Subscription
            </div>
            {#if billingEnabled}
            <div class="review-rows">
              <div class="review-row">
                <span class="review-key">Plan</span>
                <span class="review-val">{selectedPlan?.name ?? '—'}</span>
              </div>
              <div class="review-row">
                <span class="review-key">Trial</span>
                <span class="review-val">{selectedPlan?.trial_days ?? 14}-day free trial</span>
              </div>
              <div class="review-row">
                <span class="review-key">Billing</span>
                <span class="review-val">{billingCycle === 'yearly' ? 'Yearly' : 'Monthly'}</span>
              </div>
            </div>
            <div class="review-total">
              <span class="review-total-label">Total after trial</span>
              <span class="review-total-amount">
                ${selectedPlanPrice.toFixed(2)}<span class="review-total-period">/{billingCycle === 'yearly' ? 'yr' : 'mo'}</span>
              </span>
            </div>
            <div class="review-payment-verified">
              <svg width="13" height="13" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2.5"><polyline points="20 6 9 17 4 12"/></svg>
              Payment method verified
            </div>
            {:else}
            <div class="review-rows">
              <div class="review-row">
                <span class="review-key">Access</span>
                <span class="review-val">Full access during beta</span>
              </div>
              <div class="review-row">
                <span class="review-key">Billing</span>
                <span class="review-val">No payment required</span>
              </div>
            </div>
            {/if}
          </div>
        </div>

        {#if submitError}
          <div class="alert-error" in:fly={{ y: 5 }}>{submitError}</div>
        {/if}

        <!-- Terms -->
        <label class="terms-row">
          <input type="checkbox" bind:checked={agreeToTerms} class="terms-check" />
          <span class="terms-text">
            I agree to the <a href="/terms-of-service" target="_blank" rel="noopener noreferrer" class="form-link">Terms of Service</a> and
            <a href="/privacy-policy" target="_blank" rel="noopener noreferrer" class="form-link">Privacy Policy</a>.
          </span>
        </label>

        <button on:click={handleSubmit} disabled={!canSubmit} class="btn-primary btn-launch" class:btn-ready={canSubmit}>
          {#if isSubmitting}
            <Spinner size="5" color="primary" class="text-white" /> Launching account…
          {:else}
            Confirm & Launch
            <svg width="16" height="16" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2.5"><line x1="5" y1="12" x2="19" y2="12"/><polyline points="12 5 19 12 12 19"/></svg>
          {/if}
        </button>
      </div>

    <!-- ─────────────── STEP 8: Success ───────────────────────── -->
    {:else if currentStep === 8}
      <div class="success-shell" in:fade={{ duration: 600 }}>

        <!-- Animated checkmark -->
        <div class="check-wrap">
          <!-- Particle burst -->
          <div class="particles" aria-hidden="true">
            {#each {length: 12} as _, i}
              <div class="particle" style="--i:{i}; --c:{['#E34234','#2E5A47','#F0EEE9','#C9B99A','#1a1a1a','#2563eb'][i % 6]}"></div>
            {/each}
          </div>
          <svg class="check-svg" viewBox="0 0 100 100" fill="none">
            <circle class="check-ring" cx="50" cy="50" r="44" stroke="#E34234" stroke-width="5" stroke-linecap="round"/>
            <polyline class="check-mark" points="28,52 44,66 72,33" stroke="#E34234" stroke-width="5.5" stroke-linecap="round" stroke-linejoin="round"/>
          </svg>
        </div>

        <!-- Text -->
        <div class="success-text" in:fly={{ y: 20, delay: 700, duration: 500, easing: cubicOut }}>
          <h1 class="success-title">You're all set.</h1>
          <p class="success-sub">
            We sent an activation link to<br>
            <strong>{formData.email}</strong>
          </p>
        </div>

        <!-- Checklist -->
        <div class="success-checklist">
          {#each [
            { title: 'Account created',              sub: formData.full_name },
            { title: 'First branch configured',      sub: `${formData.branch_name} · ${formData.branch_city}` },
            { title: `${selectedPlan?.trial_days ?? 14}-day trial started`, sub: `${selectedPlan?.name ?? ''} plan activated` },
            { title: 'Activation email sent',        sub: formData.email },
          ] as item, i}
            <div class="success-item" in:fly={{ x: -20, delay: 900 + i * 120, duration: 450, easing: cubicOut }}>
              <div class="success-dot"></div>
              <div class="success-item-body">
                <span class="success-item-title">{item.title}</span>
                <span class="success-item-sub">{item.sub}</span>
              </div>
            </div>
          {/each}
        </div>

        <!-- CTA -->
        <div in:fly={{ y: 16, delay: 1400, duration: 400, easing: cubicOut }}>
          <a href="/login" class="btn-primary btn-ready btn-wide">
            Go to Dashboard →
          </a>
          <p class="success-note">Check your spam folder if you don't see the email within a few minutes.</p>
        </div>
      </div>
    {/if}

  </main>
  {/if}
</div>

<style>
  /* ── Shell ─────────────────────────────────────────────────── */
  .shell {
    position: fixed;
    inset: 0;
    background: #F0EEE9;
    display: flex;
    flex-direction: column;
    overflow-x: hidden;
    overflow-y: auto;
    font-family: inherit;
    color: #1a1a1a;
  }

  /* ── Back button ────────────────────────────────────────────── */
  .nav-corner {
    position: fixed;
    top: 24px;
    left: 24px;
    z-index: 60;
  }
  .back-btn {
    display: flex;
    align-items: center;
    gap: 8px;
    padding: 8px 16px 8px 10px;
    border-radius: 999px;
    background: rgba(255,255,255,0.7);
    backdrop-filter: blur(12px);
    border: 1px solid rgba(26,26,26,0.07);
    cursor: pointer;
    font-size: 11px;
    font-weight: 800;
    text-transform: uppercase;
    letter-spacing: 0.12em;
    color: rgba(26,26,26,0.55);
    transition: background 0.2s, color 0.2s;
  }
  .back-btn:hover { background: #fff; color: #1a1a1a; }
  .back-icon {
    width: 28px;
    height: 28px;
    border-radius: 999px;
    background: #fff;
    box-shadow: 0 1px 4px rgba(0,0,0,0.1);
    display: flex;
    align-items: center;
    justify-content: center;
    color: #1a1a1a;
    flex-shrink: 0;
  }
  .back-label { color: inherit; }

  /* ── Progress ───────────────────────────────────────────────── */
  .progress-rail {
    position: fixed;
    top: 0;
    left: 0;
    right: 0;
    display: flex;
    gap: 3px;
    padding: 0 3px;
    z-index: 50;
  }
  .progress-seg {
    flex: 1;
    height: 3px;
    border-radius: 0 0 4px 4px;
    background: rgba(26,26,26,0.08);
    transition: background 0.5s;
  }
  .progress-seg.active  { background: rgba(227,66,52,0.5); }
  .progress-seg.done    { background: #E34234; }
  .step-label {
    position: fixed;
    top: 18px;
    right: 24px;
    font-size: 11px;
    font-weight: 800;
    text-transform: uppercase;
    letter-spacing: 0.1em;
    color: rgba(26,26,26,0.35);
    z-index: 50;
  }

  /* ── Main area ──────────────────────────────────────────────── */
  .main {
    flex: 1;
    display: flex;
    flex-direction: column;
    align-items: center;
    justify-content: center;
    gap: 28px;
    padding: 80px 24px 40px;
    width: 100%;
    box-sizing: border-box;
  }
  .register-brand {
    display: flex;
    justify-content: center;
    flex-shrink: 0;
  }
  :global(.register-brand-logo) {
    height: 40px;
    width: auto;
    max-width: min(240px, 70vw);
    object-fit: contain;
  }
  .main-wide {
    align-items: flex-start;
    padding-top: 90px;
  }

  /* ── Form shell (narrow steps) ──────────────────────────────── */
  .form-shell {
    width: 100%;
    max-width: 440px;
    display: flex;
    flex-direction: column;
    gap: 36px;
  }

  /* ── Typography ─────────────────────────────────────────────── */
  .eyebrow {
    display: block;
    font-size: 10px;
    font-weight: 900;
    text-transform: uppercase;
    letter-spacing: 0.25em;
    color: #E34234;
    margin-bottom: 10px;
  }
  .display-title {
    font-size: clamp(36px, 6vw, 52px);
    font-weight: 900;
    letter-spacing: -0.04em;
    line-height: 1.05;
    margin: 0 0 12px;
    color: #1a1a1a;
  }
  .display-sub {
    font-size: 15px;
    color: rgba(26,26,26,0.5);
    font-weight: 500;
    margin: 0;
    line-height: 1.5;
  }
  .form-header { margin: 0; }
  .form-foot { font-size: 13px; color: rgba(26,26,26,0.45); text-align: center; font-weight: 500; margin: 0; }
  .form-link { color: #E34234; font-weight: 800; text-decoration: none; }
  .form-link:hover { text-decoration: underline; }

  /* ── Fields ─────────────────────────────────────────────────── */
  .fields { display: flex; flex-direction: column; gap: 24px; }
  .field-line { position: relative; }
  .field-line-map { position: relative; }
  .field-line-select {
    display: flex;
    flex-direction: column;
    gap: 8px;
  }
  .field-line-select.field-loading {
    position: relative;
  }
  .field-line-select.field-loading :global(.line-input) {
    background-image:
      linear-gradient(90deg, rgba(240,238,233,0.55) 25%, rgba(240,238,233,0.12) 50%, rgba(240,238,233,0.55) 75%),
      url("data:image/svg+xml,%3Csvg xmlns='http://www.w3.org/2000/svg' width='12' height='12' viewBox='0 0 24 24' fill='none' stroke='%231a1a1a' stroke-width='3'%3E%3Cpath d='M6 9l6 6 6-6'/%3E%3C/svg%3E");
    background-size: 220% 100%, 12px 12px;
    background-position: 0 0, right 14px center;
    background-repeat: no-repeat;
    animation: field-loading-wave 1s linear infinite;
  }
  @keyframes field-loading-wave {
    to {
      background-position: -220% 0, right 14px center;
    }
  }
  .inline-check {
    display: flex;
    align-items: center;
    gap: 10px;
    font-size: 12px;
    font-weight: 700;
    color: rgba(26,26,26,0.68);
  }
  .select-label {
    font-size: 10px;
    font-weight: 900;
    text-transform: uppercase;
    letter-spacing: 0.16em;
    color: #E34234;
  }
  .field-mode-badge {
    display: inline-flex;
    align-self: flex-start;
    margin-top: -2px;
    margin-bottom: 2px;
    padding: 2px 8px;
    border-radius: 999px;
    background: rgba(26,26,26,0.08);
    color: rgba(26,26,26,0.55);
    font-size: 9px;
    font-weight: 900;
    text-transform: uppercase;
    letter-spacing: 0.08em;
  }
  .field-line-select :global(.line-input) {
    min-height: 54px;
    border: 1.5px solid rgba(26,26,26,0.12);
    border-radius: 14px;
    padding: 14px 42px 14px 14px;
    font-size: 15px;
    font-weight: 700;
    background-color: #fff;
    transition: border-color 0.2s, box-shadow 0.2s, background-color 0.2s;
  }
  .field-line-select :global(.line-input:hover) {
    border-color: rgba(26,26,26,0.22);
  }
  .field-line-select :global(.line-input:focus) {
    border-color: #E34234;
    box-shadow: 0 0 0 3px rgba(227,66,52,0.12);
    background-color: #fffaf8;
  }
  :global(.line-select) {
    cursor: pointer;
    appearance: none;
    background-image: url("data:image/svg+xml,%3Csvg xmlns='http://www.w3.org/2000/svg' width='12' height='12' viewBox='0 0 24 24' fill='none' stroke='%231a1a1a' stroke-width='3'%3E%3Cpath d='M6 9l6 6 6-6'/%3E%3C/svg%3E");
    background-repeat: no-repeat;
    background-position: right 14px center;
    padding-right: 38px;
    padding-top: 14px;
  }
  .line-input {
    display: block;
    width: 100%;
    padding: 18px 0 10px;
    font-size: 18px;
    font-weight: 600;
    color: #1a1a1a;
    background: transparent;
    border: none;
    border-bottom: 2px solid rgba(26,26,26,0.12);
    outline: none;
    transition: border-color 0.2s;
    font-family: inherit;
    box-sizing: border-box;
  }
  .line-input:focus { border-color: #E34234; }
  .line-input.line-verified { border-color: #16a34a; color: #15803d; }
  .line-input.line-error { border-color: #E34234; }
  .line-label {
    position: absolute;
    top: 18px;
    left: 0;
    font-size: 12px;
    font-weight: 700;
    text-transform: uppercase;
    letter-spacing: 0.15em;
    color: rgba(26,26,26,0.35);
    pointer-events: none;
    transition: all 0.2s;
  }
  .line-input:focus ~ .line-label,
  .line-input:not(:placeholder-shown) ~ .line-label {
    top: 2px;
    font-size: 9px;
    letter-spacing: 0.2em;
    color: #E34234;
  }
  .line-input.line-verified ~ .line-label { color: #16a34a; }
  .label-verified { color: #16a34a !important; }

  .field-err { font-size: 11px; font-weight: 700; color: #E34234; margin: 4px 0 0; }
  .field-hint { font-size: 11px; color: rgba(26,26,26,0.4); margin: 4px 0 0; font-weight: 500; }
  .field-hint--invite { color: rgba(26,26,26,0.55); max-width: 28rem; }
  .line-input.line-invite-locked {
    cursor: not-allowed;
    background: rgba(26,26,26,0.03);
    border-bottom-style: dashed;
  }

  .wl-select-block {
    margin-bottom: 0.5rem;
  }
  .wl-select-label {
    display: block;
    font-size: 12px;
    font-weight: 700;
    text-transform: uppercase;
    letter-spacing: 0.15em;
    color: rgba(26,26,26,0.35);
    margin-bottom: 8px;
  }
  .wl-select {
    display: block;
    width: 100%;
    padding: 14px 16px;
    font-size: 16px;
    font-weight: 600;
    color: #1a1a1a;
    background: rgba(255,255,255,0.6);
    border: 2px solid rgba(26,26,26,0.12);
    border-radius: 10px;
    outline: none;
    font-family: inherit;
    box-sizing: border-box;
  }
  .wl-select:focus {
    border-color: #E34234;
  }

  .inline-action {
    position: absolute;
    right: 0;
    bottom: 10px;
    padding: 6px 14px;
    background: #E34234;
    color: #fff;
    border: none;
    border-radius: 999px;
    font-size: 11px;
    font-weight: 900;
    text-transform: uppercase;
    letter-spacing: 0.1em;
    cursor: pointer;
    font-family: inherit;
    transition: opacity 0.2s;
  }
  .inline-action:disabled { opacity: 0.5; cursor: not-allowed; }

  .verified-badge {
    position: absolute;
    right: 0;
    bottom: 12px;
    display: flex;
    align-items: center;
    gap: 4px;
    font-size: 10px;
    font-weight: 900;
    text-transform: uppercase;
    letter-spacing: 0.15em;
    color: #16a34a;
  }

  /* OTP block */
  .otp-block { display: flex; flex-direction: column; gap: 14px; }
  .otp-header { display: flex; flex-direction: column; gap: 8px; }
  .otp-hint { font-size: 12px; color: rgba(26,26,26,0.5); font-weight: 500; margin: 0; }

  .otp-attempts-bar {
    display: flex;
    align-items: center;
    gap: 6px;
  }
  .otp-attempts-label {
    font-size: 10px;
    font-weight: 800;
    text-transform: uppercase;
    letter-spacing: 0.12em;
    color: rgba(26,26,26,0.4);
  }
  .otp-attempt-dot {
    width: 8px;
    height: 8px;
    border-radius: 50%;
    background: #E34234;
    transition: background 0.3s, transform 0.2s;
  }
  .otp-attempt-dot.used {
    background: rgba(26,26,26,0.1);
    transform: scale(0.85);
  }

  .otp-digits {
    display: flex;
    gap: 8px;
    justify-content: center;
  }
  .otp-digits-shake { animation: otp-shake 0.45s ease; }
  .otp-digits-loading { opacity: 0.6; pointer-events: none; }
  @keyframes otp-shake {
    0%, 100% { transform: translateX(0); }
    15%       { transform: translateX(-7px); }
    35%       { transform: translateX(7px); }
    55%       { transform: translateX(-4px); }
    75%       { transform: translateX(4px); }
  }

  .otp-digit {
    width: 48px;
    height: 58px;
    text-align: center;
    font-size: 24px;
    font-weight: 900;
    font-family: monospace;
    background: #fff;
    border: 2px solid rgba(26,26,26,0.12);
    border-radius: 14px;
    color: #1a1a1a;
    outline: none;
    transition: border-color 0.18s, box-shadow 0.18s, background 0.15s;
    caret-color: transparent;
    box-sizing: border-box;
    flex-shrink: 0;
  }
  .otp-digit:focus {
    border-color: #E34234;
    box-shadow: 0 0 0 3px rgba(227,66,52,0.13);
    background: #fffaf8;
  }
  .otp-digit.otp-digit-filled {
    border-color: rgba(227,66,52,0.5);
    background: rgba(227,66,52,0.04);
  }
  .otp-digit:disabled {
    opacity: 0.55;
    cursor: not-allowed;
  }

  .otp-verifying {
    display: flex;
    align-items: center;
    justify-content: center;
    gap: 8px;
    font-size: 12px;
    font-weight: 700;
    color: rgba(26,26,26,0.4);
    text-transform: uppercase;
    letter-spacing: 0.1em;
  }

  .otp-locked {
    display: flex;
    flex-direction: column;
    align-items: center;
    gap: 6px;
    padding: 20px;
    background: rgba(227,66,52,0.05);
    border: 1.5px solid rgba(227,66,52,0.18);
    border-radius: 14px;
    color: #E34234;
    text-align: center;
  }
  .otp-locked-title {
    font-size: 13px;
    font-weight: 800;
    margin: 0;
    color: #E34234;
  }
  .otp-locked-sub {
    font-size: 12px;
    font-weight: 500;
    color: rgba(26,26,26,0.45);
    margin: 0;
  }
  .otp-error-msg { margin-top: -4px; }

  .otp-meta {
    display: flex;
    align-items: center;
    justify-content: space-between;
    font-size: 12px;
    font-weight: 600;
    flex-wrap: wrap;
    gap: 4px;
  }
  .otp-meta-right { margin-left: auto; }
  .text-ok { color: #16a34a; }
  .text-muted { color: rgba(26,26,26,0.35); }
  .text-link {
    color: #E34234;
    font-weight: 700;
    background: none;
    border: none;
    cursor: pointer;
    font-size: inherit;
    padding: 0;
    display: inline-flex;
    align-items: center;
    gap: 4px;
  }
  .text-link:hover { text-decoration: underline; }
  .text-link:disabled { opacity: 0.45; cursor: not-allowed; text-decoration: none; }

  /* ── Buttons ─────────────────────────────────────────────────── */
  .btn-primary {
    width: 100%;
    padding: 17px 24px;
    border-radius: 16px;
    font-size: 14px;
    font-weight: 900;
    text-transform: uppercase;
    letter-spacing: 0.12em;
    border: none;
    cursor: not-allowed;
    font-family: inherit;
    background: rgba(26,26,26,0.07);
    color: rgba(26,26,26,0.25);
    transition: all 0.3s;
    display: flex;
    align-items: center;
    justify-content: center;
    gap: 8px;
    text-decoration: none;
    min-height: 54px;
  }
  .btn-primary.btn-ready {
    background: #E34234;
    color: #F0EEE9;
    cursor: pointer;
    box-shadow: 0 8px 30px rgba(227,66,52,0.3);
  }
  .btn-primary.btn-ready:hover { background: #cf3a2e; transform: translateY(-1px); }
  .btn-primary.btn-dark.btn-ready {
    background: #1a1a1a;
    box-shadow: 0 8px 30px rgba(0,0,0,0.2);
  }
  .btn-primary.btn-dark.btn-ready:hover { background: #2d2d2d; }
  .btn-primary.btn-launch.btn-ready { font-size: 15px; padding: 20px 28px; border-radius: 18px; }
  .btn-wide { max-width: 340px; margin: 0 auto; }
  .btn-arrow { font-size: 18px; }

  /* ── Subdomain card ─────────────────────────────────────────── */
  .subdomain-card {
    background: #fff;
    border: 1.5px solid rgba(26,26,26,0.08);
    border-radius: 18px;
    padding: 20px;
    display: flex;
    flex-direction: column;
    gap: 10px;
  }
  .subdomain-eyebrow { font-size: 10px; font-weight: 900; text-transform: uppercase; letter-spacing: 0.2em; color: #E34234; margin: 0; }
  .subdomain-row { display: flex; align-items: baseline; gap: 4px; }
  .subdomain-input {
    flex: 0 1 auto;
    min-width: 80px;
    max-width: 200px;
    background: transparent;
    border: none;
    border-bottom: 2px solid rgba(227,66,52,0.3);
    outline: none;
    font-size: 20px;
    font-weight: 900;
    color: #E34234;
    padding: 4px 0;
    text-align: left;
    font-family: inherit;
  }
  .subdomain-input:focus { border-color: #E34234; }
  .subdomain-suffix { font-size: 15px; color: rgba(26,26,26,0.3); font-weight: 500; white-space: nowrap; }
  .subdomain-status { font-size: 12px; font-weight: 700; min-height: 18px; display: flex; align-items: center; gap: 5px; }
  .status-ok { color: #16a34a; display: flex; align-items: center; gap: 4px; }
  .status-err { color: #E34234; }
  .status-warn { color: #d97706; }
  .status-checking { color: rgba(26,26,26,0.4); display: flex; align-items: center; gap: 5px; }
  .spin-icon { animation: spin 0.8s linear infinite; }
  @keyframes spin { to { transform: rotate(360deg); } }

  /* ── Plan Selection ─────────────────────────────────────────── */
  .plan-shell {
    width: 100%;
    max-width: 1120px;
    display: flex;
    flex-direction: column;
    gap: 40px;
  }
  .plan-header { text-align: center; display: flex; flex-direction: column; align-items: center; gap: 0; }
  .plan-header .eyebrow { margin-bottom: 8px; }
  .plan-header .display-title { margin-bottom: 8px; }
  .plan-header .display-sub { margin-bottom: 24px; }

  .billing-toggle {
    display: inline-flex;
    align-items: center;
    background: #fff;
    border: 1.5px solid rgba(26,26,26,0.1);
    border-radius: 999px;
    padding: 5px;
    gap: 2px;
  }
  .toggle-opt {
    padding: 8px 20px;
    border-radius: 999px;
    font-size: 12px;
    font-weight: 800;
    text-transform: uppercase;
    letter-spacing: 0.1em;
    border: none;
    cursor: pointer;
    font-family: inherit;
    background: transparent;
    color: rgba(26,26,26,0.45);
    transition: all 0.2s;
    display: flex;
    align-items: center;
    gap: 6px;
  }
  .toggle-opt.toggle-active { background: #1a1a1a; color: #fff; }
  .toggle-save {
    background: #E34234;
    color: #fff;
    font-size: 9px;
    font-weight: 900;
    padding: 2px 7px;
    border-radius: 999px;
    letter-spacing: 0.08em;
  }

  .plans-grid {
    display: grid;
    grid-template-columns: repeat(auto-fit, minmax(240px, 1fr));
    gap: 16px;
  }

  .plan-card {
    position: relative;
    background: #fff;
    border: 2px solid rgba(26,26,26,0.07);
    border-radius: 22px;
    padding: 28px 24px;
    text-align: left;
    cursor: pointer;
    transition: all 0.25s cubic-bezier(0.34,1.56,0.64,1);
    display: flex;
    flex-direction: column;
    gap: 20px;
    min-height: 380px;
  }
  .plan-card:hover:not(.plan-selected) {
    border-color: rgba(26,26,26,0.15);
    transform: translateY(-3px);
    box-shadow: 0 12px 40px rgba(0,0,0,0.08);
  }
  .plan-card.plan-featured {
    background: #1a1a1a;
    border-color: #1a1a1a;
    color: #fff;
  }
  .plan-card.plan-selected {
    border-color: #E34234;
    box-shadow: 0 0 0 4px rgba(227,66,52,0.1), 0 16px 50px rgba(227,66,52,0.15);
    transform: translateY(-4px);
  }
  .plan-card.plan-featured.plan-selected {
    border-color: #E34234;
  }

  .plan-badge {
    position: absolute;
    top: -12px;
    left: 50%;
    transform: translateX(-50%);
    background: #E34234;
    color: #fff;
    font-size: 10px;
    font-weight: 900;
    text-transform: uppercase;
    letter-spacing: 0.12em;
    padding: 5px 14px;
    border-radius: 999px;
    white-space: nowrap;
  }

  .plan-top { display: flex; flex-direction: column; gap: 6px; }
  .plan-name-row { display: flex; align-items: center; justify-content: space-between; }
  .plan-name { font-size: 12px; font-weight: 900; text-transform: uppercase; letter-spacing: 0.15em; opacity: 0.6; }
  .plan-featured .plan-name { opacity: 0.7; color: #fff; }
  .plan-check {
    width: 22px;
    height: 22px;
    border-radius: 999px;
    background: #E34234;
    display: flex;
    align-items: center;
    justify-content: center;
    color: #fff;
    flex-shrink: 0;
  }

  .plan-price-row { display: flex; align-items: baseline; gap: 2px; }
  .plan-currency { font-size: 20px; font-weight: 900; line-height: 1; color: #1a1a1a; }
  .plan-featured .plan-currency { color: #fff; }
  .plan-amount { font-size: 44px; font-weight: 900; line-height: 1; letter-spacing: -0.03em; color: #1a1a1a; }
  .plan-featured .plan-amount { color: #fff; }
  .plan-period { font-size: 14px; font-weight: 500; color: rgba(26,26,26,0.4); margin-left: 2px; }
  .plan-featured .plan-period { color: rgba(255,255,255,0.45); }

  .plan-saving { font-size: 11px; font-weight: 600; color: #16a34a; }
  .plan-featured .plan-saving { color: #86efac; }

  .plan-trial {
    display: flex;
    align-items: center;
    gap: 5px;
    font-size: 11px;
    font-weight: 700;
    color: rgba(26,26,26,0.4);
    margin-top: 2px;
  }
  .plan-featured .plan-trial { color: rgba(255,255,255,0.45); }

  .plan-divider {
    height: 1px;
    background: rgba(26,26,26,0.08);
  }
  .plan-featured .plan-divider { background: rgba(255,255,255,0.12); }

  .plan-features { list-style: none; padding: 0; margin: 0; display: flex; flex-direction: column; gap: 9px; flex: 1; }
  .plan-feat {
    display: flex;
    align-items: flex-start;
    gap: 8px;
    font-size: 13px;
    font-weight: 600;
    color: rgba(26,26,26,0.75);
    line-height: 1.4;
  }
  .plan-featured .plan-feat { color: rgba(255,255,255,0.75); }
  .feat-check { color: #E34234; font-weight: 900; flex-shrink: 0; font-size: 14px; }

  .plan-select-btn {
    margin-top: auto;
    padding: 12px;
    border-radius: 12px;
    font-size: 12px;
    font-weight: 900;
    text-transform: uppercase;
    letter-spacing: 0.1em;
    text-align: center;
    background: rgba(26,26,26,0.05);
    color: rgba(26,26,26,0.4);
    transition: all 0.2s;
  }
  .plan-featured .plan-select-btn { background: rgba(255,255,255,0.1); color: rgba(255,255,255,0.5); }
  .plan-select-active {
    background: #E34234 !important;
    color: #fff !important;
  }

  .plans-loading {
    display: grid;
    grid-template-columns: repeat(auto-fit, minmax(240px, 1fr));
    gap: 16px;
  }
  .plan-card-sk {
    height: 380px;
    border-radius: 22px;
    background: linear-gradient(90deg, rgba(26,26,26,0.05) 25%, rgba(26,26,26,0.02) 37%, rgba(26,26,26,0.05) 63%);
    background-size: 400% 100%;
    animation: shimmer 1.4s ease infinite;
  }
  @keyframes shimmer { 0% { background-position: 100% 0; } 100% { background-position: -100% 0; } }

  .plans-error { text-align: center; color: #E34234; font-weight: 700; font-size: 14px; }
  .plan-footer { display: flex; flex-direction: column; align-items: center; gap: 20px; }
  .plan-footer-note {
    display: flex;
    align-items: center;
    gap: 6px;
    font-size: 12px;
    color: rgba(26,26,26,0.4);
    font-weight: 600;
  }

  /* ── Payment step ───────────────────────────────────────────── */
  .order-summary {
    background: #1a1a1a;
    border-radius: 18px;
    padding: 18px 22px;
    display: flex;
    align-items: center;
    justify-content: space-between;
    gap: 16px;
  }
  .order-plan { display: flex; align-items: center; gap: 12px; }
  .order-plan-icon {
    width: 36px;
    height: 36px;
    border-radius: 10px;
    background: rgba(255,255,255,0.12);
    display: flex;
    align-items: center;
    justify-content: center;
    color: #E34234;
    flex-shrink: 0;
  }
  .order-plan-name { display: block; font-size: 13px; font-weight: 800; color: #fff; }
  .order-plan-cycle { display: block; font-size: 11px; font-weight: 600; color: rgba(255,255,255,0.4); text-transform: capitalize; }
  .order-price { display: flex; align-items: baseline; gap: 2px; }
  .order-amount { font-size: 24px; font-weight: 900; color: #fff; letter-spacing: -0.02em; }
  .order-period { font-size: 12px; color: rgba(255,255,255,0.4); font-weight: 600; }

  .stripe-wrap {
    background: #fff;
    border: 1.5px solid rgba(26,26,26,0.08);
    border-radius: 18px;
    padding: 20px;
    min-height: 60px;
  }
  .stripe-loading {
    display: flex;
    align-items: center;
    gap: 10px;
    font-size: 13px;
    color: rgba(26,26,26,0.5);
    font-weight: 600;
    padding: 8px 0;
  }

  .payment-done {
    background: #f0fdf4;
    border: 1.5px solid #bbf7d0;
    border-radius: 16px;
    padding: 16px 20px;
    display: flex;
    align-items: center;
    gap: 14px;
  }
  .payment-done-icon {
    width: 40px;
    height: 40px;
    border-radius: 999px;
    background: #16a34a;
    display: flex;
    align-items: center;
    justify-content: center;
    color: #fff;
    flex-shrink: 0;
  }
  .payment-done-title { font-size: 14px; font-weight: 800; color: #15803d; margin: 0 0 2px; }
  .payment-done-sub { font-size: 12px; color: #4ade80; font-weight: 500; margin: 0; }

  .alert-error {
    background: #fef2f2;
    border: 1px solid #fecaca;
    color: #dc2626;
    border-radius: 14px;
    padding: 14px 18px;
    font-size: 13px;
    font-weight: 700;
  }

  /* ── Review step ────────────────────────────────────────────── */
  .review-sections { display: flex; flex-direction: column; gap: 12px; }
  .review-section {
    background: #fff;
    border: 1.5px solid rgba(26,26,26,0.07);
    border-radius: 18px;
    padding: 20px;
    display: flex;
    flex-direction: column;
    gap: 14px;
  }
  .review-section-plan { background: #1a1a1a; border-color: #1a1a1a; }
  .review-section-head {
    display: flex;
    align-items: center;
    gap: 8px;
    font-size: 10px;
    font-weight: 900;
    text-transform: uppercase;
    letter-spacing: 0.18em;
    color: rgba(26,26,26,0.4);
  }
  .review-section-plan .review-section-head { color: rgba(255,255,255,0.4); }
  .review-rows { display: flex; flex-direction: column; gap: 10px; }
  .review-row {
    display: flex;
    align-items: center;
    justify-content: space-between;
    gap: 16px;
  }
  .review-key { font-size: 11px; font-weight: 700; text-transform: uppercase; letter-spacing: 0.1em; color: rgba(26,26,26,0.35); flex-shrink: 0; }
  .review-section-plan .review-key { color: rgba(255,255,255,0.35); }
  .review-val { font-size: 13px; font-weight: 700; color: #1a1a1a; text-align: right; overflow: hidden; text-overflow: ellipsis; max-width: 60%; }
  .review-section-plan .review-val { color: rgba(255,255,255,0.85); }
  .review-url { color: #E34234 !important; font-size: 12px; }
  .review-total {
    padding-top: 14px;
    border-top: 1px solid rgba(255,255,255,0.1);
    display: flex;
    align-items: center;
    justify-content: space-between;
  }
  .review-total-label { font-size: 11px; font-weight: 700; text-transform: uppercase; letter-spacing: 0.1em; color: rgba(255,255,255,0.4); }
  .review-total-amount { font-size: 28px; font-weight: 900; color: #fff; letter-spacing: -0.02em; }
  .review-total-period { font-size: 13px; font-weight: 500; color: rgba(255,255,255,0.35); }
  .review-payment-verified {
    display: flex;
    align-items: center;
    gap: 6px;
    font-size: 11px;
    font-weight: 700;
    color: #4ade80;
  }

  .terms-row {
    display: flex;
    align-items: flex-start;
    gap: 10px;
    cursor: pointer;
  }
  .terms-check { margin-top: 2px; cursor: pointer; accent-color: #E34234; width: 16px; height: 16px; flex-shrink: 0; }
  .terms-text { font-size: 12px; color: rgba(26,26,26,0.55); font-weight: 500; line-height: 1.5; }

  /* ── Success screen ─────────────────────────────────────────── */
  .success-shell {
    width: 100%;
    max-width: 440px;
    display: flex;
    flex-direction: column;
    align-items: center;
    gap: 40px;
    text-align: center;
  }

  /* SVG checkmark */
  .check-wrap {
    position: relative;
    width: 110px;
    height: 110px;
    flex-shrink: 0;
  }
  .check-svg { width: 110px; height: 110px; }
  .check-ring {
    stroke-dasharray: 276;
    stroke-dashoffset: 276;
    animation: draw-ring 0.65s cubic-bezier(0.65, 0, 0.35, 1) 0.1s forwards;
    transform-origin: center;
    transform: rotate(-90deg);
  }
  .check-mark {
    fill: none;
    stroke-dasharray: 80;
    stroke-dashoffset: 80;
    animation: draw-check 0.45s cubic-bezier(0.65, 0, 0.35, 1) 0.7s forwards;
  }
  @keyframes draw-ring  { to { stroke-dashoffset: 0; } }
  @keyframes draw-check { to { stroke-dashoffset: 0; } }

  /* Particle burst */
  .particles {
    position: absolute;
    inset: 0;
    pointer-events: none;
  }
  .particle {
    position: absolute;
    top: 50%;
    left: 50%;
    width: 7px;
    height: 7px;
    border-radius: 2px;
    background: var(--c, #E34234);
    opacity: 0;
    animation: particle-fly 0.9s cubic-bezier(0.23, 1, 0.32, 1) calc(0.35s + var(--i) * 0.04s) forwards;
    transform: translate(-50%, -50%);
  }
  @keyframes particle-fly {
    0%   { opacity: 1; transform: translate(-50%, -50%) rotate(calc(var(--i) * 30deg)) translateY(0) scale(1); }
    100% { opacity: 0; transform: translate(-50%, -50%) rotate(calc(var(--i) * 30deg)) translateY(-75px) scale(0.4); }
  }

  .success-text { display: flex; flex-direction: column; gap: 10px; }
  .success-title {
    font-size: 48px;
    font-weight: 900;
    letter-spacing: -0.04em;
    color: #1a1a1a;
    margin: 0;
  }
  .success-sub {
    font-size: 15px;
    color: rgba(26,26,26,0.5);
    font-weight: 500;
    line-height: 1.6;
    margin: 0;
  }
  .success-sub strong { color: #1a1a1a; }

  .success-checklist {
    width: 100%;
    background: #fff;
    border: 1.5px solid rgba(26,26,26,0.07);
    border-radius: 22px;
    padding: 8px 0;
    display: flex;
    flex-direction: column;
  }
  .success-item {
    display: flex;
    align-items: center;
    gap: 14px;
    padding: 14px 22px;
    border-bottom: 1px solid rgba(26,26,26,0.05);
    text-align: left;
  }
  .success-item:last-child { border-bottom: none; }
  .success-dot {
    width: 8px;
    height: 8px;
    border-radius: 999px;
    background: #E34234;
    flex-shrink: 0;
  }
  .success-item-body { display: flex; flex-direction: column; gap: 2px; min-width: 0; }
  .success-item-title { font-size: 13px; font-weight: 800; color: #1a1a1a; }
  .success-item-sub { font-size: 11px; color: rgba(26,26,26,0.4); font-weight: 500; overflow: hidden; text-overflow: ellipsis; white-space: nowrap; }

  .success-note {
    font-size: 12px;
    color: rgba(26,26,26,0.35);
    font-weight: 500;
    margin: 12px 0 0;
    line-height: 1.5;
  }

  /* ── Responsive ─────────────────────────────────────────────── */
  @media (max-width: 700px) {
    .plans-grid { grid-template-columns: 1fr; }
    .plan-card { min-height: auto; }
    .display-title { font-size: 32px; }
    .success-title { font-size: 36px; }
    .main { padding: 72px 16px 28px; }
    .form-shell { max-width: 100%; gap: 28px; }
    .fields { gap: 18px; }
    .field-line-select :global(.line-input) {
      min-height: 52px;
      font-size: 14px;
      padding-right: 36px;
    }
    .subdomain-row {
      flex-direction: column;
      align-items: flex-start;
      gap: 6px;
    }
    .subdomain-input {
      width: 100%;
      max-width: 100%;
    }
    .subdomain-suffix { font-size: 13px; }
  }
  @media (max-width: 960px) {
    .plans-grid { grid-template-columns: repeat(2, 1fr); }
  }
</style>
