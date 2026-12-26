// Read only the header. PHP validates all records before persisting an import.
export function bankCsvHeaders(text, delimiter) {
  const fields = []
  let field = ''
  let quoted = false
  const separator = delimiter === 'tab' ? '\t' : delimiter
  const source = text.replace(/^\uFEFF/, '')

  for (let i = 0; i < source.length; i++) {
    const char = source[i]
    if (quoted && char === '"' && source[i + 1] === '"') {
      field += '"'
      i++
    } else if (char === '"' && (quoted || field === '')) {
      quoted = !quoted
    } else if (!quoted && char === separator) {
      fields.push(field.trim())
      field = ''
    } else if (!quoted && (char === '\r' || char === '\n')) {
      break
    } else {
      field += char
    }
  }

  return quoted ? [] : [...fields, field.trim()]
}

export function detectBankDelimiter(text) {
  const counts = new Map([[',', 0], [';', 0], ['\t', 0], ['|', 0]])
  let quoted = false
  for (const char of text) {
    if (char === '"') quoted = !quoted
    if (quoted) continue
    if (char === '\r' || char === '\n') break
    if (counts.has(char)) counts.set(char, counts.get(char) + 1)
  }
  const [separator] = [...counts].sort((a, b) => b[1] - a[1])[0]
  return separator === '\t' ? 'tab' : separator
}
