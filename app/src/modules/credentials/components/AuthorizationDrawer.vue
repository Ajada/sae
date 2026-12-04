<script setup>
import { computed, reactive, watch } from 'vue'
import BaseDrawer from '@/shared/components/overlay/BaseDrawer.vue'
import BaseButton from '@/shared/components/buttons/BaseButton.vue'
import BaseAlert from '@/shared/components/feedback/BaseAlert.vue'
import { formatDocument } from '../utils/format'

// Associa um certificado da conta a uma empresa gerenciada (uso próprio ou representação).
const props = defineProps({
  open: { type: Boolean, default: false },
  companies: { type: Array, default: () => [] },       // [{ uuid, name, cnpj }]
  certificates: { type: Array, default: () => [] },    // somente ativos
  saving: { type: Boolean, default: false },
  error: { type: String, default: '' },
})
const emit = defineEmits(['close', 'submit'])

const form = reactive({ managed_company_uuid: '', certificate_uuid: '', usage_type: 'own', authorization_kind: 'procuracao_ecac',
  authorization_reference: '', valid_from: '', valid_until: '', declared: false })

const company = computed(() => props.companies.find(c => c.uuid === form.managed_company_uuid) ?? null)
const certificate = computed(() => props.certificates.find(c => c.uuid === form.certificate_uuid) ?? null)
const sameHolder = computed(() => company.value && certificate.value && certificate.value.holder_type === 'cnpj'
  && String(certificate.value.holder_document).slice(0, 8) === String(company.value.cnpj).slice(0, 8))
const compatibility = computed(() => {
  if (!company.value || !certificate.value) return null
  if (form.usage_type === 'own' && !sameHolder.value) return 'O titular do certificado não é este empregador. Para transmitir por terceiros, escolha "Representação".'
  if (form.usage_type === 'representation' && sameHolder.value) return 'Este certificado é do próprio empregador: escolha "Uso próprio".'
  return null
})
const canSubmit = computed(() => form.managed_company_uuid && form.certificate_uuid && !compatibility.value && !props.saving
  && (form.usage_type === 'own' || form.authorization_reference.trim().length >= 3))

watch(() => props.open, (open) => {
  if (!open) return
  Object.assign(form, { managed_company_uuid: '', certificate_uuid: '', usage_type: 'own', authorization_kind: 'procuracao_ecac',
    authorization_reference: '', valid_from: '', valid_until: '', declared: false })
})
// Sugere o tipo de uso conforme a titularidade, sem impedir a escolha.
watch([company, certificate], () => { if (company.value && certificate.value) form.usage_type = sameHolder.value ? 'own' : 'representation' })

function submit() {
  if (!canSubmit.value) return
  const payload = { managed_company_uuid: form.managed_company_uuid, certificate_uuid: form.certificate_uuid, usage_type: form.usage_type }
  if (form.usage_type === 'representation') {
    Object.assign(payload, { authorization_kind: form.authorization_kind, authorization_reference: form.authorization_reference.trim(),
      valid_from: form.valid_from || null, valid_until: form.valid_until || null, declared: form.declared })
  }
  emit('submit', payload)
}
</script>

<template>
  <BaseDrawer :open="open" eyebrow="Autorizações de transmissão" title="Nova autorização"
    description="Define qual certificado poderá transmitir os eventos de uma empresa. O cadastro não comprova a procuração perante o eSocial."
    @close="emit('close')">
    <form id="authorization-form" class="space-y-5" @submit.prevent="submit">
      <BaseAlert v-if="error" type="danger" :message="error" />
      <section class="cred-section space-y-4">
        <label class="cred-field"><span>Empresa empregadora *</span>
          <select v-model="form.managed_company_uuid" required><option value="">Selecione</option>
            <option v-for="c in companies" :key="c.uuid" :value="c.uuid">{{ c.name }} · {{ formatDocument(c.cnpj) }}</option></select></label>
        <label class="cred-field"><span>Certificado (transmissor) *</span>
          <select v-model="form.certificate_uuid" required><option value="">Selecione</option>
            <option v-for="c in certificates" :key="c.uuid" :value="c.uuid">{{ c.label }} · {{ c.holder_name }} ({{ formatDocument(c.holder_document) }})</option></select></label>
        <fieldset class="cred-field"><span>Tipo de utilização *</span>
          <label class="cred-radio"><input v-model="form.usage_type" type="radio" value="own" /> Uso próprio — o empregador transmite com o próprio certificado</label>
          <label class="cred-radio"><input v-model="form.usage_type" type="radio" value="representation" /> Representação — terceiro transmite com procuração</label>
        </fieldset>
        <BaseAlert v-if="compatibility" type="warning" :message="compatibility" />
      </section>

      <section v-if="form.usage_type === 'representation'" class="cred-section space-y-4">
        <h3 class="text-sm font-black text-app-text">Procuração / autorização</h3>
        <label class="cred-field"><span>Modalidade *</span>
          <select v-model="form.authorization_kind"><option value="procuracao_ecac">Procuração eletrônica (e-CAC)</option>
            <option value="procuracao_esocial">Procuração eletrônica (eSocial)</option><option value="outro">Outra autorização</option></select></label>
        <label class="cred-field"><span>Referência (número/identificação) *</span>
          <input v-model="form.authorization_reference" maxlength="120" placeholder="Identificação da procuração" /></label>
        <div class="grid gap-4 sm:grid-cols-2">
          <label class="cred-field"><span>Vigência desde</span><input v-model="form.valid_from" type="date" /></label>
          <label class="cred-field"><span>Vigência até</span><input v-model="form.valid_until" type="date" :min="form.valid_from || undefined" /></label>
        </div>
        <label class="cred-radio"><input v-model="form.declared" type="checkbox" /> Declaro que a procuração existe e está vigente para este empregador.</label>
        <p class="text-xs text-app-muted">A autorização só poderá ser usada depois de <strong>validada</strong> por um responsável, que registrará como conferiu (ex.: consulta no e-CAC). Nem a declaração nem a validação são confirmação do eSocial.</p>
      </section>
    </form>
    <template #footer>
      <BaseButton type="button" variant="secondary" :disabled="saving" @click="emit('close')">Cancelar</BaseButton>
      <BaseButton type="submit" form="authorization-form" :loading="saving" :disabled="!canSubmit">Registrar autorização</BaseButton>
    </template>
  </BaseDrawer>
</template>

<style scoped>
.cred-section { border:1px solid rgb(var(--color-border)); border-radius:1rem; background:rgb(var(--color-surface)); padding:1rem; }
.cred-field { display:flex; flex-direction:column; gap:.4rem; border:0; padding:0; margin:0; }
.cred-field > span { color:rgb(var(--color-text)); font-size:.85rem; font-weight:800; }
.cred-field input,.cred-field select { width:100%; border:1px solid rgb(var(--color-border)); border-radius:.8rem; background:rgb(var(--color-bg)); color:rgb(var(--color-text)); padding:.7rem .8rem; font-size:16px; outline:none; }
.cred-field input:focus,.cred-field select:focus { border-color:rgb(var(--color-primary)); box-shadow:0 0 0 3px rgb(var(--color-primary) / .12); }
.cred-radio { display:flex; align-items:flex-start; gap:.5rem; color:rgb(var(--color-text)); font-size:.85rem; }
.cred-radio input { margin-top:.2rem; }
@media(min-width:640px){ .cred-field input,.cred-field select { font-size:.875rem; } }
</style>
