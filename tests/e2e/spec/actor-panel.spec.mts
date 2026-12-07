import { expect, type Locator, type Page, test } from '@playwright/test';
import {
  getActorPanel,
  login,
  openTicket,
  seedTicket,
  submitForm,
  waitForTicketIdByName,
  waitForActorValueSelect,
} from '../helpers.mjs';

async function openObserverPanel(page: Page): Promise<Locator> {
  const ticketTabButton = page.getByRole('button', { name: 'Ticket', exact: true });
  if (await ticketTabButton.count()) {
    await expect(ticketTabButton).toBeVisible();

    if ((await ticketTabButton.getAttribute('aria-expanded')) !== 'true') {
      await ticketTabButton.click();
    }
  }

  const observerPanel = getActorPanel(page, 'observer');
  await expect(observerPanel).toBeVisible({ timeout: 15_000 });
  return observerPanel;
}

async function addObserver(
  page: Page,
  observerPanel: Locator,
  userId: number | string | null,
  options: {
    alternativeEmail?: string;
    useNotification?: boolean;
  } = {}
): Promise<Locator> {
  const actorSelect = await waitForActorValueSelect(observerPanel);
  const actorId = userId === null ? '0' : String(userId);

  if (userId === null) {
    await actorSelect.selectOption(actorId);
  } else {
    await Promise.all([
      page.waitForResponse((response) => {
        return response.url().includes('/ajax/v2/itilActorEmail.php')
          && response.request().method() === 'GET'
          && response.ok();
      }),
      selectObserver(observerPanel, actorId),
    ]);
  }

  const selectorContainer = observerPanel.locator('[data-role="selector-container"]');
  const emailInput = selectorContainer.locator('input[name^="_itil_observer[alternative_email]"]').first();
  const notificationCheckbox = selectorContainer
    .locator('input[type="checkbox"][name^="_itil_observer[use_notification]"]')
    .first();

  await expect(emailInput).toBeVisible();
  await expect(notificationCheckbox).toBeVisible();

  if (options.alternativeEmail !== undefined) {
    await emailInput.fill(options.alternativeEmail);
  }

  if (options.useNotification !== undefined) {
    if ((await notificationCheckbox.isChecked()) !== options.useNotification) {
      await notificationCheckbox.click();
    }
  }

  await observerPanel.locator('[data-role="add-actor"]').click();

  return observerPanel.locator(
    `[data-actor-entry][data-entry-type="user"][data-entry-id="${actorId}"][data-persisted="0"]`
  );
}

async function openObserverChoices(panel: Locator): Promise<Array<{ id: number | string; text: string }>> {
  const select = await waitForActorValueSelect(panel);
  const responsePromise = panel.page().waitForResponse((response) =>
    response.url().includes('/ajax/getDropdownUsers.php') && response.ok());
  await select.locator('..').locator('.select2-selection').click();
  const response = await responsePromise;
  const data = await response.json();
  return data.results;
}

async function selectObserver(panel: Locator, userId: string): Promise<void> {
  const choices = await openObserverChoices(panel);
  const user = choices.find((choice) => String(choice.id) === userId);
  expect(user).toBeDefined();
  await panel.page().getByRole('option', { name: user!.text, exact: true }).click();
}

async function getAvailableObserverUserIds(observerPanel: Locator, count: number): Promise<number[]> {
  const choices = await openObserverChoices(observerPanel);
  const actorIds = choices.map((choice) => Number(choice.id))
    .filter((id) => Number.isInteger(id) && id > 0);
  await observerPanel.page().keyboard.press('Escape');
  expect(actorIds.length).toBeGreaterThanOrEqual(count);
  return actorIds.slice(0, count);
}

test.beforeEach(async ({ page }) => {
  await login(page);
});

test('preserves Helpdesk watchers and their email preferences when the form reloads and saves', async ({
  baseURL, browser, page, request,
}) => {
  const helpdesk = await browser.newPage({ baseURL });
  const ticketName = `Helpdesk watchers ${Date.now()}`;
  let savedWatcherId: number;
  let removedWatcherId: number;

  try {
    await login(helpdesk, 'post-only', 'postonly');
    await helpdesk.goto('/front/helpdesk.public.php?create_ticket=1');

    const form = helpdesk.locator('form[action$="/front/tracking.injector.php"]');
    const panel = getActorPanel(helpdesk, 'observer');
    await expect(panel).toBeVisible();
    await expect(form.locator('.itil-actor-card')).toHaveCount(1);

    [savedWatcherId, removedWatcherId] = await getAvailableObserverUserIds(panel, 2);
    for (const [userId, notify] of [[savedWatcherId, false], [removedWatcherId, true]] as const) {
      await selectObserver(panel, String(userId));
      await panel.getByRole('switch', { name: 'Email followup' }).setChecked(notify);
      await panel.locator('[data-role="add-actor"]').click();
    }

    const savedWatcher = panel.locator(`[data-actor-entry][data-entry-id="${savedWatcherId}"]`);
    const removedWatcher = panel.locator(`[data-actor-entry][data-entry-id="${removedWatcherId}"]`);
    await removedWatcher.getByRole('button', { name: 'Remove' }).click();

    const type = form.locator('select[name="type"]');
    await Promise.all([
      helpdesk.waitForResponse((response) =>
        response.url().endsWith('/front/tracking.injector.php')
        && response.request().method() === 'POST'
        && response.ok()),
      type.selectOption(await type.inputValue() === '1' ? '2' : '1'),
    ]);

    await expect(savedWatcher.locator('input[name="_users_id_observer_notif[use_notification][]"]')).toHaveValue('0');
    await expect(removedWatcher).toHaveCount(0);

    await form.locator('input[name="name"]').fill(ticketName);
    await form.getByRole('textbox', { name: /Rich Text Editor/ }).fill('Created from the simplified interface.');
    await submitForm(helpdesk, 'add', form);
  } finally {
    await helpdesk.close();
  }

  const ticketId = await waitForTicketIdByName(request, ticketName);
  await page.goto(`/front/ticket.form.php?id=${ticketId}`);
  const panel = await openObserverPanel(page);
  await expect(panel.locator(`[data-actor-entry][data-entry-id="${savedWatcherId}"]`)).toContainText('Email followup: No');
  await expect(panel.locator(`[data-actor-entry][data-entry-id="${removedWatcherId}"]`)).toHaveCount(0);
});

test('shows the pending badge and submits pending observer changes with manual email values', async ({ page, request }) => {
  const seed = await seedTicket(request);
  const alternativeEmail = `observer-${Date.now()}@example.com`;

  await openTicket(page, seed);

  const observerPanel = await openObserverPanel(page);
  await expect(observerPanel.locator('[data-actor-entry]')).toHaveCount(0);
  await expect(observerPanel.locator('[data-role="empty-state"]')).toBeVisible();

  const pendingObserver = await addObserver(page, observerPanel, seed.userId, {
    alternativeEmail,
    useNotification: false,
  });

  await expect(pendingObserver).toBeVisible();
  await expect(pendingObserver.locator('.badge.text-bg-warning')).toHaveText('Pending');
  await expect(pendingObserver).toContainText(alternativeEmail);
  await expect(pendingObserver).toContainText('Email followup: No');
  await expect(
    pendingObserver.locator('input[type="hidden"][name="_itil_observer[0][_type]"][value="user"]')
  ).toHaveCount(1);
  await expect(
    pendingObserver.locator(`input[type="hidden"][name="_itil_observer[0][users_id]"][value="${seed.userId}"]`)
  ).toHaveCount(1);
  await expect(
    pendingObserver.locator('input[type="hidden"][name="_itil_observer[0][use_notification][]"][value="0"]')
  ).toHaveCount(1);
  await expect(
    pendingObserver.locator(`input[type="hidden"][name="_itil_observer[0][alternative_email][]"][value="${alternativeEmail}"]`)
  ).toHaveCount(1);

  await submitForm(page, 'update');

  const persistedObserver = (await openObserverPanel(page)).locator(
    `[data-actor-entry][data-entry-type="user"][data-entry-id="${seed.userId}"][data-persisted="1"]`
  );
  await expect(persistedObserver).toBeVisible();
  await expect(persistedObserver.locator('.badge.text-bg-warning')).toHaveCount(0);
  await expect(persistedObserver).toContainText(alternativeEmail);
  await expect(persistedObserver).toContainText('Email followup: No');

  await page.reload();
  const reloadedObserver = (await openObserverPanel(page)).locator(
    `[data-actor-entry][data-entry-type="user"][data-entry-id="${seed.userId}"][data-persisted="1"]`
  );
  await expect(reloadedObserver).toBeVisible();
  await expect(reloadedObserver.locator('.badge.text-bg-warning')).toHaveCount(0);
  await expect(reloadedObserver).toContainText(alternativeEmail);
});

test('does not submit a pending observer that was removed before saving', async ({ page, request }) => {
  const seed = await seedTicket(request);
  const alternativeEmail = `removed-${Date.now()}@example.com`;

  await openTicket(page, seed);

  const observerPanel = await openObserverPanel(page);
  const pendingObserver = await addObserver(page, observerPanel, seed.userId, {
    alternativeEmail,
    useNotification: false,
  });

  await expect(pendingObserver).toBeVisible();

  await pendingObserver.locator('[data-role="remove-actor"]').click();
  await expect(observerPanel.locator('[data-actor-entry]')).toHaveCount(0);
  await expect(observerPanel.locator('[data-role="empty-state"]')).toBeVisible();
  await expect(observerPanel.locator('input[type="hidden"][name="_itil_observer[0][_type]"]')).toHaveCount(0);
  await expect(observerPanel.locator('input[type="hidden"][name="_itil_observer[0][users_id]"]')).toHaveCount(0);
  await expect(observerPanel.locator('input[type="hidden"][name="_itil_observer[0][use_notification][]"]')).toHaveCount(0);
  await expect(observerPanel.locator('input[type="hidden"][name="_itil_observer[0][alternative_email][]"]')).toHaveCount(0);

  await submitForm(page, 'update');

  await page.reload();
  await expect((await openObserverPanel(page)).locator('[data-actor-entry]')).toHaveCount(0);
});

test('submits multiple pending observers in a single save', async ({ page, request }) => {
  const ticketName = `Batch observer ticket ${Date.now()}`;
  const ticketContent = `Batch observer content ${Date.now()}`;

  await page.goto('/front/ticket.form.php');
  await page.locator('input[name="name"]').fill(ticketName);
  const ticketForm = page.locator('form').filter({ has: page.locator('input[name="add"], button[name="add"]') }).first();
  await page.getByRole('textbox', { name: /Rich Text Editor/ }).fill(ticketContent);

  const observerPanel = await openObserverPanel(page);
  const [firstObserverId, secondObserverId] = await getAvailableObserverUserIds(observerPanel, 2);
  const pendingFirstObserver = await addObserver(page, observerPanel, firstObserverId);
  const pendingSecondObserver = await addObserver(page, observerPanel, secondObserverId);

  await expect(pendingFirstObserver).toBeVisible();
  await expect(pendingSecondObserver).toBeVisible();
  await expect(observerPanel.locator('.badge.text-bg-warning')).toHaveCount(2);
  await expect(observerPanel.locator('input[type="hidden"][name="_users_id_observer[]"]')).toHaveCount(2);
  await expect(
    observerPanel.locator(`input[type="hidden"][name="_users_id_observer[]"][value="${firstObserverId}"]`)
  ).toHaveCount(1);
  await expect(
    observerPanel.locator(`input[type="hidden"][name="_users_id_observer[]"][value="${secondObserverId}"]`)
  ).toHaveCount(1);

  await submitForm(page, 'add', ticketForm);

  const createdTicketId = await waitForTicketIdByName(request, ticketName);
  await page.goto(`/front/ticket.form.php?id=${createdTicketId}`);

  const persistedObserverPanel = await openObserverPanel(page);
  const persistedFirstObserver = persistedObserverPanel.locator(
    `[data-actor-entry][data-entry-type="user"][data-entry-id="${firstObserverId}"][data-persisted="1"]`
  );
  const persistedSecondObserver = persistedObserverPanel.locator(
    `[data-actor-entry][data-entry-type="user"][data-entry-id="${secondObserverId}"][data-persisted="1"]`
  );

  await expect(persistedObserverPanel.locator('.badge.text-bg-warning')).toHaveCount(0);
  await expect(persistedObserverPanel.locator('[data-actor-entry]')).toHaveCount(2);
  await expect(persistedFirstObserver).toBeVisible();
  await expect(persistedSecondObserver).toBeVisible();

  await page.reload();
  const reloadedObserverPanel = await openObserverPanel(page);
  await expect(reloadedObserverPanel.locator('[data-actor-entry]')).toHaveCount(2);
  await expect(reloadedObserverPanel.locator(
    `[data-actor-entry][data-entry-type="user"][data-entry-id="${firstObserverId}"][data-persisted="1"]`
  )).toBeVisible();
  await expect(reloadedObserverPanel.locator(
    `[data-actor-entry][data-entry-type="user"][data-entry-id="${secondObserverId}"][data-persisted="1"]`
  )).toBeVisible();
});

for (const role of ['requester', 'observer', 'assign'] as const) {
  test(`keeps two pending ${role} users and saves both on an existing ticket`, async ({ page, request }) => {
    const seed = await seedTicket(request, { withoutActors: true });
    await openTicket(page, seed);
    await openObserverPanel(page);
    const panel = getActorPanel(page, role);
    const [firstUserId, secondUserId] = await getAvailableObserverUserIds(panel, 2);
    for (const userId of [firstUserId, secondUserId]) {
      await selectObserver(panel, String(userId));
      await panel.locator('[data-role="add-actor"]').click();
    }
    await expect(panel.locator('[data-actor-entry][data-persisted="0"]')).toHaveCount(2);
    await expect(panel.locator('.badge.text-bg-warning')).toHaveCount(2);
    await submitForm(page, 'update');
    await page.reload();
    await openObserverPanel(page);
    for (const userId of [firstUserId, secondUserId]) {
      await expect(panel.locator(
        `[data-actor-entry][data-entry-type="user"][data-entry-id="${userId}"][data-persisted="1"]`
      )).toBeVisible();
    }
  });
}

for (const role of ['assign', 'observer'] as const) {
  test(`associates myself as ${role === 'assign' ? 'technician' : 'observer'} and persists after reload`, async ({ page, request }) => {
    const seed = await seedTicket(request, { withoutActors: true });
    await openTicket(page, seed);
    await openObserverPanel(page);

    const panel = getActorPanel(page, role);
    const button = panel.locator(`button[name="addme_${role}"]`);
    await expect(panel.locator('[data-actor-entry]')).toHaveCount(0);
    await expect(button).toBeVisible();
    await button.click();
    await page.waitForLoadState('networkidle');
    await openObserverPanel(page);

    const entry = panel.locator(`[data-actor-entry][data-entry-type="user"][data-entry-id="${seed.userId}"][data-persisted="1"]`);
    await expect(entry).toBeVisible();
    await expect(panel.locator('[data-actor-entry]')).toHaveCount(1);
    await expect(button).toHaveCount(0);

    await page.reload();
    await openObserverPanel(page);
    await expect(entry).toBeVisible();
    await expect(panel.locator('[data-actor-entry]')).toHaveCount(1);
    await expect(button).toHaveCount(0);
  });
}
