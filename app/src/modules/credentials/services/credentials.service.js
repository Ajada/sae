import { api } from '@/services/http/api'

// PR 3: certificados digitais e autorizações. Nenhum endpoint aqui assina ou transmite eventos.
export const certificateService = {
  async list() { const { data } = await api.get('/api/v1/certificates'); return data },
  async show(uuid) { const { data } = await api.get(`/api/v1/certificates/${uuid}`); return data },
  // multipart: a senha segue no corpo da requisição (HTTPS), nunca na URL.
  async create({ label, file, password }) { return upload('/api/v1/certificates', { label, file, password }) },
  async replace(uuid, { label, file, password }) { return upload(`/api/v1/certificates/${uuid}/replace`, { label, file, password }) },
  async revoke(uuid, reason) { const { data } = await api.post(`/api/v1/certificates/${uuid}/revoke`, { reason }); return data },
}

export const authorizationService = {
  async list(params = {}) { const { data } = await api.get('/api/v1/transmission-authorizations', { params }); return data },
  async create(payload) { const { data } = await api.post('/api/v1/transmission-authorizations', payload); return data },
  async validate(uuid, validationMethod) { const { data } = await api.post(`/api/v1/transmission-authorizations/${uuid}/validate`, { validation_method: validationMethod }); return data },
  async revoke(uuid, reason) { const { data } = await api.post(`/api/v1/transmission-authorizations/${uuid}/revoke`, { reason }); return data },
  async overview() { const { data } = await api.get('/api/v1/transmission-credentials/overview'); return data },
}

async function upload(path, { label, file, password }) {
  const form = new FormData()
  form.append('label', label)
  form.append('certificate_file', file)
  form.append('certificate_password', password)
  const { data } = await api.post(path, form)
  return data
}

// Mensagem amigável a partir de erros da API (código estável do backend ou validação 422).
export function credentialError(e) {
  const body = e?.response?.data
  if (body?.errors) return Object.values(body.errors).flat().join(' ')
  if (e?.response?.status === 403) return 'Você não tem permissão para gerenciar credenciais desta conta.'
  if (e?.response?.status === 404) return 'Registro não encontrado nesta conta.'
  return body?.message || 'Não foi possível concluir a operação.'
}
