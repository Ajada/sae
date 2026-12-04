<script setup>
import { computed, nextTick, onBeforeUnmount, ref, useId, watch } from 'vue'
import { PhWarningOctagon, PhQuestion } from '@phosphor-icons/vue'
import BaseButton from '@/shared/components/buttons/BaseButton.vue'
import BaseAlert from '@/shared/components/feedback/BaseAlert.vue'

/*
 * Diálogo de confirmação reutilizável (substitui window.confirm/prompt), compatível com light/dark.
 * - Motivo opcional (reasonLabel) com tamanho mínimo e contador;
 * - "irreversible": exige marcar a ciência antes de confirmar;
 * - loading/error controlados pelo chamador; Esc e "Cancelar" fecham (exceto durante o carregamento).
 * Emite confirm(reason) e cancel.
 */
const props = defineProps({
  open: { type: Boolean, default: false },
  title: { type: String, required: true },
  message: { type: String, default: '' },
  tone: { type: String, default: 'default' },              // default | danger
  confirmLabel: { type: String, default: 'Confirmar' },
  cancelLabel: { type: String, default: 'Cancelar' },
  reasonLabel: { type: String, default: '' },
  reasonPlaceholder: { type: String, default: '' },
  reasonMinLength: { type: Number, default: 0 },
  reasonMaxLength: { type: Number, default: 255 },
  irreversible: { type: Boolean, default: false },
  irreversibleText: { type: String, default: 'Entendo que esta operação não pode ser desfeita.' },
  loading: { type: Boolean, default: false },
  error: { type: String, default: '' },
})
const emit = defineEmits(['confirm', 'cancel'])

const uid = useId()
const titleId = `confirm-title-${uid}`
const descId = `confirm-desc-${uid}`
const reasonId = `confirm-reason-${uid}`
const panel = ref(null)
const reasonInput = ref(null)
const cancelButton = ref(null)
const reason = ref('')
const acknowledged = ref(false)
const touched = ref(false)
let opener = null
let previousOverflow = ''

const trimmed = computed(() => reason.value.trim())
const reasonError = computed(() => {
  if (!props.reasonLabel || !touched.value) return ''
  if (trimmed.value.length < props.reasonMinLength) return `Informe ao menos ${props.reasonMinLength} caracteres.`
  return ''
})
const canConfirm = computed(() => !props.loading
  && (!props.reasonLabel || trimmed.value.length >= props.reasonMinLength)
  && (!props.irreversible || acknowledged.value))

function cancel() { if (!props.loading) emit('cancel') }
function confirm() {
  touched.value = true
  if (canConfirm.value) emit('confirm', trimmed.value)
}

function onKeydown(event) {
  if (!props.open) return
  if (event.key === 'Escape') { event.stopPropagation(); event.preventDefault(); cancel(); return }
  if (event.key !== 'Tab' || !panel.value) return
  const items = [...panel.value.querySelectorAll('button:not([disabled]),textarea,input:not([disabled])')]
  if (!items.length) return
  const first = items[0]
  const last = items[items.length - 1]
  if (event.shiftKey && document.activeElement === first) { event.preventDefault(); last.focus() }
  else if (!event.shiftKey && document.activeElement === last) { event.preventDefault(); first.focus() }
}

watch(() => props.open, async (open) => {
  if (open) {
    reason.value = ''; acknowledged.value = false; touched.value = false
    opener = document.activeElement
    previousOverflow = document.body.style.overflow
    document.body.style.overflow = 'hidden'
    document.addEventListener('keydown', onKeydown, true)
    await nextTick()
    ;(reasonInput.value ?? cancelButton.value?.$el ?? panel.value)?.focus?.()
  } else {
    document.removeEventListener('keydown', onKeydown, true)
    document.body.style.overflow = previousOverflow
    opener?.focus?.()
    opener = null
  }
}, { immediate: true })

onBeforeUnmount(() => {
  document.removeEventListener('keydown', onKeydown, true)
  if (props.open) document.body.style.overflow = previousOverflow
})
</script>

<template>
  <Teleport to="body">
    <Transition name="confirm">
      <div v-if="open" class="confirm-root">
        <div class="confirm-backdrop" aria-hidden="true" @click="cancel" />
        <section ref="panel" class="confirm-panel" role="alertdialog" aria-modal="true" :aria-labelledby="titleId"
          :aria-describedby="message ? descId : undefined" tabindex="-1">
          <div class="flex items-start gap-3">
            <span class="confirm-icon" :class="tone === 'danger' ? 'danger' : ''" aria-hidden="true">
              <PhWarningOctagon v-if="tone === 'danger'" class="h-5 w-5" />
              <PhQuestion v-else class="h-5 w-5" />
            </span>
            <div class="min-w-0">
              <h2 :id="titleId" class="text-lg font-black text-app-text">{{ title }}</h2>
              <p v-if="message" :id="descId" class="mt-1 text-sm leading-6 text-app-muted">{{ message }}</p>
            </div>
          </div>

          <form class="mt-5 space-y-4" novalidate @submit.prevent="confirm">
            <BaseAlert v-if="error" type="danger" :message="error" />

            <div v-if="irreversible" class="rounded-xl border border-app-danger/30 bg-app-danger/10 p-3 text-sm text-app-danger">
              <p class="font-bold">Operação irreversível no S.A.E.</p>
              <slot name="irreversible-details" />
              <label class="mt-2 flex items-start gap-2 font-semibold">
                <input v-model="acknowledged" type="checkbox" class="mt-1 h-4 w-4 accent-[rgb(var(--color-danger))]" />
                <span>{{ irreversibleText }}</span>
              </label>
            </div>

            <div v-if="reasonLabel" class="space-y-1.5">
              <label :for="reasonId" class="block text-sm font-bold text-app-text">{{ reasonLabel }}</label>
              <textarea :id="reasonId" ref="reasonInput" v-model="reason" rows="3" :maxlength="reasonMaxLength"
                :placeholder="reasonPlaceholder" :aria-invalid="reasonError ? 'true' : undefined"
                :aria-describedby="reasonError ? `${reasonId}-error` : undefined"
                class="w-full resize-y rounded-xl border border-app-border-strong bg-app-surface-strong px-3 py-2 text-base text-app-text outline-none transition placeholder:text-app-muted/70 focus:border-app-primary focus:ring-4 focus:ring-app-primary/15 aria-[invalid=true]:border-app-danger sm:text-sm"
                @blur="touched = true" />
              <div class="flex justify-between gap-2 text-xs">
                <span :id="`${reasonId}-error`" class="text-app-danger">{{ reasonError }}</span>
                <span class="text-app-muted">{{ reason.length }}/{{ reasonMaxLength }}</span>
              </div>
            </div>

            <div class="flex flex-col-reverse gap-2 pt-1 sm:flex-row sm:justify-end">
              <BaseButton ref="cancelButton" variant="secondary" :disabled="loading" @click="cancel">{{ cancelLabel }}</BaseButton>
              <BaseButton type="submit" :variant="tone === 'danger' ? 'danger' : 'primary'" :loading="loading" :disabled="!canConfirm">
                {{ confirmLabel }}
              </BaseButton>
            </div>
          </form>
        </section>
      </div>
    </Transition>
  </Teleport>
</template>

<style scoped>
.confirm-root { position: fixed; inset: 0; z-index: 90; display: flex; align-items: center; justify-content: center; padding: 1rem; }
.confirm-backdrop { position: absolute; inset: 0; background: rgb(0 0 0 / 0.55); backdrop-filter: blur(2px); }
.confirm-panel {
  position: relative; width: min(100%, 30rem); max-height: calc(100dvh - 2rem); overflow-y: auto; outline: none;
  padding: 1.5rem; border: 1px solid rgb(var(--color-border)); border-radius: 1.25rem;
  background: rgb(var(--color-surface)); color: rgb(var(--color-text));
  box-shadow: 0 30px 80px rgb(var(--shadow-color) / 0.35);
}
.confirm-icon { display: inline-flex; flex-shrink: 0; align-items: center; justify-content: center; width: 2.5rem; height: 2.5rem;
  border-radius: .9rem; background: rgb(var(--color-primary-soft)); color: rgb(var(--color-primary)); }
.confirm-icon.danger { background: rgb(var(--color-danger) / .12); color: rgb(var(--color-danger)); }
.confirm-enter-active, .confirm-leave-active { transition: opacity .15s ease; }
.confirm-enter-active .confirm-panel, .confirm-leave-active .confirm-panel { transition: transform .18s ease-out; }
.confirm-enter-from, .confirm-leave-to { opacity: 0; }
.confirm-enter-from .confirm-panel, .confirm-leave-to .confirm-panel { transform: translateY(8px) scale(.98); }
</style>
