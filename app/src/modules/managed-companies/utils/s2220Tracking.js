// Regras de apresentação do acompanhamento S-2220 e do accordion de exames (puras, testáveis com node --test).

export const EVENT_STATUS = {
  prepared: { text: 'Evento preparado (assinado e guardado) — não enviado', tone: 'primary' },
  sending: { text: 'Envio em andamento', tone: 'warning' },
  send_failed: { text: 'Falha antes da recepção — pode tentar de novo', tone: 'warning' },
  received: { text: 'Lote recebido pelo eSocial — aguardando processamento', tone: 'primary' },
  processing: { text: 'Em processamento no eSocial', tone: 'primary' },
  accepted: { text: 'Aceito com recibo oficial', tone: 'success' },
  rejected: { text: 'Rejeitado', tone: 'danger' },
  unknown: { text: 'Resultado desconhecido — requer conciliação (sem reenvio automático)', tone: 'danger' },
  superseded: { text: 'Preparação substituída (preservada no histórico)', tone: 'muted' },
  invalidated: { text: 'Preparação invalidada (ASO cancelado) — preservada no histórico', tone: 'muted' },
}

export const ATTEMPT_OUTCOME = {
  received: 'Lote recebido', rejected: 'Lote rejeitado', server_error: 'Erro do servidor', connection_failed: 'Falha de conexão',
  timeout_unknown: 'Timeout (desconhecido)', invalid_response: 'Resposta inválida (desconhecido)', interrupted: 'Interrompido (desconhecido)',
  blocked: 'Bloqueado pela política', integrity_failed: 'Integridade não conferiu', credential_changed: 'Credencial mudou',
  stale_content: 'Dados mudaram após a preparação', aso_cancelled: 'ASO cancelado',
}

export const QUERY_OUTCOME = {
  processing: 'Em processamento', accepted: 'Aceito com recibo', event_rejected: 'Evento rejeitado', lote_rejected: 'Lote rejeitado',
  request_rejected: 'Consulta recusada (ex.: protocolo inválido)', lote_not_found: 'Lote não localizado / fora do prazo',
  event_missing: 'Evento ausente no retorno', event_server_error: 'Erro do servidor no evento', server_error: 'Erro do servidor',
  unavailable: 'Serviço indisponível', invalid_response: 'Resposta inválida', mismatch: 'Retorno de outro lote (descartado)',
  blocked: 'Bloqueado pela política', credential_unavailable: 'Sem certificado do transmissor',
}

// PR 7: origem VERDADEIRA de cada operação (vinda da API). "Retorno do eSocial" só com resposta oficial recebida.
export const ORIGIN = {
  simulation: { text: 'Simulação', tone: 'simulation' },
  local_block: { text: 'Bloqueio local (nada enviado)', tone: 'muted' },
  no_response: { text: 'Sem resposta (falha de conexão)', tone: 'warning' },
  unrecognized_response: { text: 'Resposta fora do contrato', tone: 'warning' },
  esocial_response: { text: 'Retorno do eSocial', tone: 'official' },
}
export function originOf(item) {
  return ORIGIN[item?.origin] ?? (item?.outcome ? { text: item?.simulated ? 'Simulação' : '—', tone: 'muted' } : { text: 'Em andamento', tone: 'muted' })
}

/** Origem do resultado exibido no evento. */
export function resultOrigin(event) {
  if (!event) return null
  if (event.result_source === 'official') return { code: 'official', text: 'Retorno oficial do eSocial' }
  if (event.result_source === 'simulated_flow') return { code: 'simulated', text: 'Resultado de fluxo simulado (não oficial)' }
  return { code: 'none', text: 'Nenhum retorno oficial (simulações não alteram o evento)' }
}

// Códigos internos em linguagem compreensível (somente os conhecidos; os demais aparecem como estão).
const ERROR_TEXT = {
  transmission_disabled: 'Transmissão desabilitada na configuração', restricted_disabled: 'Produção restrita não autorizada',
  production_blocked: 'Produção bloqueada nesta versão', environment_unsupported: 'Ambiente não suportado',
  content_diverged: 'Dados do ASO mudaram após a preparação', signature_invalid: 'Assinatura não conferiu',
  xml_unreadable: 'XML guardado ilegível ou alterado', lote_invalid: 'Lote fora do XSD oficial',
  no_transmitter_certificate: 'Sem certificado do transmissor', return_signature_missing: 'Retorno sem assinatura',
  return_signature_invalid: 'Assinatura do retorno inválida', return_signature_unsafe_structure: 'Assinatura do retorno com estrutura insegura',
  return_signature_unsupported_algorithm: 'Algoritmo de assinatura do retorno não aceito',
  return_signature_unsupported_transforms: 'Transformações da assinatura do retorno fora do perfil oficial',
  return_trust_no_trust_material: 'Sem material de confiança configurado: aceite não confirmado como oficial',
  return_trust_untrusted_chain: 'Assinante do retorno fora da cadeia confiável', return_trust_signer_identity_mismatch: 'Assinante do retorno não é o signatário oficial esperado',
  return_trust_signer_not_end_entity: 'Retorno assinado por certificado de AC', return_trust_signer_expired: 'Certificado do assinante fora da validade', lote_not_found_or_expired: 'Lote não localizado ou fora do prazo de 30 dias',
  query_rejected: 'Consulta recusada pelo eSocial', event_not_in_return: 'Evento ausente no retorno do lote',
  accepted_without_receipt: 'Aceito sem recibo (inconsistente)', return_does_not_match_event: 'Retorno de outro lote/empregador',
  malformed: 'Resposta não é XML', retorno_xsd: 'Resposta fora do XSD oficial', simulated_timeout: 'Tempo esgotado (simulado)',
  simulated_connection_refused: 'Conexão recusada (simulado)', simulated_unavailable: 'Serviço indisponível (simulado)',
  stuck_sending: 'Processo interrompido durante o envio', protocol_format: 'Protocolo em formato inesperado',
}
export function errorText(code) {
  if (!code) return null
  if (/^curl_\d+$/.test(code)) return `Falha de rede (${code})`
  if (/^http_\d+$/.test(code)) return `Resposta HTTP ${code.slice(5)} sem retorno legível`
  return ERROR_TEXT[code] ?? code
}
export function occurrenceText(o) {
  return `${String(o?.tipo) === '2' ? 'Advertência' : 'Erro'} ${o?.codigo ?? ''}: ${o?.descricao ?? ''}`.trim()
}

/** Histórico unificado (envios e consultas), mais recente primeiro, com detalhes em campos separados. */
export function buildHistory(event) {
  if (!event) return []
  const attempts = (event.attempts ?? []).map(a => ({
    key: `a-${a.uuid}`, kind: 'Envio', number: a.attempt_number, simulated: !!a.simulated, origin: a.origin,
    outcome: ATTEMPT_OUTCOME[a.outcome] ?? a.outcome ?? 'Em andamento',
    code: a.response_code ?? '—', loteCode: a.response_code ?? null, eventCode: null,
    description: a.response_description ?? null, error: errorText(a.error_code), httpStatus: a.http_status ?? null,
    receipt: null, receiptOfficial: false, protocol: a.protocol ?? null, fictitiousProtocol: false,
    occurrences: a.occurrences ?? [], when: a.started_at, finishedAt: a.finished_at ?? null,
    process: a.system_process ?? null, signature: null, estimatedSeconds: null, processedAt: null, duplicate: false,
  }))
  const queries = (event.queries ?? []).map(q => ({
    key: `q-${q.uuid}`, kind: 'Consulta', number: q.query_number, simulated: !!q.simulated, origin: q.origin,
    outcome: QUERY_OUTCOME[q.outcome] ?? q.outcome ?? 'Em andamento',
    code: [q.lote_response_code, q.event_response_code].filter(Boolean).join(' / ') || '—',
    loteCode: q.lote_response_code ?? null, eventCode: q.event_response_code ?? null,
    description: q.event_response_description || q.lote_response_description || null, error: errorText(q.error_code),
    httpStatus: q.http_status ?? null, receipt: q.receipt_number ?? null, receiptOfficial: !!q.receipt_official,
    protocol: q.protocol ?? null, fictitiousProtocol: !!q.protocol_fictitious,
    occurrences: q.occurrences ?? [], when: q.started_at, finishedAt: q.finished_at ?? null,
    process: q.system_process ?? null, signature: q.return_signature ?? null, estimatedSeconds: q.estimated_seconds ?? null,
    processedAt: q.processed_at ?? null, duplicate: !!q.duplicate_receipt, trust: q.return_trust ?? null,
  }))
  return [...attempts, ...queries].sort((x, y) => String(y.when ?? '').localeCompare(String(x.when ?? '')) || y.number - x.number)
}
// ---------------------------------------------------------------- accordion de exames

let seq = 0
/** Chave estável de um exame (uuid quando salvo; chave local para exames novos). */
export function examKey(exam) {
  if (exam.uuid) return exam.uuid
  if (!exam._key) exam._key = `new-${++seq}`
  return exam._key
}

/** Índice do primeiro exame com erro 422 (chaves "exams.N.campo"), ou -1. */
export function firstExamErrorIndex(errors) {
  const indexes = Object.keys(errors ?? {}).map(k => /^exams\.(\d+)\./.exec(k)).filter(Boolean).map(m => Number(m[1]))
  return indexes.length ? Math.min(...indexes) : -1
}

/** Data ISO (aaaa-mm-dd) em formato brasileiro. */
export function brDate(value) {
  const m = /^(\d{4})-(\d{2})-(\d{2})/.exec(String(value ?? ''))
  return m ? `${m[3]}/${m[2]}/${m[1]}` : 'Sem data'
}

/** Resumo do cabeçalho recolhido. */
export function examSummary(exam, descriptions = {}) {
  const code = String(exam?.procedure_code ?? '').trim()
  return {
    date: brDate(exam?.exam_date),
    code: code || '—',
    name: descriptions[code] || (code ? 'Código não encontrado na Tabela 27' : 'Procedimento não informado'),
  }
}

/** Alterna o exame aberto: somente um expandido por vez. Recolher não altera dados. */
export function toggleExpanded(current, key) {
  return current === key ? null : key
}
