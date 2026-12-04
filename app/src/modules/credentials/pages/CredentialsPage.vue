<script setup>
import { computed, onMounted, reactive, ref } from 'vue'
import { PhCertificate, PhPlus, PhShieldCheck, PhArrowsClockwise, PhProhibit, PhSealCheck, PhWarning } from '@phosphor-icons/vue'
import PageHeader from '@/shared/components/layout/PageHeader.vue'
import ContentCard from '@/shared/components/cards/ContentCard.vue'
import BaseButton from '@/shared/components/buttons/BaseButton.vue'
import BaseAlert from '@/shared/components/feedback/BaseAlert.vue'
import LoadingSpinner from '@/shared/components/feedback/LoadingSpinner.vue'
import ConfirmDialog from '@/shared/components/overlay/ConfirmDialog.vue'
import CertificateUploadDrawer from '../components/CertificateUploadDrawer.vue'
import AuthorizationDrawer from '../components/AuthorizationDrawer.vue'
import { authorizationService, certificateService, credentialError } from '../services/credentials.service'
import { authorizationStatus, certificateStatus, formatDate, formatDocument, kindLabel, officialValidation } from '../utils/format'

const loading = ref(true)
const pageError = ref('')
const notice = ref('')
const certificates = ref([])
const authorizations = ref([])
const overview = ref([])
const canManage = ref(false)

const uploadOpen = ref(false)
const uploadMode = ref('create')
const replacing = ref(null)
const uploadSaving = ref(false)
const uploadError = ref('')

const authOpen = ref(false)
const authSaving = ref(false)
const authError = ref('')

const activeCertificates = computed(() => certificates.value.filter(c => c.status === 'active' && c.effective_status !== 'expired'))
const companies = computed(() => overview.value.map(o => o.managed_company))
const attention = computed(() => certificates.value.filter(c => ['expired', 'expiring', 'not_yet_valid'].includes(c.effective_status)))
const readyCount = computed(() => overview.value.filter(o => o.local_prerequisites_met).length)

async function loadAll() {
  pageError.value = ''
  try {
    const [certs, auths, over] = await Promise.all([certificateService.list(), authorizationService.list(), authorizationService.overview()])
    certificates.value = certs.data ?? []
    canManage.value = Boolean(certs.can_manage)
    authorizations.value = auths.data ?? []
    overview.value = over.data ?? []
  } catch (e) { pageError.value = credentialError(e) }
  finally { loading.value = false }
}
onMounted(loadAll)

function flash(message) { notice.value = message; setTimeout(() => { if (notice.value === message) notice.value = '' }, 6000) }

function openCreate() { uploadMode.value = 'create'; replacing.value = null; uploadError.value = ''; uploadOpen.value = true }
function openReplace(cert) { uploadMode.value = 'replace'; replacing.value = cert; uploadError.value = ''; uploadOpen.value = true }
async function submitUpload(payload) {
  uploadSaving.value = true; uploadError.value = ''
  try {
    const result = uploadMode.value === 'replace'
      ? await certificateService.replace(replacing.value.uuid, payload)
      : await certificateService.create(payload)
    uploadOpen.value = false
    flash(result.message)
    await loadAll()
  } catch (e) { uploadError.value = credentialError(e) }
  finally { uploadSaving.value = false; payload.password = '' }
}

// Diálogo único (substitui window.prompt) para revogar certificado, conferir e revogar autorização.
const dialog = reactive({ open: false, kind: '', target: null, loading: false, error: '' })
const DIALOGS = {
  'revoke-certificate': (c) => ({
    title: 'Revogar certificado', tone: 'danger', confirmLabel: 'Revogar certificado', irreversible: true,
    message: `"${c.label}" (${c.holder_name}) deixará de poder ser usado imediatamente. O arquivo cifrado e as chaves serão descartados; o histórico é mantido.`,
    irreversibleText: 'Entendo que, para voltar a usar este certificado, será preciso cadastrá-lo novamente.',
    reasonLabel: 'Motivo da revogação', reasonMinLength: 5, reasonPlaceholder: 'Ex.: certificado comprometido, troca de responsável...',
    run: (reason) => certificateService.revoke(c.uuid, reason),
  }),
  'validate-authorization': (a) => ({
    title: 'Registrar conferência da procuração', tone: 'default', confirmLabel: 'Registrar conferência', irreversible: false,
    message: `${a.managed_company?.name ?? 'Empresa'} · ${a.authorization_reference}. Registre como a procuração foi conferida. Isto não é validação oficial do eSocial.`,
    reasonLabel: 'Como a procuração foi conferida?', reasonMinLength: 10,
    reasonPlaceholder: 'Fonte oficial consultada, data e responsável (ex.: consulta no e-CAC em 04/12/2026 por Fulano).',
    run: (method) => authorizationService.validate(a.uuid, method),
  }),
  'revoke-authorization': (a) => ({
    title: 'Revogar autorização', tone: 'danger', confirmLabel: 'Revogar autorização', irreversible: true,
    message: `O certificado deixará de poder transmitir pela empresa ${a.managed_company?.name ?? ''}. Para voltar a autorizar, será preciso criar uma nova autorização.`,
    irreversibleText: 'Entendo que esta autorização não poderá ser reativada.',
    reasonLabel: 'Motivo da revogação', reasonMinLength: 5, reasonPlaceholder: 'Ex.: procuração encerrada, fim do contrato...',
    run: (reason) => authorizationService.revoke(a.uuid, reason),
  }),
}
const dialogConfig = computed(() => (dialog.kind && dialog.target ? DIALOGS[dialog.kind](dialog.target) : null))
function openDialog(kind, target) { Object.assign(dialog, { open: true, kind, target, loading: false, error: '' }) }
function closeDialog() { if (!dialog.loading) dialog.open = false }
async function confirmDialog(reason) {
  dialog.loading = true; dialog.error = ''
  try {
    const result = await dialogConfig.value.run(reason)
    dialog.loading = false; dialog.open = false
    flash(result.message)
    await loadAll()
  } catch (e) { dialog.error = credentialError(e); dialog.loading = false }
}

function openAuthorization() { authError.value = ''; authOpen.value = true }
async function submitAuthorization(payload) {
  authSaving.value = true; authError.value = ''
  try { const result = await authorizationService.create(payload); authOpen.value = false; flash(result.message); await loadAll() }
  catch (e) { authError.value = credentialError(e) }
  finally { authSaving.value = false }
}

</script>

<template>
  <section class="space-y-6">
    <PageHeader eyebrow="Administração · eSocial" title="Certificados e autorizações"
      description="Credenciais da conta para a futura transmissão ao eSocial. Nesta etapa o S.A.E não assina nem transmite eventos.">
      <template #actions>
        <BaseButton v-if="canManage" variant="secondary" @click="openAuthorization"><PhShieldCheck class="h-4 w-4" /> Nova autorização</BaseButton>
        <BaseButton v-if="canManage" @click="openCreate"><PhPlus class="h-4 w-4" /> Cadastrar certificado</BaseButton>
      </template>
    </PageHeader>

    <BaseAlert v-if="pageError" type="danger" :message="pageError" />
    <BaseAlert v-if="notice" type="success" :message="notice" />
    <BaseAlert v-if="!loading && !canManage" type="info" message="Você pode consultar as credenciais. Cadastro, substituição, validação e revogação são restritos aos responsáveis pela conta." />

    <div v-if="loading" class="flex min-h-44 items-center justify-center"><LoadingSpinner /></div>
    <template v-else>
      <!-- Situação por empresa -->
      <ContentCard>
        <div class="mb-4 flex flex-wrap items-center justify-between gap-2">
          <h2 class="text-base font-black text-app-text">Situação por empresa</h2>
          <span class="text-xs text-app-muted">{{ readyCount }} de {{ overview.length }} com pré-requisitos locais atendidos</span>
        </div>
        <p v-if="!overview.length" class="text-sm text-app-muted">Nenhuma empresa ativa cadastrada.</p>
        <ul v-else class="divide-y divide-app-border">
          <li v-for="item in overview" :key="item.managed_company.uuid" class="flex flex-wrap items-start justify-between gap-3 py-3">
            <div class="min-w-0">
              <p class="font-bold text-app-text">{{ item.managed_company.name }}</p>
              <p class="text-xs text-app-muted">{{ formatDocument(item.managed_company.cnpj) }}</p>
              <p v-if="item.local_prerequisites_met" class="mt-1 text-xs text-app-muted">{{ item.usage_type === 'own' ? 'Uso próprio' : 'Representação' }} · {{ item.certificate?.label }}</p>
              <p v-else class="mt-1 text-xs text-app-warning">{{ item.reasons[0]?.message }}</p>
            </div>
            <div class="flex flex-col items-end gap-1"><span class="cred-badge" :class="item.local_prerequisites_met ? 'ok' : 'warn'">{{ item.local_prerequisites_met ? 'Pré-requisitos locais atendidos' : 'Pré-requisitos locais pendentes' }}</span><span class="cred-badge off" :title="officialValidation().hint">{{ officialValidation().text }}</span></div>
          </li>
        </ul>
      </ContentCard>

      <!-- Certificados -->
      <ContentCard>
        <div class="mb-4 flex items-center gap-2"><PhCertificate class="h-5 w-5 text-app-primary" /><h2 class="text-base font-black text-app-text">Certificados da conta</h2></div>
        <BaseAlert v-for="c in attention" :key="'att-' + c.uuid" type="warning" class="mb-3"
          :message="`${c.label}: ${certificateStatus(c).text.toLowerCase()} (validade ${formatDate(c.valid_until)}). ${c.effective_status === 'expired' ? 'Substitua o certificado para voltar a transmitir.' : ''}`" />
        <p v-if="!certificates.length" class="rounded-xl border border-dashed border-app-border p-5 text-sm text-app-muted">Nenhum certificado cadastrado. Cadastre o certificado A1 do empregador ou da consultoria transmissora.</p>
        <div v-else class="grid gap-4 md:grid-cols-2">
          <article v-for="c in certificates" :key="c.uuid" class="cred-card" :class="c.status !== 'active' ? 'muted' : ''">
            <div class="flex items-start justify-between gap-2">
              <h3 class="font-bold text-app-text">{{ c.label }}</h3>
              <span class="cred-badge" :class="certificateStatus(c).cls">{{ certificateStatus(c).text }}</span>
            </div>
            <dl class="mt-3 space-y-1 text-xs text-app-muted">
              <div>Titular: <strong class="text-app-text">{{ c.holder_name }}</strong></div>
              <div>{{ c.holder_type === 'cnpj' ? 'CNPJ' : 'CPF' }}: <strong class="text-app-text">{{ formatDocument(c.holder_document) }}</strong></div>
              <div>Validade: {{ formatDate(c.valid_from) }} a <strong class="text-app-text">{{ formatDate(c.valid_until) }}</strong></div>
              <div>Emissor: {{ c.issuer_organization || c.issuer_cn || '—' }}</div>
              <div class="break-all">Impressão digital: {{ c.thumbprint_sha256.slice(0, 16) }}…</div>
            </dl>
            <p v-if="c.status === 'active' && !c.icp_brasil_hint" class="mt-2 flex items-center gap-1 text-xs text-app-warning"><PhWarning class="h-4 w-4" /> Emissor não identificado como ICP-Brasil; o eSocial pode recusar.</p>
            <p v-if="c.status === 'revoked'" class="mt-2 text-xs text-app-muted">Revogado em {{ formatDate(c.revoked_at) }} · {{ c.revocation_reason }}</p>
            <p v-if="c.status === 'replaced'" class="mt-2 text-xs text-app-muted">Substituído em {{ formatDate(c.replaced_at) }}.</p>
            <div v-if="canManage && c.status === 'active'" class="mt-4 flex flex-wrap gap-2">
              <BaseButton size="sm" variant="secondary" @click="openReplace(c)"><PhArrowsClockwise class="h-4 w-4" aria-hidden="true" /> Substituir</BaseButton>
              <BaseButton size="sm" variant="danger-soft" @click="openDialog('revoke-certificate', c)"><PhProhibit class="h-4 w-4" aria-hidden="true" /> Revogar</BaseButton>
            </div>
          </article>
        </div>
        <p class="mt-4 text-xs text-app-muted">A cadeia de certificação ICP-Brasil não é verificada nesta etapa; a confirmação definitiva ocorrerá no processamento pelo eSocial.</p>
      </ContentCard>

      <!-- Autorizações -->
      <ContentCard>
        <div class="mb-4 flex items-center gap-2"><PhSealCheck class="h-5 w-5 text-app-primary" /><h2 class="text-base font-black text-app-text">Autorizações de transmissão</h2></div>
        <p v-if="!authorizations.length" class="rounded-xl border border-dashed border-app-border p-5 text-sm text-app-muted">Nenhuma autorização registrada. Associe um certificado a cada empresa empregadora.</p>
        <div v-else class="overflow-x-auto rounded-xl border border-app-border">
          <table class="cred-table min-w-full text-xs">
            <thead><tr><th>Empresa</th><th>Certificado</th><th>Tipo</th><th>Procuração</th><th>Vigência</th><th>Verificação local</th><th>Validação oficial</th><th><span class="sr-only">Ações</span></th></tr></thead>
            <tbody>
              <tr v-for="a in authorizations" :key="a.uuid" :class="a.status === 'revoked' ? 'opacity-60' : ''">
                <td class="font-semibold">{{ a.managed_company?.name }}<br><span class="font-normal text-app-muted">{{ formatDocument(a.employer_document) }}</span></td>
                <td>{{ a.certificate?.label }}<br><span class="text-app-muted">{{ formatDocument(a.transmitter_document) }}</span></td>
                <td>{{ a.usage_type === 'own' ? 'Uso próprio' : 'Representação' }}</td>
                <td>{{ a.usage_type === 'own' ? 'Não se aplica' : `${kindLabel(a.authorization_kind)} · ${a.authorization_reference}` }}</td>
                <td>{{ a.valid_from || a.valid_until ? `${formatDate(a.valid_from)} a ${formatDate(a.valid_until)}` : '—' }}</td>
                <td><span class="cred-badge" :class="authorizationStatus(a).cls" :title="authorizationStatus(a).hint">{{ authorizationStatus(a).text }}</span></td>
                <td><span class="cred-badge off" :title="officialValidation().hint">Não realizada</span></td>
                <td class="whitespace-nowrap">
                  <template v-if="canManage && a.status === 'active'">
                    <BaseButton v-if="a.usage_type === 'representation' && a.verification_status !== 'validated'" size="sm" variant="outline" @click="openDialog('validate-authorization', a)">Registrar conferência</BaseButton>
                    <BaseButton size="sm" variant="danger-soft" class="ml-1" @click="openDialog('revoke-authorization', a)">Revogar</BaseButton>
                  </template>
                </td>
              </tr>
            </tbody>
          </table>
        </div>
        <p class="mt-4 text-xs leading-5 text-app-muted"><strong>Titularidade conferida localmente</strong>: o CNPJ do certificado é o do empregador. <strong>Procuração declarada</strong>: informada pelo operador. <strong>Procuração conferida por gestor</strong>: um responsável registrou como conferiu. Nenhuma dessas situações é <strong>validação oficial</strong>, que só ocorrerá no processamento de um envio pelo eSocial.</p>
      </ContentCard>
    </template>

    <CertificateUploadDrawer :open="uploadOpen" :mode="uploadMode" :certificate="replacing" :saving="uploadSaving" :error="uploadError"
      @close="uploadOpen = false" @submit="submitUpload" />
    <AuthorizationDrawer :open="authOpen" :companies="companies" :certificates="activeCertificates" :saving="authSaving" :error="authError"
      @close="authOpen = false" @submit="submitAuthorization" />
    <ConfirmDialog v-if="dialogConfig" :open="dialog.open" :title="dialogConfig.title" :message="dialogConfig.message"
      :tone="dialogConfig.tone" :confirm-label="dialogConfig.confirmLabel" :reason-label="dialogConfig.reasonLabel"
      :reason-placeholder="dialogConfig.reasonPlaceholder" :reason-min-length="dialogConfig.reasonMinLength"
      :irreversible="dialogConfig.irreversible" :irreversible-text="dialogConfig.irreversibleText"
      :loading="dialog.loading" :error="dialog.error" @confirm="confirmDialog" @cancel="closeDialog" />
  </section>
</template>

<style scoped>
.cred-card { padding:1.1rem; border:1px solid rgb(var(--color-border)); border-top:3px solid rgb(var(--color-primary)); border-radius:1rem; background:rgb(var(--color-surface-strong)); }
.cred-card.muted { border-top-color:rgb(var(--color-muted)); opacity:.75; }
.cred-badge { display:inline-flex; white-space:nowrap; border-radius:100px; padding:.22rem .55rem; font-size:.7rem; font-weight:700; border:1px solid rgb(var(--color-border)); }
.cred-badge.ok { color:rgb(var(--color-success)); background:rgb(var(--color-success) / .10); border-color:rgb(var(--color-success) / .22); }
.cred-badge.warn { color:rgb(var(--color-warning)); background:rgb(var(--color-warning) / .10); border-color:rgb(var(--color-warning) / .22); }
.cred-badge.danger { color:rgb(var(--color-danger)); background:rgb(var(--color-danger) / .10); border-color:rgb(var(--color-danger) / .22); }
.cred-badge.off { color:rgb(var(--color-muted)); background:rgb(var(--color-muted) / .10); }
.cred-table { border-collapse:collapse; background:rgb(var(--color-surface-strong)); color:rgb(var(--color-text)); }
.cred-table th { padding:.7rem .9rem; text-align:left; white-space:nowrap; background:rgb(var(--color-primary-soft) / .48); font-weight:700; font-size:.72rem; }
.cred-table td { padding:.7rem .9rem; border-top:1px solid rgb(var(--color-border)); vertical-align:top; }
</style>
