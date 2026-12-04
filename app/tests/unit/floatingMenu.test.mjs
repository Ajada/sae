import { test } from 'node:test'
import assert from 'node:assert/strict'
import { menuPosition } from '../../src/shared/utils/floatingMenu.js'

const vp = { width: 1280, height: 800 }

test('menu abre abaixo, alinhado à direita do botão e dentro da janela', () => {
  const p = menuPosition({ top: 100, bottom: 140, left: 1200, right: 1240 }, { width: 272, height: 120 }, vp)
  assert.equal(p.placement, 'below')
  assert.equal(p.top, 144)
  assert.equal(p.left, 1240 - 272)
})

test('sem espaço abaixo, abre acima (linha no fim da tabela)', () => {
  const p = menuPosition({ top: 740, bottom: 780, left: 900, right: 940 }, { width: 272, height: 140 }, vp)
  assert.equal(p.placement, 'above')
  assert.ok(p.top + 140 <= 740)
})

test('celular estreito: nunca recorta à esquerda nem à direita', () => {
  const p = menuPosition({ top: 200, bottom: 240, left: 10, right: 50 }, { width: 272, height: 120 }, { width: 320, height: 640 })
  assert.ok(p.left >= 8)
  assert.ok(p.left + p.width <= 320 - 8)
  const narrow = menuPosition({ top: 200, bottom: 240, left: 200, right: 240 }, { width: 272, height: 120 }, { width: 240, height: 640 })
  assert.equal(narrow.width, 224)
  assert.equal(narrow.left, 8)
})

test('menu mais alto que o espaço disponível ganha rolagem interna', () => {
  const p = menuPosition({ top: 300, bottom: 340, left: 600, right: 640 }, { width: 272, height: 900 }, vp)
  assert.ok(p.maxHeight < 900)
})
