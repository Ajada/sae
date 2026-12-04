export const formatDocument = (doc) => {
  const d = String(doc ?? '')
  if (d.length === 14) return d.replace(/^(\w{2})(\w{3})(\w{3})(\w{4})(\d{2})$/, '$1.$2.$3/$4-$5')
  if (d.length === 11) return d.replace(/^(\d{3})(\d{3})(\d{3})(\d{2})$/, '$1.$2.$3-$4')
  return d || '—'
}

export const formatDate = (value) => {
  if (!value) return '—'
  const s = String(value).slice(0, 10)
  return s.split('-').reverse().join('/')
}

// Situação efetiva do certificado (backend: effective_status).
export const certificateStatus = (cert) => ({
  valid: { text: 'Válido', cls: 'ok' },
  expiring: { text: `Vence em ${cert.days_to_expire} dia(s)`, cls: 'warn' },
  expired: { text: 'Vencido', cls: 'danger' },
  not_yet_valid: { text: 'Ainda não válido', cls: 'warn' },
  replaced: { text: 'Substituído', cls: 'off' },
  revoked: { text: 'Revogado', cls: 'off' },
})[cert.effective_status] ?? { text: cert.effective_status, cls: 'off' }

// Verificação LOCAL da autorização (backend: local_check). Nenhuma delas é validação oficial do eSocial,
// que só ocorrerá no processamento de um envio real (ver officialValidation).
export const authorizationStatus = (auth) => ({
  titularity_checked_locally: { text: 'Titularidade conferida localmente', cls: 'ok',
    hint: 'O CNPJ do certificado é o do empregador (conferido pelo S.A.E). Não é validação do eSocial.' },
  proxy_checked_by_manager: { text: 'Procuração conferida por gestor', cls: 'ok',
    hint: auth.validation_method ? `Conferência registrada: ${auth.validation_method}` : 'Conferência registrada por um responsável.' },
  proxy_declared: { text: 'Procuração declarada', cls: 'warn',
    hint: 'Informada pelo operador; um gestor ainda precisa conferi-la.' },
  proxy_not_verified: { text: 'Procuração não verificada', cls: 'danger', hint: 'Sem declaração nem conferência.' },
  revoked: { text: 'Revogada', cls: 'off', hint: 'Não pode ser usada.' },
})[auth.local_check] ?? { text: auth.local_check || auth.verification_status, cls: 'off', hint: '' }

// Validação oficial (eSocial). Nesta etapa nunca é realizada: não há transmissão nem consulta ao governo.
export const officialValidation = () => ({ text: 'Validação oficial não realizada', cls: 'off',
  hint: 'Somente o processamento de um envio pelo eSocial confirma a autorização. O S.A.E ainda não transmite.' })

export const kindLabel = (kind) => ({
  procuracao_ecac: 'Procuração eletrônica (e-CAC)',
  procuracao_esocial: 'Procuração eletrônica (eSocial)',
  outro: 'Outra autorização',
})[kind] ?? '—'
