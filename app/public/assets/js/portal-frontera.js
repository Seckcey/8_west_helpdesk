const viewerLoadTimeout = 4000;
const progressInterval = 2000;
const progressLifetime = 8000;
const stopTimeout = 12000;
const endpoint = '/portal/frontera.php';

function exact(value, keys) {
  return value !== null && typeof value === 'object' && !Array.isArray(value)
    && Object.keys(value).length === keys.length && keys.every(key => Object.hasOwn(value, key));
}

function credential(value, size) {
  if (typeof value !== 'string' || !/^[A-Za-z0-9_-]+$/.test(value) || value.length !== Math.ceil(size * 8 / 6)) return false;
  const base64 = value.replace(/-/g, '+').replace(/_/g, '/');
  const decoded = atob(base64);
  return decoded.length === size && /[^\0]/.test(decoded) && btoa(decoded).replace(/=+$/, '') === base64;
}

function runConnection(root) {
  const { fronteraHandle: handle, fronteraCsrf: csrf } = root.dataset;
  delete root.dataset.fronteraHandle;
  delete root.dataset.fronteraCsrf;
  const computerName = root.querySelector('h1').textContent;
  const status = root.querySelector('[data-frontera-status]');
  const cancel = root.querySelector('[data-frontera-stop]');
  const live = new AbortController();
  let ended = false;
  let deadline;
  let deadlineTimer;
  let progressTimer;
  let connectStarted = false;
  let startManagedViewer;
  let viewer;
  let authorized = false;
  const unconfirmed = 'This browser closed the connection. We couldn’t confirm that it ended on the computer.';

  async function post(action, signal, keepalive = false) {
    const response = await fetch(endpoint, {
      method: 'POST',
      credentials: 'same-origin',
      mode: 'same-origin',
      redirect: 'error',
      cache: 'no-store',
      referrerPolicy: 'no-referrer',
      headers: { 'Content-Type': 'application/json', 'X-Portal-CSRF': csrf },
      body: JSON.stringify({ action, handle }),
      signal,
      keepalive,
    });
    if (!response.ok || !/^application\/json(?:\s*;|$)/i.test(response.headers.get('Content-Type') ?? '')) {
      throw new Error('Connection unavailable.');
    }
    const data = await response.json();
    if (!exact(data, ['ok', 'result']) || data.ok !== true) throw new Error('Connection unavailable.');
    return data.result;
  }

  async function end(reason) {
    if (ended) return;
    ended = true;
    clearTimeout(progressTimer);
    clearTimeout(deadlineTimer);
    live.abort();
    try {
      if (reason !== 'viewer') viewer?.stop();
    } catch {
      // Still end the broker attempt if viewer teardown reports an error.
    }
    cancel.hidden = true;
    status.textContent = connectStarted ? 'Closing the connection.' : reason === 'failure'
      ? 'The remote viewer couldn’t load. Return to Your devices to try again.'
      : 'Connection cancelled. Return to Your devices to try again.';

    const stop = new AbortController();
    const stopTimer = setTimeout(() => stop.abort(), stopTimeout);
    try {
      const result = await post('wfh_stop', stop.signal, true);
      if (!connectStarted) return; // No Connect was sent for this unused handle.
      if (!exact(result, ['state'])) throw new Error('Stop unavailable.');
      switch (result.state) {
        case 'cancelled':
        case 'stopped':
          status.textContent = reason === 'failure' ? 'The connection couldn’t start.' : 'Connection cancelled.';
          break;
        case 'stop_confirmed':
          status.textContent = reason === 'failure' ? 'The session ended after a connection check failed.' : 'Session ended.';
          break;
        default:
          status.textContent = unconfirmed;
      }
    } catch {
      if (connectStarted) status.textContent = unconfirmed;
    } finally {
      clearTimeout(stopTimer);
    }
  }

  function renewDeadline(lifetime = progressLifetime) {
    deadline = performance.now() + lifetime;
    clearTimeout(deadlineTimer);
    deadlineTimer = setTimeout(() => void end('failure'), lifetime);
  }

  function checkDeadline() {
    if (ended || performance.now() >= deadline) throw new Error('Connection expired.');
  }

  async function progress() {
    const readAt = performance.now();
    try {
      checkDeadline();
      const result = await post('wfh_progress', live.signal);
      checkDeadline();
      if (!exact(result, ['state']) || !['pending', 'authorized'].includes(result.state)
        || (authorized && result.state !== 'authorized')) {
        throw new Error('Connection unavailable.');
      }
      renewDeadline();
      if (result.state === 'authorized' && !authorized) {
        authorized = true;
        status.textContent = 'Opening the remote viewer.';
        const grant = await post('wfh_viewer', live.signal);
        checkDeadline();
        if (!exact(grant, ['state', 'session', 'viewer_key']) || grant.state !== 'authorized'
          || !credential(grant.session, 16) || !credential(grant.viewer_key, 32)) {
          throw new Error('Viewer unavailable.');
        }
        viewer = startManagedViewer({ session: grant.session, viewer_key: grant.viewer_key }, computerName,
          () => void end('viewer'));
        if (typeof viewer?.stop !== 'function') throw new Error('Viewer unavailable.');
        if (ended) {
          viewer.stop();
          return;
        }
        status.textContent = 'The remote viewer is open.';
        cancel.textContent = 'Stop session';
      }
      progressTimer = setTimeout(progress, Math.max(0, readAt + progressInterval - performance.now()));
    } catch {
      void end('failure');
    }
  }

  async function connect() {
    renewDeadline(viewerLoadTimeout);
    status.textContent = 'Loading the remote viewer.';
    try {
      ({ startManagedViewer } = await import('/frontera/managed.js'));
      checkDeadline();
      if (typeof startManagedViewer !== 'function') throw new Error('Viewer unavailable.');
      renewDeadline();
      connectStarted = true;
      const result = await post('wfh_connect', live.signal);
      checkDeadline();
      if (!exact(result, ['state']) || result.state !== 'pending') throw new Error('Connection unavailable.');
      status.textContent = 'Waiting for the computer.';
      renewDeadline();
      progressTimer = setTimeout(progress, progressInterval);
    } catch {
      void end('failure');
    }
  }

  cancel.hidden = false;
  cancel.addEventListener('click', () => void end('requested'));
  window.addEventListener('pagehide', () => void end('leaving'), { once: true });
  window.addEventListener('pageshow', event => {
    if (event.persisted && ended && connectStarted && status.textContent === 'Closing the connection.') status.textContent = unconfirmed;
  });
  document.addEventListener('visibilitychange', () => {
    if (!ended && performance.now() >= deadline) void end('failure');
  });
  void connect();
}

const connection = document.querySelector('[data-frontera-handle]');
if (connection) runConnection(connection);
