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
  feld.addEventListener('change', pruefen);
  feld.form.addEventListener('submit', event => { if (!pruefen()) event.preventDefault(); });
})();
