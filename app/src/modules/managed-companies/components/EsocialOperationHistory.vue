<script setup>
import { ref } from 'vue'
import { PhCaretDown, PhCopy } from '@phosphor-icons/vue'
import { originOf, occurrenceText } from '../utils/s2220Tracking'

// PR 7: histórico de envios e consultas. Linha compacta (operação, origem, resultado, código, data) e detalhes
// expansíveis em campos separados. Somente exibe o que a API informa; nada é inventado.
const props = defineProps({ items: { type: Array, default: () => [] } })

const open = ref(null)
const copied = ref('')
const toggle = key => { open.value = open.value === key ? null : key }
const when = d => d ? new Date(d).toLocaleString('pt-BR') : '—'
async function copy(text, label) {
  try { await navigator.clipboard.writeText(text); copied.value = label }
  catch { copied.value = '' }
  setTimeout(() => { if (copied.value === label) copied.value = '' }, 2500)
}
</script>

<template>
  <div v-if="props.items.length" class="ops">
    <p class="sr-only" role="status" aria-live="polite">{{ copied ? `${copied} copiado` : '' }}</p>
    <!-- Cabeçalho (somente telas largas) -->
    <div class="ops-head" aria-hidden="true"><span>Operação</span><span>Origem</span><span>Resultado</span><span>Código</span><span>Quando</span><span /></div>
    <ul class="space-y-2 sm:space-y-0">
      <li v-for="h in props.items" :key="h.key" class="ops-item">
        <button type="button" class="ops-row" :aria-expanded="open === h.key" :aria-controls="`op-${h.key}`" @click="toggle(h.key)">
          <span class="font-bold text-app-text">{{ h.kind }} #{{ h.number }}</span>
          <span><span class="ops-origin" :class="originOf(h).tone">{{ originOf(h).text }}</span></span>
          <span class="min-w-0 truncate text-app-text">{{ h.outcome }}</span>
          <span class="font-mono text-app-muted"><span class="sm:hidden">Código </span>{{ h.code }}</span>
          <span class="whitespace-nowrap text-app-muted">{{ when(h.when) }}</span>
          <PhCaretDown class="ops-caret h-4 w-4 text-app-muted" :class="open === h.key ? 'rotate-180' : ''" aria-hidden="true" />
        </button>
        <div v-show="open === h.key" :id="`op-${h.key}`" class="ops-detail" role="region" :aria-label="`Detalhes de ${h.kind} ${h.number}`">
          <dl class="grid grid-cols-1 gap-x-4 gap-y-2 sm:grid-cols-2">
            <div v-if="h.receipt" class="sm:col-span-2">
              <dt>{{ h.receiptOfficial ? 'Recibo oficial' : 'Recibo fictício (simulação — não é oficial)' }}</dt>
              <dd class="flex items-center gap-2">
                <span class="break-all font-mono" :class="h.receiptOfficial ? 'ops-receipt-official' : 'ops-receipt-fake'">{{ h.receipt }}</span>
                <button type="button" class="ops-copy" :aria-label="`Copiar recibo ${h.receipt}`" @click="copy(h.receipt, 'Recibo')"><PhCopy class="h-4 w-4" /></button>
              </dd>
            </div>
            <div v-if="h.protocol" class="sm:col-span-2">
              <dt>Protocolo do lote{{ h.fictitiousProtocol ? ' (fictício — evento não enviado)' : '' }}</dt>
              <dd class="flex items-center gap-2"><span class="break-all font-mono">{{ h.protocol }}</span>
                <button type="button" class="ops-copy" :aria-label="`Copiar protocolo ${h.protocol}`" @click="copy(h.protocol, 'Protocolo')"><PhCopy class="h-4 w-4" /></button></dd>
            </div>
            <div v-if="h.loteCode"><dt>Código do lote</dt><dd class="font-mono">{{ h.loteCode }}</dd></div>
            <div v-if="h.eventCode"><dt>Código do evento</dt><dd class="font-mono">{{ h.eventCode }}</dd></div>
            <div v-if="h.description" class="sm:col-span-2"><dt>Descrição do retorno</dt><dd>{{ h.description }}</dd></div>
            <div v-if="h.error" class="sm:col-span-2"><dt>Motivo</dt><dd>{{ h.error }}</dd></div>
            <div v-if="h.httpStatus"><dt>HTTP</dt><dd class="font-mono">{{ h.httpStatus }}</dd></div>
            <div v-if="h.estimatedSeconds"><dt>Tempo estimado de conclusão</dt><dd>{{ h.estimatedSeconds }} s</dd></div>
            <div v-if="h.processedAt"><dt>Processado pelo eSocial</dt><dd>{{ when(h.processedAt) }}</dd></div>
            <div v-if="h.signature"><dt>Integridade da assinatura do retorno</dt><dd>{{ { valid: 'Íntegra', missing: 'Ausente', invalid: 'Inválida', unsafe_structure: 'Estrutura insegura', unsupported_algorithm: 'Algoritmo não aceito', unsupported_transforms: 'Transformações fora do perfil oficial', not_checked_simulated: 'Não aplicável (simulação)' }[h.signature] ?? h.signature }}</dd></div>
            <div v-if="h.trust"><dt>Confiança no signatário</dt><dd>{{ { trusted: 'Signatário oficial confirmado (cadeia e CNPJ)', no_trust_material: 'Sem material de confiança configurado', untrusted_chain: 'Cadeia não confiável', signer_identity_mismatch: 'Signatário diferente do esperado', signer_not_end_entity: 'Certificado de AC', signer_key_usage: 'Uso de chave incompatível', signer_expired: 'Fora da validade', not_evaluated: 'Não avaliada (integridade falhou)', not_checked_simulated: 'Não aplicável (simulação)' }[h.trust] ?? h.trust }}</dd></div>
            <div v-if="h.duplicate" class="sm:col-span-2"><dt>Observação</dt><dd>Evento já recebido antes: recibo original devolvido (evtDupl).</dd></div>
            <div v-if="h.process"><dt>Iniciado por</dt><dd class="font-mono">{{ h.process }}</dd></div>
            <div><dt>Início / fim</dt><dd>{{ when(h.when) }} → {{ when(h.finishedAt) }}</dd></div>
          </dl>
          <div v-if="h.occurrences.length" class="mt-3">
            <p class="ops-dt">Ocorrências ({{ h.occurrences.length }})</p>
            <ul class="mt-1 space-y-1">
              <li v-for="(o, i) in h.occurrences" :key="i" class="rounded-lg border border-app-border p-2">
                <span :class="String(o.tipo) === '2' ? 'text-app-warning' : 'text-app-danger'" class="font-bold">{{ occurrenceText(o) }}</span>
                <span v-if="o.localizacao" class="block break-all text-app-muted">Local: {{ o.localizacao }}</span>
              </li>
            </ul>
          </div>
        </div>
      </li>
    </ul>
  </div>
</template>

<style scoped>
.ops { font-size:.75rem; }
.ops-head { display:none; }
.ops-row { display:grid; width:100%; grid-template-columns:1fr auto; gap:.25rem .75rem; align-items:center; padding:.6rem .7rem; text-align:left; border-radius:.75rem; }
.ops-row:focus-visible { outline:2px solid rgb(var(--color-primary)); outline-offset:2px; }
.ops-row:hover { background:rgb(var(--color-primary) / .05); }
.ops-item { border:1px solid rgb(var(--color-border)); border-radius:.85rem; background:rgb(var(--color-bg)); }
.ops-caret { transition:transform .15s; justify-self:end; }
.ops-detail { padding:.25rem .8rem .8rem; border-top:1px dashed rgb(var(--color-border)); }
.ops-detail dt, .ops-dt { color:rgb(var(--color-muted)); font-weight:700; font-size:.7rem; }
.ops-detail dd { color:rgb(var(--color-text)); }
.ops-origin { display:inline-flex; border-radius:100px; padding:.15rem .5rem; font-weight:700; border:1px solid rgb(var(--color-border)); white-space:nowrap; }
.ops-origin.simulation { border-style:dashed; border-color:rgb(var(--color-primary) / .5); color:rgb(var(--color-primary)); }
.ops-origin.official { border-color:rgb(var(--color-success) / .4); color:rgb(var(--color-success)); background:rgb(var(--color-success) / .08); }
.ops-origin.warning { border-color:rgb(var(--color-warning) / .4); color:rgb(var(--color-warning)); }
.ops-origin.muted { color:rgb(var(--color-muted)); }
.ops-receipt-official { color:rgb(var(--color-success)); font-weight:700; }
.ops-receipt-fake { color:rgb(var(--color-muted)); text-decoration:line-through dotted; text-decoration-thickness:1px; }
.ops-copy { display:inline-flex; padding:.3rem; border:1px solid rgb(var(--color-border)); border-radius:.5rem; color:rgb(var(--color-text)); }
.ops-copy:hover { border-color:rgb(var(--color-primary)); color:rgb(var(--color-primary)); }
.ops-copy:focus-visible { outline:2px solid rgb(var(--color-primary)); }
/* Desktop: tabela compacta (linhas em grade com cabeçalho), mesmo conteúdo acessível. */
@media (min-width:640px) {
  .ops { border:1px solid rgb(var(--color-border)); border-radius:.85rem; overflow:hidden; }
  .ops-head { display:grid; grid-template-columns:7rem 11rem minmax(0,1fr) 6rem 9.5rem 1.25rem; gap:.75rem; padding:.5rem .7rem;
    background:rgb(var(--color-primary-soft) / .5); font-weight:700; color:rgb(var(--color-text)); }
  .ops-item { border:0; border-top:1px solid rgb(var(--color-border)); border-radius:0; background:transparent; }
  .ops-item:first-child { border-top:0; }
  .ops-row { grid-template-columns:7rem 11rem minmax(0,1fr) 6rem 9.5rem 1.25rem; border-radius:0; }
}
</style>
