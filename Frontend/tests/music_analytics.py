"""Offline Playwright exercise of the production build on both admin pages."""
from pathlib import Path
from urllib.parse import parse_qs, urlsplit
from playwright.sync_api import sync_playwright

site = 'http://localhost:5173'
build = Path('dist')
today = '2026-12-24'
queries = []
errors = []


def intercept(route):
    url = urlsplit(route.request.url)
    if url.path.startswith('/api/'):
        result = {'data': None, 'recipients': {'data': [], 'total': 0}}
        if url.path.endswith('/auth/me'):
            result = dict(user=dict(is_admin=True))
        if url.path.endswith('/website-traffic'):
            result = {'data': {'today': today, 'from': today, 'to': today, 'page_views': 0,
                               'summary': dict(today=0, yesterday=0, last7=0, last30=0),
                               'registrations': 0, 'daily': [], 'timeline': [], 'hourly': [], 'pages': [], 'devices': []}}
        if url.path.endswith('/recommendation-analytics'):
            query = parse_qs(url.query)
            queries.append(query)
            empty = query['period'] == ['yesterday']
            result = {'data': {
                'from': query.get('from', ['2026-12-18'])[0], 'to': query.get('to', [today])[0],
                'retrievals': 0 if empty else 12, 'videos': 0 if empty else 20,
                'unknown_videos': 0 if empty else 2, 'unknown_origins': 0,
                'unique_horoscopes': 0 if empty else 4, 'ragas': 0 if empty else 21, 'unique_ragas': 0 if empty else 6,
                'current_period': 0 if empty else 8, 'life_concern': 0 if empty else 4,
                'ranking': [] if empty else [dict(number=i, times=7-i, name='Dheerasankarabharanam',
                                                  horoscopes=min(4, 7-i)) for i in range(1, 7)],
                'concerns': [] if empty else [dict(code='Q1', label='திருமணம் தாமதமாகிறதா அல்லது நல்ல வரன் அமையவில்லையா?', times=4)],
                'daily': {} if empty else {today: dict(retrievals=12, new=4, cache=4, concerns=4)}
            }}
        return route.fulfill(json=result, headers={'Access-Control-Allow-Origin': '*', 'Access-Control-Allow-Headers': '*'})
    if url.hostname == 'localhost':
        file = build / (url.path[1:] if url.path.startswith('/assets/') else 'index.html')
        if file.is_file():
            return route.fulfill(path=file)
    route.abort()


with sync_playwright() as pw:
    browser = pw.chromium.launch()
    page = browser.new_page(timezone_id='America/Los_Angeles')
    page.set_default_timeout(5000)
    page.on('pageerror', lambda e: errors.append(str(e)))
    page.route('**/*', intercept)
    page.add_init_script("""localStorage.setItem('admin_auth_token','test');
        localStorage.setItem('admin_auth_user', JSON.stringify({is_admin:true}))""")
    page.clock.set_fixed_time('2026-12-24T12:00:00Z')
    for path in ['/admin', '/admin/website-analytics']:
        page.goto(site + path)
        panel = page.locator('.music-analytics')
        panel.locator('.ma-metrics').wait_for()
        assert panel.count() == 1 and queries[-1]['period'] == ['last7']
        if path == '/admin':
            assert page.locator('.admin-statistics-chart-row + .music-analytics').count() == 1
        assert '20' in panel.inner_text() and '10 of 12' in panel.inner_text()
        assert '66.7%' in panel.inner_text() and '33.3%' in panel.inner_text()
        assert panel.locator('tbody tr').count() == 5
        panel.get_by_text('View All (6)').click()
        assert panel.locator('tbody tr').count() == 6
        for width in [1440, 1024, 768, 375, 320]:
            page.set_viewport_size(dict(width=width, height=900))
            assert panel.evaluate('el => el.scrollWidth <= el.clientWidth + 1 && el.getBoundingClientRect().right <= innerWidth + 1'), (path, width)
            assert panel.evaluate("el => getComputedStyle(el.querySelector('h2')).fontSize === '16px'")
        select = panel.get_by_label('Music analytics period')
        select.select_option('yesterday')
        panel.get_by_text('No recommendations in this period.').wait_for()
        select.select_option('custom')
        panel.get_by_label('From').fill('2026-12-23')
        panel.get_by_label('To', exact=True).fill(today)
        panel.get_by_text('Apply', exact=True).click()
        panel.locator('.ma-metrics').wait_for()
        assert queries[-1] == {'period': ['custom'], 'from': ['2026-12-23'], 'to': [today]}
        assert panel.locator('.ma-plot button').count() == 2
    assert not errors, errors
    browser.close()
    print('Music analytics passed on dashboard and website analytics at five viewport widths.')

