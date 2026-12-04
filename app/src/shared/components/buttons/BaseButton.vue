<script setup>
import { computed, useAttrs } from 'vue'

import { cn } from '@/shared/utils/cn'

/*
 * Botão base do S.A.E. Todas as cores vêm dos tokens do tema (light/dark):
 * nunca usar cores fixas como text-white, que somem quando o fundo também é claro.
 *
 * variant: primary | secondary | outline | ghost | danger | danger-soft
 * size:    sm | md | lg | icon (quadrado; exige aria-label)
 */
defineOptions({ inheritAttrs: false })

const props = defineProps({
  type: { type: String, default: 'button' },
  variant: { type: String, default: 'primary' },
  size: { type: String, default: 'md' },
  loading: { type: Boolean, default: false },
  disabled: { type: Boolean, default: false },
  full: { type: Boolean, default: false },
})

const attrs = useAttrs()
// Repassa atributos (aria-*, form, title...) sem duplicar a classe, que é combinada em cn().
const passthrough = computed(() => {
  const { class: _ignored, ...rest } = attrs
  return rest
})

const variantClasses = computed(() => {
  const variants = {
    primary:
      'border-transparent bg-app-primary text-app-on-primary shadow-sm shadow-app-primary/20 enabled:hover:bg-app-primary-strong',
    secondary:
      'border-app-border-strong bg-app-surface-strong text-app-text enabled:hover:border-app-primary enabled:hover:text-app-primary',
    outline:
      'border-app-primary/50 bg-transparent text-app-primary enabled:hover:bg-app-primary/10',
    ghost:
      'border-transparent bg-transparent text-app-text enabled:hover:bg-app-surface-sunken',
    danger:
      'border-transparent bg-app-danger text-app-on-danger shadow-sm shadow-app-danger/20 enabled:hover:brightness-110',
    'danger-soft':
      'border-app-danger/30 bg-app-danger/10 text-app-danger enabled:hover:bg-app-danger/15',
  }

  return variants[props.variant] || variants.primary
})

const sizeClasses = computed(() => {
  const sizes = {
    sm: 'h-9 px-3 text-sm',
    md: 'h-11 px-4 text-sm',
    lg: 'h-12 px-5 text-base',
    icon: 'h-10 w-10 p-0',
  }

  return sizes[props.size] || sizes.md
})
</script>

<template>
  <button
    v-bind="passthrough"
    :type="type"
    :disabled="disabled || loading"
    :aria-busy="loading || undefined"
    :class="cn(
      'inline-flex shrink-0 select-none items-center justify-center gap-2 whitespace-nowrap rounded-xl border font-semibold',
      'transition-[background-color,border-color,color,box-shadow,transform,filter] duration-150 ease-out',
      'enabled:active:translate-y-px',
      'focus-visible:outline-2 focus-visible:outline-offset-2 focus-visible:outline-app-focus',
      'disabled:cursor-not-allowed disabled:opacity-50 disabled:shadow-none',
      variantClasses,
      sizeClasses,
      full && 'w-full',
      attrs.class
    )"
  >
    <svg
      v-if="loading"
      class="h-4 w-4 animate-spin"
      viewBox="0 0 24 24"
      fill="none"
      aria-hidden="true"
    >
      <circle class="opacity-25" cx="12" cy="12" r="10" stroke="currentColor" stroke-width="4" />
      <path class="opacity-75" fill="currentColor" d="M4 12a8 8 0 018-8v4a4 4 0 00-4 4H4z" />
    </svg>

    <slot />
  </button>
</template>
