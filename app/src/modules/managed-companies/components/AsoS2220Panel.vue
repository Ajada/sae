<script setup>
import { computed, nextTick, onBeforeUnmount, reactive, ref, watch } from 'vue'
import { PhArrowLeft, PhPlus, PhTrash, PhCheckCircle, PhWarningCircle, PhProhibit } from '@phosphor-icons/vue'
import LoadingSpinner from '@/shared/components/feedback/LoadingSpinner.vue'
import S2220ReadinessBadge from './S2220ReadinessBadge.vue'
import { asoS2220Service, esocialReferenceService } from '../services/asoOperations.service'

// Visão de complementação do S-2220 dentro do drawer único de ASOs (substitui o drawer sobreposto).
// Não transmite nada e não altera a situação de lançamento no eSocial.
const props = defineProps({
  companyUuid: { type: String, required: true },
  linkUuid: { type: String, required: true },
  aso: { type: Object, required: true },
  examLabel: { type: String, default: '' },
})
const emit = defineEmits(['back', 'saved', 'dirty-change'])

const UFS = ['AC','AL','AP','AM','BA','CE','DF','ES','GO','MA','MT','MS','MG','PA','PB','PR','PE','PI','RJ','RN','RS','RO','RR','SC','SP','SE','TO']
const WHERE = {
  aso: { title: 'Neste ASO', hint: 'Preencha abaixo.' },
  employment_link: { title: 'Cadastro do vínculo', hint: 'Empresas › Equipe › vínculo (botões Matrícula/Categoria).' },
  managed_company: { title: 'Cadastro da empresa', hint: 'Empresas › Editar empresa › Dados para o eSocial.' },
  system: { title: 'Sistema', hint: 'Comunique o suporte técnico.' },
}

const heading = ref(null)
const loading = ref(false)
const saving = ref(false)
const loadError = ref('')
const saveError = ref('')
const fieldErrors = ref({})
const notice = ref('')
const data = ref(null)
const snapshot = ref('')
const form = reactive({ aso_result: '', examining_physician_name: '', examining_physician_crm: '', examining_physician_uf: '' })
const exams = ref([])
const procedureOptions = ref([])
const descriptions = reactive({})
let searchTimer = null
let noticeTimer = null

const readiness = computed(() => data.value?.readiness ?? null)
const summary = computed(() => readiness.value ? { status: readiness.value.status, ...readiness.value.summary } : null)
const groups = computed(() => {
  const map = {}
  for (const issue of readiness.value?.issues ?? []) (map[issue.fix_in] ??= []).push(issue)
  return Object.entries(map).map(([key, items]) => ({ key, ...(WHERE[key] ?? { title: key, hint: '' }), items }))
})
const pendingCount = computed(() => (readiness.value?.issues ?? []).length)
const examIssues = uuid => (readiness.value?.issues ?? []).filter(i => uuid && i.exam_uuid === uuid)
const err = key => fieldErrors.value[key]?.[0] ?? ''
const dateLabel = d => d ? String(d).slice(0, 10).split('-').reverse().join('/') : '—'
const nullable = v => (v === '' || v === null || v === undefined ? null : v)

function payload() {
  return {
    aso_result: nullable(form.aso_result) === null ? null : Number(form.aso_result),
    examining_physician_name: nullable(String(form.examining_physician_name).trim()),
    examining_physician_crm: nullable(String(form.examining_physician_crm).trim()),
    examining_physician_uf: nullable(form.examining_physician_uf),
    exams: exams.value.map(e => ({
      uuid: e.uuid || null,
      exam_date: e.exam_date,
      procedure_code: String(e.procedure_code).trim(),
      observation: nullable(String(e.observation ?? '').trim()),
      exam_order: nullable(e.exam_order) === null ? null : Number(e.exam_order),
      result_indication: nullable(e.result_indication) === null ? null : Number(e.result_indication),
    })),
  }
}
const dirty = computed(() => data.value !== null && JSON.stringify(payload()) !== snapshot.value)
watch(dirty, value => emit('dirty-change', value), { immediate: true })

function fill(result) {
  data.value = result
  form.aso_result = result.aso.aso_result ?? ''
  form.examining_physician_name = result.aso.examining_physician_name ?? ''
  form.examining_physician_crm = result.aso.examining_physician_crm ?? ''
  form.examining_physician_uf = result.aso.examining_physician_uf ?? ''
  exams.value = result.exams.map(e => ({ ...e, observation: e.observation ?? '', exam_order: e.exam_order ?? '', result_indication: e.result_indication ?? '' }))
  snapshot.value = JSON.stringify(payload())
  loadDescriptions(exams.value.map(e => e.procedure_code))
}

async function loadDescriptions(codes) {
  const missing = [...new Set(codes.filter(c => /^\d{4}$/.test(c) && !descriptions[c]))]
  if (!missing.length) return
  try { for (const item of await esocialReferenceService.procedures({ codes: missing })) descriptions[item.code] = item.description }
  catch { /* descrição é apenas auxiliar */ }
}

async function load() {
  loading.value = true; loadError.value = ''; saveError.value = ''; fieldErrors.value = {}; notice.value = ''
  try { fill(await asoS2220Service(props.companyUuid, props.linkUuid, props.aso.uuid).get()) }
  catch (e) { loadError.value = e?.response?.status === 404 ? 'ASO não encontrado neste vínculo.' : (e?.response?.data?.message || 'Não foi possível carregar os dados do S-2220.') }
  finally { loading.value = false; await nextTick(); heading.value?.focus() }
}

function searchProcedures(term) {
  clearTimeout(searchTimer)
  const value = String(term || '').trim()
  if (value.length < 2) return
  searchTimer = setTimeout(async () => {
    try {
      procedureOptions.value = await esocialReferenceService.procedures({ search: value })
      for (const item of procedureOptions.value) descriptions[item.code] = item.description
    } catch { procedureOptions.value = [] }
  }, 300)
}
function onCodeInput(exam, value) {
  const digits = String(value).replace(/\D/g, '')
  exam.procedure_code = digits.length >= 1 && digits.length === String(value).trim().length ? digits.slice(0, 4) : String(value).slice(0, 60)
  searchProcedures(value)
}
function addExam() {
  exams.value.push({ uuid: null, exam_date: props.aso?.performed_at ? String(props.aso.performed_at).slice(0, 10) : '', procedure_code: '', observation: '', exam_order: '', result_indication: '' })
}
function removeExam(index) {
  const exam = exams.value[index]
  const label = exam.procedure_code ? `o exame ${exam.procedure_code}` : 'este exame'
  if (exam.uuid && !window.confirm(`Remover ${label}? Ele deixa de compor o S-2220, mas permanece no histórico do sistema.`)) return
  exams.value.splice(index, 1)
}

async function save() {
  saving.value = true; saveError.value = ''; fieldErrors.value = {}; notice.value = ''
  try {
    const result = await asoS2220Service(props.companyUuid, props.linkUuid, props.aso.uuid).update(payload())
    fill(result)
    notice.value = 'Dados salvos. Nenhuma informação foi enviada ao eSocial.'
    clearTimeout(noticeTimer); noticeTimer = setTimeout(() => { notice.value = '' }, 6000)
    emit('saved', { uuid: props.aso.uuid, summary: { status: result.readiness.status, ...result.readiness.summary } })
  } catch (e) {
    if (e?.response?.status === 422) {
      fieldErrors.value = e.response.data?.errors ?? {}
      saveError.value = 'Alguns campos precisam de correção antes de salvar. Os campos estão destacados abaixo.'
    } else if (e?.response?.status === 404) {
      saveError.value = 'Este ASO não pertence ao vínculo selecionado ou não está mais disponível.'
    } else {
      saveError.value = e?.response?.data?.message || 'Não foi possível salvar. Verifique a conexão e tente novamente.'
    }
  } finally { saving.value = false }
}

function back() {
  if (dirty.value && !window.confirm('Há alterações não salvas. Descartar e voltar ao histórico?')) return
  emit('back')
}
defineExpose({ back, dirty })

watch(() => props.aso?.uuid, load, { immediate: true })
onBeforeUnmount(() => { clearTimeout(searchTimer); clearTimeout(noticeTimer) })
</script>

<template>
  <section class="flex min-h-full flex-col" aria-labelledby="s2220-heading">
    <div class="mb-4 flex items-start gap-3">
      <button type="button" class="s2220-button" aria-label="Voltar ao histórico de ASOs" @click="back"><PhArrowLeft class="h-4 w-4" /> Voltar</button>
      <div class="min-w-0">
        <h3 id="s2220-heading" ref="heading" tabindex="-1" class="text-base font-bold text-app-text outline-none">Dados do S-2220</h3>
        <p class="text-xs text-app-muted">{{ examLabel }} · ASO de {{ dateLabel(aso.performed_at) }}</p>
      </div>
    </div>

    <div v-if="loading" class="flex min-h-40 items-center justify-center"><LoadingSpinner /></div>
    <p v-else-if="loadError" class="rounded-lg bg-app-danger/10 p-3 text-sm text-app-danger" role="alert">{{ loadError }}</p>

    <form v-else-if="data" class="flex flex-1 flex-col gap-4" novalidate @submit.prevent="save">
      <!-- Prontidão em linguagem simples -->
      <section class="s2220-section" aria-live="polite">
        <div class="flex items-center justify-between gap-3">
          <p class="flex items-center gap-2 text-sm font-bold text-app-text">
            <PhCheckCircle v-if="readiness.status === 'ready'" class="h-5 w-5 text-app-success" />
            <PhProhibit v-else-if="readiness.status === 'blocked'" class="h-5 w-5 text-app-muted" />
            <PhWarningCircle v-else class="h-5 w-5 text-app-warning" />
            <span v-if="readiness.status === 'ready'">Pronto para gerar o S-2220</span>
            <span v-else-if="readiness.status === 'blocked'">Geração do S-2220 bloqueada</span>
            <span v-else>{{ pendingCount }} {{ pendingCount === 1 ? 'item pendente' : 'itens pendentes' }} para o S-2220</span>
          </p>
          <S2220ReadinessBadge :summary="summary" />
        </div>
        <p class="s2220-help">Conferência feita no S.A.E (cadastro, leiaute {{ readiness.layout_version }} e XSD). Nada é enviado ao eSocial nesta etapa.</p>
        <ul v-if="readiness.blockers.length" class="mt-3 space-y-1 text-xs text-app-text">
          <li v-for="b in readiness.blockers" :key="b.code" class="rounded-lg bg-app-muted/10 p-2">{{ b.message }}</li>
        </ul>
        <div v-for="group in groups" :key="group.key" class="mt-3 rounded-lg border border-app-border p-3">
          <p class="text-xs font-bold text-app-text">{{ group.title }} <span class="font-normal text-app-muted">— {{ group.hint }}</span></p>
          <ul class="mt-1 space-y-1 text-xs text-app-muted">
            <li v-for="(issue, i) in group.items" :key="group.key + i">
              <span :class="issue.kind === 'missing' ? 'text-app-warning' : 'text-app-danger'" class="font-bold">{{ issue.kind === 'missing' ? 'Falta' : 'Corrigir' }}:</span>
              {{ issue.label }}<span v-if="issue.kind !== 'missing' || group.key !== 'aso'"> — {{ issue.message }}</span>
            </li>
          </ul>
        </div>
        <details class="mt-3 text-xs text-app-muted">
          <summary class="cursor-pointer font-bold">O que só o eSocial confirma (não verificado aqui)</summary>
          <ul class="mt-2 space-y-1"><li v-for="c in readiness.remote_checks" :key="c.code">• {{ c.description }}</li></ul>
        </details>
      </section>

      <section class="s2220-section">
        <h4 class="s2220-title">Vínculo e empresa</h4>
        <dl class="mt-2 grid grid-cols-1 gap-2 text-xs text-app-muted sm:grid-cols-2">
          <div>Matrícula: <strong class="break-all text-app-text">{{ data.employment_link.registration || 'não informada' }}</strong>
            <span v-if="data.employment_link.registration_length > 30" class="text-app-danger"> ({{ data.employment_link.registration_length }} caracteres; máx. 30)</span></div>
          <div>Categoria (Tabela 01): <strong class="text-app-text">{{ data.employment_link.worker_category_code || '—' }}</strong></div>
          <div>Natureza jurídica: <strong class="text-app-text">{{ data.employer.legal_nature_code || 'não informada' }}</strong></div>
          <div>Responsável PCMSO: <strong class="text-app-text">{{ data.employer.pcmso_physician_name || 'não informado' }}</strong></div>
        </dl>
      </section>

      <section class="s2220-section">
        <h4 class="s2220-title">Resultado e médico emitente</h4>
        <div class="s2220-grid">
          <label class="s2220-field"><span>Resultado do ASO</span>
            <select v-model="form.aso_result" :aria-invalid="!!err('aso_result')"><option value="">Não informado</option><option :value="1">Apto</option><option :value="2">Inapto</option></select>
            <small v-if="err('aso_result')" class="s2220-error">{{ err('aso_result') }}</small></label>
          <label class="s2220-field"><span>Nome do médico emitente</span>
            <input v-model="form.examining_physician_name" maxlength="70" autocomplete="off" :aria-invalid="!!err('examining_physician_name')" />
            <small v-if="err('examining_physician_name')" class="s2220-error">{{ err('examining_physician_name') }}</small></label>
          <label class="s2220-field"><span>CRM</span>
            <input v-model="form.examining_physician_crm" maxlength="10" autocomplete="off" :aria-invalid="!!err('examining_physician_crm')" />
            <small v-if="err('examining_physician_crm')" class="s2220-error">{{ err('examining_physician_crm') }}</small></label>
          <label class="s2220-field"><span>UF do CRM</span>
            <select v-model="form.examining_physician_uf" :aria-invalid="!!err('examining_physician_uf')"><option value="">—</option><option v-for="uf in UFS" :key="uf" :value="uf">{{ uf }}</option></select>
            <small v-if="err('examining_physician_uf')" class="s2220-error">{{ err('examining_physician_uf') }}</small></label>
        </div>
      </section>

      <section class="s2220-section">
        <div class="flex flex-wrap items-center justify-between gap-3">
          <h4 class="s2220-title">Exames realizados ({{ exams.length }})</h4>
          <button type="button" class="s2220-button" :disabled="exams.length >= 99" @click="addExam"><PhPlus class="h-4 w-4" /> Adicionar exame</button>
        </div>
        <p class="s2220-help">Procedimentos da Tabela 27 do eSocial. Digite o código ou parte do nome e escolha na lista.</p>
        <p v-if="err('exams')" class="s2220-error mt-2">{{ err('exams') }}</p>
        <datalist id="s2220-procedures"><option v-for="p in procedureOptions" :key="p.code" :value="p.code">{{ p.code }} · {{ p.description }}</option></datalist>
        <p v-if="!exams.length" class="mt-3 rounded-lg border border-dashed border-app-border p-3 text-xs text-app-muted">Nenhum exame informado. O S-2220 exige ao menos um.</p>
        <div v-for="(exam, index) in exams" :key="exam.uuid || 'new-' + index" class="s2220-exam" :class="examIssues(exam.uuid).length || Object.keys(fieldErrors).some(k => k.startsWith(`exams.${index}.`)) ? 'has-error' : ''">
          <p class="mb-1 text-xs font-bold text-app-muted">Exame {{ index + 1 }}<span v-if="!exam.uuid"> · novo (salve para registrar)</span></p>
          <div class="s2220-grid">
            <label class="s2220-field"><span>Data do exame</span>
              <input v-model="exam.exam_date" type="date" :aria-invalid="!!err(`exams.${index}.exam_date`)" />
              <small v-if="err(`exams.${index}.exam_date`)" class="s2220-error">{{ err(`exams.${index}.exam_date`) }}</small></label>
            <label class="s2220-field"><span>Procedimento (código)</span>
              <input :value="exam.procedure_code" list="s2220-procedures" autocomplete="off" :aria-invalid="!!err(`exams.${index}.procedure_code`)" @input="onCodeInput(exam, $event.target.value)" @change="loadDescriptions([exam.procedure_code])" />
              <small v-if="err(`exams.${index}.procedure_code`)" class="s2220-error">{{ err(`exams.${index}.procedure_code`) }}</small></label>
            <label class="s2220-field"><span>Ordem (audiometria)</span>
              <select v-model="exam.exam_order"><option value="">—</option><option :value="1">Inicial</option><option :value="2">Sequencial</option></select></label>
            <label class="s2220-field"><span>Indicação de resultado</span>
              <select v-model="exam.result_indication"><option value="">—</option><option :value="1">Normal</option><option :value="2">Alterado</option><option :value="3">Estável</option><option :value="4">Agravamento</option></select></label>
            <label class="s2220-field sm:col-span-2"><span>Observação do procedimento</span>
              <input v-model="exam.observation" maxlength="999" :aria-invalid="!!err(`exams.${index}.observation`)" />
              <small v-if="err(`exams.${index}.observation`)" class="s2220-error">{{ err(`exams.${index}.observation`) }}</small></label>
          </div>
          <div class="mt-2 flex items-start justify-between gap-3">
            <p class="text-xs text-app-muted">{{ descriptions[exam.procedure_code] || (exam.procedure_code ? 'Código não encontrado na Tabela 27' : 'Informe o procedimento') }}</p>
            <button type="button" class="s2220-button" :aria-label="`Remover exame ${index + 1}`" @click="removeExam(index)"><PhTrash class="h-4 w-4" /></button>
          </div>
          <p v-for="(issue, i) in examIssues(exam.uuid)" :key="i" class="mt-1 text-xs text-app-warning">{{ issue.label }}: {{ issue.message }}</p>
        </div>
      </section>

      <!-- Barra de ações fixa: sempre visível no celular -->
      <div class="s2220-actions">
        <p v-if="saveError" class="text-xs text-app-danger" role="alert">{{ saveError }}</p>
        <p v-else-if="notice" class="text-xs text-app-success" role="status">{{ notice }}</p>
        <p v-else-if="dirty" class="text-xs text-app-warning">Alterações não salvas.</p>
        <div class="ml-auto flex gap-2">
          <button type="button" class="s2220-button" :disabled="saving" @click="back">Voltar</button>
          <button type="submit" class="s2220-button primary" :disabled="saving || !dirty">{{ saving ? 'Salvando...' : 'Salvar dados do S-2220' }}</button>
        </div>
      </div>
    </form>
  </section>
</template>

<style scoped>
.s2220-section { border:1px solid rgb(var(--color-border)); border-radius:1rem; background:rgb(var(--color-surface)); padding:1rem; }
.s2220-title { color:rgb(var(--color-text)); font-size:.9rem; font-weight:900; }
.s2220-help { color:rgb(var(--color-muted)); font-size:.78rem; line-height:1.35; margin-top:.25rem; }
.s2220-grid { display:grid; gap:.75rem; margin-top:.75rem; }
@media(min-width:640px){ .s2220-grid { grid-template-columns:repeat(2,minmax(0,1fr)); } }
.s2220-field { display:flex; flex-direction:column; gap:.35rem; min-width:0; }
.s2220-field span { color:rgb(var(--color-text)); font-size:.78rem; font-weight:700; }
.s2220-field input,.s2220-field select { width:100%; height:2.6rem; border:1px solid rgb(var(--color-border)); border-radius:.65rem; background:rgb(var(--color-bg)); color:rgb(var(--color-text)); padding:0 .7rem; font-size:16px; outline:none; }
@media(min-width:640px){ .s2220-field input,.s2220-field select { font-size:.85rem; } }
.s2220-field input:focus,.s2220-field select:focus { border-color:rgb(var(--color-primary)); box-shadow:0 0 0 3px rgb(var(--color-primary) / .10); }
.s2220-field [aria-invalid="true"] { border-color:rgb(var(--color-danger)); }
.s2220-error { color:rgb(var(--color-danger)); font-size:.72rem; }
.s2220-exam { margin-top:.75rem; padding:.75rem; border:1px solid rgb(var(--color-border)); border-radius:.85rem; background:rgb(var(--color-bg)); }
.s2220-exam.has-error { border-color:rgb(var(--color-warning) / .6); }
.s2220-button { display:inline-flex; align-items:center; gap:.35rem; padding:.5rem .75rem; min-height:2.5rem; border:1px solid rgb(var(--color-border)); border-radius:.65rem; background:rgb(var(--color-surface)); color:rgb(var(--color-text)); font-size:.78rem; font-weight:700; white-space:nowrap; }
.s2220-button:hover:not(:disabled) { border-color:rgb(var(--color-primary)); color:rgb(var(--color-primary)); }
.s2220-button.primary { background:rgb(var(--color-primary)); color:rgb(var(--color-on-primary)); border-color:rgb(var(--color-primary)); }
.s2220-button:disabled { opacity:.5; cursor:not-allowed; }
.s2220-actions { position:sticky; bottom:0; margin:0 -1.25rem -1.25rem; padding:.75rem 1.25rem; display:flex; flex-wrap:wrap; align-items:center; gap:.5rem; border-top:1px solid rgb(var(--color-border)); background:rgb(var(--color-surface)); }
@media(min-width:640px){ .s2220-actions { margin:0 -1.75rem -1.25rem; padding:.75rem 1.75rem; } }
</style>
