// End-to-end tests of the MileageBundle inside a real Kimai (see tests/e2e/README.md).
const { chromium } = require('playwright');
const path = require('path');
const placesMap = require('./places-map');

const BASE = process.env.KIMAI_URL || 'http://127.0.0.1:8001';
const SHOTS = process.env.SHOTS || path.join(__dirname, 'screenshots');
const PASSWORDS = { admin: 'Admin12345!', hans: 'Hans12345!', tina: 'Tina12345!' };

let failures = 0;
// GitHub shows these lines on the page of the run, which is readable without signing in; the log is not
const annotate = (text) => process.env.GITHUB_ACTIONS && console.log('::error title=End-to-end::' + text.replace(/\r?\n/g, '%0A'));
const check = (ok, message) => {
  console.log((ok ? '  ✓ ' : '  ✗ ') + message);
  if (!ok) { failures++; annotate(message); }
};
const section = (title) => console.log('\n' + title);

async function login(browser, user, options = {}) {
  const page = await browser.newPage({ viewport: { width: 1400, height: 1000 }, locale: 'de-DE', timezoneId: 'Europe/Berlin', ...options });
  page.on('pageerror', (e) => check(false, 'JS error: ' + e.message));
  page.on('response', (r) => { if (r.status() >= 500) check(false, 'HTTP ' + r.status() + ' ' + r.url()); });
  await page.goto(BASE + '/de/login');
  await page.fill('#username', user);
  await page.fill('#password', PASSWORDS[user]);
  await Promise.all([page.waitForNavigation(), page.click('button[type=submit]')]);
  return page;
}
const submit = (page, selector) => Promise.all([page.waitForNavigation(), page.click(selector)]);
// "…" menu of a table row (Kimai table_actions); immediate actions (data-kpu-post) reload the page
const rowAction = async (page, rowText, item) => {
  const row = page.locator('tbody tr', { hasText: rowText }).first();
  await row.locator('td.actions [data-bs-toggle="dropdown"]').first().click();
  return row.locator('.dropdown-menu .dropdown-item', { hasText: item }).first();
};
const confirmModal = (page) => Promise.all([page.waitForNavigation(), page.click('.modal.show .question-confirm')]);
const texts = async (page, selector) => (await page.locator(selector).allInnerTexts()).map((s) => s.replace(/\s+/g, ' ').trim());
const api = (user, url, options = {}) => fetch(BASE + url, { ...options, headers: { Authorization: `Bearer e2e-token-${user}-0123456789`, 'Content-Type': 'application/json', ...(options.headers || {}) } });

async function authorization(browser, ids, created) {
  section('Authorization');
  const expectations = [
    ['tina', '/de/mileage/?user=' + created.user, 200],
    ['tina', '/de/mileage/?user=1', 403],
    ['tina', '/de/mileage/trip/create?user=' + created.user, 403],
    ['hans', '/de/mileage/2026/8', 200],
    ['hans', '/de/mileage/?user=1', 403],
    ['hans', '/de/mileage/?user=999', 403],
    ['hans', `/de/mileage/logbook/${ids.vehicle}/2026`, 403],
    ['hans', `/de/mileage/rentals/${ids.rental}`, 403],
    ['hans', `/de/mileage/attachments/${ids.attachment}`, 403],
    ['hans', `/de/mileage/trip/${ids.trip}/edit`, 403],
    ['hans', '/de/mileage/team', 403],
  ];
  let page = null;
  let current = null;
  for (const [user, url, expected] of expectations) {
    if (current !== user) { if (page) await page.close(); page = await login(browser, user); current = user; }
    const res = await page.goto(BASE + url);
    check(res.status() === expected, `${user} ${url} → ${res.status()} (expected ${expected})`);
  }

  return page;
}

// hans' July is closed in the seed: what a rental tells about it stays as it is
async function closedRentals(browser) {
  section('Rentals of closed months');
  const page = await login(browser, 'hans');
  await page.goto(BASE + '/de/mileage/rentals/2026');
  const rentals = await page.locator('tbody a[href*="/mileage/rentals/"]:not([href*="/edit"]):not([href*="/delete"])').evaluateAll((links) => links.map((a) => [a.textContent.trim(), a.getAttribute('href')]));
  const urls = Object.fromEntries(rentals.filter(([name]) => name.endsWith(' Rent')));

  for (const [name, expected] of [['Closed Rent', 403], ['Linked Rent', 403], ['Open Rent', 200]]) {
    for (const action of ['edit', 'delete']) {
      const status = action === 'edit' ? 200 : expected;
      const res = await page.goto(BASE + `${urls[name]}/${action}`);
      check(res.status() === status, `${name}: ${action} → ${res.status()} (expected ${status})`);
    }
    await page.goto(BASE + urls[name]);
    const buttons = await page.locator(`a[href$="${urls[name]}/delete"]`).count();
    check((buttons > 0) === (expected === 200), `${name}: delete offered only in open months (${buttons})`);
  }

  await page.goto(BASE + `${urls['Closed Rent']}/edit`);
  check(await page.isDisabled('#rental_form_rentalCosts') && await page.isDisabled('#rental_form_endDate'), 'costs and period of a closed rental are fixed');
  await page.fill('#rental_form_comment', 'Vertrag im Ordner');
  await submit(page, 'form[name=rental_form] [type=submit]');
  check((await page.locator('body').innerText()).includes('Vertrag im Ordner'), 'its comment can be changed');

  await page.goto(BASE + `${urls['Open Rent']}/edit`);
  await page.fill('#rental_form_startDate', '10.07.2026');
  await page.fill('#rental_form_endDate', '12.07.2026');
  await page.click('form[name=rental_form] [type=submit]');
  await page.waitForSelector('.invalid-feedback');
  check((await page.locator('form[name=rental_form]').innerText()).includes('Dieser Monat ist abgeschlossen'), 'moving a rental into a closed month is a form error');
  await page.close();
}

// The dialog's way out sets the vehicle to inactive, once
async function retireVehicle(page, url) {
  check((await page.request.post(url, { form: { _token: 'wrong' } })).status() === 403, 'retire needs the token');
  // seeded as inactive
  await page.locator('tbody tr', { hasText: 'Closed Car' }).click();
  await page.check('#vehicle_form_active');
  await submit(page, '#remote_form_modal.show [type=submit]');
  const state = () => page.locator('tbody tr', { hasText: 'Closed Car' }).innerText();
  check((await state()).includes('Ja'), 'vehicle is active again');

  await (await rowAction(page, 'Closed Car', 'Löschen')).click();
  await submit(page, '#remote_form_modal.show [type=submit]');
  check((await state()).includes('Nein'), 'retired vehicle is inactive');
  await (await rowAction(page, 'Closed Car', 'Löschen')).click();
  await page.waitForSelector('#remote_form_modal.show');
  check(await page.locator('#remote_form_modal [type=submit]').count() === 0, 'nothing left to retire');
}

// A vehicle of a closed month stays: deleting it would clear it from those trips, for everybody
async function closedVehicles(browser) {
  section('Vehicles of closed months');
  for (const user of ['hans', 'admin']) {
    const page = await login(browser, user);
    const list = BASE + '/de/mileage/vehicles' + (user === 'hans' ? '' : '?user=2');
    await page.goto(list);
    await (await rowAction(page, 'Closed Car', 'Löschen')).click();
    await page.waitForSelector('#remote_form_modal.show');
    check((await page.locator('#remote_form_modal').innerText()).includes('inaktiv'), `${user}: dialog names the way out`);
    const { url, token } = await page.locator('#remote_form_modal form').evaluate((f) => ({ url: f.action, token: f.elements._token?.value }));
    const post = await page.request.post(url.replace('/retire', '/delete'), { form: { _token: token } });
    check(post.status() === 403, `${user}: delete → ${post.status()} (expected 403)`);
    await page.goto(list);
    check((await texts(page, 'tbody tr')).some((r) => r.startsWith('Closed Car')), `${user}: vehicle still there`);
    if (user === 'hans') { await retireVehicle(page, url); }
    await page.close();
  }
  const page = await login(browser, 'hans');
  await page.goto(BASE + '/de/mileage/vehicles');
  await (await rowAction(page, 'Open Car', 'Löschen')).click();
  await submit(page, '#remote_form_modal.show [type=submit]');
  check(!(await texts(page, 'tbody tr')).some((r) => r.startsWith('Open Car')), 'vehicle of open months can be deleted');
  await page.goto(BASE + '/de/mileage/history');
  check((await texts(page, 'tbody tr')).some((r) => /Open Car.*→\s*–/s.test(r)), 'its trip has an entry in the history');
  await page.close();
}

// Amounts of closed months come from vehicles and places, too: hans may not change them, the admin may, with an entry in the history
async function closedAmounts(browser) {
  section('Amounts of closed months');
  const refused = 'Das würde Beträge abgeschlossener Monate ändern';
  const page = await login(browser, 'hans');
  const dialog = page.locator('#remote_form_modal.show');
  await page.goto(BASE + '/de/mileage/vehicles');
  await page.locator('tbody tr', { hasText: 'Closed Car' }).click();
  await page.check('#vehicle_form_businessAsset');
  await dialog.locator('[type=submit]').click();
  await dialog.getByText(refused).waitFor();
  check(true, 'business asset refused in the dialog');
  await page.screenshot({ path: SHOTS + '/closed-amounts.png' });
  await page.uncheck('#vehicle_form_businessAsset');
  await page.fill('#vehicle_form_holder', 'Hans');
  await submit(page, '#remote_form_modal.show [type=submit]');

  const home = (await (await api('hans', '/api/mileage/places')).json()).find((place) => place.type === 'home');
  const patch = (user, data) => api(user, `/api/mileage/places/${home.id}`, { method: 'PATCH', body: JSON.stringify(data) });
  check((await patch('hans', { radius: home.radius + 50 })).status === 403, 'API: radius of the home → 403');
  check((await patch('hans', { name: home.name })).ok, 'API: saving without a change is fine');
  await page.goto(BASE + '/de/mileage/places');
  await (await rowAction(page, 'Zuhause', 'Löschen')).click();
  await submit(page, '#remote_form_modal.show [type=submit]');
  check((await page.locator('body').innerText()).includes(refused) && (await texts(page, 'tbody tr')).some((r) => r.startsWith('Zuhause')), 'home cannot be deleted');

  const placed = await (await api('hans', '/api/mileage/places', { method: 'POST', body: JSON.stringify({ name: 'Lager', type: 'other', latitude: 52.4, longitude: 13.2 }) })).json();
  const typed = await api('hans', `/api/mileage/places/${placed.id}`, { method: 'PATCH', body: JSON.stringify({ type: 'customer' }) });
  check(typed.ok && (await remove('hans', placed)) === 204, `another place can change its type (${typed.status})`);
  const trip = await (await api('hans', '/api/mileage/trips', { method: 'POST', body: JSON.stringify({ date: '2026-10-15', distanceKm: 3, purpose: 'private', destination: 'Lager' }) })).json();
  const moved = await api('hans', `/api/mileage/trips/${trip.id}`, { method: 'PATCH', body: JSON.stringify({ purpose: 'business' }) });
  check(moved.ok && (await api('hans', `/api/mileage/trips/${trip.id}`, { method: 'DELETE' })).ok, `a trip of an open month can change its type (${moved.status})`);

  check((await patch('admin', { radius: home.radius + 50 })).ok, 'API: with the permission it can');
  await page.goto(BASE + '/de/mileage/history');
  const entry = (await texts(page, 'tbody tr')).find((r) => r.includes('Ort Zuhause')) ?? '';
  check(entry.includes('Gesperrt') && entry.includes('Radius') && entry.includes(String(home.radius + 50)), `the history says so (${entry})`);
  await page.screenshot({ path: SHOTS + '/closed-history.png' });
  await patch('admin', { radius: home.radius });
  await page.close();
}

const remove = async (user, place) => (await api(user, `/api/mileage/places/${place.id}`, { method: 'DELETE' })).status;

async function movedHome(browser) {
  section('Moved');
  const create = (data) => api('hans', '/api/mileage/places', { method: 'POST', body: JSON.stringify({ name: 'Neues Zuhause', type: 'home', latitude: 53.5, longitude: 10, ...data }) });
  check([(await create({})).status, (await create({ validFrom: '2026-08-31' })).status].join() === '403,403', 'API: a new home may not count for the closed August');
  const old = (await (await api('hans', '/api/mileage/places')).json()).find((p) => p.type === 'home');
  const end = (validTo) => api('hans', `/api/mileage/places/${old.id}`, { method: 'PATCH', body: JSON.stringify({ validTo }) });
  check((await end('2026-08-31')).ok, 'API: the old home may end after the closed August');
  const home = await (await create({ validFrom: '2026-10-01' })).json();
  const page = await login(browser, 'hans');
  await page.goto(BASE + `/de/mileage/places/${home.id}/edit`);
  await page.screenshot({ path: SHOTS + '/place-period.png' });
  await page.locator('form[name="place_form"] [type=submit]').first().click();
  await page.waitForURL(/places(\?|$)/);
  check((await page.content()).includes('kein anderer Ort als Zuhause'), 'saving points out that no home is known in September');
  await page.goto(BASE + '/de/mileage/places');
  check((await texts(page, 'tbody tr')).some((r) => r.startsWith('Neues Zuhause') && r.includes('01.10.2026')), 'the list shows the period');
  check((await remove('hans', home)) === 204, 'it can be deleted: no closed month has it');
  check((await end(null)).ok, 'the old home counts on');

  const [{ user }] = await (await api('hans', '/api/mileage/trips?year=2026')).json();
  const former = await (await api('admin', `/api/mileage/places?user=${user}`, { method: 'POST', body: JSON.stringify({ name: 'Altes Zuhause', type: 'home', latitude: 53.5, longitude: 10, validTo: '2025-12-31' }) })).json();
  await page.goto(BASE + '/de/mileage/history');
  const entry = (await texts(page, 'tbody tr')).find((r) => r.includes('Ort Altes Zuhause')) ?? '';
  check(entry.includes('Gesperrt') && entry.includes('Gilt bis') && entry.includes('31.12.2025'), `with the permission for closed months, too; the history says so (${entry})`);
  check([await remove('hans', former), await remove('admin', former)].join() === '403,204', 'then deleting needs the permission');
  await page.close();
}

async function newYearRental(browser) {
  section('Rental over New Year');
  const page = await login(browser, 'tina');
  for (const year of [2025, 2026]) {
    await page.goto(BASE + `/de/mileage/tax/${year}`);
    const text = await page.locator('body').innerText();
    check(/Mietwagen über Silvester[^\n]*\s+-50,00/.test(text) && text.includes('Ein Mietvorgang geht über Silvester'), `${year}: half of the costs, with the difference and a note`);
  }
  await page.screenshot({ path: SHOTS + '/new-year-rental.png', fullPage: true });
  await page.goto(BASE + '/de/mileage/overview?daterange=01.12.2025+-+31.12.2025');
  check((await page.locator('body').innerText()).includes('50,00'), 'overview of December: half of the costs');
  await page.close();
}

async function closedMonths(browser) {
  await newYearRental(browser);
  await movedHome(browser);
  await closedRentals(browser);
  await closedVehicles(browser);
  await closedAmounts(browser);
}

// Only admins get the note on a new version, and nothing is fetched once the setting is off
async function updateHint(browser) {
  section('Note on a new version');
  const page = await login(browser, 'admin');
  let requests = 0;
  const answer = { format: 1, projects: { 'kimai-anfahrten': { version: '99.0.0', date: '2026-12-22', url: 'https://example.com/release' } } };
  await page.route('https://shrippen.github.io/**', (route) => { requests++; return route.fulfill({ json: answer, headers: { 'Access-Control-Allow-Origin': '*' } }); });
  const forget = () => page.evaluate(() => localStorage.clear());
  const hint = page.locator('[data-kpu-update="kimai-anfahrten"]');
  await page.goto(BASE + '/de/mileage/');
  await hint.waitFor({ state: 'visible', timeout: 5000 });
  check(requests === 1 && (await hint.innerText()).includes('99.0.0'), 'admin sees the new version');
  await page.screenshot({ path: SHOTS + '/update-hint.png' });
  await page.goto(BASE + '/de/admin/system-config/');
  const setting = page.locator('form', { has: page.locator('input[value="mileage.update_check"]') }); // HolidayBundle has the same label
  await setting.getByLabel('Nach Updates suchen').uncheck();
  await Promise.all([page.waitForNavigation(), setting.locator('[type=submit]').first().click()]);
  await forget();
  await page.goto(BASE + '/de/mileage/', { waitUntil: 'networkidle' });
  check(requests === 1 && await hint.count() === 0, 'setting off: no note, no request');
  await page.close();
  const user = await login(browser, 'hans');
  await user.goto(BASE + '/de/mileage/');
  check(await user.locator('[data-kpu-update]').count() === 0, 'no note for users without the right "plugins"');
  await user.close();
}

// The year before beside the year: the same numbers as in its own report
async function yearComparison(browser) {
  section('Comparison with the year before');
  const page = await login(browser, 'hans');
  const report = async (year) => { await page.goto(`${BASE}/de/mileage/tax/${year}`); return page.locator('#mileage-comparison'); };
  check(await (await report(2026)).count() === 0, 'no comparison without trips in the year before');
  const post = (date, purpose, distanceKm) => api('hans', '/api/mileage/trips', { method: 'POST', body: JSON.stringify({ date, purpose, distanceKm, vehicle: 'own_car', start: 'Wohnung', destination: 'Kunde' }) });
  const ids = [];
  for (const trip of [['2025-02-03', 'commute', 30], ['2025-03-04', 'business', 200], ['2025-10-07', 'business', 120]]) { ids.push((await (await post(...trip)).json()).id); }
  const { total } = await (await api('hans', '/api/mileage/tax/2025')).json();
  const card = await report(2026);
  const row = (await card.locator('tr.fw-bold td').allInnerTexts()).map((text) => text.replace(/[^\d,-]/g, ''));
  check(row[2] === total.toFixed(2).replace('.', ','), `year before is the total of its report (${row[2]})`);
  await page.waitForFunction(() => window.Chart && Chart.getChart('mileage-year-chart'), null, { timeout: 5000 });
  const chart = await page.evaluate(() => { const { data, options, legend } = Chart.getChart('mileage-year-chart'); return [legend.legendItems.map((item) => item.text), data.datasets[0].data[2], options.scales.y.title.text]; });
  check(JSON.stringify(chart) === '[["2025","2026"],200,"km"]', 'chart with legend and axis title');
  await page.goto(BASE + '/de_CH/mileage/tax/2026');
  check(await page.waitForFunction(() => window.Chart && Chart.getChart('mileage-year-chart'), null, { timeout: 5000 }).then(() => true, () => false), 'chart in a regional language (de_CH)');
  await page.goto(BASE + '/de/mileage/tax/2027');
  check(await page.locator('#mileage-comparison').count() === 0, 'no comparison for a year to come');
  await report(2026);
  await page.locator('#mileage-comparison canvas').hover({ position: { x: 300, y: 120 } });
  await page.screenshot({ path: SHOTS + '/year-comparison.png', fullPage: true });
  await page.goto(`${BASE}/de/mileage/tax/2026?format=print`);
  check(await page.locator('#mileage-comparison').count() === 0, 'not in print');
  await page.close();
  for (const id of ids) { await api('hans', `/api/mileage/trips/${id}`, { method: 'DELETE' }); }
}

// Two trips of one week: the tax report counts one
async function familyTrips(browser) {
  section('Trips home to the family');
  const ids = [];
  for (const date of ['2026-10-09', '2026-10-11']) {
    ids.push((await (await api('hans', '/api/mileage/trips', { method: 'POST', body: JSON.stringify({ date, purpose: 'family', vehicle: 'own_car', distanceKm: 300, roundTrip: true, start: 'Zweitwohnung', destination: 'Familie' }) })).json()).id);
  }
  ids.push((await (await api('hans', '/api/mileage/trips', { method: 'POST', body: JSON.stringify({ date: '2026-10-19', purpose: 'family_back', vehicle: 'own_car', distanceKm: 300, start: 'Familie', destination: 'Zweitwohnung' }) })).json()).id);
  const { family } = await (await api('hans', '/api/mileage/tax/2026')).json();
  check([family.trips, family.weeks, family.amount].join() === '2,1,114', 'one trip a week counts, a way back does not');
  const page = await login(browser, 'hans');
  await page.goto(BASE + '/de/mileage/tax/2026');
  const card = await page.locator('.card', { hasText: 'Entfernungspauschale Familienheimfahrten' }).innerText();
  check(card.includes('114,00') && card.includes('nicht gezählt: '), 'tax report shows them and the day that does not count');
  await page.screenshot({ path: SHOTS + '/family-trips.png', fullPage: true });
  await page.goto(BASE + '/de/mileage/2026/10');
  check((await texts(page, 'tbody tr')).filter((row) => row.includes('Familienheimfahrt') && row.includes('600')).length === 2, 'trips listed there and back');
  check((await page.locator('.kpu-kpis').innerText()).replace(/\s+/g, ' ').includes('Familienheimfahrt 1.500 km'), 'km of both ways together');
  await page.close();
  for (const id of ids) { await api('hans', `/api/mileage/trips/${id}`, { method: 'DELETE' }); }
}

// A flight to work counted until 0.11.0: the report of that year says by how much it was too high
async function taxCorrections(browser) {
  section('Corrections of the tax report');
  const { id } = await (await api('hans', '/api/mileage/trips', { method: 'POST', body: JSON.stringify({ date: '2024-03-04', purpose: 'commute', vehicle: 'other', distanceKm: 500, start: 'Wohnung', destination: 'Büro' }) })).json();
  const { commute, corrections } = await (await api('hans', '/api/mileage/tax/2024')).json();
  check(commute.amount === 0 && corrections.flight === 188.4, 'no allowance for it, the API names the difference');
  const page = await login(browser, 'hans');
  await page.goto(BASE + '/de/mileage/tax/2024');
  check((await page.locator('#mileage-corrections').innerText()).includes('-188,40'), 'the report names it, too');
  await page.screenshot({ path: SHOTS + '/tax-corrections.png', fullPage: true });
  await page.goto(BASE + '/de/mileage/tax/2024?format=print');
  check(await page.locator('#mileage-corrections').count() === 1, 'also in print');
  await page.close();
  await api('hans', `/api/mileage/trips/${id}`, { method: 'DELETE' });
}

async function providedMeals(browser) {
  section('Provided meals');
  const report = BASE + '/de/mileage/tax/2026';
  const url = report + '?profile=employee';
  await api('hans', '/api/mileage/trips', { method: 'POST', body: JSON.stringify({ date: '2026-11-10', distanceKm: 80, destination: 'Kunde Fern', departure: '08:00', arrival: '17:15' }) });
  const page = await login(browser, 'hans');
  await page.goto(url);
  await page.locator('details:has(#mileage-meals) summary').click();
  const row = page.locator('#mileage-meals tbody tr', { hasText: 'Kunde Fern' });
  check((await row.innerText()).includes('14,00'), 'a day away gives 14 €');
  await row.getByLabel('Frühstück').check();
  await page.screenshot({ path: SHOTS + '/meals.png', fullPage: true });
  await page.getByRole('button', { name: 'Mahlzeiten speichern' }).click();
  await page.getByText('Gestellte Mahlzeiten gespeichert.').first().waitFor();
  check(await row.isVisible() && (await row.innerText()).includes('8,40') && await row.getByLabel('Frühstück').isChecked(), 'breakfast cuts it to 8.40 €');
  check((await page.locator('.card', { has: page.locator('#mileage-meals') }).innerText()).includes('5,60'), 'the cut is shown');

  // July of hans is closed
  const token = await page.locator('#mileage-meals-form [name=_token]').inputValue();
  const closed = await page.request.post(report + '/meals', { form: { _token: token, days: '2026-07-10', 'meals[2026-07-10][]': 'lunch' }, maxRedirects: 0 });
  check(closed.status() === 403, 'closed month → 403');

  await page.goto(url + '&format=print');
  check((await row.innerText()).includes('Frühstück') && await page.locator('#mileage-meals input').count() === 0, 'print names the meal');
  await page.goto(report + '?profile=self_employed');
  check((await page.locator('#mileage-meals').textContent()).includes('14,00') && await page.locator('#mileage-meals input').count() === 0, 'no cut for the self-employed');
  await page.close();
}

// seed.php: "Büro" and "Zuhause" of an earlier import, the trip to the latter in a closed month
async function duplicatePlaces(browser) {
  section('Duplicate places of earlier imports');
  const users = await (await api('admin', '/api/users')).json();
  const id = users.find((user) => user.username === 'hans').id;
  const source = [{ name: 'mileage_dawarich_url', value: 'http://127.0.0.1:8002' }, { name: 'mileage_dawarich_api_key', value: 'test-key' }];
  check((await api('admin', `/api/users/${id}/preferences`, { method: 'PATCH', body: JSON.stringify(source) })).ok, 'hans has a Dawarich now');
  const page = await login(browser, 'hans');
  await page.goto(BASE + '/de/mileage/places');
  await submit(page, '.pa-desktop [data-kpu-post*="places/import"]');
  await page.locator('.kpu-toast').waitFor();
  const shown = (await texts(page, '.kpu-toast')).join();
  check(shown.includes('Ein doppelter Ort zusammengeführt.') && shown.includes('Ein Ort bleibt doppelt'), `result names both (${shown})`);
  const names = (await texts(page, 'tbody tr td:first-child')).map((name) => name.split(' ')[0]);
  check(names.filter((name) => name === 'Büro').length === 1 && names.filter((name) => name === 'Zuhause').length === 2, `one pair merged, one left (${names})`);
  await page.goto(BASE + '/de/mileage/history');
  check((await texts(page, '.mileage-changes')).some((change) => /Ort am Ziel: Büro \(#\d+\) → Büro \(#\d+\)/.test(change)), 'the trip has an entry in its history');
  await page.screenshot({ path: SHOTS + '/duplicate-places.png' });
  await page.close();
}

async function addressSearch(browser) {
  section('Address search for places');
  const page = await login(browser, 'admin');
  await page.goto(BASE + '/de/mileage/places');
  await page.click('.pa-desktop .action-create, .pa-desktop .modal-ajax-form');
  const dialog = page.locator('#remote_form_modal.show');
  const field = dialog.getByLabel('Adresse suchen', { exact: true });
  await field.fill('Nirgendwo');
  await field.press('Enter');
  await dialog.getByText('Nichts gefunden.').waitFor();
  check(await dialog.isVisible(), 'Enter searches and does not save');

  await field.fill('hardenberg');
  await dialog.getByRole('button', { name: 'Suchen', exact: true }).click();
  await dialog.getByRole('button', { name: 'Hardenbergstraße 32, 10623 Berlin' }).click();
  check(await dialog.locator('[name$="[latitude]"]').inputValue() === '52.500000' && await dialog.locator('[name$="[name]"]').inputValue() === 'Hardenbergstraße 32, 10623 Berlin', 'a hit fills address and coordinates');

  await dialog.getByRole('button', { name: 'Adresse des gewählten Kunden suchen' }).click();
  await dialog.getByText('Wähle zuerst unten einen Kunden.').waitFor();
  await dialog.locator('[name$="[customer]"]').evaluate((select) => {
    const option = [...select.options].find((o) => o.text.includes('ACME'));
    select.tomselect ? select.tomselect.setValue(option.value) : (select.value = option.value);
  });
  await dialog.getByRole('button', { name: 'Adresse des gewählten Kunden suchen' }).click();
  await dialog.getByRole('button', { name: 'Kundenweg 1, 14467 Potsdam' }).waitFor();
  await page.screenshot({ path: SHOTS + '/address-search.png' });
  await dialog.getByRole('button', { name: 'Kundenweg 1, 14467 Potsdam' }).click();
  await dialog.locator('[name$="[name]"]').fill('ACME');
  await submit(page, '#remote_form_modal.show [type=submit]');
  check((await texts(page, 'tbody tr')).some((t) => t.startsWith('ACME') && t.includes('Kundenweg 1, 14467 Potsdam')), 'place saved with the address of the customer');

  await page.goto(BASE + '/de/mileage/places/create');
  await page.getByLabel('Adresse suchen', { exact: true }).fill('hardenberg');
  await page.getByRole('button', { name: 'Suchen', exact: true }).click();
  await page.getByRole('button', { name: 'Hardenbergstraße 32, 10623 Berlin' }).waitFor();
  check(true, 'search works in the form as a page of its own, too');

  // hans has no Dawarich: no search in the dialog; and customers are not his to see
  const hans = await login(browser, 'hans');
  await hans.goto(BASE + '/de/mileage/places/create');
  check(await hans.locator('[data-mileage-search]').count() === 0, 'no search without a source');
  check((await hans.request.get(BASE + '/de/mileage/places/search?customer=1')).status() === 403, 'customer address needs the right to see customers');
  await hans.close();
  await page.close();
}

/** Steps with their own login and data. */
async function separateSteps(browser) {
  await closedMonths(browser);
  await placesMap(browser, { BASE, SHOTS, api, check, login, section, texts });
  await familyTrips(browser);
  await yearComparison(browser);
  await taxCorrections(browser);
  await updateHint(browser);
  await providedMeals(browser);
  await addressSearch(browser);
  await duplicatePlaces(browser);
}

(async () => {
  const browser = await chromium.launch();
  const ids = {};

  section('Smoke: every page renders');
  let page = await login(browser, 'admin');
  for (const url of ['/de/mileage/', '/de/mileage/2026/9', '/de/mileage/trip/create', '/de/mileage/trip/create?purpose=commute', '/de/mileage/commutes/2026/9',
    '/de/mileage/suggestions', '/de/mileage/places', '/de/mileage/vehicles', '/de/mileage/vehicles/create', '/de/mileage/rentals', '/de/mileage/rentals/create',
    '/de/mileage/months', '/de/mileage/history', '/de/mileage/overview', '/de/mileage/import', '/de/mileage/team', '/de/mileage/tax/2026',
    '/de/profile/admin/prefs', '/de/admin/system-config/', '/de/timesheet/']) {
    const r = await page.goto(BASE + url);
    check(r.status() === 200, `${url} → ${r.status()}`);
  }
  await page.goto(BASE + '/de/profile/admin/prefs');
  check((await page.locator('body').innerText()).split('für alle Jahre').length === 4, 'tax profile and both addresses say that they count for all years');

  section('Sidebar');
  await page.goto(BASE + '/de/mileage/');
  const sidebar = await texts(page, 'aside .navbar-nav > .nav-item > .nav-link, aside .navbar-nav > li > a');
  const timesIndex = sidebar.findIndex((t) => t.startsWith('Zeiterfassung'));
  check(timesIndex >= 0 && sidebar[timesIndex + 1]?.startsWith('Fahrten'), `own "Fahrten" section right after time tracking (${sidebar.slice(0, 5).join(' / ')})`);

  section('Dawarich: places and trip detection');
  await page.goto(BASE + '/de/mileage/places');
  await submit(page, '.pa-desktop [data-kpu-post*="places/import"]');
  check((await texts(page, 'tbody tr td:first-child')).join() === 'Zuhause aus Dawarich,Kunde Potsdam aus Dawarich,Büro aus Dawarich', 'Dawarich areas and places imported as places');
  await page.goto(BASE + '/de/mileage/suggestions');
  await page.click('.pa-desktop .action-search');
  await page.waitForSelector('#remote_form_modal.show #suggestion_detect_form_from');
  await page.fill('#suggestion_detect_form_from', '21.09.2026');
  await page.fill('#suggestion_detect_form_to', '22.09.2026');
  await submit(page, '#remote_form_modal button[type=submit]');
  check((await texts(page, '.kpu-result')).join().includes('6 neue Fahrten erkannt'), 'detection result shown');
  let rows = await texts(page, 'tbody tr');
  // per day 3 car trips; the lunch walk and the evening bike ride (Dawarich transport mode) are excluded
  check(rows.length === 6, `6 trips detected on two weekdays, walks and bike rides excluded (${rows.length})`);
  const modes = await texts(page, 'tbody tr td:nth-child(4) .small');
  check(modes.length === 6 && modes.every((m) => m === 'Auto'), `only car trips suggested (${modes.join(', ')})`);
  check(rows[0].includes('07:30') && rows[0].includes('Zuhause') && rows[0].includes('Büro'), 'home → office recognised with local time');
  check((await page.locator('tbody tr').first().locator('td:nth-child(5)').innerText()).includes('Arbeitsweg'), 'home ↔ office suggested as commute');
  check(rows[1].includes('ACME GmbH / Relaunch'), 'trip matched to timesheet project');
  await page.screenshot({ path: SHOTS + '/suggestions.png', fullPage: true });
  await Promise.all([page.waitForNavigation(), (await rowAction(page, '07:30', 'Übernehmen')).click()]);
  check((await page.locator('.kpu-toast').innerText()).includes('Eine Fahrt übernommen'), 'accepted with undo toast');
  await Promise.all([page.waitForURL(/\/trip\/\d+\/edit/), (await rowAction(page, '12:00', 'Übernehmen und bearbeiten')).click()]);
  check(await page.inputValue('#trip_form_departureAt_date') === '21.09.2026' && await page.inputValue('#trip_form_departureAt_time') === '12:00', 'edit form shows local departure time');
  check(await page.locator('#trip-map').count() === 1, 'map preview present');
  await page.goto(BASE + '/de/mileage/2026/9');
  rows = await texts(page, 'tbody tr');
  check(rows.some((r) => r.includes('Arbeitsweg') && r.includes('16 km')), 'accepted commute uses stored distance (8 km each way)');
  await page.screenshot({ path: SHOTS + '/trips.png', fullPage: true });

  section('Vehicles, rentals, receipts, logbook');
  await page.goto(BASE + '/de/mileage/vehicles/create');
  await page.fill('#vehicle_form_name', 'Golf');
  await page.fill('#vehicle_form_licensePlate', 'B-GO 42');
  await page.fill('#vehicle_form_initialOdometer', '10000');
  await submit(page, 'form[name=vehicle_form] [type=submit]');
  ids.vehicle = (await page.locator('a[href*="/mileage/logbook/"]').first().getAttribute('href')).match(/logbook\/(\d+)/)[1];
  await page.goto(BASE + '/de/mileage/trip/create');
  check((await page.locator('#trip_form_assignedVehicle option:checked').innerText()) === 'Golf (B-GO 42)', 'only vehicle is preselected');
  await page.fill('#trip_form_date', '02.09.2026');
  await page.fill('#trip_form_destination', 'Kunde A');
  await page.fill('#trip_form_distanceKm', '42');
  await page.fill('#trip_form_comment', 'Workshop');
  await submit(page, '#trip_form_save');
  await page.goto(BASE + '/de/mileage/rentals/create');
  await page.fill('#rental_form_provider', 'Sixt');
  await page.fill('#rental_form_licensePlate', 'M-SX 1');
  await page.fill('#rental_form_startDate', '10.09.2026');
  await page.fill('#rental_form_endDate', '12.09.2026');
  await page.fill('#rental_form_rentalCosts', '150');
  await page.fill('#rental_form_fuelCosts', '50');
  await submit(page, 'form[name=rental_form] [type=submit]');
  const rentalUrl = page.url();
  ids.rental = rentalUrl.match(/rentals\/(\d+)/)[1];
  for (const [date, purpose, km] of [['10.09.2026', 'business', '300'], ['11.09.2026', 'private', '100'], ['30.09.2026', 'business', '12']]) {
    await page.goto(BASE + '/de/mileage/trip/create');
    await page.selectOption('#trip_form_assignedVehicle', '');
    await page.fill('#trip_form_date', date);
    await page.check(`input[name="trip_form[purpose]"][value=${purpose}]`);
    await page.selectOption('#trip_form_vehicle', date === '30.09.2026' ? 'own_car' : 'rental_car');
    await page.fill('#trip_form_destination', 'Hamburg');
    await page.fill('#trip_form_distanceKm', km);
    await submit(page, '#trip_form_save');
  }
  await page.goto(rentalUrl);
  const rental = (await texts(page, '.kpu-kpi-highlight .kpu-kpi-value')).join(' ');
  check(rental === '150,00 €', `rental costs shared by km (300 of 400 km → 150 €): ${rental}`);
  check((await texts(page, 'tbody tr')).length === 2, 'rental trips linked including the first day');
  await page.goto(BASE + '/de/mileage/2026/9');
  check((await texts(page, 'tbody tr')).some((r) => r.startsWith('30.09.2026')), 'trip on the last day of the month is listed');
  const edit = await page.locator('a[href*="/mileage/trip/"][href$="/edit"]').last().getAttribute('href');
  ids.trip = edit.match(/trip\/(\d+)/)[1];
  await page.goto(BASE + '/de/mileage/logbook/' + ids.vehicle + '/2026');
  check((await texts(page, 'table tbody tr')).some((r) => r.includes('10.000') && r.includes('10.042')), 'odometer suggested from vehicle (10000 → 10042)');
  const csv = await page.request.get(page.url() + '?format=csv');
  check(csv.status() === 200 && (await csv.text()).includes('10042'), 'logbook CSV export');
  await page.goto(BASE + edit);
  await page.setInputFiles('input[type=file][name=file]', path.join(__dirname, 'receipt.pdf'));
  await submit(page, 'form[enctype="multipart/form-data"] button');
  const attachment = await page.locator('a[href*="/mileage/attachments/"]').first().getAttribute('href');
  ids.attachment = attachment.match(/attachments\/(\d+)/)[1];
  const download = await page.request.get(BASE + attachment);
  check(download.status() === 200 && download.headers()['content-type'] === 'application/pdf', 'receipt upload and download');

  section('Tax report');
  await page.goto(BASE + '/de/mileage/tax/2026');
  const findings = (await texts(page, '.list-group-item')).join(' | ');
  check(findings.includes('Dienstreisen ohne Uhrzeiten'), 'plausibility check runs');
  const pdf = await page.request.get(BASE + '/de/mileage/tax/2026?format=pdf');
  check(pdf.status() === 200 && (await pdf.body()).slice(0, 5).toString() === '%PDF-', 'PDF export');
  await page.screenshot({ path: SHOTS + '/tax.png', fullPage: true });
  await page.goto(BASE + '/de/mileage/tax/2026?profile=employee');
  check((await texts(page, '.card-title')).some((t) => t.startsWith('Entfernungspauschale')), 'employee profile uses Anlage N wording');

  section('Month closing and audit log');
  await page.goto(BASE + '/de/mileage/months/2026');
  await (await rowAction(page, 'September', 'Zur Genehmigung einreichen')).click();
  await confirmModal(page);
  // approval is enabled in the seed, so closing means handing in
  check((await texts(page, 'tbody tr')).some((r) => r.startsWith('September') && r.includes('Beantragt') && r.includes('Zur Genehmigung eingereicht')), 'September handed in (locked)');
  await page.goto(BASE + edit);
  await page.fill('#trip_form_comment', 'korrigiert');
  await submit(page, '#trip_form_save');
  await page.goto(BASE + '/de/mileage/history');
  check((await texts(page, 'tbody tr'))[0].includes('korrigiert'), 'admin change in closed month is logged');
  await page.close();

  section('REST API');
  let r = await api('hans', '/api/mileage/trips', { method: 'POST', body: JSON.stringify({ date: '2026-08-14', distanceKm: 12.5, destination: 'Kunde API', departure: '08:00', arrival: '17:15' }) });
  check(r.status === 201, 'create trip → 201');
  const created = await r.json();
  check(created.departure === '2026-08-14T08:00:00+02:00', 'times interpreted in user timezone');
  r = await api('hans', '/api/mileage/trips', { method: 'POST', body: JSON.stringify({ purpose: 'urlaub' }) });
  check(r.status === 400, 'invalid payload → 400');
  r = await api('hans', `/api/mileage/trips/${created.id}`, { method: 'PATCH', body: JSON.stringify({ costs: 4.5 }) });
  check(r.status === 200 && (await r.json()).costs === 4.5, 'patch trip');
  check((await api('hans', '/api/mileage/trips?user=1')).status === 403, 'foreign user → 403');
  check((await fetch(BASE + '/api/mileage/trips')).status === 401, 'no token → 401');
  check((await api('hans', '/api/mileage/tax/2026')).status === 200, 'tax summary');
  r = await api('admin', '/api/mileage/ping');
  const ping = await r.text();
  check(r.status === 200 && JSON.parse(ping).profile.dawarichConfigured && JSON.parse(ping).profile.commuteKm === 8 && !ping.includes('8002') && !ping.includes('test-key'), 'ping without Dawarich URL and key');
  r = await api('hans', '/api/mileage/trips?from=2026-08-14&to=2026-08-14');
  check(r.status === 200 && (await r.json()).some((t) => t.id === created.id), 'trips by date range');
  check((await api('hans', '/api/mileage/trips?from=2026-08-14&to=2026-08-01')).status === 400, 'reversed date range → 400');
  r = await api('hans', '/api/mileage/places', { method: 'POST', body: JSON.stringify({ name: 'Ort API', type: 'assembly', latitude: 52.52, longitude: 13.405, validFrom: '2026-09-01' }) });
  const place = await r.json();
  check([r.status, place.type].join() === '201,assembly', 'create place (Sammelpunkt) → 201');
  check((await remove('hans', place)) === 204, 'delete it: it starts after the closed months');
  r = await api('hans', '/api/mileage/places');
  check(r.ok && !(await r.json()).some((p) => p.id === place.id), 'deleted place gone');
  check((await api('hans', `/api/mileage/places/${place.id}`, { method: 'DELETE' })).status === 404, 'delete missing place → 404');

  section('CSV import (hans)');
  page = await login(browser, 'hans');
  await page.goto(BASE + '/de/mileage/import');
  await page.setInputFiles('input[name=file]', path.join(__dirname, 'import.csv'));
  await submit(page, 'form[enctype] [type=submit]');
  check((await texts(page, '.kpu-kpi-value')).join() === '2,0,1', 'import preview (ready, duplicates, errors)');
  await submit(page, 'form:has(input[value=import]) button[type=submit]');
  check(page.url().includes('/de/mileage'), 'import done');

  section('Approval workflow');
  await page.goto(BASE + '/de/mileage/months/2026');
  await (await rowAction(page, 'August', 'Zur Genehmigung einreichen')).click();
  await confirmModal(page);
  check((await texts(page, 'tbody tr')).some((x) => x.startsWith('August') && x.includes('Zur Genehmigung eingereicht')), 'hans submits August');
  await page.close();
  page = await login(browser, 'tina');
  await page.goto(BASE + '/de/mileage/team/2026/8');
  check((await texts(page, 'table tbody tr')).every((x) => !x.startsWith('admin')), 'team lead only sees her team');
  await (await rowAction(page, 'hans', 'Ablehnen')).click();
  await page.waitForSelector('#remote_form_modal.show textarea');
  check(await page.locator('#remote_form_modal textarea').evaluate((el) => !el.checkValidity()), 'rejection needs a reason');
  await page.fill('#remote_form_modal textarea', 'Bitte Anlass ergänzen');
  await submit(page, '#remote_form_modal button[type=submit]');
  check((await texts(page, '.kpu-result')).join().includes('abgelehnt'), 'rejection result shown');
  await page.close();
  page = await login(browser, 'hans');
  await page.goto(BASE + '/de/mileage/months/2026');
  check((await texts(page, 'tbody tr')).some((x) => x.includes('Abgelehnt') && x.includes('Bitte Anlass ergänzen')), 'hans sees the rejection reason');
  await (await rowAction(page, 'August', 'Zur Genehmigung einreichen')).click();
  await confirmModal(page);
  await page.close();
  page = await login(browser, 'tina');
  await page.goto(BASE + '/de/mileage/team/2026/8');
  await Promise.all([page.waitForNavigation(), (await rowAction(page, 'hans', 'Genehmigen')).click()]);
  check((await page.locator('.kpu-toast').innerText()).includes('genehmigt'), 'approval with undo toast');
  check((await texts(page, 'table tbody tr')).some((x) => x.startsWith('hans') && x.includes('Genehmigt')), 'team lead approves');
  await page.screenshot({ path: SHOTS + '/team.png', fullPage: true });
  await page.close();

  page = await authorization(browser, ids, created);
  // approved month is locked for hans: no edit, only the read-only trip page for receipts
  await page.goto(BASE + '/de/mileage/2026/8');
  const tripPages = page.locator('a[href*="/mileage/trip/"][href$="/edit"]');
  check(await tripPages.filter({ hasText: 'Bearbeiten' }).count() === 0, 'approved month cannot be edited');
  check(await tripPages.filter({ hasText: 'Belege' }).count() > 0, 'receipts can still be handed in');

  await page.close();

  await separateSteps(browser);

  section('Automatic detection');
  page = await login(browser, 'admin');
  const autoScript = 'script[data-url*="/mileage/suggestions/auto"]';
  check(await page.locator(autoScript).count() === 0, 'no automatic detection while switched off');
  const enable = await api('admin', '/api/users/1/preferences', { method: 'PATCH', body: JSON.stringify([{ name: 'mileage_auto_detect', value: '1' }]) });
  check(enable.ok, `switched on in the preferences (${enable.status})`);
  const [autoResponse] = await Promise.all([
    page.waitForResponse((r) => r.url().includes('/mileage/suggestions/auto')),
    page.goto(BASE + '/de/timesheet/'),
  ]);
  const auto = await autoResponse.json();
  // the simulated Dawarich has three car trips on every weekday (fewer only where a closed month is skipped)
  check(autoResponse.ok() && auto.count > 0, `any Kimai page starts the detection of the last seven days (${autoResponse.status()}, ${JSON.stringify(auto)})`);
  await page.goto(BASE + '/de/mileage/suggestions');
  check(await page.locator(autoScript).count() === 0, 'runs once a day: not started again');
  check((await texts(page, '.kpu-context')).join().includes('automatisch erkannt bis'), 'suggestions page tells up to which day it ran');
  const again = await page.evaluate(async (url) => (await fetch(url, { method: 'POST' })).status, BASE + '/de/mileage/suggestions/auto');
  check(again === 403, `endpoint needs the CSRF token (${again})`);

  await browser.close();
  console.log(failures === 0 ? '\nAll end-to-end checks passed.' : `\n${failures} end-to-end check(s) FAILED.`);
  process.exit(failures === 0 ? 0 : 1);
})().catch((e) => { console.error(e); annotate(String(e.stack)); process.exit(2); });
