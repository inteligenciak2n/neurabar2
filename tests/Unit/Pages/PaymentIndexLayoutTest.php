<?php

namespace Tests\Unit\Pages;

use PHPUnit\Framework\TestCase;

class PaymentIndexLayoutTest extends TestCase
{
    public function test_payment_page_follows_the_unified_table_checkout_layout(): void
    {
        $page = file_get_contents(dirname(__DIR__, 3).'/resources/js/Pages/Payment/Index.vue');
        $translations = json_decode(
            file_get_contents(dirname(__DIR__, 3).'/resources/translations/pt/Index.json'),
            true,
            flags: JSON_THROW_ON_ERROR,
        );

        $this->assertNotFalse($page);

        // Old "Whole table / By tab" mode switcher is removed
        $this->assertStringNotContainsString('data-payment-mode', $page);
        $this->assertStringNotContainsString('data-mode-table', $page);
        $this->assertStringNotContainsString('data-mode-tab', $page);

        // Header & visual tokens
        $this->assertStringContainsString('data-payment-page', $page);
        $this->assertStringContainsString('data-payment-title', $page);
        $this->assertStringContainsString('data-view-order', $page);
        $this->assertStringContainsString('bg-[#EEF0F2]', $page);
        $this->assertStringContainsString('bg-[#263445]', $page);
        $this->assertStringContainsString('bg-[#ECFDF3]', $page);
        $this->assertStringContainsString('bg-[#067647]', $page);
        $this->assertStringContainsString('rounded-[16px]', $page);
        $this->assertStringContainsString('min-h-[60px]', $page);
        $this->assertStringContainsString('min-h-[44px]', $page);

        // In-progress banner, concurrency alert, and scoreboard
        $this->assertStringContainsString('data-sticky-payment-bar', $page);
        $this->assertStringContainsString('data-sticky-remaining', $page);
        $this->assertStringContainsString('data-sticky-selected-tabs', $page);
        $this->assertStringContainsString('data-sticky-tab-chip', $page);
        $this->assertStringContainsString('data-sticky-charge-now', $page);
        $this->assertStringContainsString('data-concurrency-error', $page);
        $this->assertStringContainsString('data-payment-in-progress', $page);
        $this->assertStringContainsString('data-table-scoreboard', $page);
        $this->assertStringContainsString('data-scoreboard-remaining', $page);
        $this->assertStringContainsString('data-scoreboard-total', $page);
        $this->assertStringContainsString('data-scoreboard-progress', $page);
        $this->assertStringContainsString('data-scoreboard-paid', $page);
        $this->assertStringContainsString('data-scoreboard-count', $page);

        // Step 1: Selectable tabs (unpaid first, paid after) + bulk buttons + pending orders
        $this->assertStringContainsString('data-step-1', $page);
        $this->assertStringContainsString('data-tab-list', $page);
        $this->assertStringContainsString('data-tab-row', $page);
        $this->assertStringContainsString('data-tab-status="unpaid"', $page);
        $this->assertStringContainsString('data-tab-status="paid"', $page);
        $this->assertStringContainsString('data-select-all-tabs', $page);
        $this->assertStringContainsString('data-clear-selected-tabs', $page);
        $this->assertStringContainsString('data-pending-orders', $page);

        // Step 2: Review amount + cover editor + service fee toggle
        $this->assertStringContainsString('data-step-2', $page);
        $this->assertStringContainsString('data-no-tabs-selected', $page);
        $this->assertStringContainsString('data-consumption-card', $page);
        $this->assertStringContainsString('data-deductions-card', $page);
        $this->assertStringContainsString('data-charge-equation', $page);
        $this->assertStringContainsString('data-charge-now-bar', $page);
        $this->assertStringContainsString('data-edit-cover', $page);
        $this->assertStringContainsString('data-cover-editor-modal', $page);
        $this->assertStringContainsString('data-cover-amount-input', $page);
        $this->assertStringContainsString('data-reset-cover-amount', $page);
        $this->assertStringContainsString('data-cover-toggle', $page);
        $this->assertStringContainsString('data-service-fee-toggle', $page);
        $this->assertStringContainsString('data-charge-now', $page);
        $this->assertStringContainsString('data-discount-section', $page);
        $this->assertStringContainsString('data-add-discount-btn', $page);
        $this->assertStringContainsString('data-discount-amount-input', $page);
        $this->assertStringContainsString('data-discount-reason-input', $page);
        $this->assertStringContainsString('data-discount-applied-preview', $page);
        $this->assertStringContainsString('data-confirm-discount-line', $page);

        // Step 3: 4 payment buttons + status bar
        $this->assertStringContainsString('data-step-3', $page);
        $this->assertStringContainsString('data-method-buttons', $page);
        $this->assertStringContainsString("__('Select a payment method above.')", $page);
        $this->assertStringContainsString('data-payment-method-row', $page);
        $this->assertStringContainsString('data-payment-status-bar', $page);
        $this->assertStringContainsString('data-payment-status="ok"', $page);
        $this->assertStringContainsString('data-payment-status="partial"', $page);
        $this->assertStringContainsString('data-payment-status="missing"', $page);
        $this->assertStringContainsString('data-payment-status="credit"', $page);
        $this->assertStringContainsString('data-payment-status="change"', $page);
        $this->assertStringContainsString('data-payment-status="error"', $page);

        // Main CTA + secondary exit + non-dismissible confirm modal + order details modal
        $this->assertStringContainsString('data-submit-payment', $page);
        $this->assertStringContainsString('data-submit-caption', $page);
        $this->assertStringContainsString('data-exit-payment', $page);
        $this->assertStringContainsString(':closeable="false"', $page);
        $this->assertStringContainsString('data-payment-confirm-modal', $page);
        $this->assertStringContainsString('data-confirm-summary', $page);
        $this->assertStringContainsString('data-confirm-remaining', $page);
        $this->assertStringContainsString('data-confirm-progress', $page);
        $this->assertStringContainsString('data-confirm-change-box', $page);
        $this->assertStringContainsString('data-confirm-surplus-checkbox', $page);
        $this->assertStringContainsString('data-confirm-credit-change-box', $page);
        $this->assertStringContainsString('data-confirm-status-banner', $page);
        $this->assertStringContainsString('data-confirm-back', $page);
        $this->assertStringContainsString('data-confirm-submit', $page);
        $this->assertStringContainsString('data-status-board', $page);
        $this->assertStringContainsString('data-mark-ready', $page);
        $this->assertStringContainsString('data-delete-item', $page);

        // Order of steps on the page
        $this->assertLessThan(strpos($page, 'data-step-1'), strpos($page, 'data-table-scoreboard'));
        $this->assertLessThan(strpos($page, 'data-step-2'), strpos($page, 'data-step-1'));
        $this->assertLessThan(strpos($page, 'data-step-3'), strpos($page, 'data-step-2'));
        $this->assertLessThan(strpos($page, 'data-submit-payment'), strpos($page, 'data-step-3'));

        // Key PT translations
        $this->assertSame('Conta da :table', $translations['Bill for :table']);
        $this->assertSame('Este pagamento já começou', $translations['This payment has already started']);
        $this->assertSame('O que vai pagar agora?', $translations['What are you paying now?']);
        $this->assertSame('Marcar todas que faltam', $translations['Check all remaining']);
        $this->assertSame('Desmarcar', $translations['Uncheck']);
        $this->assertSame('Esta mesa tem pedidos ainda não entregues. Confira antes de cobrar.', $translations['This table has undelivered orders. Check before charging.']);
        $this->assertSame('Confira o valor', $translations['Review the amount']);
        $this->assertSame('Marque ao menos uma comanda', $translations['Check at least one tab']);
        $this->assertSame('Cobrar agora', $translations['Charge now']);
        $this->assertSame('Como o cliente vai pagar?', $translations['How will the customer pay?']);
        $this->assertSame('Valor completo recebido', $translations['Full amount received']);
        $this->assertSame('Valor maior que o devido', $translations['Amount exceeds the total due']);
        $this->assertSame('Receber :amount e fechar a mesa', $translations['Receive :amount and close table']);
        $this->assertSame('Receber :amount e continuar', $translations['Receive :amount and continue']);
        $this->assertSame('Sair (o que já foi pago fica salvo)', $translations['Exit (what was already paid stays saved)']);
        $this->assertSame('Pagamento parcial', $translations['Partial payment']);
        $this->assertSame('Pagamento completo', $translations['Full payment']);
        $this->assertSame('Voltar e ajustar', $translations['Back and adjust']);
        $this->assertSame('Confirmar e fechar mesa', $translations['Confirm and close table']);
        $this->assertSame('Pagamento acima do valor · Troco: :amount', $translations['Payment above total · Change: :amount']);
        $this->assertSame('Pagamento parcial · Falta :amount', $translations['Partial payment · Remaining :amount']);
        $this->assertSame('Pagamento acima do valor · Crédito na mesa: :amount', $translations['Payment above total · Table credit: :amount']);
        $this->assertSame('Confirmo que há excedente de :amount (troco ao cliente)', $translations['I confirm there is a surplus of :amount (change due to the customer)']);
        $this->assertSame('Confirmo que há excedente de :amount (crédito para a mesa)', $translations['I confirm there is a surplus of :amount (table credit)']);
        $this->assertSame('O crédito da mesa já cobre o valor restante. Use o crédito disponível — não é permitido adicionar mais crédito.', $translations['Table credit already covers the remaining table total. Use the available credit instead of adding more.']);
        $this->assertSame('O crédito da mesa não pode exceder o valor restante da mesa. Apenas o primeiro pagamento pode deixar crédito excedente.', $translations['Table credit cannot exceed the remaining table total. Only the first payment can leave excess credit.']);
        $this->assertSame('A Comanda :tab já foi paga por :user às :time', $translations['Tab :tab was already paid by :user at :time']);
    }
}
