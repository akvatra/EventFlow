import { expect, test, type Page } from '@playwright/test';

const userEmail = 'user@eventflow.test';
const password = 'password';

async function login(page: Page): Promise<void> {
  await page.goto('/login');
  await page.getByLabel('Adresse e-mail').fill(userEmail);
  await page.getByLabel('Mot de passe').fill(password);
  await page.getByRole('button', { name: 'Se connecter', exact: true }).click();
  await expect(page).toHaveURL(/\/events/);
  await expect(page.getByRole('heading', { name: /Les bons moments/ })).toBeVisible();
}

test('login, paiement Stripe test et réception du mail', async ({ page, request }) => {
  await login(page);

  const eventCard = page
    .locator('.event-card')
    .filter({ has: page.getByRole('heading', { name: 'Concert jazz en acoustique' }) });

  await expect(eventCard).toBeVisible();
  await eventCard.getByRole('button', { name: 'Réserver une place' }).click();

  await page.waitForURL(/checkout\.stripe\.com/, { timeout: 30_000 });

  const emailField = page.getByLabel(/email/i);
  if (await emailField.count()) {
    await emailField.fill(userEmail);
  }

  await page.getByLabel(/card number/i).fill('4242424242424242');
  await page.getByLabel(/expiration/i).fill('1234');
  await page.getByLabel(/security code/i).fill('123');
  await page.getByRole('button', { name: /pay|payer/i }).click();

  await page.waitForURL(/\/events\?.*checkout=success/, { timeout: 60_000 });
  await expect(page.getByText(/Paiement transmis/i)).toBeVisible();

  await expect
    .poll(
      async () => {
        const response = await request.get('http://localhost:8000/api/me/registrations', {
          headers: { Authorization: `Bearer ${await page.evaluate(() => localStorage.getItem('eventflow.token'))}` },
        });
        if (!response.ok()) return [];
        return (await response.json()) as Array<{ eventTitle: string; status: string }>;
      },
      { timeout: 60_000, interval: 2_000 },
    )
    .toContainEqual(expect.objectContaining({
      eventTitle: 'Concert jazz en acoustique',
      status: 'paid',
    }));

  await expect
    .poll(
      async () => {
        const response = await request.get('http://localhost:8025/api/v1/messages');
        if (!response.ok()) return [];
        const result = (await response.json()) as { messages?: Array<{ Subject?: string }> };
        return result.messages ?? [];
      },
      { timeout: 60_000, interval: 2_000 },
    )
    .toEqual(
      expect.arrayContaining([
        expect.objectContaining({ Subject: expect.stringContaining('billet') }),
      ]),
    );
});

test('identifiants invalides restent sur la connexion', async ({ page }) => {
  await page.goto('/login');
  await page.getByLabel('Adresse e-mail').fill('inconnu@eventflow.test');
  await page.getByLabel('Mot de passe').fill('mauvais-mot-de-passe');
  await page.getByRole('button', { name: 'Se connecter', exact: true }).click();
  await expect(page).toHaveURL(/\/login/);
  await expect(page.getByRole('alert')).toContainText(/Identifiants invalides|API injoignable/);
});

test('connexion OpenID Connect Keycloak et rôle scanner', async ({ page }) => {
  await page.goto('/login');
  await page.getByRole('button', { name: 'Se connecter avec Keycloak' }).click();
  await expect(page).toHaveURL(/localhost:8180\/realms\/eventflow\/protocol\/openid-connect\/auth/);

  await page.locator('#username').fill('scanner');
  await page.locator('#password').fill(password);
  await page.getByRole('button', { name: 'Sign In', exact: true }).click();

  await expect(page).toHaveURL(/\/events$/, { timeout: 30_000 });
  await expect(page.getByRole('link', { name: 'Contrôle' })).toBeVisible();
  await page.getByRole('link', { name: 'Contrôle' }).click();
  await expect(page.getByRole('heading', { name: 'Contrôle des billets' })).toBeVisible();
});

test('inscription gratuite, persistance et annulation', async ({ page, request }) => {
  await login(page);

  const loginResponse = await request.post('http://localhost:8000/api/login', {
    data: { email: userEmail, password },
  });
  expect(loginResponse.ok()).toBeTruthy();
  const { token } = (await loginResponse.json()) as { token: string };

  const existingResponse = await request.get('http://localhost:8000/api/me/registrations', {
    headers: { Authorization: `Bearer ${token}` },
  });
  if (existingResponse.ok()) {
    const existingRegistrations = (await existingResponse.json()) as Array<{
      id: number;
      eventTitle: string;
    }>;
    const existing = existingRegistrations.find(
      (item) => item.eventTitle === 'Balade photo en ville',
    );
    if (existing) {
      await request.delete(`http://localhost:8000/api/registrations/${existing.id}`, {
        headers: { Authorization: `Bearer ${token}` },
      });
      await page.reload();
    }
  }

  const eventCard = page
    .locator('.event-card')
    .filter({ has: page.getByRole('heading', { name: 'Balade photo en ville' }) });
  await expect(eventCard).toBeVisible();

  await eventCard.getByRole('button', { name: "S'inscrire à l'événement" }).click();
  await expect(eventCard.getByText('Inscrit')).toBeVisible();

  await expect
    .poll(
      async () => {
        const response = await request.get('http://localhost:8000/api/me/registrations', {
          headers: { Authorization: `Bearer ${token}` },
        });
        if (!response.ok()) return [];
        return (await response.json()) as Array<{ eventTitle: string; status: string }>;
      },
      { timeout: 30_000, interval: 1_000 },
    )
    .toContainEqual(expect.objectContaining({
      eventTitle: 'Balade photo en ville',
      status: 'confirmed',
    }));

  const registrationsResponse = await request.get('http://localhost:8000/api/me/registrations', {
    headers: { Authorization: `Bearer ${token}` },
  });
  expect(registrationsResponse.ok()).toBeTruthy();
  const registrations = (await registrationsResponse.json()) as Array<{
    id: number;
    eventTitle: string;
  }>;
  const registration = registrations.find((item) => item.eventTitle === 'Balade photo en ville');
  expect(registration).toBeTruthy();

  const deleteResponse = await request.delete(
    `http://localhost:8000/api/registrations/${registration?.id}`,
    { headers: { Authorization: `Bearer ${token}` } },
  );
  expect(deleteResponse.status()).toBe(204);
  await page.reload();
  await expect(eventCard.getByRole('button', { name: "S'inscrire à l'événement" })).toBeVisible();
});
