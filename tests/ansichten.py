"""Lokale Browserprüfung mit synthetischen Konten, optional mit Screenshots."""
import json
import math
import os
from pathlib import Path
import subprocess
import sys
import tempfile
from playwright.sync_api import sync_playwright

ziel = Path(sys.argv[1]) if len(sys.argv) > 1 else None
if ziel:
    ziel.mkdir(exist_ok=True, parents=True)
fehler = []
chrom = os.environ.get('CHROMIUM', '/usr/bin/chromium')


def foto(page, name, breiten=(1440, 390)):
    for w in breiten:
        page.set_viewport_size(dict(width=w, height=950 if w > 1000 else 844))
        page.evaluate('document.fonts.ready')
        page.wait_for_timeout(270)
        assert page.evaluate('document.documentElement.scrollWidth') == w, (name, w)
        if ziel:
            page.screenshot(path=ziel / f'{name}-{w}.png')


def anmelden(context, rolle):
    context.route('**/*', lambda r: r.continue_() if r.request.url.startswith(base + '/') else r.abort())
    page = context.new_page()
    page.set_default_timeout(6500)
    page.on('pageerror', lambda e: fehler.append(str(e)))
    if rolle == 'player':
        page.goto(base + '/portal/?w=demo&t=' + token)
        assert page.locator('.pt-platz').is_visible()
    else:
        page.goto(base + '/login.php')
        if rolle == 'manager':
            foto(page, 'login')
        page.fill('#email', ('chef' if rolle == 'manager' else 'pro') + '@example.invalid')
        page.fill('#passwort', pw)
        page.press('#passwort', 'Enter')
        page.wait_for_load_state('networkidle')
        assert page.locator('.tp-manager' if rolle == 'manager' else '.tp-fairway').is_visible()
    return page


def ablauf(page):
    page.set_viewport_size(dict(width=390, height=844))
    url = base + '/app/?datum=' + tag
    page.goto(url)
    assert page.locator('.tp-start').bounding_box()['y'] < 730
    page.locator('.tp-akte').press('Enter')
    page.wait_for_url('**/app/kunde.php?*')
    page.go_back()
    page.wait_for_selector('.tp-filter')
    page.evaluate('window.scrollTo(0,250)')
    auswahl = page.locator('.tp-filter select[name=trainer]')
    vorher = auswahl.bounding_box()['y']
    auswahl.select_option(str(pro))
    page.wait_for_url('**/app/?*trainer=' + str(pro) + '*')
    page.wait_for_timeout(360)
    assert abs(auswahl.bounding_box()['y'] - vorher) < 30
    assert page.locator('[name=datum]').first.input_value() == tag
    page.locator('.tp-weiter').first.press('Enter')
    page.wait_for_url('**/app/buchung.php?id=' + str(nr))
    foto(page, 'termin', (390,))
    page.locator('[data-modal-auf=modal-umbuchen]').press('Enter')
    page.locator('#u-zeit').fill('11:00')
    page.locator('#modal-umbuchen [type=submit]').press('Enter')
    page.get_by_text('Termin verschoben.', exact=False).first.wait_for()
    page.reload()
    assert page.locator('#u-zeit').input_value() == '11:00'
    page.locator('#ziel').fill('Kurze Putts sicher lochen')
    page.locator('[value=aufgabe]').click()
    page.locator('[value=teilen]').wait_for()
    page.locator('#uebung').evaluate('el => el.scrollIntoView({block:"center"})')
    foto(page, 'uebung', (390,))
    page.locator('[value=teilen]').click()
    page.get_by_text('Im Spielerbereich freigegeben').first.wait_for()
    page.goto(url)
    page.locator('.tp-termin .tp-person a').last.click()
    page.locator('form[data-anwesenheit] button').first.click()
    page.get_by_text('Anwesend ·', exact=False).first.wait_for()
    page.goto(url)
    page.locator('.tp-mobil button').click()
    page.wait_for_timeout(350)
    assert page.locator('.seitenleiste').bounding_box()['x'] >= -1
    page.keyboard.press('Escape')
    page.goto(base + '/app/buchung.php?id=neu')
    foto(page, 'neuer-termin', (390,))
    page.goto(base + '/app/kalender.php?datum=' + tag)
    assert page.locator('.termin[href*="event.php"]').count() == 1
    assert page.locator('.termin[data-verschiebbar]').count() == 1
    foto(page, 'kalender')
    page.goto(base + '/app/onboarding.php?schritt=9')
    page.wait_for_selector('.tp-pruefung')
    foto(page, 'einrichtung', (1440, 320, 390))
    page.goto(base + '/app/wetter.php?datum=' + tag)
    page.locator('select[name=ort]').select_option(label='Golfclub Lindenhof')
    page.get_by_text('Vorschau anzeigen').click()
    page.wait_for_selector('button:has-text("Auswahl bestätigen")')
    foto(page, 'wetter')
    page.goto(base + '/app/?datum=' + tag)
    page.emulate_media(color_scheme='dark')
    page.reload()
    foto(page, 'tag-dunkel', (390,))
    print('Kundenakte, Filterposition, Umbuchung, Übung, Check-in und Mobilmenü geprüft')


prozess = subprocess.Popen(['php', '-d', 'log_errors=1', 'tests/fixtures/ansichten.php'],
                           stdin=subprocess.PIPE, stdout=subprocess.PIPE, text=True)
try:
    base, pw, token, nr, tag, pro = json.loads(prozess.stdout.readline())
    with sync_playwright() as pw_run:
        browser = pw_run.chromium.launch(executable_path=chrom)
        for rolle in ('manager', 'pro', 'player'):
            c = browser.new_context(viewport=dict(width=1440, height=950), locale='de-DE', timezone_id='Europe/Berlin')
            page = anmelden(c, rolle)
            foto(page, rolle)
            for w in (320, 390, 430, 768, 844, 1280, 1440):
                page.set_viewport_size(dict(width=w, height=390 if w == 844 else 860))
                page.wait_for_timeout(120)
                assert page.evaluate('document.documentElement.scrollWidth') == w, (rolle, w)
            print(rolle, '320, 390, 430, 768, 844 quer, 1280, 1440')
            if rolle == 'pro':
                ablauf(page)
            if rolle == 'player':
                page.goto(base + '/portal/?ansicht=training')
                assert page.locator('.pt-ergebnis').count()
                foto(page, 'training', (390,))
            c.close()
        browser.close()
        with tempfile.TemporaryDirectory() as profil:
            d = Path(profil, 'Default')
            d.mkdir()
            z = math.log(2, 1.2)
            (d / 'Preferences').write_text(json.dumps({'partition': {'default_zoom_level': {'x': z}}}))
            c = pw_run.chromium.launch_persistent_context(profil, executable_path=chrom,
                    viewport=dict(width=1280, height=844), locale='de-DE')
            page = anmelden(c, 'pro')
            assert page.evaluate('[innerWidth,devicePixelRatio,document.documentElement.scrollWidth]') == [640, 2, 640]
            if ziel:
                page.screenshot(path=ziel / 'pro-zoom200.png')
            print('200 % Zoom bestätigt')
            c.close()
    assert not fehler, fehler
finally:
    prozess.communicate('\n')
    assert prozess.returncode == 0, 'PHP-Fehler im Browserlauf'
