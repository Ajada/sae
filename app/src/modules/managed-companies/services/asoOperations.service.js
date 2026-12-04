import { createCrudService } from '@/services/http/createCrudService'
import { api } from '@/services/http/api'

const monitor = createCrudService('/api/v1/aso-monitoring')
export const asoMonitoringService = {
  async report() { return monitor.list() },
}

export const asoService = (companyUuid, linkUuid) => {
  const resource = createCrudService(`/api/v1/managed-companies/${companyUuid}/employment-links/${linkUuid}/asos`)
  return { list: () => resource.list(), create: data => resource.create(data) }
}

// S-2220 (PR 2): dados complementares do ASO e prontidão. Não transmite nada.
export const asoS2220Service = (companyUuid, linkUuid, asoUuid) => {
  const path = `/api/v1/managed-companies/${companyUuid}/employment-links/${linkUuid}/asos/${asoUuid}/s2220`
  return {
    async get() { const { data } = await api.get(path); return data },
    async update(payload) { const { data } = await api.put(path, payload); return data },
  }
}

// Tabelas oficiais do eSocial (Tabela 27 e Tabela 01).
export const esocialReferenceService = {
  async procedures(params) { const { data } = await api.get('/api/v1/esocial/procedures', { params }); return data?.data ?? [] },
  async workerCategories() { const { data } = await api.get('/api/v1/esocial/worker-categories'); return data?.data ?? [] },
}
