import { test, expect } from '@playwright/test';
import { login, logout } from './helpers';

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
});
