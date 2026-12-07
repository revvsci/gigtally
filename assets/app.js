(function () {
  'use strict';

  const { createElement: h, Fragment, useEffect, useMemo, useRef, useState } = window.wp.element;
  const cfg = window.GigTallyConfig;

  function apiUrl(path, params = {}) {
    const requestPath = String(path).replace(/^\//, '');
    const queryAt = requestPath.indexOf('?');
    const route = queryAt === -1 ? requestPath : requestPath.slice(0, queryAt);
    const query = new URLSearchParams(queryAt === -1 ? '' : requestPath.slice(queryAt + 1));
    const url = new URL(cfg.api, window.location.href);

    if (url.searchParams.has('rest_route')) {
      const baseRoute = url.searchParams.get('rest_route') || '/';
      url.searchParams.set('rest_route', `${baseRoute.replace(/\/?$/, '/')}${route}`);
    } else {
      url.pathname = `${url.pathname.replace(/\/?$/, '/')}${route}`;
    }

    query.forEach((value, key) => url.searchParams.set(key, value));
    Object.entries(params).forEach(([key, value]) => {
      if (value !== '' && value != null) url.searchParams.set(key, String(value));
    });
    return url.toString();
  }

  async function api(path, options = {}) {
    const init = { credentials: 'same-origin', ...options, headers: { 'X-WP-Nonce': cfg.nonce, ...(options.headers || {}) } };
    if (init.body && !(init.body instanceof FormData)) {
      init.headers['Content-Type'] = 'application/json';
      init.body = JSON.stringify(init.body);
    }
    const response = await fetch(apiUrl(path), init);
    const body = await response.json().catch(() => ({}));
    if (!response.ok) {
      if (response.status === 401 && typeof clearAudioQueue === 'function') clearAudioQueue().catch(() => {});
      throw new Error(body.message || 'Something went wrong.');
    }
    return body.data === undefined ? body : body.data;
  }

  const AUDIO_DB = 'gigtally-audio-v1';
  const AUDIO_STORE = 'recordings';
  const AUDIO_MAX_AGE = 7 * 24 * 60 * 60 * 1000;
  function audioDb() {
    return new Promise((resolve, reject) => {
      const request = indexedDB.open(AUDIO_DB, 1);
      request.onupgradeneeded = () => request.result.createObjectStore(AUDIO_STORE, { keyPath: 'id' });
      request.onsuccess = () => resolve(request.result);
      request.onerror = () => reject(request.error);
    });
  }
  async function audioTransaction(mode, callback) {
    const db = await audioDb();
    return new Promise((resolve, reject) => {
      const tx = db.transaction(AUDIO_STORE, mode); const store = tx.objectStore(AUDIO_STORE); let result;
      try { result = callback(store); } catch (error) { reject(error); return; }
      tx.oncomplete = () => { db.close(); resolve(result); };
      tx.onerror = () => { db.close(); reject(tx.error); };
    });
  }
  async function listAudioQueue() {
    const db = await audioDb();
    return new Promise((resolve, reject) => {
      const tx = db.transaction(AUDIO_STORE, 'readonly'); const request = tx.objectStore(AUDIO_STORE).getAll();
      request.onsuccess = () => resolve((request.result || []).sort((a, b) => a.createdAt - b.createdAt));
      request.onerror = () => reject(request.error); tx.oncomplete = () => db.close();
    });
  }
  const putAudioItem = item => audioTransaction('readwrite', store => store.put(item));
  const deleteAudioItem = id => audioTransaction('readwrite', store => store.delete(id));
  async function clearAudioQueue(broadcast = true) { if (!window.indexedDB) return; const db = await audioDb(); await new Promise((resolve, reject) => { const tx = db.transaction(AUDIO_STORE, 'readwrite'); tx.objectStore(AUDIO_STORE).clear(); tx.oncomplete = resolve; tx.onerror = () => reject(tx.error); }); db.close(); if (broadcast) localStorage.setItem('gigtally-audio-logout', String(Date.now())); }
  async function queueRecording(blob) {
    const item = { id: crypto.randomUUID ? crypto.randomUUID() : `${Date.now()}-${Math.random()}`, blob, mimeType: blob.type || 'audio/webm', createdAt: Date.now(), userId: Number(cfg.userId), organizationId: Number(cfg.organizationId), attempts: 0, status: 'pending' };
    await putAudioItem(item); return item;
  }
  async function uploadAudioItem(item, manual = false) {
    if (Number(item.userId) !== Number(cfg.userId) || Number(item.organizationId) !== Number(cfg.organizationId)) { await deleteAudioItem(item.id); throw new Error('A queued recording belonged to another account and was removed.'); }
    if (Date.now() - item.createdAt >= AUDIO_MAX_AGE) { await deleteAudioItem(item.id); throw new Error('A recording expired after seven days and was discarded.'); }
    if (!manual && Number(item.attempts) >= 5) return null;
    const next = { ...item, attempts: Number(item.attempts) + 1, status: 'uploading' }; await putAudioItem(next);
    try {
      const form = new FormData(); form.append('audio', item.blob, 'gigtally-recording.webm');
      const result = await api('transcribe', { method: 'POST', body: form }); await deleteAudioItem(item.id); return result;
    } catch (error) {
      next.status = next.attempts >= 5 ? 'failed' : 'pending'; await putAudioItem(next); throw error;
    }
  }
  async function cleanAudioQueue() {
    if (!window.indexedDB) return 0;
    const items = await listAudioQueue(); let expired = 0;
    for (const item of items) {
      if (Number(item.userId) !== Number(cfg.userId) || Number(item.organizationId) !== Number(cfg.organizationId)) await deleteAudioItem(item.id);
      else if (Date.now() - item.createdAt >= AUDIO_MAX_AGE) { await deleteAudioItem(item.id); expired++; }
    }
    return expired;
  }
  const signalAudioQueue = () => window.dispatchEvent(new CustomEvent('gigtally-audio-changed'));
  async function signOut(event) { event.preventDefault(); await clearAudioQueue().catch(() => {}); window.location.assign(cfg.logout); }

  const money = value => new Intl.NumberFormat('en-US', { style: 'currency', currency: 'USD' }).format(Number(value || 0));
  const hours = minutes => `${(Number(minutes || 0) / 60).toLocaleString('en-US', { maximumFractionDigits: 2 })} hrs`;
  const shortHours = minutes => `${(Number(minutes || 0) / 60).toLocaleString('en-US', { maximumFractionDigits: 2 })}`;
  const dateValue = date => `${date.getFullYear()}-${String(date.getMonth() + 1).padStart(2, '0')}-${String(date.getDate()).padStart(2, '0')}`;
  const clock = seconds => `${Math.floor(seconds / 60)}:${String(seconds % 60).padStart(2, '0')}`;
  const prettyDate = value => {
    if (!value) return '';
    const d = new Date(value + 'T12:00:00');
    const today = new Date();
    if (d.toDateString() === today.toDateString()) return 'Today';
    const yesterday = new Date(); yesterday.setDate(today.getDate() - 1);
    if (d.toDateString() === yesterday.toDateString()) return 'Yesterday';
    return d.toLocaleDateString('en-US', { month: 'short', day: 'numeric' });
  };
  const fullDate = value => value ? new Date(value + 'T12:00:00').toLocaleDateString('en-US', { weekday: 'short', month: 'short', day: 'numeric', year: 'numeric' }) : '';
  const servicePeriod = (start, end) => {
    if (!start) return '';
    const first = new Date(start + 'T12:00:00'); const last = new Date((end || start) + 'T12:00:00');
    if (start === (end || start)) return first.toLocaleDateString('en-US', { month: 'short', day: 'numeric', year: 'numeric' });
    if (first.getFullYear() === last.getFullYear() && first.getMonth() === last.getMonth()) return `${first.toLocaleDateString('en-US', { month: 'short', day: 'numeric' })}–${last.getDate()}, ${last.getFullYear()}`;
    return `${first.toLocaleDateString('en-US', { month: 'short', day: 'numeric' })}–${last.toLocaleDateString('en-US', { month: 'short', day: 'numeric', year: 'numeric' })}`;
  };
  const periodTypeLabel = value => ({ single_day: 'Single day', weekly: 'Weekly', monthly: 'Monthly', custom: 'Custom period' }[value] || 'Custom period');
  const qs = values => new URLSearchParams(Object.entries(values).filter(([, v]) => v !== '' && v != null)).toString();
  const statusLabel = value => ({ on_hold: 'On hold', active: 'Active', draft: 'Draft', pending: 'Needs review', accepted: 'Accepted', dismissed: 'Dismissed', confirmed: 'Needs approval', approved: 'Approved', invoiced: 'Invoiced', ready: 'Ready', sent: 'Sent', paid: 'Paid', void: 'Void', overdue: 'Overdue', completed: 'Completed', archived: 'Archived' }[value] || value);
  const groupByDate = entries => entries.reduce((groups, entry) => ({ ...groups, [entry.entry_date]: [...(groups[entry.entry_date] || []), entry] }), {});

  function Icon({ name, size = 22 }) {
    const paths = {
      home: h('path', { d: 'M3 11.5 12 4l9 7.5V21a1 1 0 0 1-1 1h-5v-7H9v7H4a1 1 0 0 1-1-1z' }),
      projects: h(Fragment, null, h('rect', { x: 3, y: 5, width: 18, height: 16, rx: 2 }), h('path', { d: 'M8 5V3h8v2M3 11h18' })),
      reports: h(Fragment, null, h('path', { d: 'M4 20V10M10 20V4M16 20v-7M22 20H2' })),
      review: h(Fragment, null, h('path', { d: 'M4 5h16v14H4z' }), h('path', { d: 'm4 8 8 5 8-5M8 3h8' })),
      invoices: h(Fragment, null, h('path', { d: 'M6 2h12v20l-3-2-3 2-3-2-3 2z' }), h('path', { d: 'M9 8h6M9 12h6M9 16h3' })),
      settings: h(Fragment, null, h('circle', { cx: 12, cy: 12, r: 3 }), h('path', { d: 'M19.4 15a1.7 1.7 0 0 0 .34 1.88l.06.06-2.83 2.83-.06-.06a1.7 1.7 0 0 0-1.88-.34 1.7 1.7 0 0 0-1.03 1.56V21h-4v-.08A1.7 1.7 0 0 0 9 19.37a1.7 1.7 0 0 0-1.88.34l-.06.06-2.83-2.83.06-.06A1.7 1.7 0 0 0 4.63 15 1.7 1.7 0 0 0 3.08 14H3v-4h.08A1.7 1.7 0 0 0 4.63 9a1.7 1.7 0 0 0-.34-1.88l-.06-.06 2.83-2.83.06.06A1.7 1.7 0 0 0 9 4.63h.01A1.7 1.7 0 0 0 10 3.08V3h4v.08A1.7 1.7 0 0 0 15 4.63a1.7 1.7 0 0 0 1.88-.34l.06-.06 2.83 2.83-.06.06A1.7 1.7 0 0 0 19.37 9v.01A1.7 1.7 0 0 0 20.92 10H21v4h-.08A1.7 1.7 0 0 0 19.4 15z' })),
      mic: h(Fragment, null, h('rect', { x: 8, y: 2, width: 8, height: 13, rx: 4 }), h('path', { d: 'M5 11a7 7 0 0 0 14 0M12 18v4M8 22h8' })),
      plus: h('path', { d: 'M12 5v14M5 12h14' }),
      arrow: h('path', { d: 'm9 18 6-6-6-6' }),
      close: h('path', { d: 'm6 6 12 12M18 6 6 18' }),
      check: h('path', { d: 'm5 12 4 4L19 6' }),
      download: h(Fragment, null, h('path', { d: 'M12 3v12m0 0 5-5m-5 5-5-5' }), h('path', { d: 'M4 20h16' })),
      share: h(Fragment, null, h('circle', { cx: 18, cy: 5, r: 3 }), h('circle', { cx: 6, cy: 12, r: 3 }), h('circle', { cx: 18, cy: 19, r: 3 }), h('path', { d: 'm8.6 10.5 6.8-4M8.6 13.5l6.8 4' })),
      send: h('path', { d: 'm22 2-7 20-4-9-9-4zM22 2 11 13' }),
      play: h('path', { d: 'm7 4 13 8-13 8z' }),
      clock: h(Fragment, null, h('circle', { cx: 12, cy: 12, r: 9 }), h('path', { d: 'M12 7v5l3 2' })),
    };
    return h('svg', { width: size, height: size, viewBox: '0 0 24 24', fill: 'none', stroke: 'currentColor', strokeWidth: 1.8, strokeLinecap: 'round', strokeLinejoin: 'round', 'aria-hidden': true }, paths[name]);
  }

  function Button({ children, variant = 'primary', icon, className = '', ...props }) {
    return h('button', { className: `sh-btn sh-btn-${variant} ${className}`, ...props }, icon && h(Icon, { name: icon, size: 19 }), h('span', null, children));
  }

  function Field({ label, as = 'input', children, error = '', hint = '', required = false, ...props }) {
    const controlProps = { ...props, required, 'aria-invalid': error ? 'true' : undefined };
    return h('label', { className: `sh-field ${error ? 'has-error' : ''}` },
      h('span', null, label, required && h('b', { className: 'sh-required', 'aria-hidden': true }, ' *')),
      as === 'select' ? h('select', controlProps, children) : as === 'textarea' ? h('textarea', controlProps) : h('input', controlProps),
      hint && h('small', { className: 'sh-field-hint' }, hint),
      error && h('small', { className: 'sh-field-error', role: 'alert' }, error));
  }

  function Avatar({ src = '', initials = 'S', large = false, square = false }) {
    return h('span', { className: `sh-avatar ${large ? 'sh-avatar-large' : ''} ${square ? 'sh-avatar-square' : ''}` }, src ? h('img', { src, alt: '' }) : initials || 'S');
  }

  function ImageUpload({ kind, imageUrl, initials, onChanged, setToast, allowCamera = false }) {
    const [busy, setBusy] = useState(false); const [error, setError] = useState(''); const fileRef = useRef(null); const cameraRef = useRef(null);
    const endpoint = kind === 'profile' ? 'profile/photo' : 'settings/logo';
    async function upload(file) {
      if (!file) return;
      setBusy(true); setError('');
      try {
        const body = new FormData(); body.append('image', file, file.name || `${kind}.jpg`);
        const updated = await api(endpoint, { method: 'POST', body }); onChanged(updated); setToast({ message: kind === 'profile' ? 'Profile photo updated' : 'Company logo updated' });
      } catch (err) { setError(err.message); } finally { setBusy(false); }
    }
    async function remove() {
      if (!window.confirm(`Remove this ${kind === 'profile' ? 'profile photo' : 'company logo'}?`)) return;
      setBusy(true); setError('');
      try { const updated = await api(endpoint, { method: 'DELETE' }); onChanged(updated); setToast({ message: kind === 'profile' ? 'Profile photo removed' : 'Company logo removed' }); }
      catch (err) { setError(err.message); } finally { setBusy(false); }
    }
    const choose = ref => ref.current?.click();
    const changed = event => { const file = event.target.files?.[0]; event.target.value = ''; upload(file); };
    return h('div', { className: 'sh-image-upload' },
      h(Avatar, { src: imageUrl, initials, large: true, square: kind === 'company' }),
      h('div', null,
        h('strong', null, kind === 'profile' ? 'Profile photo' : 'Company logo'),
        h('span', null, kind === 'profile' ? 'JPEG, PNG, or WebP. Use a file or take a selfie.' : 'JPEG, PNG, or WebP. This appears on invoices.'),
        h('div', { className: 'sh-image-actions' },
          h(Button, { type: 'button', variant: 'soft', disabled: busy, onClick: () => choose(fileRef) }, busy ? 'Uploading…' : imageUrl ? 'Replace file' : 'Choose file'),
          allowCamera && h(Button, { type: 'button', variant: 'ghost', disabled: busy, onClick: () => choose(cameraRef) }, 'Take selfie'),
          imageUrl && h(Button, { type: 'button', variant: 'ghost', disabled: busy, onClick: remove }, 'Remove')),
        error && h('small', { className: 'sh-field-error', role: 'alert' }, error)),
      h('input', { ref: fileRef, className: 'sh-visually-hidden', type: 'file', accept: 'image/jpeg,image/png,image/webp', onChange: changed }),
      allowCamera && h('input', { ref: cameraRef, className: 'sh-visually-hidden', type: 'file', accept: 'image/jpeg,image/png,image/webp', capture: 'user', onChange: changed }));
  }

  function FormError({ message }) {
    return message ? h('div', { className: 'sh-inline-error', role: 'alert' }, h('strong', null, 'Please check this.'), h('span', null, message)) : null;
  }

  function LoadingState({ label = 'Loading…', rows = 3 }) {
    return h('div', { className: 'sh-loading-state', role: 'status', 'aria-live': 'polite' }, h('span', { className: 'sh-visually-hidden' }, label), Array.from({ length: rows }, (_, index) => h('span', { className: 'sh-skeleton', key: index })));
  }

  function StatusBadge({ value }) {
    return h('span', { className: `sh-status ${value}` }, statusLabel(value));
  }

  function Sheet({ title, onClose, children, wide = false }) {
    useEffect(() => { const close = e => e.key === 'Escape' && onClose(); document.addEventListener('keydown', close); return () => document.removeEventListener('keydown', close); }, [onClose]);
    return h('div', { className: 'sh-overlay', onMouseDown: e => e.target === e.currentTarget && onClose() },
      h('section', { className: `sh-sheet ${wide ? 'sh-sheet-wide' : ''}`, role: 'dialog', 'aria-modal': true, 'aria-label': title },
        h('div', { className: 'sh-sheet-handle' }),
        h('header', null, h('h2', null, title), h('button', { className: 'sh-icon-btn', onClick: onClose, 'aria-label': 'Close' }, h(Icon, { name: 'close' }))),
        children));
  }

  function Toast({ toast }) {
    if (!toast) return null;
    return h('div', { className: `sh-toast ${toast.type || 'success'}`, role: toast.type === 'error' ? 'alert' : 'status', 'aria-live': toast.type === 'error' ? 'assertive' : 'polite' }, toast.type !== 'error' && h(Icon, { name: 'check', size: 18 }), toast.message);
  }

  function Onboarding({ dashboard, onDone }) {
    const [form, setForm] = useState({ name: dashboard.organization?.name || '', default_hourly_rate: dashboard.organization?.default_hourly_rate == null ? '' : String(dashboard.organization.default_hourly_rate), customer: '', customer_email: '', project: '' });
    const [busy, setBusy] = useState(false); const [error, setError] = useState(''); const [errors, setErrors] = useState({});
    const change = key => e => { setForm({ ...form, [key]: e.target.value }); setErrors({ ...errors, [key]: '' }); };
    async function submit(e) {
      e.preventDefault();
      const nextErrors = { name: form.name.trim() ? '' : 'Enter your company name.', project: form.project.trim() ? '' : 'Enter a job or project name.' };
      if (Object.values(nextErrors).some(Boolean)) { setErrors(nextErrors); setError('Complete the required fields before continuing.'); return; }
      setBusy(true); setError('');
      try {
        await api('onboarding', { method: 'POST', body: { name: form.name, default_hourly_rate: form.default_hourly_rate, timezone: Intl.DateTimeFormat().resolvedOptions().timeZone, customer_name: form.customer, customer_email: form.customer_email, project_name: form.project } });
        onDone();
      } catch (err) { setError(err.message); } finally { setBusy(false); }
    }
    return h('main', { className: 'sh-onboarding' },
      h('div', { className: 'sh-onboard-brand' }, h('span', { className: 'sh-logo-mark' }, h(Icon, { name: 'mic', size: 24 })), h('strong', null, 'GigTally')),
      h('section', { className: 'sh-onboard-card' },
        h('span', { className: 'sh-eyebrow' }, 'YOU’RE TWO MINUTES AWAY'),
        h('h1', null, 'Set up your first job or project.'),
        h('p', null, 'A few details, then you can just say your hours.'),
        h('form', { onSubmit: submit },
          h(Field, { label: 'Company name', value: form.name, onChange: change('name'), placeholder: 'Fulton Contracting', required: true, autoFocus: true, error: errors.name }),
          h(Field, { label: 'Default hourly rate (optional)', type: 'number', min: '0', step: '0.01', value: form.default_hourly_rate, onChange: change('default_hourly_rate'), hint: 'Leave blank if you are not ready to set a rate.' }),
          h('div', { className: 'sh-form-rule' }),
          h(Field, { label: 'First customer (optional)', value: form.customer, onChange: change('customer'), placeholder: 'Fulton' }),
          h(Field, { label: 'Customer email (optional)', type: 'email', value: form.customer_email, onChange: change('customer_email'), placeholder: 'billing@example.com' }),
          h(Field, { label: 'First job or project', value: form.project, onChange: change('project'), placeholder: 'Fulton House', required: true, error: errors.project }),
          h(FormError, { message: error }),
          h(Button, { type: 'submit', disabled: busy, className: 'sh-full' }, busy ? 'Setting up…' : 'Start using GigTally'))));
  }

  function VoiceControl({ onTranscript, configured, onQueueChanged }) {
    const [phase, setPhase] = useState('ready'); const [seconds, setSeconds] = useState(0); const [error, setError] = useState('');
    const recording = phase === 'listening'; const busy = phase === 'transcribing' || phase === 'reviewing';
    const recorder = useRef(null); const chunks = useRef([]); const timer = useRef(null);
    useEffect(() => () => clearInterval(timer.current), []);
    async function toggle() {
      if (recording) { recorder.current.stop(); return; }
      setError('');
      if (!configured) { setError('Voice is temporarily unavailable. You can type your hours instead.'); return; }
      if (!window.isSecureContext) { setError('Microphone access requires a secure HTTPS connection. Type your hours until the site is opened securely.'); return; }
      if (!navigator.mediaDevices || !window.MediaRecorder) { setError('This browser does not support voice recording here. Try a current browser or type your hours instead.'); return; }
      try {
        const stream = await navigator.mediaDevices.getUserMedia({ audio: true });
        const mimeType = MediaRecorder.isTypeSupported('audio/webm;codecs=opus') ? 'audio/webm;codecs=opus' : '';
        const media = new MediaRecorder(stream, mimeType ? { mimeType } : undefined);
        chunks.current = []; recorder.current = media;
        media.ondataavailable = e => e.data.size && chunks.current.push(e.data);
        media.onstop = async () => {
          clearInterval(timer.current); setPhase('transcribing'); stream.getTracks().forEach(track => track.stop());
          try {
            const blob = new Blob(chunks.current, { type: media.mimeType || 'audio/webm' });
            const item = await queueRecording(blob); onQueueChanged?.();
            const result = await uploadAudioItem(item); onQueueChanged?.();
            setPhase('reviewing');
            await onTranscript(result.text, 'voice');
          } catch (err) { setError(navigator.onLine ? err.message : 'Your recording is saved on this device and will retry when you are online.'); onQueueChanged?.(); } finally { setPhase('ready'); }
        };
        media.start(); setSeconds(0); setPhase('listening'); timer.current = setInterval(() => setSeconds(s => s + 1), 1000);
      } catch (err) {
        const messages = { NotAllowedError: 'Microphone access is blocked. Allow microphone access for this site in your browser settings, then try again.', NotFoundError: 'No microphone was found. Connect or enable a microphone, or type your hours instead.', NotReadableError: 'Your microphone is busy or unavailable. Close other apps using it and try again.', AbortError: 'The browser could not start the microphone. Try again, or type your hours instead.' };
        setError(messages[err.name] || 'GigTally could not start the microphone. Check the device and browser permission, then try again.');
      }
    }
    const heading = phase === 'listening' ? `Listening… ${clock(seconds)}` : phase === 'transcribing' ? 'Transcribing your recording…' : phase === 'reviewing' ? 'Preparing your review…' : 'Ready to record';
    const detail = phase === 'listening' ? 'Tap when you’re finished' : busy ? 'Keep this page open for a moment.' : 'Tap, talk, and review before saving.';
    return h('div', { className: 'sh-voice-wrap' },
      h('button', { className: `sh-mic ${recording ? 'is-recording' : ''} ${busy ? 'is-busy' : ''}`, onClick: toggle, disabled: busy, 'aria-label': recording ? 'Stop recording' : 'Tell GigTally what you did' },
        h('span', { className: 'sh-mic-ripple' }), h(Icon, { name: recording ? 'close' : 'mic', size: 42 })),
      h('strong', { 'aria-live': 'polite' }, heading),
      h('span', null, detail),
      error && h('div', { className: 'sh-voice-error', role: 'alert' }, h('span', null, error)));
  }

  function OfflineQueue({ onTranscript, setToast }) {
    const [items, setItems] = useState([]); const [busyId, setBusyId] = useState('');
    async function refresh() { try { setItems(await listAudioQueue()); } catch (_) { setItems([]); } }
    useEffect(() => {
      let active = true;
      cleanAudioQueue().then(expired => { if (!active) return; if (expired) setToast({ type: 'warning', message: `${expired} recording${expired === 1 ? '' : 's'} expired after seven days and ${expired === 1 ? 'was' : 'were'} discarded.` }); refresh(); }).catch(() => {});
      const changed = () => refresh();
      const online = async () => { const queue = await listAudioQueue().catch(() => []); const next = queue.find(item => item.status !== 'failed' && Number(item.attempts) < 5); if (!next) return; try { const result = await uploadAudioItem(next); signalAudioQueue(); if (result?.text) await onTranscript(result.text, 'voice'); } catch (_) { signalAudioQueue(); } };
      window.addEventListener('gigtally-audio-changed', changed); window.addEventListener('online', online);
      return () => { active = false; window.removeEventListener('gigtally-audio-changed', changed); window.removeEventListener('online', online); };
    }, []);
    async function retry(item) { setBusyId(item.id); try { const result = await uploadAudioItem(item, true); if (result?.text) await onTranscript(result.text, 'voice'); } catch (error) { setToast({ type: 'error', message: error.message }); } finally { setBusyId(''); signalAudioQueue(); } }
    async function remove(item) { if (!window.confirm('Delete this queued recording?')) return; await deleteAudioItem(item.id); signalAudioQueue(); setToast({ message: 'Queued recording deleted' }); }
    if (!items.length) return null;
    return h('section', { className: 'sh-offline-queue' }, h('div', { className: 'sh-section-row' }, h('div', null, h('span', { className: 'sh-eyebrow' }, 'RECORDINGS'), h('h2', null, 'Waiting to upload'))), items.map(item => h('div', { key: item.id, className: 'sh-queue-item' }, h('div', null, h('strong', null, item.status === 'failed' ? 'Upload failed' : item.status === 'uploading' ? 'Uploading…' : 'Saved on this device'), h('span', null, new Date(item.createdAt).toLocaleString(), ` · attempt ${item.attempts}/5`)), h('div', null, h(Button, { type: 'button', variant: 'soft', disabled: busyId === item.id, onClick: () => retry(item) }, busyId === item.id ? 'Retrying…' : 'Retry'), h(Button, { type: 'button', variant: 'ghost', disabled: busyId === item.id, onClick: () => remove(item) }, 'Delete')))));
  }

  function ReviewSheet({ result, projects, team, onClose, onSaved, onDeferred, onManual, source, setToast }) {
    const [entries, setEntries] = useState((result.entries || []).filter(entry => entry && (entry.project_id || entry.duration_minutes || entry.description))); const [busy, setBusy] = useState(false); const [error, setError] = useState('');
    const update = (index, key, value) => setEntries(current => current.map((entry, position) => position === index ? { ...entry, [key]: value } : entry));
    const remove = index => setEntries(current => current.filter((_, position) => position !== index));
    async function confirm() {
      if (!entries.length || entries.some(entry => !entry.project_id || !Number(entry.duration_minutes))) { setError('Choose a job or project and enter the time for every entry before saving.'); return; }
      const completed = [...new Set(entries.map(entry => projects.find(project => Number(project.id) === Number(entry.project_id))).filter(project => project?.status === 'completed').map(project => project.name))];
      const confirmCompleted = completed.length ? window.confirm(`${completed.join(', ')} ${completed.length === 1 ? 'is' : 'are'} marked complete — log time there anyway?`) : false;
      if (completed.length && !confirmCompleted) return;
      setBusy(true);
      try {
        const saved = await api('time-entries/batch', { method: 'POST', body: { entries: entries.map(entry => ({ project_id: entry.project_id, entry_date: entry.entry_date, duration_minutes: entry.duration_minutes, description: entry.description, source, confirm_completed_project: confirmCompleted })) } });
        if (saved.some(entry => entry.duplicate_warning)) setToast({ type: 'warning', message: 'One or more entries look similar to time logged in the last 10 minutes.' });
        onSaved(saved);
      } catch (err) { setError(err.message); } finally { setBusy(false); }
    }
    async function saveForLater() {
      if (!entries.length || entries.some(entry => !(entry.description || '').trim())) { setError('Add a brief description to every item before saving it for later.'); return; }
      setBusy(true); setError('');
      try {
        const saved = await api('work-suggestions/batch', { method: 'POST', body: { suggestions: entries.map(entry => ({
          project_id: entry.project_id || '',
          entry_date: entry.entry_date || '',
          duration_minutes: Number(entry.duration_minutes) > 0 ? Number(entry.duration_minutes) : '',
          description: entry.description,
          source,
          confidence: result.confidence,
        })) } });
        onDeferred(saved);
      } catch (err) { setError(err.message); } finally { setBusy(false); }
    }
    if (!entries.length) return h(Sheet, { title: 'Try that again', onClose },
      h('div', { className: 'sh-question' }, h('span', null, 'NOTHING TO SAVE'), h('strong', null, result.question || 'There are no work entries left to save.')),
      h('div', { className: 'sh-transcript' }, '“', result.transcript, '”'),
      h('p', { className: 'sh-help' }, 'Try recording again, or add the time manually. No blank entry has been created.'),
      h('div', { className: 'sh-sheet-actions' }, h(Button, { variant: 'ghost', onClick: onClose }, 'Close'), h(Button, { onClick: onManual }, 'Add manually')));
    const cards = entries.map((entry, index) => h('div', { className: 'sh-review-card', key: index },
      entries.length > 1 && h('div', { className: 'sh-review-card-head' }, h('strong', null, `Entry ${index + 1}`), h('button', { type: 'button', onClick: () => remove(index), 'aria-label': `Remove entry ${index + 1}` }, 'Remove')),
      h(Field, { label: 'Job or project', as: 'select', value: entry.project_id || '', onChange: e => update(index, 'project_id', Number(e.target.value)), required: true },
        h('option', { value: '' }, 'Choose a project'), projects.filter(project => project.status !== 'archived').map(p => h('option', { value: p.id, key: p.id }, p.status === 'completed' ? `${p.name} (Completed)` : p.name))),
      h('div', { className: 'sh-form-grid' },
        h(Field, { label: 'Work date', type: 'date', value: entry.entry_date, onChange: e => update(index, 'entry_date', e.target.value), required: true, hint: fullDate(entry.entry_date) }),
        h(Field, { label: 'Hours', type: 'number', min: 1 / 60, max: '24', step: 'any', value: Number(entry.duration_minutes) / 60 || '', onChange: e => update(index, 'duration_minutes', Math.round(Number(e.target.value) * 60)), required: true })),
      h(Field, { label: 'What you did', value: entry.description || '', onChange: e => update(index, 'description', e.target.value), placeholder: 'Bathroom framing' }),
      h('div', { className: 'sh-review-total' },
        h('span', null, entry.hourly_rate == null ? 'Rate not set' : `${money(entry.hourly_rate)}/hr`),
        h('div', null, h('small', null, 'Estimated value'), h('strong', null, entry.hourly_rate == null ? 'Unrated' : money((entry.duration_minutes / 60) * entry.hourly_rate))))));
    return h(Sheet, { title: entries.length > 1 ? `Review ${entries.length} entries` : 'Looks right?', onClose },
      entries.length > 1 && h('p', { className: 'sh-help' }, 'GigTally split your recording into separate work entries. Review each one before saving.'),
      result.question && h('div', { className: 'sh-question' }, h('span', null, 'ONE QUICK QUESTION'), h('strong', null, result.question)),
      h('div', { className: 'sh-transcript' }, '“', result.transcript, '”'),
      cards,
      h(FormError, { message: error }),
      h('div', { className: 'sh-sheet-actions' }, h(Button, { variant: 'ghost', onClick: onClose }, 'Cancel'), h(Button, { variant: 'soft', onClick: saveForLater, disabled: busy || !entries.length }, busy ? 'Saving…' : 'Save for later'), h(Button, { onClick: confirm, disabled: busy || !entries.length, icon: 'check' }, busy ? 'Saving…' : `Save ${entries.length > 1 ? `${entries.length} entries` : 'time'}`)));
  }

  function EntryRow({ entry, onEdit, onApprove, showStatus = false }) {
    const element = onEdit ? 'button' : 'div';
    return h(element, { className: `sh-entry-row ${onEdit ? 'is-clickable' : ''}`, onClick: onEdit ? () => onEdit(entry) : undefined, type: onEdit ? 'button' : undefined },
      h('span', { className: 'sh-entry-dot' }),
      h('div', { className: 'sh-entry-copy' }, h('strong', null, entry.project_name), h('span', null, entry.description || 'Time logged'), showStatus && h(StatusBadge, { value: entry.status })),
      h('div', { className: 'sh-entry-time' }, h('strong', null, hours(entry.duration_minutes).replace(' hrs', '')), h('span', null, fullDate(entry.entry_date))),
      onApprove && entry.status === 'confirmed' && h('button', { type: 'button', className: 'sh-approve', onClick: e => { e.stopPropagation(); onApprove(entry); } }, 'Approve time'));
  }

  function ManualSheet({ entry, dashboard, onClose, onSaved, setToast }) {
    const availableProjects = dashboard.projects.filter(project => project.status !== 'archived');
    const initial = entry || { project_id: availableProjects.find(project => project.status === 'active')?.id || '', entry_date: cfg.today, duration_minutes: 60, description: '', source: 'manual' };
    const [form, setForm] = useState(initial); const [busy, setBusy] = useState(false); const [error, setError] = useState('');
    const change = key => e => setForm({ ...form, [key]: e.target.type === 'checkbox' ? e.target.checked : e.target.value });
    async function submit(e) {
      e.preventDefault(); setError('');
      if (!form.project_id || !form.entry_date || Number(form.duration_minutes) <= 0) { setError('Choose a job or project, work date, and valid number of hours.'); return; }
      const chosen = availableProjects.find(project => Number(project.id) === Number(form.project_id));
      const confirmCompleted = !entry && chosen?.status === 'completed' ? window.confirm(`${chosen.name} is marked complete — log time to it anyway?`) : false;
      if (!entry && chosen?.status === 'completed' && !confirmCompleted) return;
      setBusy(true); try { const saved = await api(`time-entries${entry ? '/' + entry.id : ''}`, { method: entry ? 'PUT' : 'POST', body: { project_id: Number(form.project_id), entry_date: form.entry_date, duration_minutes: Math.round(Number(form.duration_minutes) || 0), description: form.description, source: 'manual', confirm_completed_project: confirmCompleted } }); if (saved.duplicate_warning) setToast({ type: 'warning', message: saved.duplicate_warning }); onSaved(); } catch (err) { setError(err.message); } finally { setBusy(false); }
    }
    async function remove() { const label = `${entry.project_name} — ${fullDate(entry.entry_date)}, ${hours(entry.duration_minutes)}`; if (!window.confirm(`Delete ${label}?`)) return; setBusy(true); setError(''); try { await api(`time-entries/${entry.id}`, { method: 'DELETE' }); setToast({ message: 'Time entry deleted' }); onSaved(); } catch (err) { setError(err.message); } finally { setBusy(false); } }
    return h(Sheet, { title: entry ? 'Edit time' : 'Add time', onClose }, h('form', { onSubmit: submit, className: 'sh-sheet-form' },
      h(Field, { label: 'Job or project', as: 'select', value: form.project_id, onChange: change('project_id'), required: true }, availableProjects.map(p => h('option', { value: p.id, key: p.id }, p.status === 'completed' ? `${p.name} (Completed)` : p.name))),
      h('div', { className: 'sh-form-grid' }, h(Field, { label: 'Work date', type: 'date', value: form.entry_date, onChange: change('entry_date'), required: true, hint: fullDate(form.entry_date) }), h(Field, { label: 'Hours', type: 'number', min: 1 / 60, max: '24', step: 'any', value: Number(form.duration_minutes) / 60, onChange: e => setForm({ ...form, duration_minutes: Math.round(Number(e.target.value) * 60) }), required: true })),
      h(Field, { label: 'What you did', value: form.description, onChange: change('description'), placeholder: 'Brief description' }),
      h(FormError, { message: error }),
      h('div', { className: 'sh-sheet-actions' }, entry && h(Button, { variant: 'danger', type: 'button', onClick: remove, disabled: busy }, 'Delete'), h(Button, { variant: 'ghost', type: 'button', onClick: onClose }, 'Cancel'), h(Button, { type: 'submit', disabled: busy }, busy ? 'Saving…' : 'Save time'))));
  }

  function RatePrompt({ prompt, onResolved, setToast }) {
    const [rate, setRate] = useState(''); const [apply, setApply] = useState(true); const [busy, setBusy] = useState(false); const [error, setError] = useState('');
    async function submit(e) { e.preventDefault(); if (rate === '' || Number.isNaN(Number(rate))) { setError('Enter a rate, including 0 for intentionally free work.'); return; } setBusy(true); setError(''); try { await api(`projects/${prompt.id}/rate-prompt`, { method: 'POST', body: { rate: Number(rate), apply_to_unbilled: apply } }); setToast({ message: `Rate saved for ${prompt.name}` }); onResolved(); } catch (err) { setError(err.message); } finally { setBusy(false); } }
    async function dismiss() { setBusy(true); setError(''); try { await api(`projects/${prompt.id}/rate-prompt`, { method: 'POST', body: { dismiss: true } }); onResolved(); } catch (err) { setError(err.message); setBusy(false); } }
    return h('section', { className: 'sh-rate-prompt', 'aria-labelledby': 'sh-rate-prompt-title' },
      h('div', null, h('span', { className: 'sh-eyebrow' }, 'RATE CHECK'), h('h2', { id: 'sh-rate-prompt-title' }, `${hours(prompt.unrated_minutes)} logged to ${prompt.name}`), h('p', null, 'Add a rate now so this work can be included in invoice totals. This reminder appears once.')),
      h('form', { onSubmit: submit }, h(Field, { label: 'Hourly rate', type: 'number', min: '0', step: '.01', value: rate, onChange: e => setRate(e.target.value), required: true }), h('label', { className: 'sh-check-field sh-check-compact' }, h('input', { type: 'checkbox', checked: apply, onChange: e => setApply(e.target.checked) }), h('span', null, 'Apply to this existing unbilled time')), h(FormError, { message: error }), h('div', { className: 'sh-rate-prompt-actions' }, h(Button, { type: 'button', variant: 'ghost', onClick: dismiss, disabled: busy }, 'Not now'), h(Button, { type: 'submit', disabled: busy }, busy ? 'Saving…' : 'Save rate'))));
  }

  function Home({ dashboard, refresh, setToast }) {
    const [textMode, setTextMode] = useState(false); const [text, setText] = useState(''); const [review, setReview] = useState(null); const [source, setSource] = useState('text'); const [busy, setBusy] = useState(false); const [manual, setManual] = useState(null); const [error, setError] = useState('');
    async function interpret(value, src = 'text') { if (!value.trim()) { setError('Describe the work you want GigTally to review.'); return; } setBusy(true); setError(''); try { const result = await api('interpret', { method: 'POST', body: { text: value } }); setSource(src); setReview(result); setText(''); setTextMode(false); } catch (err) { setError(err.message); } finally { setBusy(false); } }
    function saved(savedEntries) {
      setReview(null); setManual(null); refresh();
      if (Array.isArray(savedEntries) && savedEntries.length) {
        const minutes = savedEntries.reduce((sum, entry) => sum + Number(entry.duration_minutes), 0);
        const date = savedEntries.every(entry => entry.entry_date === savedEntries[0].entry_date) ? prettyDate(savedEntries[0].entry_date) : 'the selected days';
        setToast({ message: `${shortHours(minutes)} hours logged for ${date}` });
      } else setToast({ message: 'Time saved' });
    }
    function deferred(savedSuggestions) {
      setReview(null); refresh();
      const count = Array.isArray(savedSuggestions) ? savedSuggestions.length : 1;
      setToast({ message: `${count} work suggestion${count === 1 ? '' : 's'} saved for review` });
    }
    const first = dashboard.user.name.split(' ')[0];
    const recentGroups = groupByDate(dashboard.recent || []);
    return h('main', { className: 'sh-page sh-home' },
      h('section', { className: 'sh-hero' }, h('span', { className: 'sh-eyebrow' }, `GOOD ${new Date().getHours() < 12 ? 'MORNING' : new Date().getHours() < 17 ? 'AFTERNOON' : 'EVENING'}, ${first.toUpperCase()}`), h('h1', null, 'What did you work on?'),
        h(VoiceControl, { onTranscript: interpret, configured: !!dashboard.voice_configured, onQueueChanged: signalAudioQueue }),
        textMode ? h('form', { className: 'sh-text-entry', onSubmit: e => { e.preventDefault(); interpret(text); } }, h('label', { className: 'sh-visually-hidden', htmlFor: 'gigtally-work-description' }, 'Describe your work'), h('input', { id: 'gigtally-work-description', value: text, onChange: e => { setText(e.target.value); setError(''); }, placeholder: '3.5 hours at Fulton doing framing', autoFocus: true }), h(Button, { type: 'submit', disabled: busy || !text.trim() }, busy ? 'Preparing…' : 'Review time')) : h('button', { className: 'sh-type-link', onClick: () => setTextMode(true) }, 'Type instead'),
        h(FormError, { message: error })),
      h(OfflineQueue, { onTranscript: interpret, setToast }),
      dashboard.rate_prompt && h(RatePrompt, { prompt: dashboard.rate_prompt, onResolved: refresh, setToast }),
      h('section', { className: 'sh-today-card' },
        h('div', { className: 'sh-today-head' }, h('div', null, h('span', { className: 'sh-eyebrow' }, `TODAY · ${fullDate(dashboard.today.date).toUpperCase()}`), h('strong', null, hours(dashboard.today.minutes))), h('div', { className: 'sh-quick-actions' }, h('button', { onClick: () => setManual({}), 'aria-label': 'Add time manually' }, h(Icon, { name: 'plus', size: 18 }), 'Add time'))),
        dashboard.today.entries.length ? h('div', { className: 'sh-entry-list' }, dashboard.today.entries.map(entry => h(EntryRow, { entry, key: entry.id, onEdit: setManual }))) : h('div', { className: 'sh-empty-small' }, h('span', null, 'No hours yet.'), h('p', null, 'Say what you worked on and they’ll show up here.'))),
      h('section', { className: 'sh-home-summary' },
        h('div', { className: 'sh-unbilled-tile' }, h('span', { className: 'sh-eyebrow' }, 'UNBILLED'), h('strong', null, money(dashboard.unbilled?.rated_value)), h('p', null, dashboard.unbilled?.unrated_minutes ? `${hours(dashboard.unbilled.unrated_minutes)} unrated` : 'All unbilled time is rated')),
        h('div', { className: 'sh-week-gaps' },
          h('span', { className: 'sh-eyebrow' }, 'THIS WEEK'),
          h('div', null, (dashboard.week_gaps || []).map(day => h('span', { key: day.date, className: day.missing ? 'missing' : day.future ? 'future' : 'logged', title: fullDate(day.date) }, h('b', null, day.label.slice(0, 1)), h('small', null, day.future ? '—' : day.minutes ? shortHours(day.minutes) : 'Gap')))))),
      dashboard.recent?.length > 0 && h('section', { className: 'sh-recent-work' }, h('div', { className: 'sh-section-row' }, h('div', null, h('span', { className: 'sh-eyebrow' }, 'RECENT WORK'), h('h2', null, 'Logged on earlier days'))), Object.entries(recentGroups).map(([date, entries]) => h('section', { className: 'sh-date-group', key: date }, h('h3', null, fullDate(date)), h('div', { className: 'sh-recent-list' }, entries.map(entry => h('button', { key: entry.id, onClick: () => setManual(entry) }, h('div', null, h('strong', null, entry.project_name), h('span', null, entry.description || 'Time logged')), h('div', null, h('strong', null, hours(entry.duration_minutes)), h('span', null, prettyDate(entry.entry_date))))))))),
      review && h(ReviewSheet, { result: review, projects: dashboard.projects, team: dashboard.team, source, onClose: () => setReview(null), onManual: () => { setReview(null); setManual({}); }, onSaved: saved, onDeferred: deferred, setToast }),
      manual && h(ManualSheet, { entry: manual.id ? manual : null, dashboard, onClose: () => setManual(null), onSaved: () => saved(null), setToast }));
  }

  function ProjectForm({ project, initialCustomerId = '', dashboard, onClose, onSaved, setToast }) {
    const base = project || { name: '', customer_id: initialCustomerId, billing_type: 'hourly', default_hourly_rate: dashboard.organization.default_hourly_rate ?? '', fixed_price: '', invoice_terms_override: 'inherit', status: 'active', address: '', description: '', aliases: [] };
    const [form, setForm] = useState({ ...base, aliases_text: (base.aliases || []).join(', '), apply_rate_to_unbilled: false }); const [newCustomer, setNewCustomer] = useState(''); const [busy, setBusy] = useState(false); const [error, setError] = useState('');
    function changeRate(value) { const oldRate = project?.default_hourly_rate; const nextRate = value === '' ? null : Number(value); setForm({ ...form, default_hourly_rate: value, apply_rate_to_unbilled: project ? oldRate == null && nextRate != null : false }); }
    async function submit(e) { e.preventDefault(); setError(''); if (!form.name.trim()) { setError('Enter a job or project name.'); return; } setBusy(true); try { let customerId = form.customer_id; if (newCustomer.trim()) { const customer = await api('customers', { method: 'POST', body: { name: newCustomer } }); customerId = customer.id; } await api(`projects${project ? '/' + project.id : ''}`, { method: project ? 'PUT' : 'POST', body: { ...form, aliases: form.aliases_text.split(',').map(value => value.trim()).filter(Boolean), customer_id: customerId ? Number(customerId) : 0 } }); onSaved(); } catch (err) { setError(err.message); } finally { setBusy(false); } }
    return h(Sheet, { title: project ? 'Edit project' : 'New project', onClose }, h('form', { className: 'sh-sheet-form', onSubmit: submit },
      h(Field, { label: 'Job or project name', value: form.name, onChange: e => { setForm({ ...form, name: e.target.value }); setError(''); }, placeholder: 'Oakwood Remodel', required: true, autoFocus: true }),
      h(Field, { label: 'Customer (optional)', as: 'select', value: newCustomer ? '__new' : form.customer_id || '', onChange: e => e.target.value === '__new' ? setNewCustomer(' ') : (setNewCustomer(''), setForm({ ...form, customer_id: e.target.value })) }, h('option', { value: '' }, 'No customer'), dashboard.customers.map(c => h('option', { value: c.id, key: c.id }, c.name)), h('option', { value: '__new' }, '+ Add new customer')),
      newCustomer !== '' && h(Field, { label: 'Customer name', value: newCustomer.trimStart(), onChange: e => setNewCustomer(e.target.value), required: true, autoFocus: true }),
      h(Field, { label: 'Alternate spoken names', value: form.aliases_text, onChange: e => setForm({ ...form, aliases_text: e.target.value }), hint: 'Separate aliases with commas.' }),
      h('div', { className: 'sh-form-grid' }, h(Field, { label: 'Billing method', as: 'select', value: form.billing_type || 'hourly', onChange: e => setForm({ ...form, billing_type: e.target.value, apply_rate_to_unbilled: false }) }, h('option', { value: 'hourly' }, 'Hourly'), h('option', { value: 'fixed' }, 'Fixed price')), h(Field, { label: 'Payment terms', as: 'select', value: form.invoice_terms_override == null ? 'inherit' : String(form.invoice_terms_override), onChange: e => setForm({ ...form, invoice_terms_override: e.target.value }) }, h('option', { value: 'inherit' }, 'Use company default'), h('option', { value: '0' }, 'Due on receipt'), h('option', { value: '15' }, 'Net 15'), h('option', { value: '30' }, 'Net 30'), h('option', { value: '45' }, 'Net 45'), h('option', { value: '60' }, 'Net 60'))),
      h('div', { className: 'sh-form-grid' }, form.billing_type === 'fixed' ? h(Field, { label: 'Project price', type: 'number', min: '0', step: '.01', value: form.fixed_price ?? '', onChange: e => setForm({ ...form, fixed_price: e.target.value }), hint: 'The invoice uses Qty 1 at this price.' }) : h(Field, { label: 'Hourly rate', type: 'number', min: '0', step: '.01', value: form.default_hourly_rate ?? '', onChange: e => changeRate(e.target.value), hint: 'Blank means unrated; 0 means intentionally free.' }), h(Field, { label: 'Status', as: 'select', value: form.status || 'active', onChange: e => setForm({ ...form, status: e.target.value }) }, h('option', { value: 'active' }, 'Active'), h('option', { value: 'completed' }, 'Completed'), h('option', { value: 'archived' }, 'Archived'))),
      project && form.billing_type !== 'fixed' && form.default_hourly_rate !== '' && Number(form.default_hourly_rate) !== Number(project.default_hourly_rate) && h('label', { className: 'sh-check-field sh-check-compact' }, h('input', { type: 'checkbox', checked: !!form.apply_rate_to_unbilled, onChange: e => setForm({ ...form, apply_rate_to_unbilled: e.target.checked }) }), h('span', null, 'Apply this rate to matching existing unbilled time')),
      h(Field, { label: 'Address', value: form.address || '', onChange: e => setForm({ ...form, address: e.target.value }) }),
      h(Field, { label: 'Description', as: 'textarea', value: form.description || '', onChange: e => setForm({ ...form, description: e.target.value }) }),
      h(FormError, { message: error }),
      h('div', { className: 'sh-sheet-actions' }, h(Button, { variant: 'ghost', type: 'button', onClick: onClose }, 'Cancel'), h(Button, { type: 'submit', disabled: busy }, busy ? 'Saving…' : 'Save project'))));
  }

  function CustomerForm({ customer, onClose, onSaved, setToast }) {
    const [form, setForm] = useState(customer || { name: '', company: '', email: '', phone: '', billing_address: '', notes: '', billing_cadence_override: 'inherit', billing_cadence_anchor: '', archived: false }); const [busy, setBusy] = useState(false); const [error, setError] = useState('');
    const change = key => e => setForm({ ...form, [key]: e.target.type === 'checkbox' ? e.target.checked : e.target.value });
    async function submit(e) {
      e.preventDefault(); setError(''); if (!form.name.trim()) { setError('Enter a customer name.'); return; } setBusy(true);
      try { await api(`customers${customer ? '/' + customer.id : ''}`, { method: customer ? 'PUT' : 'POST', body: form }); onSaved(); }
      catch (err) { setError(err.message); }
      finally { setBusy(false); }
    }
    return h(Sheet, { title: customer ? 'Edit customer' : 'New customer', onClose }, h('form', { className: 'sh-sheet-form', onSubmit: submit },
      h(Field, { label: 'Customer name', value: form.name || '', onChange: change('name'), required: true, autoFocus: true, placeholder: 'Fulton' }),
      h(Field, { label: 'Company', value: form.company || '', onChange: change('company'), placeholder: 'Optional company name' }),
      h('div', { className: 'sh-form-grid' }, h(Field, { label: 'Email', type: 'email', value: form.email || '', onChange: change('email') }), h(Field, { label: 'Phone', value: form.phone || '', onChange: change('phone') })),
      h(Field, { label: 'Billing address', as: 'textarea', value: form.billing_address || '', onChange: change('billing_address') }),
      h('div', { className: 'sh-form-grid' },
        h(Field, { label: 'Billing reminder cadence', as: 'select', value: form.billing_cadence_override || 'inherit', onChange: change('billing_cadence_override') }, h('option', { value: 'inherit' }, 'Inherit organization'), h('option', { value: 'weekly' }, 'Weekly'), h('option', { value: 'every_two_weeks' }, 'Every two weeks'), h('option', { value: 'monthly' }, 'Monthly'), h('option', { value: 'off' }, 'Off')),
        !['inherit', 'off'].includes(form.billing_cadence_override || 'inherit') && h(Field, { label: 'Cadence anchor date', type: 'date', value: form.billing_cadence_anchor || '', onChange: change('billing_cadence_anchor'), required: true })),
      h(Field, { label: 'Notes', as: 'textarea', value: form.notes || '', onChange: change('notes') }),
      customer && h('label', { className: 'sh-check-field sh-check-compact' }, h('input', { type: 'checkbox', checked: !!form.archived, onChange: change('archived') }), h('span', null, 'Archive this customer')),
      h(FormError, { message: error }),
      h('div', { className: 'sh-sheet-actions' }, h(Button, { variant: 'ghost', type: 'button', onClick: onClose }, 'Cancel'), h(Button, { type: 'submit', disabled: busy }, busy ? 'Saving…' : 'Save customer'))));
  }

  function SwipeProjectCard({ project, canManage, onOpen, onEdit, onDelete }) {
    const [revealed, setRevealed] = useState(false); const touchStart = useRef(null);
    function touchEnd(event) {
      if (touchStart.current == null) return;
      const distance = event.changedTouches[0].clientX - touchStart.current;
      if (distance < -45 && canManage) setRevealed(true);
      if (distance > 45) setRevealed(false);
      touchStart.current = null;
    }
    return h('div', { className: `sh-project-swipe ${revealed ? 'is-revealed' : ''}` },
      canManage && h('div', { className: 'sh-project-swipe-actions', 'aria-label': `${project.name} actions` },
        h('button', { type: 'button', className: 'edit', onClick: () => onEdit(project) }, 'Edit'),
        project.code !== '__unassigned__' && h('button', { type: 'button', className: 'delete', onClick: () => onDelete(project) }, 'Delete')),
      h('button', { className: 'sh-project-card', onTouchStart: event => { touchStart.current = event.touches[0].clientX; }, onTouchEnd: touchEnd, onClick: () => revealed ? setRevealed(false) : onOpen(project) },
        h('div', { className: 'sh-project-top' }, h('span', { className: 'sh-project-icon' }, project.name.charAt(0)), h(StatusBadge, { value: project.status })),
        h('h3', null, project.name), h('p', null, project.customer_name || 'No customer'),
        h('div', { className: 'sh-project-metrics' }, h('div', null, h('strong', null, hours(project.total_minutes)), h('span', null, project.billing_type === 'fixed' ? 'Tracked' : 'Total')), h('div', null, h('strong', null, money(project.billing_type === 'fixed' ? project.fixed_price : project.uninvoiced_value)), h('span', null, project.billing_type === 'fixed' ? 'Project price' : 'Unbilled rated'), Number(project.uninvoiced_unrated_minutes) > 0 && h('small', null, `${hours(project.uninvoiced_unrated_minutes)} unrated`))), h(Icon, { name: 'arrow', size: 18 })));
  }

  function Projects({ dashboard, refresh, setToast }) {
    const [selected, setSelected] = useState(null); const [selectedCustomer, setSelectedCustomer] = useState(null); const [projectForm, setProjectForm] = useState(null); const [customerForm, setCustomerForm] = useState(null); const [loading, setLoading] = useState(false); const [mode, setMode] = useState('projects'); const [error, setError] = useState('');
    const canManage = dashboard.membership.role !== 'worker';
    async function open(project) { setLoading(true); setError(''); try { setSelected(await api('projects/' + project.id)); } catch (err) { setError(err.message); } finally { setLoading(false); } }
    async function removeProject(project) {
      let target = project;
      if (!target.deletion_blockers) {
        setLoading(true); setError('');
        try { target = await api(`projects/${project.id}`); }
        catch (err) { setError(err.message); setLoading(false); return; }
        setLoading(false);
      }
      const entryCount = Number(target.deletion_blockers?.time_entries || 0); const suggestionCount = Number(target.deletion_blockers?.work_suggestions || 0);
      const retained = entryCount + suggestionCount;
      if (!window.confirm(`Delete “${target.name}”?${retained ? ` ${retained} linked ${retained === 1 ? 'record' : 'records'} will move to Unassigned.` : ''} Historical invoices will keep their original wording.`)) return;
      setLoading(true); setError('');
      try { const result = await api(`projects/${target.id}`, { method: 'DELETE' }); setSelected(null); await refresh(); setToast({ message: result.reassigned_count ? `Project deleted; ${result.reassigned_count} records moved to Unassigned` : 'Project deleted' }); }
      catch (err) { setError(err.message); }
      finally { setLoading(false); }
    }
    return h('main', { className: 'sh-page' },
      h('div', { className: 'sh-page-head' }, h('div', null, h('span', { className: 'sh-eyebrow' }, 'THE WORK'), h('h1', null, mode === 'projects' ? 'Projects' : 'Customers')), canManage && h(Button, { variant: 'soft', icon: 'plus', onClick: () => mode === 'projects' ? setProjectForm({}) : setCustomerForm({}) }, mode === 'projects' ? 'New project' : 'New customer')),
      h('div', { className: 'sh-segments', role: 'tablist', 'aria-label': 'Work directory' }, h('button', { role: 'tab', 'aria-selected': mode === 'projects', className: mode === 'projects' ? 'active' : '', onClick: () => setMode('projects') }, 'Projects'), h('button', { role: 'tab', 'aria-selected': mode === 'customers', className: mode === 'customers' ? 'active' : '', onClick: () => setMode('customers') }, 'Customers')),
      mode === 'projects' && h('div', { className: 'sh-project-grid' }, dashboard.projects.map(project => h(SwipeProjectCard, { key: project.id, project, canManage, onOpen: open, onEdit: item => setProjectForm(item), onDelete: removeProject }))),
      mode === 'projects' && !dashboard.projects.length && h('div', { className: 'sh-empty' }, h('h2', null, 'Your work lives here.'), h('p', null, canManage ? 'Create a job or project so GigTally knows where to put your time.' : 'Ask an owner or manager to add your first project.'), canManage && h(Button, { onClick: () => setProjectForm({}) }, 'Create a project')),
      mode === 'customers' && h('section', { className: 'sh-list-card sh-customer-list' }, dashboard.customers.length ? dashboard.customers.map(customer => h('button', { key: customer.id, onClick: () => setSelectedCustomer(customer) }, h('span', { className: 'sh-customer-icon' }, customer.name.charAt(0)), h('div', null, h('strong', null, customer.name), h('span', null, customer.email || customer.company || 'No contact details')), h('small', null, `${customer.project_count} project${Number(customer.project_count) === 1 ? '' : 's'}`), h(Icon, { name: 'arrow', size: 18 }))) : h('div', { className: 'sh-empty' }, h('h2', null, 'Add your first customer.'), canManage && h(Button, { onClick: () => setCustomerForm({}) }, 'New customer'))),
      h(FormError, { message: error }),
      loading && h(LoadingState, { label: 'Opening project details', rows: 2 }),
      selected && h(Sheet, { title: selected.name, wide: true, onClose: () => setSelected(null) }, h('div', { className: 'sh-project-detail' },
        h('p', { className: 'sh-muted' }, selected.customer_name || 'No customer'),
        selected.billing_type === 'fixed'
          ? h('div', { className: 'sh-metric-strip' }, h('div', null, h('span', null, 'Tracked'), h('strong', null, hours(selected.total_minutes))), h('div', null, h('span', null, 'Project price'), h('strong', null, money(selected.fixed_price))), h('div', null, h('span', null, 'Invoice status'), h('strong', null, selected.fixed_price_invoiced ? 'Invoiced' : 'Ready')))
          : h('div', { className: 'sh-metric-strip' }, h('div', null, h('span', null, 'Total'), h('strong', null, hours(selected.total_minutes))), h('div', null, h('span', null, 'Billable rated'), h('strong', null, money(selected.billable_value))), h('div', null, h('span', null, 'Unbilled rated'), h('strong', null, money(selected.uninvoiced_value)), Number(selected.uninvoiced_unrated_minutes) > 0 && h('small', null, `${hours(selected.uninvoiced_unrated_minutes)} unrated`))),
        canManage && h('div', { className: 'sh-sheet-actions' }, selected.code !== '__unassigned__' && h(Button, { variant: 'danger', onClick: () => removeProject(selected), disabled: loading }, 'Delete project'), h(Button, { variant: 'soft', onClick: () => { setProjectForm(selected); setSelected(null); } }, 'Edit project')),
        canManage && selected.code !== '__unassigned__' && Number(selected.reassignment_count || 0) > 0 && h('p', { className: 'sh-help' }, `${selected.reassignment_count} linked ${Number(selected.reassignment_count) === 1 ? 'record will' : 'records will'} move to Unassigned if this project is deleted. Historical invoices keep their original wording.`),
        h('h3', null, 'Recent'), selected.entries.length ? selected.entries.map(e => h(EntryRow, { entry: e, key: e.id })) : h('p', { className: 'sh-muted' }, 'No time recorded yet.'))),
      selectedCustomer && h(Sheet, { title: selectedCustomer.name, wide: true, onClose: () => setSelectedCustomer(null) }, h('div', { className: 'sh-project-detail' },
        h('p', { className: 'sh-muted' }, selectedCustomer.email || selectedCustomer.company || 'No contact details'),
        canManage && h('div', { className: 'sh-sheet-actions' }, h(Button, { variant: 'ghost', onClick: () => { setCustomerForm(selectedCustomer); setSelectedCustomer(null); } }, 'Edit customer'), h(Button, { icon: 'plus', onClick: () => { setProjectForm({ initialCustomerId: selectedCustomer.id }); setSelectedCustomer(null); } }, 'New project for customer')),
        h('h3', null, 'Projects'), dashboard.projects.filter(project => Number(project.customer_id) === Number(selectedCustomer.id)).length
          ? h('div', { className: 'sh-list-card' }, dashboard.projects.filter(project => Number(project.customer_id) === Number(selectedCustomer.id)).map(project => h('button', { key: project.id, onClick: () => { setSelectedCustomer(null); open(project); } }, h('div', null, h('strong', null, project.name), h('span', null, project.billing_type === 'fixed' ? `Fixed price · ${money(project.fixed_price)}` : `Hourly · ${project.default_hourly_rate == null ? 'rate not set' : money(project.default_hourly_rate) + '/hr'}`)), h(StatusBadge, { value: project.status }), h(Icon, { name: 'arrow', size: 18 }))))
          : h('p', { className: 'sh-muted' }, 'No projects for this customer yet.'))),
      projectForm && h(ProjectForm, { project: projectForm.id ? projectForm : null, initialCustomerId: projectForm.initialCustomerId || '', dashboard, onClose: () => setProjectForm(null), onSaved: () => { setProjectForm(null); refresh(); setToast({ message: 'Project saved' }); }, setToast }),
      customerForm && h(CustomerForm, { customer: customerForm.id ? customerForm : null, onClose: () => setCustomerForm(null), onSaved: () => { setCustomerForm(null); refresh(); setToast({ message: 'Customer saved' }); }, setToast }));
  }

  function SuggestionCaptureSheet({ dashboard, onClose, onSaved }) {
    const [form, setForm] = useState({ description: '', project_id: '', entry_date: '', duration_minutes: '' }); const [busy, setBusy] = useState(false); const [error, setError] = useState('');
    const change = key => event => setForm({ ...form, [key]: event.target.value });
    async function submit(event) {
      event.preventDefault(); setError('');
      if (!form.description.trim()) { setError('Describe the work you want to remember.'); return; }
      setBusy(true);
      try {
        const saved = await api('work-suggestions', { method: 'POST', body: { ...form, project_id: form.project_id ? Number(form.project_id) : '', duration_minutes: form.duration_minutes === '' ? '' : Number(form.duration_minutes), source: 'manual' } });
        onSaved(saved);
      } catch (err) { setError(err.message); } finally { setBusy(false); }
    }
    return h(Sheet, { title: 'Remember work for later', onClose }, h('form', { className: 'sh-sheet-form', onSubmit: submit },
      h('p', { className: 'sh-help' }, 'Capture the thought now. It will not become billable time until you review and accept it.'),
      h(Field, { label: 'What happened?', as: 'textarea', value: form.description, onChange: change('description'), placeholder: 'Reviewed the client email and outlined next steps', required: true, autoFocus: true }),
      h(Field, { label: 'Job or project (optional)', as: 'select', value: form.project_id, onChange: change('project_id') }, h('option', { value: '' }, 'Decide during review'), dashboard.projects.filter(project => project.status !== 'archived').map(project => h('option', { value: project.id, key: project.id }, project.status === 'completed' ? `${project.name} (Completed)` : project.name))),
      h('div', { className: 'sh-form-grid' },
        h(Field, { label: 'Likely date (optional)', type: 'date', value: form.entry_date, onChange: change('entry_date') }),
        h(Field, { label: 'Likely hours (optional)', type: 'number', min: 1 / 60, max: '24', step: 'any', value: form.duration_minutes === '' ? '' : Number(form.duration_minutes) / 60, onChange: event => setForm({ ...form, duration_minutes: event.target.value === '' ? '' : Math.round(Number(event.target.value) * 60) }) })),
      h(FormError, { message: error }),
      h('div', { className: 'sh-sheet-actions' }, h(Button, { type: 'button', variant: 'ghost', onClick: onClose }, 'Cancel'), h(Button, { type: 'submit', disabled: busy }, busy ? 'Saving…' : 'Save suggestion'))));
  }

  function SuggestionReviewSheet({ suggestion, dashboard, onClose, onAccepted }) {
    const [form, setForm] = useState({ project_id: suggestion.project_id || '', entry_date: suggestion.suggested_entry_date || cfg.today, duration_minutes: suggestion.suggested_duration_minutes || '', description: suggestion.description || '' }); const [busy, setBusy] = useState(false); const [error, setError] = useState('');
    const projects = dashboard.projects.filter(project => project.status !== 'archived');
    async function accept(event) {
      event.preventDefault(); setError('');
      if (!form.project_id || !form.entry_date || Number(form.duration_minutes) < 1 || !form.description.trim()) { setError('Choose a project, date, hours, and clear description before accepting.'); return; }
      const project = projects.find(item => Number(item.id) === Number(form.project_id));
      const confirmCompleted = project?.status === 'completed' ? window.confirm(`${project.name} is marked complete — log time there anyway?`) : false;
      if (project?.status === 'completed' && !confirmCompleted) return;
      setBusy(true);
      try {
        const result = await api(`work-suggestions/${suggestion.id}/accept`, { method: 'POST', body: { project_id: Number(form.project_id), entry_date: form.entry_date, duration_minutes: Number(form.duration_minutes), description: form.description, confirm_completed_project: confirmCompleted } });
        onAccepted(result);
      } catch (err) { setError(err.message); } finally { setBusy(false); }
    }
    return h(Sheet, { title: 'Review suggested work', onClose }, h('form', { className: 'sh-sheet-form', onSubmit: accept },
      h('div', { className: 'sh-suggestion-safety' }, h('strong', null, 'Nothing is billable yet.'), h('span', null, 'Accepting creates a normal time entry. It will still follow GigTally’s approval and invoicing workflow.')),
      h(Field, { label: 'Job or project', as: 'select', value: form.project_id, onChange: event => setForm({ ...form, project_id: event.target.value }), required: true }, h('option', { value: '' }, 'Choose a project'), projects.map(project => h('option', { value: project.id, key: project.id }, project.status === 'completed' ? `${project.name} (Completed)` : project.name))),
      h('div', { className: 'sh-form-grid' },
        h(Field, { label: 'Work date', type: 'date', value: form.entry_date, onChange: event => setForm({ ...form, entry_date: event.target.value }), required: true, hint: fullDate(form.entry_date) }),
        h(Field, { label: 'Hours', type: 'number', min: 1 / 60, max: '24', step: 'any', value: form.duration_minutes === '' ? '' : Number(form.duration_minutes) / 60, onChange: event => setForm({ ...form, duration_minutes: event.target.value === '' ? '' : Math.round(Number(event.target.value) * 60) }), required: true })),
      h(Field, { label: 'Invoice-ready description', as: 'textarea', value: form.description, onChange: event => setForm({ ...form, description: event.target.value }), required: true }),
      h(FormError, { message: error }),
      h('div', { className: 'sh-sheet-actions' }, h(Button, { type: 'button', variant: 'ghost', onClick: onClose }, 'Cancel'), h(Button, { type: 'submit', disabled: busy, icon: 'check' }, busy ? 'Accepting…' : 'Accept as time'))));
  }

  function WorkSuggestions({ dashboard, refresh, setToast }) {
    const [suggestions, setSuggestions] = useState([]); const [busy, setBusy] = useState(true); const [error, setError] = useState(''); const [capture, setCapture] = useState(false); const [selected, setSelected] = useState(null);
    async function load() { setBusy(true); setError(''); try { setSuggestions(await api('work-suggestions')); } catch (err) { setError(err.message); } finally { setBusy(false); } }
    useEffect(() => { load(); }, []);
    async function changed(message) { setCapture(false); setSelected(null); await load(); await refresh(); setToast({ message }); }
    async function dismiss(suggestion) {
      if (!window.confirm(`Dismiss “${suggestion.description.slice(0, 90)}${suggestion.description.length > 90 ? '…' : ''}”?`)) return;
      try { await api(`work-suggestions/${suggestion.id}/dismiss`, { method: 'POST' }); await changed('Suggestion dismissed'); } catch (err) { setError(err.message); }
    }
    const sourceLabel = suggestion => suggestion.source_actor === 'agent' ? 'Agent suggestion' : ({ voice: 'Saved from voice', text: 'Saved from typed review', manual: 'Quick capture', calendar: 'Calendar suggestion', email: 'Email suggestion', api: 'Connected agent' }[suggestion.source] || 'Work suggestion');
    return h('main', { className: 'sh-page sh-suggestions-page' },
      h('div', { className: 'sh-page-head' }, h('div', null, h('span', { className: 'sh-eyebrow' }, 'YOU STAY IN CONTROL'), h('h1', null, 'Work suggestions')), h(Button, { icon: 'plus', onClick: () => setCapture(true) }, 'Remember work')),
      h('section', { className: 'sh-suggestion-intro' }, h('strong', null, 'A holding place—not billable time.'), h('p', null, 'Capture incomplete work now, then add the right project, date, hours, and wording when you are ready. GigTally never invoices a suggestion.')),
      h(FormError, { message: error }),
      busy ? h(LoadingState, { label: 'Loading work suggestions', rows: 4 }) : suggestions.length
        ? h('section', { className: 'sh-suggestion-list' }, suggestions.map(suggestion => h('article', { key: suggestion.id, className: 'sh-suggestion-card' },
            h('div', { className: 'sh-suggestion-card-head' }, h('span', { className: 'sh-eyebrow' }, sourceLabel(suggestion)), h(StatusBadge, { value: suggestion.status })),
            h('h2', null, suggestion.description),
            h('div', { className: 'sh-suggestion-meta' },
              h('span', null, suggestion.project_name || 'Project not selected'),
              h('span', null, suggestion.suggested_entry_date ? fullDate(suggestion.suggested_entry_date) : 'Date not selected'),
              h('span', null, suggestion.suggested_duration_minutes ? hours(suggestion.suggested_duration_minutes) : 'Hours not entered')),
            h('div', { className: 'sh-suggestion-actions' }, h(Button, { variant: 'ghost', onClick: () => dismiss(suggestion) }, 'Dismiss'), h(Button, { onClick: () => setSelected(suggestion) }, 'Review & accept')))))
        : h('div', { className: 'sh-empty' }, h('h2', null, 'Nothing waiting for review.'), h('p', null, 'When a task is too small or incomplete to log properly, save it here instead of letting it disappear.'), h(Button, { variant: 'soft', onClick: () => setCapture(true) }, 'Remember something')),
      capture && h(SuggestionCaptureSheet, { dashboard, onClose: () => setCapture(false), onSaved: () => changed('Work saved for later review') }),
      selected && h(SuggestionReviewSheet, { suggestion: selected, dashboard, onClose: () => setSelected(null), onAccepted: result => changed(`${shortHours(result.entry.duration_minutes)} hours accepted as time`) }));
  }

  function Reports({ dashboard, setToast }) {
    const start = new Date(cfg.today + 'T12:00:00'); start.setDate(start.getDate() - ((start.getDay() + 6) % 7));
    const initialFilters = { from: dateValue(start), to: cfg.today, project_id: '', user_id: '', billable: '' };
    const [filters, setFilters] = useState(initialFilters); const [appliedFilters, setAppliedFilters] = useState(initialFilters); const [report, setReport] = useState(null); const [busy, setBusy] = useState(false); const [error, setError] = useState('');
    async function load() {
      setError('');
      if (!filters.from || !filters.to) { setError('Choose both a start and end date.'); return; }
      if (filters.from > filters.to) { setError('The start date must be on or before the end date.'); return; }
      setBusy(true); try { const data = await api('reports?' + qs(filters)); setReport(data); setAppliedFilters({ ...filters }); } catch (err) { setError(err.message); } finally { setBusy(false); }
    }
    useEffect(() => { load(); }, []);
    async function approve(entry) { try { await api(`time-entries/${entry.id}/approve`, { method: 'POST' }); setToast({ message: 'Time approved' }); load(); } catch (err) { setError(err.message); } }
    async function approvePeriod() {
      const pendingCount = report?.entries?.filter(entry => entry.status === 'confirmed').length || 0;
      if (!pendingCount || !window.confirm(`Approve ${pendingCount} time ${pendingCount === 1 ? 'entry' : 'entries'} from ${fullDate(appliedFilters.from)} through ${fullDate(appliedFilters.to)}? You can still refine this work in the Draft invoice.`)) return;
      setBusy(true); setError('');
      try {
        const result = await api('time-entries/approve-period', { method: 'POST', body: { from: appliedFilters.from, to: appliedFilters.to, project_id: appliedFilters.project_id ? Number(appliedFilters.project_id) : 0, user_id: appliedFilters.user_id ? Number(appliedFilters.user_id) : 0 } });
        setToast({ message: `${result.approved_count} time ${Number(result.approved_count) === 1 ? 'entry' : 'entries'} approved` });
        await load();
      } catch (err) { setError(err.message); setBusy(false); }
    }
    const exportUrl = format => apiUrl('reports/export', { ...appliedFilters, format, _wpnonce: cfg.nonce });
    const range = `${fullDate(appliedFilters.from)} – ${fullDate(appliedFilters.to)}`;
    return h('main', { className: 'sh-page' },
      h('div', { className: 'sh-page-head' }, h('div', null, h('span', { className: 'sh-eyebrow' }, 'KNOW YOUR TIME'), h('h1', null, 'Reports')), h('div', { className: 'sh-export', 'aria-label': 'Export current report' }, h('a', { href: report && !busy ? exportUrl('csv') : undefined, 'aria-disabled': !report || busy, onClick: e => (!report || busy) && e.preventDefault() }, 'CSV'), h('a', { href: report && !busy ? exportUrl('pdf') : undefined, 'aria-disabled': !report || busy, onClick: e => (!report || busy) && e.preventDefault(), target: '_blank', rel: 'noreferrer' }, 'PDF'))),
      h('section', { className: 'sh-filter-card' }, h('div', { className: 'sh-filter-row' },
        h(Field, { label: 'From', type: 'date', value: filters.from, onChange: e => setFilters({ ...filters, from: e.target.value }), required: true }), h(Field, { label: 'To', type: 'date', value: filters.to, onChange: e => setFilters({ ...filters, to: e.target.value }), required: true }),
        h(Field, { label: 'Project', as: 'select', value: filters.project_id, onChange: e => setFilters({ ...filters, project_id: e.target.value }) }, h('option', { value: '' }, 'All projects'), dashboard.projects.map(p => h('option', { value: p.id, key: p.id }, p.name))),
        h(Button, { onClick: load, disabled: busy }, busy ? 'Loading report…' : 'Run report')),
        h(FormError, { message: error })),
      busy && !report && h(LoadingState, { label: 'Loading report', rows: 4 }),
      report && h(Fragment, null,
        h('p', { className: 'sh-report-range' }, 'Showing ', h('strong', null, range), appliedFilters.project_id && h('span', null, ` · ${dashboard.projects.find(project => String(project.id) === String(appliedFilters.project_id))?.name || 'Selected project'}`)),
        h('div', { className: 'sh-report-totals' }, h('div', null, h('span', null, 'Total hours'), h('strong', null, shortHours(report.totals.minutes))), h('div', null, h('span', null, 'Billable'), h('strong', null, shortHours(report.totals.billable_minutes))), h('div', { className: 'accent' }, h('span', null, 'Rated value'), h('strong', null, money(report.totals.billable_value)), Number(report.totals.unrated_minutes) > 0 && h('small', null, `${hours(report.totals.unrated_minutes)} unrated`))),
        h('section', { className: 'sh-list-card' }, h('div', { className: 'sh-list-title' }, h('div', null, h('h2', null, 'Time entries'), h('span', null, `${report.entries.length} entries`)), dashboard.membership.role !== 'worker' && report.entries.some(entry => entry.status === 'confirmed') && h(Button, { variant: 'soft', icon: 'check', onClick: approvePeriod, disabled: busy }, `Approve all (${report.entries.filter(entry => entry.status === 'confirmed').length})`)), report.entries.length ? report.entries.map(entry => h(EntryRow, { entry, key: entry.id, showStatus: true, onApprove: dashboard.membership.role !== 'worker' ? approve : null })) : h('div', { className: 'sh-empty-small' }, h('span', null, 'No time matched.'), h('p', null, 'Try a wider date range.')),
          dashboard.membership.role !== 'worker' && report.entries.some(entry => entry.status === 'approved') && h('p', { className: 'sh-help' }, 'Approved time remains editable until it is invoiced. The Draft invoice adds a final review and correction stage before sending.'))));
  }

  function InvoiceCreate({ dashboard, onClose, onCreated, setToast }) {
    const [form, setForm] = useState({ customer_id: dashboard.customers[0]?.id || '', project_id: '', from: cfg.today.slice(0, 8) + '01', to: cfg.today, notes: dashboard.organization?.invoice_payment_instructions || 'Thank you for your business.', include_details: false }); const [busy, setBusy] = useState(false); const [error, setError] = useState(''); const [suggestion, setSuggestion] = useState(null);
    const projects = dashboard.projects.filter(p => !form.customer_id || Number(p.customer_id) === Number(form.customer_id));
    const selectedProject = projects.find(project => Number(project.id) === Number(form.project_id));
    useEffect(() => {
      let ignore = false;
      if (!form.customer_id) { setSuggestion(null); return () => { ignore = true; }; }
      api(`invoices/period-suggestion?${qs({ customer_id: form.customer_id, project_id: form.project_id })}`).then(result => {
        if (ignore) return; setSuggestion(result); setForm(current => ({ ...current, from: result.suggested_start, to: result.suggested_end }));
      }).catch(err => { if (!ignore) setError(err.message); });
      return () => { ignore = true; };
    }, [form.customer_id, form.project_id]);
    async function submit(e) { e.preventDefault(); setError(''); if (!form.customer_id) { setError('Choose a customer.'); return; } if (!form.from || !form.to || form.from > form.to) { setError('Choose a valid invoice date range.'); return; } setBusy(true); try { onCreated(await api('invoices', { method: 'POST', body: { ...form, customer_id: Number(form.customer_id), project_id: form.project_id ? Number(form.project_id) : 0 } })); } catch (err) { setError(err.message); } finally { setBusy(false); } }
    return h(Sheet, { title: 'Create invoice', onClose }, h('form', { className: 'sh-sheet-form', onSubmit: submit },
      h('p', { className: 'sh-callout' }, selectedProject?.billing_type === 'fixed' ? `This Draft will charge Qty 1 at the ${money(selectedProject.fixed_price)} fixed project price. Logged activity is optional.` : 'GigTally includes only approved, billable time that has not already been invoiced.'),
      h(Field, { label: 'Customer', as: 'select', value: form.customer_id, onChange: e => setForm({ ...form, customer_id: e.target.value, project_id: '' }), required: true }, dashboard.customers.map(c => h('option', { value: c.id, key: c.id }, c.name))),
      h(Field, { label: 'Project', as: 'select', value: form.project_id, onChange: e => setForm({ ...form, project_id: e.target.value }) }, h('option', { value: '' }, 'All customer projects'), projects.map(p => h('option', { value: p.id, key: p.id }, p.billing_type === 'fixed' ? `${p.name} — fixed ${money(p.fixed_price)}` : p.name))),
      suggestion?.last && h('div', { className: 'sh-period-suggestion' }, h('strong', null, `Last invoice: ${servicePeriod(suggestion.last.period_start, suggestion.last.period_end)}`), h('span', null, `${suggestion.last.invoice_number} · ${periodTypeLabel(suggestion.last.period_type)}`), h('small', null, `Suggested next period: ${servicePeriod(suggestion.suggested_start, suggestion.suggested_end)}`)),
      suggestion?.earlier_unbilled_count > 0 && h('p', { className: 'sh-callout sh-context-callout' }, h('strong', null, `${suggestion.earlier_unbilled_count} earlier unbilled ${suggestion.earlier_unbilled_count === 1 ? 'entry' : 'entries'} found.`), ' Move the From date earlier if those hours belong on this invoice.'),
      h('div', { className: 'sh-form-grid' }, h(Field, { label: 'From', type: 'date', value: form.from, onChange: e => setForm({ ...form, from: e.target.value }), required: true }), h(Field, { label: 'To', type: 'date', value: form.to, onChange: e => setForm({ ...form, to: e.target.value }), required: true })),
      h(Field, { label: 'Payment instructions / invoice note', as: 'textarea', value: form.notes, onChange: e => setForm({ ...form, notes: e.target.value }), placeholder: 'Make checks payable to Revv Sciences LLC.', hint: 'Shown in the Notes area of this invoice PDF. You can change it again while the invoice is a Draft.' }),
      h('label', { className: 'sh-check-field' }, h('input', { type: 'checkbox', checked: !!form.include_details, onChange: e => setForm({ ...form, include_details: e.target.checked }) }), h('span', null, h('strong', null, 'Include detailed activity'), h('small', null, 'Adds the individual dated entries after the weekly invoice summary.'))),
      h(FormError, { message: error }),
      h('div', { className: 'sh-sheet-actions' }, h(Button, { variant: 'ghost', type: 'button', onClick: onClose }, 'Cancel'), h(Button, { type: 'submit', disabled: busy }, busy ? 'Building…' : 'Create draft'))));
  }

  function InvoicePeriodForm({ invoice, onClose, onSaved }) {
    const [form, setForm] = useState({ period_start: invoice.period_start || invoice.service_from || '', period_end: invoice.period_end || invoice.service_to || '' }); const [busy, setBusy] = useState(false); const [error, setError] = useState('');
    async function submit(event) {
      event.preventDefault(); setError('');
      if (!form.period_start || !form.period_end || form.period_start > form.period_end) { setError('Choose a valid billing period.'); return; }
      setBusy(true); try { onSaved(await api(`invoices/${invoice.id}/period`, { method: 'PUT', body: form })); } catch (err) { setError(err.message); } finally { setBusy(false); }
    }
    return h(Sheet, { title: 'Edit billing period', onClose }, h('form', { className: 'sh-sheet-form', onSubmit: submit },
      h('p', { className: 'sh-callout' }, 'Weekly summaries will stay inside this exact period. Every attached work date must also fall inside it.'),
      h('div', { className: 'sh-form-grid' }, h(Field, { label: 'Period start', type: 'date', value: form.period_start, onChange: event => setForm({ ...form, period_start: event.target.value }), required: true }), h(Field, { label: 'Period end', type: 'date', value: form.period_end, onChange: event => setForm({ ...form, period_end: event.target.value }), required: true })),
      h(FormError, { message: error }),
      h('div', { className: 'sh-sheet-actions' }, h(Button, { variant: 'ghost', type: 'button', onClick: onClose }, 'Cancel'), h(Button, { type: 'submit', disabled: busy }, busy ? 'Saving…' : 'Save period & refresh'))));
  }

  function InvoiceNotesForm({ invoice, onClose, onSaved }) {
    const [notes, setNotes] = useState(invoice.notes || ''); const [busy, setBusy] = useState(false); const [error, setError] = useState('');
    async function submit(event) {
      event.preventDefault(); setBusy(true); setError('');
      try { onSaved(await api(`invoices/${invoice.id}/notes`, { method: 'PUT', body: { notes } })); }
      catch (err) { setError(err.message); } finally { setBusy(false); }
    }
    return h(Sheet, { title: 'Edit payment instructions', onClose }, h('form', { className: 'sh-sheet-form', onSubmit: submit },
      h('p', { className: 'sh-callout' }, 'This note appears on this invoice only. The company default in Settings is used for new invoices.'),
      h(Field, { label: 'Payment instructions / invoice note', as: 'textarea', value: notes, onChange: event => setNotes(event.target.value), placeholder: 'Make checks payable to Revv Sciences LLC.', hint: 'Leave blank to remove the Notes section from this invoice PDF.', autoFocus: true }),
      h(FormError, { message: error }),
      h('div', { className: 'sh-sheet-actions' }, h(Button, { variant: 'ghost', type: 'button', onClick: onClose }, 'Cancel'), h(Button, { type: 'submit', disabled: busy }, busy ? 'Saving…' : 'Save instructions'))));
  }

  function InvoiceGroupForm({ invoiceId, group, onClose, onSaved }) {
    const [form, setForm] = useState({ summary: group.summary || '', service_start: group.service_start || '', service_end: group.service_end || group.service_start || '' }); const [busy, setBusy] = useState(false); const [error, setError] = useState('');
    async function submit(e) {
      e.preventDefault(); setError('');
      if (!form.summary.trim()) { setError('Describe the work completed during this service period.'); return; }
      if (!form.service_start || !form.service_end || form.service_start > form.service_end) { setError('Choose a valid service period.'); return; }
      setBusy(true); try { onSaved(await api(`invoices/${invoiceId}/groups/${group.id}`, { method: 'PUT', body: form })); } catch (err) { setError(err.message); } finally { setBusy(false); }
    }
    return h(Sheet, { title: group.needs_context ? 'Add weekly context' : 'Edit weekly summary', onClose }, h('form', { className: 'sh-sheet-form', onSubmit: submit },
      group.needs_context && h('p', { className: 'sh-callout' }, `${group.entry_count} ${group.entry_count === 1 ? 'entry needs' : 'entries need'} one clear recap before this invoice can be sent.`),
      h('div', { className: 'sh-form-grid' }, h(Field, { label: 'Service start', type: 'date', value: form.service_start, onChange: e => setForm({ ...form, service_start: e.target.value }), required: true }), h(Field, { label: 'Service end', type: 'date', value: form.service_end, onChange: e => setForm({ ...form, service_end: e.target.value }), required: true })),
      h(Field, { label: 'Customer-facing summary', as: 'textarea', value: form.summary, onChange: e => setForm({ ...form, summary: e.target.value }), hint: 'Describe the work accurately without listing every text, email, or small task.', required: true, autoFocus: true }),
      h(FormError, { message: error }),
      h('div', { className: 'sh-sheet-actions' }, h(Button, { variant: 'ghost', type: 'button', onClick: onClose }, 'Cancel'), h(Button, { type: 'submit', disabled: busy }, busy ? 'Saving…' : 'Save summary'))));
  }

  function InvoiceTimeForm({ invoice, item, projects, defaultRate, onClose, onSaved }) {
    const available = projects.filter(project => project.status !== 'archived' && Number(project.customer_id) === Number(invoice.customer_id));
    const initialProjectId = item?.project_id || invoice.project_id || available[0]?.id || '';
    const initialProject = available.find(project => Number(project.id) === Number(initialProjectId));
    const [form, setForm] = useState({
      project_id: initialProjectId,
      entry_date: item?.service_start || cfg.today,
      hours: item ? String(Math.round(Number(item.duration_minutes || 0) / 60 * 100) / 100) : '',
      description: item?.description || '',
      rate: item ? String(item.rate) : String(initialProject?.default_hourly_rate ?? defaultRate ?? ''),
    });
    const [busy, setBusy] = useState(false); const [error, setError] = useState('');
    const selectedProject = available.find(project => Number(project.id) === Number(form.project_id));
    const fixedBilling = selectedProject?.billing_type === 'fixed';
    function chooseProject(event) {
      const projectId = event.target.value; const project = available.find(candidate => Number(candidate.id) === Number(projectId));
      setForm(current => ({ ...current, project_id: projectId, rate: item ? current.rate : String(project?.default_hourly_rate ?? defaultRate ?? '') }));
    }
    async function submit(event) {
      event.preventDefault(); setError('');
      const hoursNumber = Number(form.hours); const rateNumber = Number(form.rate);
      if (!form.project_id) { setError('Choose a project billed to this customer.'); return; }
      if (!form.entry_date) { setError('Choose a work date.'); return; }
      if (!(hoursNumber > 0 && hoursNumber <= 24)) { setError('Enter hours between 0 and 24.'); return; }
      if (!fixedBilling && (form.rate === '' || !Number.isFinite(rateNumber) || rateNumber < 0)) { setError('Enter a valid hourly rate, including 0 for free work.'); return; }
      if (!form.description.trim()) { setError('Briefly describe the work.'); return; }
      setBusy(true);
      try {
        const result = await api(`invoices/${invoice.id}/time-entries${item ? '/' + item.time_entry_id : ''}`, { method: item ? 'PUT' : 'POST', body: { project_id: Number(form.project_id), entry_date: form.entry_date, duration_minutes: Math.round(hoursNumber * 60), description: form.description, rate: fixedBilling ? null : rateNumber } });
        onSaved(result.invoice);
      } catch (err) { setError(err.message); } finally { setBusy(false); }
    }
    return h(Sheet, { title: item ? 'Edit invoice work' : 'Add missed work', onClose }, h('form', { className: 'sh-sheet-form', onSubmit: submit },
      !available.length && h('p', { className: 'sh-callout' }, 'This customer needs an available project before work can be added.'),
      h(Field, { label: 'Project', as: 'select', value: form.project_id, onChange: chooseProject, required: true }, h('option', { value: '' }, 'Choose project'), available.map(project => h('option', { key: project.id, value: project.id }, project.name))),
      h('div', { className: 'sh-form-grid' }, h(Field, { label: 'Work date', type: 'date', min: invoice.period_start || undefined, max: invoice.period_end || undefined, value: form.entry_date, onChange: event => setForm({ ...form, entry_date: event.target.value }), hint: `Inside ${servicePeriod(invoice.period_start, invoice.period_end)}`, required: true }), h(Field, { label: 'Hours', type: 'number', min: '.01', max: '24', step: 'any', inputMode: 'decimal', value: form.hours, onChange: event => setForm({ ...form, hours: event.target.value }), required: true })),
      h(Field, { label: 'What you did', as: 'textarea', value: form.description, onChange: event => setForm({ ...form, description: event.target.value }), hint: 'Keep the small details here. GigTally will refresh the weekly invoice summary.', required: true, autoFocus: !item }),
      fixedBilling ? h('p', { className: 'sh-callout' }, `Fixed-price project: this invoice charges Qty 1 at ${money(selectedProject.fixed_price)}. Logged hours remain available as activity detail.`) : h(Field, { label: 'Hourly rate', type: 'number', min: '0', step: '.01', inputMode: 'decimal', value: form.rate, onChange: event => setForm({ ...form, rate: event.target.value }), required: true }),
      h(FormError, { message: error }),
      h('div', { className: 'sh-sheet-actions' }, h(Button, { variant: 'ghost', type: 'button', onClick: onClose }, 'Cancel'), h(Button, { type: 'submit', disabled: busy || !available.length }, busy ? 'Saving…' : item ? 'Save & refresh invoice' : 'Add & refresh invoice'))));
  }

  function InvoiceDetail({ invoice: initial, dashboard, onClose, onChanged, setToast }) {
    const [invoice, setInvoice] = useState(initial); const [busy, setBusy] = useState(false); const [error, setError] = useState(''); const [editGroup, setEditGroup] = useState(null); const [editTime, setEditTime] = useState(null); const [addingTime, setAddingTime] = useState(false); const [editingPeriod, setEditingPeriod] = useState(false); const [editingNotes, setEditingNotes] = useState(false);
    async function action(path, message, confirmText = '') { if (confirmText && !window.confirm(confirmText)) return; setBusy(true); setError(''); try { const updated = await api(`invoices/${invoice.id}/${path}`, { method: 'POST' }); if (updated.discarded) { onChanged(); onClose(); } else { setInvoice(updated); onChanged(); } setToast({ message }); } catch (err) { setError(err.message); } finally { setBusy(false); } }
    function timeSaved(updated, message) { setInvoice(updated); setEditTime(null); setAddingTime(false); onChanged(); setToast({ message }); }
    async function removeTime(item, returnToUnbilled = false) {
      const prompt = returnToUnbilled ? `Return “${item.description}” to Unbilled and remove it from this invoice?` : `Delete “${item.description}” from the time records and this invoice?`;
      if (!window.confirm(prompt)) return;
      setBusy(true); setError('');
      try {
        const result = await api(`invoices/${invoice.id}/time-entries/${item.time_entry_id}${returnToUnbilled ? '/return' : ''}`, { method: returnToUnbilled ? 'POST' : 'DELETE' });
        timeSaved(result.invoice, returnToUnbilled ? 'Work returned to Unbilled' : 'Work log deleted');
      } catch (err) { setError(err.message); } finally { setBusy(false); }
    }
    const canShareFiles = typeof navigator.share === 'function' && typeof window.File === 'function';
    async function invoicePdfFile() {
      const response = await fetch(apiUrl(`invoices/${invoice.id}/pdf`), { credentials: 'same-origin', headers: { 'X-WP-Nonce': cfg.nonce, Accept: 'application/pdf' } });
      if (!response.ok) {
        const body = await response.json().catch(() => ({}));
        throw new Error(body.message || 'The invoice PDF could not be prepared.');
      }
      const blob = await response.blob();
      return new File([blob], `GigTally-${invoice.invoice_number}.pdf`, { type: 'application/pdf' });
    }
    function savePdfFile(file) {
      const objectUrl = URL.createObjectURL(file); const link = document.createElement('a');
      link.href = objectUrl; link.download = file.name; link.click();
      setTimeout(() => URL.revokeObjectURL(objectUrl), 60000);
    }
    async function previewPdf() {
      const preview = window.open('about:blank', '_blank'); if (preview) preview.opener = null;
      setBusy(true); setError('');
      try {
        const file = await invoicePdfFile(); const objectUrl = URL.createObjectURL(file);
        if (preview) preview.location.replace(objectUrl); else savePdfFile(file);
        setTimeout(() => URL.revokeObjectURL(objectUrl), 120000);
      } catch (err) { if (preview) preview.close(); setError(err.message); } finally { setBusy(false); }
    }
    async function sharePdf() {
      setBusy(true); setError('');
      try {
        const file = await invoicePdfFile();
        if (navigator.canShare && !navigator.canShare({ files: [file] })) { savePdfFile(file); setToast({ message: 'Invoice PDF downloaded' }); return; }
        try {
          await navigator.share({ files: [file], title: `Invoice ${invoice.invoice_number}` });
        } catch (shareError) {
          if (shareError.name === 'AbortError') return;
          if (shareError.name === 'TypeError' || shareError.name === 'NotSupportedError') { savePdfFile(file); setToast({ message: 'Invoice PDF downloaded' }); return; }
          throw shareError;
        }
        setToast({ message: 'Invoice PDF shared' });
      } catch (err) { if (err.name !== 'AbortError') setError(err.message); } finally { setBusy(false); }
    }
    const reopened = invoice.status === 'draft' && !!invoice.current_artifact_id;
    const groups = invoice.presentation_groups || []; const unresolved = Number(invoice.needs_context_count || 0);
    async function toggleDetails(event) { const include = event.target.checked; setBusy(true); setError(''); try { setInvoice(await api(`invoices/${invoice.id}/presentation`, { method: 'PUT', body: { include_details: include } })); setToast({ message: include ? 'Detailed activity added' : 'Weekly summary only' }); } catch (err) { setError(err.message); } finally { setBusy(false); } }
    return h(Sheet, { title: invoice.invoice_number, wide: true, onClose }, h('div', { className: 'sh-invoice-detail' },
      invoice.draft_dirty && h('p', { className: 'sh-callout' }, 'This corrected Draft must be rebuilt before it can be marked Sent.'),
      unresolved > 0 && h('p', { className: 'sh-callout sh-context-callout' }, h('strong', null, `${unresolved} ${unresolved === 1 ? 'service period needs' : 'service periods need'} context.`), ' Add one clear recap for each flagged period before marking this invoice Sent.'),
      h('div', { className: 'sh-invoice-paper' }, h('div', { className: 'sh-invoice-heading' }, h('div', null, h('span', null, 'INVOICE'), h('strong', null, invoice.invoice_number), h(StatusBadge, { value: invoice.overdue ? 'overdue' : invoice.status })), h('div', null, h('small', null, 'Amount due'), h('strong', null, money(invoice.balance_due)))), h('div', { className: 'sh-invoice-meta' }, h('p', null, 'Bill to', h('strong', null, invoice.customer_name)), h('p', null, 'Billing period', h('strong', null, servicePeriod(invoice.period_start || invoice.service_from, invoice.period_end || invoice.service_to)), h('small', null, periodTypeLabel(invoice.period_type)), invoice.status === 'draft' && h('button', { type: 'button', className: 'sh-period-edit', onClick: () => setEditingPeriod(true) }, 'Edit period')), h('p', null, 'Due', h('strong', null, fullDate(invoice.due_date)), h('small', null, invoice.payment_terms_label))),
        h('div', { className: 'sh-weekly-lines' }, groups.map(group => h('article', { className: group.needs_context ? 'needs-context' : '', key: group.id },
          h('div', { className: 'sh-service-period' }, h('strong', null, servicePeriod(group.service_start, group.service_end)), h('small', null, group.project_name || invoice.project_name || 'Project work')),
          h('div', { className: 'sh-service-summary' }, h('strong', null, group.summary), h('small', null, group.billing_type === 'fixed' ? `${group.entry_count} ${group.entry_count === 1 ? 'activity entry' : 'activity entries'} · Qty ${Number(group.quantity || 1).toFixed(2)} × ${money(group.rate)} fixed price` : `${group.entry_count} ${group.entry_count === 1 ? 'entry' : 'entries'} · ${shortHours(group.duration_minutes)} hrs × ${money(group.rate)}`)),
          h('strong', { className: 'sh-service-amount' }, money(group.amount)),
          invoice.status === 'draft' && !invoice.draft_dirty && h('button', { type: 'button', className: 'sh-summary-edit', onClick: () => setEditGroup(group) }, group.needs_context ? 'Add context' : 'Edit')))),
        !groups.length && h('p', { className: 'sh-muted' }, 'Rebuild this Draft to create its weekly summaries.'),
        h('div', { className: 'sh-invoice-note-preview' }, h('div', null, h('span', null, 'Payment instructions'), h('p', null, invoice.notes || 'No payment instructions on this invoice.')), invoice.status === 'draft' && h('button', { type: 'button', onClick: () => setEditingNotes(true) }, 'Edit')),
        h('div', { className: 'sh-invoice-totals' }, h('div', null, h('span', null, 'Total hours'), h('strong', null, shortHours(invoice.total_minutes))), h('div', null, h('span', null, 'Total'), h('strong', null, money(invoice.total))))),
      invoice.status === 'draft' && !invoice.draft_dirty && h('label', { className: 'sh-check-field sh-invoice-detail-toggle' }, h('input', { type: 'checkbox', checked: !!invoice.include_details, disabled: busy, onChange: toggleDetails }), h('span', null, h('strong', null, 'Include detailed activity'), h('small', null, 'Adds every individual dated entry after the weekly summary in the PDF.'))),
      invoice.status === 'draft' && h('section', { className: 'sh-correction-list sh-finalize-hours' },
        h('div', { className: 'sh-finalize-heading' }, h('div', null, h('h3', null, 'Finalize hours'), h('p', null, 'Review, refine, or add missed work here. Totals and weekly summaries refresh automatically.')), h(Button, { type: 'button', variant: 'soft', onClick: () => setAddingTime(true), disabled: busy }, 'Add missed work')),
        invoice.items.map(item => h('div', { key: item.id, className: 'sh-finalize-row' }, h('span', null, h('strong', null, item.description), h('small', null, item.billing_type === 'fixed' ? `${servicePeriod(item.service_start, item.service_end)} · ${shortHours(item.duration_minutes)} tracked · fixed-price project${Number(item.amount) > 0 ? ` · ${money(item.amount)}` : ''}` : `${servicePeriod(item.service_start, item.service_end)} · ${shortHours(item.duration_minutes)} hrs · ${money(item.rate)}/hr · ${money(item.amount)}`)), item.time_entry_id && h('span', { className: 'sh-line-actions' }, h('button', { type: 'button', onClick: () => setEditTime(item), disabled: busy }, 'Edit'), h('button', { type: 'button', onClick: () => removeTime(item, true), disabled: busy }, 'Unbill'), h('button', { type: 'button', className: 'danger', onClick: () => removeTime(item, false), disabled: busy }, 'Delete'))))),
      invoice.artifacts?.length > 0 && h('p', { className: 'sh-help' }, `${invoice.artifacts.length} immutable Sent revision${invoice.artifacts.length === 1 ? '' : 's'} retained.`),
      h(FormError, { message: error }),
      h('div', { className: 'sh-invoice-actions' },
        h(Button, { type: 'button', variant: 'soft', icon: 'download', onClick: previewPdf, disabled: busy }, invoice.status === 'draft' ? 'Preview PDF' : 'View PDF'),
        canShareFiles && h(Button, { type: 'button', variant: 'soft', icon: 'share', onClick: sharePdf, disabled: busy }, 'Share PDF'),
        invoice.status === 'draft' && invoice.draft_dirty && h(Button, { variant: 'soft', onClick: () => action('rebuild', 'Draft refreshed'), disabled: busy }, 'Finish refresh'),
        invoice.status === 'draft' && !invoice.draft_dirty && h(Button, { icon: 'send', onClick: () => action('mark-sent', 'Invoice marked Sent', 'Mark this invoice Sent and permanently retain this PDF revision?'), disabled: busy || unresolved > 0 || !groups.length }, unresolved > 0 ? 'Review summaries' : 'Mark Sent'),
        invoice.status === 'draft' && !reopened && h(Button, { variant: 'danger', onClick: () => action('discard', 'Draft discarded', 'Discard this Draft and return its time to Unbilled?'), disabled: busy }, 'Discard Draft'),
        invoice.status === 'sent' && h(Button, { variant: 'soft', onClick: () => action('reopen', 'Invoice reopened as Draft', 'Reopen this Sent invoice for correction? The original PDF will remain permanent.'), disabled: busy }, 'Reopen'),
        invoice.status === 'sent' && h(Button, { variant: 'ghost', onClick: () => action('mark-paid', 'Invoice marked Paid', 'Mark this invoice Paid? Paid invoices cannot be reopened.'), disabled: busy }, 'Mark Paid')),
      editGroup && h(InvoiceGroupForm, { invoiceId: invoice.id, group: editGroup, onClose: () => setEditGroup(null), onSaved: updated => { setInvoice(updated); setEditGroup(null); onChanged(); setToast({ message: 'Weekly summary saved' }); } }),
      editingPeriod && h(InvoicePeriodForm, { invoice, onClose: () => setEditingPeriod(false), onSaved: updated => { setInvoice(updated); setEditingPeriod(false); onChanged(); setToast({ message: 'Billing period saved and summaries refreshed' }); } }),
      editingNotes && h(InvoiceNotesForm, { invoice, onClose: () => setEditingNotes(false), onSaved: updated => { setInvoice(updated); setEditingNotes(false); onChanged(); setToast({ message: 'Payment instructions saved' }); } }),
      (addingTime || editTime) && h(InvoiceTimeForm, { invoice, item: editTime, projects: dashboard.projects || [], defaultRate: dashboard.organization?.default_hourly_rate, onClose: () => { setAddingTime(false); setEditTime(null); }, onSaved: updated => timeSaved(updated, editTime ? 'Work updated and invoice refreshed' : 'Missed work added and invoice refreshed') })));
  }

  function Invoices({ dashboard, refresh, setToast }) {
    const [invoices, setInvoices] = useState([]); const [create, setCreate] = useState(false); const [selected, setSelected] = useState(null); const [busy, setBusy] = useState(true); const [error, setError] = useState('');
    async function load() { setBusy(true); setError(''); try { setInvoices(await api('invoices')); } catch (err) { setError(err.message); } finally { setBusy(false); } }
    useEffect(() => { load(); }, []);
    async function open(item) { setError(''); try { setSelected(await api('invoices/' + item.id)); } catch (err) { setError(err.message); } }
    return h('main', { className: 'sh-page' },
      h('div', { className: 'sh-page-head' }, h('div', null, h('span', { className: 'sh-eyebrow' }, 'TURN TIME INTO MONEY'), h('h1', null, 'Invoices')), h(Button, { icon: 'plus', onClick: () => setCreate(true) }, 'Create invoice')),
      h(FormError, { message: error }),
      h('section', { className: 'sh-list-card sh-invoice-list' }, busy ? h(LoadingState, { label: 'Loading invoices', rows: 4 }) : invoices.length ? invoices.map(invoice => h('button', { key: invoice.id, onClick: () => open(invoice) }, h('span', { className: 'sh-invoice-icon' }, invoice.invoice_number.replace(/\D/g, '').slice(-2)), h('div', null, h('strong', null, invoice.customer_name), h('span', null, `${invoice.invoice_number} · Due ${fullDate(invoice.due_date)}`)), h('div', null, h('strong', null, money(invoice.total)), h(StatusBadge, { value: invoice.status })), h(Icon, { name: 'arrow', size: 18 }))) : h('div', { className: 'sh-empty' }, h('h2', null, 'Ready when your time is.'), h('p', null, 'Approve billable time in Reports, then turn it into a clean invoice.'), h(Button, { onClick: () => setCreate(true) }, 'Create invoice'))),
      create && h(InvoiceCreate, { dashboard, onClose: () => setCreate(false), setToast, onCreated: invoice => { setCreate(false); setSelected(invoice); load(); refresh(); setToast({ message: `${invoice.invoice_number} created` }); } }),
      selected && h(InvoiceDetail, { invoice: selected, dashboard, onClose: () => setSelected(null), setToast, onChanged: () => { load(); refresh(); } }));
  }

  function GoogleCalendarConnection({ refresh, setToast }) {
    const [connection, setConnection] = useState(null); const [busy, setBusy] = useState(false); const [error, setError] = useState('');
    async function load() { setError(''); try { setConnection(await api('integrations/google-calendar')); } catch (err) { setError(err.message); } }
    useEffect(() => { load(); }, []);
    async function sync() {
      setBusy(true); setError('');
      try { const result = await api('integrations/google-calendar/sync', { method: 'POST' }); setConnection(result.status); await refresh(); setToast({ message: result.sync.created ? `${result.sync.created} Google ${result.sync.created === 1 ? 'activity is' : 'activities are'} ready to review` : 'Google activity is up to date' }); }
      catch (err) { setError(err.message); await load(); } finally { setBusy(false); }
    }
    async function disconnect() {
      if (!window.confirm('Disconnect Gmail and Google Calendar? Existing suggestions and accepted time will stay in GigTally.')) return;
      setBusy(true); setError('');
      try { setConnection(await api('integrations/google-calendar/disconnect', { method: 'POST' })); setToast({ message: 'Google activity disconnected' }); }
      catch (err) { setError(err.message); } finally { setBusy(false); }
    }
    const lastSync = connection?.last_sync ? new Date(connection.last_sync.replace(' ', 'T') + 'Z').toLocaleString([], { dateStyle: 'medium', timeStyle: 'short' }) : '';
    return h('section', null,
      h('div', { className: 'sh-settings-heading' }, h('span', { className: 'sh-eyebrow' }, 'OPTIONAL ACTIVITY HELP'), h('h2', null, 'Gmail & Google Calendar'), h('p', null, 'Activity access is separate from sign-in. GigTally checks recent Sent mail and completed events, then saves possible work only as non-billable suggestions.')),
      h(FormError, { message: error || connection?.last_error || '' }),
      !connection
        ? h(LoadingState, { label: 'Checking Calendar connection', rows: 1 })
        : !connection.configured
          ? h('div', { className: 'sh-integration-card is-muted' }, h('div', null, h('strong', null, 'Google activity connection needs administrator setup'), h('p', null, 'Enable the Gmail and Calendar APIs, then add the Google OAuth client secret and callback URL in WordPress → Settings → GigTally Auth.')), h('code', null, connection.callback_url))
          : connection.connected
            ? h('div', { className: 'sh-integration-card is-connected' },
                h('div', { className: 'sh-integration-copy' }, h('span', { className: 'sh-integration-state' }, connection.gmail_enabled && connection.calendar_enabled ? 'GMAIL + CALENDAR' : 'CALENDAR ONLY'), h('strong', null, connection.account_email || 'Google activity'), h('p', null, connection.gmail_enabled ? 'Automatic checks run hourly and look back seven days. Email and Calendar activity never becomes billable until you accept it in Review.' : 'Calendar is connected. Reconnect once to add Gmail to this pilot.'), lastSync && h('small', null, `Last checked ${lastSync} · ${Number(connection.last_result?.email_created || 0)} email · ${Number(connection.last_result?.calendar_created || 0)} calendar`)),
                h('div', { className: 'sh-integration-actions' }, !connection.gmail_enabled && h('a', { className: 'sh-btn sh-btn-primary', href: connection.connect_url }, h('span', null, 'Add Gmail')), h(Button, { type: 'button', variant: 'soft', disabled: busy || !connection.gmail_enabled, onClick: sync }, busy ? 'Checking…' : 'Check now'), h(Button, { type: 'button', variant: 'ghost', disabled: busy, onClick: disconnect }, 'Disconnect')))
            : h('div', { className: 'sh-integration-card' },
                h('div', { className: 'sh-integration-copy' }, h('strong', null, 'Find possible billable activity'), h('p', null, 'Connect the same Google account you use for GigTally. Calendar is read-only and Gmail is metadata-only. GigTally stores only the email subject, date, sent-message count, and an editable time estimate—never bodies or recipients.')),
                h('a', { className: 'sh-btn sh-btn-primary', href: connection.connect_url }, h('span', null, 'Connect Gmail & Calendar'))));
  }

  function Settings({ dashboard, refresh, setToast }) {
    const canCompany = ['owner', 'administrator'].includes(dashboard.membership.role);
    const org = dashboard.organization || {}; const [form, setForm] = useState({ ...org }); const [profile, setProfile] = useState({ ...dashboard.user, phone: '', address: '' }); const [busy, setBusy] = useState(false); const [error, setError] = useState('');
    useEffect(() => {
      const requests = [api('profile')]; if (canCompany) requests.push(api('settings'));
      Promise.all(requests).then(([personal, settings]) => { setProfile(personal); if (settings?.organization) setForm(f => ({ ...f, ...settings.organization })); }).catch(err => setError(err.message));
    }, []);
    const change = key => e => setForm({ ...form, [key]: e.target.type === 'checkbox' ? e.target.checked : e.target.value });
    const changeProfile = key => e => setProfile({ ...profile, [key]: e.target.value });
    const toggleDay = day => setForm({ ...form, working_days: (form.working_days || []).includes(day) ? form.working_days.filter(value => value !== day) : [...(form.working_days || []), day].sort() });
    async function save(e) { e.preventDefault(); setError(''); if (!profile.name?.trim()) { setError('Enter your name.'); return; } if (canCompany && !form.name?.trim()) { setError('Enter a company name.'); return; } if (canCompany && !form.timezone?.trim()) { setError('Enter a valid timezone.'); return; } setBusy(true); try { setProfile(await api('profile', { method: 'PUT', body: profile })); if (canCompany) { await api('settings', { method: 'PUT', body: form }); const updated = await api('settings'); setForm(f => ({ ...f, ...updated.organization })); } await refresh(); setToast({ message: canCompany ? 'Profiles and settings saved' : 'Profile saved' }); } catch (err) { setError(err.message); } finally { setBusy(false); } }
    return h('main', { className: 'sh-page sh-settings-page' }, h('div', { className: 'sh-page-head' }, h('div', null, h('span', { className: 'sh-eyebrow' }, 'KEEP IT SIMPLE'), h('h1', null, 'Settings'))),
      h(FormError, { message: error }),
      h('form', { className: 'sh-settings', onSubmit: save },
        h('section', null,
          h('div', { className: 'sh-settings-heading' }, h('span', { className: 'sh-eyebrow' }, 'PERSONAL PROFILE'), h('h2', null, 'You'), h('p', null, 'Your individual identity. This stays separate when more people join later.')),
          h(ImageUpload, { kind: 'profile', imageUrl: profile.photo_url, initials: dashboard.user.initials, allowCamera: true, setToast, onChanged: updated => { setProfile(updated); refresh(); } }),
          h('div', { className: 'sh-settings-grid' }, h(Field, { label: 'Your name', value: profile.name || '', onChange: changeProfile('name'), required: true }), h(Field, { label: 'Login email', type: 'email', value: profile.email || '', readOnly: true, hint: 'Managed by your sign-in account.' }), h(Field, { label: 'Phone', value: profile.phone || '', onChange: changeProfile('phone') }), h(Field, { label: 'Address', as: 'textarea', value: profile.address || '', onChange: changeProfile('address') }))),
        h(GoogleCalendarConnection, { refresh, setToast }),
        canCompany && h(Fragment, null,
          h('section', null,
            h('div', { className: 'sh-settings-heading' }, h('span', { className: 'sh-eyebrow' }, 'COMPANY PROFILE'), h('h2', null, 'Business identity'), h('p', null, 'The identity shown on reports and new invoice PDFs.')),
            h('label', { className: 'sh-combine-profile' }, h('input', { type: 'checkbox', checked: !!form.combine_profiles, onChange: change('combine_profiles') }), h('span', null, h('strong', null, 'Use my personal profile for the company'), h('small', null, 'Best for a solo business. Invoices use your personal name, contact details, and photo. Your separate company profile is preserved.'))),
            form.combine_profiles
              ? h('div', { className: 'sh-combined-preview' }, h(Avatar, { src: profile.photo_url, initials: dashboard.user.initials, large: true, square: true }), h('div', null, h('strong', null, profile.name || 'Your name'), h('span', null, [profile.email, profile.phone].filter(Boolean).join(' · ') || 'Add your contact details above'), h('small', null, 'Combined invoice identity')))
              : h(Fragment, null, h(ImageUpload, { kind: 'company', imageUrl: form.logo_url, initials: (form.name || 'C').slice(0, 2).toUpperCase(), setToast, onChanged: updated => { setForm(f => ({ ...f, ...updated })); refresh(); } }), h('div', { className: 'sh-settings-grid' }, h(Field, { label: 'Company name', value: form.name || '', onChange: change('name'), required: true }), h(Field, { label: 'Company email', type: 'email', value: form.email || '', onChange: change('email') }), h(Field, { label: 'Company phone', value: form.phone || '', onChange: change('phone') }), h(Field, { label: 'Company address', as: 'textarea', value: form.address || '', onChange: change('address') }))),
            h('div', { className: 'sh-settings-grid sh-settings-grid-spaced' }, h(Field, { label: 'Default hourly rate', type: 'number', min: '0', step: '.01', value: form.default_hourly_rate ?? '', onChange: change('default_hourly_rate'), hint: 'Blank means unrated; 0 means intentionally free.' }), h(Field, { label: 'Timezone', value: form.timezone || '', onChange: change('timezone'), required: true, hint: 'Example: America/Detroit' }))),
          h('section', null, h('div', { className: 'sh-settings-heading' }, h('span', { className: 'sh-eyebrow' }, 'BILLING DEFAULTS'), h('h2', null, 'Invoices & reminders'), h('p', null, 'Cadence creates reminders, never invoices automatically.')),
            h('label', { className: 'sh-check-field' }, h('input', { type: 'checkbox', checked: !!form.invoice_custom_branding, onChange: change('invoice_custom_branding') }), h('span', null, h('strong', null, 'Use my branding on invoices'), h('small', null, 'Uses your business name and uploaded logo as the invoice masthead. A small Powered by GigTally footer remains.'))),
            form.invoice_custom_branding && h(Field, { label: 'Invoice tagline (optional)', value: form.invoice_brand_tagline || '', maxLength: 90, onChange: change('invoice_brand_tagline'), placeholder: 'Thoughtful work, clearly billed.', hint: 'Shown below your name in the invoice masthead.' }),
            h(Field, { label: 'Default payment instructions', as: 'textarea', value: form.invoice_payment_instructions || '', onChange: change('invoice_payment_instructions'), placeholder: `Make checks payable to ${form.name || 'your company'}.`, hint: 'Automatically added to new invoices. Existing and previously Sent invoices are not changed.' }), h('div', { className: 'sh-settings-grid sh-settings-grid-spaced' }, h(Field, { label: 'Payment terms (days)', type: 'number', min: '0', value: form.invoice_terms ?? 30, onChange: change('invoice_terms') }), h(Field, { label: 'Tax rate (%)', type: 'number', min: '0', step: '.01', value: form.tax_rate ?? 0, onChange: change('tax_rate') }), h(Field, { label: 'Billing cadence', as: 'select', value: form.billing_cadence || 'monthly', onChange: change('billing_cadence') }, h('option', { value: 'weekly' }, 'Weekly'), h('option', { value: 'every_two_weeks' }, 'Every two weeks'), h('option', { value: 'monthly' }, 'Monthly'), h('option', { value: 'off' }, 'Off')), form.billing_cadence !== 'off' && h(Field, { label: 'Cadence anchor date', type: 'date', value: form.billing_cadence_anchor || '', onChange: change('billing_cadence_anchor'), required: true }))),
          h('section', null, h('div', { className: 'sh-settings-heading' }, h('span', { className: 'sh-eyebrow' }, 'WORKING DAYS'), h('h2', null, 'Your week'), h('p', null, 'Daily reminders run at 4:30 PM organization time. There is no holiday calendar.')), h('div', { className: 'sh-day-picker' }, [['Sun',0],['Mon',1],['Tue',2],['Wed',3],['Thu',4],['Fri',5],['Sat',6]].map(([label, day]) => h('label', { key: day, className: (form.working_days || []).includes(day) ? 'active' : '' }, h('input', { type: 'checkbox', checked: (form.working_days || []).includes(day), onChange: () => toggleDay(day) }), h('span', null, label)))), h('div', { className: 'sh-reminder-toggles' }, h('label', { className: 'sh-check-field' }, h('input', { type: 'checkbox', checked: !!form.daily_reminders_enabled, onChange: change('daily_reminders_enabled') }), h('span', null, 'Daily missing-time reminders')), h('label', { className: 'sh-check-field' }, h('input', { type: 'checkbox', checked: !!form.billing_reminders_enabled, onChange: change('billing_reminders_enabled') }), h('span', null, 'Billing-cycle reminders'))))),
        h('div', { className: 'sh-settings-actions' }, h(Button, { type: 'submit', disabled: busy }, busy ? 'Saving changes…' : canCompany ? 'Save profiles & settings' : 'Save profile'), h('a', { href: cfg.logout, onClick: signOut }, 'Sign out'))));
  }

  function Navigation({ tab, setTab, role, suggestionCount = 0 }) {
    const items = [['home', 'Home'], ['review', 'Review'], ['projects', 'Projects'], ['reports', 'Reports']];
    if (role !== 'worker') items.push(['invoices', 'Invoices']);
    return h('nav', { className: `sh-nav sh-nav-${items.length}`, 'aria-label': 'Primary' }, items.map(([id, label]) => h('button', { key: id, className: tab === id ? 'active' : '', 'aria-current': tab === id ? 'page' : undefined, onClick: () => setTab(id) }, h(Icon, { name: id, size: 22 }), h('span', null, label), id === 'review' && Number(suggestionCount) > 0 && h('b', { className: 'sh-nav-count', 'aria-label': `${suggestionCount} suggestions waiting` }, Math.min(99, Number(suggestionCount))))));
  }

  function App() {
    const calendarResult = new URLSearchParams(window.location.search).get('calendar');
    const [dashboard, setDashboard] = useState(null); const [tab, setTab] = useState(calendarResult ? 'settings' : 'home'); const [toast, setToast] = useState(null); const [error, setError] = useState('');
    async function refresh() { try { setDashboard(await api('dashboard')); setError(''); } catch (err) { setError(err.message); } }
    function navigate(nextTab) { setTab(nextTab); window.scrollTo({ top: 0, behavior: 'smooth' }); }
    useEffect(() => { refresh(); if ('serviceWorker' in navigator) navigator.serviceWorker.register(cfg.serviceWorker).catch(() => {}); const logout = event => { if (event.key === 'gigtally-audio-logout') clearAudioQueue(false).catch(() => {}); }; window.addEventListener('storage', logout); return () => window.removeEventListener('storage', logout); }, []);
    useEffect(() => { if (!calendarResult) return; const params = new URLSearchParams(window.location.search); const created = Number(params.get('created') || 0); const message = params.get('calendar_message'); if (calendarResult === 'connected') setToast({ message: created ? `Google activity connected · ${created} ${created === 1 ? 'item' : 'items'} ready to review` : 'Gmail and Calendar connected' }); else if (calendarResult === 'connected_sync_failed') setToast({ message: 'Google activity connected; the first check needs another try' }); else if (calendarResult === 'error') setToast({ message: message || 'Google activity was not connected' }); window.history.replaceState({}, '', cfg.home); }, []);
    useEffect(() => { if (!toast) return; const id = setTimeout(() => setToast(null), 4200); return () => clearTimeout(id); }, [toast]);
    if (error) return h('main', { className: 'sh-fatal' }, h('span', { className: 'sh-logo-mark' }, 'G'), h('h1', null, 'GigTally needs a minute.'), h('p', null, error), h(Button, { onClick: refresh }, 'Try again'));
    if (!dashboard) return h('div', { className: 'sh-boot' }, h('span', { className: 'sh-mark' }, h(Icon, { name: 'mic', size: 28 })), h('p', null, 'Opening GigTally…'));
    if (dashboard.needs_onboarding) return h(Onboarding, { dashboard, onDone: refresh });
    const pages = { home: h(Home, { dashboard, refresh, setToast }), review: h(WorkSuggestions, { dashboard, refresh, setToast }), projects: h(Projects, { dashboard, refresh, setToast }), reports: h(Reports, { dashboard, setToast }), invoices: h(Invoices, { dashboard, refresh, setToast }), settings: h(Settings, { dashboard, refresh, setToast }) };
    return h('div', { className: 'sh-app' },
      h('header', { className: 'sh-topbar' }, h('button', { className: 'sh-brand', onClick: () => navigate('home'), 'aria-label': 'GigTally home' }, h('span', { className: 'sh-logo-mark' }, h(Icon, { name: 'mic', size: 19 })), h('strong', null, 'GigTally')), h('button', { className: `sh-account-button ${tab === 'settings' ? 'active' : ''}`, onClick: () => navigate('settings'), 'aria-label': 'Open profile and settings', 'aria-current': tab === 'settings' ? 'page' : undefined }, h('span', { className: 'sh-account-copy' }, h('strong', null, dashboard.user.name), h('small', null, 'Profile & settings')), h(Avatar, { src: dashboard.user.photo_url, initials: dashboard.user.initials }))),
      h('div', { className: 'sh-content' }, pages[tab]),
      h('footer', { className: 'sh-app-footer' }, cfg.copyright),
      tab !== 'settings' && h(Navigation, { tab, setTab: navigate, role: dashboard.membership.role, suggestionCount: dashboard.pending_suggestion_count }), h(Toast, { toast }));
  }

  window.wp.element.createRoot(document.getElementById('gigtally-root')).render(h(App));
})();
