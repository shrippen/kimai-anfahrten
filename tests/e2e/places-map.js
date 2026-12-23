// The page "Orte": list beside the map, both linked. 30 places, so the list is longer than the screen.
const TOWN = { lat: 52, lng: 13, step: 0.1 }; // made-up grid, no real addresses
const COUNT = 30;
/** Places of an earlier import, see seed.php. */
const SEEDED = 2;
const ACTIVE = '[data-kpu-active]';

const inView = (locator) => locator.evaluate((el) => {
  const box = el.getBoundingClientRect();
  // what lies at the row's middle: covered by the sticky map or table head it would be something else
  const top = document.elementFromPoint(box.left + 20, box.top + box.height / 2);
  return el.contains(top);
});
const sticks = async (page, selector) => {
  await page.evaluate(() => window.scrollTo({ top: 400, behavior: "instant" }));
  return page.locator(selector).first().evaluate((el) => el.getBoundingClientRect().top >= 0 && el.getBoundingClientRect().top < innerHeight / 2);
};
const row = (page, name) => page.locator('tbody tr', { hasText: name });
// without "from Dawarich" below the name
const nameIn = async (cell) => (await cell.innerText()).split('\n')[0].trim();
const pinOf = async (page, name) => {
  const index = await page.evaluate((n) => JSON.parse(document.getElementById('places-map').dataset.areas).sort((a, b) => b.radius - a.radius).findIndex((a) => a.label.startsWith(n + ' · ')), name);
  return page.locator('.kpu-map-pin').nth(index);
};

async function wide(page, { check, texts }) {
  const list = await page.locator('.kpu-split-list').boundingBox();
  const map = await page.locator('.kpu-split-map').boundingBox();
  check(map.x >= list.x + list.width && Math.abs(map.y - list.y) < 40, 'map beside the list');
  const heads = await texts(page, 'thead th');
  check(!heads.join().toLowerCase().includes('radius'), 'no radius column: ' + heads.filter(Boolean).join(', '));
  check(await page.locator('.kpu-map-area').count() === COUNT + SEEDED, 'every place is an area');

  await row(page, 'Karte 01').hover();
  check(await page.locator('.kpu-map-area' + ACTIVE).count() === 1, 'hover on a row highlights its area');
  await page.waitForTimeout(300); // the label fades in
  check((await texts(page, '.leaflet-tooltip')).join() === 'Karte 01 · 300 m', 'and shows its name and radius');
  await page.mouse.move(5, 5);
  check(await page.locator('.kpu-split ' + ACTIVE).count() === 0, 'leaving the row ends it');
  await row(page, 'Karte 02').locator('td.actions a, td.actions button').first().focus();
  await page.waitForTimeout(300); // the old label fades out
  check((await texts(page, '.leaflet-tooltip')).join() === 'Karte 02 · 400 m', 'keyboard focus in a row highlights it too');

  check(await sticks(page, '.kpu-split-map') && await sticks(page, '.kpu-split-list thead th'), 'map and table head stay while scrolling');

  const first = await nameIn(page.locator('tbody tr').first().locator('td').first());
  const target = row(page, first);
  check(!(await inView(target)), 'first row scrolled away');
  await (await pinOf(page, first)).hover();
  await page.waitForTimeout(800);
  check(await target.getAttribute('data-kpu-active') !== null, 'hover on an area highlights its row');
  check(await inView(target), 'and scrolls it into view, not below the table head');

  // from the top of the page the map moves away under the mouse while the list scrolls
  await page.mouse.move(5, 5);
  await page.evaluate(() => window.scrollTo({ top: 0, behavior: "instant" }));
  await page.waitForTimeout(300);
  const last = await nameIn(page.locator('tbody tr').last().locator('td').first());
  await (await pinOf(page, last)).hover();
  await page.waitForTimeout(900);
  check(await inView(row(page, last)) && await row(page, last).getAttribute('data-kpu-active') !== null, 'the row stays highlighted when the map moves away under the mouse');
  await page.mouse.move(5, 5);
  check(await page.locator('.kpu-split ' + ACTIVE).count() === 0, 'until the mouse leaves');

  await page.evaluate(() => window.scrollTo({ top: 400, behavior: "instant" }));
  await (await pinOf(page, first)).click();
  await page.waitForSelector('.modal.show input[name*="[radius]"]');
  check(true, 'click on an area opens the place, its radius is in there');
}

// Between phone and desktop: the map lies above the list and may not cover what the keyboard reaches.
async function middle(page, { check }) {
  await page.emulateMedia({ reducedMotion: 'reduce' }); // no waiting for each step
  await page.locator('tbody tr').nth(25).locator('td.actions a, td.actions button').first().focus();
  const covered = [];
  for (let i = 0; i < 20; i++) {
    await page.keyboard.press('Shift+Tab');
    await page.waitForTimeout(30);
    const free = await page.evaluate(() => {
      const box = document.activeElement.getBoundingClientRect();
      return document.activeElement.contains(document.elementFromPoint(box.left + box.width / 2, box.top + box.height / 2));
    });
    if (!free) { covered.push(i); }
  }
  check(covered.length === 0, 'keyboard focus never hides behind the map' + (covered.length ? `, but for ${covered.length} of 20` : ''));

  await page.addStyleTag({ content: '.kpu-split-list td { white-space: nowrap; padding-right: 20rem !important; }' });
  await page.waitForTimeout(100);
  const sizes = await page.evaluate(() => ({ page: document.documentElement.scrollWidth, window: innerWidth }));
  check(sizes.page <= sizes.window, `a wide table scrolls in its own box (page ${sizes.page} px in ${sizes.window} px)`);
}

async function narrow(page, { check }) {
  const map = await page.locator('.kpu-split-map').boundingBox();
  const list = await page.locator('.kpu-split-list').boundingBox();
  check(map.y < list.y && map.height < 320, `map above the list, ${Math.round(map.height)} px high`);
  check(await page.evaluate(() => document.documentElement.scrollWidth) === 390, 'no sideways scrolling at 390 px');
  check(await sticks(page, '.kpu-split-map'), 'map stays while the list scrolls');

  const name = await nameIn(page.locator('tbody tr').first().locator('td').first());
  const pin = await pinOf(page, name);
  await pin.tap();
  await page.waitForTimeout(800);
  check(await row(page, name).getAttribute('data-kpu-active') !== null && await page.locator('.modal.show').count() === 0, 'first tap highlights the row only');
  check(await inView(row(page, name)), 'and brings it into view below the map');
  await pin.tap();
  await page.waitForSelector('.modal.show');
  check(true, 'second tap opens the place');
}

module.exports = async (browser, tools) => {
  tools.section('Places: list beside the map');
  const before = await (await tools.api('hans', '/api/mileage/places')).json();
  const ids = [];
  for (let i = 0; i < COUNT; i++) {
    const place = {
      name: 'Karte ' + String(i).padStart(2, '0'), type: ['home', 'work', 'customer', 'other'][i % 4], radius: 200 + i * 100,
      latitude: TOWN.lat + Math.floor(i / 6) * TOWN.step, longitude: TOWN.lng + (i % 6) * TOWN.step, address: `Musterstraße ${i}, 10115 Berlin`,
      validFrom: '2026-09-01', // after the closed months
    };
    ids.push((await (await tools.api('hans', '/api/mileage/places', { method: 'POST', body: JSON.stringify(place) })).json()).id);
  }
  tools.check(before.length === SEEDED && ids.every(Boolean), `${COUNT} places created`);

  for (const [check, options] of [[wide, {}], [middle, { viewport: { width: 1000, height: 800 } }], [narrow, { viewport: { width: 390, height: 844 }, hasTouch: true, isMobile: true }]]) {
    const page = await tools.login(browser, 'hans', options);
    await page.goto(tools.BASE + '/de/mileage/places');
    await page.waitForSelector('.kpu-map-pin');
    await page.mouse.move(5, 5); // it still lies where the login button was, over the list
    await check(page, tools);
    await page.screenshot({ path: `${tools.SHOTS}/places-${check.name}.png` });
    await page.close();
  }

  for (const id of ids) { await tools.api('hans', `/api/mileage/places/${id}`, { method: 'DELETE' }); }
};
