// Tailwind 3 emitted plugin components (typography's .prose, .container) without
// !important. Tailwind 4 turns them into utilities, so `important: true` would let
// .prose beat the app's own .prose rules in tailwind.css. Strip it from them again.
const componentsNotImportant = {
  postcssPlugin: 'pm-components-not-important',
  Declaration(decl) {
    for (let node = decl.parent; node && node.type !== 'root'; node = node.parent) {
      if (node.type === 'rule' && node.selectors.every((sel) => /^\.(prose(-sm)?|container)(?![\w-])/.test(sel))) {
        decl.important = false
        return
      }
    }
  },
}

// Tailwind 3 put space-* / divide-* on every child after the first, at (0,2,0).
// Tailwind 4 puts them on every child before the last inside :where() (0,0,0), so a
// child's own margin or border class changes the gap. Turn the rules back into v3's.
const SWAP = {
  'margin-block-start': 'margin-block-end',
  'margin-inline-start': 'margin-inline-end',
  'border-top-width': 'border-bottom-width',
  'border-inline-start-width': 'border-inline-end-width',
}
const spaceDivideAsV3 = {
  postcssPlugin: 'pm-space-divide-as-v3',
  Rule(rule) {
    const parts = rule.selectors.map((sel) => sel.replace(/\s+/g, '').match(/^:where\((\.(?:\\.|[^>])+)>:not\(:last-child\)\)$/))
    if (!parts.every(Boolean)) return
    rule.selectors = parts.map((m) => `${m[1]}>:not([hidden])~:not([hidden])`)
    rule.walkDecls((decl) => {
      const other = SWAP[decl.prop] || Object.keys(SWAP).find((key) => SWAP[key] === decl.prop)
      if (other) decl.prop = other
      else if (/^(margin-block|margin-inline)$/.test(decl.prop)) decl.value = decl.value.split(/\s+(?![^(]*\))/).reverse().join(' ')
    })
  },
}

// Tailwind 3 border-width utilities set no border-style (Preflight did, and it is off),
// so outside the app's own resets a bare `border` drew nothing. Tailwind 4 adds
// border-style: var(--tw-border-style) to each of them; drop it again.
const borderStyleAsV3 = {
  postcssPlugin: 'pm-border-style-as-v3',
  Declaration(decl) {
    if (/^border(-[a-z]+)*-style$/.test(decl.prop) && decl.value.trim() === 'var(--tw-border-style)') decl.remove()
  },
}

module.exports = {
  plugins: [
    require('postcss-nested'),
    require('@tailwindcss/postcss'),
    componentsNotImportant,
    spaceDivideAsV3,
    borderStyleAsV3,
    require('autoprefixer'),
  ],
}
