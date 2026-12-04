// PR 8: posição de menus flutuantes renderizados fora de contêineres com rolagem (Teleport para o body).
// Pura e testável: recebe o retângulo do botão, o tamanho do menu e o tamanho da janela.

const MARGIN = 8

/**
 * @param {{top:number,bottom:number,left:number,right:number}} trigger  getBoundingClientRect() do botão
 * @param {{width:number,height:number}} menu
 * @param {{width:number,height:number}} viewport
 * @returns {{top:number,left:number,width:number,maxHeight:number,placement:'below'|'above'}}
 */
export function menuPosition(trigger, menu, viewport) {
  const width = Math.min(menu.width, Math.max(160, viewport.width - MARGIN * 2))
  // Alinha a borda direita do menu à do botão; nunca sai da janela.
  let left = trigger.right - width
  left = Math.max(MARGIN, Math.min(left, viewport.width - width - MARGIN))
  const spaceBelow = viewport.height - trigger.bottom - MARGIN
  const spaceAbove = trigger.top - MARGIN
  const placement = menu.height <= spaceBelow || spaceBelow >= spaceAbove ? 'below' : 'above'
  const maxHeight = Math.max(120, (placement === 'below' ? spaceBelow : spaceAbove) - 4)
  const height = Math.min(menu.height, maxHeight)
  const top = placement === 'below' ? trigger.bottom + 4 : trigger.top - 4 - height
  return { top: Math.max(MARGIN, top), left, width, maxHeight, placement }
}
