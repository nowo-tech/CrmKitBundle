import { test, expect, type Browser, type Page } from '@playwright/test';
import { expectNoHorizontalScroll, login, logout } from './helpers';

/**
 * 0.23.0: every button of every filter bar holds its whole text, in the two languages with the longest ones, on a phone
 * and on a narrow window, with the text at 100 and 130 %. Runs with the demo's names (labels above the fields); with
 * `nowo_ui_kit.theme.pages.list.filters.names: inside` in the demo the same test checks that look.
 */
const FORMS = 'form.nowo-ui-filters, form.nowo-ui-filter-fields, [data-testid="crm-stats-filters"], [data-testid="crm-activity-filter"]';

/** A funnel and a company for the two bars that need one (the demo seeds nothing). */
async function subjects(browser: Browser): Promise<{ funnel: string; company: string }> {
  const page = await browser.newPage({ locale: 'en-US' });
  const n = Date.now() % 100000;
  await login(page, 'admin');
  await page.goto('/crm/admin/funnels/new');
  await page.locator('input[name="crm_funnel[name]"]').fill(`Buttons ${n}`);
  await page.locator('form[name="crm_funnel"] button[type="submit"]').first().click();
  await expect(page).toHaveURL(/\/crm\/admin\/funnels\/[0-9a-f-]{36}$/);
  const funnel = page.url().split('/').pop() ?? '';
  await page.goto('/crm/companies/new');
  await page.locator('input[name="crm_record[name]"]').fill(`Buttons Co ${n}`);
  await page.getByTestId('crm-record-form').locator('button[type="submit"]').first().click();
  await expect(page).toHaveURL(/\/crm\/companies\/[0-9a-f-]{36}$/);
  const company = page.url().split('/').pop() ?? '';
  await logout(page);
  await page.close();

  return { funnel, company };
}

/** The buttons whose text runs out of their box, and how many visible buttons there are. */
async function buttons(page: Page): Promise<{ count: number; cut: string[] }> {
  return page.evaluate((forms) => {
    const cut: string[] = [];
    let count = 0;
    for (const form of document.querySelectorAll(forms)) {
      for (const button of form.querySelectorAll('button, a')) {
        const box = button.getBoundingClientRect();
        if (box.width === 0 || box.height === 0 || !button.checkVisibility()) {
          continue;
        }
        count += 1;
        const walker = document.createTreeWalker(button, NodeFilter.SHOW_TEXT);
        for (let node = walker.nextNode(); node !== null; node = walker.nextNode()) {
          if ((node.textContent ?? '').trim() === '' || node.parentElement?.closest('.visually-hidden, .nowo-ui-visually-hidden, .sr-only')) {
            continue;
          }
          const range = document.createRange();
          range.selectNodeContents(node);
          for (const text of range.getClientRects()) {
            if (text.width > 1 && (text.left < box.left - 1 || text.right > box.right + 1 || text.top < box.top - 1 || text.bottom > box.bottom + 1)) {
              cut.push(`${node.textContent?.trim()}: ${Math.round(text.left)}–${Math.round(text.right)} in ${Math.round(box.left)}–${Math.round(box.right)}`);
            }
          }
        }
      }
    }

    return { count, cut };
  }, FORMS);
}

test('the buttons of every filter bar hold their text in German and Spanish', async ({ browser }) => {
  test.setTimeout(300_000);
  const { funnel, company } = await subjects(browser);
  const bars = [
    '/crm/companies',
    '/crm/contacts',
    '/crm/deals',
    '/crm/products',
    '/crm/admin/tags',
    '/crm/admin/fields',
    '/crm/admin/funnels',
    '/crm/forecast?scope=all',
    '/crm/forecast/deals?kind=month&key=2026-11&scope=tenant&id=&category=pipeline',
    '/crm/goals',
    `/crm/funnels/${funnel}/stats`,
    `/crm/companies/${company}?activity_kind=note`,
  ];
  for (const locale of ['de-DE', 'es-ES']) {
    const page = await browser.newPage({ locale });
    await login(page, 'admin');
    let checked = 0;
    for (const url of bars) {
      for (const width of [320, 600]) {
        await page.setViewportSize({ width, height: 900 });
        const response = await page.goto(url);
        if (response?.status() === 404) {
          break; // A feature the demo has off.
        }
        if (url.includes('activity_kind') && (await page.getByTestId('crm-activity-filter').count()) === 0) {
          break; // The same: no activities in this demo.
        }
        await expect(page.locator('html')).toHaveAttribute('lang', new RegExp(`^${locale.slice(0, 2)}`));
        const sheet = page.locator('.nowo-ui-filter-sheet__bar button').first();
        if (await sheet.isVisible()) {
          await sheet.click();
        }
        for (const text of ['100%', '130%']) {
          await page.evaluate((size) => { document.documentElement.style.fontSize = size; }, text);
          const { count, cut } = await buttons(page);
          expect(count, `${locale} ${url} ${width} ${text}: buttons`).toBeGreaterThan(0);
          expect.soft(cut, `${locale} ${url} ${width} ${text}`).toEqual([]);
          if (text === '100%') {
            await expectNoHorizontalScroll(page);
          }
          checked += 1;
        }
      }
    }
    expect(checked).toBeGreaterThanOrEqual(40);
    await page.close();
  }
});
