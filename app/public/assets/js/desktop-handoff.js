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
  const signin = document.getElementById('desktop-handoff-signin');
  const escape = document.getElementById('desktop-handoff-escape');
  const notice = document.getElementById('desktop-handoff-notice');
  const initial = root.dataset.expiresIn;
  let deadline = Date.now() + (/^\d{1,4}$/.test(initial) && Number(initial) <= 1500 ? Number(initial) : 300) * 1000;
  const retrying = "Westy can't check your sign-in right now. Trying again.";
  // The Windows Companion's portal URL carries its pairing proof in the fragment, which no server or
  // log sees. Only a handoff that sends it receives the 30-day Companion sign-in.
  const proof = /^#companion=([a-f0-9]{64})$/.exec(location.hash);
  const request = proof ? {handoff: root.dataset.handoff, companion_proof: proof[1]} : {handoff: root.dataset.handoff};
  // Keep the proof only in this page's memory: drop it from the address and history at once, so the
  // reload after sign-in and any later navigation never carry it.
  if (location.hash.startsWith('#companion=')) history.replaceState(history.state, '', location.pathname + location.search);
  let stopped = false;
  const retryUntil = Date.now() + 900000;
  let checking = !!proof && root.dataset.resume === '1' && !!signin;
  let nextResume = Date.now();
  function ordinary(message) {
    checking = false;
    if (signin) signin.hidden = false;
    if (escape) escape.hidden = true;
    if (message) {
      notice.hidden = false;
      notice.textContent = message;
    }
    status.textContent = 'Waiting for sign-in to finish.';
  }
  function finish(message) {
    stopped = true;
    if (signin) signin.hidden = true;
    else root.querySelectorAll('.btn-primary, p:not([role])').forEach(el => { el.hidden = true; });
    if (escape) escape.hidden = true;
    if (notice) notice.hidden = true;
    status.textContent = message;
  }
  function expired() {
    if (Date.now() < deadline) return false;
    finish('Connection expired. Reconnect from the Westy icon in your system tray or menu bar.');
    return true;
  }
  if (signin) {
    signin.hidden = checking;
    signin.removeAttribute('data-wait');
    if (!checking) ordinary();
    else {
      escape.addEventListener('click', () => ordinary());
      setTimeout(() => { if (!stopped && checking && !expired()) escape.hidden = false; }, 20000);
      setTimeout(() => {
        if (!stopped && checking && !expired()) ordinary("Westy still can't check your saved sign-in. Sign in to continue.");
      }, 900000);
    }
  }
  window.addEventListener('pagehide', () => { stopped = true; }, {once: true});
  async function poll() {
    if (stopped || expired()) return;
    const resume = checking && Date.now() < retryUntil && Date.now() >= nextResume;
    const timeout = Math.max(0, Math.min(resume ? 25000 : 8000, deadline - Date.now()));
    try {
      const response = await fetch('/portal/desktop.php', {method: 'POST', credentials: 'same-origin', cache: 'no-store',
        headers: {'Content-Type': 'application/json', 'X-Portal-CSRF': root.dataset.csrf},
        body: JSON.stringify(resume ? {...request, resume: true} : request), signal: AbortSignal.timeout(timeout)});
      if (response.status !== 200) throw new Error('unavailable');
      const result = await response.json();
      if (stopped) return;
      if (result.ok !== true) throw new Error('unavailable');
      if (result.ready === true && (!resume || result.resume === 'done')) { stopped = true; location.reload(); return; }
      if (resume && result.resume === 'reconnect') {
        finish('Westy needs to reconnect. Choose Reconnect Westy.');
        return;
      }
      if (Number.isInteger(result.expires_in) && result.expires_in >= 0) {
        deadline = Date.now() + result.expires_in * 1000;
        if (expired()) return;
      } else if (checking && result.expires_in !== undefined) ordinary();
      if (resume && checking) {
        if ((result.resume === 'later' && result.wait === 15) ||
            (result.resume === 'no' && result.kept === true && result.wait === 60)) {
          nextResume = Date.now() + result.wait * 1000;
        } else if (result.resume === 'no' && result.kept === false) {
          ordinary("This computer's saved sign-in has ended. Sign in again to continue.");
        } else if (result.resume === 'no' && result.kept === true) {
          ordinary("Westy couldn't use this computer's saved sign-in. Sign in to continue.");
        } else ordinary();
      }
      const message = checking ? retrying : 'Waiting for sign-in to finish.';
      if (status.textContent !== message) status.textContent = message;
    } catch {
      if (stopped || expired()) return;
      if (checking) {
        // Ordinary approval polls must not push the next restore farther out.
        if (resume) nextResume = Date.now() + 15000;
        if (status.textContent !== retrying) status.textContent = retrying;
      } else status.textContent = 'Connection interrupted. Checking again; your computer work has not been retried.';
    }
    if (!stopped) setTimeout(poll, Math.max(0, Math.min(1500, deadline - Date.now(), checking ? nextResume - Date.now() : Infinity)));
  }
  poll();
})();
