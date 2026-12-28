import { test, expect } from '@playwright/test';

test('master filter labels can be edited without creating duplicates', async ({ page }) => {
  await page.goto('/login');
  await page.getByLabel('Email address').fill('administrator@example.test');
  await page.getByLabel('Password', { exact: true }).fill('BrowserTest123!');
  await page.getByRole('button', { name: 'Sign in', exact: true }).click();
  await page.getByRole('button', { name: 'Taxonomy', exact: true }).click();
  for (const taxonomy of ['state', 'qualification', 'department', 'category']) {
    await page.getByRole('combobox', { name: 'Taxonomy', exact: true }).selectOption(taxonomy);
    await page.getByLabel('Label', { exact: true }).fill(`Original ${taxonomy}`);
    await page.getByLabel('Slug', { exact: true }).fill(`update-test-${taxonomy}`);
    await page.getByRole('button', { name: 'Save filter', exact: true }).click();
    await page.getByRole('button', { name: `Edit Original ${taxonomy}`, exact: true }).click();
    await expect(page.getByLabel('Slug', { exact: true })).toHaveAttribute('readonly', '');
    await page.getByLabel('Label', { exact: true }).fill(`Updated ${taxonomy}`);
    await page.getByRole('button', { name: 'Save changes', exact: true }).click();
    await expect(page.getByRole('button', { name: `Edit Updated ${taxonomy}`, exact: true })).toBeVisible();
    await expect(page.getByRole('button', { name: `Edit Original ${taxonomy}`, exact: true })).toHaveCount(0);
  }
  await page.reload();
  await page.getByRole('button', { name: 'Taxonomy', exact: true }).click();
  for (const taxonomy of ['state', 'qualification', 'department', 'category']) {
    await expect(page.getByRole('button', { name: `Edit Updated ${taxonomy}`, exact: true })).toHaveCount(1);
  }
});

test('draft updates persist after reload, including clearing the closing date', async ({ page }) => {
  await page.goto('/login');
  await page.getByLabel('Email address').fill('author@example.test');
  await page.getByLabel('Password', { exact: true }).fill('BrowserTest123!');
  await page.getByRole('button', { name: 'Sign in', exact: true }).click();
  await page.getByRole('button', { name: 'New draft' }).click();
  await page.getByLabel('Title', { exact: true }).fill('Draft update test');
  await page.getByLabel('URL slug').fill('draft-update-test');
  await page.getByLabel('Issuing organization').fill('Test Department');
  await page.getByLabel('Official source URL').fill('https://example.org/original');
  await page.getByRole('textbox', { name: 'Summary', exact: true }).fill('Original summary');
  await page.getByLabel('Notice details').fill('Original details');
  await page.getByLabel('Closing date (India)').fill('2027-01-01');
  await page.getByRole('button', { name: 'Save draft', exact: true }).click();
  await page.getByRole('button', { name: 'Draft update test', exact: true }).click();
  await expect(page.getByLabel('Closing date (India)')).toHaveValue('2027-01-01');
  await page.getByLabel('Title', { exact: true }).fill('Updated draft test');
  await page.getByRole('textbox', { name: 'Summary', exact: true }).fill('Updated summary');
  await page.getByLabel('Notice details').fill('Updated details');
  await page.getByLabel('Official source URL').fill('https://example.org/updated');
  await page.getByLabel('Closing date (India)').fill('');
  const response = page.waitForResponse(response => response.request().method() === 'PUT' && /\/admin\/content\/\d+$/.test(response.url()));
  await page.getByRole('button', { name: 'Save draft', exact: true }).click();
  expect((await response).status()).toBe(200);
  await expect(page.getByRole('button', { name: 'Updated draft test', exact: true })).toBeVisible();
  await page.reload();
  await page.getByRole('button', { name: 'Updated draft test', exact: true }).click();
  await expect(page.getByLabel('Title', { exact: true })).toHaveValue('Updated draft test');
  await expect(page.getByRole('textbox', { name: 'Summary', exact: true })).toHaveValue('Updated summary');
  await expect(page.getByLabel('Notice details')).toHaveValue('Updated details');
  await expect(page.getByLabel('Official source URL')).toHaveValue('https://example.org/updated');
  await expect(page.getByLabel('URL slug')).toHaveValue('draft-update-test');
  await expect(page.getByLabel('Closing date (India)')).toHaveValue('');
});
