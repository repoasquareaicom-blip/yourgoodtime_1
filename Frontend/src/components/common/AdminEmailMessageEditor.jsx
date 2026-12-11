import { Fragment, useEffect, useEffectEvent, useLayoutEffect, useRef, useState } from 'react'

const sizes = [12, 14, 16, 18, 20, 24, 28, 32, 36]
const messageLimit = 10000

function characterStyles(length, styles) {
  const marks = Array(length).fill(null)
  for (const { start, end, ...style } of styles) {
    marks.fill(style, start, end)
  }
  return marks
}

function styleRanges(marks) {
  const ranges = []
  marks.forEach((style, index) => {
    if (!style || !Object.keys(style).length) return
    const previous = ranges.at(-1)
    if (previous?.end === index && ['bold', 'italic', 'size', 'color'].every((key) => previous[key] === style[key])) {
      previous.end = index + 1
    } else {
      ranges.push({ start: index, end: index + 1, ...style })
    }
  })
  return ranges
}

function fontStyles({ bold, italic, size, color }) {
  return { fontWeight: bold ? '700' : '', fontStyle: italic ? 'italic' : '', fontSize: size ? `${size}px` : '', color: color ?? '' }
}

function writeEditor(editor, body, styles) {
  const text = Array.from(body)
  const fragment = document.createDocumentFragment()
  let offset = 0
  for (const range of styles) {
    if (offset < range.start) fragment.append(text.slice(offset, range.start).join(''))
    const span = document.createElement('span')
    Object.assign(span.style, fontStyles(range))
    if (range.color) span.dataset.emailColor = range.color
    span.textContent = text.slice(range.start, range.end).join('')
    fragment.append(span)
    offset = range.end
  }
  if (offset < text.length) fragment.append(text.slice(offset).join(''))
  if (body.endsWith('\n')) {
    const end = document.createElement('br')
    end.dataset.emailEnd = ''
    fragment.append(end)
  }
  editor.replaceChildren(fragment)
}

function readEditor(editor) {
  const text = []
  const marks = []

  function append(value, style) {
    for (const character of value) {
      text.push(character)
      marks.push(style)
    }
  }

  function readNode(node, inherited) {
    if (node.nodeType === Node.TEXT_NODE) {
      append(node.data, inherited)
      return
    }
    if (!(node instanceof HTMLElement)) return
    if (node.tagName === 'BR') {
      if (!('emailEnd' in node.dataset) && (node.nextSibling || node.previousSibling)) append('\n', inherited)
      return
    }
    if (['DIV', 'P'].includes(node.tagName) && node.previousSibling) append('\n', inherited)
    const style = { ...inherited }
    if (node.style.fontWeight === '700' || node.style.fontWeight === 'bold' || node.tagName === 'B') style.bold = true
    if (node.style.fontStyle === 'italic' || node.tagName === 'I') style.italic = true
    if (node.style.fontSize.endsWith('px')) style.size = Number.parseInt(node.style.fontSize, 10)
    if (node.dataset.emailColor) style.color = node.dataset.emailColor
    node.childNodes.forEach((child) => readNode(child, style))
  }

  editor.childNodes.forEach((node) => readNode(node, null))
  return { body: text.join(''), styles: styleRanges(marks), length: text.length }
}

function readSelection(editor) {
  const selection = document.getSelection()
  if (!selection?.rangeCount) return null
  const range = selection.getRangeAt(0)
  if (!editor.contains(range.startContainer) || !editor.contains(range.endContainer)) return null

  const before = document.createRange()
  before.selectNodeContents(editor)
  before.setEnd(range.startContainer, range.startOffset)
  const start = Array.from(before.toString()).length
  return [start, start + Array.from(range.toString()).length]
}

function restoreSelection(editor, start, end) {
  editor.focus()
  const range = document.createRange()
  range.setStart(editor, 0)
  range.setEnd(editor, 0)
  const walker = document.createTreeWalker(editor, NodeFilter.SHOW_TEXT)
  let offset = 0
  for (let node = walker.nextNode(); node; node = walker.nextNode()) {
    const characters = Array.from(node.data)
    const nextOffset = offset + characters.length
    if (start >= offset && start <= nextOffset) range.setStart(node, characters.slice(0, start - offset).join('').length)
    if (end <= nextOffset) {
      range.setEnd(node, characters.slice(0, end - offset).join('').length)
      break
    }
    offset = nextOffset
  }
  const selection = document.getSelection()
  selection.removeAllRanges()
  selection.addRange(range)
}

export function FormattedEmailBody({ body, styles = [] }) {
  if (!styles.length) return body
  const text = Array.from(body)
  let offset = 0
  const segments = styles.map(({ start, end, bold, italic, size, color }) => {
    const precedingText = text.slice(offset, start).join('')
    offset = end
    return (
      <Fragment key={start}>
        {precedingText}
        <span style={fontStyles({ bold, italic, size, color })}>
          {text.slice(start, end).join('')}
        </span>
      </Fragment>
    )
  })
  return <>{segments}{text.slice(offset).join('')}</>
}

export default function AdminEmailMessageEditor({ body, styles, disabled, toolbarAction, onChange }) {
  const editor = useRef(null)
  const lastEdit = useRef(null)
  const [selection, setSelection] = useState([0, 0])
  const [start, end] = selection
  const hasSelection = start < end
  const currentStyle = styles.find((range) => range.start <= start && range.end >= end)

  useLayoutEffect(() => {
    if (lastEdit.current?.body === body && lastEdit.current?.styles === styles) return
    writeEditor(editor.current, body, styles)
    lastEdit.current = { body, styles }
  }, [body, styles])

  function setEditorContent(text, nextStyles, nextSelection) {
    writeEditor(editor.current, text, nextStyles)
    lastEdit.current = { body: text, styles: nextStyles }
    onChange(text, nextStyles)
    if (nextSelection) {
      setSelection(nextSelection)
      restoreSelection(editor.current, ...nextSelection)
    }
  }

  function insertText(value) {
    const [from, to] = readSelection(editor.current) ?? selection
    const characters = Array.from(body)
    const insert = Array.from(value.replace(/\r\n?/g, '\n')).slice(0, Math.max(0, messageLimit - characters.length + to - from))
    if (!insert.length) return
    const marks = characterStyles(characters.length, styles)
    const insertedStyle = from === to ? marks[from - 1] : marks[from]
    const text = [...characters.slice(0, from), ...insert, ...characters.slice(to)].join('')
    const nextStyles = styleRanges([...marks.slice(0, from), ...insert.map(() => insertedStyle), ...marks.slice(to)])
    const caret = from + insert.length
    setEditorContent(text, nextStyles, [caret, caret])
  }

  const onBeforeInput = useEffectEvent((event) => {
    if (!disabled && !event.isComposing && ['insertParagraph', 'insertLineBreak'].includes(event.inputType)) {
      event.preventDefault()
      insertText('\n')
    }
  })

  useEffect(() => {
    const element = editor.current
    const handleBeforeInput = (event) => onBeforeInput(event)
    function handleSelection() {
      if (document.activeElement !== element) return
      const next = readSelection(element)
      if (next) setSelection((current) => current[0] === next[0] && current[1] === next[1] ? current : next)
    }
    element.addEventListener('beforeinput', handleBeforeInput)
    document.addEventListener('selectionchange', handleSelection)
    return () => {
      element.removeEventListener('beforeinput', handleBeforeInput)
      document.removeEventListener('selectionchange', handleSelection)
    }
  }, [])

  function captureEdit() {
    const next = readEditor(editor.current)
    if (next.length > messageLimit) {
      const caret = Math.min(readSelection(editor.current)?.[0] ?? messageLimit, messageLimit)
      const text = Array.from(next.body).slice(0, messageLimit).join('')
      const ranges = next.styles.filter((range) => range.start < messageLimit)
        .map((range) => ({ ...range, end: Math.min(range.end, messageLimit) }))
      setEditorContent(text, ranges, [caret, caret])
      return
    }
    lastEdit.current = next
    onChange(next.body, next.styles)
  }

  function applyStyle(update, restoreFocus = true) {
    if (!hasSelection || disabled) return
    const characters = Array.from(body)
    const marks = characterStyles(characters.length, styles)
    for (let index = start; index < end; index += 1) {
      marks[index] = update(marks[index] ?? {})
    }
    setEditorContent(body, styleRanges(marks), restoreFocus ? [start, end] : null)
  }

  function toggle(mark) {
    const active = Boolean(currentStyle?.[mark])
    applyStyle((existing) => {
      const updated = { ...existing }
      if (active) delete updated[mark]
      else updated[mark] = true
      return updated
    })
  }

  return (
    <div className="email-wide email-message-editor">
      <span className="email-message-label" id="email-message-label">Message</span>
      <div className="email-formatting" role="group" aria-label="Message actions">
        <button className="email-button" type="button" disabled={disabled || !hasSelection}
          aria-pressed={Boolean(currentStyle?.bold)} onClick={() => toggle('bold')}><strong>Bold</strong></button>
        <button className="email-button" type="button" disabled={disabled || !hasSelection}
          aria-pressed={Boolean(currentStyle?.italic)} onClick={() => toggle('italic')}><em>Italic</em></button>
        <label>
          Font size
          <select value={currentStyle?.size ?? ''} disabled={disabled || !hasSelection} onChange={(event) => {
            const size = Number(event.target.value)
            applyStyle((existing) => ({ ...existing, size }))
          }}>
            <option value="" disabled>Default</option>
            {sizes.map((size) => <option value={size} key={size}>{size} px</option>)}
          </select>
        </label>
        <label>
          Text color
          <input type="color" value={currentStyle?.color ?? '#142c4d'} disabled={disabled || !hasSelection}
            onChange={(event) => {
              const color = event.currentTarget.value
              applyStyle((existing) => ({ ...existing, color }), false)
            }} />
        </label>
        <button className="email-button" type="button" disabled={disabled || !hasSelection}
          onClick={() => applyStyle(() => null)}>Clear formatting</button>
        {toolbarAction}
      </div>
      <div ref={editor} className="email-rich-message" role="textbox" aria-multiline="true" aria-required="true"
        aria-labelledby="email-message-label" aria-describedby="email-formatting-help" aria-readonly={disabled}
        contentEditable={!disabled} data-empty={!body} onInput={(event) => {
          if (!event.nativeEvent.isComposing) captureEdit()
        }} onCompositionEnd={captureEdit} onPaste={(event) => {
          event.preventDefault()
          if (!disabled) insertText(event.clipboardData.getData('text/plain'))
        }} onDrop={(event) => event.preventDefault()} />
      <small id="email-formatting-help">Select text to apply formatting.</small>
    </div>
  )
}
