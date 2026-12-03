/**
 * Load the rrweb-player build the package serves (a UMD bundle that sets
 * `window.rrwebPlayer`), once per page. Served by the host, so no npm package
 * and no CDN; the player only ever replays what the SDK recorded, masked.
 */
let pending = null

function appendOnce(tag, attributes) {
  const selector = tag === 'link' ? `link[href="${attributes.href}"]` : `script[src="${attributes.src}"]`
  const existing = document.head.querySelector(selector)
  if (existing) {
    return existing
  }

  const node = document.createElement(tag)
  Object.assign(node, attributes)
  document.head.append(node)

  return node
}

export function loadRrwebPlayer(scriptUrl, styleUrl) {
  if (window.rrwebPlayer) {
    return Promise.resolve(window.rrwebPlayer.default ?? window.rrwebPlayer.Player)
  }

  pending ??= new Promise((resolve, reject) => {
    if (styleUrl) {
      appendOnce('link', { rel: 'stylesheet', href: styleUrl })
    }

    const script = appendOnce('script', { src: scriptUrl, async: true })
    script.addEventListener('load', () => {
      const Player = window.rrwebPlayer?.default ?? window.rrwebPlayer?.Player
      Player ? resolve(Player) : reject(new Error('rrweb-player did not load'))
    })
    script.addEventListener('error', () => {
      pending = null
      reject(new Error('rrweb-player failed to load'))
    })
  })

  return pending
}
