import { expect, test } from '@playwright/test'

test.describe('Content approval workflow', () => {
  test('submits and approves a note from the editor review drawer', async ({ page }) => {
    await page.goto('/')

    await page.click('[data-testid="new-note-btn"]')
    await page.waitForSelector('[data-testid="create-note-input"]', { state: 'visible' })
    const name = `approval-${Date.now()}`
    await page.fill('[data-testid="create-note-input"]', `${name}.md`)
    await page.click('[data-testid="create-note-submit"]')

    // Wait for the new note itself, not whichever note was open before: the
    // drawer would otherwise load (and act on) the previous note's review.
    await expect(page.locator('[data-testid="editor-title"]')).toHaveValue(name, { timeout: 10000 })
    await page.click('[data-testid="review-drawer-btn"]')

    const drawer = page.locator('[data-testid="review-drawer"]')
    await expect(drawer).toBeVisible()
    await expect(drawer.locator('[data-testid="review-state"]')).toContainText('Draft')

    await drawer.locator('[data-testid="review-submit"]').click()
    await expect(drawer.locator('[data-testid="review-state"]')).toContainText('In review')

    await drawer.locator('[data-testid="review-approve"]').click()
    await expect(drawer.locator('[data-testid="review-state"]')).toContainText('Approved')
  })
})
