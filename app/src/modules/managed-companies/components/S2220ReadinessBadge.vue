<script setup>
import { computed } from 'vue'

// Indicador discreto de prontidão do S-2220 (não indica transmissão).
const props = defineProps({ summary: { type: Object, default: null } })
const view = computed(() => {
  const s = props.summary
  if (!s) return { cls: 'off', text: '—', title: 'Prontidão não avaliada' }
  if (s.status === 'ready') return { cls: 'ok', text: 'Pronto', title: 'Dados completos para gerar o XML do S-2220 (não transmitido)' }
  if (s.status === 'blocked') return { cls: 'off', text: 'Bloqueado', title: 'Geração do XML impedida; abra para ver o motivo' }
  const total = Number(s.missing || 0) + Number(s.invalid || 0)
  return { cls: 'warn', text: `${total} pendência${total === 1 ? '' : 's'}`, title: 'Dados incompletos ou inválidos para o S-2220' }
})
</script>

<template>
  <span class="s2220-badge" :class="view.cls" :title="view.title">{{ view.text }}</span>
</template>

<style scoped>
.s2220-badge { display:inline-flex; align-items:center; border-radius:100px; padding:.18rem .5rem; font-size:.68rem; font-weight:700; border:1px solid rgb(var(--color-border)); white-space:nowrap; }
.s2220-badge.ok { color:rgb(var(--color-success)); background:rgb(var(--color-success) / .10); border-color:rgb(var(--color-success) / .22); }
.s2220-badge.warn { color:rgb(var(--color-warning)); background:rgb(var(--color-warning) / .10); border-color:rgb(var(--color-warning) / .22); }
.s2220-badge.off { color:rgb(var(--color-muted)); background:rgb(var(--color-muted) / .10); }
</style>
