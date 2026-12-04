<script setup>
import { computed } from 'vue'

// Alerta com cores do tema (funciona em light e dark). type: info | success | warning | danger
const props = defineProps({
  type: { type: String, default: 'info' },
  message: { type: String, default: '' },
})

const classes = {
  info: 'border-app-primary/25 bg-app-primary-soft/60 text-app-text',
  success: 'border-app-success/25 bg-app-success/10 text-app-success',
  warning: 'border-app-warning/30 bg-app-warning/10 text-app-warning',
  danger: 'border-app-danger/30 bg-app-danger/10 text-app-danger',
}
// Erros e avisos são anunciados por leitores de tela; informações não interrompem.
const role = computed(() => (props.type === 'danger' || props.type === 'warning' ? 'alert' : 'status'))
</script>

<template>
  <div
    :role="role"
    class="rounded-xl border px-4 py-3 text-sm leading-6"
    :class="classes[props.type] || classes.info"
  >
    <slot>{{ message }}</slot>
  </div>
</template>
