<script setup>
import { nextTick, onBeforeUnmount, ref } from 'vue'
import { PhDotsThreeVertical } from '@phosphor-icons/vue'

// PR 7: menu de ações por ASO (desktop e celular). Teclado: Enter/Espaço abre, setas navegam, Esc fecha e
// devolve o foco ao botão. Itens indisponíveis ficam desativados e mostram o motivo.
const props = defineProps({
  label: { type: String, required: true },
  items: { type: Array, required: true }, // [{ key, text, disabled, hint, danger }]
})
const emit = defineEmits(['select'])
const open = ref(false)
const trigger = ref(null)
const menu = ref(null)
const uid = Math.random().toString(36).slice(2, 9)

function enabledItems() { return [...(menu.value?.querySelectorAll('[role="menuitem"]:not([disabled])') ?? [])] }
async function show() {
  open.value = true
  await nextTick()
  enabledItems()[0]?.focus()
  document.addEventListener('pointerdown', outside, true)
}
function hide(focus = true) {
  open.value = false
  document.removeEventListener('pointerdown', outside, true)
  if (focus) trigger.value?.focus()
}
function outside(event) { if (!menu.value?.contains(event.target) && !trigger.value?.contains(event.target)) hide(false) }
function onKeydown(event) {
  if (event.key === 'Escape') { event.preventDefault(); event.stopPropagation(); hide(); return }
  if (event.key === 'Tab') { hide(false); return }
  if (!['ArrowDown', 'ArrowUp'].includes(event.key)) return
  event.preventDefault()
  const list = enabledItems()
  const i = list.indexOf(document.activeElement)
  list[(i + (event.key === 'ArrowDown' ? 1 : list.length - 1)) % list.length]?.focus()
}
function choose(item) { if (item.disabled) return; hide(); emit('select', item.key) }
onBeforeUnmount(() => document.removeEventListener('pointerdown', outside, true))
</script>

<template>
  <div class="relative inline-flex">
    <button ref="trigger" type="button" class="aso-actions-trigger" :aria-label="label" aria-haspopup="menu" :aria-expanded="open"
      :aria-controls="`aso-menu-${uid}`" @click="open ? hide() : show()"><PhDotsThreeVertical class="h-4 w-4" weight="bold" /></button>
    <div v-if="open" :id="`aso-menu-${uid}`" ref="menu" role="menu" :aria-label="label" class="aso-actions-menu" @keydown="onKeydown">
      <button v-for="item in props.items" :key="item.key" type="button" role="menuitem" :disabled="item.disabled"
        :class="item.danger ? 'danger' : ''" @click="choose(item)">
        <span class="block font-bold">{{ item.text }}</span>
        <small v-if="item.hint" class="block font-normal text-app-muted">{{ item.hint }}</small>
      </button>
    </div>
  </div>
</template>

<style scoped>
.aso-actions-trigger { display:inline-flex; align-items:center; justify-content:center; min-width:2.4rem; min-height:2.4rem; border:1px solid rgb(var(--color-border)); border-radius:.7rem; background:rgb(var(--color-surface)); color:rgb(var(--color-text)); }
.aso-actions-trigger:hover, .aso-actions-trigger:focus-visible { border-color:rgb(var(--color-primary)); color:rgb(var(--color-primary)); outline:none; }
.aso-actions-menu { position:absolute; right:0; top:calc(100% + .3rem); z-index:30; width:min(17rem, 80vw); padding:.3rem; border:1px solid rgb(var(--color-border)); border-radius:.8rem; background:rgb(var(--color-surface)); box-shadow:0 10px 30px rgb(0 0 0 / .14); }
.aso-actions-menu [role="menuitem"] { display:block; width:100%; padding:.55rem .65rem; border-radius:.55rem; text-align:left; font-size:.78rem; color:rgb(var(--color-text)); }
.aso-actions-menu [role="menuitem"]:hover:not(:disabled), .aso-actions-menu [role="menuitem"]:focus-visible { background:rgb(var(--color-primary) / .08); outline:none; }
.aso-actions-menu [role="menuitem"].danger:not(:disabled) { color:rgb(var(--color-danger)); }
.aso-actions-menu [role="menuitem"]:disabled { opacity:.6; cursor:not-allowed; }
</style>
