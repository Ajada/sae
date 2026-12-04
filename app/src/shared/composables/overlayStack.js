/*
 * Pilha de camadas sobrepostas (drawers, diálogos). Garante que:
 *  - teclado (Esc, Tab) é tratado SOMENTE pela camada do topo — um diálogo aberto sobre um drawer
 *    fecha só o diálogo;
 *  - a rolagem do <body> fica bloqueada enquanto houver qualquer camada aberta (contador), e é
 *    restaurada ao valor original apenas quando a última fecha;
 *  - ao fechar uma camada, o foco volta ao elemento que a abriu (ex.: botão dentro do drawer).
 *
 * Sem dependência de Vue: `createOverlayStack(doc)` recebe o document (permite teste em Node).
 */
export function createOverlayStack(doc) {
  const layers = []
  let savedOverflow = ''

  function onKeydown(event) {
    const top = layers[layers.length - 1]
    if (!top) return
    top.onKeydown?.(event)
  }

  function push(layer) {
    const entry = { ...layer, opener: doc.activeElement ?? null }
    if (layers.length === 0) {
      savedOverflow = doc.body.style.overflow
      doc.body.style.overflow = 'hidden'
      doc.addEventListener('keydown', onKeydown, true)
    }
    layers.push(entry)
    return entry
  }

  function remove(entry, { restoreFocus = true } = {}) {
    const index = layers.indexOf(entry)
    if (index === -1) return
    layers.splice(index, 1)
    if (layers.length === 0) {
      doc.removeEventListener('keydown', onKeydown, true)
      doc.body.style.overflow = savedOverflow
    }
    if (restoreFocus && entry.opener && typeof entry.opener.focus === 'function' && doc.contains?.(entry.opener) !== false) {
      entry.opener.focus()
    }
  }

  return {
    push,
    remove,
    isTop: (entry) => layers[layers.length - 1] === entry,
    get size() { return layers.length },
  }
}

let shared = null
/** Pilha única da aplicação (navegador). */
export function overlayStack() {
  shared ??= createOverlayStack(document)
  return shared
}
