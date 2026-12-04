import { createCrudService } from '@/services/http/createCrudService'
import { api } from '@/services/http/api'

const monitor = createCrudService('/api/v1/aso-monitoring')
export const asoMonitoringService = {
  async report() { return monitor.list() },
}

export const asoService = (companyUuid, linkUuid) => {
  const resource = createCrudService(`/api/v1/managed-companies/${companyUuid}/employment-links/${linkUuid}/asos`)
  const base = `/api/v1/managed-companies/${companyUuid}/employment-links/${linkUuid}/asos`
  return {
    list: () => resource.list(),
    create: data => resource.create(data),
    // PR 7: cancelamento LÓGICO (justificativa obrigatória) e histórico de cancelados.
    async cancel(asoUuid, reason, acknowledgePortal = false) { const { data } = await api.post(`${base}/${asoUuid}/cancel`, { reason, acknowledge_portal_declaration: acknowledgePortal }); return data },
    async cancelled() { const { data } = await api.get(`${base}/cancelled`); return data?.data ?? [] },
  }
}

// S-2220 (PR 2): dados complementares do ASO e prontidão. Não transmite nada.
export const asoS2220Service = (companyUuid, linkUuid, asoUuid) => {
  const path = `/api/v1/managed-companies/${companyUuid}/employment-links/${linkUuid}/asos/${asoUuid}/s2220`
  return {
    async get() { const { data } = await api.get(path); return data },
    async update(payload) { const { data } = await api.put(path, payload); return data },
    // PR 4: conferência local da assinatura. Não transmite e não retorna o XML.
    async signatureCheck() { const { data } = await api.post(`${path}/signature-check`); return data },
    // PR 5: acompanhamento do evento. Não existe chamada de transmissão real.
    async events() { const { data } = await api.get(`${path}/events`); return data },
    async prepareEvent() { const { data } = await api.post(`${path}/events/prepare`); return data },
    async simulateEvent(eventUuid, scenario) { const { data } = await api.post(`${path}/events/${eventUuid}/simulate`, { scenario }); return data },
    // PR 6: consulta SIMULADA do processamento e substituição auditada de preparação não enviada.
    async simulateQuery(eventUuid, scenario) { const { data } = await api.post(`${path}/events/${eventUuid}/simulate-query`, { scenario }); return data },
    // PR 7: conferência pré-envio (sem rede) e ação de envio (o servidor a mantém bloqueada nesta versão).
    async transmissionCheck(eventUuid) { const { data } = await api.get(`${path}/events/${eventUuid}/transmission-check`); return data },
    async transmit(eventUuid) { const { data } = await api.post(`${path}/events/${eventUuid}/transmit`, { confirm: true }); return data },
    async replaceEvent(eventUuid) { const { data } = await api.post(`${path}/events/${eventUuid}/replace`, { confirm: true }); return data },
  }
}

// PR 8: diagnóstico de prontidão para homologação (somente leitura) e declarações NÃO verificadas.
export const homologationService = companyUuid => {
  const base = `/api/v1/managed-companies/${companyUuid}/esocial`
  return {
    async readiness(asoUuid) { const { data } = await api.get(`${base}/homologation-readiness`, { params: asoUuid ? { aso: asoUuid } : {} }); return data },
    async declare(kind, employmentLinkUuid, note) { const { data } = await api.post(`${base}/homologation-declarations`, { kind, employment_link_uuid: employmentLinkUuid ?? null, note: note || null, confirm: true }); return data },
    async withdraw(uuid) { const { data } = await api.post(`${base}/homologation-declarations/${uuid}/withdraw`); return data },
  }
}

// Tabelas oficiais do eSocial (Tabela 27 e Tabela 01).
export const esocialReferenceService = {
  async procedures(params) { const { data } = await api.get('/api/v1/esocial/procedures', { params }); return data?.data ?? [] },
  async workerCategories() { const { data } = await api.get('/api/v1/esocial/worker-categories'); return data?.data ?? [] },
}
