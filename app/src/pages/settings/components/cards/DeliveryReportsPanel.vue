<script setup>
/**
 * DeliveryReportsPanel.vue
 *
 * Delivery reports block of the connection card: the webhook endpoint through
 * which the Joinotify platform tells this site what happened to each message
 * (delivered, read, refused) and when a contact replies, which opens the
 * 24-hour window.
 *
 * The status is read on mount from `admin/cloud/webhook`, which also puts back
 * what drifted on the platform, so the settings bootstrap never waits on the
 * platform. The block offers what each state needs:
 * - active: send a test event and see at once whether it reached the site;
 * - disabled after repeated failures: reactivate;
 * - not registered: turn the reports on, or say why this address cannot get them;
 * - unavailable: try again.
 *
 * @since 2.8.1
 */
import { computed, inject, onMounted, ref } from 'vue';
import { __, sprintf, textDomain } from '../../../../utils/i18n';
import BaseButton from '../../../../components/base/BaseButton.vue';

const emit = defineEmits(['notify']);

const api = inject('joinotifyApi', null);

const webhook = ref(null);
const loading = ref(false);
const action = ref('');
const errorMessage = ref('');
const testResult = ref(null);

const state = computed(() => String(webhook.value?.state || ''));

const pill = computed(() => {
  switch (state.value) {
    case 'active':
      return { label: __('Active', textDomain), classes: 'bg-emerald-50 text-emerald-700 ring-emerald-200' };
    case 'disabled':
      return { label: __('Paused', textDomain), classes: 'bg-amber-50 text-amber-800 ring-amber-200' };
    case 'unavailable':
      return { label: __('Unavailable', textDomain), classes: 'bg-rose-50 text-rose-700 ring-rose-200' };
    case 'not_registered':
      return { label: __('Off', textDomain), classes: 'bg-slate-100 text-slate-600 ring-slate-200' };
    default:
      return null;
  }
});

/**
 * A date of the status as the viewer's locale writes it, empty when there is none.
 *
 * @since 2.8.1
 * @param {string} value ISO 8601 date.
 * @returns {string}
 */
function formatDate(value) {
  if (!value) {
    return '';
  }

  const date = new Date(value);

  return Number.isNaN(date.getTime()) ? '' : date.toLocaleString();
}

const lastReceived = computed(() => formatDate(webhook.value?.last_received_at));

const disabledText = computed(() => {
  const count = Number(webhook.value?.failure_count || 0);
  const when = formatDate(webhook.value?.disabled_at);

  if (count > 0 && when) {
    return sprintf(
      __('The platform stopped delivering to this site on %1$s, after %2$d failed deliveries in a row. Check that the address below answers, then turn the reports back on.', textDomain),
      when,
      count
    );
  }

  return __('The platform stopped delivering to this site after repeated failures. Check that the address below answers, then turn the reports back on.', textDomain);
});

const testText = computed(() => {
  if (!testResult.value) {
    return '';
  }

  if (testResult.value.status === 'delivered') {
    return sprintf(__('The test event reached this site in %d ms.', textDomain), Number(testResult.value.duration_ms || 0));
  }

  const status = Number(testResult.value.response_status || 0);
  const detail = String(testResult.value.error || '');

  if (status > 0) {
    return sprintf(__('The test event did not reach this site: it answered HTTP %1$d. %2$s', textDomain), status, detail).trim();
  }

  return sprintf(__('The test event did not reach this site. %s', textDomain), detail).trim();
});

/**
 * Read the status, putting back what drifted on the platform.
 *
 * @since 2.8.1
 * @param {boolean} [refresh] Ask the platform again instead of the five-minute cache.
 * @returns {Promise<void>}
 */
async function load(refresh = false) {
  if (!api) {
    return;
  }

  loading.value = true;
  errorMessage.value = '';

  try {
    const response = await api.get(`/admin/cloud/webhook${refresh ? '?refresh=true' : ''}`);

    if (response?.webhook) {
      webhook.value = response.webhook;
    }
  } catch (error) {
    errorMessage.value = error instanceof Error ? error.message : String(error);
  } finally {
    loading.value = false;
  }
}

/**
 * Run one of the actions of the block.
 *
 * @since 2.8.1
 * @param {'register'|'reactivate'|'test'} name Action to run.
 * @returns {Promise<void>}
 */
async function run(name) {
  if (!api || action.value) {
    return;
  }

  action.value = name;
  errorMessage.value = '';

  if (name === 'test') {
    testResult.value = null;
  }

  try {
    const response = await api.post('/admin/cloud/webhook', { action: name });

    if (response?.webhook) {
      webhook.value = response.webhook;
    }

    if (response?.status === 'error') {
      errorMessage.value = response.message || __('Could not update the delivery reports.', textDomain);
      return;
    }

    if (name === 'test') {
      testResult.value = response?.test || null;
      return;
    }

    emit('notify', response?.message || __('Delivery reports are on.', textDomain), 'success');
  } catch (error) {
    errorMessage.value = error instanceof Error ? error.message : String(error);
  } finally {
    action.value = '';
  }
}

onMounted(() => load());
</script>

<template>
  <section aria-labelledby="joinotify-delivery-reports-title">
    <div class="flex flex-wrap items-start justify-between gap-4">
      <div class="min-w-0 max-w-2xl">
        <div class="flex flex-wrap items-center gap-2">
          <h3 id="joinotify-delivery-reports-title" class="text-[14px] font-semibold text-slate-800">
            {{ __('Delivery reports', textDomain) }}
          </h3>
          <span
            v-if="pill"
            class="inline-flex items-center rounded-full px-2 py-0.5 text-[11px] font-semibold ring-1 ring-inset"
            :class="pill.classes"
          >{{ pill.label }}</span>
          <span
            v-else-if="loading"
            class="inline-flex h-3.5 w-3.5 animate-spin rounded-full border-2 border-slate-300 border-r-transparent"
            aria-hidden="true"
          />
        </div>
        <p class="mt-1 text-[13px] leading-5 text-slate-500">
          {{ __('Show in the history whether each message was delivered, read or refused, and know when a contact replies.', textDomain) }}
        </p>

        <div class="mt-3 space-y-1.5 text-[13px] leading-5" aria-live="polite">
          <template v-if="state === 'active'">
            <p class="text-slate-700">
              {{ lastReceived
                ? sprintf(__('Last event received on %s.', textDomain), lastReceived)
                : __('No event received yet. They arrive as messages are delivered and read.', textDomain) }}
            </p>
          </template>

          <p v-else-if="state === 'disabled'" class="text-amber-800">{{ disabledText }}</p>

          <template v-else-if="state === 'not_registered'">
            <p class="text-slate-700">
              {{ webhook?.message || __('Delivery reports are not set up for this site yet.', textDomain) }}
            </p>
            <p v-if="!webhook?.can_register" class="text-xs text-slate-500">
              {{ __('They turn on by themselves once the site is served from a public HTTPS address.', textDomain) }}
            </p>
          </template>

          <p v-else-if="state === 'unavailable'" class="text-rose-700">
            {{ webhook?.message || __('The Joinotify platform could not be reached.', textDomain) }}
          </p>

          <p v-if="state && state !== 'not_connected'" class="break-all text-xs text-slate-500">
            {{ __('Address:', textDomain) }} <code class="text-slate-600">{{ webhook?.url }}</code>
          </p>

          <p
            v-if="testText"
            class="rounded-[8px] px-3 py-2 text-[13px]"
            :class="testResult?.status === 'delivered' ? 'bg-emerald-50 text-emerald-800' : 'bg-rose-50 text-rose-700'"
            role="status"
          >
            {{ testText }}
          </p>

          <p v-if="errorMessage" class="text-rose-600" role="alert">{{ errorMessage }}</p>
        </div>
      </div>

      <div class="flex shrink-0 flex-wrap items-center gap-2">
        <BaseButton
          v-if="state === 'active'"
          :title="__('Send test', textDomain)"
          size="sm"
          variant="secondary"
          :loading="action === 'test'"
          :disabled="Boolean(action)"
          @click="run('test')"
        />
        <BaseButton
          v-if="state === 'disabled'"
          :title="__('Turn back on', textDomain)"
          size="sm"
          :loading="action === 'reactivate'"
          :disabled="Boolean(action)"
          @click="run('reactivate')"
        />
        <BaseButton
          v-if="state === 'not_registered' && webhook?.can_register"
          :title="__('Turn on delivery reports', textDomain)"
          size="sm"
          :loading="action === 'register'"
          :disabled="Boolean(action)"
          @click="run('register')"
        />
        <BaseButton
          v-if="state === 'unavailable'"
          :title="__('Try again', textDomain)"
          size="sm"
          variant="secondary"
          :loading="loading"
          :disabled="loading"
          @click="load(true)"
        />
      </div>
    </div>
  </section>
</template>
