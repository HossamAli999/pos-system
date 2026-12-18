// The cashier's main path on the POS screen: add products, apply a
// discount, take a multi-pay payment, get a receipt. Uses the demo data
// from DummyBusinessSeeder (user admin / 123456; E2E_USER and E2E_PASS
// run it as another user, e.g. the demo cashier without price rights).
const { test, expect } = require('@playwright/test');

const money = (text) => parseFloat(String(text).replace(/[^0-9.\-]/g, ''));

async function login(page) {
    await page.goto('/login');
    await page.fill('input[name=username]', process.env.E2E_USER || 'admin');
    await page.fill('input[name=password]', process.env.E2E_PASS || '123456');
    await Promise.all([page.waitForURL((url) => !/\/login/.test(url.pathname)), page.click('button[type=submit]')]);
}

async function openPos(page) {
    await page.goto('/pos/create');
    // a fresh database has no open cash register: POS redirects to open one first
    if (/cash-register/.test(page.url())) {
        await page.fill('input[name=amount]', '100');
        await Promise.all([page.waitForURL(/\/pos\/create/), page.click('button[type=submit]')]);
    }
    await expect(page.locator('.product_box').first()).toBeVisible();
}

test('add products, discount, multi-pay checkout, receipt', async ({ page }) => {
    const errors = [];
    page.on('pageerror', (e) => errors.push(e.message));

    await login(page);
    await openPos(page);

    // add two different products from the grid
    await page.locator('.product_box').nth(0).click();
    await expect(page.locator('#pos_table tbody tr')).toHaveCount(1);
    await page.locator('.product_box').nth(1).click();
    await expect(page.locator('#pos_table tbody tr')).toHaveCount(2);

    // the same product again raises the quantity instead of adding a row
    await page.locator('.product_box').nth(1).click();
    await expect(page.locator('#pos_table tbody tr')).toHaveCount(2);
    await expect(page.locator('#pos_table tbody tr').nth(1).locator('input.pos_quantity')).toHaveValue(/^2/);

    // a user without the "edit discount" right has no discount button: the
    // sale then goes through at the default discount
    const canDiscount = (await page.locator('#pos-edit-discount').count()) > 0;
    let total;
    if (canDiscount) {
        // total payable = sum of line subtotals (no discount yet)
        await page.click('#pos-edit-discount');
        await page.selectOption('#discount_type_modal', 'fixed');
        await page.fill('#discount_amount_modal', '0');
        await page.click('#posEditDiscountModalUpdate');
        const subtotal = money(await page.locator('.price_total').innerText());
        await expect.poll(async () => money(await page.locator('#total_payable').innerText())).toBeCloseTo(subtotal, 2);

        // a fixed discount of 10 lowers the total by exactly 10
        await page.click('#pos-edit-discount');
        await page.selectOption('#discount_type_modal', 'fixed');
        await page.fill('#discount_amount_modal', '10');
        await page.click('#posEditDiscountModalUpdate');
        await expect.poll(async () => money(await page.locator('#total_payable').innerText())).toBeCloseTo(subtotal - 10, 2);
    }
    total = money(await page.locator('#total_payable').innerText());

    // multi-pay: the payment row is pre-filled with the full amount, nothing left to pay
    await page.click('#pos-finalize');
    await expect(page.locator('#modal_payment')).toBeVisible();
    await expect.poll(async () => money(await page.locator('#modal_payment .payment-amount').first().inputValue())).toBeCloseTo(total, 2);
    await expect.poll(async () => money(await page.locator('#modal_payment .balance_due').innerText())).toBeCloseTo(0, 2);

    // finalize: the sale is saved, the receipt is rendered for printing and the cart resets
    await page.click('#pos-save');
    await expect(page.locator('#pos_table tbody tr')).toHaveCount(0, { timeout: 15000 });
    // the page has two #receipt_section placeholders; one of them receives the printed receipt
    await expect(page.locator('#receipt_section').filter({ has: page.locator('table') })).toHaveCount(1);
    expect(money(await page.locator('#total_payable').innerText())).toBe(0);

    expect(errors).toEqual([]);
});
