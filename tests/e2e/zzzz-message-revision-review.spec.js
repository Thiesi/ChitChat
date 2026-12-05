import { expect, test } from '@playwright/test';
import { attemptText } from './support/attempt.js';

const baseURL = process.env.CHITCHAT_BASE_URL ?? 'http://127.0.0.1:8080';
const admin = {
  username: 'RootE2E',
  password: 'Correct Horse Battery Staple 2026!',
};
const member = {
  username: 'MemberE2E',
  password: 'Another Correct Horse Battery Staple 2026!',
};

async function login(page, account) {
  await page.goto('/');
  await expect(page.locator('#auth-shell')).toBeVisible();
  await page.locator('#login-username').fill(account.username);
  await page.locator('#login-password').fill(account.password);
  await page.getByRole('button', { name: 'Sign in' }).click();
  await expect(page.locator('#chat-shell')).toBeVisible();
  await expect(page.locator('#current-user')).toHaveText(account.username);
}

async function selectLoadedRoom(page, name) {
  const room = page.locator('.room-button', { hasText: name }).first();
  await expect(room).toBeVisible();

  if (!(await room.evaluate((element) => element.classList.contains('active')))) {
    await room.click();
  }

  await expect(room).toHaveClass(/active/);
  await expect(page.locator('#composer-wrap')).toBeVisible();
  await expect(page.locator('#message-list article.message').first()).toBeVisible();
}

async function selectPeer(page, username) {
  const peerName = page.locator('#dm-peer-name');
  if ((await peerName.textContent()) !== username) {
    const conversation = page.locator('.conversation-button', { hasText: username }).first();
    if (await conversation.count() > 0) {
      await conversation.click();
    } else {
      await page.locator('#dm-user-search').fill(username);
      await page.getByRole('button', { name: 'Search', exact: true }).click();
      const result = page.locator('.dm-user-button', { hasText: username }).first();
      await expect(result).toBeVisible();
      await result.click();
    }
  }
  await expect(peerName).toHaveText(username);
  await expect(page.locator('#dm-composer')).toBeVisible();
}

async function stableMessage(page, selector, text) {
  const initial = page.locator(selector, { hasText: text }).last();
  await expect(initial).toBeVisible();
  const id = await initial.getAttribute('data-message-id');
  expect(id).not.toBeNull();
  return {
    id,
    locator: page.locator(`${selector}[data-message-id="${id}"]`),
  };
}

// S7 (#173): editing happens in the bubble, deleting asks in a styled dialog.
async function editInPlace(message, value) {
  // Lantern Next L4 (#388): a message's actions take no clicks until the pointer or focus is on it.
  await message.hover();
  await message.getByRole('button', { name: 'Edit' }).click();
  const box = message.getByRole('textbox', { name: /^Edit/ });
  await expect(box).toBeFocused();
  await box.fill(value);
  await box.press('Enter');
}

async function confirmDialog(page) {
  const dialog = page.getByRole('dialog');
  await expect(dialog).toBeVisible();
  await dialog.locator('button[type="submit"]').click();
  await expect(dialog).toHaveCount(0);
}

async function reviewMessage(page, kind, messageId, reason, password = null) {
  await page.locator('#revision-review-kind').selectOption(kind);
  await page.locator('#revision-review-message-id').fill(String(messageId));
  await page.locator('#revision-review-reason').fill(reason);
  await page.getByRole('button', { name: 'Review revisions and write audit record' }).click();

  const stepUpDialog = page.locator('.step-up-dialog');
  if (password !== null) {
    await expect(stepUpDialog).toBeVisible();
    await stepUpDialog.locator('#step-up-password').fill(password);
    await stepUpDialog.getByRole('button', { name: 'Verify password' }).click();
    await expect(stepUpDialog).toBeHidden();
  } else {
    await expect(stepUpDialog).toBeHidden();
  }

  await expect(page.locator('#revision-review-results')).toBeVisible();
  await expect(page.locator('#revision-review-summary')).toContainText(String(messageId));
}

async function openNotifications(page) {
  await page.goto('/notifications.php');
  await expect(page.locator('#privacy-notifications-shell')).toBeVisible();
  await expect(page.locator('#privacy-notifications-loading')).toBeHidden();
}

async function clearUnreadNotifications(page) {
  await openNotifications(page);
  const status = page.locator('#privacy-notifications-status');
  const markAll = page.locator('#privacy-notifications-mark-all');
  await expect(status).toHaveText(/unread notification/);
  if (await markAll.isEnabled()) {
    await markAll.click();
  }
  await expect(status).toHaveText('You have no unread notifications.');
}

test('Super-Administrator reviews exact room and DM revision chains with participant disclosure', async ({ browser }) => {
  const adminContext = await browser.newContext({ baseURL });
  const memberContext = await browser.newContext({ baseURL });
  const roomText = attemptText('Revision review room evidence');
  const editedRoomText = attemptText('Revision review room evidence edited');
  const directText = attemptText('Revision review private evidence');
  const editedDirectText = attemptText('Revision review private evidence edited');

  try {
    const memberPage = await memberContext.newPage();
    await login(memberPage, member);
    const notificationSetupPage = await memberContext.newPage();
    try {
      await clearUnreadNotifications(notificationSetupPage);
    } finally {
      await notificationSetupPage.close();
    }
    await selectLoadedRoom(memberPage, 'General E2E');
    await memberPage.locator('#composer-input').fill(roomText);
    await memberPage.locator('#composer-input').press('Enter');
    const roomMessage = await stableMessage(memberPage, 'article.message', roomText);
    await editInPlace(roomMessage.locator, editedRoomText);
    await expect(roomMessage.locator.locator('.message-body')).toHaveText(editedRoomText);

    const adminLoginPage = await adminContext.newPage();
    await login(adminLoginPage, admin);
    await adminLoginPage.close();
    const reviewPage = await adminContext.newPage();
    await reviewPage.goto('/admin.php');
    await expect(reviewPage.locator('#admin-shell')).toBeVisible();
    const revisionLink = reviewPage.getByRole('navigation', { name: 'Stewarding' }).getByRole('link', { name: 'Revision review' });
    await expect(revisionLink).toBeVisible();
    await revisionLink.click();
    await expect(reviewPage.locator('#revision-review-shell')).toBeVisible();

    await reviewMessage(
      reviewPage,
      'room',
      roomMessage.id,
      'Reviewing the reported room-message edit history',
      admin.password,
    );
    await expect(reviewPage.locator('#revision-review-context')).toContainText('General E2E');
    await expect(reviewPage.locator('.revision-card')).toHaveCount(1);
    const roomBodies = reviewPage.locator('.revision-card .revision-body');
    await expect(roomBodies.nth(0)).toHaveText(roomText);
    await expect(roomBodies.nth(1)).toHaveText(editedRoomText);

    await openNotifications(memberPage);
    const roomNotification = memberPage.locator('.privacy-notification-unread').first();
    await expect(roomNotification).toContainText('Message revision history reviewed');
    await expect(roomNotification).toContainText('General E2E');
    await expect(roomNotification).not.toContainText('Reviewing the reported room-message edit history');
    await roomNotification.getByRole('button', { name: 'Mark as read' }).click();
    await expect(memberPage.locator('#privacy-notifications-status')).toHaveText('You have no unread notifications.');

    await memberPage.goto('/messages.php');
    await expect(memberPage.locator('#messages-shell')).toBeVisible();
    await selectPeer(memberPage, admin.username);
    await memberPage.locator('#dm-message-input').fill(directText);
    await memberPage.locator('#dm-message-input').press('Enter');
    const directMessage = await stableMessage(memberPage, 'article.dm-message', directText);
    await editInPlace(directMessage.locator, editedDirectText);
    await expect(directMessage.locator.locator('.dm-message-body')).toHaveText(editedDirectText);
    // Lantern Next L4 (#388): a message's actions take no clicks until the pointer or focus is on it.
    await directMessage.locator.hover();
    await directMessage.locator.getByRole('button', { name: 'Delete for everyone' }).click();
    await confirmDialog(memberPage);
    await expect(directMessage.locator.locator('.dm-message-body')).toHaveText('Message deleted by sender.');

    await reviewMessage(
      reviewPage,
      'direct',
      directMessage.id,
      'Reviewing the disputed direct-message edit and deletion',
    );
    await expect(reviewPage.locator('#revision-review-context')).toContainText(member.username);
    await expect(reviewPage.locator('#revision-review-context')).toContainText(admin.username);
    await expect(reviewPage.locator('.revision-card')).toHaveCount(2);
    const editCard = reviewPage.locator('.revision-card').nth(0);
    await expect(editCard.locator('.revision-body').nth(0)).toHaveText(directText);
    await expect(editCard.locator('.revision-body').nth(1)).toHaveText(editedDirectText);
    const deleteCard = reviewPage.locator('.revision-card').nth(1);
    await expect(deleteCard).toContainText('Deletion');
    await expect(deleteCard.locator('.revision-body').nth(0)).toHaveText(editedDirectText);
    await expect(deleteCard.locator('.revision-body').nth(1)).toHaveText('Message deleted after this revision.');

    await openNotifications(memberPage);
    const directNotification = memberPage.locator('.privacy-notification-unread').first();
    await expect(directNotification).toContainText('Message revision history reviewed');
    await expect(directNotification).toContainText('direct-message conversation');
    await expect(directNotification).not.toContainText('Reviewing the disputed direct-message edit and deletion');
  } finally {
    await memberContext.close();
    await adminContext.close();
  }
});
