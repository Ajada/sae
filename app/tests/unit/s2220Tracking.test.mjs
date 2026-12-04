import { test } from 'node:test'
import assert from 'node:assert/strict'
import { buildHistory, resultOrigin, examKey, firstExamErrorIndex, brDate, examSummary, toggleExpanded, EVENT_STATUS } from '../../src/modules/managed-companies/utils/s2220Tracking.js'

test('histórico une envios e consultas, mais recente primeiro, rotulando simulação e recibo não oficial', () => {
  const history = buildHistory({
    attempts: [{ uuid: 'a1', attempt_number: 1, simulated: true, outcome: 'received', response_code: '201', started_at: '2026-12-04T10:00:00Z' }],
    queries: [{ uuid: 'q1', query_number: 1, simulated: true, outcome: 'accepted', lote_response_code: '201', event_response_code: '201',
      receipt_number: 'SIMULADO.1.123', receipt_official: false, protocol_fictitious: true, started_at: '2026-12-04T10:05:00Z' }],
  })
  assert.deepEqual(history.map(h => h.kind), ['Consulta', 'Envio'])
  assert.equal(history[0].code, '201 / 201')
  assert.equal(history[0].receiptOfficial, false)
  assert.equal(history[0].fictitiousProtocol, true)
  assert.equal(history[1].outcome, 'Lote recebido')
})

test('origem do resultado só é oficial com retorno oficial', () => {
  assert.equal(resultOrigin({ result_source: 'official' }).code, 'official')
  assert.equal(resultOrigin({ result_source: null, status: 'prepared' }).code, 'none')
  assert.ok(EVENT_STATUS.superseded && EVENT_STATUS.unknown.text.includes('sem reenvio automático'))
})

test('accordion: chave estável, um aberto por vez, erro 422 localiza o exame', () => {
  const novo = { uuid: null }
  const k = examKey(novo)
  assert.equal(examKey(novo), k, 'chave estável para exame novo')
  assert.equal(examKey({ uuid: 'u-1' }), 'u-1')
  assert.equal(toggleExpanded(null, 'a'), 'a')
  assert.equal(toggleExpanded('a', 'b'), 'b')
  assert.equal(toggleExpanded('b', 'b'), null)
  assert.equal(firstExamErrorIndex({ aso_result: ['x'], 'exams.3.exam_date': ['x'], 'exams.1.procedure_code': ['y'] }), 1)
  assert.equal(firstExamErrorIndex({ exams: ['Informe ao menos um'] }), -1)
})

test('resumo do cabeçalho do exame em formato brasileiro com nome da Tabela 27', () => {
  assert.equal(brDate('2026-11-30'), '30/11/2026')
  assert.equal(brDate(''), 'Sem data')
  assert.deepEqual(examSummary({ exam_date: '2026-11-30', procedure_code: '0295' }, { '0295': 'Audiometria' }),
    { date: '30/11/2026', code: '0295', name: 'Audiometria' })
  assert.equal(examSummary({ exam_date: '', procedure_code: '' }).name, 'Procedimento não informado')
})

test('PR 7: origem verdadeira, detalhes separados e mensagens compreensíveis', async () => {
  const { originOf, errorText, occurrenceText, buildHistory: build, resultOrigin: ro } = await import('../../src/modules/managed-companies/utils/s2220Tracking.js')
  assert.equal(originOf({ origin: 'local_block' }).text, 'Bloqueio local (nada enviado)')
  assert.equal(originOf({ origin: 'esocial_response' }).tone, 'official')
  assert.equal(originOf({ origin: 'no_response' }).text, 'Sem resposta (falha de conexão)')
  assert.equal(ro({ result_source: 'simulated_flow' }).code, 'simulated', 'fluxo simulado nunca é oficial')
  assert.equal(errorText('transmission_disabled'), 'Transmissão desabilitada na configuração')
  assert.equal(errorText('curl_7'), 'Falha de rede (curl_7)')
  assert.equal(errorText(null), null)
  assert.equal(occurrenceText({ tipo: '2', codigo: '999', descricao: 'x' }), 'Advertência 999: x')
  const [q] = build({ queries: [{ uuid: 'q', query_number: 1, simulated: false, origin: 'esocial_response', outcome: 'accepted',
    protocol: '1.2.202612.0000000000000000001', receipt_number: '1.2.0000000000000000009', receipt_official: true, return_signature: 'valid',
    lote_response_code: '201', event_response_code: '201', occurrences: [], started_at: '2026-12-05T10:00:00Z' }] })
  assert.deepEqual([q.protocol, q.receipt, q.receiptOfficial, q.signature, q.loteCode, q.eventCode],
    ['1.2.202612.0000000000000000001', '1.2.0000000000000000009', true, 'valid', '201', '201'])
  const [blocked] = build({ attempts: [{ uuid: 'a', attempt_number: 1, simulated: true, origin: 'local_block', outcome: 'blocked', error_code: 'transmission_disabled', started_at: 'x' }] })
  assert.equal(blocked.error, 'Transmissão desabilitada na configuração')
  assert.equal(blocked.receipt, null)
})
