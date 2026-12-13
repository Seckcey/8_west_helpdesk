(() => {
  'use strict';
  const account = document.getElementById('desktop-remembered-status');
  if (account) requestAnimationFrame(() => requestAnimationFrame(() => {
    account.textContent = account.dataset.message;
  }));
  document.getElementById('desktop-remembered-close')?.addEventListener('click', () => {
    document.getElementById('desktop-remembered-notice').remove();
    document.getElementById('portal-content').focus();
  });
  const root = document.getElementById('desktop-handoff');
  if (!root) return;
  const status = document.getElementById('desktop-handoff-status');
  const deadline = Date.now() + 300000;
  // The Windows Companion's portal URL carries its pairing proof in the fragment, which no server or
  // log sees. Only a handoff that sends it receives the 30-day Companion sign-in.
  const proof = /^#companion=([a-f0-9]{64})$/.exec(location.hash);
  const request = proof ? {handoff: root.dataset.handoff, companion_proof: proof[1]} : {handoff: root.dataset.handoff};
  // Keep the proof only in this page's memory: drop it from the address and history at once, so the
  // reload after sign-in and any later navigation never carry it.
  if (location.hash.startsWith('#companion=')) history.replaceState(history.state, '', location.pathname + location.search);
  let stopped = false;
  const retryUntil = deadline - 60000;
  let nextResume = proof && root.dataset.resume === '1' ? Date.now() : null;
  window.addEventListener('pagehide', () => { stopped = true; }, {once: true});
  async function poll() {
    if (stopped) return;
    if (Date.now() > deadline) { status.textContent = 'Connection expired. Reconnect from the Westy icon in your system tray or menu bar.'; return; }
    if (Date.now() >= retryUntil) nextResume = null;
    const resume = nextResume !== null && Date.now() >= nextResume;
    if (resume) {
      nextResume = null;
      status.textContent = 'Signing you in…';
    }
    try {
      const response = await fetch('/portal/desktop.php', {method: 'POST', credentials: 'same-origin', cache: 'no-store',
        headers: {'Content-Type': 'application/json', 'X-Portal-CSRF': root.dataset.csrf},
        body: JSON.stringify(resume ? {...request, resume: true} : request), signal: AbortSignal.timeout(resume ? 25000 : 8000)});
      const result = await response.json();
      if (stopped) return;
      if (!response.ok || result.ok !== true) throw new Error('unavailable');
      if (result.ready === true && (!resume || result.resume === 'done')) { stopped = true; location.reload(); return; }
      if (resume && result.resume === 'reconnect') {
        stopped = true;
        status.textContent = 'Westy needs to reconnect. Choose Reconnect Westy.';
        return;
      }
      if (resume && result.resume === 'no' && result.kept === false) {
        const notice = document.getElementById('desktop-handoff-notice');
        notice.hidden = false;
        notice.textContent = "This computer's saved sign-in has ended. Sign in again to continue.";
      }
      if (resume && result.resume === 'later') nextResume = Date.now() + 15000;
      status.textContent = nextResume === null ? 'Waiting for sign-in to finish.' : "Westy can't check your sign-in right now. Trying again.";
    } catch { status.textContent = 'Connection interrupted. Checking again; your computer work has not been retried.'; }
    if (!stopped) setTimeout(poll, nextResume === null ? 1500 : Math.max(0, Math.min(1500, nextResume - Date.now())));
  }
  poll();
})();
