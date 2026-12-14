(() => {
  const feld = document.getElementById('v-datei');
  if (!feld) return;
  const meldung = document.createElement('p');
  meldung.setAttribute('role', 'alert');
  meldung.className = 'klein';
  feld.closest('.feld').append(meldung);
  const pruefen = () => {
    const datei = feld.files[0];
    const fehler = !datei ? '' : datei.size > 200 * 1024 * 1024
      ? 'Das Video ist größer als 200 MB. Bitte verkleinern oder eine andere Aufnahme wählen.'
      : !['video/mp4','video/quicktime','video/webm'].includes(datei.type)
        ? 'Bitte MP4, MOV oder WebM auswählen.' : '';
    meldung.textContent = fehler;
    return !fehler;
  };
  let bereit = true;
  feld.addEventListener('change', () => {
    bereit = false;
    if (!pruefen()) return;
    const datei = feld.files[0];
    if (!datei) { bereit = true; return; }
    const test = document.createElement('video');
    const url = URL.createObjectURL(datei);
    meldung.textContent = 'Wiedergabe wird geprüft …';
    test.preload = 'metadata';
    const fertig = ok => {
      clearTimeout(timer);
      test.onloadedmetadata = test.onerror = null;
      URL.revokeObjectURL(url);
      if (feld.files[0] !== datei) return;
      bereit = ok;
      meldung.textContent = ok ? '' : 'Das Video ist hier nicht abspielbar. Bitte eine andere Datei wählen. Die Eingaben bleiben erhalten.';
    };
    const timer = setTimeout(() => fertig(false), 15000);
    test.onloadedmetadata = () => fertig(test.videoWidth > 0 && test.videoHeight > 0);
    test.onerror = () => fertig(false);
    test.src = url;
  });
  feld.form.addEventListener('submit', event => { if (!bereit || !pruefen()) event.preventDefault(); });
})();
