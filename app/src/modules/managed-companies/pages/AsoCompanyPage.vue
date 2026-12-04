<script setup>
import { computed, nextTick, onBeforeUnmount, onMounted, reactive, ref, watch } from 'vue'
import { useRoute, useRouter } from 'vue-router'
import { PhArrowLeft, PhMagnifyingGlass, PhPlus, PhX, PhClipboardText } from '@phosphor-icons/vue'
import PageHeader from '@/shared/components/layout/PageHeader.vue'
import ContentCard from '@/shared/components/cards/ContentCard.vue'
import BaseButton from '@/shared/components/buttons/BaseButton.vue'
import LoadingSpinner from '@/shared/components/feedback/LoadingSpinner.vue'
import SaeViewToggle from '../components/SaeViewToggle.vue'
import AsoS2220Panel from '../components/AsoS2220Panel.vue'
import S2220ReadinessBadge from '../components/S2220ReadinessBadge.vue'
import AsoRowActions from '../components/AsoRowActions.vue'
import ConfirmDialog from '@/shared/components/overlay/ConfirmDialog.vue'
import { useTeamMemberStore } from '../stores/teamMember.store'
import { asoService } from '../services/asoOperations.service'

const route = useRoute()
const router = useRouter()
const store = useTeamMemberStore()
const companyUuid = computed(() => String(route.params.companyUuid))
const people = computed(() => store.items ?? [])
const pagination = computed(() => store.pagination ?? { currentPage: 1, lastPage: 1, total: 0 })
const search = ref(String(route.query.search || ''))
const viewMode = ref('table')
const selectedPersonId = ref(String(route.query.employee || ''))
const selectedLinkId = ref(String(route.query.link || ''))
const drawerOpen = ref(false)
const drawerBusy = ref(false)
const saving = ref(false)
const error = ref('')
const notice = ref('')
const asoRecords = ref([])
// Padrão "Não transmitido": a declaração de lançamento no portal deve ser uma escolha explícita.
const defaultAsoForm = () => ({ exam_type:'periodico', performed_at:'', next_due_at:'', esocial_submitted:false, receipt_number:'', notes:'' })
const asoForm = reactive(defaultAsoForm())
const lastCreatedAso = ref(null)

// Drawer único: 'list' (vínculos, histórico, novo ASO) ou 's2220' (complementação de um ASO).
const drawerView = ref('list')
const s2220Aso = ref(null)
const s2220Dirty = ref(false)
const panelRef = ref(null)
const drawerHeading = ref(null)
const drawerBody = ref(null)
let opener = null

const key = item => String(item?.uuid ?? item?.id ?? '')
const dateLabel = d => d ? String(d).slice(0,10).split('-').reverse().join('/') : '—'
const examName = type => ({admissional:'Admissional',periodico:'Periódico',retorno:'Retorno ao trabalho',mudanca_risco:'Mudança de riscos ocupacionais',monitoracao_pontual:'Monitoração pontual',demissional:'Demissional'})[type] ?? type
const dueRequired = type => !['demissional','monitoracao_pontual'].includes(type)
// Situação declarada pelo operador. Não é confirmação oficial: a transmissão pelo S.A.E (com recibo do eSocial)
// será exibida em campo próprio quando existir.
const esocialStatus = aso => aso.esocial_submitted === true
  ? { text:'Declarado no portal', cls:'manual', title:'Informado manualmente pelo operador. Não é confirmação de transmissão pelo S.A.E.' }
  : aso.esocial_submitted === false
    ? { text:'Não transmitido', cls:'off', title:'Sem envio registrado.' }
    : { text:'Não informado', cls:'off', title:'Situação de envio desconhecida (ex.: ASO importado de planilha).' }
const orderedLinks = person => [...(person?.links || [])].sort((a,b) => Number(Boolean(a.terminated_at)) - Number(Boolean(b.terminated_at)) || String(b.admitted_at || '').localeCompare(String(a.admitted_at || '')))
const currentLink = person => orderedLinks(person).find(l => !l.terminated_at) || null
const situation = person => { const link=currentLink(person); return !link ? 'Desligado' : link.is_away ? 'Afastado' : 'Ativo' }
const selectedPerson = computed(() => people.value.find(p => key(p) === selectedPersonId.value) ?? null)
const selectedLink = computed(() => orderedLinks(selectedPerson.value).find(l => key(l) === selectedLinkId.value) ?? null)
const selectedLinks = computed(() => orderedLinks(selectedPerson.value))
const apiError = e => e?.response?.status === 422 && e?.response?.data?.errors
  ? 'Verifique os campos: ' + Object.values(e.response.data.errors).flat().join(' ')
  : e?.response?.data?.message || e?.message || 'Não foi possível concluir a operação.'

async function load(page=1) {
  error.value = ''
  store.setFilters({managed_company_uuid:companyUuid.value, search:search.value.trim(), multiple_links:0, history_only:0, page})
  try {
    await store.fetchItems()
    if (store.error) throw new Error(store.error)
  } catch(e) { error.value=apiError(e) }
}
async function openPerson(person, preferredLink=null) {
  opener = document.activeElement
  selectedPersonId.value=key(person)
  const link=preferredLink || currentLink(person) || orderedLinks(person)[0] || null
  selectedLinkId.value=key(link)
  drawerView.value='list'; notice.value=''; lastCreatedAso.value=null
  drawerOpen.value=true
  await loadAsos()
}
async function selectLink(link) { selectedLinkId.value=key(link); notice.value=''; lastCreatedAso.value=null; await loadAsos() }
async function loadAsos() {
  asoRecords.value=[]
  if (!selectedLink.value) return
  drawerBusy.value=true; error.value=''
  try {
    const result=await asoService(companyUuid.value, selectedLinkId.value).list()
    const payload=result?.data?.data ? result.data : result
    asoRecords.value=Array.isArray(payload?.data) ? payload.data : Array.isArray(payload) ? payload : []
  } catch(e) { error.value=apiError(e) }
  finally { drawerBusy.value=false }
}
async function scrollTopAndFocus(target) {
  await nextTick()
  drawerBody.value?.scrollTo?.({ top: 0 })
  target?.focus?.()
}
function openS2220(aso) {
  s2220Aso.value=aso; s2220Dirty.value=false; drawerView.value='s2220'; notice.value=''
  scrollTopAndFocus(null)
}
function backToList() {
  const uuid=key(s2220Aso.value)
  drawerView.value='list'; s2220Aso.value=null; s2220Dirty.value=false
  nextTick(() => document.querySelector(`[data-s2220-open="${uuid}"]`)?.focus())
}
function onS2220Saved({uuid, summary}) { const row=asoRecords.value.find(a => key(a) === uuid); if (row) row.s2220=summary }
function closeDrawer() {
  if (saving.value) return
  if (drawerView.value === 's2220' && s2220Dirty.value && !window.confirm('Há alterações não salvas no S-2220. Fechar e descartar?')) return
  drawerOpen.value=false; drawerView.value='list'; s2220Aso.value=null; s2220Dirty.value=false
  nextTick(() => opener?.focus?.())
}
function onKeydown(event) {
  if (event.key !== 'Escape' || !drawerOpen.value || cancelDialog.open || event.defaultPrevented) return
  event.preventDefault()
  if (drawerView.value === 's2220') panelRef.value?.back()
  else closeDrawer()
}
async function saveAso() {
  if (!selectedLink.value) return
  saving.value=true; error.value=''; notice.value=''; lastCreatedAso.value=null
  try {
    const result=await asoService(companyUuid.value, selectedLinkId.value).create({
      ...asoForm,
      next_due_at:asoForm.exam_type === 'demissional' ? null : (asoForm.next_due_at || null),
      receipt_number:asoForm.esocial_submitted ? (asoForm.receipt_number || null) : null,
      notes:asoForm.notes || null,
    })
    Object.assign(asoForm, defaultAsoForm())
    notice.value='ASO registrado. Complete os dados do S-2220 quando tiver o atestado em mãos.'
    await loadAsos()
    lastCreatedAso.value=asoRecords.value.find(a => key(a) === key(result?.aso)) ?? null
    scrollTopAndFocus(null)
  } catch(e) { error.value=apiError(e) }
  finally { saving.value=false }
}
// PR 7: cancelamento LÓGICO de ASO (justificativa obrigatória; o servidor aplica as regras e audita).
const cancelDialog = reactive({ open: false, aso: null, loading: false, error: '' })
const cancelledOpen = ref(false)
const cancelledList = ref([])
const cancelledLoading = ref(false)
const cancelTarget = computed(() => cancelDialog.aso)
function rowActions(aso) {
  const c = aso.cancellation ?? { allowed: false, message: 'Indisponível' }
  return [
    { key: 'complete', text: 'Completar S-2220' },
    { key: 'cancel', text: 'Cancelar ASO', danger: true, disabled: !c.allowed,
      hint: c.allowed ? (c.requires_portal_acknowledgement ? 'Declarado no portal: exige confirmação adicional' : null) : c.message },
  ]
}
function onRowAction(aso, action) {
  if (action === 'complete') return openS2220(aso)
  if (action === 'cancel') { cancelDialog.aso = aso; cancelDialog.error = ''; cancelDialog.open = true }
}
async function confirmCancel(reason) {
  const aso = cancelDialog.aso
  if (!aso) return
  cancelDialog.loading = true; cancelDialog.error = ''
  try {
    const result = await asoService(companyUuid.value, selectedLinkId.value).cancel(key(aso), reason, !!aso.cancellation?.requires_portal_acknowledgement)
    cancelDialog.open = false; cancelDialog.aso = null
    notice.value = result.message + (result.invalidated_events?.length ? ' A preparação do evento S-2220 foi invalidada (preservada no histórico).' : '')
    await Promise.all([loadAsos(), store.fetchItems()])           // histórico e indicadores recalculados no servidor
    if (cancelledOpen.value) await loadCancelled()
  } catch (e) { cancelDialog.error = e?.response?.data?.message || apiError(e) }
  finally { cancelDialog.loading = false }
}
async function loadCancelled() {
  cancelledLoading.value = true
  try { cancelledList.value = await asoService(companyUuid.value, selectedLinkId.value).cancelled() }
  catch (e) { error.value = apiError(e) }
  finally { cancelledLoading.value = false }
}
async function toggleCancelled() { cancelledOpen.value = !cancelledOpen.value; if (cancelledOpen.value) await loadCancelled() }
watch(selectedLinkId, () => { cancelledOpen.value = false; cancelledList.value = [] })
const dateTimeLabel = d => d ? new Date(d).toLocaleString('pt-BR') : '—'
function toTeam() { router.push({name:'managed-company-team',params:{companyUuid:companyUuid.value}}) }
async function initialLoad() {
  await load()
  const person=people.value.find(p => key(p) === String(route.query.employee || ''))
  if (person) {
    const link=orderedLinks(person).find(l => key(l) === String(route.query.link || ''))
    await openPerson(person,link)
  }
}
// Bloqueia o scroll da página por trás do drawer e leva o foco ao título ao abrir.
watch(drawerOpen, open => {
  document.body.style.overflow = open ? 'hidden' : ''
  if (open) scrollTopAndFocus(drawerHeading.value)
})
onMounted(() => { window.addEventListener('keydown', onKeydown); initialLoad() })
onBeforeUnmount(() => { window.removeEventListener('keydown', onKeydown); document.body.style.overflow='' })
watch(companyUuid,() => {drawerOpen.value=false;drawerView.value='list';selectedPersonId.value='';selectedLinkId.value='';search.value='';load()})
</script>

<template>
  <section>
    <PageHeader eyebrow="ASOs · Operação" title="Gestão de ASOs da empresa" description="Lançamentos e histórico por colaborador e por vínculo. O cadastro administrativo permanece em Empresas.">
      <template #actions>
        <BaseButton variant="secondary" @click="router.push({name:'aso-monitoring'})"><PhArrowLeft class="h-4 w-4" /> Todas as empresas</BaseButton>
        <BaseButton variant="secondary" @click="toTeam">Editar equipe</BaseButton>
      </template>
    </PageHeader>

    <ContentCard>
      <div class="sae-aso-tip"><PhClipboardText class="h-5 w-5 shrink-0 text-app-primary"/><p><strong>Central operacional de exames</strong><span> Selecione um colaborador para ver os vínculos, consultar os ASOs e registrar novos lançamentos.</span></p></div>
      <form class="mb-5 flex flex-wrap items-end gap-3 border-b border-app-border pb-5" @submit.prevent="load(1)">
        <label class="min-w-56 flex-1 text-sm font-bold text-app-text">Buscar colaborador
          <input v-model="search" class="sae-aso-input mt-2" placeholder="Nome, CPF ou matrícula" />
        </label>
        <BaseButton variant="secondary" type="submit"><PhMagnifyingGlass class="h-4 w-4"/> Buscar</BaseButton>
        <SaeViewToggle v-model="viewMode" />
      </form>
      <p v-if="error && !drawerOpen" class="mb-4 text-sm text-app-danger" role="alert">{{ error }}</p>
      <div v-if="store.isLoading" class="flex min-h-44 items-center justify-center"><LoadingSpinner/></div>
      <div v-else-if="!people.length" class="py-14 text-center text-sm text-app-muted">Nenhum colaborador encontrado nesta empresa.</div>
      <div v-else-if="viewMode==='cards'" class="grid gap-4 md:grid-cols-2 xl:grid-cols-3">
        <article v-for="person in people" :key="key(person)" class="sae-aso-card">
          <div class="flex items-start justify-between gap-2"><h3 class="font-bold text-app-text">{{ person.name }}</h3><span class="sae-aso-status" :class="situation(person)==='Ativo'?'ok':situation(person)==='Afastado'?'warn':'off'">{{ situation(person) }}</span></div>
          <p class="mt-1 text-xs text-app-muted">CPF: {{ person.cpf }}</p>
          <dl class="my-4 space-y-2 text-sm text-app-text"><div>Função: <strong>{{ currentLink(person)?.job_title || 'Não informada' }}</strong></div><div>Matrícula: {{ currentLink(person)?.registration || 'Não informada' }}</div><div>{{ person.links?.length ?? 0 }} vínculo(s)</div></dl>
          <button class="sae-aso-button primary w-full" @click="openPerson(person)">Gerenciar ASOs</button>
        </article>
      </div>
      <div v-else class="overflow-x-auto rounded-2xl border border-app-border">
        <table class="sae-aso-table min-w-full text-sm">
          <thead><tr><th>Colaborador</th><th>CPF</th><th>Função atual</th><th>Vínculos</th><th>Situação</th><th>Ações</th></tr></thead>
          <tbody><tr v-for="person in people" :key="key(person)"><td class="font-semibold">{{ person.name }}</td><td>{{ person.cpf }}</td><td>{{ currentLink(person)?.job_title || '—' }}</td><td>{{ person.links?.length ?? 0 }}</td><td><span class="sae-aso-status" :class="situation(person)==='Ativo'?'ok':situation(person)==='Afastado'?'warn':'off'">{{ situation(person) }}</span></td><td><button class="sae-aso-button" @click="openPerson(person)">Abrir ASOs</button></td></tr></tbody>
        </table>
      </div>
      <div v-if="pagination.lastPage > 1" class="mt-5 flex items-center justify-between gap-3 text-sm text-app-muted">
        <span>{{ pagination.total }} colaboradores</span><div class="flex items-center gap-3"><button class="sae-aso-button" :disabled="pagination.currentPage<=1" @click="load(pagination.currentPage-1)">Anterior</button><span>{{ pagination.currentPage }} / {{ pagination.lastPage }}</span><button class="sae-aso-button" :disabled="pagination.currentPage>=pagination.lastPage" @click="load(pagination.currentPage+1)">Próxima</button></div>
      </div>
    </ContentCard>

    <div v-if="drawerOpen" class="fixed inset-0 z-50 bg-black/60" @click.self="closeDrawer">
      <div class="sae-aso-drawer absolute inset-y-0 right-0 flex w-full max-w-2xl flex-col border-l border-app-border bg-app-bg shadow-2xl" role="dialog" aria-modal="true" aria-labelledby="aso-drawer-title">
        <div class="flex items-start justify-between gap-4 border-b border-app-border bg-app-surface px-5 py-4 sm:px-7 sm:py-5">
          <div class="min-w-0"><p class="text-xs font-bold uppercase tracking-widest text-app-primary">{{ drawerView === 's2220' ? 'Gestão de ASOs · S-2220' : 'Gestão de ASOs' }}</p><h2 id="aso-drawer-title" ref="drawerHeading" tabindex="-1" class="mt-1 truncate text-lg font-bold text-app-text outline-none sm:text-xl">{{ selectedPerson?.name }}</h2><p class="mt-1 text-xs text-app-muted">CPF {{ selectedPerson?.cpf }} · {{ selectedLinks.length }} vínculo(s)</p></div>
          <button class="sae-aso-button" aria-label="Fechar painel" @click="closeDrawer"><PhX class="h-4 w-4"/></button>
        </div>
        <div ref="drawerBody" class="flex-1 overflow-y-auto overscroll-contain px-5 py-5 sm:px-7">
          <!-- Visão S-2220: complementação do ASO no mesmo drawer -->
          <AsoS2220Panel v-if="drawerView === 's2220' && s2220Aso" ref="panelRef" :company-uuid="companyUuid" :link-uuid="selectedLinkId" :aso="s2220Aso"
            :exam-label="examName(s2220Aso.exam_type)" @back="backToList" @saved="onS2220Saved" @dirty-change="v => s2220Dirty = v" />

          <!-- Visão principal: vínculos, histórico e novo lançamento -->
          <div v-else class="space-y-5">
            <p v-if="error" class="rounded-lg bg-app-danger/10 p-3 text-sm text-app-danger" role="alert">{{ error }}</p>
            <div v-if="notice" class="flex flex-wrap items-center justify-between gap-2 rounded-lg bg-app-success/10 p-3 text-sm text-app-success" role="status">
              <span>{{ notice }}</span>
              <button v-if="lastCreatedAso" type="button" class="sae-aso-button" @click="openS2220(lastCreatedAso)">Completar S-2220</button>
            </div>
            <section><h3 class="mb-2 text-sm font-bold text-app-text">Selecione o vínculo</h3><div class="flex gap-2 overflow-x-auto pb-1"><button v-for="(link,index) in selectedLinks" :key="key(link)" class="sae-aso-link shrink-0" :class="key(link)===selectedLinkId?'selected':''" :aria-pressed="key(link)===selectedLinkId" @click="selectLink(link)"><strong>Vínculo {{ index+1 }}</strong><span>{{ link.registration || 'Sem matrícula' }}</span><small>{{ link.terminated_at ? 'Desligado' : link.is_away ? 'Afastado' : 'Ativo' }}</small></button></div></section>
            <template v-if="selectedLink">
              <section class="rounded-xl border border-app-border bg-app-surface p-4"><h3 class="font-bold text-app-text">{{ selectedLink.job_title || 'Função não informada' }}</h3><p class="mt-1 break-all text-xs text-app-muted">Matrícula: {{ selectedLink.registration || 'Não informada' }}</p><p class="mt-1 text-xs text-app-muted">Admissão {{ dateLabel(selectedLink.admitted_at) }} · {{ selectedLink.terminated_at ? 'Desligamento '+dateLabel(selectedLink.terminated_at) : 'Vínculo vigente' }}</p></section>
              <section class="space-y-3">
                <div class="flex items-center justify-between"><h3 class="text-sm font-bold text-app-text">Histórico de ASOs</h3><span class="text-xs text-app-muted">{{ asoRecords.length }} exibido(s)</span></div>
                <p v-if="drawerBusy" class="text-sm text-app-muted">Carregando exames...</p>
                <p v-else-if="!asoRecords.length" class="rounded-lg border border-dashed border-app-border p-4 text-sm text-app-muted">Nenhum ASO registrado para este vínculo.</p>
                <template v-else>
                  <!-- Telas largas: tabela -->
                  <div class="hidden overflow-x-auto rounded-xl border border-app-border sm:block">
                    <table class="sae-aso-table w-full text-xs"><thead><tr><th>Tipo</th><th>Data do ASO</th><th>Próximo</th><th>Situação declarada</th><th>Dados S-2220</th><th></th></tr></thead>
                      <tbody><tr v-for="aso in asoRecords" :key="key(aso)"><td class="font-semibold">{{ examName(aso.exam_type) }}</td><td>{{ dateLabel(aso.performed_at) }}</td><td>{{ dateLabel(aso.next_due_at) }}</td><td><span class="sae-aso-status" :class="esocialStatus(aso).cls" :title="esocialStatus(aso).title">{{ esocialStatus(aso).text }}</span></td><td><S2220ReadinessBadge :summary="aso.s2220" /></td><td><div class="flex items-center justify-end gap-1.5"><button class="sae-aso-button" type="button" :data-s2220-open="key(aso)" :aria-label="`Completar dados do S-2220 do ASO de ${dateLabel(aso.performed_at)}`" @click="openS2220(aso)">Completar</button><AsoRowActions :label="`Mais ações do ASO de ${dateLabel(aso.performed_at)}`" :items="rowActions(aso)" @select="onRowAction(aso, $event)" /></div></td></tr></tbody>
                    </table>
                  </div>
                  <!-- Celular: cartões -->
                  <ul class="space-y-2 sm:hidden">
                    <li v-for="aso in asoRecords" :key="key(aso)" class="rounded-xl border border-app-border bg-app-surface p-3">
                      <div class="flex items-start justify-between gap-2"><p class="text-sm font-bold text-app-text">{{ examName(aso.exam_type) }}</p><S2220ReadinessBadge :summary="aso.s2220" /></div>
                      <p class="mt-1 text-xs text-app-muted">ASO {{ dateLabel(aso.performed_at) }} · Próximo {{ dateLabel(aso.next_due_at) }}</p>
                      <div class="mt-2 flex items-center justify-between gap-2"><span class="sae-aso-status" :class="esocialStatus(aso).cls" :title="esocialStatus(aso).title">{{ esocialStatus(aso).text }}</span><div class="flex items-center gap-1.5"><button class="sae-aso-button" type="button" :data-s2220-open="key(aso)" @click="openS2220(aso)">Completar S-2220</button><AsoRowActions :label="`Mais ações do ASO de ${dateLabel(aso.performed_at)}`" :items="rowActions(aso)" @select="onRowAction(aso, $event)" /></div></div>
                    </li>
                  </ul>
                  <p class="text-xs text-app-muted"><strong>Situação declarada</strong>: informada pelo operador, não é confirmação oficial. <strong>Dados S-2220</strong>: se o ASO tem o necessário para gerar o evento. Nada é transmitido nesta etapa.</p>
                </template>
                <!-- PR 7: histórico de ASOs cancelados (registro preservado; não entram em listagens e indicadores) -->
                <div class="flex justify-end"><button type="button" class="sae-aso-button" :aria-expanded="cancelledOpen" aria-controls="aso-cancelled" @click="toggleCancelled">{{ cancelledOpen ? 'Ocultar cancelados' : 'Ver ASOs cancelados' }}</button></div>
                <div v-if="cancelledOpen" id="aso-cancelled" class="rounded-xl border border-dashed border-app-border p-3 text-xs">
                  <p v-if="cancelledLoading" class="text-app-muted">Carregando cancelados...</p>
                  <p v-else-if="!cancelledList.length" class="text-app-muted">Nenhum ASO cancelado neste vínculo.</p>
                  <ul v-else class="space-y-2">
                    <li v-for="c in cancelledList" :key="c.uuid" class="rounded-lg border border-app-border bg-app-surface p-2">
                      <p class="font-bold text-app-text">{{ examName(c.exam_type) }} de {{ dateLabel(c.performed_at) }} <span class="font-normal text-app-danger">· cancelado</span></p>
                      <p class="text-app-muted">Em {{ dateTimeLabel(c.cancelled_at) }} por {{ c.cancelled_by || 'usuário removido' }}</p>
                      <p class="mt-1 break-words text-app-text">Justificativa: <span v-if="c.reason">{{ c.reason }}</span><span v-else class="text-app-muted">visível apenas aos responsáveis pela conta</span></p>
                      <p v-if="c.portal_declaration_acknowledged" class="mt-1 text-app-warning">Havia declaração de lançamento no portal: o cancelamento no S.A.E não exclui evento oficial.</p>
                      <p v-if="c.events.length" class="mt-1 text-app-muted">Eventos: <span v-for="e in c.events" :key="e.event_id" class="mr-2 break-all">{{ e.event_id }} ({{ e.status_before }} → {{ e.status_after }})</span></p>
                    </li>
                  </ul>
                </div>
              </section>
              <section class="rounded-xl border border-app-border bg-app-surface p-4"><h3 class="mb-1 flex items-center gap-2 text-sm font-bold text-app-text"><PhPlus class="h-4 w-4 text-app-primary"/> Novo lançamento de ASO</h3><p class="mb-4 text-xs text-app-muted">O ASO será associado exclusivamente ao vínculo selecionado. Exames, resultado e médico são completados depois, em "Completar S-2220".</p>
                <form class="grid grid-cols-1 gap-3 sm:grid-cols-2" @submit.prevent="saveAso">
                  <label class="sae-aso-label">Tipo<select v-model="asoForm.exam_type" class="sae-aso-input"><option value="admissional">Admissional</option><option value="periodico">Periódico</option><option value="retorno">Retorno ao trabalho</option><option value="mudanca_risco">Mudança de riscos ocupacionais</option><option value="monitoracao_pontual">Monitoração pontual</option><option value="demissional">Demissional</option></select></label>
                  <label class="sae-aso-label">Data do ASO *<input v-model="asoForm.performed_at" type="date" class="sae-aso-input" required/></label>
                  <label v-if="asoForm.exam_type!=='demissional'" class="sae-aso-label">Próximo vencimento{{ dueRequired(asoForm.exam_type) ? ' *' : ' (opcional)' }}<input v-model="asoForm.next_due_at" type="date" class="sae-aso-input" :min="asoForm.performed_at" :required="dueRequired(asoForm.exam_type)"/></label>
                  <label class="sae-aso-label">Situação no eSocial<select v-model="asoForm.esocial_submitted" class="sae-aso-input"><option :value="false">Não transmitido</option><option :value="true">Já lançado no portal (declaração manual)</option></select></label>
                  <p v-if="asoForm.esocial_submitted" class="text-xs text-app-warning sm:col-span-2">Declaração manual: o S.A.E não gerará S-2220 para este ASO, para evitar envio duplicado.</p>
                  <label v-if="asoForm.esocial_submitted" class="sae-aso-label">Recibo informado pelo operador (opcional)<input v-model="asoForm.receipt_number" class="sae-aso-input" maxlength="255"/></label>
                  <label class="sae-aso-label sm:col-span-2">Observações<textarea v-model="asoForm.notes" class="sae-aso-input min-h-20" maxlength="3000"/></label>
                  <div class="sm:col-span-2 flex justify-end"><button class="sae-aso-button primary" type="submit" :disabled="saving">{{ saving?'Salvando...':'Registrar ASO' }}</button></div>
                </form>
              </section>
            </template>
            <p v-else class="text-sm text-app-muted">Este colaborador não possui vínculos cadastrados nesta empresa.</p>
          </div>
        </div>
      </div>
    </div>
      <ConfirmDialog :open="cancelDialog.open" tone="danger" title="Cancelar ASO" confirm-label="Cancelar ASO" cancel-label="Voltar"
      :message="cancelTarget ? `${examName(cancelTarget.exam_type)} de ${dateLabel(cancelTarget.performed_at)}. Cancelamento LÓGICO: o registro fica no histórico de cancelados, deixa de contar nos vencimentos e indicadores, e nenhum evento dele poderá ser transmitido. ${cancelTarget.cancellation?.message ?? ''}` : ''"
      reason-label="Justificativa (obrigatória)" reason-placeholder="Ex.: ASO lançado no colaborador errado" :reason-min-length="10" :reason-max-length="500"
      :irreversible="!!cancelTarget?.cancellation?.requires_portal_acknowledgement"
      irreversible-text="Entendo que este ASO foi declarado como lançado no portal e que cancelar no S.A.E NÃO exclui nem comprova a inexistência do evento oficial."
      :loading="cancelDialog.loading" :error="cancelDialog.error" @confirm="confirmCancel" @cancel="cancelDialog.open = false" />
</section>
</template>

<style scoped>
.sae-aso-tip { display:flex;gap:.7rem;align-items:center;margin-bottom:1.25rem;padding:.85rem 1rem;background:rgb(var(--color-primary-soft) / .38);border:1px solid rgb(var(--color-primary) / .17);border-radius:.85rem;color:rgb(var(--color-text));font-size:.82rem; }
.sae-aso-tip span { color:rgb(var(--color-muted)); }
.sae-aso-input {display:block;width:100%;min-width:0;border:1px solid rgb(var(--color-border));border-radius:.65rem;padding:.6rem .75rem;background:rgb(var(--color-bg));color:rgb(var(--color-text));outline:none;font-size:.85rem;}
.sae-aso-input:focus {border-color:rgb(var(--color-primary));box-shadow:0 0 0 3px rgb(var(--color-primary) / .10);}
.sae-aso-label {display:flex;flex-direction:column;gap:.35rem;color:rgb(var(--color-text));font-size:.79rem;font-weight:700;}
.sae-aso-table {border-collapse:collapse;background:rgb(var(--color-surface-strong));color:rgb(var(--color-text));}
.sae-aso-table th {padding:.8rem 1rem;text-align:left;white-space:nowrap;background:rgb(var(--color-primary-soft) / .48);font-weight:700;font-size:.72rem;}
.sae-aso-table td {padding:.8rem 1rem;border-top:1px solid rgb(var(--color-border));}
.sae-aso-table tbody tr:hover {background:rgb(var(--color-primary-soft) / .25);}
.sae-aso-button {display:inline-flex;align-items:center;justify-content:center;gap:.4rem;padding:.53rem .8rem;white-space:nowrap;border:1px solid rgb(var(--color-border));border-radius:.7rem;background:rgb(var(--color-surface));color:rgb(var(--color-text));font-size:.78rem;font-weight:700;}
.sae-aso-button:hover:not(:disabled) {border-color:rgb(var(--color-primary));color:rgb(var(--color-primary));}
.sae-aso-button.primary {background:rgb(var(--color-primary));color:rgb(var(--color-on-primary));border-color:rgb(var(--color-primary));}
.sae-aso-button:disabled {opacity:.5;cursor:not-allowed;}
.sae-aso-status {display:inline-flex;border-radius:100px;padding:.25rem .55rem;font-size:.7rem;font-weight:700;border:1px solid rgb(var(--color-border));}
.sae-aso-status.ok {color:rgb(var(--color-success));background:rgb(var(--color-success) / .10);border-color:rgb(var(--color-success) / .22);}
.sae-aso-status.warn {color:rgb(var(--color-warning));background:rgb(var(--color-warning) / .10);border-color:rgb(var(--color-warning) / .22);}
.sae-aso-status.off {color:rgb(var(--color-muted));background:rgb(var(--color-muted) / .10);}
/* Declaração manual: tracejado para não ser confundida com confirmação oficial de transmissão. */
.sae-aso-status.manual {color:rgb(var(--color-primary));background:transparent;border-style:dashed;border-color:rgb(var(--color-primary) / .45);}
.sae-aso-card {padding:1.15rem;border:1px solid rgb(var(--color-border));border-top:3px solid rgb(var(--color-primary));border-radius:1rem;background:rgb(var(--color-surface-strong));box-shadow:0 4px 15px rgb(0 0 0 / .04);}
.sae-aso-link {display:flex;min-width:145px;flex-direction:column;gap:.3rem;padding:.7rem;border:1px solid rgb(var(--color-border));border-radius:.75rem;text-align:left;background:rgb(var(--color-surface));color:rgb(var(--color-text));}
.sae-aso-link span,.sae-aso-link small {font-size:.72rem;color:rgb(var(--color-muted));}
.sae-aso-link.selected {border-color:rgb(var(--color-primary));background:rgb(var(--color-primary-soft) / .5);}
.sae-aso-drawer {animation:slidein .18s ease-out;}@keyframes slidein {from{transform:translateX(10px);opacity:.7;}to{transform:translateX(0);opacity:1;}}
</style>
