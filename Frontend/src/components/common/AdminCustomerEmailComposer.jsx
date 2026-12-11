import { useEffect, useRef, useState } from 'react'
import AdminEmailMessageEditor from './AdminEmailMessageEditor'
import {
  createAdminCustomerEmailTemplate,
  fetchAdminCustomerEmailOptions,
  sendAdminCustomerEmail,
  updateAdminCustomerEmailTemplate,
} from '../../services/adminService'

function emailError(error, fallback) {
  const data = error.response?.data
  return Object.values(data?.errors ?? {}).flat().join(' ') || data?.message || fallback
}

function emailBodyPayload(body, styles) {
  const trimmed = body.trim()
  const start = Array.from(body.slice(0, body.length - body.trimStart().length)).length
  const end = start + Array.from(trimmed).length
  return {
    body: trimmed,
    body_styles: styles
      .filter((range) => range.end > start && range.start < end)
      .map((range) => ({
        ...range,
        start: Math.max(start, range.start) - start,
        end: Math.min(end, range.end) - start,
      })),
  }
}

export default function AdminCustomerEmailComposer({ userId, onViewSent, onNewEmail }) {
  const pendingRef = useRef(false)
  const saveByNameButton = useRef(null)
  const [options, setOptions] = useState(null)
  const [recipient, setRecipient] = useState('')
  const [senderId, setSenderId] = useState('')
  const [templateId, setTemplateId] = useState('')
  const [templateName, setTemplateName] = useState('')
  const [conflictingTemplate, setConflictingTemplate] = useState(null)
  const [subject, setSubject] = useState('')
  const [body, setBody] = useState('')
  const [bodyStyles, setBodyStyles] = useState([])
  const [editorVersion, setEditorVersion] = useState(0)
  const [pending, setPending] = useState(null)
  const [error, setError] = useState('')
  const [notice, setNotice] = useState('')
  const [result, setResult] = useState(null)
  const locked = Boolean(pending || result)
  const hasDraft = Boolean(subject.trim() && body.trim())
  const selectedTemplate = options?.templates.find((template) => String(template.id) === templateId)
  const matchingTemplate = conflictingTemplate ?? options?.templates.find(
    (template) => template.name.localeCompare(templateName.trim(), undefined, { sensitivity: 'accent' }) === 0,
  )

  useEffect(() => {
    const controller = new AbortController()
    fetchAdminCustomerEmailOptions(userId, controller.signal)
      .then((data) => {
        if (controller.signal.aborted) return
        setOptions(data)
        setRecipient(data.recipient ?? '')
        setSenderId(data.senders.length === 1 ? String(data.senders[0].id) : '')
      })
      .catch((requestError) => {
        if (!controller.signal.aborted) setError(emailError(requestError, 'Unable to load email options.'))
      })
    return () => controller.abort()
  }, [userId])

  function chooseTemplate(event) {
    const id = event.target.value
    setTemplateId(id)
    const template = options.templates.find((item) => String(item.id) === id)
    setSubject(template?.subject ?? '')
    setBody(template?.body ?? '')
    setBodyStyles(template?.body_styles ?? [])
    setEditorVersion((version) => version + 1)
    if (template?.sender_id != null) {
      const savedSender = options.senders.find((sender) => String(sender.id) === String(template.sender_id))
      setSenderId(savedSender ? String(savedSender.id) : '')
    }
    setNotice('')
    setError('')
    setConflictingTemplate(null)
  }

  async function submit(event) {
    event.preventDefault()
    if (!recipient.trim() || !senderId || !hasDraft || result || pendingRef.current) return
    pendingRef.current = true
    setPending('send')
    setError('')
    setNotice('')

    try {
      const response = await sendAdminCustomerEmail(userId, {
        sender_id: senderId,
        template_id: selectedTemplate?.id ?? null,
        recipient: recipient.trim(),
        subject,
        ...emailBodyPayload(body, bodyStyles),
      })
      setResult(response)
      setNotice(response.message)
    } catch (requestError) {
      setError(emailError(requestError, 'Unable to send email.'))
    } finally {
      pendingRef.current = false
      setPending(null)
    }
  }

  async function saveTemplate(existingTemplate = null) {
    const name = existingTemplate?.name ?? templateName.trim()
    if (!hasDraft || !name || result || pendingRef.current) return
    pendingRef.current = true
    setPending(existingTemplate ? 'update-template' : 'template')
    setError('')
    setNotice('')

    try {
      const draft = {
        name,
        subject,
        ...emailBodyPayload(body, bodyStyles),
        sender_id: senderId || null,
      }
      const template = existingTemplate
        ? await updateAdminCustomerEmailTemplate(existingTemplate.id, draft)
        : await createAdminCustomerEmailTemplate(draft)
      setOptions((current) => ({
        ...current,
        templates: [...current.templates.filter((item) => String(item.id) !== String(template.id)), template]
          .sort((a, b) => a.name.localeCompare(b.name)),
      }))
      setTemplateId(String(template.id))
      setTemplateName('')
      setConflictingTemplate(null)
      setNotice(existingTemplate ? `Changes saved to “${template.name}”.` : 'Template saved.')
    } catch (requestError) {
      const conflict = requestError.response?.data?.existing_template
      if (!existingTemplate && conflict) {
        setConflictingTemplate(conflict)
      } else {
        setError(emailError(requestError, 'Unable to save the template.'))
      }
    } finally {
      pendingRef.current = false
      setPending(null)
    }
  }

  return (
    <form className="email-compose" onSubmit={submit}>
      {!options && !error && <p className="email-surface email-loading" role="status">Loading email options…</p>}
      {options && (
        <div className="email-compose-layout">
          <section className="email-surface email-editor" aria-label="Message">
            <label>
              To
              <input type="email" value={recipient} maxLength={254} autoComplete="off" placeholder="name@example.com"
                onChange={(event) => setRecipient(event.target.value)} readOnly={Boolean(userId)} disabled={locked} required />
              {options.recipient_name && <small>{options.recipient_name}</small>}
              {userId && !recipient && <small>No email address on file.</small>}
            </label>
            <label>
              From
              <select value={senderId} onChange={(event) => setSenderId(event.target.value)} disabled={locked} required>
                <option value="" disabled>{options.senders.length ? 'Select sender' : 'No senders available'}</option>
                {options.senders.map((sender) => <option key={sender.id} value={sender.id}>{sender.email}</option>)}
              </select>
            </label>
            <label className="email-wide">
              Subject
              <input value={subject} maxLength={200} placeholder="Email subject"
                onChange={(event) => setSubject(event.target.value)} disabled={locked} required />
            </label>
            <AdminEmailMessageEditor key={editorVersion} body={body} styles={bodyStyles} disabled={locked}
              toolbarAction={!result && (
                <button className="email-button email-primary email-send" type="submit"
                  disabled={locked || !hasDraft || !senderId || !recipient.trim()}>
                  {pending === 'send' ? 'Sending…' : 'Send email'}
                </button>
              )}
              onChange={(text, styles) => {
                setBody(text)
                setBodyStyles(styles)
              }} />
          </section>
          <aside className="email-surface email-templates" aria-labelledby="email-templates-title">
            <h2 id="email-templates-title">Templates</h2>
            <label>
              Start from a template
              <select value={templateId} onChange={chooseTemplate} disabled={locked}>
                <option value="">Compose from scratch</option>
                {options.templates.map((template) => <option key={template.id} value={template.id}>{template.name}</option>)}
              </select>
            </label>
            {selectedTemplate && (
              <button className="email-button" type="button" disabled={locked || !hasDraft}
                onClick={() => saveTemplate(selectedTemplate)}>
                {pending === 'update-template' ? 'Saving…' : `Save changes to “${selectedTemplate.name}”`}
              </button>
            )}
            <div className="email-template-fields">
              <h3>Available placeholders</h3>
              <div>{options.placeholders.map((token) => <code key={token}>{token}</code>)}</div>
              <small>
                Customer details come from the registered account matching the To address. Location and date of birth come from its saved birth profile.
              </small>
            </div>
            <details>
              <summary>Save template by name</summary>
              <div className="email-template-save">
                <small>
                  {senderId
                    ? `This template will use ${options.senders.find((sender) => String(sender.id) === senderId)?.email}.`
                    : 'Select a From address to save it with the template.'}
                </small>
                <label>
                  Template name
                  <input
                    value={templateName}
                    maxLength={120}
                    onChange={(event) => {
                      setTemplateName(event.target.value)
                      setConflictingTemplate(null)
                    }}
                    onKeyDown={(event) => {
                      if (event.key !== 'Enter' || event.nativeEvent.isComposing) return
                      event.preventDefault()
                      if (matchingTemplate) saveByNameButton.current?.focus()
                      else saveTemplate()
                    }}
                    disabled={locked}
                  />
                </label>
                {matchingTemplate && (
                  <small role="status">A template named “{matchingTemplate.name}” already exists. Overwriting it saves this draft in its place.</small>
                )}
                <button ref={saveByNameButton} className="email-button" type="button"
                  disabled={locked || !hasDraft || !templateName.trim()} onClick={() => saveTemplate(matchingTemplate)}>
                  {pending === 'template' || (pending === 'update-template' && matchingTemplate)
                    ? 'Saving…'
                    : matchingTemplate ? `Overwrite “${matchingTemplate.name}”` : 'Save as a new template'}
                </button>
              </div>
            </details>
          </aside>
        </div>
      )}
      {error && <p className="email-feedback" data-tone="error" role="alert">{error}</p>}
      {notice && <p className="email-feedback" role="status">{notice}</p>}
      {result && (
        <footer className="email-compose-actions">
          <button className="email-button" type="button" onClick={onNewEmail}>New email</button>
          <button className="email-button email-primary" type="button" onClick={() => onViewSent(result.id)}>
            {result.id ? 'View sent email' : 'View sent history'}
          </button>
        </footer>
      )}
    </form>
  )
}
