<script setup>
import { computed, reactive, ref } from 'vue'
import { PhCheckCircle, PhProhibit, PhWarningCircle, PhQuestion, PhUserCircleCheck } from '@phosphor-icons/vue'
import ConfirmDialog from '@/shared/components/overlay/ConfirmDialog.vue'
import { homologationService } from '../services/asoOperations.service'

// PR 8: diagnóstico ADMINISTRATIVO e somente leitura da prontidão para a homologação. Nada acessa o eSocial.
// Declarações de S-1000/S-2200 são afirmações do usuário e aparecem sempre como "não verificadas".
const props = defineProps({
  companyUuid: { type: String, required: true },
  linkUuid: { type: String, required: true },
  asoUuid: { type: String, required: true },
})
const open = ref(false)
const loading = ref(false)
const error = ref('')
const result = ref(null)
const dialog = reactive({ open: false, kind: '', loading: false, error: '' })
const GROUPS = { credential: 'Certificado A1 do transmissor (mTLS e assinatura do evento)', tls_server: 'Servidor HTTPS do eSocial (cadeia TLS)',
  return_signer: 'Signatário XML dos retornos', operation: 'Dados do teste', registration: 'Cadastros na produção restrita',
  event: 'Evento de teste', tls: 'Comunicação TLS', permissions: 'Permissões', blocks: 'Bloqueios' }
const STATUS = {
  ok: { text: 'Conferido', icon: PhCheckCircle, cls: 'text-app-success' },
  pending: { text: 'Pendente', icon: PhWarningCircle, cls: 'text-app-warning' },
  blocked: { text: 'Bloqueado', icon: PhProhibit, cls: 'text-app-danger' },
  declared: { text: 'Declarado (não verificado)', icon: PhUserCircleCheck, cls: 'text-app-primary' },
  not_verified: { text: 'Não verificado', icon: PhQuestion, cls: 'text-app-muted' },
}
const grouped = computed(() => Object.entries(GROUPS)
  .map(([key, title]) => ({ key, title, items: (result.value?.items ?? []).filter(i => i.group === key) })).filter(g => g.items.length))
const service = () => homologationService(props.companyUuid)

async function load() {
  loading.value = true; error.value = ''
  try { result.value = await service().readiness(props.asoUuid) }
  catch (e) { error.value = e?.response?.status === 403 ? 'Diagnóstico restrito aos responsáveis pela conta.' : 'Não foi possível carregar o diagnóstico.' }
  finally { loading.value = false }
}
async function toggle() { open.value = !open.value; if (open.value && !result.value) await load() }
function askDeclare(kind) { dialog.kind = kind; dialog.error = ''; dialog.open = true }
async function confirmDeclare(note) {
  dialog.loading = true; dialog.error = ''
  try {
    await service().declare(dialog.kind, dialog.kind === 'link_registered' ? props.linkUuid : null, note)
    dialog.open = false
    await load()
  } catch (e) { dialog.error = e?.response?.data?.message || 'Não foi possível registrar a declaração.' }
  finally { dialog.loading = false }
}
async function withdraw(uuid) { try { await service().withdraw(uuid); await load() } catch { error.value = 'Não foi possível retirar a declaração.' } }
</script>

<template>
  <section class="rounded-lg border border-app-border p-2 text-xs">
    <div class="flex flex-wrap items-center justify-between gap-2">
      <p class="font-bold text-app-text">Diagnóstico para homologação (administrativo)</p>
      <button type="button" class="hr-button" :aria-expanded="open" aria-controls="hr-panel" @click="toggle">{{ open ? 'Ocultar' : 'Ver diagnóstico' }}</button>
    </div>
    <div v-if="open" id="hr-panel" class="mt-2 space-y-3" aria-live="polite">
      <p class="text-app-muted">Somente leitura. Nenhuma conexão com o eSocial é feita. Cadastro no S.A.E não prova que o empregador ou o vínculo existam no eSocial.</p>
      <p v-if="loading" class="text-app-muted">Conferindo...</p>
      <p v-if="error" class="text-app-danger" role="alert">{{ error }}</p>
      <template v-if="result && !loading">
        <p class="font-bold" :class="result.ready ? 'text-app-success' : 'text-app-warning'">
          {{ result.ready ? 'Pronto para a primeira comunicação (ainda depende de autorização).' : 'Não pronto para homologação.' }}</p>
        <div v-for="g in grouped" :key="g.key">
          <p class="font-bold text-app-text">{{ g.title }}</p>
          <ul class="mt-1 space-y-1">
            <li v-for="i in g.items" :key="i.code" class="flex gap-2">
              <component :is="STATUS[i.status]?.icon ?? PhQuestion" class="mt-0.5 h-4 w-4 shrink-0" :class="STATUS[i.status]?.cls" aria-hidden="true" />
              <span class="min-w-0"><strong class="text-app-text">{{ i.label }}</strong>
                <span class="ml-1 rounded-full border border-app-border px-1.5" :class="STATUS[i.status]?.cls">{{ STATUS[i.status]?.text ?? i.status }}</span>
                <span class="block break-words text-app-muted">{{ i.detail }}</span></span>
            </li>
          </ul>
          <div v-if="g.key === 'registration'" class="mt-2 flex flex-wrap gap-2">
            <button type="button" class="hr-button" @click="askDeclare('employer_registered')">Declarar empregador (S-1000)</button>
            <button type="button" class="hr-button" @click="askDeclare('link_registered')">Declarar vínculo (S-2200/S-2300)</button>
          </div>
        </div>
        <div v-if="result.declarations?.length">
          <p class="font-bold text-app-text">Declarações ativas</p>
          <ul class="mt-1 space-y-1">
            <li v-for="d in result.declarations" :key="d.uuid" class="flex flex-wrap items-center justify-between gap-2 rounded-lg border border-dashed border-app-border p-2">
              <span>{{ d.kind === 'employer_registered' ? 'Empregador (S-1000)' : 'Vínculo (S-2200/S-2300)' }} · {{ d.declared_by }} · {{ new Date(d.declared_at).toLocaleString('pt-BR') }}
                <span class="text-app-muted"> · não verificado no eSocial</span><span v-if="d.note" class="block text-app-muted">{{ d.note }}</span></span>
              <button type="button" class="hr-button" @click="withdraw(d.uuid)">Retirar</button>
            </li>
          </ul>
        </div>
        <details v-if="result.sources?.length" class="text-app-muted"><summary class="cursor-pointer font-bold">Fontes oficiais consultadas</summary>
          <ul class="mt-1 space-y-1"><li v-for="src in result.sources" :key="src.url"><span class="text-app-text">{{ src.title }}</span> — {{ src.dates }}<span class="block break-all">{{ src.url }}</span></li></ul></details>
        <p class="text-app-muted">As três cadeias (servidor HTTPS, signatário dos retornos e certificado do transmissor) são distintas e nunca presumidas equivalentes.</p>
        <div class="flex justify-end"><button type="button" class="hr-button" :disabled="loading" @click="load">Atualizar diagnóstico</button></div>
      </template>
    </div>
    <ConfirmDialog :open="dialog.open" :title="dialog.kind === 'employer_registered' ? 'Declarar empregador na produção restrita' : 'Declarar vínculo na produção restrita'"
      message="Esta é uma declaração sua. O S.A.E não consulta o eSocial para confirmá-la e ela aparecerá sempre como não verificada."
      confirm-label="Registrar declaração" reason-label="Observação (ex.: como e quando foi enviado)" :reason-min-length="0" :reason-max-length="255"
      irreversible irreversible-text="Declaro que o cadastro foi enviado e aceito na produção restrita, sabendo que o S.A.E não verifica esta informação."
      :loading="dialog.loading" :error="dialog.error" @confirm="confirmDeclare" @cancel="dialog.open = false" />
  </section>
</template>

<style scoped>
.hr-button { display:inline-flex; align-items:center; min-height:2.4rem; padding:.45rem .7rem; border:1px solid rgb(var(--color-border)); border-radius:.65rem; background:rgb(var(--color-surface)); color:rgb(var(--color-text)); font-weight:700; }
.hr-button:hover:not(:disabled), .hr-button:focus-visible { border-color:rgb(var(--color-primary)); color:rgb(var(--color-primary)); outline:none; }
.hr-button:disabled { opacity:.5; cursor:not-allowed; }
</style>
