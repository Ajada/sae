<script setup>
import { nextTick, onBeforeUnmount, reactive, ref } from 'vue'
import { PhDotsThreeVertical } from '@phosphor-icons/vue'
import { menuPosition } from '@/shared/utils/floatingMenu'

// PR 7/8: menu de ações por ASO. PR 8: renderizado no <body> (Teleport) com posição fixa calculada, para não ser
// recortado por tabelas com rolagem horizontal nem pelo drawer; abre para cima quando falta espaço; reposiciona
// em rolagem/redimensionamento. Teclado: Enter/Espaço abre, setas navegam, Esc fecha e devolve o foco.
const props = defineProps({
  label: { type: String, required: true },
  items: { type: Array, required: true }, // [{ key, text, disabled, hint, danger }]
})
const emit = defineEmits(['select'])
const open = ref(false)
const trigger = ref(null)
const menu = ref(null)
const pos = reactive({ top: 0, left: 0, width: 272, maxHeight: 320 })
const uid = Math.random().toString(36).slice(2, 9)

function enabledItems() { return [...(menu.value?.querySelectorAll('[role="menuitem"]:not([disabled])') ?? [])] }
function place() {
  if (!trigger.value || !menu.value) return
  const p = menuPosition(trigger.value.getBoundingClientRect(), { width: 272, height: menu.value.scrollHeight },
    { width: window.innerWidth, height: window.innerHeight })
  Object.assign(pos, p)
}
async function show() {
  open.value = true
  await nextTick()
  place()
  enabledItems()[0]?.focus()
  document.addEventListener('pointerdown', outside, true)
  window.addEventListener('resize', place)
  window.addEventListener('scroll', place, true)
}
function hide(focus = true) {
  open.value = false
  document.removeEventListener('pointerdown', outside, true)
  window.removeEventListener('resize', place)
  window.removeEventListener('scroll', place, true)
  if (focus) trigger.value?.focus()
}
function outside(event) { if (!menu.value?.contains(event.target) && !trigger.value?.contains(event.target)) hide(false) }
function onKeydown(event) {
  if (event.key === 'Escape') { event.preventDefault(); event.stopPropagation(); hide(); return }
  if (event.key === 'Tab') { event.preventDefault(); hide(); return }
  if (!['ArrowDown', 'ArrowUp', 'Home', 'End'].includes(event.key)) return
  event.preventDefault()
  const list = enabledItems()
  const i = list.indexOf(document.activeElement)
  const next = event.key === 'Home' ? 0 : event.key === 'End' ? list.length - 1 : (i + (event.key === 'ArrowDown' ? 1 : list.length - 1)) % list.length
  list[next]?.focus()
}
function choose(item) { if (item.disabled) return; hide(); emit('select', item.key) }
onBeforeUnmount(() => hide(false))
</script>

<template>
  <button ref="trigger" type="button" class="aso-actions-trigger" :aria-label="label" aria-haspopup="menu" :aria-expanded="open"
    :aria-controls="open ? `aso-menu-${uid}` : undefined" @click="open ? hide() : show()"><PhDotsThreeVertical class="h-4 w-4" weight="bold" /></button>
  <Teleport to="body">
    <div v-if="open" :id="`aso-menu-${uid}`" ref="menu" role="menu" :aria-label="label" class="aso-actions-menu"
      :style="{ top: `${pos.top}px`, left: `${pos.left}px`, width: `${pos.width}px`, maxHeight: `${pos.maxHeight}px` }" @keydown="onKeydown">
      <button v-for="item in props.items" :key="item.key" type="button" role="menuitem" :disabled="item.disabled"
        :aria-disabled="item.disabled ? 'true' : undefined" :class="item.danger ? 'danger' : ''" @click="choose(item)">
        <span class="block font-bold">{{ item.text }}</span>
        <small v-if="item.hint" class="block whitespace-normal break-words font-normal text-app-muted">{{ item.hint }}</small>
      </button>
    </div>
  </Teleport>
</template>

<style scoped>
.aso-actions-trigger { display:inline-flex; align-items:center; justify-content:center; min-width:2.4rem; min-height:2.4rem; border:1px solid rgb(var(--color-border)); border-radius:.7rem; background:rgb(var(--color-surface)); color:rgb(var(--color-text)); }
.aso-actions-trigger:hover, .aso-actions-trigger:focus-visible { border-color:rgb(var(--color-primary)); color:rgb(var(--color-primary)); outline:none; }
/* z-index acima do drawer (e abaixo dos diálogos de confirmação, que abrem depois e fecham o menu). */
.aso-actions-menu { position:fixed; z-index:70; overflow-y:auto; padding:.3rem; border:1px solid rgb(var(--color-border)); border-radius:.8rem; background:rgb(var(--color-surface)); box-shadow:0 10px 30px rgb(0 0 0 / .18); }
.aso-actions-menu [role="menuitem"] { display:block; width:100%; padding:.6rem .65rem; min-height:2.6rem; border-radius:.55rem; text-align:left; font-size:.8rem; color:rgb(var(--color-text)); }
.aso-actions-menu [role="menuitem"]:hover:not(:disabled), .aso-actions-menu [role="menuitem"]:focus-visible { background:rgb(var(--color-primary) / .08); outline:2px solid rgb(var(--color-primary) / .4); outline-offset:-2px; }
.aso-actions-menu [role="menuitem"].danger:not(:disabled) { color:rgb(var(--color-danger)); }
.aso-actions-menu [role="menuitem"]:disabled { opacity:.65; cursor:not-allowed; }
</style>
