"""Offline smoke test. Run with Python Playwright and a Vite build directory."""
from pathlib import Path
from urllib.parse import urlsplit
import sys
from playwright.sync_api import sync_playwright

build = Path(sys.argv[1])
site = 'http://localhost:5173'
signs = 'Aries Taurus Gemini Cancer Leo Virgo Libra Scorpio Sagittarius Capricorn Aquarius Pisces'.split()
planets = 'Sun Moon Mars Mercury Jupiter Venus Saturn Rahu Ketu'.split()
birth = dict(date_of_birth='1975-02-07', time_of_birth='12:30', place_of_birth='Chennai',
             country='India', latitude=13, longitude=80, timezone='Asia/Kolkata')
questions = [dict(code='Q1', label='Marriage Delay'), dict(code='Q2', label='Marriage and Family Harmony')]
videos = [dict(youtube_video_id='abcdefghij'+str(i), title=c+str(i), category=c,
               embed_status='CLIENT_REPORTED') for i, c in enumerate(['PIANO','CLASSICAL','MOVIE','MOVIE'])]
videos[0].update(movie_name='Film', composer='Composer')
picks = [dict(position=i+1, raga_number=n, raga_name_en='Raaga '+str(n), raga_name_ta='ராகம்', videos=videos if n == 1 else [videos[0], dict(videos[0],category='CLASSICAL'), dict(videos[0],youtube_video_id='abcdefghij4')])
         for i,n in enumerate([1,2,1])]
# Shared IDs keep all badges. A later piano mapping outranks an earlier movie mapping.
concern_picks = [dict(picks[0], videos=[dict(videos[0], category='OTHER', youtube_video_id='abcdefghij6')] + videos),
                 dict(picks[1], videos=picks[1]['videos'] + [
                     dict(videos[1], category='INSTRUMENTAL', youtube_video_id='abcdefghij5'),
                     dict(videos[3], category='PIANO')]), picks[2]]
requests = []
submitted_dates = []
customer = False
asc = 0


def chart():
    period = dict(start_date='2024-01-01', end_date='2030-01-01')
    return dict(lagna=dict(sign=signs[asc], name_en='Mesham' if asc == 0 else signs[asc], name_ta='மேஷம்' if asc == 0 else 'லக்னம்'),
                current_dasha=dict(lord='sun', lord_label='Sun', **period),
                current_bhukti=dict(lord='moon', lord_label='Moon', **period),
                planetary_positions=[dict(planet=n.lower(), label=n, sign=signs[i//2],
                                          sign_number=i//2+1, house=(i//2-asc)%12+1) for i,n in enumerate(planets)],
                context='f'*64, recommendations=picks)


counts = dict(PIANO=1, CLASSICAL=1, MOVIE=0)
listing = dict(raga_numbers=[1,2,1], raga_count=2, video_ids=['abcdefghij0'], video_count=1,
               categories=counts, origin='CACHE', by_raga={'1': counts, '2': counts})
lookup = dict(lagna_code='mesham', dasha_lord='mars', bhukti_lord='moon', dasha_house=1, bhukti_house=1)
record = dict(id=42, access_source='PUBLIC_MUSIC', status='SUCCESS', action_type='DASHA_BHUKTI',
              recommended_ragas=[1,2,1], retrieval=listing, result=dict(found=True, input=lookup, recommendations=picks))
reference = dict(listing, source='Serial #123', rule_id=17, rule_matches=True, matches=True, missing=[], unexpected=[])


def intercept(route):
    url = urlsplit(route.request.url)
    path = url.path
    if path.startswith('/api/') or path == '/location/autocomplete':
        requests.append(path)
        if path == '/api/music/personalized/horoscope' and route.request.method == 'POST':
            payload = route.request.post_data_json
            submitted_dates.append(payload['date_of_birth'])
            for key in ('latitude', 'longitude', 'timezone', 'place_of_birth'):
                assert payload[key] == birth[key]
        question = route.request.post_data_json.get('question_code') if path.endswith('/question') and route.request.method == 'POST' else None
        result = {
            '/location/autocomplete': [dict(birth,place_name='Chennai')],
            '/api/music/personalized/questions': dict(registered=customer, profile=birth if customer else None,
                                                       guest_session='test',questions=questions),
            '/api/music/personalized/horoscope': chart(),
            '/api/music/personalized/question': dict(recommendations=concern_picks if question == 'Q1' else picks),
            '/api/admin/raga-recommendations/history': dict(data=dict(items=[dict(id=1, access_source='PUBLIC_MUSIC',
                retrievals=dict(total=3, last_ist='2026-12-24 15:32:00'))])),
            '/api/admin/raga-recommendations/recommendation-history': dict(data=dict(items=[record])),
            '/api/admin/raga-recommendations/recommendation-history/42': dict(data=record),
            '/api/admin/raga-recommendations/recommendation-history/42/validate': dict(data=dict(
                lookup=lookup, actual=reference, original=reference, chart_matches=True, master_changed=True,
                current=dict(reference, matches=False, missing=['abcdefghij1']))),
            '/api/admin/auth/me': dict(user=dict(is_admin=True)),
            '/api/admin/raga-recommendations/horoscope': dict(data=chart())
        }.get(path, dict(data={}))
        return route.fulfill(json=result, headers={'Access-Control-Allow-Origin':'*','Access-Control-Allow-Headers':'*'})
    if url.hostname == 'localhost':
        f = build / (path[1:] if path.startswith(('/assets/', '/fonts/music/')) else 'index.html')
        if f.is_file():
            return route.fulfill(path=f)
    if url.hostname == 'i.ytimg.com':
        return route.fulfill(content_type='image/svg+xml', body='<svg xmlns="http://www.w3.org/2000/svg" width="320" height="180"><rect width="320" height="180" fill="#e4c783"/></svg>')
    if url.hostname == 'www.youtube.com' and path == '/iframe_api':
        requests.append(path)
        return route.fulfill(content_type='application/javascript',body="""
            window.live = 0
            window.YT = {PlayerState:{ENDED:0, PLAYING:1, PAUSED:2}, Player: class {
                constructor(frame, options) {
                    window.live++
                    window.events = options.events
                    window.ids = [new URL(frame.src).pathname.split('/').pop()]
                    options.events.onReady()
                    this.playVideo()
                }
                loadVideoById(id) { window.ids.push(id); this.playVideo() }
                playVideo() { window.events.onStateChange({data:1}) }
                pauseVideo() { window.events.onStateChange({data:2}) }
                destroy() { window.live-- }
            }}
            window.onYouTubeIframeAPIReady()
        """)
    if url.hostname == 'www.youtube-nocookie.com':
        return route.fulfill(content_type='text/html',body='<p>Mock player</p>')
    route.abort()


def fill(admin=False):
    if admin:
        page.locator('input[type=date]').fill(birth['date_of_birth'])
    else:
        page.locator('#rr-dob').fill('07/02/1975')
    page.locator('input[type=time]').fill(birth['time_of_birth'])
    place = page.locator('.place-autocomplete input')
    place.click()
    place.fill('Chennai')
    page.locator('.place-autocomplete__option').first.click()


def cells():
    return page.locator('.south-chart-cell').all_text_contents()


def check_grid(order):
    ids = page.locator('.rr-cards article img').evaluate_all("imgs => imgs.map(img => img.src.split('/').at(-2))")
    assert ids == ['abcdefghij' + str(i) for i in order], ids
    assert len(set(ids)) == len(ids) == page.locator('.rr-cards article').count()
    return ids


def check_queue(order):
    expected = check_grid(order)
    page.get_by_text('Play All', exact=True).click()
    page.locator('.rr-playlist iframe').wait_for()
    for i in range(len(expected)):
        page.wait_for_function('n => window.ids.length === n', arg=i+1)
        assert page.evaluate('ids') == expected[:i+1]
        page.evaluate('events.onStateChange({data:0})')
    page.locator('.rr-playlist').wait_for(state='detached')


with sync_playwright() as pw:
    browser = pw.chromium.launch()
    page = browser.new_page(reduced_motion='reduce', timezone_id='America/Los_Angeles', locale='en-US')
    page.set_default_timeout(5000)
    page.on('pageerror', lambda e: print('Browser error',e))
    page.route('**/*', intercept)
    # All external traffic, including the YouTube player script, is intercepted.
    page.clock.set_fixed_time('2026-12-24T12:00:00Z')
    page.goto(site+'/home')
    page.locator('.music-announcement').wait_for()
    for selector in ('.music-banner', '.music-announcement'):
        copy = page.locator(selector).inner_text()
        assert 'ஜாதகமும் ராகமும்' in copy and 'Horoscope & Raaga' in copy
        assert 'Explore personalized raagas for peace, positivity and well-being, inspired by your horoscope.' in copy
        assert '100% Free · No Login Required' in copy
    for width in (320,375,768,1280):
        page.set_viewport_size(dict(width=width,height=900))
        page.evaluate('document.fonts.ready')
        assert page.evaluate("""['.music-banner','.music-announcement','.music-banner-title','.music-announcement-title']
            .map(s => document.querySelector(s)).every(el => el.scrollWidth <= el.clientWidth + 1)"""), width
        if len(sys.argv) > 2 and width in (375,1280):
            page.locator('.music-announcement').screenshot(path=Path(sys.argv[2])/f'popup-{width}.png')
    page.locator('.music-announcement-secondary').click()
    if len(sys.argv) > 2:
        page.locator('.music-banner').screenshot(path=Path(sys.argv[2])/'banner.png')
    page.locator('.music-banner-cta').click()
    page.wait_for_url('**/music')
    page.goto(site+'/music?rasi=mesham')
    fill()
    dob = page.locator('#rr-dob')
    preview = page.locator('#rr-dob-help')
    assert preview.inner_text() == 'Friday, 7th February 1975'
    assert page.locator('.rr-place input').get_attribute('placeholder') == 'Select place of birth'
    assert page.locator('#rr-place-help').inner_text() == 'Not listed? Select the nearest main city.'
    for invalid in ('31/04/1975', '29/02/1975', '25/12/2026', '07/02/19'):
        dob.fill(invalid)
        page.locator('.rr-birth button.rr-action').click()
        assert dob.evaluate('input => !input.validity.valid') and preview.inner_text()
    assert not submitted_dates
    dob.fill('')
    assert dob.get_attribute('placeholder') == 'DD/MM/YYYY'
    dob.press_sequentially('29022000')
    assert dob.input_value() == '29/02/2000'
    picker = page.locator('.rr-calendar input')
    picker.click()
    page.keyboard.press('Escape')
    picker.fill('1975-02-07')
    assert dob.input_value() == '07/02/1975' and preview.inner_text() == 'Friday, 7th February 1975'
    for width in (320, 391, 412, 768, 1024, 1440):
        page.set_viewport_size(dict(width=width, height=900))
        assert dob.evaluate('input => input.scrollWidth <= input.clientWidth + 1'), width
        if width >= 1024:
            assert abs(preview.bounding_box()['y'] - page.locator('#rr-place-help').bounding_box()['y']) < 1
            assert page.evaluate("""new Set([...document.querySelectorAll('#rr-dob, .rr-birth input[type=time], .rr-place input, .rr-birth .rr-action')]
                .map(el => el.getBoundingClientRect().top)).size === 1""")
    page.locator('.rr-birth button.rr-action').click()
    page.wait_for_selector('.rr-cards')
    assert submitted_dates == ['1975-02-07']
    assert len(cells()) == 12 and page.locator('.south-chart button').count() == 9
    assert page.locator('.rr-picks li').all_text_contents() == ['Raaga 1', 'Raaga 2', 'Raaga 1']
    assert page.locator('.rr-cards article').count() == 5
    assert page.locator('.rr-cards select, iframe').count() == 0
    assert page.locator('.rr-cards img[loading=lazy]').count() == 5
    assert page.locator('.rr-cards article').first.locator('h4').count() == 2
    assert page.locator('.rr-cards article').first.locator('.rr-tags span').all_text_contents() == ['Piano', 'Piano', 'Classical Music']
    assert 'Film · Composer' in page.locator('.rr-cards article').first.inner_text()
    first = page.locator('.rr-switch').first
    assert first.locator('[aria-pressed=true]').text_content() == 'All 5'
    assert first.locator('button').all_text_contents() == ['All 5', 'Piano 2', 'Classical Music 2', 'Movie Songs 2']
    check_grid([0, 4, 1, 2, 3])
    assert 'Horoscope & Raaga' in page.title()
    assert 'Horoscope & Raaga' in page.locator('.rr-hero').inner_text()
    page.evaluate('document.fonts.ready')
    assert page.evaluate("""['Inter','Noto Sans Tamil'].every(name =>
        [...document.fonts].some(font => font.family.replaceAll('"','') === name && font.status === 'loaded'))""")
    for width, columns in [(320,1),(360,2),(375,2),(390,2),(412,2),(600,2),(768,3),(1024,4),(1440,4)]:
        page.set_viewport_size(dict(width=width,height=900))
        assert page.evaluate('window.devicePixelRatio === 1 && window.visualViewport.scale === 1')
        assert page.evaluate('document.documentElement.scrollWidth <= innerWidth'), width
        assert page.locator('.rr-cards').evaluate("el => getComputedStyle(el).gridTemplateColumns.split(' ').length") == columns
        assert page.evaluate("""[...document.querySelectorAll('.rr-cards article, .rr-switch, .rr-hero, .rr-cards h4')].every(e =>
            e.scrollWidth <= e.clientWidth + 1 && e.scrollHeight <= e.clientHeight + 1)"""), width
        if width in (375,1440) and len(sys.argv) > 2:
            page.locator('.rr-collection').evaluate("el => window.scrollBy({top:el.getBoundingClientRect().top - 100,behavior:'instant'})")
            page.wait_for_timeout(250)
            page.screenshot(path=Path(sys.argv[2])/f'grid-{width}.png')
    for name in ['Classical Music','Movie Songs','Piano']:
        first.get_by_text(name).click()
        assert page.locator('.rr-cards article').count() == 2
        if name == 'Movie Songs':
            assert page.locator('.rr-song').all_text_contents() == ['MOVIE2', 'MOVIE3']
    assert '/iframe_api' not in requests
    first.get_by_text('All').click()
    check_queue([0, 4, 1, 2, 3])
    first.get_by_text('Piano').click()
    for i in range(2):
        page.locator('.rr-cards article').nth(i).locator('.music-thumbnail').click()
        page.wait_for_selector('.rr-player iframe')
        assert page.locator('iframe').count() == 1
    assert requests.count('/iframe_api') == 1
    page.evaluate('window.events.onError({data:150})')
    page.get_by_text('Watch on YouTube').wait_for()
    assert page.locator('iframe').count() == 0
    first.get_by_text('Movie Songs').click()
    page.locator('.rr-mode-concern').click()
    for q in questions:
        page.locator('.rr-concern-card').get_by_text(q['label'], exact=True).click()
        page.locator('.rr-collection h3', has_text=q['label']).wait_for()
        if q['code'] == 'Q1':
            assert first.locator('[aria-pressed=true]').text_content() == 'All 7'
            assert first.locator('button').all_text_contents() == ['All 7', 'Piano 3', 'Classical Music 3', 'Movie Songs 2']
            check_queue([0, 4, 3, 1, 5, 2, 6])
            for name, order in [('Piano', [0, 4, 3]), ('Classical Music', [1, 0, 5]), ('Movie Songs', [2, 3])]:
                first.get_by_text(name).click()
                check_queue(order)
        else:
            assert first.locator('[aria-pressed=true]').text_content() == 'All 5'
            check_grid([0, 4, 1, 2, 3])
            first.get_by_text('Classical Music').click()
            check_grid([1, 0])
        assert page.locator('.rr-promo a').first.get_attribute('href').startswith('/login?mode=register')
    page.locator('.rr-mode-card').first.click()
    first.get_by_text('Movie Songs').click()
    assert requests.count('/api/music/personalized/horoscope') == 1
    assert requests.count('/api/music/personalized/question') == 2
    controls = page.locator('.rr-playlist')
    def press(label):
        controls.get_by_role('button', name=label, exact=True).click()

    for width in (1280, 375):
        page.set_viewport_size(dict(width=width, height=850))
        page.get_by_text('Play All', exact=True).first.click()
        controls.get_by_text('Now Playing · Movie Songs · 1 of 2').wait_for()
        assert 'MOVIE2' in controls.inner_text() and 'Raaga 1' in controls.inner_text()
        assert page.evaluate('document.documentElement.scrollWidth <= innerWidth && live === 1')
        assert controls.locator('iframe').get_attribute('allowfullscreen') is not None
        press('Pause')
        press('Play')
        page.evaluate('events.onStateChange({data:0})')
        controls.get_by_text('MOVIE3').wait_for()
        assert page.evaluate('ids') == ['abcdefghij2','abcdefghij3']
        assert page.locator('.is-playing .rr-song').inner_text() == 'MOVIE3'
        press('Previous')
        press('Next')
        page.evaluate('events.onAutoplayBlocked()')
        press('Continue Playing')
        press('Pause')
        press('Play')
        page.evaluate('events.onStateChange({data:0})')
        controls.wait_for(state='detached')
        assert page.evaluate('live === 0')

    play_all = page.get_by_text('Play All', exact=True)
    play_all.first.click()
    controls.locator('iframe').wait_for()
    page.locator('.rr-mode-concern').click()
    controls.wait_for(state='detached')
    first.get_by_text('Classical Music').click()
    play_all.last.click()
    controls.get_by_text('Now Playing · Classical Music · 1 of 2').wait_for()
    controls.locator('iframe').wait_for()
    assert page.evaluate('live === 1')
    assert 'Raaga 1' in controls.inner_text() and 'Raaga 2' not in controls.inner_text()
    page.evaluate('events.onError({data:101})')
    controls.get_by_text('PIANO0').wait_for()
    assert 'Raaga 2' in controls.inner_text() and 'Raaga 1' not in controls.inner_text()
    page.evaluate('events.onError({data:100})')
    controls.wait_for(state='detached')
    assert page.evaluate('ids') == ['abcdefghij1','abcdefghij0']
    play_all.last.click()
    press('Stop Playlist')
    play_all.last.click()
    controls.locator('iframe').wait_for()
    page.locator('.rr-concern-card').first.click()
    page.locator('.rr-cards').get_by_text('MOVIE3').wait_for()
    assert page.evaluate('live === 0')
    play_all.last.click()
    controls.locator('iframe').wait_for()
    page.locator('.rr-cards').first.locator('.music-thumbnail').first.click()
    controls.wait_for(state='detached')
    page.wait_for_selector('.rr-player iframe')
    page.locator('.rr-cards').last.locator('.music-thumbnail').first.click()
    assert requests.count('/api/music/personalized/horoscope') == 1
    assert requests.count('/api/music/personalized/question') == 3
    page.locator('.rr-cards').last.locator('iframe').wait_for()
    assert page.locator('iframe').count() == 1
    assert page.locator('iframe').first.get_attribute('src').startswith('https://www.youtube-nocookie.com/embed/')
    for width in (320,375,390,412,768,1024,1440):
        page.set_viewport_size(dict(width=width,height=900))
        assert page.evaluate('document.documentElement.scrollWidth <= innerWidth'), width
        assert page.evaluate("""[...document.querySelectorAll('.rr-panel input,.rr-panel select,.south-chart-cell')].every(e =>
          e.getBoundingClientRect().right <= innerWidth && e.getBoundingClientRect().left >= 0 && e.scrollHeight <= e.clientHeight+2)"""), width
    page.locator('.south-chart button').first.click()
    assert 'Sun' in page.locator('.south-chart-info').inner_text()
    for asc in range(12):
        page.locator('input[type=time]').fill('12:%02d' % (19+asc))
        page.locator('.rr-birth button.rr-action').click()
        page.wait_for_selector('.south-chart')
        assert page.locator('.south-chart-cell.is-lagna .south-chart-house').get_attribute('title') == signs[asc]
        assert [s[:3] for s in cells()] == 'Pis Ari Tau Gem Aqu Can Cap Leo Sag Sco Lib Vir'.split()
    public = cells()
    customer = True
    page.goto(site+'/music')
    page.wait_for_selector('.rr-birth button:enabled')
    assert dob.input_value() == '07/02/1975'
    assert preview.inner_text() == 'Friday, 7th February 1975'
    page.locator('.rr-birth button.rr-action').click()
    page.locator('.rr-promo a').first.wait_for()
    assert page.locator('.rr-promo a').count() == 4
    assert page.locator('a[href*=register]').count() == 0
    page.evaluate("localStorage.setItem('admin_auth_token','test')")
    page.goto(site+'/admin/raga-recommendations')
    page.get_by_text('Birth Details',exact=True).first.click()
    fill(admin=True)
    assert page.locator('.place-autocomplete input').get_attribute('placeholder') == 'Select exact birth address'
    page.get_by_text('Calculate Horoscope',exact=True).click()
    page.wait_for_selector('.south-chart')
    assert public == cells()
    page.get_by_role('tab', name='History', exact=True).click()
    page.get_by_text('2026-12-24 15:32:00', exact=True).wait_for()
    page.get_by_role('tab', name='Recommendation History').click()
    page.get_by_role('button', name='View', exact=True).click()
    page.get_by_role('button', name='Validate Recommendation').click()
    page.get_by_text('Master data has changed since retrieval.').wait_for()
    page.get_by_text('Mismatch', exact=True).wait_for()
    assert 'abcdefghij1' in page.locator('.raga-audit-retest-compare').inner_text()
    assert requests.count('/api/admin/raga-recommendations/horoscope') == 1
    page = browser.new_page(is_mobile=True, has_touch=True, locale='de-DE', viewport=dict(width=375, height=812))
    page.set_default_timeout(5000)
    page.route('**/*', intercept)
    page.goto(site+'/music')
    page.wait_for_selector('#rr-dob:enabled')
    assert page.locator('#rr-dob').input_value() == '07/02/1975'
    assert page.locator('#rr-dob-help').inner_text() == 'Friday, 7th February 1975'
    page.locator('.rr-birth button.rr-action').tap()
    mobile_play = page.get_by_text('Play All', exact=True)
    mobile_play.tap()
    page.get_by_text('Now Playing · All · 1 of 5').wait_for()
    page.locator('.rr-controls').get_by_text('Pause', exact=True).wait_for()
    assert 'playsinline=1' in page.locator('iframe').get_attribute('src')
    page.evaluate('events.onStateChange({data:0})')
    page.get_by_text('Now Playing · All · 2 of 5').wait_for()
    page.evaluate('events.onError({data:150})')
    page.get_by_text('Now Playing · All · 3 of 5').wait_for()
    page.get_by_text('Previous', exact=True).tap()
    page.wait_for_function('ids.length === 4')
    assert page.evaluate('ids') == ['abcdefghij0', 'abcdefghij4', 'abcdefghij1', 'abcdefghij0']
    page.evaluate("window.dispatchEvent(new PageTransitionEvent('pagehide'))")
    page.wait_for_function('live === 0')
    mobile_play.tap()
    page.wait_for_function('live === 1')
    page.locator('input[type=time]').fill('10:45')
    page.wait_for_function('live === 0')
    print('Passed offline public flow, desktop and mobile playlists, responsive widths, 12 Lagnams and Admin chart comparison')
    assert set(submitted_dates) == {'1975-02-07'}
    browser.close()
