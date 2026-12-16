import { test, expect, type Page } from '@playwright/test';

/**
 * Pagamento no pedido e switch "Nota fiscal" (spec 092) — só o que quebra no navegador: a
 * seção "Pagamento" do modal de confirmação, o troco, o "Confirmar" desabilitado e o switch
 * que lembra a escolha. Regras e valores gravados ficam na suíte de integração
 * (OrderPaymentTest).
 *
 * Cardápio, configurações e serviço fiscal fixos via page.route: nada depende do banco.
 */

const PRINTER_OK = { success: true, blocked: false, consecutive_failures: 0, last_failed_order_id: null };
const MENU = [
  {
    category_name: 'Bebidas',
    type: 'drink',
    items: [{ id: 902, name: 'Item Pagamento', description: '', price: 37.5, available: true, category_name: 'Bebidas', components: [] }],
  },
];

async function openCashier(
  page: Page,
  { paymentRequired = false, fiscal = false }: { paymentRequired?: boolean; fiscal?: boolean } = {},
): Promise<void> {
  await page.route('**/api/menu', (route) => route.fulfill({ json: MENU }));
  await page.route('**/api/printer/status', (route) => route.fulfill({ json: PRINTER_OK }));
  await page.route('**/api/orders/next-number', (route) => route.fulfill({ json: { next: 7 } }));
  await page.route('**/api/settings/discount', (route) =>
    route.fulfill({ json: { discount_max_percent: 100, payment_required: paymentRequired } }),
  );
  await page.route('**/api/fiscal/enabled', (route) => route.fulfill({ json: { enabled: fiscal } }));
  await page.goto('/cashier/');
}

async function openConfirm(page: Page): Promise<void> {
  await page.locator('.menu-item-card', { hasText: 'Item Pagamento' }).getByRole('button', { name: 'Adicionar' }).click();
  await page.getByTestId('send-order').click();
  await expect(page.locator('#confirmOrderModal')).toBeVisible();
}

const modal = (page: Page) => page.locator('#confirmOrderModal');
const confirmButton = (page: Page) => modal(page).getByRole('button', { name: 'Confirmar e enviar' });
const fiscalSwitch = (page: Page) => page.getByLabel('Nota fiscal');

test('caixa: dinheiro com R$ 50,00 num pedido de R$ 37,50 mostra o troco e envia o pagamento (AC11)', async ({ page }) => {
  await openCashier(page);
  let sent: Record<string, unknown> | null = null;
  await page.route('**/api/orders', (route) => {
    if (route.request().method() !== 'POST') return route.fallback();
    sent = route.request().postDataJSON();
    return route.fulfill({ status: 201, json: { success: true, id: 1, message: 'Order created' } });
  });
  await openConfirm(page);

  await modal(page).getByRole('button', { name: 'Dinheiro' }).click();
  const amount = modal(page).getByLabel('Valor recebido');
  await expect(amount).toHaveValue('37,50');
  await amount.fill('50,00');
  await expect(modal(page).getByTestId('change')).toHaveText('Troco: R$ 12,50');

  await confirmButton(page).click();
  await expect.poll(() => sent).not.toBeNull();
  expect(sent!.payments).toEqual([{ method: 'cash', amount: '50.00' }]);
  expect(sent!.fiscal_requested).toBe(false);
});

test('caixa: sem dinheiro não há troco, e "Confirmar" fica desabilitado (AC6 na tela)', async ({ page }) => {
  await openCashier(page);
  await openConfirm(page);

  await modal(page).getByRole('button', { name: 'PIX' }).click();
  await modal(page).getByLabel('Valor').fill('50');
  await expect(modal(page).getByText('Só pagamento em dinheiro pode ter troco.')).toBeVisible();
  await expect(confirmButton(page)).toBeDisabled();
});

test('caixa: com pagamento obrigatório, "Confirmar" só libera quando o pagamento cobre o total (AC10)', async ({ page }) => {
  await openCashier(page, { paymentRequired: true });
  await openConfirm(page);

  await expect(confirmButton(page)).toBeDisabled();
  await modal(page).getByRole('button', { name: 'Cartão de débito' }).click();
  await modal(page).getByLabel('Valor').fill('30');
  await expect(confirmButton(page)).toBeDisabled();
  await modal(page).getByLabel('Valor').fill('37,50');
  await expect(confirmButton(page)).toBeEnabled();
});

test('caixa: sem serviço fiscal não há switch "Nota fiscal" (AC15)', async ({ page }) => {
  await openCashier(page);
  await expect(page.getByLabel('Imprimir')).toBeVisible();
  await expect(fiscalSwitch(page)).toBeHidden();
});

test('caixa: "Nota fiscal" ligado exige pagamento no modal (AC15)', async ({ page }) => {
  await openCashier(page, { fiscal: true });
  await fiscalSwitch(page).check();
  await openConfirm(page);

  await expect(confirmButton(page)).toBeDisabled();
  await modal(page).getByRole('button', { name: 'Cartão de crédito' }).click();
  await expect(confirmButton(page)).toBeEnabled();
});

test('caixa: "Nota fiscal" começa desligado e lembra a escolha depois de recarregar (AC16)', async ({ page }) => {
  await openCashier(page, { fiscal: true });
  await expect(fiscalSwitch(page)).toBeVisible();
  await expect(fiscalSwitch(page)).not.toBeChecked();

  await fiscalSwitch(page).check();
  await page.reload();
  await expect(fiscalSwitch(page)).toBeChecked();

  await fiscalSwitch(page).uncheck();
  await page.reload();
  await expect(fiscalSwitch(page)).not.toBeChecked();
});
