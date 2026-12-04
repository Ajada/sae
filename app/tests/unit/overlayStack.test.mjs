// Testes da pilha de camadas (BaseDrawer + ConfirmDialog). Executar: npm run test:unit  (node --test, sem dependências)
import { test } from 'node:test'
import assert from 'node:assert/strict'
import { createOverlayStack } from '../../src/shared/composables/overlayStack.js'

function fakeDocument() {
  const listeners = []
  const doc = {
    activeElement: null,
    body: { style: { overflow: 'auto' } },
    addEventListener: (type, fn, capture) => listeners.push({ type, fn, capture }),
    removeEventListener: (type, fn) => { const i = listeners.findIndex(l => l.type === type && l.fn === fn); if (i >= 0) listeners.splice(i, 1) },
    contains: () => true,
    // Dispara como o navegador: todos os listeners registrados no document recebem o evento.
    press(key) {
      const event = { key, defaultPrevented: false, stopped: false, preventDefault() { this.defaultPrevented = true }, stopPropagation() { this.stopped = true } }
      for (const l of [...listeners]) if (l.type === 'keydown') l.fn(event)
      return event
    },
    listenerCount: () => listeners.filter(l => l.type === 'keydown').length,
  }
  return doc
}
const element = (doc, name) => ({ name, focus() { doc.activeElement = this } })

test('Esc com diálogo sobre drawer afeta somente a camada superior', () => {
  const doc = fakeDocument()
  const stack = createOverlayStack(doc)
  const closed = []
  const drawer = stack.push({ onKeydown: e => { if (e.key === 'Escape') closed.push('drawer') } })
  const dialog = stack.push({ onKeydown: e => { if (e.key === 'Escape') closed.push('dialog') } })

  doc.press('Escape')
  assert.deepEqual(closed, ['dialog'], 'Somente o diálogo trata o Esc')
  assert.equal(doc.listenerCount(), 1, 'Um único listener global, não um por camada')

  stack.remove(dialog)
  doc.press('Escape')
  assert.deepEqual(closed, ['dialog', 'drawer'], 'Depois de fechar o diálogo, o Esc volta a fechar o drawer')
  stack.remove(drawer)
  assert.equal(doc.listenerCount(), 0)
})

test('Rolagem segue bloqueada quando o diálogo fecha e o drawer continua aberto', () => {
  const doc = fakeDocument()
  const stack = createOverlayStack(doc)
  const drawer = stack.push({})
  assert.equal(doc.body.style.overflow, 'hidden')
  const dialog = stack.push({})
  stack.remove(dialog)
  assert.equal(doc.body.style.overflow, 'hidden', 'Drawer ainda aberto: rolagem bloqueada')
  stack.remove(drawer)
  assert.equal(doc.body.style.overflow, 'auto', 'Valor original restaurado ao fechar a última camada')
})

test('Foco volta ao elemento que abriu cada camada', () => {
  const doc = fakeDocument()
  const stack = createOverlayStack(doc)
  const pageButton = element(doc, 'botão da página')
  const revokeButton = element(doc, 'botão Revogar dentro do drawer')

  pageButton.focus()
  const drawer = stack.push({})
  revokeButton.focus()
  const dialog = stack.push({})
  element(doc, 'campo do diálogo').focus()

  stack.remove(dialog)
  assert.equal(doc.activeElement, revokeButton, 'Ao fechar o diálogo, foco volta ao botão dentro do drawer')
  stack.remove(drawer)
  assert.equal(doc.activeElement, pageButton, 'Ao fechar o drawer, foco volta ao botão da página')
})

test('Fechar uma camada inferior primeiro não quebra a pilha', () => {
  const doc = fakeDocument()
  const stack = createOverlayStack(doc)
  const calls = []
  const drawer = stack.push({ onKeydown: () => calls.push('drawer') })
  const dialog = stack.push({ onKeydown: () => calls.push('dialog') })
  stack.remove(drawer, { restoreFocus: false })
  assert.equal(doc.body.style.overflow, 'hidden', 'Diálogo ainda aberto')
  doc.press('Escape')
  assert.deepEqual(calls, ['dialog'])
  assert.ok(stack.isTop(dialog))
  stack.remove(dialog)
  assert.equal(doc.body.style.overflow, 'auto')
  stack.remove(dialog)
  assert.equal(stack.size, 0, 'Remover duas vezes é seguro (idempotente)')
})
