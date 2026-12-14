// Nach Neuaufbau auch den Tastaturfokus zur betroffenen Person zurückbringen.
if (/^#platz-\d+$/.test(location.hash)) {
  window.addEventListener('pageshow', () => {
    const row = document.getElementById(location.hash.slice(1));
    if (row) {
      row.focus({preventScroll: true});
      row.scrollIntoView({block: 'nearest'});
    }
  });
}

// Der Server entscheidet. Bei einem Verbindungsabbruch nicht blind wiederholen.
document.addEventListener('submit', async (event) => {
  const form = event.target;
  if (!form.matches('[data-anwesenheit]') || !window.fetch) return;
  event.preventDefault();
  const row = form.closest('.kursplatz');
  if (row.ariaBusy === 'true') return;
  const status = row.querySelector('[role=status]');
  row.ariaBusy = 'true';
  status.textContent = 'Wird gespeichert …';
  const controller = new AbortController();
  const timer = setTimeout(() => controller.abort(), 12000);
  try {
    const reply = await fetch(form.action, {
      method: 'POST', body: new FormData(form), signal: controller.signal,
      headers: {Accept: 'application/json'}, redirect: 'error'
    });
    if (!reply.ok || !(await reply.json()).ok) throw new Error();
    const url = new URL(location.href);
    url.hash = row.id;
    history.replaceState(null, '', url);
    location.reload();
  } catch {
    const link = document.createElement('a');
    link.href = '#' + row.id;
    link.textContent = 'Status prüfen';
    link.onclick = (click) => {
      click.preventDefault();
      history.replaceState(null, '', link.href);
      location.reload();
    };
    status.replaceChildren('Bestätigung fehlt. ', link);
    row.ariaBusy = 'false';
  } finally {
    clearTimeout(timer);
  }
});
