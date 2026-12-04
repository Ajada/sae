<script setup>
import { computed, reactive, ref, watch } from 'vue'
import BaseDrawer from '@/shared/components/overlay/BaseDrawer.vue'
import BaseButton from '@/shared/components/buttons/BaseButton.vue'
import BaseAlert from '@/shared/components/feedback/BaseAlert.vue'
import { formatDocument } from '../utils/format'

// Cadastro ou substituição de certificado A1. A senha existe só no formulário e é limpa ao enviar/fechar.
const props = defineProps({
  open: { type: Boolean, default: false },
  mode: { type: String, default: 'create' },          // create | replace
  certificate: { type: Object, default: null },        // certificado a substituir
  saving: { type: Boolean, default: false },
  error: { type: String, default: '' },
})
const emit = defineEmits(['close', 'submit'])

const form = reactive({ label: '', password: '' })
const file = ref(null)
const fileInput = ref(null)
const localError = ref('')
const isReplace = computed(() => props.mode === 'replace')
const canSubmit = computed(() => form.label.trim().length >= 2 && file.value && form.password.length > 0 && !props.saving)

function reset() {
  form.label = isReplace.value ? `${props.certificate?.label ?? ''} (renovado)`.slice(0, 120) : ''
  form.password = ''
  file.value = null
  localError.value = ''
  if (fileInput.value) fileInput.value.value = ''
}
watch(() => props.open, (open) => { if (open) reset(); else form.password = '' })

function onFile(event) {
  const selected = event.target.files?.[0] ?? null
  localError.value = ''
  if (selected && !/\.(pfx|p12)$/i.test(selected.name)) { localError.value = 'Selecione um arquivo .pfx ou .p12.'; file.value = null; return }
  if (selected && selected.size > 64 * 1024) { localError.value = 'Arquivo grande demais para um certificado A1.'; file.value = null; return }
  file.value = selected
}

function submit() {
  if (!canSubmit.value) return
  const payload = { label: form.label.trim(), file: file.value, password: form.password }
  form.password = '' // não mantém a senha no estado após o envio
  emit('submit', payload)
}
function close() { form.password = ''; emit('close') }
</script>

<template>
  <BaseDrawer :open="open" eyebrow="Certificados digitais" :title="isReplace ? 'Substituir certificado' : 'Cadastrar certificado A1'"
    :description="isReplace ? 'Use para renovação do MESMO titular. As autorizações ativas passam para o novo arquivo e o anterior é descartado.' : 'Arquivo PKCS#12 (.pfx/.p12) com chave privada. O arquivo e a senha são guardados cifrados e nunca são exibidos.'"
    @close="close">
    <form id="certificate-upload-form" class="space-y-5" autocomplete="off" @submit.prevent="submit">
      <BaseAlert v-if="error || localError" type="danger" :message="error || localError" />
      <section v-if="isReplace && certificate" class="cred-section text-sm">
        <p class="font-bold text-app-text">{{ certificate.label }}</p>
        <p class="text-xs text-app-muted">Titular: {{ certificate.holder_name }} · {{ formatDocument(certificate.holder_document) }}</p>
        <p class="mt-1 text-xs text-app-muted">O novo certificado precisa ter o mesmo CNPJ/CPF de titular.</p>
      </section>
      <section class="cred-section space-y-4">
        <label class="cred-field"><span>Identificação interna *</span>
          <input v-model="form.label" maxlength="120" placeholder="Ex.: e-CNPJ da consultoria 2027" required /></label>
        <label class="cred-field"><span>Arquivo do certificado (.pfx ou .p12) *</span>
          <input ref="fileInput" type="file" accept=".pfx,.p12,application/x-pkcs12" required @change="onFile" /></label>
        <label class="cred-field"><span>Senha do certificado *</span>
          <input v-model="form.password" type="password" autocomplete="new-password" spellcheck="false" required /></label>
        <p class="text-xs text-app-muted">A senha é usada para validar o arquivo e é armazenada cifrada com chave própria. Ela não aparecerá novamente em nenhuma tela.</p>
      </section>
    </form>
    <template #footer>
      <BaseButton type="button" variant="secondary" :disabled="saving" @click="close">Cancelar</BaseButton>
      <BaseButton type="submit" form="certificate-upload-form" :loading="saving" :disabled="!canSubmit">{{ isReplace ? 'Substituir' : 'Cadastrar' }}</BaseButton>
    </template>
  </BaseDrawer>
</template>

<style scoped>
.cred-section { border:1px solid rgb(var(--color-border)); border-radius:1rem; background:rgb(var(--color-surface)); padding:1rem; }
.cred-field { display:flex; flex-direction:column; gap:.4rem; }
.cred-field span { color:rgb(var(--color-text)); font-size:.85rem; font-weight:800; }
.cred-field input { width:100%; border:1px solid rgb(var(--color-border)); border-radius:.8rem; background:rgb(var(--color-bg)); color:rgb(var(--color-text)); padding:.7rem .8rem; font-size:16px; outline:none; }
.cred-field input:focus { border-color:rgb(var(--color-primary)); box-shadow:0 0 0 3px rgb(var(--color-primary) / .12); }
@media(min-width:640px){ .cred-field input { font-size:.875rem; } }
</style>
