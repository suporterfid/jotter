import { expect, test } from '@playwright/test'

test.describe('Password management (#280)', () => {
  test('a user can change their own password from the sidebar', async ({ page }) => {
    page.on('response', (res) => {
      if (res.url().includes('/api/') && res.status() >= 400) {
        console.log(`[api error] ${res.status()} ${res.request().method()} ${res.url()}`)
      }
    })

    await page.goto('/')

    const loginEmail = page.locator('[data-testid="login-email"]')
    const isLoginVisible = await loginEmail.isVisible({ timeout: 10000 }).catch(() => false)
    if (isLoginVisible) {
      await page.fill('[data-testid="login-email"]', 'admin@example.com')
      await page.fill('[data-testid="login-password"]', 'password12345')
      await page.click('[data-testid="login-submit"]')
      await expect(loginEmail).toBeHidden({ timeout: 10000 })
    }
    await expect(page.locator('.brand-title')).toHaveText('Jotter', { timeout: 10000 })

    await page.click('[data-testid="user-menu-btn"]')
    await page.click('[data-testid="change-password-btn"]')
    // Change password lives on Settings › Security (#481).
    await expect(page).toHaveURL(/\/settings\/security$/)
    await expect(page.locator('[data-testid="change-password-form"]')).toBeVisible()

    await page.fill('[data-testid="change-password-current"]', 'password12345')
    await page.fill('[data-testid="change-password-new"]', 'password12345')
    await page.fill('[data-testid="change-password-confirm"]', 'password12345')
    await page.click('[data-testid="change-password-submit"]')

    await expect(page.locator('[data-testid="change-password-success"]')).toBeVisible({ timeout: 10000 })
  })

  test('an admin can reset another user\'s password from the Admin Panel', async ({ page }) => {
    page.on('response', (res) => {
      if (res.url().includes('/api/') && res.status() >= 400) {
        console.log(`[api error] ${res.status()} ${res.request().method()} ${res.url()}`)
      }
    })

    await page.goto('/')

    const loginEmail = page.locator('[data-testid="login-email"]')
    const isLoginVisible = await loginEmail.isVisible({ timeout: 10000 }).catch(() => false)
    if (isLoginVisible) {
      await page.fill('[data-testid="login-email"]', 'admin@example.com')
      await page.fill('[data-testid="login-password"]', 'password12345')
      await page.click('[data-testid="login-submit"]')
      await expect(loginEmail).toBeHidden({ timeout: 10000 })
    }
    await expect(page.locator('.brand-title')).toHaveText('Jotter', { timeout: 10000 })

    // Create a throwaway local user via the panel first, so there's a
    // deterministic target for the reset action.
    await page.click('[data-testid="more-actions-btn"]')
    await page.click('[data-testid="admin-panel-btn"]')
    const panel = page.locator('[data-testid="admin-panel"]')
    await expect(panel).toBeVisible()
    await page.click('[data-testid="page-section-admin-users"]')

    const email = `e2e-reset-target-${Date.now()}@example.com`
    await page.fill('[data-testid="admin-new-user-name"]', 'Reset Target')
    await page.fill('[data-testid="admin-new-user-email"]', email)
    await page.fill('[data-testid="admin-new-user-password"]', 'initial-password-123')
    await page.click('[data-testid="admin-new-user-submit"]')
    await expect(panel).toContainText(email, { timeout: 10000 })

    // The new password goes in a password field in the row (#482), not a prompt.
    const userRow = panel.locator('[data-testid^="admin-user-"]', { hasText: email })
    await userRow.locator('[data-testid="admin-reset-password-btn"]').click()
    await userRow.locator('[data-testid="admin-reset-password-input"]').fill('a-brand-new-password')
    await userRow.locator('[data-testid="admin-reset-password-submit"]').click()

    await expect(panel.locator('[data-testid="admin-notice"]')).toContainText(email, { timeout: 10000 })
    await expect(panel.locator('[data-testid="admin-error"]')).toHaveCount(0)
  })
})
