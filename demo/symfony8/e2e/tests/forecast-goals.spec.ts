import { test, expect } from '@playwright/test';
import { expectNoHorizontalScroll, login, logout } from './helpers';

/**
 * 0.17.0 smoke (forecast and goals): admin creates a funnel and a deal closing today, changes its forecast category
 * in the override dialog (crm-forecast-dialog), reads the history dialog, sees the forecast page and adds a goal in the
 * goal dialog. The demo seeds nothing, so the flow creates its own data; the goal uses a random far-future month so a
 * re-run on the same stack does not hit the goal's unique key.
 */
test.describe.configure({ mode: 'serial' });

test.describe('CRM Kit 0.17.0 forecast and goals', () => {
  test('admin overrides a deal category, reads its history, sees the forecast and adds a goal', async ({ page }) => {
    await login(page, 'admin');
    const pipelineDialog = page.getByTestId('crm-pipeline-dialog');
    const dialog = page.getByTestId('crm-forecast-dialog');
    const n = Date.now() % 100000;

    // A funnel (its default stages) and a company.
    await page.goto('/crm/admin/funnels');
    await page.getByTestId('crm-funnel-new').click();
    await expect(pipelineDialog).toBeVisible();
    const funnel = `Forecast ${n}`;
    await pipelineDialog.locator('input[name="crm_funnel[name]"]').fill(funnel);
    await pipelineDialog.getByTestId('crm-funnel-new-dialog-form-submit').click();
    await expect(page).toHaveURL(/\/crm\/admin\/funnels\/[0-9a-f-]{36}$/);

    await page.goto('/crm/companies/new');
    await page.locator('input[name="crm_record[name]"]').fill(`Forecast Co ${n}`);
    await page.getByTestId('crm-record-form').locator('button[type="submit"]').first().click();
    await expect(page).toHaveURL(/\/crm\/companies\/[0-9a-f-]{36}$/);
    const company = page.url().split('/').pop() ?? '';

    // An open deal in the current month with an amount.
    await page.goto(`/crm/deals/new?company=${company}`);
    await page.locator('input[name="crm_deal[title]"]').fill(`Forecast deal ${n}`);
    const stage = await page.locator('select[name="crm_deal[stage]"] option', { hasText: `${funnel} › ` }).first().getAttribute('value');
    await page.locator('select[name="crm_deal[stage]"]').selectOption(stage ?? '');
    await page.locator('input[name="crm_deal[amount]"]').fill('1200');
    await page.locator('input[name="crm_deal[currency]"]').fill('EUR');
    await page.locator('input[name="crm_deal[expected_close]"]').fill(new Date().toISOString().slice(0, 10));
    await page.getByTestId('crm-deal-form').locator('button[type="submit"]').click();
    await expect(page).toHaveURL(/\/crm\/deals\/[0-9a-f-]{36}$/);
    const dealUrl = page.url();

    // The Forecast row: an unmapped stage gives "pipeline" from the stage; Change opens the override dialog.
    await expect(page.getByTestId('crm-deal-forecast-category')).toHaveAttribute('data-category', 'pipeline');
    await expect(dialog).toBeHidden();
    await page.getByTestId('crm-forecast-change-open').click();
    await expect(dialog).toBeVisible();
    await dialog.locator('input[name="crm_forecast[category]"][value="commit"]').check();
    await dialog.locator('textarea[name="crm_forecast[reason]"]').fill('Signed letter of intent.');
    await dialog.getByTestId('crm-forecast-override-dialog-form-submit').click();
    await expect(page).toHaveURL(dealUrl);
    await expect(page.getByTestId('crm-deal-forecast-category')).toHaveAttribute('data-category', 'commit');
    await expect(page.getByTestId('crm-deal-forecast-reason')).toContainText('letter of intent');

    // The history dialog lists the change.
    await page.getByTestId('crm-forecast-history-open').click();
    await expect(dialog).toBeVisible();
    await expect(dialog.getByTestId('crm-forecast-change').first()).toContainText('letter of intent');

    // The forecast page of the current period (admin has forecast_view: every line).
    await page.goto('/crm/forecast');
    await expect(page.getByTestId('crm-forecast')).toBeVisible();
    await expect(page.getByTestId('crm-forecast-period-label')).toBeVisible();
    await expect(page.getByTestId('crm-forecast-line').first()).toBeVisible();

    // A goal in the goal dialog: deals created by Mia in a far-future month.
    const month = `${2040 + (n % 50)}-0${1 + (n % 9)}`;
    await page.goto('/crm/goals');
    await page.getByTestId('crm-goal-new').click();
    await expect(dialog).toBeVisible();
    await dialog.locator('select[name="crm_goal[metric]"]').selectOption('deals_created');
    await dialog.locator('input[name="crm_goal[assignee_kind]"][value="actor"]').check();
    await dialog.locator('select[name="crm_goal[actor]"]').selectOption('mia');
    await dialog.locator('select[name="crm_goal[period_kind]"]').selectOption('month');
    await dialog.locator('input[name="crm_goal[period_key]"]').fill(month);
    await dialog.locator('input[name="crm_goal[count]"]').fill('3');
    await dialog.getByTestId('crm-goal-new-dialog-form-submit').click();
    await expect(page).toHaveURL(/\/crm\/goals/);
    await expect(page.getByTestId('crm-goals')).toHaveAttribute('data-period', month);
    await expect(page.getByTestId('crm-goal').first()).toBeVisible();
    await logout(page);
  });

  test('ana sees her own forecast line but cannot add goals', async ({ page }) => {
    await login(page, 'ana');
    await page.goto('/crm/forecast');
    await expect(page.getByTestId('crm-forecast')).toBeVisible();
    await page.goto('/crm/goals');
    await expect(page.getByTestId('crm-goal-new')).toHaveCount(0);
    await logout(page);
  });

  // 0.23.0: the shared period picker, the scopes as links and one Filter / Clear place.
  test('the period picker and the scopes work with the keyboard, on both pages', async ({ page }) => {
    await login(page, 'admin');
    for (const [url, prefix] of [['/crm/forecast', 'crm-forecast'], ['/crm/goals', 'crm-goals']]) {
      await page.goto(url);
      const label = page.getByTestId(`${prefix}-period-label`);
      const now = await label.innerText();
      await expect(page.getByTestId(`${prefix}-current`)).toHaveCount(0);
      const nav = page.getByRole('navigation', { name: 'Period', exact: true });
      await nav.getByRole('link', { name: 'Previous period' }).focus();
      await page.keyboard.press('Enter');
      await expect(label).not.toHaveText(now);
      // Reading order: previous, next, current period.
      await nav.getByRole('link', { name: 'Previous period' }).focus();
      await page.keyboard.press('Tab');
      await expect(nav.getByRole('link', { name: 'Next period' })).toBeFocused();
      await page.keyboard.press('Tab');
      await expect(nav.getByRole('link', { name: 'Current period' })).toBeFocused();
      await page.keyboard.press('Enter');
      await expect(label).toHaveText(now);
    }
    await page.goto('/crm/forecast');
    const scopes = page.getByRole('navigation', { name: 'Whose forecast' });
    await scopes.getByRole('link', { name: 'Everyone' }).focus();
    await page.keyboard.press('Enter');
    await expect(page).toHaveURL(/scope=all/);
    await expect(scopes.locator('[aria-current="page"]')).toHaveText('Everyone');
    await logout(page);
  });

  test('period, scopes and filters keep their space from 320 px, light and dark', async ({ page }) => {
    await login(page, 'admin');
    for (const width of [320, 768, 1280]) {
      for (const colorScheme of ['light', 'dark'] as const) {
        await page.setViewportSize({ width, height: 800 });
        await page.emulateMedia({ colorScheme });
        for (const [url, prefix] of [['/crm/forecast?kind=quarter&key=2026-Q1&scope=all', 'crm-forecast'], ['/crm/goals?kind=quarter&key=2026-Q1', 'crm-goals']]) {
          await page.goto(url);
          await expectNoHorizontalScroll(page);
          const box = async (id: string) => (await page.getByTestId(id).boundingBox())!;
          const [previous, next, period] = [await box(`${prefix}-previous`), await box(`${prefix}-next`), await box(`${prefix}-period`)];
          // The arrows stay on the label's row, large enough to touch.
          expect(Math.abs(previous.y - next.y)).toBeLessThan(2);
          expect(Math.min(previous.width, previous.height, next.width, next.height)).toBeGreaterThanOrEqual(24);
          let bottom = period.y + period.height;
          if (prefix === 'crm-forecast') {
            const nav = await box('crm-forecast-scopes');
            for (const link of await page.getByTestId('crm-forecast-scopes').getByRole('link').all()) {
              expect((await link.boundingBox())!.height).toBeGreaterThanOrEqual(24);
            }
            // Beside the period when it fits, under it with a gap when not.
            const beside = nav.x >= period.x + period.width + 8;
            expect(beside || nav.y >= bottom + 7).toBeTruthy();
            bottom = Math.max(bottom, nav.y + nav.height);
          }
          // boundingBox() waits for an element, so count first: on a phone the filters may sit in the kit's sheet.
          const shown = page.locator('[data-nowo-ui-region="filters"]').filter({ visible: true });
          if (width === 1280) {
            await expect(shown.first()).toBeVisible();
          }
          if ((await shown.count()) > 0) {
            expect((await shown.first().boundingBox())!.y).toBeGreaterThanOrEqual(bottom + 8);
          }
        }
      }
    }
    await logout(page);
  });
});
