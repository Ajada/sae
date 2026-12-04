<script setup>
import { nextTick, onBeforeUnmount, ref, useId, watch } from 'vue'
import { PhX } from '@phosphor-icons/vue'
import { overlayStack } from '@/shared/composables/overlayStack'

/*
 * Drawer lateral do S.A.E (mesma API de antes: open/title/eyebrow/description, evento close, slots default/footer).
 * Acessibilidade: role=dialog, foco preso no painel, Esc fecha, foco volta ao elemento que abriu,
 * rolagem do fundo bloqueada enquanto aberto.
 * PR 4: teclado, rolagem e foco são coordenados pela pilha de camadas (overlayStack): com um diálogo
 * aberto por cima, o Esc fecha só o diálogo e o drawer permanece aberto e bloqueando a rolagem.
 */
const props = defineProps({
  open: { type: Boolean, default: false },
  title: { type: String, default: '' },
  eyebrow: { type: String, default: '' },
  description: { type: String, default: '' },
})

const emit = defineEmits(['close'])

const titleId = `drawer-title-${useId()}`
const panel = ref(null)
let layer = null

const FOCUSABLE = 'a[href],button:not([disabled]),input:not([disabled]):not([type="hidden"]),select:not([disabled]),textarea:not([disabled]),[tabindex]:not([tabindex="-1"])'

function handleClose() {
  emit('close')
}

// Chamado pela pilha somente quando este drawer é a camada do topo.
function onKeydown(event) {
  if (!props.open) return
  if (event.key === 'Escape') {
    event.preventDefault()
    event.stopPropagation()
    handleClose()
    return
  }
  if (event.key !== 'Tab' || !panel.value) return
  const items = [...panel.value.querySelectorAll(FOCUSABLE)].filter(el => el.offsetParent !== null)
  if (!items.length) return
  const first = items[0]
  const last = items[items.length - 1]
  if (event.shiftKey && document.activeElement === first) { event.preventDefault(); last.focus() }
  else if (!event.shiftKey && document.activeElement === last) { event.preventDefault(); first.focus() }
}

watch(() => props.open, async (open) => {
  if (open && !layer) {
    layer = overlayStack().push({ onKeydown })
    await nextTick()
    const target = panel.value?.querySelector('[autofocus]') ?? panel.value?.querySelector('.drawer-body ' + FOCUSABLE) ?? panel.value
    target?.focus?.()
  } else if (!open && layer) {
    overlayStack().remove(layer)
    layer = null
  }
}, { immediate: true })

onBeforeUnmount(() => {
  if (layer) overlayStack().remove(layer, { restoreFocus: false })
  layer = null
})
</script>

<template>
  <Teleport to="body">
    <Transition name="drawer">
      <div v-if="open" class="drawer-root">
        <div class="drawer-backdrop" aria-hidden="true" @click="handleClose" />

        <aside ref="panel" class="drawer-panel" role="dialog" aria-modal="true" :aria-labelledby="titleId" tabindex="-1">
          <header class="drawer-header">
            <div class="min-w-0">
              <p v-if="eyebrow" class="drawer-eyebrow">{{ eyebrow }}</p>
              <h2 :id="titleId" class="drawer-title">{{ title }}</h2>
              <p v-if="description" class="drawer-description">{{ description }}</p>
            </div>

            <button type="button" class="drawer-close" aria-label="Fechar" @click="handleClose">
              <PhX class="h-5 w-5" aria-hidden="true" />
            </button>
          </header>

          <div class="drawer-body">
            <slot />
          </div>

          <footer v-if="$slots.footer" class="drawer-footer">
            <slot name="footer" />
          </footer>
        </aside>
      </div>
    </Transition>
  </Teleport>
</template>

<style scoped>
.drawer-root { position: fixed; inset: 0; z-index: 80; display: flex; justify-content: flex-end; }
.drawer-backdrop { position: absolute; inset: 0; background: rgb(0 0 0 / 0.55); backdrop-filter: blur(2px); }

.drawer-panel {
  position: relative; z-index: 1; width: min(100vw, 42rem); height: 100dvh;
  display: flex; flex-direction: column; outline: none;
  background: rgb(var(--color-bg)); color: rgb(var(--color-text));
  border-left: 1px solid rgb(var(--color-border));
  box-shadow: -24px 0 70px rgb(var(--shadow-color) / 0.28);
}

.drawer-header {
  flex-shrink: 0; display: flex; align-items: flex-start; justify-content: space-between; gap: 1rem;
  padding: 1.25rem 1.5rem; border-bottom: 1px solid rgb(var(--color-border));
  background: rgb(var(--color-surface));
}
.drawer-eyebrow { color: rgb(var(--color-primary)); font-size: .72rem; line-height: 1rem; font-weight: 800; letter-spacing: .08em; text-transform: uppercase; }
.drawer-title { margin-top: .25rem; color: rgb(var(--color-text)); font-size: 1.3rem; line-height: 1.7rem; font-weight: 900; }
.drawer-description { margin-top: .4rem; max-width: 34rem; color: rgb(var(--color-muted)); font-size: .875rem; line-height: 1.45rem; }

.drawer-close {
  width: 2.5rem; height: 2.5rem; flex-shrink: 0; display: inline-flex; align-items: center; justify-content: center;
  border: 1px solid rgb(var(--color-border)); border-radius: .85rem;
  background: rgb(var(--color-surface-strong)); color: rgb(var(--color-muted));
  transition: color .15s ease, border-color .15s ease, background-color .15s ease;
}
.drawer-close:hover { color: rgb(var(--color-text)); border-color: rgb(var(--color-border-strong)); }

.drawer-body { flex: 1; min-height: 0; overflow-y: auto; overscroll-behavior: contain; padding: 1.5rem; }

.drawer-footer {
  flex-shrink: 0; display: flex; flex-wrap: wrap; justify-content: flex-end; gap: .75rem;
  padding: 1rem 1.5rem; border-top: 1px solid rgb(var(--color-border)); background: rgb(var(--color-surface));
}

/* Transição discreta: fundo esmaece, painel desliza 24px. */
.drawer-enter-active, .drawer-leave-active { transition: opacity .18s ease; }
.drawer-enter-active .drawer-panel, .drawer-leave-active .drawer-panel { transition: transform .2s ease-out; }
.drawer-enter-from, .drawer-leave-to { opacity: 0; }
.drawer-enter-from .drawer-panel, .drawer-leave-to .drawer-panel { transform: translateX(24px); }

@media (max-width: 640px) {
  .drawer-panel { width: 100vw; }
  .drawer-header, .drawer-body, .drawer-footer { padding-left: 1rem; padding-right: 1rem; }
}
</style>
