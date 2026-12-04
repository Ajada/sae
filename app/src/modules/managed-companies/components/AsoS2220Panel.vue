<script setup>
import { computed, nextTick, onBeforeUnmount, reactive, ref, watch } from 'vue'
import { PhArrowLeft, PhPlus, PhTrash, PhCheckCircle, PhWarningCircle, PhProhibit, PhCaretDown } from '@phosphor-icons/vue'
import ConfirmDialog from '@/shared/components/overlay/ConfirmDialog.vue'
import EsocialOperationHistory from './EsocialOperationHistory.vue'
import HomologationReadinessPanel from './HomologationReadinessPanel.vue'
import LoadingSpinner from '@/shared/components/feedback/LoadingSpinner.vue'
import S2220ReadinessBadge from './S2220ReadinessBadge.vue'
import { asoS2220Service, esocialReferenceService } from '../services/asoOperations.service'
import { EVENT_STATUS, buildHistory, resultOrigin, examKey, firstExamErrorIndex, examSummary, toggleExpanded } from '../utils/s2220Tracking'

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
// Accordion dos exames: só um expandido; recolher não salva, não descarta e não altera dados.
const expandedKey = ref(null)
function toggleExam(exam) { expandedKey.value = toggleExpanded(expandedKey.value, examKey(exam)) }
function hasExamError(exam, index) { return examIssues(exam.uuid).length > 0 || Object.keys(fieldErrors.value).some(k => k.startsWith(`exams.${index}.`)) }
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
  expandedKey.value = null // exames salvos começam recolhidos (resumo atualizado)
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
async function addExam() {
  const exam = { uuid: null, exam_date: props.aso?.performed_at ? String(props.aso.performed_at).slice(0, 10) : '', procedure_code: '', observation: '', exam_order: '', result_indication: '' }
  const key = examKey(exam)
  exams.value.push(exam)
  expandedKey.value = key // abre o novo e recolhe os demais
  await nextTick()
  document.getElementById(`exam-date-${key}`)?.focus()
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
      const failed = exams.value[firstExamErrorIndex(fieldErrors.value)]
      if (failed) expandedKey.value = examKey(failed) // abre o exame com erro, sem perder o que foi digitado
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

// PR 4: conferência LOCAL da assinatura. Não transmite, não baixa nem exibe o XML assinado.
const signing = ref(false)
const signResult = ref(null)
const signError = ref('')
const SIGN_STATUS = {
  data_incomplete: { text: 'Dados incompletos', cls: 'text-app-warning' },
  blocked: { text: 'Geração bloqueada', cls: 'text-app-muted' },
  xml_valid: { text: 'XML estruturalmente válido · sem credencial apta para assinar', cls: 'text-app-warning' },
  signature_failed: { text: 'Falha na assinatura', cls: 'text-app-danger' },
  signature_verified_locally: { text: 'Assinatura verificada localmente', cls: 'text-app-success' },
}
const signStatus = computed(() => SIGN_STATUS[signResult.value?.status] ?? null)
const failedSignChecks = computed(() => Object.values(signResult.value?.checks ?? {}).filter(c => !c.ok))
async function checkSignature() {
  if (dirty.value) { signError.value = 'Salve as alterações antes de conferir a assinatura.'; return }
  signing.value = true; signError.value = ''; signResult.value = null
  try { signResult.value = await asoS2220Service(props.companyUuid, props.linkUuid, props.aso.uuid).signatureCheck() }
  catch (e) { signError.value = e?.response?.status === 429 ? 'Muitas conferências seguidas. Aguarde um minuto.' : (e?.response?.data?.message || 'Não foi possível conferir a assinatura.') }
  finally { signing.value = false }
}
defineExpose({ back, dirty })

// PR 5/6: acompanhamento do evento (preparação, integridade, SIMULAÇÕES de envio e de consulta).
// Nenhuma ação desta tela transmite ou consulta o eSocial.
const tracking = ref(null)
const trackingError = ref('')
const trackingNotice = ref('')
const preparing = ref(false)
const simulating = ref(false)
const querying = ref(false)
const scenario = ref('received')
const queryScenario = ref('accepted')
const prepareIssue = ref(null)
const replaceDialog = reactive({ open: false, loading: false, error: '' })
const TONE = { primary: 'text-app-primary', warning: 'text-app-warning', success: 'text-app-success', danger: 'text-app-danger', muted: 'text-app-muted' }
const statusOf = e => EVENT_STATUS[e?.status] ?? { text: e?.status ?? '—', tone: 'muted' }
const latestEvent = computed(() => tracking.value?.events?.find(e => e.status !== 'superseded') ?? null)
const previousEvents = computed(() => (tracking.value?.events ?? []).filter(e => e.status === 'superseded'))
const history = computed(() => buildHistory(latestEvent.value))
const origin = computed(() => resultOrigin(latestEvent.value))
const integrity = computed(() => latestEvent.value?.integrity ?? null)
const reconciliation = computed(() => latestEvent.value?.reconciliation ?? null)
const canPrepareRole = computed(() => tracking.value?.permissions?.prepare !== false)
const replaceable = computed(() => ['prepared', 'send_failed'].includes(latestEvent.value?.status))
const canPrepare = computed(() => !preparing.value && !dirty.value && readiness.value?.status === 'ready' && canPrepareRole.value
  && (!latestEvent.value || latestEvent.value.status === 'rejected'))
const canReplace = computed(() => replaceable.value && integrity.value?.status === 'diverged' && !dirty.value && canPrepareRole.value)
const service = () => asoS2220Service(props.companyUuid, props.linkUuid, props.aso.uuid)
const tooMany = e => e?.response?.status === 429
async function loadTracking() {
  trackingError.value = ''
  try { tracking.value = await service().events() }
  catch { trackingError.value = 'Não foi possível carregar o acompanhamento do evento.' }
}
async function prepareEvent() {
  preparing.value = true; trackingError.value = ''; trackingNotice.value = ''; prepareIssue.value = null
  try { const r = await service().prepareEvent(); tracking.value = r; trackingNotice.value = r.message }
  catch (e) {
    if (e?.response?.status === 422) { prepareIssue.value = e.response.data; tracking.value = e.response.data }
    else trackingError.value = tooMany(e) ? 'Muitas solicitações. Aguarde um minuto.' : (e?.response?.status === 403 ? 'Sem permissão para preparar eventos.' : 'Não foi possível preparar o evento.')
  } finally { preparing.value = false }
}
async function simulateSend() {
  if (!latestEvent.value) return
  simulating.value = true; trackingError.value = ''; trackingNotice.value = ''
  try { const r = await service().simulateEvent(latestEvent.value.uuid, scenario.value); tracking.value = r; trackingNotice.value = r.message }
  catch (e) { trackingError.value = tooMany(e) ? 'Muitas simulações seguidas. Aguarde um minuto.' : 'Não foi possível simular.' }
  finally { simulating.value = false }
}
async function simulateQuery() {
  if (!latestEvent.value) return
  querying.value = true; trackingError.value = ''; trackingNotice.value = ''
  try { const r = await service().simulateQuery(latestEvent.value.uuid, queryScenario.value); tracking.value = r; trackingNotice.value = r.message }
  catch (e) { trackingError.value = tooMany(e) ? 'Muitas simulações seguidas. Aguarde um minuto.' : 'Não foi possível simular a consulta.' }
  finally { querying.value = false }
}
// PR 7: conferência pré-envio (somente leitura) e ação de envio — o servidor a mantém BLOQUEADA nesta versão.
const preflight = ref(null)
const preflightLoading = ref(false)
const transmitDialog = reactive({ open: false, loading: false, error: '' })
async function loadPreflight() {
  if (!latestEvent.value) return
  preflightLoading.value = true; trackingError.value = ''
  try { preflight.value = await service().transmissionCheck(latestEvent.value.uuid) }
  catch (e) { trackingError.value = tooMany(e) ? 'Muitas conferências seguidas. Aguarde um minuto.' : 'Não foi possível conferir o envio.' }
  finally { preflightLoading.value = false }
}
async function confirmTransmit() {
  transmitDialog.loading = true; transmitDialog.error = ''
  try { await service().transmit(latestEvent.value.uuid); transmitDialog.open = false; await loadTracking() }
  catch (e) {
    transmitDialog.error = e?.response?.data?.message || 'Não foi possível transmitir.'
    if (e?.response?.data?.checks) preflight.value = e.response.data
  } finally { transmitDialog.loading = false }
}
watch(() => latestEvent.value?.uuid, () => { preflight.value = null })
async function confirmReplace() {
  replaceDialog.loading = true; replaceDialog.error = ''
  try {
    const r = await service().replaceEvent(latestEvent.value.uuid)
    tracking.value = r; trackingNotice.value = r.message; replaceDialog.open = false
  } catch (e) {
    replaceDialog.error = e?.response?.data?.message || 'Não foi possível substituir a preparação.'
    if (e?.response?.data?.events) tracking.value = e.response.data
  } finally { replaceDialog.loading = false }
}
const shortDate = d => d ? new Date(d).toLocaleString('pt-BR') : '—'

watch(() => props.aso?.uuid, () => { load(); loadTracking() }, { immediate: true })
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

      <!-- PR 5/6: acompanhamento do evento. Sem transmissão nem consulta real: ações apenas preparam ou SIMULAM. -->
      <section class="s2220-section" aria-live="polite">
        <h4 class="s2220-title">Evento S-2220 e acompanhamento</h4>
        <p class="mt-2 rounded-lg border border-app-warning/30 bg-app-warning/10 p-2 text-xs font-semibold text-app-warning">
          Transmissão e consulta reais ao eSocial desabilitadas nesta versão. As simulações rodam só no S.A.E e não alteram a situação do evento.
        </p>
        <p v-if="trackingError" class="mt-2 text-xs text-app-danger" role="alert">{{ trackingError }}</p>
        <p v-if="trackingNotice" class="mt-2 text-xs text-app-success" role="status">{{ trackingNotice }}</p>
        <div v-if="prepareIssue" class="mt-2 rounded-lg border border-app-border p-2 text-xs">
          <p class="font-bold text-app-warning">Pendência para preparar o evento: {{ prepareIssue.message }}</p>
          <p v-if="prepareIssue.details?.reasons?.length" class="mt-1 text-app-muted">Motivos: {{ prepareIssue.details.reasons.join(', ') }}</p>
        </div>

        <div v-if="!latestEvent" class="mt-3 flex flex-wrap items-center justify-between gap-2">
          <p class="text-xs text-app-muted">
            {{ readiness.status === 'ready' ? 'Dados completos. Nenhum evento preparado.' : 'Dados pendentes: complete o S-2220 para preparar o evento.' }}
            Preparar = gerar, assinar com a credencial autorizada e guardar cifrado (sem enviar).
          </p>
          <button type="button" class="s2220-button" :disabled="!canPrepare" @click="prepareEvent">{{ preparing ? 'Preparando...' : 'Preparar evento' }}</button>
        </div>

        <div v-else class="mt-3 space-y-3 text-xs">
          <div class="flex flex-wrap items-center justify-between gap-2">
            <p class="font-bold" :class="TONE[statusOf(latestEvent).tone]">{{ statusOf(latestEvent).text }}</p>
            <span class="rounded-full border border-app-border px-2 py-0.5 font-bold" :class="origin?.code === 'official' ? 'text-app-success' : 'text-app-muted'">Origem: {{ origin?.text }}</span>
          </div>
          <dl class="grid grid-cols-1 gap-1 text-app-muted sm:grid-cols-2">
            <div>Identificador: <strong class="break-all text-app-text">{{ latestEvent.event_id }}</strong></div>
            <div>Destino previsto: <strong class="text-app-text">Produção restrita (tpAmb {{ latestEvent.environment }})</strong></div>
            <div>Preparado em: {{ shortDate(latestEvent.prepared_at) }}</div>
            <div>Certificado: {{ latestEvent.certificate?.label ?? '—' }}</div>
            <div class="sm:col-span-2 break-all">Hash do XML assinado: {{ latestEvent.xml_sha256?.slice(0, 24) }}…</div>
            <div v-if="latestEvent.last_protocol">Protocolo do lote: <span class="break-all">{{ latestEvent.last_protocol }}</span></div>
            <div v-if="latestEvent.received_at">Lote recebido em: {{ shortDate(latestEvent.received_at) }}</div>
            <div v-if="latestEvent.receipt_number && latestEvent.result_source === 'official'" class="sm:col-span-2">
              Recibo oficial: <strong class="break-all text-app-success">{{ latestEvent.receipt_number }}</strong>
              <span v-if="latestEvent.duplicate_receipt"> (evento já recebido antes; recibo original)</span>
            </div>
            <div v-if="latestEvent.processed_at">Processado pelo eSocial em: {{ shortDate(latestEvent.processed_at) }}</div>
            <div v-if="latestEvent.last_queried_at">Última consulta oficial: {{ shortDate(latestEvent.last_queried_at) }}</div>
          </dl>

          <!-- Divergência entre o evento preparado e os dados atuais -->
          <div v-if="integrity" class="rounded-lg border p-2" :class="integrity.status === 'in_sync' ? 'border-app-border' : 'border-app-warning/50 bg-app-warning/5'">
            <p v-if="integrity.status === 'in_sync'" class="text-app-success">O evento preparado confere com os dados atuais do ASO.</p>
            <template v-else-if="integrity.status === 'diverged'">
              <p class="font-bold text-app-warning">Os dados do ASO mudaram depois da preparação. Este XML não será enviado.</p>
              <p class="mt-1 text-app-muted">Alterado: {{ integrity.labels.join(' · ') }}</p>
              <p v-if="replaceable" class="mt-1 text-app-muted">O evento ainda não foi enviado: substitua a preparação. O evento atual fica preservado no histórico.</p>
              <p v-else class="mt-1 text-app-muted">O evento já saiu do S.A.E ou tem resultado. Não será substituído automaticamente: a correção exigirá retificação (etapa futura).</p>
              <div v-if="replaceable" class="mt-2 flex justify-end">
                <button type="button" class="s2220-button" :disabled="!canReplace" @click="replaceDialog.open = true; replaceDialog.error = ''">Substituir preparação</button>
              </div>
            </template>
            <p v-else-if="integrity.status === 'current_incomplete'" class="text-app-warning">Os dados atuais do S-2220 estão incompletos; não é possível conferir nem enviar este evento.</p>
            <p v-else class="text-app-muted">Não foi possível conferir o evento com os dados atuais.</p>
          </div>

          <!-- Conciliação de resultado desconhecido -->
          <div v-if="reconciliation?.required" class="rounded-lg border border-app-danger/40 bg-app-danger/5 p-2">
            <p class="font-bold text-app-danger">Intervenção necessária: o resultado do envio é desconhecido.</p>
            <p class="mt-1 text-app-muted">{{ reconciliation.protocol_known ? 'Há protocolo de envio: o resultado pode ser consultado quando a consulta oficial for autorizada.' : 'Não há protocolo de envio: a consulta por protocolo não é possível.' }}
              Nenhum reenvio automático será feito e nenhum resultado é presumido.</p>
            <ul class="mt-1 space-y-0.5 text-app-muted"><li v-for="o in reconciliation.options" :key="o.code">• {{ o.description }}</li></ul>
          </div>

          <p class="text-app-muted">Validação oficial: {{ latestEvent.official_validation === 'accepted' ? 'aceito com recibo' : latestEvent.official_validation === 'rejected' ? 'rejeitado' : 'não realizada' }}.</p>
          <div v-if="latestEvent.status === 'rejected'" class="flex justify-end">
            <button type="button" class="s2220-button" :disabled="!canPrepare" @click="prepareEvent">Preparar novo evento</button>
          </div>

          <!-- Simulações locais (nada sai da máquina) -->
          <div class="grid gap-2 border-t border-app-border pt-2 sm:grid-cols-2">
            <div class="flex flex-col gap-2">
              <label class="s2220-field"><span>Simular envio — cenário</span>
                <select v-model="scenario"><option v-for="(label, key) in tracking?.simulation_scenarios ?? {}" :key="key" :value="key">{{ label }}</option></select></label>
              <button type="button" class="s2220-button justify-center" :disabled="simulating" @click="simulateSend">{{ simulating ? 'Simulando...' : 'Simular envio (local)' }}</button>
            </div>
            <div class="flex flex-col gap-2">
              <label class="s2220-field"><span>Simular consulta — cenário</span>
                <select v-model="queryScenario"><option v-for="(label, key) in tracking?.query_simulation_scenarios ?? {}" :key="key" :value="key">{{ label }}</option></select></label>
              <button type="button" class="s2220-button justify-center" :disabled="querying" @click="simulateQuery">{{ querying ? 'Simulando...' : 'Simular consulta (local)' }}</button>
            </div>
          </div>

          <!-- PR 7: envio controlado — conferência pré-envio e ação REAL indisponível nesta versão -->
          <div class="rounded-lg border border-app-border p-2">
            <div class="flex flex-wrap items-center justify-between gap-2">
              <p class="font-bold text-app-text">Envio ao eSocial (produção restrita)</p>
              <button type="button" class="s2220-button" :disabled="preflightLoading" :aria-expanded="!!preflight" aria-controls="s2220-preflight" @click="loadPreflight">
                {{ preflightLoading ? 'Conferindo...' : 'Conferir antes de enviar' }}</button>
            </div>
            <p class="mt-1 text-app-muted">A conferência é feita no S.A.E e não acessa o eSocial.</p>
            <div v-if="preflight" id="s2220-preflight" class="mt-2 space-y-2">
              <dl class="grid grid-cols-1 gap-1 text-app-muted sm:grid-cols-2">
                <div>Destino: <strong class="text-app-text">{{ preflight.summary.destination }}</strong></div>
                <div>Servidor: <span class="break-all">{{ preflight.summary.endpoint_host || '—' }}</span></div>
                <div class="sm:col-span-2">Credencial: <strong class="text-app-text">{{ preflight.summary.credential?.label ?? '—' }}</strong>
                  <span v-if="preflight.summary.credential"> · {{ preflight.summary.credential.subject_cn }} · válido até {{ preflight.summary.credential.valid_until }} · {{ preflight.summary.credential.usage_type === 'own' ? 'uso próprio' : 'representação' }}</span></div>
              </dl>
              <ul class="space-y-1" aria-label="Itens da conferência pré-envio">
                <li v-for="c in preflight.checks" :key="c.code" class="flex gap-2">
                  <PhCheckCircle v-if="c.ok" class="mt-0.5 h-4 w-4 shrink-0 text-app-success" aria-label="Conferido" />
                  <PhProhibit v-else class="mt-0.5 h-4 w-4 shrink-0 text-app-danger" aria-label="Pendente" />
                  <span><strong class="text-app-text">{{ c.label }}:</strong> <span class="text-app-muted">{{ c.message }}</span></span>
                </li>
              </ul>
              <div class="flex flex-wrap items-center justify-end gap-2">
                <span v-if="!preflight.ready" class="text-app-muted">Envio real indisponível nesta versão.</span>
                <!-- Só habilita com TODOS os itens conferidos (nunca nesta versão); o servidor confere de novo. -->
                <button type="button" class="s2220-button" :disabled="!preflight.ready" @click="transmitDialog.open = true; transmitDialog.error = ''">
                  {{ preflight.ready ? 'Transmitir' : 'Transmitir (indisponível nesta versão)' }}</button>
              </div>
            </div>
          </div>

          <!-- PR 8: diagnóstico administrativo de prontidão para homologação (somente leitura) -->
          <HomologationReadinessPanel v-if="tracking?.permissions?.homologation_admin" :company-uuid="companyUuid" :link-uuid="linkUuid" :aso-uuid="aso.uuid" />

          <!-- Histórico de tentativas e consultas (PR 7: linhas compactas com detalhes expansíveis) -->
          <EsocialOperationHistory :items="history" />

          <details v-if="previousEvents.length" class="text-app-muted">
            <summary class="cursor-pointer font-bold">Preparações anteriores ({{ previousEvents.length }})</summary>
            <ul class="mt-1 space-y-1"><li v-for="p in previousEvents" :key="p.uuid" class="break-all">{{ p.event_id }} · substituída em {{ shortDate(p.superseded_at) }} · hash {{ p.xml_sha256?.slice(0, 16) }}…</li></ul>
          </details>
        </div>
        <ConfirmDialog :open="transmitDialog.open" title="Transmitir S-2220 à produção restrita" :loading="transmitDialog.loading" :error="transmitDialog.error"
          confirm-label="Transmitir" tone="danger" :message="`Evento ${latestEvent?.event_id ?? ''} será enviado ao eSocial (${preflight?.summary?.destination ?? ''}) com a credencial ${preflight?.summary?.credential?.label ?? ''}. Recibo só com o retorno oficial do processamento.`"
          @confirm="confirmTransmit" @cancel="transmitDialog.open = false" />
        <ConfirmDialog :open="replaceDialog.open" title="Substituir preparação do S-2220" :loading="replaceDialog.loading" :error="replaceDialog.error"
          confirm-label="Substituir" :message="`O evento ${latestEvent?.event_id ?? ''} não foi enviado e será preservado no histórico como substituído. Um novo evento será gerado e assinado com os dados atuais. Nada será enviado ao eSocial.`"
          @confirm="confirmReplace" @cancel="replaceDialog.open = false" />
      </section>

      <!-- PR 4: conferência local da assinatura (sem transmissão) -->
      <section class="s2220-section" aria-live="polite">
        <div class="flex flex-wrap items-center justify-between gap-3">
          <h4 class="s2220-title">Assinatura digital (conferência local)</h4>
          <button type="button" class="s2220-button" :disabled="signing || readiness.status !== 'ready'" @click="checkSignature">
            {{ signing ? 'Conferindo...' : 'Conferir assinatura' }}
          </button>
        </div>
        <p class="s2220-help">Gera o XML, assina com o certificado autorizado para a empresa e verifica a assinatura, tudo no S.A.E. Nada é enviado ao eSocial e o XML não é exibido nem baixado.</p>
        <p v-if="readiness.status !== 'ready'" class="mt-2 text-xs font-bold text-app-warning">Dados incompletos: complete o S-2220 para conferir a assinatura.</p>
        <p v-if="signError" class="mt-2 text-xs text-app-danger" role="alert">{{ signError }}</p>
        <div v-if="signResult" class="mt-3 rounded-lg border border-app-border p-3 text-xs">
          <div class="flex flex-wrap items-center justify-between gap-2">
            <p class="font-bold" :class="signStatus?.cls">{{ signStatus?.text ?? signResult.status }}</p>
            <span class="rounded-full border border-app-border px-2 py-0.5 font-bold text-app-muted">Origem: conferência local</span>
          </div>
          <p v-if="signResult.message" class="mt-1 text-app-muted">{{ signResult.message }}</p>
          <template v-if="signResult.status === 'signature_verified_locally'">
            <p class="mt-1 text-app-muted">Evento {{ signResult.event_id }} · certificado {{ signResult.certificate?.subject_cn }}</p>
            <p class="mt-1 text-app-muted">Autorização: {{ signResult.authorization?.local_check === 'titularity_checked_locally' ? 'titularidade conferida localmente' : 'procuração conferida por gestor' }}.</p>
          </template>
          <ul v-if="failedSignChecks.length" class="mt-2 space-y-1 text-app-danger">
            <li v-for="(c, i) in failedSignChecks" :key="i">• {{ c.message }}</li>
          </ul>
          <p class="mt-2 text-app-muted">Não é validação oficial: a cadeia ICP-Brasil e a aceitação pelo eSocial não são verificadas nesta etapa.</p>
        </div>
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
        <ul class="mt-3 space-y-2">
          <li v-for="(exam, index) in exams" :key="examKey(exam)" class="s2220-exam" :class="hasExamError(exam, index) ? 'has-error' : ''">
            <div class="flex items-center gap-2">
              <button :id="`exam-head-${examKey(exam)}`" type="button" class="s2220-exam-head" :aria-expanded="expandedKey === examKey(exam)"
                :aria-controls="`exam-panel-${examKey(exam)}`" @click="toggleExam(exam)">
                <span class="shrink-0 font-bold text-app-text">{{ examSummary(exam, descriptions).date }}</span>
                <span class="shrink-0 rounded-md border border-app-border px-1.5 font-mono text-app-text">{{ examSummary(exam, descriptions).code }}</span>
                <span class="min-w-0 flex-1 truncate text-app-muted" :title="examSummary(exam, descriptions).name">{{ examSummary(exam, descriptions).name }}</span>
                <span v-if="!exam.uuid" class="shrink-0 text-app-primary">novo</span>
                <PhWarningCircle v-if="hasExamError(exam, index)" class="h-4 w-4 shrink-0 text-app-warning" aria-label="Exame com pendência" />
                <PhCaretDown class="h-4 w-4 shrink-0 transition-transform" :class="expandedKey === examKey(exam) ? 'rotate-180' : ''" aria-hidden="true" />
              </button>
              <button type="button" class="s2220-button" :aria-label="`Remover exame ${index + 1}`" @click="removeExam(index)"><PhTrash class="h-4 w-4" /></button>
            </div>
            <div v-show="expandedKey === examKey(exam)" :id="`exam-panel-${examKey(exam)}`" role="region" :aria-labelledby="`exam-head-${examKey(exam)}`">
              <p class="mt-2 text-xs text-app-text"><span class="font-bold">Exame {{ index + 1 }}</span><span v-if="!exam.uuid" class="text-app-muted"> · novo (salve para registrar)</span>
                — {{ descriptions[exam.procedure_code] || (exam.procedure_code ? 'Código não encontrado na Tabela 27' : 'Informe o procedimento') }}</p>
              <div class="s2220-grid">
                <label class="s2220-field"><span>Data do exame</span>
                  <input :id="`exam-date-${examKey(exam)}`" v-model="exam.exam_date" type="date" :aria-invalid="!!err(`exams.${index}.exam_date`)" />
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
            </div>
            <p v-for="(issue, i) in examIssues(exam.uuid)" :key="i" class="mt-1 text-xs text-app-warning">{{ issue.label }}: {{ issue.message }}</p>
          </li>
        </ul>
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
.s2220-exam { padding:.5rem .75rem; border:1px solid rgb(var(--color-border)); border-radius:.85rem; background:rgb(var(--color-bg)); }
.s2220-exam.has-error { border-color:rgb(var(--color-warning) / .6); }
.s2220-exam-head { display:flex; flex:1; min-width:0; align-items:center; gap:.5rem; min-height:2.5rem; padding:.25rem .35rem; border-radius:.55rem; font-size:.78rem; text-align:left; }
.s2220-exam-head:hover { background:rgb(var(--color-primary) / .06); }
.s2220-exam-head:focus-visible { outline:2px solid rgb(var(--color-primary)); outline-offset:2px; }
.s2220-button { display:inline-flex; align-items:center; gap:.35rem; padding:.5rem .75rem; min-height:2.5rem; border:1px solid rgb(var(--color-border)); border-radius:.65rem; background:rgb(var(--color-surface)); color:rgb(var(--color-text)); font-size:.78rem; font-weight:700; white-space:nowrap; }
.s2220-button:hover:not(:disabled) { border-color:rgb(var(--color-primary)); color:rgb(var(--color-primary)); }
.s2220-button.primary { background:rgb(var(--color-primary)); color:rgb(var(--color-on-primary)); border-color:rgb(var(--color-primary)); }
.s2220-button:disabled { opacity:.5; cursor:not-allowed; }
.s2220-actions { position:sticky; bottom:0; margin:0 -1.25rem -1.25rem; padding:.75rem 1.25rem; display:flex; flex-wrap:wrap; align-items:center; gap:.5rem; border-top:1px solid rgb(var(--color-border)); background:rgb(var(--color-surface)); }
@media(min-width:640px){ .s2220-actions { margin:0 -1.75rem -1.25rem; padding:.75rem 1.75rem; } }
</style>
